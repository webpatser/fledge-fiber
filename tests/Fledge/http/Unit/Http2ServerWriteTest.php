<?php

declare(strict_types=1);

use Fledge\Async\DeferredFuture;
use Fledge\Async\Future;
use Fledge\Async\Http\HPack;
use Fledge\Async\Http\Http2\Http2Parser;
use Fledge\Async\Http\Server\ClientException;
use Fledge\Async\Http\Server\Request;
use Fledge\Async\Http\Server\Response;
use Fledge\Async\Http\Server\Trailers;
use Fledge\Async\Queue;
use Fledge\Async\Stream\ReadableIterableStream;
use Fledge\Async\Stream\StreamException;
use Fledge\Async\TimeoutCancellation;
use Fledge\Loop;
use Psr\Log\AbstractLogger;

use function Fledge\Async\async;
use function Fledge\Async\delay;

require_once __DIR__.'/../Fixtures/h2raw.php';

const H2_LARGE_WINDOW = 0x7FFFFFFF - 65535;

/**
 * Runs $scenario with assertions on or off and returns what reached the event loop error handler. The scenario calls
 * its argument once the driver has started, because startH2Driver() resets the handler.
 *
 * @return list<string>
 */
function h2WriteLoopErrors(bool $assertions, Closure $scenario): array
{
    $previous = ini_set('zend.assertions', $assertions ? '1' : '0');
    $errors = [];

    try {
        $scenario(function () use (&$errors): void {
            Loop::setErrorHandler(function (Throwable $e) use (&$errors): void {
                $errors[] = $e::class.': '.$e->getMessage();
            });
        });

        gc_collect_cycles(); // A failed future reports itself when it is destroyed.
        delay(0.05);
    } finally {
        ini_set('zend.assertions', (string) $previous);
        Loop::setErrorHandler(null);
    }

    return $errors;
}

function h2RequestFrame(int $id, string $path = '/', string $method = 'GET', bool $endStream = true): string
{
    $headers = [[':method', $method], [':scheme', 'https'], [':authority', 'localhost'], [':path', $path]];
    $flags = Http2Parser::END_HEADERS | ($endStream ? Http2Parser::END_STREAM : 0);

    return Http2Parser::compileFrame((new HPack)->encode($headers), Http2Parser::HEADERS, $flags, $id);
}

function h2InitialWindow(H2RawPeer $peer, int $size): void
{
    $peer->sendFrame(Http2Parser::SETTINGS, Http2Parser::NO_FLAG, 0, pack('nN', Http2Parser::INITIAL_WINDOW_SIZE, $size));
}

function h2WindowUpdate(H2RawPeer $peer, int $stream, int $increment): void
{
    $peer->sendFrame(Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG, $stream, pack('N', $increment));
}

/** Gives every stream and the connection more window than any test needs. */
function h2OpenWindows(H2RawPeer $peer): void
{
    h2InitialWindow($peer, 0x7FFFFFFF);
    h2WindowUpdate($peer, 0, H2_LARGE_WINDOW);
}

/**
 * Reads frames until each of $streams has ended or was reset, or the connection closes or the timeout elapses.
 *
 * @param  list<int>  $streams
 * @return array<int, array{data: int, ended: bool, reset: ?int}>
 */
function h2ReadStreams(H2RawPeer $peer, array $streams, float $timeout = 3.0): array
{
    $result = array_fill_keys($streams, ['data' => 0, 'ended' => false, 'reset' => null]);

    $peer->waitFor(function (array $frame) use (&$result): bool {
        $id = $frame['stream'];

        if (isset($result[$id])) {
            if ($frame['type'] === Http2Parser::DATA) {
                $result[$id]['data'] += strlen($frame['payload']);
            }

            if (in_array($frame['type'], [Http2Parser::DATA, Http2Parser::HEADERS], true) && $frame['flags'] & Http2Parser::END_STREAM) {
                $result[$id]['ended'] = true;
            }

            if ($frame['type'] === Http2Parser::RST_STREAM) {
                $result[$id]['reset'] = unpack('N', $frame['payload'])[1];
            }
        }

        return array_all($result, fn (array $stream): bool => $stream['ended'] || $stream['reset'] !== null);
    }, $timeout);

    return $result;
}

