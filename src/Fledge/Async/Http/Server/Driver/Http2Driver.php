<?php declare(strict_types=1);

namespace Fledge\Async\Http\Server\Driver;

use Fledge\Async\Stream\ReadableIterableStream;
use Fledge\Async\Stream\ReadableStream;
use Fledge\Async\Stream\StreamException;
use Fledge\Async\Stream\WritableStream;
use Fledge\Async\Cancellation;
use Fledge\Async\CancelledException;
use Fledge\Async\DeferredFuture;
use Fledge\Async\DisposedException;
use Fledge\Async\Future;
use Fledge\Async\Http\HPack;
use Fledge\Async\Http\Http2\Http2ConnectionException;
use Fledge\Async\Http\Http2\Http2PaddingProcessor;
use Fledge\Async\Http\Http2\Http2Parser;
use Fledge\Async\Http\Http2\Http2StreamException;
use Fledge\Async\Http\HttpStatus;
use Fledge\Async\Http\InvalidHeaderException;
use Fledge\Async\Http\Server\ClientException;
use Fledge\Async\Http\Server\Driver\Internal\AbstractHttpDriver;
use Fledge\Async\Http\Server\Driver\Internal\Http2Stream;
use Fledge\Async\Http\Server\Driver\Internal\StreamTimeoutTracker;
use Fledge\Async\Http\Server\ErrorHandler;
use Fledge\Async\Http\Server\Push;
use Fledge\Async\Http\Server\Request;
use Fledge\Async\Http\Server\RequestBody;
use Fledge\Async\Http\Server\RequestHandler;
use Fledge\Async\Http\Server\Response;
use Fledge\Async\Http\Server\Trailers;
use Fledge\Async\Queue;
use Fledge\Async\Stream\InternetAddress;
use Fledge\Async\Uri\NativeUri;
use Fledge\Async\Uri\UriSyntaxError;
use Psr\Http\Message\UriInterface as PsrUri;
use Psr\Log\LoggerInterface as PsrLogger;
use Fledge\Loop;
use Fledge\Loop\Durations;
use Time\Duration;
use function Fledge\Async\async;
use function Fledge\Async\Http\formatDateHeader;

final class Http2Driver extends AbstractHttpDriver implements Http2PaddingProcessor
{
    public const DEFAULT_CONCURRENT_STREAM_LIMIT = 100;

    /** Stream behavior window interval in seconds. */
    private const STREAM_BEHAVIOR_WINDOW = 10;
    /** Ratio of normally released streams to exceptionally released which must be exceeded to automatically
     * disconnect the client.*/
    private const RESET_STREAM_RATIO = 0.25;
    /** Number of streams released within the behavior window for the reset ratio to be applicable. */
    private const STREAM_BEHAVIOR_THRESHOLD = 10;
    /** Number of streams reset by the server to remember, for frames that were already on their way. */
    private const RESET_STREAM_MEMORY = 128;

    /** Number of pings accepted within the ping window, unless a request or response makes progress. */
    private const PING_LIMIT = 5;
    /** Ping window interval in seconds. */
    private const PING_WINDOW = 5;

    private const MAX_WINDOW_SIZE = (1 << 31) - 1;

    /** Origin-form or asterisk-form, without control characters or spaces. */
    private const PATH_REGEX = '/^(?:\/[^\x00-\x20\x7f]*|\*)$/D';
    private const SCHEME_REGEX = '/^[A-Za-z][A-Za-z0-9+.\-]*$/D';

    public const DEFAULT_MAX_FRAME_SIZE = 1 << 14;
    public const DEFAULT_WINDOW_SIZE = (1 << 16) - 1;

    private const MINIMUM_WINDOW = (1 << 15) - 1;
    private const MAX_INCREMENT = (1 << 16) - 1;
    /** Bytes of padding on a stream to collect before returning them in a window update. */
    private const PADDING_CREDIT_THRESHOLD = 1 << 14;
    /** Most bytes of a response body handed to the socket at once. */
    private const MAX_WRITE_SIZE = 1 << 16;
    /** Bytes of a response the client has to make room for before the stream timeout starts again. */
    private const MIN_STREAM_PROGRESS = 1 << 10;
    /** The same for the connection window, on behalf of all streams that wait for it. */
    private const MIN_CONNECTION_PROGRESS = 1 << 14;

    // Headers to take over from original request if present
    private const PUSH_PROMISE_INTERSECT = [
        "accept" => true,
        "accept-charset" => true,
        "accept-encoding" => true,
        "accept-language" => true,
        "authorization" => true,
        "cache-control" => true,
        "cookie" => true,
        "date" => true,
        "host" => true,
        "user-agent" => true,
        "via" => true,
    ];

    private Client $client;
    private ReadableStream $readableStream;
    private WritableStream $writableStream;

    private StreamTimeoutTracker $timeoutTracker;

    private int $serverWindow = self::DEFAULT_WINDOW_SIZE;

    private int $clientWindow = self::DEFAULT_WINDOW_SIZE;

    private int $initialWindowSize = self::DEFAULT_WINDOW_SIZE;

    /** Bytes of connection window received since the timeouts of the streams waiting for it were last restarted. */
    private int $connectionProgress = 0;

    /** @var positive-int */
    private int $maxFrameSize = self::DEFAULT_MAX_FRAME_SIZE;

    private bool $allowsPush;

    /** Number of pushed streams the client allows at the same time. */
    private int $pushLimit = \PHP_INT_MAX;

    /** @var non-negative-int Last used local stream ID. */
    private int $localStreamId = 0;

    /** @var non-negative-int Last used remote stream ID. */
    private int $remoteStreamId = 0;

    /** @var array<int, Http2Stream> */
    private array $streams = [];

    /** @var \WeakMap<Request, int> Map of Request objects to stream IDs. */
    private \WeakMap $streamIdMap;

    /** @var array<int, int> Timestamps of the streams released in the last {@see STREAM_BEHAVIOR_WINDOW} seconds, and of
     *      errors on streams that were not open.
     */
    private array $releasedStreams = [];

    /** @var array<int, int> The part of {@see $releasedStreams} that is due to an exception (such as the client resetting the
     *      stream or sending an invalid frame).
     */
    private array $exceptionalStreams = [];

    /** @var array<int, int> Timestamps of streams the server reset while the client could still be sending. */
    private array $resetStreams = [];

    /** @var array<string, int> Map of URLs pushed on this connection. */
    private array $pushCache = [];

    /** @var array<int, DeferredFuture> */
    private array $trailerDeferreds = [];

    /** @var array<int, Queue> */
    private array $bodyQueues = [];

    /** @var int Number of streams that may be opened. */
    private int $remainingStreams;

    private bool $stopping = false;

    /** Completes when the connection has been shut down. */
    private ?DeferredFuture $shutdownDeferred = null;

    /** Nothing more is read from the client, so no request body, window update or reset can arrive. */
    private bool $inputEnded = false;

    /** @var array<int, DeferredFuture> Response fibers waiting for window by stream ID, longest waiting first. */
    private array $windowWaiters = [];

    /** @var non-negative-int Number of fibers waiting for the socket to take their bytes. */
    private int $pendingWrites = 0;

    /** Monotonic time in seconds at which the socket last took a write. */
    private int $lastWriteAt = 0;

    /** Monotonic time in seconds at which the last part of a response body was written, or the shutdown began. */
    private int $lastDataAt = 0;

    private ?string $stallWatcher = null;

    /** Number of pings since the start of the ping window, or since the last request data or response frame. */
    private int $pinged = 0;

    /** Monotonic time in seconds. */
    private int $pingWindowStart = 0;

    /** Whether a ping may still postpone the connection timeout; once per request data. */
    private bool $pingExtendsTimeout = true;

    /** The settings being applied came with the upgrade request, so the 101 response has acknowledged them. */
    private bool $settingsAcknowledged = false;

    private readonly HPack $hpack;

    /** Stream timeout in whole seconds. */
    private readonly int $streamTimeout;

    /** Connection timeout in whole seconds. */
    private readonly int $connectionTimeout;

