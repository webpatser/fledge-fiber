<?php

declare(strict_types=1);

use Fledge\Async\Http\HPack;
use Fledge\Async\Http\Http2\Http2ConnectionException;
use Fledge\Async\Http\Http2\Http2Parser;
use Fledge\Async\Http\Http2\Http2Processor;
use Fledge\Async\Http\Http2\Http2StreamException;

require_once __DIR__.'/../Fixtures/h2raw.php';

/**
 * Feeds raw frames to a real parser and returns the handler calls it made, in order.
 *
 * @param  list<string>  $frames
 * @return list<array<mixed>>
 */
function h2ParserEvents(array $frames): array
{
    $processor = new class implements Http2Processor
    {
        public array $events = [];

        public function handlePong(string $data): void
        {
            $this->events[] = ['pong', $data];
        }

        public function handlePing(string $data): void
        {
            $this->events[] = ['ping', $data];
        }

        public function handleShutdown(int $lastId, int $error, string $message): void
        {
            $this->events[] = ['shutdown', $lastId, $error, $message];
        }

        public function handleStreamWindowIncrement(int $streamId, int $windowSize): void
        {
            $this->events[] = ['stream window', $streamId, $windowSize];
        }

        public function handleConnectionWindowIncrement(int $windowSize): void
        {
            $this->events[] = ['connection window', $windowSize];
        }

        public function handleHeaders(int $streamId, array $pseudo, array $headers, bool $streamEnded): void
        {
            $this->events[] = ['headers', $streamId, $pseudo, $headers, $streamEnded];
        }

        public function handlePushPromise(int $streamId, int $pushId, array $pseudo, array $headers): void
        {
            $this->events[] = ['push', $streamId, $pushId, $pseudo, $headers];
        }

        public function handlePriority(int $streamId, int $parentId, int $weight): void
        {
            $this->events[] = ['priority', $streamId, $parentId, $weight];
        }

        public function handleStreamReset(int $streamId, int $errorCode): void
        {
            $this->events[] = ['reset', $streamId, $errorCode];
        }

        public function handleStreamException(Http2StreamException $exception): void
        {
            $this->events[] = ['stream error', $exception->getStreamId(), $exception->getCode()];
        }

        public function handleConnectionException(Http2ConnectionException $exception): void
        {
            $this->events[] = ['connection error', $exception->getCode()];
        }

        public function handleData(int $streamId, string $data): void
        {
            $this->events[] = ['data', $streamId, $data];
        }

        public function handleSettings(array $settings): void
        {
            $this->events[] = ['settings', $settings];
        }

        public function handleStreamEnd(int $streamId): void
        {
            $this->events[] = ['end', $streamId];
        }
    };

    $parser = new Http2Parser($processor, new HPack);

    try {
        foreach ($frames as $frame) {
            $parser->push($frame);
        }
    } catch (Http2ConnectionException) {
        // Already recorded through handleConnectionException().
    }

    return $processor->events;
}

function h2ParserFrame(int $type, int $flags, int $stream, string $payload = ''): string
{
    return Http2Parser::compileFrame($payload, $type, $flags, $stream);
}

/** Two indexed header fields that can be split over frames: ":method: GET", ":path: /". */
const H2_PARSER_BLOCK = "\x82\x84";
const H2_PARSER_PSEUDO = [':method' => 'GET', ':path' => '/'];

it('ends the stream after the headers when END_STREAM is on a HEADERS frame with CONTINUATION', function () {
    expect(h2ParserEvents([
        h2ParserFrame(Http2Parser::HEADERS, Http2Parser::END_STREAM, 1, H2_PARSER_BLOCK[0]),
        h2ParserFrame(Http2Parser::CONTINUATION, 0, 1, H2_PARSER_BLOCK[1]),
        h2ParserFrame(Http2Parser::CONTINUATION, Http2Parser::END_HEADERS, 1),
    ]))->toBe([
        ['headers', 1, H2_PARSER_PSEUDO, [], true],
        ['end', 1],
    ]);
})->group('Http2');