/** Seconds until the server closes the connection, or INF. */
function h2SecondsUntilClosed(H2RawPeer $peer, float $timeout): float
{
    $start = microtime(true);
    $peer->waitFor(fn (): bool => false, $timeout);
    $elapsed = microtime(true) - $start;

    return $elapsed < $timeout - 0.1 ? $elapsed : INF;
}

$assertions = ['assertions on' => true, 'assertions off' => false];

// Process stability

it('keeps serving while several responses share the flow control window', function (bool $assertions) {
    $errors = h2WriteLoopErrors($assertions, function (Closure $record) {
        $peer = startH2Driver([], fn (): Response => new Response(200, [], str_repeat('a', 100)));
        $record();

        try {
            h2InitialWindow($peer, 10);
            $peer->send(h2RequestFrame(1).h2RequestFrame(3));
            delay(0.05);
            h2InitialWindow($peer, 20);
            delay(0.05);
            $peer->sendFrame(Http2Parser::RST_STREAM, Http2Parser::NO_FLAG, 3, pack('N', Http2Parser::CANCEL));
            delay(0.05);
            h2InitialWindow($peer, 1000);
            $peer->send(h2RequestFrame(5));

            $streams = h2ReadStreams($peer, [1, 5]);

            expect($streams[1])->toBe(['data' => 100, 'ended' => true, 'reset' => null])
                ->and($streams[5])->toBe(['data' => 100, 'ended' => true, 'reset' => null]);
        } finally {
            $peer->close();
        }
    });

    expect($errors)->toBe([]);
})->with($assertions)->group('Http2');

it('keeps serving on a connection with a full socket', function (bool $assertions, string $method) {
    $errors = h2WriteLoopErrors($assertions, function (Closure $record) use ($method) {
        $peer = startH2Driver([], fn (Request $request): Response => new Response(
            200,
            [],
            $request->getUri()->getPath() === '/large' ? str_repeat('a', 2_000_000) : 'ok',
            $request->getUri()->getPath() === '/trailers' ? new Trailers(Future::complete(['x-sum' => 'a'])) : null,
        ));
        $record();

        try {
            h2OpenWindows($peer);
            $peer->send(h2RequestFrame(1, '/large'));
            delay(0.05);
            $peer->send(h2RequestFrame(3, '/', $method).h2RequestFrame(5, '/trailers', $method));
            delay(0.05);
            $peer->sendFrame(Http2Parser::RST_STREAM, Http2Parser::NO_FLAG, 3, pack('N', Http2Parser::CANCEL));
            $peer->sendFrame(Http2Parser::RST_STREAM, Http2Parser::NO_FLAG, 5, pack('N', Http2Parser::CANCEL));
            delay(0.05);

            expect(h2ReadStreams($peer, [1])[1])->toBe(['data' => 2_000_000, 'ended' => true, 'reset' => null]);

            $peer->send(h2RequestFrame(7, '/', $method));
            expect(h2ReadStreams($peer, [7])[7]['ended'])->toBeTrue();
        } finally {
            $peer->close();
        }
    });

    expect($errors)->toBe([]);
})->with($assertions)->with(['HEAD', 'GET'])->group('Http2');

