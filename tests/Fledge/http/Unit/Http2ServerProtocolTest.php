<?php

declare(strict_types=1);

use Fledge\Async\DeferredFuture;
use Fledge\Async\Future;
use Fledge\Async\Http\HPack;
use Fledge\Async\Http\Http2\Http2Parser;
use Fledge\Async\Http\InvalidHeaderException;
use Fledge\Async\Http\Server\Request;
use Fledge\Async\Http\Server\Response;
use Fledge\Async\Http\Server\Trailers;
use Fledge\Async\Stream\ReadableIterableStream;
use Fledge\Async\TimeoutCancellation;
use Fledge\Loop;

use function Fledge\Async\async;
use function Fledge\Async\delay;

require_once __DIR__.'/../Fixtures/h2raw.php';

/** @param array<string, string|null> $override Pseudo headers to change, or to leave out with null. */
function h2ProtocolRequest(int $id, array $override = [], array $headers = [], bool $endStream = true): string
{
    $pseudo = array_filter(
        [...[':method' => 'GET', ':scheme' => 'https', ':authority' => 'localhost', ':path' => '/'], ...$override],
        fn (?string $value): bool => $value !== null,
    );

    return Http2Parser::compileFrame(
        (new HPack)->encode([...array_map(null, array_keys($pseudo), array_values($pseudo)), ...$headers]),
        Http2Parser::HEADERS,
        Http2Parser::END_HEADERS | ($endStream ? Http2Parser::END_STREAM : 0),
        $id,
    );
}

/** The type of the first frame that answers a request: HEADERS, or RST_STREAM or GOAWAY if it was refused. */
function h2ProtocolAnswer(H2RawPeer $peer, int $id, float $timeout = 3.0): ?int
{
    return $peer->waitFor(fn (array $frame): bool => $frame['type'] === Http2Parser::GOAWAY
        || ($frame['stream'] === $id && in_array($frame['type'], [Http2Parser::HEADERS, Http2Parser::RST_STREAM], true)), $timeout)['type'] ?? null;
}

/** @return list<array{type:int,flags:int,stream:int,payload:string}> Everything the server sends within $seconds. */
function h2ProtocolFrames(H2RawPeer $peer, float $seconds = 0.3): array
{
    $frames = [];
    $peer->waitFor(function (array $frame) use (&$frames): bool {
        $frames[] = $frame;

        return false;
    }, $seconds);

    return $frames;
}

/** @return array<string, string> */
function h2ProtocolResponseHeaders(H2RawPeer $peer, int $id): array
{
    $frame = $peer->waitFor(fn (array $frame): bool => $frame['type'] === Http2Parser::HEADERS && $frame['stream'] === $id);

    return array_column((new HPack)->decode($frame['payload'], 100_000), 1, 0);
}

function h2ProtocolSetting(H2RawPeer $peer, int $setting, int $value): void
{
    $peer->sendFrame(Http2Parser::SETTINGS, Http2Parser::NO_FLAG, 0, pack('nN', $setting, $value));
}

function h2ProtocolPong(H2RawPeer $peer): bool
{
    $peer->sendFrame(Http2Parser::PING, Http2Parser::NO_FLAG, 0, '12345678');

    $frame = $peer->waitFor(fn (array $frame): bool => in_array($frame['type'], [Http2Parser::PING, Http2Parser::GOAWAY], true));

    return ($frame['type'] ?? null) === Http2Parser::PING;
}

// Streams

it('accepts frames for a pushed stream', function (int $type, int $value) {
    $peer = startH2Driver([], function (Request $request): Response {
        $response = new Response(200, [], str_repeat('a', 100));
        $request->getUri()->getPath() === '/' && $response->push('/pushed');

        return $response;
    });

    try {
        h2ProtocolSetting($peer, Http2Parser::INITIAL_WINDOW_SIZE, 10);
        $peer->send(h2ProtocolRequest(1));
        $peer->waitFor(fn (array $frame): bool => $frame['type'] === Http2Parser::DATA && $frame['stream'] === 2);

        $peer->sendFrame($type, Http2Parser::NO_FLAG, 2, pack('N', $value));
        $peer->send(h2ProtocolRequest(3));
        expect(h2ProtocolAnswer($peer, 3))->toBe(Http2Parser::HEADERS);

        $peer->sendFrame($type, Http2Parser::NO_FLAG, 4, pack('N', $value)); // Never promised.
        expect($peer->goAwayCode())->toBe(Http2Parser::PROTOCOL_ERROR);
    } finally {
        $peer->close();
    }
})->with([
    'RST_STREAM' => [Http2Parser::RST_STREAM, Http2Parser::CANCEL],
    'WINDOW_UPDATE' => [Http2Parser::WINDOW_UPDATE, 100],
])->group('Http2');