    /**
     * @param Duration|int $streamTimeout Stream timeout, as a `Duration` or in seconds. A `Duration` is rounded up to
     *     whole seconds.
     * @param Duration|int $connectionTimeout Connection timeout, as a `Duration` or in seconds. A `Duration` is
     *     rounded up to whole seconds.
     */
    public function __construct(
        RequestHandler $requestHandler,
        ErrorHandler $errorHandler,
        PsrLogger $logger,
        Duration|int $streamTimeout = self::DEFAULT_STREAM_TIMEOUT,
        Duration|int $connectionTimeout = self::DEFAULT_CONNECTION_TIMEOUT,
        private readonly int $headerSizeLimit = self::DEFAULT_HEADER_SIZE_LIMIT,
        private readonly int $bodySizeLimit = self::DEFAULT_BODY_SIZE_LIMIT,
        private readonly int $concurrentStreamLimit = self::DEFAULT_CONCURRENT_STREAM_LIMIT,
        private readonly bool $pushEnabled = true,
        private readonly ?string $settings = null,
        private readonly int $lowValueFrameLimit = self::DEFAULT_LOW_VALUE_FRAME_LIMIT,
        private readonly int $lowValueFrameWindow = self::DEFAULT_LOW_VALUE_FRAME_WINDOW,
    ) {
        $this->streamTimeout = Durations::toWholeSeconds($streamTimeout);
        $this->connectionTimeout = Durations::toWholeSeconds($connectionTimeout);

        parent::__construct($requestHandler, $errorHandler, $logger);

        if ($lowValueFrameLimit < 1 || $lowValueFrameWindow < 1) {
            throw new \ValueError('The low-value frame limit and window must be positive integers');
        }

        $this->remainingStreams = $concurrentStreamLimit;
        $this->allowsPush = $pushEnabled;

        $this->hpack = new HPack();

        /** @var \WeakMap<Request, int> */
        $this->streamIdMap = new \WeakMap();
    }

    public function handleClient(
        Client $client,
        ReadableStream $readableStream,
        WritableStream $writableStream,
    ): void {
        /** @psalm-suppress RedundantPropertyInitializationCheck */
        \assert(!isset($this->client), "The driver has already been setup");

        $this->client = $client;
        $this->readableStream = $readableStream;
        $this->writableStream = $writableStream;

        $this->timeoutTracker = new StreamTimeoutTracker(
            $this->client,
            self::getTimeoutQueue(),
            $this->connectionTimeout,
            $this->streamTimeout,
            fn () => $this->shutdown(new ClientException($this->client, 'Shutting down connection due to inactivity')),
        );

        $this->processClientInput();
    }

    /**
     * Provide separate functions for Http2Driver initialization:
     * The Http1Driver may still be in process of reading a possible request body.
     * As we want to be able to already start sending HTTP/2 frames before the whole request body has been read,
     * we need to initialize writing early. Hence, we need a separate function for starting reading on the stream.
     */
    public function initializeWriting(
        Client $client,
        WritableStream $writableStream,
    ): void {
        /** @psalm-suppress RedundantPropertyInitializationCheck */
        \assert(!isset($this->client), "The driver has already been setup");

        $this->client = $client;
        $this->writableStream = $writableStream;

        $this->timeoutTracker = new StreamTimeoutTracker(
            $this->client,
            self::getTimeoutQueue(),
            $this->connectionTimeout,
            $this->streamTimeout,
            fn () => $this->shutdown(new ClientException($this->client, 'Shutting down connection due to inactivity')),
        );

        if ($this->settings !== null) {
            try {
                // Before the stream is created, since a response may start before the request body has been read.
                $this->settingsAcknowledged = true;
                (new Http2Parser($this, $this->hpack, $this->settings))->cancel();
                $this->settingsAcknowledged = false;
            } catch (Http2ConnectionException $exception) {
                $this->shutdown(new ClientException(
                    $this->client,
                    "Invalid settings in upgrade request: " . $exception->getMessage(),
                    $exception->getCode(),
                    $exception,
                ), inputEnded: true);

                return;
            }

            // Upgraded connections automatically assume an initial stream with ID 1.
            // No data will be incoming on this stream, so body size of 0.
            $this->createStream(1, 0, Http2Stream::RESERVED | Http2Stream::REMOTE_CLOSED);
            $this->remoteStreamId = \max(1, $this->remoteStreamId);
            $this->remainingStreams--;

            // Initial settings frame, sent immediately for upgraded connections.
            $this->writeFrame(
                \pack(
                    "nNnNnNnN",
                    Http2Parser::INITIAL_WINDOW_SIZE,
                    self::DEFAULT_WINDOW_SIZE,
                    Http2Parser::MAX_CONCURRENT_STREAMS,
                    $this->concurrentStreamLimit,
                    Http2Parser::MAX_HEADER_LIST_SIZE,
                    $this->headerSizeLimit,
                    Http2Parser::MAX_FRAME_SIZE,
                    self::DEFAULT_MAX_FRAME_SIZE
                ),
                Http2Parser::SETTINGS,
                Http2Parser::NO_FLAG
            );
        }
    }

    public function handleClientWithBuffer(string $buffer, ReadableStream $readableStream): void
    {
        /** @psalm-suppress RedundantPropertyInitializationCheck */
        \assert(isset($this->client), "The driver has not been setup");

        $this->readableStream = $readableStream;

        $this->processClientInput($buffer);
    }

    /**
     * Responds to the HTTP/1.1 request that upgraded the connection, on stream 1.
     *
     * @param bool $bodyFollows Whether the HTTP/1.1 driver still has to read the request body. It reports on that with
     *     {@see updateUpgradedRequest()}.
     *
     * @return Future<void> Never fails.
     */
    public function handleUpgradedRequest(Request $request, bool $bodyFollows): Future
    {
        if (!isset($this->streams[1])) {
            return Future::complete(); // Closed during the upgrade.
        }

        $this->streamIdMap[$request] = 1;

        if (!$bodyFollows) {
            $this->updateUpgradedRequest(true);
        }

        return $this->streams[1]->pendingResponse = $this->respond($request);
    }

    /**
     * Keeps the stream timeout of the upgraded request in step with its body, which the HTTP/1.1 driver reads.
     */
    public function updateUpgradedRequest(bool $bodyComplete): void
    {
        if (!isset($this->streams[1])) {
            return;
        }

        // See handleStreamEnd().
        $bodyComplete && $this->streams[1]->pendingWrite === null
            ? $this->timeoutTracker->suspend(1)
            : $this->timeoutTracker->update(1);
    }

    /**
     * Closes the connection after the HTTP/1.1 driver has stopped reading from it. Does nothing if it was closed
     * already.
     */
    public function endUpgradedInput(): void
    {
        $this->shutdown(inputEnded: true);
    }

    private function processClientInput(string $buffer = ""): void
    {
        /** @psalm-suppress RedundantCondition */
        \assert($this->logger->debug(\sprintf(
            "Handling requests from %s #%d using HTTP/2 driver",
            $this->client->getRemoteAddress()->toString(),
            $this->client->getId(),
        )) || true);

        $parser = new Http2Parser(
            $this,
            $this->hpack,
            headerSizeLimit: $this->headerSizeLimit,
            lowValueFrameLimit: $this->lowValueFrameLimit,
            lowValueFrameWindow: $this->lowValueFrameWindow,
        );

        try {
            $parser->push($this->readPreface($buffer));

            while (null !== $chunk = $this->readableStream->read()) {
                $parser->push($chunk);
            }

            $this->shutdown(inputEnded: true);
        } catch (StreamException|Http2ConnectionException $exception) {
            $this->shutdown(new ClientException(
                $this->client,
                "Exception thrown when reading client input: " . $exception->getMessage(),
                $exception->getCode(),
                $exception,
            ), inputEnded: true);
        } finally {
            $parser->cancel();

            if (!$this->stopping) {
                $this->timeoutTracker->close(); // An unexpected exception, so nothing else ends the connection.
            }
        }

        // Another fiber may have started the shutdown and still be waiting for responses.
        $this->shutdownDeferred?->getFuture()->await();
    }

    protected function write(Request $request, Response $response): void
    {
        /** @psalm-suppress RedundantPropertyInitializationCheck */
        \assert(isset($this->client), "The driver has not been setup");

        $streamId = $this->streamIdMap[$request] ?? 1; // Default ID of 1 for upgrade requests.

        if (!isset($this->streams[$streamId])) {
            return; // Client closed the stream or connection.
        }

        if ($streamId & 1) {
            $this->timeoutTracker->update($streamId);
        }

        $stream = $this->streams[$streamId]; // $this->streams[$streamId] may be unset in send().
        $deferred = new DeferredFuture;
        $stream->pendingWrite = $deferred->getFuture();
        $cancellation = $stream->deferredCancellation->getCancellation();

        try {
            $this->send($streamId, $response, $request, $cancellation);
        } finally {
            $deferred->complete();
        }
    }

