<?php declare(strict_types=1);

namespace Fledge\Async\Http\Client\Connection\Internal;

use Fledge\Async\Stream\ReadableBuffer;
use Fledge\Async\Stream\ReadableIterableStream;
use Fledge\Async\Stream\ReadableStream;
use Fledge\Async\Stream\ResourceStream;
use Fledge\Async\Stream\StreamException;
use Fledge\Async\Cancellation;
use Fledge\Async\CancelledException;
use Fledge\Async\CompositeCancellation;
use Fledge\Async\DeferredCancellation;
use Fledge\Async\DeferredFuture;
use Fledge\Async\Future;
use Fledge\Async\Http\Client\Connection\HttpStream;
use Fledge\Async\Http\Client\Connection\Stream;
use Fledge\Async\Http\Client\HttpException;
use Fledge\Async\Http\Client\Internal\EventInvoker;
use Fledge\Async\Http\Client\Internal\Phase;
use Fledge\Async\Http\Client\Internal\ResponseBodyStream;
use Fledge\Async\Http\Client\InvalidRequestException;
use Fledge\Async\Http\Client\Request;
use Fledge\Async\Http\Client\Response;
use Fledge\Async\Http\Client\SocketException;
use Fledge\Async\Http\Client\TimeoutException;
use Fledge\Async\Http\Client\Trailers;
use Fledge\Async\Http\HPack;
use Fledge\Async\Http\Http2\Http2ConnectionException;
use Fledge\Async\Http\Http2\Http2Parser;
use Fledge\Async\Http\Http2\Http2PaddingProcessor;
use Fledge\Async\Http\Http2\Http2StreamException;
use Fledge\Async\Http\HttpStatus;
use Fledge\Async\Http\InvalidHeaderException;
use Fledge\Async\Queue;
use Fledge\Async\TimeoutCancellation;
use Fledge\Async\Stream\InternetAddress;
use Fledge\Async\Stream\Socket;
use Fledge\Async\Uri\NativeUri;
use Fledge\Loop;
use function Fledge\Async\async;
use function Fledge\Async\Http\Client\events;
use function Fledge\Async\Http\Client\Internal\normalizeRequestPathWithQuery;

/** @internal */
final class Http2ConnectionProcessor implements Http2PaddingProcessor
{
    private const PREFACE = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";
    private const DEFAULT_MAX_FRAME_SIZE = 1 << 14;
    private const DEFAULT_WINDOW_SIZE = (1 << 16) - 1;
    private const MINIMUM_WINDOW = 512 * 1024;
    private const WINDOW_INCREMENT = 1024 * 1024;
    // Seconds to wait for pong (PING with ACK) frame before closing the connection.
    public const DEFAULT_PONG_TIMEOUT = 5;
    // Seconds to wait for the GOAWAY frame to be written before closing the socket.
    private const GOAWAY_TIMEOUT = 1;
    private const MAX_STREAM_ID = 0x7fffffff;
    // Advertised to the server, which can only open pushed streams.
    private const MAX_CONCURRENT_PUSHES = 256;
    // Upper bound for a header block on the connection; the limit of each request is applied on top of it.
    private const MAX_HEADER_SIZE = 256 * 1024;

    /**
     * Maximum number of control frames sent in reply to the server (PING ACK, SETTINGS ACK, RST_STREAM) that may wait
     * in the write queue. Matches the max_outbound_ack default of libnghttp2 (used by curl).
     */
    public const DEFAULT_MAX_QUEUED_CONTROL_FRAMES = 1000;

    /** @var string 64-bit for ping. */
    private string $counter = "aaaaaaaa";

    /** @var Http2Stream[] */
    private array $streams = [];

    /**
     * Streams whose response is complete but not delivered yet, because the request headers are still being written or
     * the informational response handler still runs. The timeouts and the cancellation of the request stay active.
     *
     * @var array<int, array{Http2Stream, string}> Stream and the ID of the callback on its request cancellation.
     */
    private array $undelivered = [];

    /**
     * Requests waiting for the first chunk of their body. They have no stream yet; cancelling one fails the request
     * with the HttpException given as the reason.
     *
     * @var array<int, DeferredCancellation>
     */
    private array $pendingRequests = [];

    private int $serverWindow = self::DEFAULT_WINDOW_SIZE;

    private int $clientWindow = self::DEFAULT_WINDOW_SIZE;

    private int $initialWindowSize = self::DEFAULT_WINDOW_SIZE;

    /** @var int<1, max> */
    private int $frameSizeLimit = self::DEFAULT_MAX_FRAME_SIZE;

    /** @var int Previous stream ID. */
    private int $streamId = -1;

    /** @var int Maximum number of streams that may be opened. Initially unlimited. */
    private int $concurrentStreamLimit = 2147483647;

    /** @var int Currently open or reserved streams. Initially unlimited. */
    private int $remainingStreams = 2147483647;

    private int $reservedStreams = 0;

    /** @var int Currently open pushed streams. */
    private int $pushedStreams = 0;

    /** @var int Highest stream ID promised by the server. */
    private int $lastPushId = 0;

    private readonly HPack $hpack;

    /** @var DeferredFuture<int>|null */
    private ?DeferredFuture $settings = null;

    private bool $initializeStarted = false;

    private bool $initialized = false;

    private ?string $pongWatcher = null;

    /** @var DeferredFuture<bool>|null */
    private ?DeferredFuture $pongDeferred = null;

    /** @var list<\Closure():void>|null */
    private ?array $onClose = [];

    /** @var list<\Closure():void> */
    private array $onAvailable = [];

    /** Whether a stream timed out and the server has not shown since then that it is still there. */
    private bool $hasTimeout = false;

    /** Whether anything was received since the last PING was sent. */
    private bool $receivedSincePing = false;

    private bool $hasWriteError = false;

    /** @var int|null Error code of the first shutdown, set once no new streams may be opened. */
    private ?int $shutdown = null;

    /** Whether the connection is being closed, as opposed to finishing open streams after a GOAWAY of the server. */
    private bool $closing = false;

    /** @var Queue<string|null> Frames to write; each null stands for the oldest entry of $controlBatches. */
    private readonly Queue $frameQueue;

    /** @var int Control frames queued in reply to the server and not yet written to the socket. */
    private int $queuedControlFrames = 0;

    /**
     * Control frames in reply to the server, grouped into batches that are each written in one socket write: a write
     * per 17-byte PING ACK lets a burst fill the kernel buffer by write count (Linux charges every write on a UNIX
     * socket a full buffer) long before a server that does read has had a chance to.
     *
     * @var list<array{string, int}> Compiled frames and their count, one entry per null in the frame queue.
     */
    private array $controlBatches = [];

    /** Whether new control frames may join the last batch; false once another frame is queued behind it. */
    private bool $controlBatchOpen = false;

    /**
     * @param positive-int $maxQueuedControlFrames
     * @param float $pongTimeout Seconds the server has to show a sign of life after a PING.
     */
    public function __construct(
        private readonly Socket $socket,
        private readonly int $maxQueuedControlFrames = self::DEFAULT_MAX_QUEUED_CONTROL_FRAMES,
        private readonly float $pongTimeout = self::DEFAULT_PONG_TIMEOUT,
    ) {
        $this->hpack = new HPack();
        $this->frameQueue = new Queue();

        if ($maxQueuedControlFrames < 1) {
            throw new \ValueError('The maximum number of queued control frames must be a positive integer');
        }
    }

    public function __destruct()
    {
        if ($this->initializeStarted) {
            $this->close();
        }
    }

    public function isInitialized(): bool
    {
        return $this->initialized;
    }

    /**
     * Returns once the connection has been initialized. A stream cannot be obtained from the
     * connection until this method returned.
     */
    public function initialize(Cancellation $cancellation): void
    {
        if ($this->initializeStarted) {
            throw new \Error('Connection may only be initialized once');
        }

        $this->initializeStarted = true;

        if ($this->socket->isClosed()) {
            throw new SocketException('The socket closed before the connection could be initialized');
        }

        $this->settings = new DeferredFuture;
        $future = $this->settings->getFuture();

        Loop::queue($this->runReadFiber(...));
        Loop::queue($this->runWriteFiber(...));

        try {
            $future->await($cancellation);
        } catch (CancelledException $cancelledException) {
            $exception = new SocketException('Connecting cancelled', 0, $cancelledException);
            $this->shutdown($exception);
            throw $exception;
        }
    }