it('ignores the undefined END_STREAM bit on CONTINUATION', function () {
    expect(h2ParserEvents([
        h2ParserFrame(Http2Parser::HEADERS, 0, 1, H2_PARSER_BLOCK[0]),
        h2ParserFrame(Http2Parser::CONTINUATION, Http2Parser::END_HEADERS | Http2Parser::END_STREAM, 1, H2_PARSER_BLOCK[1]),
    ]))->toBe([['headers', 1, H2_PARSER_PSEUDO, [], false]]);
})->group('Http2');

it('does not carry END_STREAM over to the next header block', function () {
    expect(h2ParserEvents([
        h2ParserFrame(Http2Parser::HEADERS, Http2Parser::END_STREAM, 1, H2_PARSER_BLOCK[0]),
        h2ParserFrame(Http2Parser::CONTINUATION, Http2Parser::END_HEADERS, 1, H2_PARSER_BLOCK[1]),
        h2ParserFrame(Http2Parser::HEADERS, 0, 3, H2_PARSER_BLOCK[0]),
        h2ParserFrame(Http2Parser::CONTINUATION, Http2Parser::END_HEADERS, 3, H2_PARSER_BLOCK[1]),
    ]))->toBe([
        ['headers', 1, H2_PARSER_PSEUDO, [], true],
        ['end', 1],
        ['headers', 3, H2_PARSER_PSEUDO, [], false],
    ]);
})->group('Http2');

it('answers a bodiless request whose headers span HEADERS and CONTINUATION', function () {
    $peer = startH2Driver(handler: function (Fledge\Async\Http\Server\Request $request): Fledge\Async\Http\Server\Response {
        return new Fledge\Async\Http\Server\Response(200, [], 'body:'.$request->getBody()->buffer());
    });

    try {
        $block = (new HPack)->encode([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':authority', 'localhost'],
            [':path', '/'],
            ['x-large', str_repeat('a', 4000)],
        ]);

        $peer->sendFrame(Http2Parser::HEADERS, Http2Parser::END_STREAM, 1, substr($block, 0, 100));
        $peer->sendFrame(Http2Parser::CONTINUATION, Http2Parser::END_HEADERS, 1, substr($block, 100));

        $data = $peer->waitFor(fn (array $f) => $f['type'] === Http2Parser::DATA && $f['stream'] === 1, 1.0);

        expect($data['payload'] ?? null)->toBe('body:');
    } finally {
        $peer->close();
    }
})->group('Http2');

it('reads the promised stream id after the pad length', function () {
    expect(h2ParserEvents([
        h2ParserFrame(
            Http2Parser::PUSH_PROMISE,
            Http2Parser::END_HEADERS | Http2Parser::PADDED,
            1,
            "\x03".pack('N', 2).H2_PARSER_BLOCK."\0\0\0",
        ),
    ]))->toBe([['push', 1, 2, H2_PARSER_PSEUDO, []]]);
})->group('Http2');

it('accepts PUSH_PROMISE with CONTINUATION on the associated stream', function () {
    expect(h2ParserEvents([
        h2ParserFrame(Http2Parser::PUSH_PROMISE, 0, 1, pack('N', 2).H2_PARSER_BLOCK[0]),
        h2ParserFrame(Http2Parser::CONTINUATION, Http2Parser::END_HEADERS, 1, H2_PARSER_BLOCK[1]),
    ]))->toBe([['push', 1, 2, H2_PARSER_PSEUDO, []]]);
})->group('Http2');

it('rejects CONTINUATION on the promised stream', function () {
    expect(h2ParserEvents([
        h2ParserFrame(Http2Parser::PUSH_PROMISE, 0, 1, pack('N', 2).H2_PARSER_BLOCK[0]),
        h2ParserFrame(Http2Parser::CONTINUATION, Http2Parser::END_HEADERS, 2, H2_PARSER_BLOCK[1]),
    ]))->toBe([['connection error', Http2Parser::PROTOCOL_ERROR]]);
})->group('Http2');

it('reports an invalid promised header block on the promised stream', function () {
    // Literal field with the invalid upper-case name "A".
    expect(h2ParserEvents([
        h2ParserFrame(Http2Parser::PUSH_PROMISE, Http2Parser::END_HEADERS, 1, pack('N', 2)."\x00\x01A\x01b"),
    ]))->toBe([['stream error', 2, Http2Parser::PROTOCOL_ERROR]]);
})->group('Http2');