    /**
     * @return Future<void>
     */
    private function respond(Request $request): Future
    {
        return async(function () use ($request): void {
            try {
                $this->handleRequest($request);
            } catch (ClientException $exception) {
                // The client reset the stream, stalled or disconnected while the handler was reading the body, which
                // has released the stream already, or the handler gave up on the client itself.
                $this->resetStream(
                    $this->streamIdMap[$request] ?? 1,
                    $exception->getCode() ?: Http2Parser::CANCEL,
                    $exception,
                );
            } catch (StreamException) {
                $this->resetStream($this->streamIdMap[$request] ?? 1, Http2Parser::INTERNAL_ERROR);
            } catch (\Throwable $exception) {
                // An unobserved failed future would stop the event loop, and with it the server.
                $this->logger->error(
                    \sprintf(
                        "Unexpected %s with message '%s' thrown from %s:%d when writing a response",
                        $exception::class,
                        $exception->getMessage(),
                        $exception->getFile(),
                        $exception->getLine(),
                    ),
                    ['exception' => $exception],
                );

                $this->resetStream($this->streamIdMap[$request] ?? 1, Http2Parser::INTERNAL_ERROR);
            }
        });
    }

    public function stop(): void
    {
        $this->shutdown();
    }

    public function getPendingRequestCount(): int
    {
        return \count($this->bodyQueues);
    }

    private function send(int $id, Response $response, Request $request, Cancellation $cancellation): void
    {
        $error = $reason = $throwable = null;

        $need = $response->getHeader("content-length");
        $wrote = 0;

        try {
            $status = $response->getStatus();

            if ($status === HttpStatus::NO_CONTENT || $status === HttpStatus::NOT_MODIFIED) {
                $need = null; // There is no body, so the length is not that of this response.
            }

            if ($status < HttpStatus::OK) {
                $response->setStatus(HttpStatus::HTTP_VERSION_NOT_SUPPORTED);
                throw new ClientException(
                    $this->client,
                    "1xx response codes are not supported in HTTP/2",
                    Http2Parser::HTTP_1_1_REQUIRED
                );
            }

            if ($status === HttpStatus::HTTP_VERSION_NOT_SUPPORTED && $response->getHeader("upgrade")) {
                throw new ClientException(
                    $this->client,
                    "Upgrade requests require HTTP/1.1",
                    Http2Parser::HTTP_1_1_REQUIRED
                );
            }

            $headers = [
                ':status' => [$status],
                ...$response->getHeaders(),
                'date' => [formatDateHeader()],
            ];

            // Remove headers that are obsolete in HTTP/2.
            unset(
                $headers["connection"],
                $headers["keep-alive"],
                $headers["proxy-connection"],
                $headers["transfer-encoding"],
                $headers["upgrade"],
            );

            $trailers = $response->getTrailers();

            if ($trailers !== null && !isset($headers["trailer"]) && ($fields = $trailers->getFields())) {
                $headers["trailer"] = [\implode(", ", $fields)];
            }

            foreach ($response->getPushes() as $push) {
                $headers["link"][] = "<{$push->getUri()}>; rel=preload";
                if ($this->allowsPush && $id & 1 && $this->countPushedStreams() < $this->pushLimit) {
                    $this->sendPushPromise($request, $id, $push);

                    if (!isset($this->streams[$id])) {
                        return;
                    }
                }
            }

            $this->writeHeaders($this->encodeHeaders($headers), Http2Parser::HEADERS, 0, $id);

            // Every write and read may suspend, and the stream may be released meanwhile.
            if (!isset($this->streams[$id])) {
                return;
            }

            if ($request->getMethod() === "HEAD") {
                $need = null;
                $this->endStream($id);
            } else {
                $body = $response->getBody();

                while (null !== $chunk = $body->read($cancellation)) {
                    if (!isset($this->streams[$id])) {
                        return;
                    }

                    $wrote += \strlen($chunk);

                    $this->writeData($chunk, $id);

                    if (!isset($this->streams[$id])) {
                        return;
                    }
                }

                $trailers = $trailers?->await($cancellation);

                if (!isset($this->streams[$id])) {
                    return;
                }

                if ($trailers === null || $trailers->getHeaders() === []) {
                    $this->endStream($id);
                } else {
                    $this->writeHeaders(
                        $this->encodeHeaders($trailers->getHeaders()),
                        Http2Parser::HEADERS,
                        Http2Parser::END_STREAM,
                        $id,
                    );
                }
            }
        } catch (ClientException $reason) {
            $error = $reason->getCode() ?: Http2Parser::CANCEL;
        } catch (StreamException|CancelledException) {
            // The response body failed, or the stream or connection is gone and there is nothing left to reset.
            $error = Http2Parser::INTERNAL_ERROR;
        } catch (\Throwable $throwable) {
            $error = Http2Parser::INTERNAL_ERROR; // Rethrown after the cleanup below.
        }

        if (isset($this->streams[$id])) {
            if ($error === null && $need !== null && $wrote !== (int) $need) {
                $error = Http2Parser::INTERNAL_ERROR;
            }

            if ($error !== null) {
                $this->resetStream($id, $error, $reason);
            } elseif ($this->streams[$id]->state & Http2Stream::REMOTE_CLOSED) {
                $this->releaseStream($id);
            }
        }

        if ($throwable !== null) {
            throw $throwable;
        }
    }

    /**
     * Tells the client that the server gives up on a stream. Does nothing if the stream has been released already.
     *
     * @param ClientException|null $reason Set if the client is to blame, which counts toward the limit on resets.
     */
    private function resetStream(int $id, int $error, ?ClientException $reason = null): void
    {
        if (!isset($this->streams[$id])) {
            return;
        }

        if ($error > Http2Parser::HTTP_1_1_REQUIRED) {
            $error = Http2Parser::CANCEL; // The HTTP status of a failure in the body of an upgraded request.
        }

        $this->rememberResetStream($id);
        $this->releaseStream($id, $reason);

        try {
            $this->writeFrame(\pack("N", $error), Http2Parser::RST_STREAM, Http2Parser::NO_FLAG, $id);
        } catch (StreamException) {
            // The connection is gone, so there is nobody left to tell.
        }
    }

    /**
     * Lets complete requests finish and closes the connection.
     *
     * @param bool $inputEnded Nothing more is read from the client. Whatever waits for it fails at once, also if the
     *     shutdown has been started before.
     */
    private function shutdown(?ClientException $reason = null, bool $inputEnded = false): void
    {
        if ($inputEnded) {
            $this->endInput($reason);
        }

        if ($this->stopping) {
            return;
        }

        $this->stopping = true;
        $this->shutdownDeferred = new DeferredFuture;
        $this->lastDataAt = \hrtime()[0];
        $this->closeWhenStalled();

        $previous = $reason?->getPrevious();
        $previous = $previous instanceof Http2ConnectionException ? $previous : null;

        $code = $previous?->getCode() ?? Http2Parser::GRACEFUL_SHUTDOWN;

        try {
            $message = match ($code) {
                Http2Parser::PROTOCOL_ERROR,
                Http2Parser::FLOW_CONTROL_ERROR,
                Http2Parser::FRAME_SIZE_ERROR,
                Http2Parser::COMPRESSION_ERROR,
                Http2Parser::SETTINGS_TIMEOUT,
                Http2Parser::ENHANCE_YOUR_CALM => $previous?->getMessage(),
                default => null,
            };

            $this->writeFrame(
                \pack("NN", $this->remoteStreamId, $code) . $message,
                Http2Parser::GOAWAY,
                Http2Parser::NO_FLAG,
            );

            /** @psalm-suppress RedundantCondition */
            \assert($this->logger->debug(\sprintf(
                "Shutting down HTTP/2 client @ %s #%d; last-id: %d; reason: %s",
                $this->client->getRemoteAddress()->toString(),
                $this->client->getId(),
                $this->remoteStreamId,
                $reason?->getMessage() ?? "undefined",
            )) || true);

            // A response may start a push, so look again after each round.
            while ($futures = $this->getUnfinishedResponses()) {
                Future\await($futures);
            }
        } catch (StreamException) {
            // ignore if no longer writable
        } finally {
            if (!empty($this->streams)) {
                $reason ??= new ClientException($this->client, "Connection closed unexpectedly", Http2Parser::CANCEL);
                foreach ($this->streams as $id => $stream) {
                    $this->releaseStream($id, $reason);
                }
            }

            $this->closeConnection();
            $this->shutdownDeferred->complete();
        }
    }