    /**
     * @param \Closure():void $onClose
     */
    public function onClose(\Closure $onClose): void
    {
        if ($this->onClose === null) {
            Loop::queue($onClose);
            return;
        }

        $this->onClose[] = $onClose;
    }

    /**
     * @param \Closure():void $onAvailable Invoked each time streams can be opened again after a timeout.
     */
    public function onAvailable(\Closure $onAvailable): void
    {
        $this->onAvailable[] = $onAvailable;
    }

    /** The server has shown that it is still there, so new streams may be opened. */
    private function clearTimeout(): void
    {
        if (!$this->hasTimeout) {
            return;
        }

        $this->hasTimeout = false;

        foreach ($this->onAvailable as $callback) {
            Loop::queue($callback);
        }
    }

    public function close(): void
    {
        if ($this->closing) {
            return;
        }

        $exception = new SocketException(\sprintf(
            "Socket from '%s' to '%s' closed",
            $this->socket->getLocalAddress()->toString(),
            $this->socket->getRemoteAddress()->toString(),
        ));

        $this->shutdown($exception);
    }

    public function handlePong(string $data): void
    {
        $this->cancelPongWatcher(true);
        $this->clearTimeout();
    }

    public function handlePing(string $data): void
    {
        $this->writeControlFrame(Http2Parser::PING, Http2Parser::ACK, 0, $data);
    }

    public function handleShutdown(int $lastId, int $error, string $message): void
    {
        $message = \sprintf(
            "Received GOAWAY frame on '%s' from '%s' with error code %d and message '%s'",
            (string) $this->socket->getLocalAddress(),
            (string) $this->socket->getRemoteAddress(),
            $error,
            $message,
        );

        $this->shutdown(new SocketException($message, $error), $lastId);
    }

    public function handleStreamWindowIncrement(int $streamId, int $windowSize): void
    {
        $stream = $this->streams[$streamId] ?? null;
        if (!$stream) {
            return;
        }

        if ($stream->clientWindow + $windowSize > 2147483647) {
            $this->handleStreamException(new Http2StreamException(
                "Current window size plus new window exceeds maximum size",
                $streamId,
                Http2Parser::FLOW_CONTROL_ERROR
            ));

            return;
        }

        $stream->clientWindow += $windowSize;

        $this->writeBufferedData($stream)->ignore();
    }

    public function handleConnectionWindowIncrement(int $windowSize): void
    {
        if ($this->clientWindow + $windowSize > 2147483647) {
            $this->handleConnectionException(new Http2ConnectionException(
                "Current window size plus new window exceeds maximum size",
                Http2Parser::FLOW_CONTROL_ERROR
            ));

            return;
        }

        $this->clientWindow += $windowSize;

        foreach ($this->streams as $stream) {
            if ($this->clientWindow <= 0) {
                return;
            }

            if ($stream->requestBodyBuffer === '' || $stream->clientWindow <= 0) {
                continue;
            }

            $this->writeBufferedData($stream)->ignore();
        }
    }

    public function handleHeaders(int $streamId, array $pseudo, array $headers, bool $streamEnded): void
    {
        foreach ($pseudo as $name => $value) {
            if (!isset(Http2Parser::KNOWN_RESPONSE_PSEUDO_HEADERS[$name])) {
                $this->handleStreamException(new Http2StreamException(
                    "Invalid pseudo header",
                    $streamId,
                    Http2Parser::PROTOCOL_ERROR
                ));

                return;
            }
        }

        $stream = $this->streams[$streamId] ?? null;
        if (!$stream) {
            return;
        }

        $stream->enableInactivityWatcher();

        $this->clearTimeout();

        if (self::exceedsHeaderSizeLimit($stream->request, $pseudo, $headers)) {
            $this->handleStreamException(new Http2StreamException(
                "Response header size limit exceeded",
                $streamId,
                Http2Parser::CANCEL
            ));

            return;
        }

        if (!$stream->responsePending) {
            if (!$streamEnded) {
                $this->handleStreamException(new Http2StreamException(
                    "Trailers must end the stream",
                    $streamId,
                    Http2Parser::PROTOCOL_ERROR
                ));

                return;
            }

            if ($stream->expectedLength && $stream->received !== $stream->expectedLength) {
                $diff = $stream->expectedLength - $stream->received;
                $this->handleStreamException(new Http2StreamException(
                    "Content length mismatch: " . \abs($diff) . ' bytes ' . ($diff > 0 ? ' missing' : 'too much'),
                    $streamId,
                    Http2Parser::PROTOCOL_ERROR
                ));

                return;
            }

            if (!empty($pseudo)) {
                $this->handleStreamException(new Http2StreamException(
                    "Trailers must not contain pseudo headers",
                    $streamId,
                    Http2Parser::PROTOCOL_ERROR
                ));

                return;
            }

            try {
                // Constructor checks for any disallowed fields
                $parsedTrailers = new Trailers($headers);
            } catch (InvalidHeaderException|\TypeError $exception) { // TypeError for a numeric field name.
                $this->handleStreamException(new Http2StreamException(
                    "Disallowed field names in trailer",
                    $streamId,
                    Http2Parser::PROTOCOL_ERROR,
                    $exception
                ));

                return;
            }

            $trailers = $stream->trailers;
            $stream->trailers = null;

            \assert($trailers !== null);

            $trailers->complete($parsedTrailers);

            return;
        }

        events()->responseHeaderStart($stream->request, $stream->stream);

        $status = $pseudo[":status"] ?? null;

        if ($status === null) {
            $this->handleConnectionException(new Http2ConnectionException(
                "No status pseudo header in response",
                Http2Parser::PROTOCOL_ERROR
            ));

            return;
        }

        if (!\preg_match("/^[1-5]\d\d$/D", $status)) {
            $this->handleStreamException(new Http2StreamException(
                "Invalid response status code: " . $pseudo[':status'],
                $streamId,
                Http2Parser::PROTOCOL_ERROR
            ));

            return;
        }

        if ($stream->response !== null) {
            $this->handleStreamException(new Http2StreamException(
                "Stream headers already received",
                $streamId,
                Http2Parser::PROTOCOL_ERROR
            ));

            return;
        }

        $status = (int) $status;

        if ($status === HttpStatus::SWITCHING_PROTOCOLS) {
            $this->handleConnectionException(new Http2ConnectionException(
                "Switching Protocols (101) is not part of HTTP/2",
                Http2Parser::PROTOCOL_ERROR
            ));

            return;
        }

        if ($status < 200) {
            $response = $this->createResponse($stream, $status, $headers, new ReadableBuffer());

            if ($response === null) {
                return;
            }

            events()->responseHeaderEnd($stream->request, $stream->stream, $response);

            $onInformationalResponse = $stream->request->getInformationalResponseHandler();
            $preResponseResolution = $stream->preResponseResolution;
            if ($onInformationalResponse !== null) {
                $stream->preResponseResolution = async(function () use (
                    $preResponseResolution,
                    $onInformationalResponse,
                    $streamId,
                    $response
                ): void {
                    $preResponseResolution?->await();

                    try {
                        $onInformationalResponse($response);
                    } catch (\Throwable) {
                        $this->handleStreamException(new Http2StreamException(
                            'Informational response handler threw an exception',
                            $streamId,
                            Http2Parser::CANCEL
                        ));
                    }
                });
            }

            return;
        }

        \assert($stream->body !== null && $stream->trailers !== null);
        $trailers = $stream->trailers->getFuture();
        $iterator = $stream->body->iterate();

        $deferredCancellation = new DeferredCancellation;
        $cancellation = $deferredCancellation->getCancellation();
        $body = new ResponseBodyStream(new ReadableIterableStream($iterator), $deferredCancellation);

        $cancellationId = $cancellation->subscribe($this->releaseStream($streamId, ?, false));

        $trailers
            ->finally(static fn () => $cancellation->unsubscribe($cancellationId))
            ->ignore();

        $response = $this->createResponse($stream, $status, $headers, $body, $trailers);

        if ($response === null) {
            return;
        }

        $stream->response = $response;

        events()->responseHeaderEnd($stream->request, $stream->stream, $response);

        \assert($stream->pendingResponse !== null);

        $stream->responsePending = false;
        Loop::queue(function () use ($response, $stream): void {
            try {
                $stream->requestHeaderCompletion->getFuture()->await();
                $stream->preResponseResolution?->await();
                $this->deliverResponse($stream, $response);
            } catch (\Throwable $e) {
                $this->deliverResponse($stream, $e);
            }

            $stream->preResponseResolution = null;
        });

        $this->increaseConnectionWindow();
        $this->increaseStreamWindow($stream);

        if (isset($headers["content-length"])) {
            if (\count($headers['content-length']) !== 1) {
                $this->handleStreamException(new Http2StreamException(
                    "Multiple content-length header values",
                    $streamId,
                    Http2Parser::PROTOCOL_ERROR
                ));

                return;
            }

            $contentLength = $headers["content-length"][0];
            if (!\preg_match('/^(0|[1-9][0-9]*)$/', $contentLength)) {
                $this->handleStreamException(new Http2StreamException(
                    "Invalid content-length header value",
                    $streamId,
                    Http2Parser::PROTOCOL_ERROR
                ));

                return;
            }

            // These responses never have a body, content-length is the size a GET or 200 response would have.
            if ($stream->request->getMethod() !== 'HEAD'
                && $status !== HttpStatus::NO_CONTENT
                && $status !== HttpStatus::NOT_MODIFIED
            ) {
                $stream->expectedLength = (int) $contentLength;
            }
        }
    }

