<?php

declare(strict_types=1);

use Fledge\Async\Http\HPack;
use Fledge\Async\Http\Http2\Http2Parser;
use Fledge\Async\Http\Server\Request;
use Fledge\Async\Http\Server\Response;
use Fledge\Loop;

use function Fledge\Async\delay;

require_once __DIR__.'/../Fixtures/h2raw.php';

/**
 * Runs $scenario with assertions off, as in production, and returns what reached the event loop error handler.
 * The scenario calls its argument once the driver has started, because startH2Driver() resets the handler.
 *
 * @return list<string>
 */
function h2LoopErrorsWithoutAssertions(Closure $scenario): array
{
    $previous = ini_set('zend.assertions', '0');
    $errors = [];

    try {
        $scenario(function () use (&$errors): void {
            Loop::setErrorHandler(function (Throwable $e) use (&$errors): void {
                $errors[] = $e::class.': '.$e->getMessage();
            });
        });
    } finally {
        ini_set('zend.assertions', (string) $previous);
        Loop::setErrorHandler(null);
    }

    return $errors;
}

/** Completes a request on stream 1 and gives the server time to release the stream. */
function h2CompleteFirstStream(H2RawPeer $peer): void
{
    $peer->openStream(1, endStream: true);
    $peer->waitFor(fn (array $f) => $f['type'] === Http2Parser::DATA && $f['stream'] === 1 && ($f['flags'] & Http2Parser::END_STREAM) !== 0);
    delay(0.05);
}