    /**
     * @return list<Future<void>>
     */
    private function getUnfinishedResponses(): array
    {
        $futures = [];

        foreach ($this->streams as $stream) {
            foreach ([$stream->pendingResponse, $stream->pendingWrite] as $future) {
                if ($future !== null && !$future->isComplete()) {
                    $futures[] = $future;
                }
            }
        }

        return $futures;
    }

    /**
     * Fails everything that waits for the client: unfinished request bodies and responses that need more window.
     */
    private function endInput(?ClientException $reason): void
    {
        if ($this->inputEnded) {
            return;
        }

        $this->inputEnded = true;
        $reason ??= new ClientException($this->client, "Client disconnected", Http2Parser::CANCEL);

        foreach ($this->streams as $id => $stream) {
            if (!($stream->state & Http2Stream::REMOTE_CLOSED)) {
                $this->releaseStream($id, $reason);
            }
        }

        $this->resumeWindowWaiters();
    }

    /**
     * Closes the connection once the client has taken nothing from the socket for the connection timeout. The check
     * runs until all writes are done, or during a shutdown until the connection is closed. A shutdown does not wait
     * longer than that for flow control window either: pushed streams have no timeout of their own.
     */
    private function closeWhenStalled(): void
    {
        $this->stallWatcher ??= Loop::unreference(Loop::repeat(1, function (): void {
            $stalledSince = match (true) {
                $this->pendingWrites > 0 => $this->lastWriteAt,
                $this->stopping && $this->windowWaiters !== [] => $this->lastDataAt,
                default => null,
            };

            if ($stalledSince !== null && \hrtime()[0] - $stalledSince > $this->connectionTimeout) {
                $this->closeConnection();
            } elseif ($this->pendingWrites === 0 && !$this->stopping) {
                $this->cancelStallWatcher();
            }
        }));
    }

    private function cancelStallWatcher(): void
    {
        if ($this->stallWatcher !== null) {
            Loop::cancel($this->stallWatcher);
            $this->stallWatcher = null;
        }
    }

    /**
     * Closes the socket right away. Fibers that are still writing get an exception.
     */
    private function closeConnection(): void
    {
        $this->cancelStallWatcher();
        $this->timeoutTracker->close();

        $this->client->close();

        if (isset($this->readableStream)) { // Not yet set while HTTP/1.1 reads the body of an upgrade request.
            $this->readableStream->close();
        }

        $this->writableStream->close();
    }

    private function countPushedStreams(): int
    {
        return \count(\array_filter(\array_keys($this->streams), static fn (int $id) => !($id & 1)));
    }

    private function sendPushPromise(Request $request, int $streamId, Push $push): void
    {
        $requestUri = $request->getUri();
        $pushUri = $push->getUri();
        $path = $pushUri->getPath();

        if (($path[0] ?? "/") !== "/") { // Relative Path
            $pushUri = $requestUri // Base push URI from original request URI.
                ->withPath($requestUri->getPath() . "/" . $path)
                ->withQuery($pushUri->getQuery());
        }

        if ($pushUri->getAuthority() === '') {
            $pushUri = $pushUri // If push URI did not provide a host, use original request URI.
                ->withHost($requestUri->getHost())
                ->withPort($requestUri->getPort());
        }

        $url = (string) $pushUri;

        if (isset($this->pushCache[$url])) {
            return; // Resource already pushed to this client.
        }

        $this->pushCache[$url] = $streamId;

        $path = $pushUri->getPath();
        if ($query = $pushUri->getQuery()) {
            $path .= "?" . $query;
        }

        $headers = [
            ...\array_intersect_key($request->getHeaders(), self::PUSH_PROMISE_INTERSECT), // Uses only select headers
            ...$push->getHeaders() // Overwrites request headers with those defined in push.
        ];

        // $id is the new stream ID for the pushed response, $streamId is the original request stream ID.
        $id = $this->localStreamId += 2; // Server initiated stream IDs must be even.

        $request = new Request($this->client, "GET", $pushUri, $headers, "", "2");

        // No data will be incoming on this stream.
        $stream = $this->createStream($id, 0, Http2Stream::RESERVED | Http2Stream::REMOTE_CLOSED);

        $this->streamIdMap[$request] = $id;

        $headers = [
            ":authority" => [$pushUri->getAuthority()],
            ":scheme" => [$pushUri->getScheme()],
            ":path" => [$path],
            ":method" => ["GET"],
            ...$headers,
        ];

        $this->writeHeaders(
            \pack("N", $id) . $this->encodeHeaders($headers),
            Http2Parser::PUSH_PROMISE,
            0,
            $streamId
        );

        if (!isset($this->streams[$id])) {
            return; // Reset by the client or disconnected during the write.
        }

        $stream->pendingResponse = $this->respond($request);
    }

    private function writeFrame(string $data, int $type, int $flags, int $stream = 0): void
    {
        $this->writeBytes(Http2Parser::compileFrame($data, $type, $flags, $stream));
    }

    /**
     * All output goes through here, in the order of the calls. Suspends until the socket has taken the bytes.
     */
    private function writeBytes(string $bytes): void
    {
        if ($this->pendingWrites++ === 0) {
            $this->lastWriteAt = \hrtime()[0];
        }

        try {
            $this->writableStream->write($bytes);
        } finally {
            $this->pendingWrites--;
            $this->lastWriteAt = \hrtime()[0];
        }
    }

    /**
     * Writes a part of the response body, in pieces that fit the flow control windows. Only to be called from the
     * fiber of the response, since it waits until everything is written or the stream is released.
     */
    private function writeData(string $data, int $id): void
    {
        \assert(isset($this->streams[$id]), "The stream was closed");

        $stream = $this->streams[$id];
        $length = \strlen($data);
        $offset = $progress = 0;

        if ($id & 1) {
            $this->timeoutTracker->update($id);
        }

        while ($offset < $length) {
            while (0 >= $size = \min(
                $length - $offset,
                $this->clientWindow,
                $stream->clientWindow,
                self::MAX_WRITE_SIZE,
            )) {
                $this->awaitWindow($id);

                if (!isset($this->streams[$id])) {
                    return;
                }
            }

            // This stream has had its turn: it goes to the end of the queue if it has to wait again.
            unset($this->windowWaiters[$id]);

            // Update the windows before writing, since the write may suspend and let another response run.
            $stream->clientWindow -= $size;
            $this->clientWindow -= $size;

            $this->writeDataFrames(\substr($data, $offset, $size), Http2Parser::NO_FLAG, $id);

            if (!isset($this->streams[$id])) {
                return;
            }

            $this->lastDataAt = \hrtime()[0];
            $offset += $size;
            $progress += $size;

            // Not for every byte, or a client could keep the response in memory for as long as it likes.
            if ($id & 1 && ($progress >= self::MIN_STREAM_PROGRESS || $offset === $length)) {
                $this->timeoutTracker->update($id);
                $progress = 0;
            }
        }
    }

    /**
     * Ends the response. The empty DATA frame is not subject to flow control (RFC 9113, section 6.9.1).
     */
    private function endStream(int $id): void
    {
        \assert(isset($this->streams[$id]), "The stream was closed");

        if ($id & 1) {
            $this->timeoutTracker->update($id);
        }

        $this->streams[$id]->state |= Http2Stream::LOCAL_CLOSED;

        $this->writeDataFrames("", Http2Parser::END_STREAM, $id);
    }

    /**
     * Suspends until there may be window for the stream or the stream is released. The caller has to check both.
     */
    private function awaitWindow(int $id): void
    {
        if ($this->inputEnded) {
            throw new ClientException($this->client, "Client disconnected", Http2Parser::CANCEL);
        }

        // A stream that got no window because others were faster is still in the array and keeps its place.
        $this->windowWaiters[$id] = $deferred = new DeferredFuture;
        $deferred->getFuture()->await();
    }

    /**
     * Whether the response only waits because the window of the connection has been used, also by other streams.
     */
    private function isWaitingForConnectionWindow(int $id): bool
    {
        // Also if it has been woken already: until it runs, it is not known whether any window is left for it.
        return isset($this->windowWaiters[$id]) && $this->streams[$id]->clientWindow > 0;
    }

    /**
     * Wakes the responses that can continue. They do the writing themselves, so this never suspends.
     */
    private function resumeWindowWaiters(): void
    {
        foreach ($this->windowWaiters as $id => $deferred) {
            $sendable = $this->clientWindow > 0 && $this->streams[$id]->clientWindow > 0;

            if (($sendable || $this->inputEnded) && !$deferred->isComplete()) {
                $deferred->complete();
            }
        }
    }