    /** Settles the response of the request, unless it has failed before. */
    private function deliverResponse(Http2Stream $stream, Response|\Throwable $result): void
    {
        $pendingResponse = $stream->pendingResponse;

        if ($pendingResponse === null) {
            return;
        }

        $stream->pendingResponse = null;

        if (isset($this->undelivered[$stream->id])) {
            [, $cancellationId] = $this->undelivered[$stream->id];
            unset($this->undelivered[$stream->id]);

            $stream->requestCancellation->unsubscribe($cancellationId);
            $stream->stopTimeouts();
            $this->unreferenceIdleSocket();
        } elseif ($stream->bufferSize > 0) {
            $stream->disableInactivityWatcher(); // From here on it depends on the user when the data is read.
        }

        if ($result instanceof Response) {
            $pendingResponse->complete($result);
        } else {
            $pendingResponse->error($result);
        }
    }

    /**
     * Fails the stream and returns null if the server sent a header field that is not allowed in a response.
     *
     * @param Future<Trailers>|null $trailers
     */
    private function createResponse(
        Http2Stream $stream,
        int $status,
        array $headers,
        ReadableStream $body,
        ?Future $trailers = null,
    ): ?Response {
        try {
            return new Response(
                '2',
                $status,
                HttpStatus::getReason($status),
                $headers,
                $body,
                $stream->request,
                $trailers,
            );
        } catch (InvalidHeaderException|\TypeError $exception) { // TypeError for a numeric field name.
            $this->handleStreamException(new Http2StreamException(
                "Invalid header field in response",
                $stream->id,
                Http2Parser::PROTOCOL_ERROR,
                $exception
            ));

            return null;
        }
    }

    /** Counts the bytes of all names and values, like the limit of the HPACK decoder. */
    private static function exceedsHeaderSizeLimit(Request $request, array $pseudo, array $headers): bool
    {
        $limit = $request->getHeaderSizeLimit();

        if ($limit === 0) {
            return false;
        }

        $size = 0;

        foreach ($pseudo as $name => $value) {
            $size += \strlen($name) + \strlen($value);
        }

        foreach ($headers as $name => $values) {
            foreach ($values as $value) {
                $size += \strlen((string) $name) + \strlen($value);
            }
        }

        return $size > $limit;
    }

    public function handlePushPromise(int $streamId, int $pushId, array $pseudo, array $headers): void
    {
        if ($pushId % 2 === 1) {
            $this->handleConnectionException(new Http2ConnectionException(
                "Invalid server initiated stream",
                Http2Parser::PROTOCOL_ERROR
            ));

            return;
        }

        if ($pushId <= $this->lastPushId) {
            $this->handleConnectionException(new Http2ConnectionException(
                "Promised stream ID is not higher than the previous one",
                Http2Parser::PROTOCOL_ERROR
            ));

            return;
        }

        $this->lastPushId = $pushId;

        foreach ($pseudo as $name => $value) {
            if (!isset(Http2Parser::KNOWN_REQUEST_PSEUDO_HEADERS[$name])) {
                $this->handleStreamException(new Http2StreamException(
                    "Invalid pseudo header",
                    $pushId,
                    Http2Parser::PROTOCOL_ERROR
                ));

                return;
            }
        }

        if (!isset($pseudo[":method"], $pseudo[":path"], $pseudo[":scheme"], $pseudo[":authority"])
            || isset($headers["connection"])
            || $pseudo[":path"] === ''
            || (isset($headers["te"]) && \implode($headers["te"]) !== "trailers")
        ) {
            $this->handleStreamException(new Http2StreamException(
                "Invalid header values",
                $pushId,
                Http2Parser::PROTOCOL_ERROR
            ));

            return;
        }

        $method = $pseudo[":method"];
        $target = $pseudo[":path"];
        $scheme = $pseudo[":scheme"];
        $host = $pseudo[":authority"];
        $query = null;

        if ($method !== 'GET' && $method !== 'HEAD') {
            $this->handleStreamException(new Http2StreamException(
                "Pushed request method must be a safe method",
                $pushId,
                Http2Parser::PROTOCOL_ERROR
            ));

            return;
        }

        if (!\preg_match("#^([A-Z\d.\-]+|\[[\d:]+])(?::([1-9]\d*))?$#iD", $host, $matches)) {
            $this->handleStreamException(new Http2StreamException(
                "Invalid pushed authority (host) name",
                $pushId,
                Http2Parser::PROTOCOL_ERROR
            ));

            return;
        }

        $address = $this->socket->getRemoteAddress();

        $host = $matches[1];
        $port = isset($matches[2]) ? (int) $matches[2] : match (true) {
            $address instanceof InternetAddress => $address->getPort(),
            default => null,
        };

        if (!isset($this->streams[$streamId])) {
            $this->handleStreamException(new Http2StreamException(
                "Parent stream {$streamId} is no longer open",
                $pushId,
                Http2Parser::CANCEL
            ));

            return;
        }

        if ($this->pushedStreams >= self::MAX_CONCURRENT_PUSHES) {
            $this->handleStreamException(new Http2StreamException(
                "Too many concurrent pushed streams",
                $pushId,
                Http2Parser::REFUSED_STREAM
            ));

            return;
        }

        $parentStream = $this->streams[$streamId];
        $parentStream->enableInactivityWatcher();

        if (\strcasecmp($host, $parentStream->request->getUri()->getHost()) !== 0) {
            $this->handleStreamException(new Http2StreamException(
                "Authority does not match original request authority",
                $pushId,
                Http2Parser::PROTOCOL_ERROR
            ));

            return;
        }

        if (self::exceedsHeaderSizeLimit($parentStream->request, $pseudo, $headers)) {
            $this->handleStreamException(new Http2StreamException(
                "Pushed request header size limit exceeded",
                $pushId,
                Http2Parser::CANCEL
            ));

            return;
        }

        if ($position = \strpos($target, "#")) {
            $target = \substr($target, 0, $position);
        }

        if ($position = \strpos($target, "?")) {
            $query = \substr($target, $position + 1);
            $target = \substr($target, 0, $position);
        }

        try {
            $uri = NativeUri::fromComponents([
                "scheme" => $scheme,
                "host" => $host,
                "port" => $port,
                "path" => $target,
                "query" => $query,
            ]);
        } catch (\Exception $exception) {
            $this->handleConnectionException(new Http2ConnectionException(
                "Invalid push URI: " . $exception->getMessage(),
                Http2Parser::PROTOCOL_ERROR
            ));

            return;
        }

        $request = new Request($uri, $method);

        try {
            $request->setHeaders($headers);
        } catch (InvalidHeaderException|\TypeError $exception) { // TypeError for a numeric field name.
            $this->handleStreamException(new Http2StreamException(
                "Invalid header field in pushed request",
                $pushId,
                Http2Parser::PROTOCOL_ERROR,
                $exception
            ));

            return;
        }

        $request->setProtocolVersions(['2']);
        $request->setPushHandler($parentStream->request->getPushHandler());
        $request->setHeaderSizeLimit($parentStream->request->getHeaderSizeLimit());
        $request->setBodySizeLimit($parentStream->request->getBodySizeLimit());
        $request->setInactivityTimeout($parentStream->request->getInactivityTimeout());
        $request->setTransferTimeout($parentStream->request->getTransferTimeout());

        foreach ($parentStream->request->getEventListeners() as $eventListener) {
            $request->addEventListener($eventListener);
        }

        $onTimeout = fn (TimeoutException $exception) => $this->handleStreamTimeout($pushId, $exception);

        $stream = new Http2Stream(
            $pushId,
            $request,
            HttpStream::fromStream(
                $parentStream->stream,
                static function () {
                    throw new \Error('Calling Stream::request() on a pushed request is forbidden');
                },
                static function () {
                    // nothing to do
                }
            ),
            $parentStream->requestCancellation, // A push may outlive its parent stream.
            $this->createStreamTransferWatcher($onTimeout, $request->getTransferTimeout()),
            $this->createStreamInactivityWatcher($onTimeout, $request->getInactivityTimeout()),
            self::DEFAULT_WINDOW_SIZE,
            0,
        );

        events()->requestStart($request);
        events()->push($request);
        events()->requestHeaderStart($request, $stream->stream);
        events()->requestHeaderEnd($request, $stream->stream);
        events()->requestBodyStart($request, $stream->stream);
        events()->requestBodyEnd($request, $stream->stream);

        \assert($stream->pendingResponse !== null && $stream->trailers !== null);

        $future = $stream->pendingResponse->getFuture();

        $future
            ->map(function (Response $response) use ($request) {
                $trailers = $response->getTrailers();
                $trailers->map(fn () => events()->requestEnd($request, $response))->ignore();
                $trailers->catch(fn (\Throwable $exception) => events()->requestFailed($request, $exception))->ignore();
            })
            ->catch(fn (\Throwable $exception) => events()->requestFailed($request, $exception))
            ->ignore();

        $stream->dependency = $streamId;
        $stream->ended = true; // Nothing may be sent on a pushed stream.

        $this->streams[$pushId] = $stream;
        $this->pushedStreams++;

        $stream->requestHeaderCompletion->complete();
        $stream->requestBodyCompletion->complete();

        // The handler may refuse the push by throwing, or may not care about the response.
        $future->ignore();

        $onPush = $request->getPushHandler();

        if ($onPush === null) {
            $this->handleStreamException(new Http2StreamException(
                "Push promise refused",
                $pushId,
                Http2Parser::CANCEL
            ));

            return;
        }

        $cancellation = $stream->cancellation;
        $cancellationId = $cancellation->subscribe($this->releaseStream($pushId, ?, false));

        $stream->trailers->getFuture()
            ->finally(static fn () => $cancellation->unsubscribe($cancellationId))
            ->ignore();

        // The push may be complete or reset by the time the handler runs; the future then has the outcome.
        Loop::queue(function () use ($pushId, $onPush, $request, $future): void {
            try {
                $onPush($request, $future);
            } catch (\Throwable $exception) {
                $this->releaseStream($pushId, new CancelledException($exception), false);

                if (!$exception instanceof HttpException
                    && !$exception instanceof StreamException
                    && !$exception instanceof CancelledException
                ) {
                    throw $exception;
                }
            }
        });
    }

