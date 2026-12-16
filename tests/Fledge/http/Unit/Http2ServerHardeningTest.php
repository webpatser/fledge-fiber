<?php

declare(strict_types=1);

use Fledge\Async\Http\Http2\Http2Parser;
use Fledge\Async\Http\Server\Driver\HttpDriver;

require_once __DIR__.'/../Fixtures/h2raw.php';

it('resets a stream that sends more DATA than the advertised window', function () {
    $peer = startH2Driver();

    try {
        $peer->openStream(1);

        // 4 x 16384 = 65536 bytes, one more than the 65535 byte stream window.
        for ($i = 0; $i < 4; $i++) {
            $peer->sendFrame(Http2Parser::DATA, 0, 1, str_repeat('a', 16384));
        }

        expect($peer->resetCode(1))->toBe(Http2Parser::FLOW_CONTROL_ERROR);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('closes the connection when DATA exceeds the connection window', function () {
    $peer = startH2Driver();

    try {
        $peer->openStream(1);

        // Let the server process the HEADERS frame first (it tops up a low connection window).
        $peer->sendFrame(Http2Parser::PING, 0, 0, '12345678');
        $peer->waitFor(fn (array $f) => $f['type'] === Http2Parser::PING && ($f['flags'] & Http2Parser::ACK) !== 0);

        $window = new ReflectionProperty($peer->driver, 'serverWindow');
        $window->setValue($peer->driver, 10);

        $peer->sendFrame(Http2Parser::DATA, 0, 1, str_repeat('a', 100));

        expect($peer->goAwayCode())->toBe(Http2Parser::FLOW_CONTROL_ERROR);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('does not reset a stream within the window when the peer advertises a small initial window', function () {
    $peer = startH2Driver();

    try {
        // Peer SETTINGS_INITIAL_WINDOW_SIZE = 0 limits what the server may send, not what it receives.
        $peer->sendFrame(Http2Parser::SETTINGS, 0, 0, pack('nN', Http2Parser::INITIAL_WINDOW_SIZE, 0));
        $peer->openStream(1);
        $peer->sendFrame(Http2Parser::DATA, 0, 1, str_repeat('a', 1000));

        expect($peer->resetCode(1, 0.5))->toBeNull();
    } finally {
        $peer->close();
    }
})->group('Http2');

it('closes the connection with ENHANCE_YOUR_CALM on a flood of PRIORITY frames', function () {
    $peer = startH2Driver();

    try {
        $priority = pack('NC', 0, 15);
        $frame = Http2Parser::compileFrame($priority, Http2Parser::PRIORITY, 0, 1);

        $peer->send(str_repeat($frame, HttpDriver::DEFAULT_LOW_VALUE_FRAME_LIMIT + 1));

        expect($peer->goAwayCode())->toBe(Http2Parser::ENHANCE_YOUR_CALM);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('closes the connection with ENHANCE_YOUR_CALM on a flood of empty DATA frames', function () {
    $peer = startH2Driver();

    try {
        $peer->openStream(1);
        $frame = Http2Parser::compileFrame('', Http2Parser::DATA, 0, 1);

        $peer->send(str_repeat($frame, HttpDriver::DEFAULT_LOW_VALUE_FRAME_LIMIT + 1));

        expect($peer->goAwayCode())->toBe(Http2Parser::ENHANCE_YOUR_CALM);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('does not count ordinary frames toward the low-value limit', function () {
    $peer = startH2Driver();

    try {
        $ping = Http2Parser::compileFrame('12345678', Http2Parser::PING, Http2Parser::ACK, 0);

        // PING acks are ignored by the driver and must not trip the flood limit.
        $peer->send(str_repeat($ping, HttpDriver::DEFAULT_LOW_VALUE_FRAME_LIMIT + 1));

        expect($peer->goAwayCode(0.5))->toBeNull();
    } finally {
        $peer->close();
    }
})->group('Http2');

it('trips a lower configured low-value frame limit earlier', function () {
    $peer = startH2Driver(['lowValueFrameLimit' => 50]);

    try {
        $frame = Http2Parser::compileFrame(pack('NC', 0, 15), Http2Parser::PRIORITY, 0, 1);

        $peer->send(str_repeat($frame, 51));

        expect($peer->goAwayCode())->toBe(Http2Parser::ENHANCE_YOUR_CALM);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('does not trip a higher configured low-value frame limit at the default count', function () {
    $peer = startH2Driver(['lowValueFrameLimit' => HttpDriver::DEFAULT_LOW_VALUE_FRAME_LIMIT * 2]);

    try {
        $frame = Http2Parser::compileFrame(pack('NC', 0, 15), Http2Parser::PRIORITY, 0, 1);

        $peer->send(str_repeat($frame, HttpDriver::DEFAULT_LOW_VALUE_FRAME_LIMIT + 1));

        expect($peer->goAwayCode(0.5))->toBeNull();
    } finally {
        $peer->close();
    }
})->group('Http2');

it('rejects a content-length with trailing garbage', function (string $value) {
    $peer = startH2Driver();

    try {
        $peer->openStream(1, [['content-length', $value]]);

        expect($peer->resetCode(1))->toBe(Http2Parser::PROTOCOL_ERROR);
    } finally {
        $peer->close();
    }
})->with(['0abc', '1e3', '-1', '01', ' 5'])->group('Http2');

it('accepts a valid content-length', function () {
    $peer = startH2Driver();

    try {
        $peer->openStream(1, [['content-length', '0']], true);

        expect($peer->resetCode(1, 0.5))->toBeNull();
    } finally {
        $peer->close();
    }
})->group('Http2');

it('enforces the header list size it advertises in SETTINGS', function () {
    $limit = 4096;
    $peer = startH2Driver(['headerSizeLimit' => $limit]);

    try {
        $settings = $peer->waitFor(fn (array $f) => $f['type'] === Http2Parser::SETTINGS && ! ($f['flags'] & Http2Parser::ACK));
        $advertised = null;
        foreach (str_split($settings['payload'], 6) as $entry) {
            ['id' => $id, 'value' => $value] = unpack('nid/Nvalue', $entry);
            if ($id === Http2Parser::MAX_HEADER_LIST_SIZE) {
                $advertised = $value;
            }
        }

        expect($advertised)->toBe($limit);

        // A header block just under the limit is accepted.
        $peer->openStream(1, [['x-pad', substr(hash('sha512', 'a').hash('sha512', 'b').hash('sha512', 'c'), 0, 3000)]]);
        expect($peer->goAwayCode(0.5))->toBeNull();

        // A header block above the advertised limit is refused.
        $big = '';
        for ($i = 0; strlen($big) < 8000; $i++) {
            $big .= hash('sha512', (string) $i);
        }
        $peer->openStream(3, [['x-pad', $big]]);
        expect($peer->goAwayCode())->toBe(Http2Parser::COMPRESSION_ERROR);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('does not leave an unobserved future when a stream is reset before its request exists', function () {
    $peer = startH2Driver();

    $errors = [];
    \Fledge\Loop::setErrorHandler(function (\Throwable $e) use (&$errors): void {
        $errors[] = $e;
    });

    try {
        $peer->openStream(1, [['content-length', '1'], ['content-length', '2']]);

        expect($peer->resetCode(1))->toBe(Http2Parser::PROTOCOL_ERROR);

        \Fledge\Async\delay(0.05);
        gc_collect_cycles();
        \Fledge\Async\delay(0.05);

        expect($errors)->toBe([]);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('sends buffered DATA once and in order when window updates race a suspended write', function () {
    // 1 MiB of distinct 40 byte blocks, so a duplicated or reordered frame changes the payload.
    $body = '';
    for ($i = 0; strlen($body) < 1 << 20; $i++) {
        $body .= sha1((string) $i);
    }

    $peer = startH2Driver(handler: fn (): Fledge\Async\Http\Server\Response => new Fledge\Async\Http\Server\Response(200, [], $body));

    try {
        // A zero stream window makes the server buffer the whole body until the peer opens it.
        $peer->sendFrame(Http2Parser::SETTINGS, 0, 0, pack('nN', Http2Parser::INITIAL_WINDOW_SIZE, 0));
        $peer->openStream(1, [], true);
        $peer->waitFor(fn (array $f) => $f['type'] === Http2Parser::HEADERS && $f['stream'] === 1);

        // Open both windows while not reading: the server's write fills the socket and suspends.
        $peer->sendFrame(Http2Parser::WINDOW_UPDATE, 0, 0, pack('N', 1 << 21));
        $peer->sendFrame(Http2Parser::WINDOW_UPDATE, 0, 1, pack('N', 1 << 21));
        Fledge\Async\delay(0.05);

        // Further updates re-enter the buffered send while the first one is still suspended.
        $peer->sendFrame(Http2Parser::WINDOW_UPDATE, 0, 0, pack('N', 1));
        $peer->sendFrame(Http2Parser::WINDOW_UPDATE, 0, 1, pack('N', 1));
        Fledge\Async\delay(0.05);

        $received = '';
        $ends = 0;
        $peer->waitFor(function (array $f) use (&$received, &$ends): bool {
            if ($f['type'] === Http2Parser::DATA && $f['stream'] === 1) {
                $received .= $f['payload'];
                $ends += ($f['flags'] & Http2Parser::END_STREAM) ? 1 : 0;
            }

            return false;
        }, 0.5);

        expect(strlen($received))->toBe(strlen($body))
            ->and($received === $body)->toBeTrue()
            ->and($ends)->toBe(1);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('keeps the deprecated Http2Parser low-value constants as aliases of the driver defaults', function () {
    expect(Http2Parser::LOW_VALUE_FRAME_LIMIT)->toBe(HttpDriver::DEFAULT_LOW_VALUE_FRAME_LIMIT)
        ->and(Http2Parser::LOW_VALUE_FRAME_WINDOW)->toBe(HttpDriver::DEFAULT_LOW_VALUE_FRAME_WINDOW);
})->group('Http2');

it('rejects a non-positive low-value frame limit or window', function (string $class, array $args) {
    $handler = new Fledge\Async\Http\Server\RequestHandler\ClosureRequestHandler(
        fn () => new Fledge\Async\Http\Server\Response(200),
    );
    $common = [$handler, new Fledge\Async\Http\Server\DefaultErrorHandler, new Psr\Log\NullLogger];

    match ($class) {
        'factory' => new Fledge\Async\Http\Server\Driver\DefaultHttpDriverFactory(new Psr\Log\NullLogger, ...$args),
        'parser' => new Http2Parser(
            new Fledge\Async\Http\Server\Driver\Http2Driver(...$common),
            new Fledge\Async\Http\HPack,
            ...$args,
        ),
        default => new $class(...$common, ...$args),
    };
})->with([
    'http2 limit 0' => [Fledge\Async\Http\Server\Driver\Http2Driver::class, ['lowValueFrameLimit' => 0]],
    'http2 window -1' => [Fledge\Async\Http\Server\Driver\Http2Driver::class, ['lowValueFrameWindow' => -1]],
    'http1 limit 0' => [Fledge\Async\Http\Server\Driver\Http1Driver::class, ['lowValueFrameLimit' => 0]],
    'http1 window 0' => [Fledge\Async\Http\Server\Driver\Http1Driver::class, ['lowValueFrameWindow' => 0]],
    'factory limit -5' => ['factory', ['lowValueFrameLimit' => -5]],
    'factory window 0' => ['factory', ['lowValueFrameWindow' => 0]],
    'parser limit 0' => ['parser', ['lowValueFrameLimit' => 0]],
    'parser window 0' => ['parser', ['lowValueFrameWindow' => 0]],
])->throws(ValueError::class)->group('Http2');

it('forwards the low-value frame settings from the factory to the HTTP/1 driver for h2c', function () {
    $factory = new Fledge\Async\Http\Server\Driver\DefaultHttpDriverFactory(
        new Psr\Log\NullLogger,
        allowHttp2Upgrade: true,
        lowValueFrameLimit: 42,
        lowValueFrameWindow: 7,
    );

    $client = new class implements Fledge\Async\Http\Server\Driver\Client
    {
        public function getId(): int
        {
            return 1;
        }

        public function getRemoteAddress(): Fledge\Async\Stream\SocketAddress
        {
            return new Fledge\Async\Stream\InternetAddress('127.0.0.1', 50000);
        }

        public function getLocalAddress(): Fledge\Async\Stream\SocketAddress
        {
            return new Fledge\Async\Stream\InternetAddress('127.0.0.1', 8080);
        }

        public function getTlsInfo(): ?Fledge\Async\Stream\TlsInfo
        {
            return null;
        }

        public function close(): void {}

        public function isClosed(): bool
        {
            return false;
        }

        public function onClose(Closure $onClose): void {}
    };

    $driver = $factory->createHttpDriver(
        new Fledge\Async\Http\Server\RequestHandler\ClosureRequestHandler(fn () => new Fledge\Async\Http\Server\Response(200)),
        new Fledge\Async\Http\Server\DefaultErrorHandler,
        $client,
    );

    expect($driver)->toBeInstanceOf(Fledge\Async\Http\Server\Driver\Http1Driver::class)
        ->and((new ReflectionProperty($driver, 'lowValueFrameLimit'))->getValue($driver))->toBe(42)
        ->and((new ReflectionProperty($driver, 'lowValueFrameWindow'))->getValue($driver))->toBe(7);
})->group('Http2');

it('rethrows an exception from completing the body while the stream is still open', function () {
    $peer = startH2Driver();

    try {
        $peer->openStream(1);
        $peer->sendFrame(Http2Parser::PING, 0, 0, '12345678');
        $peer->waitFor(fn (array $f) => $f['type'] === Http2Parser::PING && ($f['flags'] & Http2Parser::ACK) !== 0);

        $driver = $peer->driver;
        $deferred = new Fledge\Async\DeferredFuture;
        $deferred->complete([]);
        (new ReflectionProperty($driver, 'trailerDeferreds'))->setValue($driver, [1 => $deferred]);
        (new ReflectionProperty($driver, 'bodyQueues'))->setValue($driver, [1 => new Fledge\Async\Queue]);

        expect(fn () => $driver->handleStreamEnd(1))->toThrow(Error::class);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('resets a request whose authority ends in a line feed', function () {
    $peer = startH2Driver();

    try {
        $block = (new Fledge\Async\Http\HPack)->encode([
            [':method', 'GET'], [':scheme', 'https'], [':authority', "localhost\n"], [':path', '/'],
        ]);
        $peer->sendFrame(Http2Parser::HEADERS, Http2Parser::END_HEADERS | Http2Parser::END_STREAM, 1, $block);

        expect($peer->resetCode(1, 1.0))->toBe(Http2Parser::PROTOCOL_ERROR);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('resets a stream whose trailer name ends in a line feed', function () {
    $peer = startH2Driver();

    try {
        $peer->openStream(1);
        $block = (new Fledge\Async\Http\HPack)->encode([["x-checksum\n", 'a']]);
        $peer->sendFrame(Http2Parser::HEADERS, Http2Parser::END_HEADERS | Http2Parser::END_STREAM, 1, $block);

        expect($peer->resetCode(1, 1.0))->toBe(Http2Parser::PROTOCOL_ERROR);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('resets a request with a malformed method, scheme or path', function (string $name, string $value) {
    $called = false;
    $peer = startH2Driver(handler: function () use (&$called): Fledge\Async\Http\Server\Response {
        $called = true;

        return new Fledge\Async\Http\Server\Response(200, [], 'ok');
    });

    try {
        $headers = [$name => $value] + [':method' => 'GET', ':scheme' => 'https', ':authority' => 'localhost', ':path' => '/'];
        $block = (new Fledge\Async\Http\HPack)->encode(array_map(null, array_keys($headers), array_values($headers)));
        $peer->sendFrame(Http2Parser::HEADERS, Http2Parser::END_HEADERS | Http2Parser::END_STREAM, 1, $block);

        expect($peer->resetCode(1, 1.0))->toBe(Http2Parser::PROTOCOL_ERROR)
            ->and($called)->toBeFalse();
    } finally {
        $peer->close();
    }
})->with([
    'method with a line feed' => [':method', "GET\n"],
    'method with a space' => [':method', 'GET /'],
    'empty method' => [':method', ''],
    'scheme with a line feed' => [':scheme', "https\n"],
    'path with a line feed' => [':path', "/a\n"],
    'path with a space' => [':path', '/a b'],
    'relative path' => [':path', 'a'],
])->group('Http2');

it('returns connection window for DATA on a stream it has reset', function () {
    $peer = startH2Driver(['bodySizeLimit' => 100], function ($request): Fledge\Async\Http\Server\Response {
        $request->getBody()->buffer();

        return new Fledge\Async\Http\Server\Response;
    });

    try {
        $peer->openStream(1);

        for ($i = 0; $i < 4; $i++) {
            $peer->sendFrame(Http2Parser::DATA, 0, 1, str_repeat('a', 10000));
        }

        expect($peer->waitFor(fn (array $f) => $f['type'] === Http2Parser::WINDOW_UPDATE && $f['stream'] === 0, 1.0))->not->toBeNull();
    } finally {
        $peer->close();
    }
})->group('Http2');

it('returns connection and stream window for padding', function () {
    $peer = startH2Driver();

    try {
        $peer->openStream(1);

        // 150 x 256 = 38400 bytes of payload, of which 150 bytes are data.
        for ($i = 0; $i < 150; $i++) {
            $peer->sendFrame(Http2Parser::DATA, Http2Parser::PADDED, 1, "\xfe".'a'.str_repeat("\0", 254));
        }

        $returned = [0 => 0, 1 => 0];
        $peer->waitFor(function (array $f) use (&$returned): bool {
            if ($f['type'] === Http2Parser::WINDOW_UPDATE) {
                $returned[$f['stream']] += unpack('N', $f['payload'])[1];
            }

            return false;
        }, 0.5);

        expect($returned[0])->toBe(65535)
            ->and($returned[1])->toBeGreaterThanOrEqual(38250 - 16384)->toBeLessThanOrEqual(38250);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('resets a stream whose padding exceeds the stream window', function () {
    $peer = startH2Driver();

    try {
        $peer->openStream(1);
        $peer->sendFrame(Http2Parser::PING, 0, 0, '12345678');
        $peer->waitFor(fn (array $f) => $f['type'] === Http2Parser::PING);

        (new ReflectionProperty($peer->driver, 'streams'))->getValue($peer->driver)[1]->serverWindow = 100;
        $peer->sendFrame(Http2Parser::DATA, Http2Parser::PADDED, 1, "\xfe".str_repeat("\0", 254));

        expect($peer->resetCode(1))->toBe(Http2Parser::FLOW_CONTROL_ERROR);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('counts frames with only padding toward the low-value limit', function () {
    $peer = startH2Driver(['lowValueFrameLimit' => 20]);

    try {
        $peer->openStream(1);

        for ($i = 0; $i < 21; $i++) {
            $peer->sendFrame(Http2Parser::DATA, Http2Parser::PADDED, 1, "\0");
        }

        expect($peer->goAwayCode())->toBe(Http2Parser::ENHANCE_YOUR_CALM);
    } finally {
        $peer->close();
    }
})->group('Http2');