    /**
     * Writes all frames at once, so frames of concurrent writers cannot interleave.
     */
    private function writeDataFrames(string $data, int $flags, int $streamId): void
    {
        $frames = "";
        $length = \strlen($data);

        for ($off = 0; $length - $off > $this->maxFrameSize; $off += $this->maxFrameSize) {
            $frames .= Http2Parser::compileFrame(
                \substr($data, $off, $this->maxFrameSize),
                Http2Parser::DATA,
                Http2Parser::NO_FLAG,
                $streamId
            );
        }

        $frames .= Http2Parser::compileFrame(\substr($data, $off), Http2Parser::DATA, $flags, $streamId);

        $this->pinged = 0; // Clients measure the round trip with pings during a transfer.
        $this->writeBytes($frames);
    }

    /**
     * Writes a header block at once. Its frames must not be interleaved with other frames, and blocks must be sent in
     * the order in which they were encoded (RFC 9113, section 4.3), so nothing may suspend between the encoding and
     * this call.
     */
    private function writeHeaders(string $headers, int $type, int $flags, int $id): void
    {
        if ($flags & Http2Parser::END_STREAM) {
            $this->streams[$id]->state |= Http2Stream::LOCAL_CLOSED;
        }

        $frames = "";
        $length = \strlen($headers);

        // Flags other than END_HEADERS belong to the first frame.
        for ($off = 0; $length - $off > $this->maxFrameSize; $off += $this->maxFrameSize) {
            $frames .= Http2Parser::compileFrame(\substr($headers, $off, $this->maxFrameSize), $type, $flags, $id);
            $type = Http2Parser::CONTINUATION;
            $flags = Http2Parser::NO_FLAG;
        }

        $frames .= Http2Parser::compileFrame(\substr($headers, $off), $type, $flags | Http2Parser::END_HEADERS, $id);

        $this->pinged = 0;
        $this->writeBytes($frames);
    }

    private function createStream(int $id, int $bodySizeLimit, int $flags = Http2Stream::OPEN): Http2Stream
    {
        \assert(!isset($this->streams[$id]));

        if ($id & 1) {
            $this->timeoutTracker->insert($id, $this->handleStreamTimeout(...));
        }

        return $this->streams[$id] = new Http2Stream(
            $bodySizeLimit,
            // The receive window is what this server advertised, not the peer's INITIAL_WINDOW_SIZE setting.
            self::DEFAULT_WINDOW_SIZE,
            $this->initialWindowSize,
            $flags,
        );
    }

    private function handleStreamTimeout(int $id): void
    {
        if (!isset($this->streams[$id])) {
            return;
        }

        $stream = $this->streams[$id];
        $responded = $stream->isResponded();

        $this->rememberResetStream($id);
        $this->releaseStream(
            $id,
            new ClientException($this->client, "Closing stream due to inactivity"),
            countAsExceptional: !$this->isWaitingForConnectionWindow($id),
        );

        // If the client takes nothing from the socket either, the reset cannot be written and the connection has to go.
        $this->closeWhenStalled();

        $this->writeFrame(
            \pack("N", $responded ? Http2Parser::GRACEFUL_SHUTDOWN : Http2Parser::CANCEL),
            Http2Parser::RST_STREAM,
            Http2Parser::NO_FLAG,
            $id,
        );
    }

    /**
     * Must be called before the stream is released. Only the rest of a request may still follow a reset, so a stream on
     * which the client has finished sending is not remembered.
     */
    private function rememberResetStream(int $id): void
    {
        if (!($id & 1) || (isset($this->streams[$id]) && $this->streams[$id]->state & Http2Stream::REMOTE_CLOSED)) {
            return;
        }

        $this->resetStreams[$id] = \time();

        if (\count($this->resetStreams) > self::RESET_STREAM_MEMORY) {
            unset($this->resetStreams[\array_key_first($this->resetStreams)]);
        }
    }

    /**
     * @param bool $countAsExceptional Whether an exception counts toward the limit on resets.
     */
    private function releaseStream(
        int $id,
        ?ClientException $exception = null,
        bool $countAsExceptional = true,
    ): void
    {
        \assert(isset($this->streams[$id]), "Tried to release a non-existent stream");

        $exceptional = $exception !== null && $countAsExceptional;

        $this->streams[$id]->deferredCancellation->cancel();

        $windowWaiter = $this->windowWaiters[$id] ?? null;
        unset($this->windowWaiters[$id]);

        if ($windowWaiter !== null && !$windowWaiter->isComplete()) {
            $windowWaiter->complete(); // The response fiber finds the stream gone and drops its data.
        }

        $clientInitiated = $id & 1;

        if ($clientInitiated) {
            $this->timeoutTracker->remove($id);
        }

        if (isset($this->bodyQueues[$id])) {
            $this->flushBody($this->streams[$id], $this->bodyQueues[$id]);
            $this->bodyQueues[$id]->error(
                $exception ??= new ClientException($this->client, "Client disconnected", Http2Parser::CANCEL)
            );
        }

        if (isset($this->trailerDeferreds[$id])) {
            // A stream reset before its Trailers object exists (e.g. an invalid content-length) leaves nobody
            // awaiting this future; Trailers awaits it itself once created. Without ignore() the error surfaces
            // as an UnhandledFutureError on the event loop, which stops a server that has no loop error handler.
            $this->trailerDeferreds[$id]->getFuture()->ignore();
            $this->trailerDeferreds[$id]->error(
                $exception ?? new ClientException($this->client, "Client disconnected", Http2Parser::CANCEL)
            );
        }

        unset($this->streams[$id], $this->bodyQueues[$id], $this->trailerDeferreds[$id]);

        if (!$clientInitiated) {
            return; // Additional checks unnecessary for server-initiated streams.
        }

        $this->remainingStreams++;
        $this->countReleasedStream($exceptional);
    }

    private function countReleasedStream(bool $exceptional): void
    {
        if ($this->stopping || $this->inputEnded) {
            return; // The connection is being closed already.
        }

        $now = \time();
        $filterCallback = fn (int $releasedAt) => $releasedAt > $now - self::STREAM_BEHAVIOR_WINDOW;
        $this->releasedStreams = \array_filter($this->releasedStreams, $filterCallback);
        $this->releasedStreams[] = $now;

        if ($exceptional) {
            $this->exceptionalStreams = \array_filter($this->exceptionalStreams, $filterCallback);
            $this->exceptionalStreams[] = $now;

            $releasedStreamCount = \count($this->releasedStreams);
            $exceptionalStreamCount = \count($this->exceptionalStreams);

            if ($releasedStreamCount >= self::STREAM_BEHAVIOR_THRESHOLD
                && $exceptionalStreamCount / $releasedStreamCount > self::RESET_STREAM_RATIO
            ) {
                $this->handleConnectionException(new Http2ConnectionException(
                    'Too many reset streams',
                    Http2Parser::ENHANCE_YOUR_CALM,
                ));
            }
        }
    }

    /**
     * @param string $buffer Bytes that have been read from the client already.
     */
    private function readPreface(string $buffer): string
    {
        while (\strlen($buffer) < \strlen(Http2Parser::PREFACE)) {
            $chunk = $this->readableStream->read();
            if ($chunk === null) {
                throw new Http2ConnectionException("Invalid preface", Http2Parser::PROTOCOL_ERROR);
            }

            $buffer .= $chunk;
        }

        if (!\str_starts_with($buffer, Http2Parser::PREFACE)) {
            throw new Http2ConnectionException("Invalid preface", Http2Parser::PROTOCOL_ERROR);
        }

        $buffer = \substr($buffer, \strlen(Http2Parser::PREFACE));

        if ($this->settings === null) {
            // Initial settings frame, delayed until after the preface is read for non-upgraded connections.
            $this->writeFrame(
                \pack(
                    "nNnNnNnN",
                    Http2Parser::INITIAL_WINDOW_SIZE,
                    self::DEFAULT_WINDOW_SIZE,
                    Http2Parser::MAX_CONCURRENT_STREAMS,
                    $this->concurrentStreamLimit,
                    Http2Parser::MAX_HEADER_LIST_SIZE,
                    $this->headerSizeLimit,
                    Http2Parser::MAX_FRAME_SIZE,
                    self::DEFAULT_MAX_FRAME_SIZE
                ),
                Http2Parser::SETTINGS,
                Http2Parser::NO_FLAG
            );
        }

        return $buffer;
    }