    public function handlePriority(int $streamId, int $parentId, int $weight): void
    {
        $stream = $this->streams[$streamId] ?? null;
        if (!$stream) {
            return;
        }

        $stream->dependency = $parentId;
        $stream->weight = $weight;
    }

    public function handleStreamReset(int $streamId, int $errorCode): void
    {
        if (!isset($this->streams[$streamId])) {
            return;
        }

        $message = match ($errorCode) {
            Http2Parser::GRACEFUL_SHUTDOWN => 'Graceful shutdown',
            Http2Parser::PROTOCOL_ERROR => 'Protocol error',
            Http2Parser::INTERNAL_ERROR => 'Internal error',
            Http2Parser::FLOW_CONTROL_ERROR => 'Flow control error',
            Http2Parser::SETTINGS_TIMEOUT => 'Settings timeout',
            Http2Parser::STREAM_CLOSED => 'Stream closed',
            Http2Parser::FRAME_SIZE_ERROR => 'Frame size error',
            Http2Parser::REFUSED_STREAM => 'Stream refused',
            Http2Parser::CANCEL => 'Stream cancelled',
            Http2Parser::COMPRESSION_ERROR => 'Compression error',
            Http2Parser::CONNECT_ERROR => 'Connect error',
            Http2Parser::ENHANCE_YOUR_CALM => 'Enhance your calm',
            Http2Parser::INADEQUATE_SECURITY => 'Inadequate security',
            Http2Parser::HTTP_1_1_REQUIRED => 'HTTP/1.1 required',
            default => 'Unknown error' . $errorCode
        };

        $exception = new Http2StreamException("Stream closed by server: $message", $streamId, $errorCode);

        $this->releaseStream(
            $streamId,
            new SocketException($exception->getMessage(), $errorCode, $exception),
            unprocessed: $errorCode === Http2Parser::REFUSED_STREAM,
            reset: false,
        );
    }

    public function handleStreamException(Http2StreamException $exception): void
    {
        $id = $exception->getStreamId();
        $code = $exception->getCode();

        if (!isset($this->streams[$id])) {
            if (($id & 1) === 0) {
                // A push rejected before it got a stream: without a reset the server would still send the response.
                $this->writeControlFrame(Http2Parser::RST_STREAM, stream: $id, data: \pack("N", $code));
            }

            return;
        }

        $exception = new SocketException($exception->getMessage(), $code, $exception);

        $this->releaseStream($id, $exception, $code === Http2Parser::REFUSED_STREAM);
    }

    public function handleConnectionException(Http2ConnectionException $exception): void
    {
        $this->shutdown(new SocketException($exception->getMessage(), $exception->getCode(), $exception));
    }

    public function handlePadding(int $streamId, int $length): void
    {
        $this->serverWindow -= $length;
        $this->increaseConnectionWindow();

        $stream = $this->streams[$streamId] ?? null;
        if (!$stream) {
            return;
        }

        $stream->serverWindow -= $length;
        $this->increaseStreamWindow($stream);
    }

    public function handleData(int $streamId, string $data): void
    {
        $length = \strlen($data);

        $this->serverWindow -= $length;

        $this->increaseConnectionWindow();

        $stream = $this->streams[$streamId] ?? null;
        if (!$stream) {
            return;
        }

        if ($stream->pendingResponse === null) {
            $stream->disableInactivityWatcher();
        } else {
            $stream->enableInactivityWatcher(); // Nobody can read the data before the response is delivered.
        }

        if ($stream->responsePending || !$stream->body) {
            $this->handleStreamException(new Http2StreamException(
                "Stream headers not complete or body already complete",
                $streamId,
                Http2Parser::PROTOCOL_ERROR
            ));

            return;
        }

        $stream->serverWindow -= $length;
        $stream->received += $length;
        $stream->bufferSize += $length;

        if ($stream->request->getBodySizeLimit() > 0 && $stream->received > $stream->request->getBodySizeLimit()) {
            $this->handleStreamException(new Http2StreamException(
                "Body size limit exceeded",
                $streamId,
                Http2Parser::CANCEL
            ));

            return;
        }

        if ($stream->expectedLength !== null && $stream->received > $stream->expectedLength) {
            $this->handleStreamException(new Http2StreamException(
                "Body size exceeded content-length in header",
                $streamId,
                Http2Parser::CANCEL
            ));

            return;
        }

        $response = $stream->response;
        \assert($response !== null);

        if (!$stream->bodyStarted) {
            $stream->bodyStarted = true;
            events()->responseBodyStart($stream->request, $stream->stream, $response);
        }

        events()->responseBodyProgress($stream->request, $stream->stream, $response);

        $stream->body?->pushAsync($data)->map(function () use ($streamId, $length): void {
            $stream = $this->streams[$streamId] ?? null;
            // Stream may have closed while waiting for body data to be consumed.
            if (!$stream) {
                return;
            }

            $stream->bufferSize -= $length;
            if ($stream->bufferSize === 0) {
                $stream->enableInactivityWatcher();
            }

            $this->increaseStreamWindow($stream);
        })->ignore();
    }