it('logs an exception from the response and resets the stream', function (bool $assertions, Closure $response) {
    $logger = new class extends AbstractLogger
    {
        public array $errors = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            if ($level === 'error') {
                $this->errors[] = $context['exception']->getMessage();
            }
        }
    };

    $errors = h2WriteLoopErrors($assertions, function (Closure $record) use ($response, $logger) {
        $peer = startH2Driver([], fn (Request $request): Response => $request->getUri()->getPath() === '/fail'
            ? $response()
            : new Response(200, [], 'ok'), $logger);
        $record();

        try {
            $peer->send(h2RequestFrame(1, '/fail'));
            expect($peer->resetCode(1))->toBe(Http2Parser::INTERNAL_ERROR);

            $peer->send(h2RequestFrame(3));
            expect(h2ReadStreams($peer, [3])[3]['ended'])->toBeTrue();
        } finally {
            $peer->close();
        }
    });

    expect($errors)->toBe([])
        ->and($logger->errors)->toBe(['broken']);
})->with($assertions)->with([
    'body' => [fn (): Response => new Response(200, [], new ReadableIterableStream((function () {
        yield 'a';
        throw new RuntimeException('broken');
    })()))],
    'trailers' => [fn (): Response => new Response(200, [], 'a', new Trailers(Future::error(new RuntimeException('broken'))))],
])->group('Http2');

// Write path