it('arms no stream timeout for DATA on a stream that was never opened', function () {
    $errors = h2LoopErrorsWithoutAssertions(function (Closure $record) {
        $peer = startH2Driver(['streamTimeout' => 1]);
        $record();

        try {
            $peer->sendFrame(Http2Parser::DATA, Http2Parser::NO_FLAG, 1);

            expect($peer->goAwayCode())->toBe(Http2Parser::PROTOCOL_ERROR);

            delay(2.5); // Let the stream timeout elapse and the timeout queue tick.
        } finally {
            $peer->close();
        }
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('arms no stream timeout for DATA on a stream that was already released', function () {
    $errors = h2LoopErrorsWithoutAssertions(function (Closure $record) {
        $peer = startH2Driver(['streamTimeout' => 1]);
        $record();

        try {
            h2CompleteFirstStream($peer);
            $peer->sendFrame(Http2Parser::DATA, Http2Parser::NO_FLAG, 1);

            expect($peer->resetCode(1))->toBe(Http2Parser::STREAM_CLOSED);

            delay(2.5);
        } finally {
            $peer->close();
        }
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('does not let empty DATA on a closed stream reset the ping flood counter', function () {
    $errors = h2LoopErrorsWithoutAssertions(function (Closure $record) {
        $peer = startH2Driver();
        $record();

        try {
            h2CompleteFirstStream($peer);

            for ($i = 0; $i < 6; $i++) {
                $peer->sendFrame(Http2Parser::PING, Http2Parser::NO_FLAG, 0, '12345678');
                $peer->sendFrame(Http2Parser::DATA, Http2Parser::NO_FLAG, 1);
            }

            expect($peer->goAwayCode())->toBe(Http2Parser::ENHANCE_YOUR_CALM);
        } finally {
            $peer->close();
        }
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('closes the connection when a client keeps getting its streams reset', function (int $type, int $value) {
    $peer = startH2Driver();

    try {
        for ($id = 1; $id < 40; $id += 2) {
            $peer->openStream($id);
            $peer->sendFrame($type, Http2Parser::NO_FLAG, $id, pack('N', $value));
        }

        expect($peer->goAwayCode())->toBe(Http2Parser::ENHANCE_YOUR_CALM);
    } finally {
        $peer->close();
    }
})->with([
    'rapid reset' => [Http2Parser::RST_STREAM, Http2Parser::CANCEL],
    'MadeYouReset, zero window update' => [Http2Parser::WINDOW_UPDATE, 0],
    'MadeYouReset, window overflow' => [Http2Parser::WINDOW_UPDATE, 0x7FFFFFFF],
])->group('Http2');

it('closes the connection once an unfinished header block exceeds the header size limit', function () {
    $peer = startH2Driver(['headerSizeLimit' => 16384]);

    try {
        // END_HEADERS is never sent: the limit has to apply while CONTINUATION frames still come in.
        $peer->sendFrame(Http2Parser::HEADERS, Http2Parser::NO_FLAG, 1, str_repeat("\x82", 16384));
        $peer->sendFrame(Http2Parser::CONTINUATION, Http2Parser::NO_FLAG, 1, "\x82");

        expect($peer->goAwayCode())->toBe(Http2Parser::COMPRESSION_ERROR);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('does not time out a stream while the handler works on a complete request', function (string $last) {
    $peer = startH2Driver(['streamTimeout' => 1], function (Request $request): Response {
        $request->getBody()->buffer();
        delay(3);

        return new Response(200, [], 'ok');
    });

    try {
        $peer->openStream(1);
        $peer->sendFrame(Http2Parser::DATA, Http2Parser::NO_FLAG, 1, 'abc');
        $peer->sendFrame(Http2Parser::DATA, Http2Parser::END_STREAM, 1, $last);

        $answer = $peer->waitFor(fn (array $f) => $f['stream'] === 1, 5);

        expect($answer['type'] ?? null)->toBe(Http2Parser::HEADERS);
    } finally {
        $peer->close();
    }
})->with(['empty last frame' => '', 'last frame with data' => 'd'])->group('Http2');

it('resets a stream whose client does not read the response', function (?Closure $endRequest) {
    $peer = startH2Driver(['streamTimeout' => 1], fn (): Response => new Response(200, [], 'ok'));

    try {
        // Without window the server can send the response headers only.
        $peer->sendFrame(Http2Parser::SETTINGS, Http2Parser::NO_FLAG, 0, pack('nN', Http2Parser::INITIAL_WINDOW_SIZE, 0));
        $peer->openStream(1, endStream: $endRequest === null);
        $peer->waitFor(fn (array $f) => $f['type'] === Http2Parser::HEADERS && $f['stream'] === 1);
        $endRequest !== null && $endRequest($peer);

        expect($peer->resetCode(1, 4))->toBe(Http2Parser::CANCEL);
    } finally {
        $peer->close();
    }
})->with([
    'request without body' => [null],
    'body ends during the response' => [fn () => fn (H2RawPeer $peer) => $peer->sendFrame(Http2Parser::DATA, Http2Parser::END_STREAM, 1)],
    'trailers arrive during the response' => [fn () => fn (H2RawPeer $peer) => $peer->sendFrame(
        Http2Parser::HEADERS,
        Http2Parser::END_HEADERS | Http2Parser::END_STREAM,
        1,
        (new HPack)->encode([['x-checksum', 'a']]),
    )],
])->group('Http2');

it('keeps the event loop running when an upload fails while the handler reads it', function (bool $reset) {
    $errors = h2LoopErrorsWithoutAssertions(function (Closure $record) use ($reset) {
        $peer = startH2Driver(['streamTimeout' => 1], fn (Request $request): Response => new Response(200, [], $request->getBody()->buffer()));
        $record();

        try {
            $peer->openStream(1);
            $peer->sendFrame(Http2Parser::DATA, Http2Parser::NO_FLAG, 1, 'abc');
            delay(0.05);

            if ($reset) {
                $peer->sendFrame(Http2Parser::RST_STREAM, Http2Parser::NO_FLAG, 1, pack('N', Http2Parser::CANCEL));
                delay(0.05);
            } else {
                expect($peer->resetCode(1, 4))->toBe(Http2Parser::CANCEL);
            }

            gc_collect_cycles(); // A failed future reports itself when it is destroyed.
            delay(0.05);

            // The connection still serves other streams.
            $peer->openStream(3, endStream: true);
            expect($peer->waitFor(fn (array $f) => $f['type'] === Http2Parser::HEADERS && $f['stream'] === 3))->not->toBeNull();
        } finally {
            $peer->close();
        }
    });

    expect($errors)->toBe([]);
})->with(['client stalls' => false, 'client resets the stream' => true])->group('Http2');

it('accepts trailers that were on their way when the server reset the stream', function () {
    $seen = null;
    $peer = startH2Driver(['bodySizeLimit' => 10], function (Request $request) use (&$seen): Response {
        $seen = $request->getHeader('x-state');
        $request->getBody()->buffer();

        return new Response(200, [], 'ok');
    });

    // One encoder for the connection: the last request refers to what the trailers put in the HPACK table.
    $hpack = new HPack;
    $request = [[':method', 'POST'], [':scheme', 'https'], [':authority', 'localhost'], [':path', '/']];
    $end = Http2Parser::END_HEADERS | Http2Parser::END_STREAM;

    try {
        $peer->sendFrame(Http2Parser::HEADERS, Http2Parser::END_HEADERS, 1, $hpack->encode($request));
        $peer->sendFrame(Http2Parser::DATA, Http2Parser::NO_FLAG, 1, str_repeat('a', 20));
        expect($peer->resetCode(1))->toBe(Http2Parser::CANCEL);

        $peer->sendFrame(Http2Parser::HEADERS, $end, 1, $hpack->encode([['x-state', 'kept']]));
        $peer->sendFrame(Http2Parser::HEADERS, $end, 3, $hpack->encode([...$request, ['x-state', 'kept']]));

        $answer = $peer->waitFor(fn (array $f) => in_array($f['type'], [Http2Parser::HEADERS, Http2Parser::GOAWAY], true));

        expect($answer['type'] ?? null)->toBe(Http2Parser::HEADERS)
            ->and($seen)->toBe('kept');

        // A request has one trailer block, so the allowance is used up.
        $peer->sendFrame(Http2Parser::HEADERS, $end, 1, $hpack->encode([['x-state', 'kept']]));
        expect($peer->goAwayCode())->toBe(Http2Parser::PROTOCOL_ERROR);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('keeps the connection usable after a malformed header name', function () {
    $peer = startH2Driver();

    try {
        $peer->openStream(1, [['X-Upper', 'a']]);
        $peer->sendFrame(Http2Parser::DATA, Http2Parser::END_STREAM, 1, 'abc');
        expect($peer->resetCode(1))->toBe(Http2Parser::PROTOCOL_ERROR);

        $peer->openStream(3, endStream: true);
        $answer = $peer->waitFor(fn (array $f) => in_array($f['type'], [Http2Parser::HEADERS, Http2Parser::GOAWAY], true));

        expect($answer['type'] ?? null)->toBe(Http2Parser::HEADERS);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('counts malformed header blocks toward the reset limit', function () {
    $peer = startH2Driver();

    try {
        for ($id = 1; $id < 40; $id += 2) {
            $peer->openStream($id, [['X-Upper', 'a']]);
        }

        expect($peer->goAwayCode())->toBe(Http2Parser::ENHANCE_YOUR_CALM);
    } finally {
        $peer->close();
    }
})->group('Http2');

it('serves a request on a stream whose PRIORITY frame timed out before', function () {
    $peer = startH2Driver(['streamTimeout' => 1]);

    try {
        $peer->sendFrame(Http2Parser::PRIORITY, Http2Parser::NO_FLAG, 3, pack('Nc', 0, 1));
        delay(2.5); // Let the stream timeout elapse and the timeout queue tick.

        $peer->openStream(3, endStream: true);
        $answer = $peer->waitFor(fn (array $f) => $f['stream'] === 3, 2);

        expect($answer['type'] ?? null)->toBe(Http2Parser::HEADERS);
    } finally {
        $peer->close();
    }
})->group('Http2');