    public function handleSettings(array $settings): void
    {
        foreach ($settings as $setting => $value) {
            $this->applySetting($setting, $value);

            if ($this->closing) {
                return; // The value was invalid.
            }
        }

        $this->writeControlFrame(Http2Parser::SETTINGS, Http2Parser::ACK);

        if ($this->settings) {
            $this->initialized = true;
            $this->settings->complete($this->remainingStreams);
            $this->settings = null;
        }
    }

    public function handleStreamEnd(int $streamId): void
    {
        $stream = $this->streams[$streamId] ?? null;
        if (!$stream) {
            return;
        }

        if ($stream->responsePending) {
            $this->handleStreamException(new Http2StreamException(
                "Stream ended before the response headers",
                $streamId,
                Http2Parser::PROTOCOL_ERROR
            ));

            return;
        }

        if ($stream->expectedLength !== null && $stream->received !== $stream->expectedLength) {
            $this->handleStreamException(new Http2StreamException(
                "Body length does not match content-length header",
                $streamId,
                Http2Parser::PROTOCOL_ERROR
            ));

            return;
        }

        \assert($stream->body !== null);

        $stream->body->complete();
        $stream->body = null;

        $response = $stream->response;
        \assert($response !== null);

        if (EventInvoker::getPhase($stream->request) === Phase::ResponseHeaders) {
            events()->responseBodyStart($stream->request, $stream->stream, $response);
        }

        \assert($stream->response !== null);
        events()->responseBodyEnd($stream->request, $stream->stream, $response);

        // Trailers may have been received in handleHeaders(); if not, resolve with an empty set of trailers.
        if ($stream->trailers !== null) {
            $trailers = $stream->trailers;
            $stream->trailers = null;
            $trailers->complete(new Trailers([]));
        }

        $this->releaseStream($streamId, null, false);
    }

    public function isIdle(): bool
    {
        return empty($this->streams) && $this->reservedStreams === 0;
    }

    public function reserveStream(): void
    {
        if ($this->shutdown !== null || $this->hasWriteError || $this->hasTimeout) {
            throw new \Error("Can't reserve stream after shutdown started");
        }

        --$this->remainingStreams;
        ++$this->reservedStreams;
    }

    public function unreserveStream(): void
    {
        ++$this->remainingStreams;
        --$this->reservedStreams;

        \assert($this->remainingStreams <= $this->concurrentStreamLimit);
    }

    public function getRemainingStreams(): int
    {
        if ($this->shutdown !== null || $this->hasWriteError || $this->hasTimeout) {
            return 0;
        }

        return $this->remainingStreams;
    }

    public function request(Request $request, Cancellation $cancellation, Stream $stream): Response
    {
        try {
            if ($this->shutdown !== null) {
                throw new SocketException(\sprintf(
                    "Connection from '%s' to '%s' has already been shut down",
                    $this->socket->getLocalAddress()->toString(),
                    $this->socket->getRemoteAddress()->toString()
                ));
            }

            if ($this->hasTimeout) {
                $pong = $this->ping();

                if ($this->pongWatcher !== null) {
                    Loop::reference($this->pongWatcher);
                }

                if (!$pong->await($cancellation)) {
                    throw $this->makeMissedPongException();
                }
            }

            RequestNormalizer::normalizeRequest($request);

            if ($request->getMethod() === 'CONNECT') {
                throw new HttpException("CONNECT requests are currently not supported on HTTP/2");
            }

            // Remove defunct HTTP/1.x headers.
            $request->removeHeader('host');
            $request->removeHeader('connection');
            $request->removeHeader('keep-alive');
            $request->removeHeader('transfer-encoding');
            $request->removeHeader('upgrade');

            $request->setProtocolVersions(['2']);

            if ($this->socket->isClosed()) {
                throw new SocketException(\sprintf(
                    "Socket to '%s' closed before the request could be sent",
                    $this->socket->getRemoteAddress()->toString()
                ));
            }
        } catch (\Throwable $exception) {
            $this->unreserveStream();

            throw $this->wrapException($exception, "Request initialization failed");
        }

        if ($this->socket instanceof ResourceStream) {
            $this->socket->reference();
        }

        $streamId = null;
        $pending = new DeferredCancellation();
        $onTimeout = function (TimeoutException $exception) use (&$streamId, $pending): void {
            if ($streamId === null) {
                $pending->cancel($exception);
            } else {
                $this->handleStreamTimeout($streamId, $exception);
            }
        };

        $transferWatcher = $this->createStreamTransferWatcher($onTimeout, $request->getTransferTimeout());
        $inactivityWatcher = $this->createStreamInactivityWatcher($onTimeout, $request->getInactivityTimeout());

        $pendingId = \spl_object_id($pending);
        $this->pendingRequests[$pendingId] = $pending;

        try {
            events()->requestHeaderStart($request, $stream);

            $readCancellation = new CompositeCancellation($cancellation, $pending->getCancellation());

            [$body, $chunk] = async(static function () use ($request, $readCancellation): array {
                $body = $request->getBody()->getContent();

                return [$body, $body->read($readCancellation)];
            })->await($readCancellation);

            $headers = $this->generateHeaders($request);

            if ($this->shutdown !== null) {
                throw $this->makeDefaultShutdownReason();
            }
        } catch (\Throwable $exception) {
            unset($this->pendingRequests[$pendingId]);

            foreach ([$transferWatcher, $inactivityWatcher] as $watcher) {
                if ($watcher !== null) {
                    Loop::cancel($watcher);
                }
            }

            $this->unreserveStream();
            $this->unreferenceIdleSocket();

            if ($this->shutdown !== null) {
                events()->requestRejected($request); // Nothing was sent, so the request can safely be retried.
            }

            if ($exception instanceof CancelledException
                && $pending->isCancelled()
                && $exception->getPrevious() instanceof HttpException
            ) {
                $exception = $exception->getPrevious();
            }

            throw $this->wrapException($exception, "Failed to prepare the request");
        }

        unset($this->pendingRequests[$pendingId]);

        // Assign a stream ID just before sending the first frame so another request cannot send a frame with
        // a higher ID prior to the initial frame of this stream. Nothing may suspend until the headers are queued.
        $streamId = $this->streamId += 2; // Client streams should be odd-numbered, starting at 1.

        $this->streams[$streamId] = $http2stream = new Http2Stream(
            id: $streamId,
            request: $request,
            stream: $stream,
            requestCancellation: $cancellation,
            transferWatcher: $transferWatcher,
            inactivityWatcher: $inactivityWatcher,
            serverWindow: self::DEFAULT_WINDOW_SIZE,
            clientWindow: $this->initialWindowSize,
        );

        $cancellation = $http2stream->cancellation; // Use CompositeCancellation from Http2Stream.

        $cancellationId = $cancellation->subscribe($this->releaseStream($streamId, ?, false));

        \assert($http2stream->pendingResponse !== null);
        $responseFuture = $http2stream->pendingResponse->getFuture();

        \assert($http2stream->trailers !== null);
        $http2stream->trailers->getFuture()
            ->finally(static fn () => $cancellation->unsubscribe($cancellationId))
            ->ignore();

        $http2stream->ended = $chunk === null;
        $headersWritten = $this->writeHeaders($http2stream, $this->hpack->encode($headers));

        async(function () use ($request, $stream, $http2stream, $cancellation, $body, $chunk, $headersWritten): void {
            $headersWritten->await();

            $http2stream->requestHeaderCompletion->complete();

            events()->requestHeaderEnd($request, $stream);

            events()->requestBodyStart($request, $stream);

            if ($chunk === null) {
                $http2stream->requestBodyCompletion->complete();
            } else {
                $writeFuture = Future::complete();
                do {
                    // A body does not have to react to the cancellation, so it may still deliver a chunk.
                    $cancellation->throwIfRequested();

                    // Wait for prior write to complete if we've buffered too much of the request body.
                    if (\strlen($http2stream->requestBodyBuffer) >= self::DEFAULT_MAX_FRAME_SIZE) {
                        $writeFuture->await($cancellation);
                    }

                    $writeFuture = $this->writeData($http2stream, $chunk);
                    $writeFuture->ignore(); // Replaced by the next write without being awaited.
                    events()->requestBodyProgress($request, $stream);

                    $chunk = $body->read($cancellation);
                } while ($chunk !== null);

                $http2stream->requestBodyCompletion->complete();

                $writeFuture->await($cancellation);
                $this->writeBufferedData($http2stream)->await($cancellation);
            }

            events()->requestBodyEnd($request, $stream);
        })->catch(function (\Throwable $exception) use ($http2stream, $cancellation, $cancellationId): void {
            $cancellation->unsubscribe($cancellationId);

            $exception = $this->wrapException(
                $exception,
                "Failed to write request (stream {$http2stream->id}) to socket",
            );

            if (!$http2stream->requestHeaderCompletion->isComplete()) {
                $http2stream->requestHeaderCompletion->error($exception);
            }

            if (!$http2stream->requestBodyCompletion->isComplete()) {
                $http2stream->requestBodyCompletion->error($exception);
            }

            $this->releaseStream($http2stream->id, $exception, false);
        })->ignore();

        if ($streamId >= self::MAX_STREAM_ID) {
            // No IDs are left: finish the open streams, then close the connection.
            $this->shutdown(new SocketException("All stream IDs of the connection are used"), $streamId);
        }

        return $responseFuture->await();
    }

