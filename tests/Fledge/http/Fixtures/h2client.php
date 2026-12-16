<?php

declare(strict_types=1);

use Fledge\Async\Cancellation;
use Fledge\Async\CancelledException;
use Fledge\Async\Future;
use Fledge\Async\Http\Client\Connection\Http2Connection;
use Fledge\Async\Http\Client\Connection\HttpStream;
use Fledge\Async\Http\Client\Connection\Internal\Http2ConnectionProcessor;
use Fledge\Async\Http\Client\Request;
use Fledge\Async\Http\Client\StreamedContent;
use Fledge\Async\Http\HPack;
use Fledge\Async\Http\Http2\Http2Parser;
use Fledge\Async\NullCancellation;
use Fledge\Async\Stream\ReadableIterableStream;
use Fledge\Async\Stream\ResourceSocket;
use Fledge\Async\TimeoutCancellation;
use Fledge\Loop;

use function Fledge\Async\async;
use function Fledge\Async\delay;
use function Fledge\Async\Http\Client\events;
use function Fledge\Async\Stream\createSocketPair;

/**
 * A real HTTP/2 client connection on one end of a socket pair; the test plays the server on the other end with
 * hand-built frames. Every read is time-bounded.
 */
final class H2ClientLifecyclePeer
{
    public readonly Http2ConnectionProcessor $processor;

    public readonly ResourceSocket $clientSocket;

    public readonly ResourceSocket $socket;

    private readonly Http2Connection $connection;

    private readonly HPack $hpack;

    private string $buffer = '';

    private bool $prefaceSkipped = false;

    private ?string $corked = null;

    /** @param  array<string, mixed>  $options  Extra arguments for the connection processor. */
    public function __construct(array $options = [])
    {
        [$this->clientSocket, $this->socket] = createSocketPair();

        $this->hpack = new HPack;
        $this->processor = new Http2ConnectionProcessor($this->clientSocket, ...$options);

        // Only supplies addresses to the HttpStream; it is never initialized and never used for I/O.
        $this->connection = new Http2Connection($this->clientSocket, 0, null);

        $this->send(Http2Parser::SETTINGS, 0, 0);
        $this->processor->initialize(new TimeoutCancellation(3));
    }

    /** Sends a request the way Http2Connection does; the returned future resolves with the response. */
    public function request(Request $request, Cancellation $cancellation = new NullCancellation): Future
    {
        events()->requestStart($request);
        $this->processor->reserveStream();
        events()->connectionAcquired($request, $this->connection, 1);

        $stream = HttpStream::fromConnection(
            $this->connection,
            $this->processor->request(...),
            $this->processor->unreserveStream(...),
        );

        return async(fn () => $stream->request($request, $cancellation));
    }

    public function send(int $type, int $flags, int $stream, string $payload = ''): void
    {
        $frame = Http2Parser::compileFrame($payload, $type, $flags, $stream);

        if ($this->corked !== null) {
            $this->corked .= $frame;

            return;
        }

        $this->socket->write($frame);
    }

    /** Sends all frames of the callback in one write, so the client handles them without suspending in between. */
    public function sendTogether(Closure $send): void
    {
        $this->corked = '';

        try {
            $send();
        } finally {
            [$frames, $this->corked] = [$this->corked, null];
        }

        $this->socket->write($frames);
    }

    public function sendHeaders(int $stream, array $headers, bool $endStream = false): void
    {
        $chunks = str_split($this->hpack->encode($headers), 16384);

        foreach ($chunks as $index => $chunk) {
            $flags = $index === count($chunks) - 1 ? Http2Parser::END_HEADERS : 0;

            if ($index === 0 && $endStream) {
                $flags |= Http2Parser::END_STREAM;
            }

            $this->send($index === 0 ? Http2Parser::HEADERS : Http2Parser::CONTINUATION, $flags, $stream, $chunk);
        }
    }

    public function sendData(int $stream, string $data, bool $endStream = false): void
    {
        $this->send(Http2Parser::DATA, $endStream ? Http2Parser::END_STREAM : 0, $stream, $data);
    }

    public function sendReset(int $stream, int $code = Http2Parser::CANCEL): void
    {
        $this->send(Http2Parser::RST_STREAM, 0, $stream, pack('N', $code));
    }

    public function sendSetting(int $setting, int $value): void
    {
        $this->send(Http2Parser::SETTINGS, 0, 0, pack('nN', $setting, $value));
    }

    /** @param  array<string, string>  $headers  Headers to add to, or replace in, a valid promised request. */
    public function sendPush(int $parent, int $pushId, array $headers = []): void
    {
        $list = [];
        $headers += [':method' => 'GET', ':scheme' => 'https', ':authority' => 'localhost', ':path' => '/pushed'];

        // Pseudo headers come first.
        uksort($headers, fn (int|string $a, int|string $b) => str_starts_with((string) $b, ':') <=> str_starts_with((string) $a, ':'));

        foreach ($headers as $name => $value) {
            $list[] = [(string) $name, $value];
        }

        $this->send(Http2Parser::PUSH_PROMISE, Http2Parser::END_HEADERS, $parent, pack('N', $pushId).$this->hpack->encode($list));
    }