    private function encodeHeaders(array $headers): string
    {
        $input = [];

        foreach ($headers as $field => $values) {
            $values = (array) $values;

            foreach ($values as $value) {
                $input[] = [(string) $field, (string) $value];
            }
        }

        return $this->hpack->encode($input);
    }

    public function handlePong(string $data): void
    {
        // Ignored
    }

    public function handlePing(string $data): void
    {
        if ($this->pingExtendsTimeout) {
            // Ensure there are a few extra seconds for request after first ping.
            $this->pingExtendsTimeout = false;
            $this->timeoutTracker->ping(5);
        }

        $now = \hrtime()[0];

        if ($now - $this->pingWindowStart >= self::PING_WINDOW) {
            $this->pingWindowStart = $now;
            $this->pinged = 0;
        }

        if (++$this->pinged > self::PING_LIMIT) {
            $this->handleConnectionException(
                new Http2ConnectionException('Too many pings', Http2Parser::ENHANCE_YOUR_CALM)
            );
        } else {
            $this->writeFrame($data, Http2Parser::PING, Http2Parser::ACK);
        }
    }

    private function resetPingCount(): void
    {
        $this->pinged = 0;
        $this->pingExtendsTimeout = true;
    }

    public function handleShutdown(int $lastId, int $error, string $message): void
    {
        $message = \sprintf(
            "Received GOAWAY frame from %s with error code %d and message '%s'",
            $this->client->getRemoteAddress()->toString(),
            $error,
            $message,
        );

        if ($error !== Http2Parser::GRACEFUL_SHUTDOWN) {
            $this->logger->notice($message);
        }

        // The client still reads the responses to its requests, and may have to send window updates or the rest of a
        // body for them. So keep reading, and wait for the responses in another fiber.
        Loop::queue($this->shutdown(...), new ClientException(
            $this->client,
            "Client closed HTTP/2 connection",
            $error,
            new Http2ConnectionException($message, $error),
        ));
    }

    /**
     * Whether neither side has opened the stream yet. The server opens even streams, the client odd ones.
     */
    private function isIdle(int $streamId): bool
    {
        return $streamId > ($streamId & 1 ? $this->remoteStreamId : $this->localStreamId);
    }

    public function handleStreamWindowIncrement(int $streamId, int $windowSize): void
    {
        if ($this->isIdle($streamId)) {
            throw new Http2ConnectionException(
                "Stream ID does not exist",
                Http2Parser::PROTOCOL_ERROR
            );
        }

        if (!isset($this->streams[$streamId])) {
            return;
        }

        $stream = $this->streams[$streamId];

        if ($stream->clientWindow + $windowSize > self::MAX_WINDOW_SIZE) {
            throw new Http2StreamException(
                "Current window size plus new window exceeds maximum size",
                $streamId,
                Http2Parser::FLOW_CONTROL_ERROR
            );
        }

        $stream->clientWindow += $windowSize;

        $this->resumeWindowWaiters();
    }

    public function handleConnectionWindowIncrement(int $windowSize): void
    {
        if ($this->clientWindow + $windowSize > self::MAX_WINDOW_SIZE) {
            throw new Http2ConnectionException(
                "Current window size plus new window exceeds maximum size",
                Http2Parser::FLOW_CONTROL_ERROR
            );
        }

        $this->clientWindow += $windowSize;
        $this->connectionProgress += $windowSize;

        if ($this->connectionProgress >= self::MIN_CONNECTION_PROGRESS) {
            $this->connectionProgress = 0;

            // The window goes to one stream after the other, so the others may wait for longer than the timeout.
            foreach ($this->windowWaiters as $id => $_) {
                if ($id & 1 && $this->isWaitingForConnectionWindow($id)) {
                    $this->timeoutTracker->update($id);
                }
            }
        }

        $this->resumeWindowWaiters();
    }

    public function handleHeaders(int $streamId, array $pseudo, array $headers, bool $streamEnded): void
    {
        foreach ($pseudo as $name => $value) {
            if (!isset(Http2Parser::KNOWN_REQUEST_PSEUDO_HEADERS[$name])) {
                throw new Http2StreamException(
                    "Invalid pseudo header",
                    $streamId,
                    Http2Parser::PROTOCOL_ERROR
                );
            }
        }

        if (isset($this->streams[$streamId])) {
            $stream = $this->streams[$streamId];

            if ($stream->state & Http2Stream::REMOTE_CLOSED) {
                throw new Http2StreamException(
                    "Stream remote closed",
                    $streamId,
                    Http2Parser::STREAM_CLOSED
                );
            }
        } else {
            $resetAt = $this->resetStreams[$streamId] ?? null;

            if ($resetAt !== null && $streamEnded) {
                // Trailers sent before the client saw the reset (RFC 9113, section 5.1). The parser has decoded the
                // header block, so the HPACK state is up to date. A request has one such block at most.
                unset($this->resetStreams[$streamId]);

                if ($resetAt > \time() - self::STREAM_BEHAVIOR_WINDOW) {
                    return;
                }
            }

            if (!($streamId & 1) || $streamId <= $this->remoteStreamId) {
                throw new Http2ConnectionException(
                    "Invalid stream ID",
                    Http2Parser::PROTOCOL_ERROR
                );
            }

            if ($this->remainingStreams-- <= 0) {
                throw new Http2ConnectionException(
                    "Concurrent stream limit exceeded",
                    Http2Parser::PROTOCOL_ERROR
                );
            }

            $stream = $this->createStream($streamId, $this->bodySizeLimit);
        }

        // Header frames can be received on previously opened streams (trailer headers).
        $this->remoteStreamId = \max($streamId, $this->remoteStreamId);

        if (isset($this->trailerDeferreds[$streamId]) && $stream->state & Http2Stream::RESERVED) {
            if (!$streamEnded) {
                throw new Http2ConnectionException(
                    "Trailers must end the stream",
                    Http2Parser::PROTOCOL_ERROR
                );
            }

            // Trailers must not contain pseudo-headers.
            if (!empty($pseudo)) {
                throw new Http2StreamException(
                    "Trailers must not contain pseudo headers",
                    $streamId,
                    Http2Parser::PROTOCOL_ERROR
                );
            }

            // Trailers must not contain any disallowed fields.
            if (\array_intersect_key($headers, Trailers::DISALLOWED_TRAILERS)) {
                throw new Http2StreamException(
                    "Disallowed trailer field name",
                    $streamId,
                    Http2Parser::PROTOCOL_ERROR
                );
            }

            $deferred = $this->trailerDeferreds[$streamId];
            $queue = $this->bodyQueues[$streamId];

            unset($this->bodyQueues[$streamId], $this->trailerDeferreds[$streamId]);
            $this->flushBody($stream, $queue);

            // The stream timeout is dealt with in handleStreamEnd(), which follows.
            $queue->complete();
            $deferred->complete($headers);

            return;
        }

        $this->timeoutTracker->update($streamId);

        if ($stream->state & Http2Stream::RESERVED) {
            throw new Http2StreamException(
                "Stream already reserved",
                $streamId,
                Http2Parser::PROTOCOL_ERROR
            );
        }

        $stream->state |= Http2Stream::RESERVED;

        if ($this->stopping) {
            throw new Http2StreamException("Shutting down", $streamId, Http2Parser::REFUSED_STREAM);
        }

        // Without :authority the Host header names the host (RFC 9113, section 8.3.1).
        $host = $pseudo[":authority"] ?? (isset($headers["host"][1]) ? null : $headers["host"][0] ?? null);

        if (!isset($pseudo[":method"], $pseudo[":path"], $pseudo[":scheme"], $host)
            || isset($headers["connection"])
            || !\preg_match(self::METHOD_REGEX, $pseudo[":method"])
            || !\preg_match(self::SCHEME_REGEX, $pseudo[":scheme"])
            || !\preg_match(self::PATH_REGEX, $pseudo[":path"])
            || (isset($headers["te"]) && \implode($headers["te"]) !== "trailers")
        ) {
            throw new Http2StreamException(
                "Invalid header values",
                $streamId,
                Http2Parser::PROTOCOL_ERROR
            );
        }

        [':method' => $method, ':path' => $target, ':scheme' => $scheme] = $pseudo;
        $query = null;

        if (!\preg_match(self::HOST_HEADER_REGEX, $host, $matches)) {
            throw new Http2StreamException(
                "Invalid authority (host) name",
                $streamId,
                Http2Parser::PROTOCOL_ERROR
            );
        }

        $address = $this->client->getLocalAddress();

        $host = $matches[1];
        $port = isset($matches[2])
            ? (int) $matches[2]
            : ($address instanceof InternetAddress ? $address->getPort() : null);

        if ($position = \strpos($target, "#")) {
            $target = \substr($target, 0, $position);
        }

        if ($position = \strpos($target, "?")) {
            $query = \substr($target, $position + 1);
            $target = \substr($target, 0, $position);
        }

        try {
            if ($target === "*") {
                $uri = NativeUri::fromComponents([
                    "scheme" => $scheme,
                    "host" => $host,
                    "port" => $port,
                ]);
            } else {
                $uri = NativeUri::fromComponents([
                    "scheme" => $scheme,
                    "host" => $host,
                    "port" => $port,
                    "path" => $target,
                    "query" => $query,
                ]);
            }
        } catch (UriSyntaxError $exception) {
            throw new Http2ConnectionException(
                "Invalid request URI",
                Http2Parser::PROTOCOL_ERROR
            );
        }

        $this->resetPingCount(); // Reset ping count when a request is received.

        if (isset($headers["content-length"])) {
            if (isset($headers["content-length"][1])) {
                throw new Http2StreamException(
                    "Received multiple content-length headers",
                    $streamId,
                    Http2Parser::PROTOCOL_ERROR
                );
            }

            $contentLength = $headers["content-length"][0];
            if (!\preg_match('/^(?:0|[1-9]\d*)$/', $contentLength)) {
                throw new Http2StreamException(
                    "Invalid content-length header value",
                    $streamId,
                    Http2Parser::PROTOCOL_ERROR
                );
            }

            $stream->expectedLength = (int) $contentLength;
        }

        if ($streamEnded) {
            if ($stream->expectedLength) {
                throw new Http2StreamException(
                    "Body length does not match content-length header",
                    $streamId,
                    Http2Parser::PROTOCOL_ERROR
                );
            }

            $request = $this->createRequest($streamId, $method, $uri, $headers, "");

            $this->timeoutTracker->suspend($streamId);

            $this->streamIdMap[$request] = $streamId;
            $stream->pendingResponse = $this->respond($request);

            return;
        }

        $this->trailerDeferreds[$streamId] = new DeferredFuture;
        $this->bodyQueues[$streamId] = new Queue();

        $body = new RequestBody(
            new ReadableIterableStream($this->bodyQueues[$streamId]->pipe()),
            function (int $bodySize) use ($streamId) {
                if (!isset($this->streams[$streamId], $this->bodyQueues[$streamId])) {
                    return;
                }

                if ($this->streams[$streamId]->bodySizeLimit >= $bodySize) {
                    return;
                }

                $this->streams[$streamId]->bodySizeLimit = $bodySize;
            }
        );

        if ($this->serverWindow <= self::MINIMUM_WINDOW) {
            $this->serverWindow += self::MAX_INCREMENT;
            $this->writeFrame(\pack("N", self::MAX_INCREMENT), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG);

            if (!isset($this->streams[$streamId])) {
                return; // Released during the write.
            }
        }

        // The header is only an announcement, so names that are not allowed do not make the request invalid.
        $trailerFields = \array_filter(
            \array_map(
                static fn (string $field) => \strtolower(\trim($field)),
                \explode(',', \implode(',', $headers['trailer'] ?? [])),
            ),
            static fn (string $field) => $field !== '' && !isset(Trailers::DISALLOWED_TRAILERS[$field]),
        );

        $trailers = new Trailers(
            $this->trailerDeferreds[$streamId]->getFuture(),
            $trailerFields,
            requireFields: false,
        );

        $request = $this->createRequest($streamId, $method, $uri, $headers, $body, $trailers);

        $this->streamIdMap[$request] = $streamId;
        $stream->pendingResponse = $this->respond($request);
    }