    public function isClosed(): bool
    {
        return $this->shutdown !== null || $this->socket->isClosed();
    }

    private function runReadFiber(): void
    {
        $parser = new Http2Parser($this, $this->hpack, headerSizeLimit: self::MAX_HEADER_SIZE);

        try {
            $this->frameQueue->push(Http2Parser::PREFACE);

            $this->writeFrame(
                type: Http2Parser::SETTINGS,
                data: \pack(
                    "nNnNnNnN",
                    Http2Parser::ENABLE_PUSH,
                    1,
                    Http2Parser::MAX_CONCURRENT_STREAMS,
                    self::MAX_CONCURRENT_PUSHES,
                    Http2Parser::INITIAL_WINDOW_SIZE,
                    self::DEFAULT_WINDOW_SIZE,
                    Http2Parser::MAX_FRAME_SIZE,
                    self::DEFAULT_MAX_FRAME_SIZE
                )
            )->await();

            while (null !== $chunk = $this->socket->read()) {
                $this->receivedSincePing = true;
                $parser->push($chunk);

                if ($this->controlBatches !== []) {
                    // A direct read can return the next chunk without suspending; let the write fiber send the replies
                    // to this chunk first, so only replies the server does not take count toward the limit.
                    $suspension = Loop::getSuspension();
                    Loop::defer(static fn () => $suspension->resume());
                    $suspension->suspend();
                }
            }
        } catch (\Throwable $exception) {
            $this->shutdown(new SocketException(
                "The HTTP/2 connection from '" . $this->socket->getLocalAddress() . "' to '" . $this->socket->getRemoteAddress() .
                "' closed due to an exception: " . $exception->getMessage(),
                Http2Parser::INTERNAL_ERROR,
                $exception,
            ));
        } finally {
            $parser->cancel();

            $this->cancelPongWatcher(false);

            if ($this->onClose !== null) {
                $onClose = $this->onClose;
                $this->onClose = null;

                foreach ($onClose as $callback) {
                    Loop::queue($callback);
                }
            }

            $this->frameQueue->complete();

            $this->shutdown();
        }
    }

    private function writeFrame(
        int $type,
        int $flags = Http2Parser::NO_FLAG,
        int $stream = 0,
        string $data = ''
    ): Future {
        if ($this->frameQueue->isComplete()) {
            return Future::complete();
        }

        // Control frames queued after this frame must not join a batch that is written before it.
        $this->controlBatchOpen = false;

        return $this->frameQueue->pushAsync(Http2Parser::compileFrame($data, $type, $flags, $stream));
    }

    /**
     * Queues the header block of a request without suspending. END_STREAM is a flag of the HEADERS frame, also if the
     * block continues in CONTINUATION frames.
     */
    private function writeHeaders(Http2Stream $stream, string $headers): Future
    {
        $chunks = \str_split($headers, $this->frameSizeLimit);
        $last = \count($chunks) - 1;
        $future = Future::complete();

        foreach ($chunks as $index => $chunk) {
            $flags = $index === $last ? Http2Parser::END_HEADERS : Http2Parser::NO_FLAG;

            if ($index === 0 && $stream->ended) {
                $flags |= Http2Parser::END_STREAM;
            }

            $future = $this->writeFrame(
                $index === 0 ? Http2Parser::HEADERS : Http2Parser::CONTINUATION,
                $flags,
                $stream->id,
                $chunk,
            );
            $future->ignore();
        }

        return $future;
    }

    /**
     * Queues a control frame sent in reply to the server without awaiting it, so the read fiber never blocks on a
     * server that does not read. The number of such frames not yet written is bounded: past the limit the
     * connection is closed with ENHANCE_YOUR_CALM, like libnghttp2 does on its max_outbound_ack limit.
     */
    private function writeControlFrame(
        int $type,
        int $flags = Http2Parser::NO_FLAG,
        int $stream = 0,
        string $data = ''
    ): void {
        if ($this->frameQueue->isComplete()) {
            return;
        }

        if ($this->queuedControlFrames >= $this->maxQueuedControlFrames) {
            if (!$this->socket->isClosed()) {
                $this->handleConnectionException(new Http2ConnectionException(
                    "Too many queued control frames, the server is not reading",
                    Http2Parser::ENHANCE_YOUR_CALM
                ));

                // The write fiber is stuck on a peer that does not read; closing the socket releases the queue.
                $this->socket->close();
            }

            return;
        }

        ++$this->queuedControlFrames;

        if (!$this->controlBatchOpen) {
            $this->controlBatchOpen = true;
            $this->controlBatches[] = ['', 0];
            $this->frameQueue->pushAsync(null)->ignore();
        }

        $last = \array_key_last($this->controlBatches);
        $this->controlBatches[$last][0] .= Http2Parser::compileFrame($data, $type, $flags, $stream);
        ++$this->controlBatches[$last][1];
    }

    private function applySetting(int $setting, int $value): void
    {
        switch ($setting) {
            case Http2Parser::INITIAL_WINDOW_SIZE:
                if ($value < 0 || $value > 2147483647) { // (1 << 31) - 1
                    $this->handleConnectionException(new Http2ConnectionException(
                        "Invalid window size: {$value}",
                        Http2Parser::FLOW_CONTROL_ERROR
                    ));

                    return;
                }

                $priorWindowSize = $this->initialWindowSize;
                $this->initialWindowSize = $value;
                $difference = $this->initialWindowSize - $priorWindowSize;

                foreach ($this->streams as $stream) {
                    if ($stream->clientWindow + $difference > 2147483647) {
                        $this->handleConnectionException(new Http2ConnectionException(
                            "Initial window size makes a stream window exceed the maximum size",
                            Http2Parser::FLOW_CONTROL_ERROR
                        ));

                        return;
                    }

                    $stream->clientWindow += $difference;
                }

                // Settings ACK should be sent before HEADER or DATA frames.
                if ($difference > 0) {
                    Loop::queue(function (): void {
                        foreach ($this->streams as $stream) {
                            if ($this->clientWindow <= 0) {
                                return;
                            }

                            if ($stream->requestBodyBuffer === '' || $stream->clientWindow <= 0) {
                                continue;
                            }

                            try {
                                $this->writeBufferedData($stream)->await();
                            } catch (\Throwable $exception) {
                                $this->shutdown(new SocketException(
                                    'Failed to write to socket',
                                    Http2Parser::CONNECT_ERROR,
                                    $exception
                                ));
                            }
                        }
                    });
                }

                return;

            case Http2Parser::MAX_FRAME_SIZE:
                if ($value < 1 << 14 || $value >= 1 << 24) {
                    $this->handleConnectionException(new Http2ConnectionException(
                        "Invalid maximum frame size: {$value}",
                        Http2Parser::PROTOCOL_ERROR
                    ));

                    return;
                }

                $this->frameSizeLimit = $value;
                return;

            case Http2Parser::MAX_CONCURRENT_STREAMS:
                if ($value < 0 || $value > 2147483647) { // (1 << 31) - 1
                    $this->handleConnectionException(new Http2ConnectionException(
                        "Invalid concurrent streams value: {$value}",
                        Http2Parser::PROTOCOL_ERROR
                    ));

                    return;
                }

                $priorUsedStreams = $this->concurrentStreamLimit - $this->remainingStreams;

                $this->concurrentStreamLimit = $value;
                $this->remainingStreams = $this->concurrentStreamLimit - $priorUsedStreams;

                \assert($this->remainingStreams <= $this->concurrentStreamLimit);

                return;

            case Http2Parser::HEADER_TABLE_SIZE:
                $this->hpack->resizeEncoderTable($value);
                return;

            case Http2Parser::MAX_HEADER_LIST_SIZE: // TODO Respect this setting from the server
            case Http2Parser::ENABLE_PUSH: // No action needed.
            default: // Unknown setting, ignore (6.5.2).
                return;
        }
    }