it('gives every waiting response its share of the connection window', function () {
    $peer = startH2Driver([], fn (): Response => new Response(200, [], str_repeat('a', 100_000)));

    try {
        h2InitialWindow($peer, 1_000_000);
        $peer->send(h2RequestFrame(1).h2RequestFrame(3).h2RequestFrame(5));
        delay(0.1);

        $received = [];
        $count = function (array $frame) use (&$received): void {
            if ($frame['type'] === Http2Parser::DATA) {
                $received[$frame['stream']] = ($received[$frame['stream']] ?? 0) + strlen($frame['payload']);
            }
        };

        $peer->waitFor(function (array $frame) use ($count, &$received): bool {
            $count($frame);

            return array_sum($received) === 65_535;
        });
        delay(0.05);

        for ($i = 0; $i < 3; $i++) {
            h2WindowUpdate($peer, 0, 1000);
            delay(0.05);
        }

        $peer->waitFor(function (array $frame) use ($count): bool {
            $count($frame);

            return false;
        }, 0.3);

        expect($received)->toBe([1 => 66_535, 3 => 1000, 5 => 1000]);

        h2WindowUpdate($peer, 0, 1_000_000);

        expect(h2ReadStreams($peer, [1, 3, 5]))->toBe([
            1 => ['data' => 33_465, 'ended' => true, 'reset' => null],
            3 => ['data' => 99_000, 'ended' => true, 'reset' => null],
            5 => ['data' => 99_000, 'ended' => true, 'reset' => null],
        ]);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('finishes a response whose window grows while the socket is full', function () {
    $peer = startH2Driver([], fn (): Response => new Response(200, [], str_repeat('a', 1_000_000)));

    try {
        h2InitialWindow($peer, 900_000);
        h2WindowUpdate($peer, 0, H2_LARGE_WINDOW);
        $peer->send(h2RequestFrame(1));
        delay(0.05);
        h2WindowUpdate($peer, 1, 200_000);
        delay(0.05);

        expect(h2ReadStreams($peer, [1])[1])->toBe(['data' => 1_000_000, 'ended' => true, 'reset' => null]);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('frees a response that waits for window when its stream is reset', function () {
    $disposed = false;
    $peer = startH2Driver([], function () use (&$disposed): Response {
        $response = new Response(200, [], str_repeat('a', 100));
        $response->onDispose(function () use (&$disposed): void {
            $disposed = true;
        });

        return $response;
    });

    gc_disable();

    try {
        h2InitialWindow($peer, 10);
        $peer->send(h2RequestFrame(1));
        $peer->waitFor(fn (array $frame): bool => $frame['type'] === Http2Parser::DATA);
        expect($disposed)->toBeFalse();

        $peer->sendFrame(Http2Parser::RST_STREAM, Http2Parser::NO_FLAG, 1, pack('N', Http2Parser::CANCEL));
        delay(0.1);

        expect($disposed)->toBeTrue();
    } finally {
        gc_enable();
        $peer->close();
    }
})->group('Http2');

it('drops the connection and its memory when the client stops reading from the socket', function () {
    $peer = startH2Driver(
        ['streamTimeout' => 1, 'connectionTimeout' => 1],
        fn (): Response => new Response(200, [], str_repeat('a', 50_000_000)),
    );

    try {
        h2OpenWindows($peer);
        delay(0.05);
        gc_collect_cycles();
        $before = memory_get_usage();

        $peer->send(h2RequestFrame(1));
        delay(0.05);
        expect(memory_get_usage() - $before)->toBeGreaterThan(40_000_000);

        delay(6);
        gc_collect_cycles();
        expect(memory_get_usage() - $before)->toBeLessThan(5_000_000);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('stops although the client does not read from the socket', function () {
    $peer = startH2Driver(
        ['streamTimeout' => 60, 'connectionTimeout' => 1],
        fn (): Response => new Response(200, [], str_repeat('a', 2_000_000)),
    );

    try {
        h2OpenWindows($peer);
        $peer->send(h2RequestFrame(1));
        delay(0.05);

        async($peer->driver->stop(...))->await(new TimeoutCancellation(5));
        expect(true)->toBeTrue();
    } finally {
        $peer->close();
    }
})->group('Http2');

it('does not stop early for a client that reads slowly', function () {
    $peer = startH2Driver(
        ['streamTimeout' => 60, 'connectionTimeout' => 2],
        fn (): Response => new Response(200, [], str_repeat('a', 300_000)),
    );

    try {
        h2OpenWindows($peer);
        $peer->send(h2RequestFrame(1));
        delay(0.05);
        async($peer->driver->stop(...))->ignore();

        $data = 0;
        $peer->waitFor(function (array $frame) use (&$data): bool {
            if ($frame['type'] === Http2Parser::DATA) {
                $data += strlen($frame['payload']);
                delay(0.25);
            }

            return (bool) ($frame['type'] === Http2Parser::DATA && $frame['flags'] & Http2Parser::END_STREAM);
        }, 10);

        expect($data)->toBe(300_000);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('writes large response headers in the order in which they were encoded', function () {
    $peer = startH2Driver([], fn (Request $request): Response => new Response(200, [
        'x-path' => $request->getUri()->getPath(),
        ...($request->getUri()->getPath() === '/large' ? ['x-large' => str_repeat('~', 40_000)] : []),
    ], 'ok'));

    try {
        $peer->send(h2RequestFrame(1, '/large').h2RequestFrame(3, '/small').h2RequestFrame(5, '/large'));

        $hpack = new HPack;
        $paths = [];
        $block = null;

        $peer->waitFor(function (array $frame) use ($hpack, &$paths, &$block): bool {
            if ($block !== null) {
                expect($frame['type'])->toBe(Http2Parser::CONTINUATION);
            }

            if (in_array($frame['type'], [Http2Parser::HEADERS, Http2Parser::CONTINUATION], true)) {
                $block .= $frame['payload'];

                if ($frame['flags'] & Http2Parser::END_HEADERS) {
                    $headers = array_column($hpack->decode($block, 1_000_000) ?? [], 1, 0);
                    $paths[$frame['stream']] = $headers['x-path'] ?? null;
                    $block = null;
                }
            }

            return count($paths) === 3;
        });

        ksort($paths);
        expect($paths)->toBe([1 => '/large', 3 => '/small', 5 => '/large']);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('ends the stream on the first frame of large trailers', function () {
    $peer = startH2Driver([], fn (): Response => new Response(200, [], 'ok', new Trailers(
        Future::complete(['x-large' => str_repeat('~', 40_000)]),
    )));

    try {
        $peer->send(h2RequestFrame(1));
        $peer->waitFor(fn (array $frame): bool => $frame['type'] === Http2Parser::DATA);
        $trailers = $peer->waitFor(fn (array $frame): bool => $frame['stream'] === 1);

        expect($trailers['type'])->toBe(Http2Parser::HEADERS)
            ->and($trailers['flags'])->toBe(Http2Parser::END_STREAM);

        $last = $peer->waitFor(fn (array $frame): bool => ($frame['flags'] & Http2Parser::END_HEADERS) !== 0);
        expect($last['type'])->toBe(Http2Parser::CONTINUATION);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('ends a response without waiting for window', function () {
    $queue = new Queue;
    $peer = startH2Driver([], fn (): Response => new Response(200, [], new ReadableIterableStream($queue->pipe())));

    try {
        h2InitialWindow($peer, 10);
        $peer->send(h2RequestFrame(1));
        $queue->pushAsync(str_repeat('a', 10))->ignore();
        $peer->waitFor(fn (array $frame): bool => $frame['type'] === Http2Parser::DATA);

        h2InitialWindow($peer, 0); // Takes the window of the stream to -10.
        delay(0.05);
        $queue->complete();

        expect(h2ReadStreams($peer, [1], 1)[1]['ended'])->toBeTrue();
    } finally {
        $peer->close();
    }
})->group('Http2');

// Lifecycle

it('resets the stream when the handler gives up on the client', function () {
    $peer = startH2Driver([], fn (Request $request) => throw new ClientException($request->getClient(), 'Gone'));

    try {
        $peer->send(h2RequestFrame(1));
        expect($peer->resetCode(1, 1))->toBe(Http2Parser::CANCEL);

        $peer->send(h2RequestFrame(3, method: 'POST', endStream: false));
        expect($peer->resetCode(3, 1))->toBe(Http2Parser::CANCEL);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('resets the stream when the response body fails', function (Closure $exception, int $code) {
    $peer = startH2Driver([], fn (Request $request): Response => new Response(200, [], new ReadableIterableStream(
        (function () use ($exception, $request) {
            yield 'a';
            throw $exception($request);
        })(),
    )));

    try {
        $peer->send(h2RequestFrame(1));
        expect($peer->resetCode(1, 1))->toBe($code);
    } finally {
        $peer->close();
    }
})->with([
    'stream exception' => [fn () => new StreamException('broken'), Http2Parser::INTERNAL_ERROR],
    'client exception without code' => [fn (Request $request) => new ClientException($request->getClient(), 'broken'), Http2Parser::CANCEL],
])->group('Http2');

it('releases the stream after a HEAD response', function () {
    $peer = startH2Driver(['streamTimeout' => 1], fn (): Response => new Response(200, [], 'ok'));

    try {
        $peer->send(h2RequestFrame(1, method: 'HEAD'));

        expect(h2ReadStreams($peer, [1])[1]['ended'])->toBeTrue()
            ->and((new ReflectionProperty($peer->driver, 'streams'))->getValue($peer->driver))->toBe([]);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('sends trailers that are ready after the upload has ended', function () {
    $trailers = new DeferredFuture;
    $peer = startH2Driver([], fn (): Response => new Response(200, [], 'ok', new Trailers($trailers->getFuture())));

    try {
        $peer->send(h2RequestFrame(1, method: 'POST', endStream: false));
        $peer->waitFor(fn (array $frame): bool => $frame['type'] === Http2Parser::DATA);
        delay(0.05);
        $peer->sendFrame(Http2Parser::DATA, Http2Parser::END_STREAM, 1, 'abc');
        delay(0.05);
        $trailers->complete(['x-sum' => 'a']);

        $frame = $peer->waitFor(fn (array $frame): bool => $frame['stream'] === 1, 1);

        expect($frame['type'] ?? null)->toBe(Http2Parser::HEADERS)
            ->and($frame['flags'])->toBe(Http2Parser::END_HEADERS | Http2Parser::END_STREAM);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('answers complete requests and fails unfinished uploads when the client stops sending', function (bool $assertions) {
    $errors = h2WriteLoopErrors($assertions, function (Closure $record) {
        $failure = null;
        $peer = startH2Driver(['streamTimeout' => 60], function (Request $request) use (&$failure): Response {
            if ($request->getUri()->getPath() === '/upload') {
                try {
                    $request->getBody()->buffer();
                } catch (ClientException $failure) {
                    throw $failure;
                }
            }

            delay(0.3);

            return new Response(200, [], 'ok');
        });
        $record();

        try {
            $peer->send(h2RequestFrame(1).h2RequestFrame(3, '/upload', 'POST', false));
            delay(0.05);
            $peer->endInput();
            delay(0.1);

            expect($failure)->toBeInstanceOf(ClientException::class)
                ->and(h2ReadStreams($peer, [1])[1])->toBe(['data' => 2, 'ended' => true, 'reset' => null])
                ->and(h2SecondsUntilClosed($peer, 2))->toBeLessThan(1);
        } finally {
            $peer->close();
        }
    });

    expect($errors)->toBe([]);
})->with($assertions)->group('Http2');

it('closes at once when a response needs window the client can no longer give', function (bool $assertions, Closure $end) {
    $errors = h2WriteLoopErrors($assertions, function (Closure $record) use ($end) {
        $peer = startH2Driver(['streamTimeout' => 60], fn (): Response => new Response(200, [], str_repeat('a', 100)));
        $record();

        try {
            h2InitialWindow($peer, 10);
            $peer->send(h2RequestFrame(1));
            $peer->waitFor(fn (array $frame): bool => $frame['type'] === Http2Parser::DATA);
            $end($peer);

            expect(h2SecondsUntilClosed($peer, 2))->toBeLessThan(1);
        } finally {
            $peer->close();
        }
    });

    expect($errors)->toBe([]);
})->with($assertions)->with([
    'end of input' => [fn (H2RawPeer $peer) => $peer->endInput()],
    'connection error' => [fn (H2RawPeer $peer) => $peer->sendFrame(Http2Parser::PING, Http2Parser::NO_FLAG, 0, 'short')],
])->group('Http2');

it('still receives an upload after the client announced the end of the connection', function () {
    $peer = startH2Driver(['streamTimeout' => 60], fn (Request $request): Response => new Response(200, [], $request->getBody()->buffer()));

    try {
        $peer->send(h2RequestFrame(1, method: 'POST', endStream: false));
        $peer->sendFrame(Http2Parser::GOAWAY, Http2Parser::NO_FLAG, 0, pack('NN', 0, Http2Parser::GRACEFUL_SHUTDOWN));
        delay(0.05);
        $peer->sendFrame(Http2Parser::DATA, Http2Parser::END_STREAM, 1, 'abc');

        expect(h2ReadStreams($peer, [1], 1)[1])->toBe(['data' => 3, 'ended' => true, 'reset' => null])
            ->and(h2SecondsUntilClosed($peer, 2))->toBeLessThan(1);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('finishes a push before it stops', function () {
    $peer = startH2Driver([], function (Request $request): Response {
        $response = new Response(200, [], 'ok');

        if ($request->getUri()->getPath() === '/') {
            $response->push('/pushed');
        } else {
            delay(0.3);
        }

        return $response;
    });

    try {
        $peer->send(h2RequestFrame(1));
        $peer->waitFor(fn (array $frame): bool => $frame['stream'] === 1 && $frame['type'] === Http2Parser::DATA);
        async($peer->driver->stop(...))->ignore();

        expect(h2ReadStreams($peer, [2])[2])->toBe(['data' => 2, 'ended' => true, 'reset' => null]);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('does not wait longer than the connection timeout for window when it stops', function () {
    $peer = startH2Driver(['connectionTimeout' => 1], function (Request $request): Response {
        if ($request->getUri()->getPath() !== '/') {
            return new Response(200, [], str_repeat('a', 100));
        }

        $response = new Response(200, [], 'ok');
        $response->push('/pushed');

        return $response;
    });

    try {
        h2InitialWindow($peer, 10);
        $peer->send(h2RequestFrame(1));
        $peer->waitFor(fn (array $frame): bool => $frame['stream'] === 2 && $frame['type'] === Http2Parser::DATA);

        async($peer->driver->stop(...))->await(new TimeoutCancellation(5));
        expect(h2SecondsUntilClosed($peer, 1))->toBeLessThan(1);
    } finally {
        $peer->close();
    }
})->group('Http2');