    /**
     * HPACK delivers any bytes; header names or values HttpMessage refuses (CR, LF, NUL and other control
     * characters, a byte 0xFF, a non-token name) make the request malformed (RFC 9113 section 8.2.1), so they
     * reset the stream instead of escaping the parser and dropping the whole connection.
     *
     * @param array<non-empty-string, list<string>> $headers
     */
    private function createRequest(
        int $streamId,
        string $method,
        PsrUri $uri,
        array $headers,
        ReadableStream|string $body,
        ?Trailers $trailers = null,
    ): Request {
        try {
            return new Request($this->client, $method, $uri, $headers, $body, "2", $trailers);
        } catch (InvalidHeaderException $exception) {
            throw new Http2StreamException(
                "Invalid header field",
                $streamId,
                Http2Parser::PROTOCOL_ERROR,
                $exception
            );
        }
    }

    public function handlePadding(int $streamId, int $length): void
    {
        $this->consumeConnectionWindow($length);

        $stream = $this->streams[$streamId] ?? null;

        if (!$stream || $stream->state & Http2Stream::REMOTE_CLOSED) {
            return; // handleData() reports the error.
        }

        $stream->serverWindow -= $length;

        if ($stream->serverWindow < 0) {
            return; // handleData() reports the error.
        }

        // Padding is never buffered, so it is returned without waiting for the body to be read.
        $stream->uncreditedPadding += $length;

        if ($stream->uncreditedPadding >= self::PADDING_CREDIT_THRESHOLD
            || $stream->serverWindow <= self::MINIMUM_WINDOW
        ) {
            $increment = $stream->uncreditedPadding;
            $stream->uncreditedPadding = 0;
            $stream->serverWindow += $increment;

            $this->writeFrame(\pack("N", $increment), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG, $streamId);
        }
    }

    /**
     * Every DATA frame counts toward the connection window, also one for a stream that is already closed (RFC 9113,
     * section 5.1), or the client runs out of window for its other streams.
     */
    private function consumeConnectionWindow(int $length): void
    {
        $this->serverWindow -= $length;

        // RFC 9113 section 6.9.1: a sender must not exceed the advertised flow-control windows.
        if ($this->serverWindow < 0) {
            throw new Http2ConnectionException(
                "Connection flow control window exceeded",
                Http2Parser::FLOW_CONTROL_ERROR
            );
        }

        if ($this->serverWindow <= self::MINIMUM_WINDOW) {
            $this->serverWindow += self::MAX_INCREMENT;
            $this->writeFrame(\pack("N", self::MAX_INCREMENT), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG);
        }
    }

    public function handleData(int $streamId, string $data): void
    {
        $length = \strlen($data);

        if ($length) {
            $this->consumeConnectionWindow($length);
        }

        if (!isset($this->streams[$streamId], $this->bodyQueues[$streamId], $this->trailerDeferreds[$streamId])) {
            if (isset($this->resetStreams[$streamId])) {
                return; // Sent before the client saw the reset (RFC 9113, section 5.1).
            }

            if ($streamId > 0 && $streamId <= $this->remoteStreamId) {
                throw new Http2StreamException(
                    "Stream closed",
                    $streamId,
                    Http2Parser::STREAM_CLOSED
                );
            }

            throw new Http2ConnectionException(
                "Invalid stream ID",
                Http2Parser::PROTOCOL_ERROR
            );
        }

        $stream = $this->streams[$streamId];

        if ($stream->state & Http2Stream::REMOTE_CLOSED) {
            throw new Http2StreamException(
                "Stream remote closed",
                $streamId,
                Http2Parser::PROTOCOL_ERROR
            );
        }

        $stream->serverWindow -= $length;
        $stream->receivedByteCount += $length;

        if ($stream->serverWindow < 0) {
            throw new Http2StreamException(
                "Stream flow control window exceeded",
                $streamId,
                Http2Parser::FLOW_CONTROL_ERROR
            );
        }

        if (!$length) {
            return;
        }

        $this->resetPingCount(); // Reset ping count when non-empty data is received on a valid stream.

        if ($stream->receivedByteCount > $stream->bodySizeLimit) {
            throw new Http2StreamException(
                "Max body size exceeded",
                $streamId,
                Http2Parser::CANCEL
            );
        }

        // Only a validated stream has a timeout to update.
        if ($streamId & 1) {
            $this->timeoutTracker->update($streamId);
        }

        if ($stream->expectedLength !== null) {
            $stream->expectedLength -= $length;
        }

        $queue = $this->bodyQueues[$streamId];

        if ($queue->isDisposed()) {
            return; // The handler does not want the rest of the body.
        }

        $stream->bodyBuffer .= $data;

        if (!$stream->bodyPending) {
            $stream->bodyPending = true;
            Loop::queue($this->deliverBody(...), $streamId, $stream, $queue);
        }
    }