    public function sendGoAway(int $lastId): void
    {
        $this->send(Http2Parser::GOAWAY, 0, 0, pack('NN', $lastId, 0));
    }

    /**
     * Reads frames up to and including the first one that matches, or until the timeout or the end of the connection.
     *
     * @return list<array{type:int,flags:int,stream:int,payload:string}>
     */
    public function framesUntil(callable $match, float $timeout = 2.0): array
    {
        $cancellation = new TimeoutCancellation($timeout);
        $frames = [];

        while (true) {
            if (! $this->prefaceSkipped && strlen($this->buffer) >= strlen(Http2Parser::PREFACE)) {
                $this->buffer = substr($this->buffer, strlen(Http2Parser::PREFACE));
                $this->prefaceSkipped = true;
            }

            while ($this->prefaceSkipped && strlen($this->buffer) >= 9) {
                $head = unpack('Nlen/Cflags/Nid', $this->buffer);
                $length = $head['len'] >> 8;

                if (strlen($this->buffer) < 9 + $length) {
                    break;
                }

                $frames[] = $frame = [
                    'type' => $head['len'] & 0xFF,
                    'flags' => $head['flags'],
                    'stream' => $head['id'] & 0x7FFFFFFF,
                    'payload' => substr($this->buffer, 9, $length),
                ];
                $this->buffer = substr($this->buffer, 9 + $length);

                if ($match($frame)) {
                    return $frames;
                }
            }

            try {
                $chunk = $this->socket->read($cancellation);
            } catch (Throwable) {
                return $frames;
            }

            if ($chunk === null) {
                return $frames;
            }

            $this->buffer .= $chunk;
        }
    }

    /** Every frame the client sent before it answered a PING sent now. */
    public function framesUntilPong(): array
    {
        $this->send(Http2Parser::PING, 0, 0, 'lifecycl');

        $frames = $this->framesUntil(fn (array $f) => $f['type'] === Http2Parser::PING && $f['flags'] === Http2Parser::ACK);

        expect(end($frames)['type'] ?? null)->toBe(Http2Parser::PING);

        return $frames;
    }

    public function waitForHeaders(int $stream): void
    {
        $frames = $this->framesUntil(fn (array $f) => $f['type'] === Http2Parser::HEADERS && $f['stream'] === $stream);

        expect(end($frames)['stream'] ?? null)->toBe($stream);
    }

    public function reachesEnd(float $timeout = 2.0): bool
    {
        $cancellation = new TimeoutCancellation($timeout);

        try {
            while ($this->socket->read($cancellation) !== null);
        } catch (CancelledException) {
            return false;
        } catch (Throwable) {
            // Reset by the client.
        }

        return true;
    }
}

/**
 * Runs the scenario and returns everything that reached the loop error handler.
 *
 * @param  Closure(H2ClientLifecyclePeer):void  $scenario
 * @param  array<string, mixed>  $options  Extra arguments for the connection processor.
 * @return list<string>
 */
function h2ClientLoopErrors(Closure $scenario, bool $assertions = true, array $options = []): array
{
    $previous = ini_set('zend.assertions', $assertions ? '1' : '0');
    $errors = [];

    Loop::setErrorHandler(function (Throwable $e) use (&$errors): void {
        $errors[] = $e::class.': '.$e->getMessage();
    });

    try {
        $peer = new H2ClientLifecyclePeer($options);

        try {
            $scenario($peer);
        } finally {
            $peer->socket->close();
            unset($peer);
            delay(0.05);
            gc_collect_cycles(); // Failed futures report when they are destroyed.
            delay(0.05);
        }
    } finally {
        ini_set('zend.assertions', (string) $previous);
        Loop::setErrorHandler(null);
    }

    return $errors;
}

/** @param  Closure():iterable<string>  $chunks */
function h2UploadRequest(Closure $chunks): Request
{
    return new Request('https://localhost/', 'POST', StreamedContent::fromStream(new ReadableIterableStream($chunks())));
}

function h2FrameTypes(array $frames, int $type, ?int $stream = null): array
{
    return array_values(array_filter(
        $frames,
        fn (array $f) => $f['type'] === $type && ($stream === null || $f['stream'] === $stream),
    ));
}

function h2Failure(Future $future, float $timeout = 2.0): ?Throwable
{
    try {
        $future->await(new TimeoutCancellation($timeout));
    } catch (Throwable $exception) {
        return $exception;
    }

    return null;
}

/** Error code of the only RST_STREAM sent for the stream, null without one. */
function h2ResetCode(array $frames, int $stream): ?int
{
    $resets = h2FrameTypes($frames, Http2Parser::RST_STREAM, $stream);

    expect(count($resets))->toBeLessThanOrEqual(1);

    return $resets === [] ? null : unpack('N', $resets[0]['payload'])[1];
}