it('rejects PUSH_PROMISE with a zero stream id', function (int $streamId, int $pushId) {
    expect(h2ParserEvents([
        h2ParserFrame(Http2Parser::PUSH_PROMISE, Http2Parser::END_HEADERS, $streamId, pack('N', $pushId).H2_PARSER_BLOCK),
    ]))->toBe([['connection error', Http2Parser::PROTOCOL_ERROR]]);
})->with(['associated' => [0, 2], 'promised' => [1, 0]])->group('Http2');

it('ignores the undefined END_STREAM bit on PUSH_PROMISE', function () {
    expect(h2ParserEvents([
        h2ParserFrame(
            Http2Parser::PUSH_PROMISE,
            Http2Parser::END_HEADERS | Http2Parser::END_STREAM,
            1,
            pack('N', 2).H2_PARSER_BLOCK,
        ),
    ]))->toBe([['push', 1, 2, H2_PARSER_PSEUDO, []]]);
})->group('Http2');

it('rejects an oversized frame before its payload arrives', function () {
    $header = substr(h2ParserFrame(Http2Parser::DATA, 0, 1, str_repeat('a', 16385)), 0, 9);

    expect(h2ParserEvents([$header]))->toBe([['connection error', Http2Parser::FRAME_SIZE_ERROR]]);
})->group('Http2');

it('accepts a frame of exactly the size limit', function () {
    $data = str_repeat('a', 16384);

    expect(h2ParserEvents([h2ParserFrame(Http2Parser::DATA, 0, 1, $data)]))->toBe([['data', 1, $data]]);
})->group('Http2');

it('ignores the reserved bit of a window increment', function () {
    expect(h2ParserEvents([
        h2ParserFrame(Http2Parser::WINDOW_UPDATE, 0, 0, pack('N', 0x80000005)),
        h2ParserFrame(Http2Parser::WINDOW_UPDATE, 0, 1, pack('N', 0x80000007)),
        h2ParserFrame(Http2Parser::WINDOW_UPDATE, 0, 1, pack('N', 0x80000000)),
    ]))->toBe([
        ['connection window', 5],
        ['stream window', 1, 7],
        ['stream error', 1, Http2Parser::PROTOCOL_ERROR],
    ]);
})->group('Http2');

it('reads the priority weight as an unsigned byte', function () {
    expect(h2ParserEvents([
        h2ParserFrame(Http2Parser::PRIORITY, 0, 3, pack('NC', 1, 255)),
        h2ParserFrame(
            Http2Parser::HEADERS,
            Http2Parser::END_HEADERS | Http2Parser::PRIORITY_FLAG,
            5,
            pack('NC', 1, 200).H2_PARSER_BLOCK,
        ),
    ]))->toBe([
        ['priority', 3, 1, 256],
        ['priority', 5, 1, 201],
        ['headers', 5, H2_PARSER_PSEUDO, [], false],
    ]);
})->group('Http2');

it('reports a wrong frame length as FRAME_SIZE_ERROR', function (int $type, int $flags, int $stream, string $payload) {
    expect(h2ParserEvents([h2ParserFrame($type, $flags, $stream, $payload)]))
        ->toBe([['connection error', Http2Parser::FRAME_SIZE_ERROR]]);
})->with([
    'PING' => [Http2Parser::PING, 0, 0, 'short'],
    'RST_STREAM' => [Http2Parser::RST_STREAM, 0, 1, 'abc'],
    'WINDOW_UPDATE' => [Http2Parser::WINDOW_UPDATE, 0, 0, 'abc'],
    'SETTINGS' => [Http2Parser::SETTINGS, 0, 0, 'abc'],
    'SETTINGS ack with payload' => [Http2Parser::SETTINGS, Http2Parser::ACK, 0, 'abcdef'],
])->group('Http2');

it('serves a request with 100 header fields', function (array $driverArgs) {
    $peer = startH2Driver($driverArgs);

    try {
        $peer->openStream(1, array_map(fn (int $i) => ['x-'.$i, 'v'], range(1, 100)), true);

        $data = $peer->waitFor(fn (array $f) => $f['type'] === Http2Parser::DATA && $f['stream'] === 1, 1.0);

        expect($data['payload'] ?? null)->toBe('ok');
    } finally {
        $peer->close();
    }
})->with(['default limit' => [[]], 'small limit' => [['headerSizeLimit' => 1024]]])->group('Http2');