    /**
     * Hands the request body to the handler at the pace at which it reads. What comes in meanwhile is collected in one
     * chunk. The window is only given back for what has been read, so it limits the size of the buffer.
     */
    private function deliverBody(int $streamId, Http2Stream $stream, Queue $queue): void
    {
        while ($stream->bodyBuffer !== '') {
            $data = $stream->bodyBuffer;
            $stream->bodyBuffer = '';
            $windowNeeded = $stream->serverWindow <= self::MINIMUM_WINDOW;

            try {
                $queue->push($data);
            } catch (DisposedException) {
                $stream->bodyBuffer = '';
                break;
            }

            if ($windowNeeded && isset($this->streams[$streamId])) {
                $this->returnStreamWindow($streamId, $stream);
            }
        }

        $stream->bodyPending = false;
    }

    /**
     * Leaves the rest of the body in the queue, which is about to be completed or failed.
     */
    private function flushBody(Http2Stream $stream, Queue $queue): void
    {
        if ($stream->bodyBuffer !== '') {
            $queue->pushAsync($stream->bodyBuffer)->ignore();
            $stream->bodyBuffer = '';
        }
    }

    private function returnStreamWindow(int $streamId, Http2Stream $stream): void
    {
        if ($stream->state & Http2Stream::REMOTE_CLOSED || $stream->serverWindow > self::MINIMUM_WINDOW) {
            return;
        }

        $increment = \min(
            $stream->bodySizeLimit + 1 - $stream->receivedByteCount - $stream->serverWindow,
            self::MAX_INCREMENT
        );

        if ($increment <= 0) {
            return;
        }

        $stream->serverWindow += $increment;

        try {
            $this->writeFrame(\pack("N", $increment), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG, $streamId);
        } catch (StreamException) {
            // The connection was closed; the fiber that reads from it cleans up.
        }
    }

    public function handleStreamEnd(int $streamId): void
    {
        if (!isset($this->streams[$streamId])) {
            unset($this->resetStreams[$streamId]); // Nothing can follow anymore.

            return; // Stream already closed locally.
        }

        $stream = $this->streams[$streamId];

        $stream->state |= Http2Stream::REMOTE_CLOSED;

        if ($stream->expectedLength) {
            throw new Http2StreamException(
                "Body length does not match content-length header",
                $streamId,
                Http2Parser::PROTOCOL_ERROR
            );
        }

        if ($streamId & 1) {
            // The client has nothing left to send, so the timeout must not run while the request handler works. It
            // starts again with the response; if that is already being written, it keeps guarding against a client
            // that does not read.
            $stream->pendingWrite === null
                ? $this->timeoutTracker->suspend($streamId)
                : $this->timeoutTracker->update($streamId);
        }

        try {
            if (!isset($this->bodyQueues[$streamId], $this->trailerDeferreds[$streamId])) {
                return; // Stream closed after emitting body fragment.
            }

            $deferred = $this->trailerDeferreds[$streamId];
            $queue = $this->bodyQueues[$streamId];

            unset($this->bodyQueues[$streamId], $this->trailerDeferreds[$streamId]);

            $this->flushBody($stream, $queue);
            $queue->complete();
            $deferred->complete([]);
        } catch (\Throwable $exception) {
            // Stream may have closed after resolving body emitter or trailers deferred: discard the exception.
            // This keeps the semantics of the former `return` in `finally` (deprecated in PHP 8.6); do not simplify.
            if (isset($this->streams[$streamId])) {
                throw $exception;
            }
        } finally {
            // Close stream only if still open and the response is written. Otherwise its fiber releases the stream.
            if (isset($this->streams[$streamId]) && $stream->isResponded()) {
                $this->releaseStream($streamId);
            }
        }
    }

    public function handlePushPromise(int $streamId, int $pushId, array $pseudo, array $headers): void
    {
        throw new Http2ConnectionException(
            "Client should not send push promise frames",
            Http2Parser::PROTOCOL_ERROR
        );
    }

    public function handlePriority(int $streamId, int $parentId, int $weight): void
    {
        // Ignored: the priority scheme is deprecated (RFC 9113, section 5.3.2). The parser limits the number of frames.
    }

    public function handleStreamReset(int $streamId, int $errorCode): void
    {
        if ($this->isIdle($streamId)) {
            throw new Http2ConnectionException(
                "Invalid stream ID",
                Http2Parser::PROTOCOL_ERROR
            );
        }

        if (isset($this->streams[$streamId])) {
            $exception = new Http2StreamException("Stream reset", $streamId, $errorCode);

            $this->releaseStream(
                $streamId,
                new ClientException($this->client, "Client closed stream", $errorCode, $exception)
            );
        }
    }

    public function handleSettings(array $settings): void
    {
        foreach ($settings as $key => $value) {
            switch ($key) {
                case Http2Parser::INITIAL_WINDOW_SIZE:
                    if ($value > self::MAX_WINDOW_SIZE) {
                        throw new Http2ConnectionException("Invalid window size", Http2Parser::FLOW_CONTROL_ERROR);
                    }

                    $priorWindowSize = $this->initialWindowSize;
                    $this->initialWindowSize = $value;
                    $difference = $this->initialWindowSize - $priorWindowSize;

                    foreach ($this->streams as $stream) {
                        if ($stream->clientWindow + $difference > self::MAX_WINDOW_SIZE) {
                            throw new Http2ConnectionException(
                                "Initial window size exceeds the maximum window of a stream",
                                Http2Parser::FLOW_CONTROL_ERROR
                            );
                        }

                        $stream->clientWindow += $difference;
                    }

                    // The responses run in their own fibers, so the settings ACK below is sent before their DATA.
                    $this->resumeWindowWaiters();
                    break;

                case Http2Parser::ENABLE_PUSH:
                    if ($value & ~1) {
                        throw new Http2ConnectionException(
                            "Invalid push promise toggle value",
                            Http2Parser::PROTOCOL_ERROR
                        );
                    }

                    $this->allowsPush = ((bool) $value) && $this->pushEnabled;
                    break;

                case Http2Parser::MAX_FRAME_SIZE:
                    if ($value < 1 << 14 || $value >= 1 << 24) {
                        throw new Http2ConnectionException("Invalid max frame size", Http2Parser::PROTOCOL_ERROR);
                    }

                    $this->maxFrameSize = $value;
                    break;

                case Http2Parser::HEADER_TABLE_SIZE:
                    $this->hpack->resizeEncoderTable($value);
                    break;

                case Http2Parser::MAX_CONCURRENT_STREAMS:
                    $this->pushLimit = $value;
                    break;

                case Http2Parser::MAX_HEADER_LIST_SIZE:
                    break; // @TODO Respect this setting from the client.

                default:
                    break; // Unknown setting, ignore (6.5.2).
            }
        }

        if (!$this->settingsAcknowledged) {
            $this->writeFrame("", Http2Parser::SETTINGS, Http2Parser::ACK);
        }
    }

    public function handleStreamException(Http2StreamException $exception): void
    {
        $streamId = $exception->getStreamId();
        $errorCode = $exception->getCode();

        // The header block that should have opened the stream was malformed; its body may still follow.
        $unopened = !isset($this->streams[$streamId]) && $streamId & 1 && $streamId > $this->remoteStreamId;

        if ($unopened) {
            $this->remoteStreamId = $streamId;
        }

        if ($unopened || isset($this->streams[$streamId])) {
            $this->rememberResetStream($streamId);
        }

        // Before the write, which may suspend: nothing may follow the reset on this stream.
        if (isset($this->streams[$streamId])) {
            $this->releaseStream($streamId, new ClientException($this->client, "HTTP/2 stream error", 0, $exception));
        } else {
            $this->countReleasedStream(true);
        }

        try {
            $this->writeFrame(\pack("N", $errorCode), Http2Parser::RST_STREAM, Http2Parser::NO_FLAG, $streamId);
        } catch (StreamException) {
            // The connection is gone, so there is nobody left to tell.
        }
    }

    public function handleConnectionException(Http2ConnectionException $exception): void
    {
        $this->logger->notice("HTTP/2 connection error for client {address}: {message}", [
            'address' => $this->client->getRemoteAddress()->toString(),
            'message' => $exception->getMessage(),
        ]);

        $this->shutdown(
            new ClientException($this->client, "HTTP/2 connection error", $exception->getCode(), $exception),
            inputEnded: true,
        );
    }

    public function getApplicationLayerProtocols(): array
    {
        return ['h2'];
    }
}