    private function writeBufferedData(Http2Stream $stream): Future
    {
        if ($stream->ended) {
            return Future::complete();
        }

        $windowSize = \min($this->clientWindow, $stream->clientWindow);
        $length = \strlen($stream->requestBodyBuffer);

        if ($length === 0 && !$stream->requestBodyCompletion->isComplete()) {
            return Future::complete(); // Nothing to send yet, an empty frame is only needed to end the stream.
        }

        // An empty frame that ends the stream needs no window, which may be negative after a SETTINGS frame.
        if ($length === 0 || $length <= $windowSize) {
            $stream->windowSizeIncrease?->complete();
            $stream->windowSizeIncrease = null;

            $this->clientWindow -= $length;
            $stream->clientWindow -= $length;

            if ($length > $this->frameSizeLimit) {
                $chunks = \str_split($stream->requestBodyBuffer, $this->frameSizeLimit);
                \assert($chunks !== false);

                $stream->requestBodyBuffer = \array_pop($chunks);

                foreach ($chunks as $chunk) {
                    $this->writeFrame(Http2Parser::DATA, Http2Parser::NO_FLAG, $stream->id, $chunk)->ignore();
                }
            }

            if ($stream->requestBodyCompletion->isComplete()) {
                $future = $this->writeFrame(
                    Http2Parser::DATA,
                    Http2Parser::END_STREAM,
                    $stream->id,
                    $stream->requestBodyBuffer
                );

                $stream->ended = true;
            } else {
                $future = $this->writeFrame(
                    Http2Parser::DATA,
                    Http2Parser::NO_FLAG,
                    $stream->id,
                    $stream->requestBodyBuffer
                );
            }

            $stream->requestBodyBuffer = "";
            $stream->enableInactivityWatcher();

            return $future;
        }

        if ($windowSize > 0) {
            // Read next body chunk if less than 8192 bytes will remain in the buffer
            if ($length - 8192 < $windowSize && $stream->windowSizeIncrease) {
                $stream->windowSizeIncrease->complete();
                $stream->windowSizeIncrease = null;
            }

            $data = $stream->requestBodyBuffer;
            $end = $windowSize - $this->frameSizeLimit;

            $stream->clientWindow -= $windowSize;
            $this->clientWindow -= $windowSize;

            for ($off = 0; $off < $end; $off += $this->frameSizeLimit) {
                $this->writeFrame(
                    Http2Parser::DATA,
                    Http2Parser::NO_FLAG,
                    $stream->id,
                    \substr($data, $off, $this->frameSizeLimit)
                )->ignore();
            }

            $future = $this->writeFrame(
                Http2Parser::DATA,
                Http2Parser::NO_FLAG,
                $stream->id,
                \substr($data, $off, $windowSize - $off)
            );

            $stream->requestBodyBuffer = \substr($data, $windowSize);
            $stream->enableInactivityWatcher();

            return $future;
        }

        if ($stream->windowSizeIncrease === null) {
            $stream->windowSizeIncrease = new DeferredFuture;
        }

        return $stream->windowSizeIncrease->getFuture();
    }

    /**
     * @param bool $reset Whether to send RST_STREAM if the stream is not complete; false if the server has reset it.
     */
    private function releaseStream(
        int $streamId,
        ?\Throwable $exception,
        bool $unprocessed,
        bool $reset = true,
    ): void {
        $stream = $this->streams[$streamId] ?? null;
        if (!$stream) {
            return;
        }

        unset($this->streams[$streamId]);

        if ($streamId & 1) { // Client-initiated stream.
            $this->remainingStreams++;
            $this->reservedStreams--;

            \assert($this->remainingStreams <= $this->concurrentStreamLimit);
        } else {
            $this->pushedStreams--;
        }

        if ($stream->responsePending || $stream->body || $stream->trailers) {
            $exception ??= new SocketException(
                \sprintf("Stream %d closed unexpectedly", $streamId),
                Http2Parser::INTERNAL_ERROR
            );

            $exception = $this->wrapException($exception);

            $stream->responsePending = false;
            $stream->pendingResponse?->error($exception);
            $stream->pendingResponse = null;

            $stream->trailers?->error($exception);
            $stream->trailers = null;

            if (!$exception instanceof CancelledException) {
                $exception = new StreamException(
                    'HTTP response did not complete: ' . $exception->getMessage(),
                    previous: $exception,
                );
            }

            $stream->body?->error($exception);
            $stream->body = null;

            if (!$reset) {
                // Both sides are done with the stream, RST_STREAM must not be answered.
            } elseif ($streamId & 1) {
                // Client-initiated stream: bounded by the streams the client opened itself, so a mass cancellation
                // against a healthy server must not count toward the control frame limit.
                $this->writeFrame(
                    Http2Parser::RST_STREAM,
                    Http2Parser::NO_FLAG,
                    $streamId,
                    \pack("N", Http2Parser::CANCEL)
                )->ignore();
            } else {
                // Pushed stream: the server opens these at will, so the reply counts toward the limit.
                $this->writeControlFrame(
                    Http2Parser::RST_STREAM,
                    Http2Parser::NO_FLAG,
                    $streamId,
                    \pack("N", Http2Parser::CANCEL)
                );
            }

            if ($unprocessed) {
                events()->requestRejected($stream->request);
            }
        } elseif (!$stream->ended) {
            // The response is complete but the request is not: the rest of the body will not be sent.
            $this->writeFrame(
                Http2Parser::RST_STREAM,
                Http2Parser::NO_FLAG,
                $streamId,
                \pack("N", Http2Parser::CANCEL)
            )->ignore();
        }

        // Nothing may be sent on the stream from here on, also if the request body still delivers data.
        $stream->ended = true;
        $stream->requestBodyBuffer = '';

        if ($stream->pendingResponse === null) {
            $stream->stopTimeouts();
        } else {
            $stream->enableInactivityWatcher();
            $this->undelivered[$streamId] = [
                $stream,
                $stream->requestCancellation->subscribe(
                    fn (CancelledException $exception) => $this->deliverResponse($stream, $exception),
                ),
            ];
        }

        $stream->cancel();

        if ($this->streams) {
            return;
        }

        if ($this->shutdown !== null) {
            if (!$this->closing) { // Otherwise shutdown() closes the socket once the GOAWAY frame is written.
                $this->socket->close();
            }

            return;
        }

        $this->unreferenceIdleSocket();
    }

    private function unreferenceIdleSocket(): void
    {
        if (!$this->streams && !$this->pendingRequests && !$this->undelivered && $this->socket instanceof ResourceStream) {
            $this->socket->unreference();
        }
    }

    /**
     * @return Future<bool> Resolved with true if a pong is received within the timeout, false if none is received.
     */
    private function ping(): Future
    {
        if ($this->onClose === null) {
            return Future::complete(false);
        }

        if ($this->pongDeferred !== null) {
            return $this->pongDeferred->getFuture();
        }

        $this->pongDeferred = $deferred = new DeferredFuture;
        $this->receivedSincePing = false;
        $this->pongWatcher = Loop::delay($this->pongTimeout, $this->handlePongTimeout(...));

        // Does not keep the loop running, unless a request waits for the result.
        Loop::unreference($this->pongWatcher);

        $this->writeFrame(Http2Parser::PING, data: $this->counter = \str_increment($this->counter))->ignore();

        return $deferred->getFuture();
    }

    private function handlePongTimeout(): void
    {
        if ($this->receivedSincePing) {
            // The reply may be queued behind response data on a slow connection.
            $this->cancelPongWatcher(true);
            $this->clearTimeout();

            return;
        }

        $this->cancelPongWatcher(false);
        $this->shutdown($this->makeMissedPongException());
    }

    private function makeMissedPongException(): SocketException
    {
        return new SocketException(\sprintf(
            "Socket to '%s' missed responding to PINGs",
            $this->socket->getRemoteAddress()->toString()
        ));
    }