it('opens no stream for PRIORITY', function (array $ids) {
    $peer = startH2Driver(['concurrentStreamLimit' => 2]);

    try {
        $peer->send(h2ProtocolRequest(1));
        $peer->waitFor(fn (array $frame): bool => $frame['type'] === Http2Parser::DATA && ($frame['flags'] & Http2Parser::END_STREAM) !== 0);
        delay(0.05);

        foreach ($ids as $id) {
            $peer->sendFrame(Http2Parser::PRIORITY, Http2Parser::NO_FLAG, $id, pack('NC', 0, 15));
        }

        $peer->send(h2ProtocolRequest(21));
        expect(h2ProtocolAnswer($peer, 21))->toBe(Http2Parser::HEADERS);
    } finally {
        $peer->close();
    }
})->with([
    'closed stream' => [[1, 1, 1]],
    'idle streams' => [[3, 5, 7]],
    'server stream' => [[2]],
])->group('Http2');

it('keeps the connection after a malformed header block with priority', function () {
    $peer = startH2Driver();

    try {
        $block = (new HPack)->encode([[':method', 'POST'], [':scheme', 'https'], [':authority', 'localhost'], [':path', '/'], ['X-Upper', 'a']]);
        $peer->sendFrame(Http2Parser::HEADERS, Http2Parser::END_HEADERS | Http2Parser::PRIORITY_FLAG, 1, pack('NC', 0, 15).$block);
        $peer->sendFrame(Http2Parser::DATA, Http2Parser::END_STREAM, 1, 'abc');
        expect($peer->resetCode(1))->toBe(Http2Parser::PROTOCOL_ERROR);

        $peer->send(h2ProtocolRequest(3));
        expect(h2ProtocolAnswer($peer, 3))->toBe(Http2Parser::HEADERS);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('ignores the rest of an upload after it has reset the stream', function () {
    $peer = startH2Driver(['bodySizeLimit' => 10], function (Request $request): Response {
        $request->getBody()->buffer();

        return new Response(200, [], 'ok');
    });

    try {
        $peer->send(h2ProtocolRequest(1, endStream: false));

        for ($i = 0; $i < 20; $i++) {
            $peer->sendFrame(Http2Parser::DATA, Http2Parser::NO_FLAG, 1, str_repeat('a', 5000));
        }

        $peer->sendFrame(Http2Parser::DATA, Http2Parser::END_STREAM, 1, 'a');
        $frames = h2ProtocolFrames($peer);
        $resets = array_filter($frames, fn (array $frame): bool => $frame['type'] === Http2Parser::RST_STREAM);
        $updates = array_filter($frames, fn (array $frame): bool => $frame['type'] === Http2Parser::WINDOW_UPDATE && $frame['stream'] === 0);

        expect($resets)->toHaveCount(1)
            ->and($updates)->not->toBeEmpty();

        $peer->sendFrame(Http2Parser::DATA, Http2Parser::NO_FLAG, 1, 'a'); // The upload had ended.
        expect($peer->resetCode(1))->toBe(Http2Parser::STREAM_CLOSED);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('counts every stream error toward the reset limit', function (int $type, string $payload) {
    $peer = startH2Driver();

    try {
        $peer->send(h2ProtocolRequest(1));
        $peer->waitFor(fn (array $frame): bool => $frame['type'] === Http2Parser::DATA && ($frame['flags'] & Http2Parser::END_STREAM) !== 0);
        delay(0.05);

        $peer->send(str_repeat(Http2Parser::compileFrame($payload, $type, Http2Parser::NO_FLAG, 1), 20));

        expect($peer->goAwayCode())->toBe(Http2Parser::ENHANCE_YOUR_CALM);
    } finally {
        $peer->close();
    }
})->with([
    'DATA' => [Http2Parser::DATA, 'a'],
    'WINDOW_UPDATE' => [Http2Parser::WINDOW_UPDATE, "\0\0\0\0"],
])->group('Http2');

// Timeouts and pings

it('accepts keepalive pings and does not close an idle connection early for them', function () {
    $peer = startH2Driver(['connectionTimeout' => 10]);

    try {
        for ($i = 0; $i < 5; $i++) {
            expect(h2ProtocolPong($peer))->toBeTrue();
        }

        delay(5.1);
        expect(h2ProtocolPong($peer))->toBeTrue();

        delay(2.4);
        expect(h2ProtocolPong($peer))->toBeTrue();
    } finally {
        $peer->close();
    }
})->group('Http2');

it('gives a new connection its full timeout after the event loop was blocked', function () {
    startH2Driver()->close(); // Starts the timeout queue, which all connections share.
    delay(0.01);
    sleep(3);

    $peer = startH2Driver(['connectionTimeout' => 2]);

    try {
        delay(1);
        $peer->send(h2ProtocolRequest(1));
        expect(h2ProtocolAnswer($peer, 1))->toBe(Http2Parser::HEADERS);
    } finally {
        $peer->close();
    }
})->group('Http2');

// Requests

it('takes the host from the Host header without :authority', function () {
    $host = null;
    $peer = startH2Driver([], function (Request $request) use (&$host): Response {
        $host = $request->getUri()->getHost();

        return new Response(200, [], 'ok');
    });

    try {
        $peer->send(h2ProtocolRequest(1, [':authority' => null], [['host', 'example.com']]));
        expect(h2ProtocolAnswer($peer, 1))->toBe(Http2Parser::HEADERS)
            ->and($host)->toBe('example.com');

        $peer->send(h2ProtocolRequest(3, [':authority' => null]));
        expect($peer->resetCode(3))->toBe(Http2Parser::PROTOCOL_ERROR);

        $peer->send(h2ProtocolRequest(5, [':authority' => null], [['host', 'a.com'], ['host', 'b.com']]));
        expect($peer->resetCode(5))->toBe(Http2Parser::PROTOCOL_ERROR);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('refuses a content-length on a request that ends with its headers', function () {
    $called = false;
    $peer = startH2Driver([], function () use (&$called): Response {
        $called = true;

        return new Response(200, [], 'ok');
    });

    try {
        $peer->send(h2ProtocolRequest(1, [':method' => 'POST'], [['content-length', '5']]));
        expect($peer->resetCode(1, 1))->toBe(Http2Parser::PROTOCOL_ERROR)
            ->and($called)->toBeFalse();
    } finally {
        $peer->close();
    }
})->group('Http2');

it('reads the announced trailer fields over HTTP/2', function () {
    $fields = $value = null;
    $peer = startH2Driver([], function (Request $request) use (&$fields, &$value): Response {
        $fields = $request->getTrailers()->getFields();
        $value = $request->getTrailers()->await()->getHeader('x-sum');

        return new Response(200, [], 'ok');
    });

    try {
        $peer->send(h2ProtocolRequest(1, [':method' => 'POST'], [['trailer', 'X-Sum, Content-Length,']], false));
        $peer->sendFrame(Http2Parser::HEADERS, Http2Parser::END_HEADERS | Http2Parser::END_STREAM, 1, (new HPack)->encode([['x-sum', 'a']]));

        expect(h2ProtocolAnswer($peer, 1))->toBe(Http2Parser::HEADERS)
            ->and($fields)->toBe(['x-sum'])
            ->and($value)->toBe('a');
    } finally {
        $peer->close();
    }
})->group('Http2');

it('reads the announced trailer fields over HTTP/1.1', function () {
    require_once __DIR__.'/../Fixtures/raw_http1.php';

    $fields = $value = null;
    [$server, $port] = startHttp1RawServer(new Fledge\Async\Http\Server\RequestHandler\ClosureRequestHandler(
        function (Request $request) use (&$fields, &$value): Response {
            $fields = $request->getTrailers()->getFields();
            $request->getBody()->buffer();
            $value = $request->getTrailers()->await()->getHeader('x-sum');

            return new Response(200, [], 'ok');
        },
    ));

    try {
        $response = rawHttp1Exchange($port, "POST / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n"
            ."Trailer: X-Sum, Content-Length,\r\nTransfer-Encoding: chunked\r\n\r\n1\r\na\r\n0\r\nX-Sum: a\r\n\r\n");

        expect(rawHttp1Status($response))->toBe(200)
            ->and($fields)->toBe(['x-sum'])
            ->and($value)->toBe('a');
    } finally {
        $server->stop();
    }
})->group('Http2');

it('does not fail the trailers when an announced field is not sent over HTTP/2', function (int $type, string $payload) {
    $headers = null;
    $peer = startH2Driver([], function (Request $request) use (&$headers): Response {
        $headers = $request->getTrailers()->await()->getHeaders();

        return new Response(200, [], 'ok');
    });

    try {
        $peer->send(h2ProtocolRequest(1, [':method' => 'POST'], [['trailer', 'x-sum']], false));
        $peer->sendFrame($type, Http2Parser::END_HEADERS | Http2Parser::END_STREAM, 1, $payload);

        expect(h2ProtocolResponseHeaders($peer, 1)[':status'])->toBe('200')
            ->and($headers)->toBe($payload === '' ? [] : ['x-other' => ['a']]);
    } finally {
        $peer->close();
    }
})->with([
    'no trailers' => [Http2Parser::DATA, ''],
    'another field' => [Http2Parser::HEADERS, (new HPack)->encode([['x-other', 'a']])],
])->group('Http2');

it('does not fail the trailers when an announced field is not sent over HTTP/1.1', function (string $headers, string $body) {
    require_once __DIR__.'/../Fixtures/raw_http1.php';

    [$server, $port] = startHttp1RawServer(new Fledge\Async\Http\Server\RequestHandler\ClosureRequestHandler(
        function (Request $request): Response {
            $request->getBody()->buffer();
            $request->getTrailers()->await();

            return new Response(200, [], 'ok');
        },
    ));

    try {
        $response = rawHttp1Exchange($port, "POST / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\nTrailer: x-sum\r\n{$headers}\r\n{$body}");

        expect(rawHttp1Status($response))->toBe(200);
    } finally {
        $server->stop();
    }
})->with([
    'chunked' => ["Transfer-Encoding: chunked\r\n", "1\r\na\r\n0\r\n\r\n"],
    'content-length' => ["Content-Length: 1\r\n", 'a'],
])->group('Http2');

it('still checks the fields of trailers made by the application', function () {
    $trailers = new Trailers(Future::complete(['x-other' => 'a']), ['x-sum']);

    expect(fn () => $trailers->await())->toThrow(InvalidHeaderException::class)
        ->and(fn () => new Trailers(Future::complete([]), ['content-length']))->toThrow(InvalidHeaderException::class);
})->group('Http2');

// Responses

it('completes a response without a body that has a content-length', function (int $status) {
    $peer = startH2Driver([], fn (): Response => new Response($status, ['content-length' => '100']));

    try {
        $peer->send(h2ProtocolRequest(1));
        $frames = array_filter(h2ProtocolFrames($peer), fn (array $frame): bool => $frame['stream'] === 1);

        expect(array_column($frames, 'type'))->toBe([Http2Parser::HEADERS, Http2Parser::DATA])
            ->and(end($frames)['flags'])->toBe(Http2Parser::END_STREAM);
    } finally {
        $peer->close();
    }
})->with([204, 304])->group('Http2');

it('drops response headers that are only valid in HTTP/1.1', function () {
    $peer = startH2Driver([], fn (): Response => new Response(200, ['upgrade' => 'h2c', 'proxy-connection' => 'close', 'x-kept' => 'a']));

    try {
        $peer->send(h2ProtocolRequest(1));
        $headers = h2ProtocolResponseHeaders($peer, 1);

        expect($headers)->toHaveKey('x-kept')
            ->not->toHaveKey('upgrade')
            ->not->toHaveKey('proxy-connection');
    } finally {
        $peer->close();
    }
})->group('Http2');

it('respects the stream limit of the client for pushes', function (int $limit) {
    $peer = startH2Driver([], function (Request $request): Response {
        $response = new Response(200, [], 'ok');

        if ($request->getUri()->getPath() === '/') {
            $response->push('/a');
            $response->push('/b');
        }

        return $response;
    });

    try {
        h2ProtocolSetting($peer, Http2Parser::MAX_CONCURRENT_STREAMS, $limit);
        $peer->send(h2ProtocolRequest(1));
        $frames = h2ProtocolFrames($peer);

        expect(array_filter($frames, fn (array $frame): bool => $frame['type'] === Http2Parser::PUSH_PROMISE))->toHaveCount($limit)
            ->and(array_filter($frames, fn (array $frame): bool => $frame['type'] === Http2Parser::HEADERS))->toHaveCount($limit + 1);
    } finally {
        $peer->close();
    }
})->with([0, 1, 2])->group('Http2');

it('promises no stream on a pushed stream', function () {
    $peer = startH2Driver([], function (Request $request): Response {
        $response = new Response(200, [], 'ok');
        $response->push($request->getUri()->getPath() === '/' ? '/a' : '/b');

        return $response;
    });

    try {
        $peer->send(h2ProtocolRequest(1));
        $promises = array_filter(h2ProtocolFrames($peer), fn (array $frame): bool => $frame['type'] === Http2Parser::PUSH_PROMISE);

        expect(array_column($promises, 'stream'))->toBe([1]);
    } finally {
        $peer->close();
    }
})->group('Http2');

// Settings

it('closes the connection when a new initial window overflows a stream window', function () {
    $peer = startH2Driver([], function (): Response {
        delay(1);

        return new Response(200, [], 'ok');
    });

    try {
        $peer->send(h2ProtocolRequest(1));
        $peer->sendFrame(Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG, 1, pack('N', 100));
        h2ProtocolSetting($peer, Http2Parser::INITIAL_WINDOW_SIZE, 0x7FFFFFFF);

        expect($peer->goAwayCode())->toBe(Http2Parser::FLOW_CONTROL_ERROR);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('applies the header table size of the client', function () {
    $peer = startH2Driver();

    try {
        h2ProtocolSetting($peer, Http2Parser::HEADER_TABLE_SIZE, 0);
        $peer->send(h2ProtocolRequest(1));
        $frame = $peer->waitFor(fn (array $frame): bool => $frame['type'] === Http2Parser::HEADERS);

        expect(bin2hex($frame['payload'][0]))->toBe('20'); // Dynamic table size update to 0.
    } finally {
        $peer->close();
    }
})->group('Http2');

// Upgrade from HTTP/1.1

it('serves the upgraded request and later ones', function (string $body) {
    $peer = startH2cDriver(
        "POST / HTTP/1.1\r\nContent-Length: ".strlen($body)."\r\n",
        $body,
        handler: fn (Request $request): Response => new Response(200, [], 'got '.$request->getBody()->buffer()),
        settings: pack('nN', Http2Parser::INITIAL_WINDOW_SIZE, 1000),
    );

    try {
        $peer->send(Http2Parser::PREFACE);
        $peer->sendFrame(Http2Parser::SETTINGS, Http2Parser::NO_FLAG, 0);
        $frames = h2ProtocolFrames($peer);

        $data = implode(array_column(array_filter($frames, fn (array $frame): bool => $frame['type'] === Http2Parser::DATA && $frame['stream'] === 1), 'payload'));
        $acks = array_filter($frames, fn (array $frame): bool => $frame['type'] === Http2Parser::SETTINGS && $frame['flags'] === Http2Parser::ACK);

        expect($data)->toBe("got {$body}")
            ->and($acks)->toHaveCount(1); // The 101 response acknowledges the settings of the upgrade request.

        $peer->send(h2ProtocolRequest(3));
        expect(h2ProtocolAnswer($peer, 3))->toBe(Http2Parser::HEADERS);
    } finally {
        $peer->close();
    }
})->with(['without body' => '', 'with body' => 'abc'])->group('Http2');

it('does not time out an upgraded request while the handler works', function (string $body) {
    $peer = startH2cDriver(
        "POST / HTTP/1.1\r\nContent-Length: ".strlen($body)."\r\n",
        $body,
        ['connectionTimeout' => 1],
        function (Request $request): Response {
            $request->getBody()->buffer();
            delay(3);

            return new Response(200, [], 'ok');
        },
    );

    try {
        $peer->send(Http2Parser::PREFACE);
        $peer->sendFrame(Http2Parser::SETTINGS, Http2Parser::NO_FLAG, 0);

        expect(h2ProtocolAnswer($peer, 1, 5))->toBe(Http2Parser::HEADERS);
    } finally {
        $peer->close();
    }
})->with(['without body' => '', 'with body' => 'abc'])->group('Http2');

it('does not time out the upload of an upgraded request while it makes progress', function () {
    $peer = startH2cDriver(
        "POST / HTTP/1.1\r\nContent-Length: 8\r\n",
        driverArgs: ['connectionTimeout' => 1],
        handler: fn (Request $request): Response => new Response(200, [], $request->getBody()->buffer()),
    );

    try {
        for ($i = 0; $i < 8; $i++) {
            $peer->send('a');
            delay(0.5);
        }

        expect(h2ProtocolAnswer($peer, 1))->toBe(Http2Parser::HEADERS);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('keeps the event loop running when the upload of an upgraded request fails', function (bool $assertions, bool $disconnect) {
    $previous = ini_set('zend.assertions', $assertions ? '1' : '0');
    $errors = [];

    try {
        $peer = startH2cDriver(
            "POST / HTTP/1.1\r\nContent-Length: 8\r\n",
            'abc',
            ['connectionTimeout' => 1],
            fn (Request $request): Response => new Response(200, [], $request->getBody()->buffer()),
        );

        Loop::setErrorHandler(function (Throwable $e) use (&$errors): void {
            $errors[] = $e::class.': '.$e->getMessage();
        });

        if ($disconnect) {
            $peer->endInput();
            delay(0.1);
        } else {
            expect($peer->resetCode(1, 4))->toBe(Http2Parser::CANCEL)
                ->and($peer->goAwayCode(4))->not->toBeNull(); // Nothing else is open on the connection.
            delay(0.1);
        }

        gc_collect_cycles(); // A failed future reports itself when it is destroyed.
        delay(0.05);
        $peer->close();
    } finally {
        ini_set('zend.assertions', (string) $previous);
        Loop::setErrorHandler(null);
    }

    expect($errors)->toBe([]);
})->with(['assertions on' => true, 'assertions off' => false])
    ->with(['client disconnects' => true, 'client stalls' => false])
    ->group('Http2');

it('closes the connection when the upload of an upgraded request is too large', function () {
    $peer = startH2cDriver(
        "POST / HTTP/1.1\r\nContent-Length: 8\r\n",
        'abcdefgh',
        ['bodySizeLimit' => 4],
        fn (Request $request): Response => new Response(200, [], $request->getBody()->buffer()),
    );

    try {
        expect($peer->resetCode(1))->toBe(Http2Parser::CANCEL);

        $start = microtime(true);
        h2ProtocolFrames($peer, 2);
        expect(microtime(true) - $start)->toBeLessThan(1);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('closes the connection on invalid settings in the upgrade request', function () {
    $peer = startH2cDriver("GET / HTTP/1.1\r\n", settings: 'short');

    try {
        expect($peer->goAwayCode())->toBe(Http2Parser::FRAME_SIZE_ERROR);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('finishes the running responses of an upgraded connection before it stops', function (string $firstPart, string $secondPart) {
    $peer = startH2cDriver(
        "POST / HTTP/1.1\r\nContent-Length: ".strlen($firstPart.$secondPart)."\r\n",
        $firstPart,
        handler: function (Request $request): Response {
            $body = $request->getBody()->buffer();
            delay(0.3);

            return new Response(200, [], "got {$body}");
        },
    );

    try {
        delay(0.05);
        $stop = async($peer->driver->stop(...));
        delay(0.05);
        $peer->send($secondPart.Http2Parser::PREFACE);
        $peer->sendFrame(Http2Parser::SETTINGS, Http2Parser::NO_FLAG, 0);

        $start = microtime(true);
        $frames = h2ProtocolFrames($peer, 3);
        $elapsed = microtime(true) - $start;
        $stop->await(new TimeoutCancellation(1));

        $types = array_column($frames, 'type');
        $data = array_filter($frames, fn (array $frame): bool => $frame['type'] === Http2Parser::DATA);

        expect($types)->toContain(Http2Parser::GOAWAY)
            ->and(array_search(Http2Parser::GOAWAY, $types, true))->toBeLessThan(array_search(Http2Parser::HEADERS, $types, true))
            ->and(implode(array_column($data, 'payload')))->toBe("got {$firstPart}{$secondPart}")
            ->and($elapsed)->toBeLessThan(1.5);
    } finally {
        $peer->close();
    }
})->with(['complete request' => ['', ''], 'unfinished upload' => ['abc', 'def']])->group('Http2');

it('stops an idle upgraded connection', function () {
    $peer = startH2cDriver("GET / HTTP/1.1\r\n");

    try {
        $peer->send(Http2Parser::PREFACE);
        $peer->sendFrame(Http2Parser::SETTINGS, Http2Parser::NO_FLAG, 0);
        $peer->waitFor(fn (array $frame): bool => $frame['type'] === Http2Parser::DATA && ($frame['flags'] & Http2Parser::END_STREAM) !== 0);

        async($peer->driver->stop(...))->await(new TimeoutCancellation(2));
        expect($peer->goAwayCode(1))->toBe(Http2Parser::GRACEFUL_SHUTDOWN);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('applies the settings of the upgrade request before the response starts', function () {
    $peer = startH2cDriver(
        "POST / HTTP/1.1\r\nContent-Length: 8\r\n",
        'abc',
        handler: fn (): Response => new Response(200, [], str_repeat('a', 100)),
        settings: pack('nN', Http2Parser::INITIAL_WINDOW_SIZE, 10),
    );

    try {
        $data = array_filter(h2ProtocolFrames($peer), fn (array $frame): bool => $frame['type'] === Http2Parser::DATA);

        expect(strlen(implode(array_column($data, 'payload'))))->toBe(10);
    } finally {
        $peer->close();
    }
})->group('Http2');

// Request bodies

it('collects the parts of a request body that the handler has not read yet', function () {
    $body = null;
    $chunks = 0;
    $read = new DeferredFuture;
    $peer = startH2Driver([], function (Request $request) use (&$body, &$chunks, $read): Response {
        $read->getFuture()->await();

        while (null !== $chunk = $request->getBody()->read()) {
            $body .= $chunk;
            $chunks++;
        }

        return new Response(200, [], 'ok');
    });

    try {
        $peer->send(h2ProtocolRequest(1, [':method' => 'POST'], endStream: false));
        $expected = str_repeat('a', 10_000).str_repeat('b', 10_000).str_repeat('c', 13_000);

        foreach (str_split($expected, 10_000) as $part) {
            $peer->sendFrame(Http2Parser::DATA, Http2Parser::NO_FLAG, 1, $part);
        }

        delay(0.05);
        gc_collect_cycles();
        $before = memory_get_usage();

        for ($i = 0; $i < 2000; $i++) {
            $peer->sendFrame(Http2Parser::DATA, Http2Parser::NO_FLAG, 1, $part = chr(65 + $i % 26));
            $expected .= $part;
        }

        delay(0.1);
        expect(memory_get_usage() - $before)->toBeLessThan(500_000);

        $read->complete();
        $update = $peer->waitFor(fn (array $frame): bool => $frame['type'] === Http2Parser::WINDOW_UPDATE && $frame['stream'] === 1);
        expect(unpack('N', $update['payload'])[1])->toBe(65_535);

        $peer->sendFrame(Http2Parser::DATA, Http2Parser::END_STREAM, 1, 'end');
        expect(h2ProtocolAnswer($peer, 1))->toBe(Http2Parser::HEADERS)
            ->and($body === $expected.'end')->toBeTrue()
            ->and($chunks)->toBeLessThan(20);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('returns the window of every part of an upload', function (bool $slow) {
    $length = 1_000_000;
    $peer = startH2Driver(['bodySizeLimit' => $length], function (Request $request) use ($slow): Response {
        $sum = 0;

        while (null !== $chunk = $request->getBody()->read()) {
            $sum += strlen($chunk);
            $slow && delay(0.001);
        }

        return new Response(200, ['x-length' => (string) $sum], 'ok');
    });

    try {
        $peer->send(h2ProtocolRequest(1, [':method' => 'POST'], endStream: false));
        $windows = [0 => 65_535, 1 => 65_535];

        for ($sent = 0; $sent < $length; $sent += $size) {
            $size = min(3000, $length - $sent);

            while (min($windows) < $size) {
                $update = $peer->waitFor(fn (array $frame): bool => $frame['type'] === Http2Parser::WINDOW_UPDATE, 2);
                expect($update)->not->toBeNull();
                $windows[$update['stream']] += unpack('N', $update['payload'])[1];
            }

            $peer->sendFrame(Http2Parser::DATA, $sent + $size === $length ? Http2Parser::END_STREAM : Http2Parser::NO_FLAG, 1, str_repeat('a', $size));
            $windows = [$windows[0] - $size, $windows[1] - $size];
        }

        expect(h2ProtocolResponseHeaders($peer, 1)['x-length'])->toBe((string) $length);
    } finally {
        $peer->close();
    }
})->with(['fast handler' => false, 'slow handler' => true])->group('Http2');

it('serves other requests when the handler does not read an upload', function () {
    $peer = startH2Driver([], fn (): Response => new Response(200, [], 'ok'));

    try {
        $peer->send(h2ProtocolRequest(1, [':method' => 'POST'], endStream: false));

        for ($i = 0; $i < 6; $i++) {
            $peer->sendFrame(Http2Parser::DATA, Http2Parser::NO_FLAG, 1, str_repeat('a', 10_000));
        }

        $peer->sendFrame(Http2Parser::DATA, Http2Parser::END_STREAM, 1, 'a');
        $peer->send(h2ProtocolRequest(3));

        expect(h2ProtocolAnswer($peer, 3))->toBe(Http2Parser::HEADERS);
        delay(0.05);
        expect((new ReflectionProperty($peer->driver, 'streams'))->getValue($peer->driver))->toBe([]);
    } finally {
        $peer->close();
    }
})->group('Http2');

// Connections

it('frees the driver when the connection ends', function (Closure $end) {
    $drivers = [];

    for ($i = 0; $i < 5; $i++) {
        $peer = startH2Driver();
        $peer->send(h2ProtocolRequest(1));
        $peer->waitFor(fn (array $frame): bool => $frame['type'] === Http2Parser::DATA && ($frame['flags'] & Http2Parser::END_STREAM) !== 0);
        $drivers[] = WeakReference::create($peer->driver);
        $end($peer);
        delay(0.05);
        $peer->close();
        unset($peer);
    }

    delay(0.05);
    gc_collect_cycles();

    expect(array_filter($drivers, fn (WeakReference $driver): bool => $driver->get() !== null))->toBe([]);
})->with([
    'client closes' => [fn (H2RawPeer $peer) => $peer->close()],
    'client ends its input' => [fn (H2RawPeer $peer) => $peer->endInput()],
    'client error' => [fn (H2RawPeer $peer) => $peer->sendFrame(Http2Parser::PING, Http2Parser::NO_FLAG, 0, 'short')],
    'server stops' => [fn (H2RawPeer $peer) => $peer->driver->stop()],
])->group('Http2');

it('accepts the pings with which clients measure the round trip during a download', function () {
    $peer = startH2Driver([], fn (): Response => new Response(200, [], new ReadableIterableStream((function () {
        for ($i = 0; $i < 70; $i++) {
            yield 'a';
            delay(0.1);
        }
    })())));

    try {
        $peer->send(h2ProtocolRequest(1));
        $peer->waitFor(fn (array $frame): bool => $frame['type'] === Http2Parser::DATA);

        $ping = Http2Parser::compileFrame('12345678', Http2Parser::PING, Http2Parser::NO_FLAG);
        $peer->send(str_repeat($ping, 4)); // The schedule of the HttpClient of .NET.

        for ($i = 0; $i < 3; $i++) {
            expect(array_column(h2ProtocolFrames($peer, 2), 'type'))->not->toContain(Http2Parser::GOAWAY);
            $peer->send($ping);
        }

        $end = $peer->waitFor(fn (array $frame): bool => ($frame['type'] === Http2Parser::DATA && ($frame['flags'] & Http2Parser::END_STREAM) !== 0)
            || $frame['type'] === Http2Parser::GOAWAY);
        expect($end['type'] ?? null)->toBe(Http2Parser::DATA);
    } finally {
        $peer->close();
    }
})->group('Http2');

// Response timeouts

/** Starts 12 downloads that together need more than the connection window. */
function h2ProtocolDownloads(): H2RawPeer
{
    $peer = startH2Driver(['streamTimeout' => 1], fn (): Response => new Response(200, [], str_repeat('a', 50_000)));

    for ($id = 1; $id < 24; $id += 2) {
        $peer->send(h2ProtocolRequest($id));
    }

    return $peer;
}

it('keeps parallel downloads while the client gives window to the connection', function (int $updates) {
    $peer = h2ProtocolDownloads();

    try {
        $types = [];

        for ($i = 0; $i < 12; $i++) {
            $types = [...$types, ...array_column(h2ProtocolFrames($peer, 0.4), 'type')];
            $peer->send(str_repeat(Http2Parser::compileFrame(pack('N', intdiv(16_384, $updates)), Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG), $updates));
        }

        expect($types)->toContain(Http2Parser::DATA)
            ->not->toContain(Http2Parser::RST_STREAM)
            ->not->toContain(Http2Parser::GOAWAY);
    } finally {
        $peer->close();
    }
})->with(['one update' => 1, 'four updates at once' => 4])->group('Http2');

it('restarts the timeout when a small part of the response has been sent', function (Closure $response) {
    $peer = startH2Driver(['streamTimeout' => 2], $response);

    try {
        h2ProtocolSetting($peer, Http2Parser::INITIAL_WINDOW_SIZE, 0);
        $peer->send(h2ProtocolRequest(1));
        delay(1.8);
        $peer->sendFrame(Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG, 1, pack('N', 10_000));

        $end = $peer->waitFor(fn (array $frame): bool => $frame['stream'] === 1
            && ($frame['type'] === Http2Parser::RST_STREAM || ($frame['flags'] & Http2Parser::END_STREAM) !== 0), 4);

        expect($end['type'] ?? null)->toBeIn([Http2Parser::DATA, Http2Parser::HEADERS]);
    } finally {
        $peer->close();
    }
})->with([
    'slow events' => [fn (): Response => new Response(200, [], new ReadableIterableStream((function () {
        yield str_repeat('a', 500);
        delay(3.6); // Runs while the first event waits for window.
        yield str_repeat('b', 500);
    })()))],
    'slow trailers' => [fn (): Response => new Response(200, [], str_repeat('a', 500), new Trailers(async(function (): array {
        delay(3.6);

        return ['x-sum' => 'a'];
    })))],
])->group('Http2');

it('resets downloads without window but keeps the connection', function (int $increment) {
    $peer = h2ProtocolDownloads();

    try {
        $types = [];

        for ($i = 0; $i < 8; $i++) {
            $types = [...$types, ...array_column(h2ProtocolFrames($peer, 0.4), 'type')];
            $increment && $peer->sendFrame(Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG, 0, pack('N', $increment));
        }

        expect(array_count_values($types)[Http2Parser::RST_STREAM] ?? 0)->toBe(11)
            ->and($types)->not->toContain(Http2Parser::GOAWAY);

        $peer->send(h2ProtocolRequest(25, [':method' => 'HEAD']));
        expect(h2ProtocolAnswer($peer, 25))->toBe(Http2Parser::HEADERS);
    } finally {
        $peer->close();
    }
})->with(['nothing' => 0, 'one byte at a time' => 1])->group('Http2');

it('resets a download whose stream window grows by one byte at a time', function () {
    $peer = startH2Driver(['streamTimeout' => 1], fn (): Response => new Response(200, [], str_repeat('a', 50_000)));

    try {
        h2ProtocolSetting($peer, Http2Parser::INITIAL_WINDOW_SIZE, 10);
        $peer->send(h2ProtocolRequest(1));
        $types = [];

        for ($i = 0; $i < 16; $i++) {
            $types = [...$types, ...array_column(h2ProtocolFrames($peer, 0.2), 'type')];
            $peer->sendFrame(Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG, 1, pack('N', 1));
        }

        expect($types)->toContain(Http2Parser::RST_STREAM);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('ends a response with empty trailers', function () {
    $peer = startH2Driver([], fn (): Response => new Response(200, [], 'ok', new Trailers(Future::complete([]))));

    try {
        $peer->send(h2ProtocolRequest(1));
        $end = $peer->waitFor(fn (array $frame): bool => $frame['type'] === Http2Parser::RST_STREAM || ($frame['flags'] & Http2Parser::END_STREAM) !== 0 && $frame['stream'] === 1);

        expect($end['type'] ?? null)->toBe(Http2Parser::DATA);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('sends nothing on a stream after its reset', function () {
    $peer = startH2Driver([], fn (): Response => new Response(200, [], str_repeat('a', 2_000_000)));

    try {
        h2ProtocolSetting($peer, Http2Parser::INITIAL_WINDOW_SIZE, 0x7FFFFFFF);
        $peer->sendFrame(Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG, 0, pack('N', 10_000_000));
        $peer->send(h2ProtocolRequest(1));
        delay(0.05); // The response fills the socket.
        $peer->sendFrame(Http2Parser::WINDOW_UPDATE, Http2Parser::NO_FLAG, 1, pack('N', 0));
        delay(0.05);

        $types = array_column(array_filter(h2ProtocolFrames($peer, 0.5), fn (array $frame): bool => $frame['stream'] === 1), 'type');

        expect($types)->toContain(Http2Parser::RST_STREAM)
            ->and(end($types))->toBe(Http2Parser::RST_STREAM);
    } finally {
        $peer->close();
    }
})->group('Http2');