    private function cancelPongWatcher(bool $receivedPong): void
    {
        if ($this->pongWatcher !== null) {
            Loop::cancel($this->pongWatcher);
            $this->pongWatcher = null;
        }

        $this->pongDeferred?->complete($receivedPong);
        $this->pongDeferred = null;
    }

    /**
     * May be called again after a GOAWAY of the server: for a lower last ID, or to close the connection while the
     * streams that were allowed to finish are still open.
     *
     * @param HttpException|null $reason Shutdown reason.
     * @param int|null $lastId ID of the last client stream the server processes, null to close the connection.
     */
    private function shutdown(?HttpException $reason = null, ?int $lastId = null): void
    {
        if ($this->closing) {
            return;
        }

        if ($this->settings !== null) {
            $message = "Connection closed before HTTP/2 settings could be received";
            $this->settings->error(new SocketException($message, 0, $reason));
            $this->settings = null;
        }

        $previous = $reason?->getPrevious();
        $previous = $previous instanceof Http2ConnectionException ? $previous : null;

        $code = $previous?->getCode() ?? Http2Parser::GRACEFUL_SHUTDOWN;

        $this->shutdown ??= $code;

        foreach ($this->pendingRequests as $pending) {
            $reason ??= $this->makeDefaultShutdownReason();
            $pending->cancel($reason);
        }

        if ($lastId === null) {
            $this->closing = true;

            $message = match ($code) {
                Http2Parser::PROTOCOL_ERROR,
                Http2Parser::FLOW_CONTROL_ERROR,
                Http2Parser::FRAME_SIZE_ERROR,
                Http2Parser::COMPRESSION_ERROR,
                Http2Parser::SETTINGS_TIMEOUT,
                Http2Parser::ENHANCE_YOUR_CALM => $previous?->getMessage(),
                default => null,
            };

            $goAwayWritten = $this->writeFrame(Http2Parser::GOAWAY, data: \pack('NN', 0, $code) . $message);
            $goAwayWritten->ignore();

            foreach ($this->streams as $id => $stream) {
                $reason ??= $this->makeDefaultShutdownReason();
                $this->releaseStream($id, $reason, unprocessed: false);
            }

            $this->closeSocketAfter($goAwayWritten);

            return;
        }

        foreach ($this->streams as $id => $stream) {
            if ($id <= $lastId || ($id & 1) === 0) {
                continue; // The last ID is about the streams of the client, pushed streams are not affected.
            }

            $reason ??= $this->makeDefaultShutdownReason();
            $this->releaseStream($id, $reason, unprocessed: true);
        }

        if (!$this->streams) {
            $this->socket->close();
        }
    }

    /** Closes the socket once the frame is written, or after a timeout if the server does not read. */
    private function closeSocketAfter(Future $written): void
    {
        $socket = $this->socket;

        if ($socket->isClosed()) {
            return;
        }

        async(static function () use ($socket, $written): void {
            try {
                $written->await(new TimeoutCancellation(self::GOAWAY_TIMEOUT));
            } catch (\Throwable) {
                // Closing anyway.
            } finally {
                $socket->close();
            }
        })->ignore();
    }

    private function makeDefaultShutdownReason(): SocketException
    {
        return new SocketException(
            "The HTTP/2 connection from '" . $this->socket->getLocalAddress() . "' to '"
            . $this->socket->getRemoteAddress() . "' closed unexpectedly",
            Http2Parser::INTERNAL_ERROR,
        );
    }

    /**
     * @psalm-return list<list{string, string}>
     *
     * @throws InvalidRequestException
     */
    private function generateHeaders(Request $request): array
    {
        $uri = $request->getUri();
        $path = normalizeRequestPathWithQuery($request);

        $authority = $uri->getHost();
        if ($port = $uri->getPort()) {
            $authority .= ':' . $port;
        }

        $headers = [
            [":authority", $authority],
            [":path", $path],
            [":scheme", $uri->getScheme()],
            [":method", $request->getMethod()],
        ];

        foreach ($request->getHeaders() as $field => $values) {
            foreach ($values as $value) {
                if ($field === 'te' && $value !== 'trailers') {
                    continue;
                }

                $headers[] = [$field, $value];
            }
        }

        return $headers;
    }

    private function writeData(Http2Stream $stream, string $data): Future
    {
        $stream->requestBodyBuffer .= $data;

        return $this->writeBufferedData($stream);
    }

    private function increaseConnectionWindow(): void
    {
        $increase = 0;

        while ($this->serverWindow <= self::MINIMUM_WINDOW) {
            $this->serverWindow += self::WINDOW_INCREMENT;
            $increase += self::WINDOW_INCREMENT;
        }

        if ($increase > 0) {
            $this->writeFrame(Http2Parser::WINDOW_UPDATE, data: \pack("N", self::WINDOW_INCREMENT))->ignore();
        }
    }

    private function increaseStreamWindow(Http2Stream $stream): void
    {
        $minWindow = \min($stream->request->getBodySizeLimit(), self::MINIMUM_WINDOW);
        $increase = 0;

        while (($stream->serverWindow + $stream->bufferSize) <= $minWindow) {
            $stream->serverWindow += self::WINDOW_INCREMENT;
            $increase += self::WINDOW_INCREMENT;
        }

        if ($increase > 0) {
            $this->writeFrame(
                Http2Parser::WINDOW_UPDATE,
                Http2Parser::NO_FLAG,
                $stream->id,
                \pack("N", self::WINDOW_INCREMENT)
            )->ignore();
        }
    }

    /** @param \Closure(TimeoutException):void $onTimeout */
    private function createStreamInactivityWatcher(\Closure $onTimeout, float $timeout): ?string
    {
        return $this->createStreamTimeoutWatcher(
            $onTimeout,
            $timeout,
            "Inactivity timeout exceeded, more than {$timeout} seconds elapsed from last data received",
        );
    }

    /** @param \Closure(TimeoutException):void $onTimeout */
    private function createStreamTransferWatcher(\Closure $onTimeout, float $timeout): ?string
    {
        return $this->createStreamTimeoutWatcher(
            $onTimeout,
            $timeout,
            "Allowed transfer timeout exceeded, took longer than {$timeout} s",
        );
    }

    /** @param \Closure(TimeoutException):void $onTimeout */
    private function createStreamTimeoutWatcher(\Closure $onTimeout, float $timeout, string $message): ?string
    {
        if ($timeout <= 0) {
            return null;
        }

        $watcher = Loop::delay($timeout, static fn () => $onTimeout(new TimeoutException($message)));

        Loop::unreference($watcher);

        return $watcher;
    }

    private function handleStreamTimeout(int $streamId, TimeoutException $exception): void
    {
        if (isset($this->undelivered[$streamId])) {
            $this->deliverResponse($this->undelivered[$streamId][0], $exception);

            return;
        }

        \assert(isset($this->streams[$streamId]), 'Stream watcher invoked after stream closed');
        $this->releaseStream($streamId, $exception, false);

        if ($this->shutdown === null) {
            // The server may be gone: open no new streams until it answers.
            $this->hasTimeout = true;
            $this->ping();
        }
    }

    private function runWriteFiber(): void
    {
        try {
            $iterator = $this->frameQueue->iterate();

            while ($iterator->continue()) {
                if (!$this->socket->isWritable()) {
                    $this->hasWriteError = true;
                    $iterator->dispose();
                    return;
                }

                $frame = $iterator->getValue();

                if ($frame !== null) {
                    $this->socket->write($frame);

                    continue;
                }

                [$batch, $frames] = \array_shift($this->controlBatches);

                if ($this->controlBatches === []) {
                    // The batch is being written, so control frames queued from here on start a new one.
                    $this->controlBatchOpen = false;
                }

                try {
                    $this->socket->write($batch);
                } finally {
                    $this->queuedControlFrames -= $frames;
                }
            }
        } catch (\Throwable $exception) {
            $this->hasWriteError = true;

            $this->shutdown(new SocketException(
                "The HTTP/2 connection closed unexpectedly: " . $exception->getMessage(),
                Http2Parser::INTERNAL_ERROR,
                $exception,
            ));
        }
    }

    private function wrapException(\Throwable $exception, ?string $prefix = null): \Throwable
    {
        if ($exception instanceof HttpException || $exception instanceof CancelledException) {
            return $exception;
        }

        $message = $exception->getMessage();
        if ($prefix !== null) {
            $message = "{$prefix}: {$message}";
        }

        return new HttpException($message, 0, $exception);
    }
}
