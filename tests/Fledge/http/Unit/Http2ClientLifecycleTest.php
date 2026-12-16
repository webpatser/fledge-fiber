<?php

declare(strict_types=1);

use Fledge\Async\Cancellation;
use Fledge\Async\CancelledException;
use Fledge\Async\DeferredCancellation;
use Fledge\Async\Future;
use Fledge\Async\Http\Client\HttpContent;
use Fledge\Async\Http\Client\HttpException;
use Fledge\Async\Http\Client\Request;
use Fledge\Async\Http\Client\Response;
use Fledge\Async\Http\Client\SocketException;
use Fledge\Async\Http\Client\TimeoutException;
use Fledge\Async\Http\HPack;
use Fledge\Async\Http\Http2\Http2Parser;
use Fledge\Async\NullCancellation;
use Fledge\Async\Stream\ReadableStream;
use Fledge\Async\Stream\ReadableStreamIteratorAggregate;
use Fledge\Async\TimeoutCancellation;

use function Fledge\Async\async;
use function Fledge\Async\delay;

require_once __DIR__.'/../Fixtures/h2client.php';

dataset('h2 client assertions', ['assertions on' => true, 'assertions off' => false]);

/** A body that does not react to the cancellation, so it still delivers chunks after the request is gone. */
function h2BodyThatIgnoresCancellation(float $readDelay = 0.05): HttpContent
{
    return new class($readDelay) implements HttpContent, IteratorAggregate, ReadableStream
    {
        use ReadableStreamIteratorAggregate;

        public int $reads = 0;

        public function __construct(private readonly float $readDelay) {}

        public function getContent(): ReadableStream
        {
            return $this;
        }

        public function getContentLength(): ?int
        {
            return null;
        }

        public function getContentType(): ?string
        {
            return null;
        }

        public function read(?Cancellation $cancellation = null): ?string
        {
            if (++$this->reads > 1) {
                delay($this->readDelay);
            }

            return $this->reads > 5 ? null : 'chunk';
        }

        public function isReadable(): bool
        {
            return true;
        }

        public function close(): void {}

        public function isClosed(): bool
        {
            return false;
        }

        public function onClose(Closure $onClose): void {}
    };
}

it('only reports a failing request body to the caller', function (bool $assertions) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $response = $peer->request(h2UploadRequest(function () {
            yield 'a';
            delay(0.02);
            throw new RuntimeException('body failed');
        }));

        expect(h2Failure($response)?->getMessage())->toContain('body failed');
        unset($response);
    }, $assertions);

    expect($errors)->toBe([]);
})->with('h2 client assertions')->group('Http2');

it('only reports a lost connection during an upload to the caller', function (bool $assertions) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        // More than the socket buffer but less than the flow control window, so writes stay queued.
        $response = $peer->request(h2UploadRequest(function () {
            for ($i = 0; $i < 60; $i++) {
                yield str_repeat('a', 1000);
            }

            delay(1);
            yield 'b';
        }));

        delay(0.1);
        $peer->socket->close();

        expect(h2Failure($response))->toBeInstanceOf(HttpException::class);
        unset($response);
    }, $assertions);

    expect($errors)->toBe([]);
})->with('h2 client assertions')->group('Http2');

it('resets a push that the handler refuses by throwing', function (bool $assertions) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $request = new Request('https://localhost/');
        $request->setPushHandler(fn () => throw new HttpException('not wanted'));

        $peer->request($request)->ignore();
        $peer->waitForHeaders(1);
        $peer->sendPush(1, 2);

        $frames = $peer->framesUntil(fn (array $f) => $f['type'] === Http2Parser::RST_STREAM);

        expect(h2FrameTypes($frames, Http2Parser::RST_STREAM, 2))->toHaveCount(1);
    }, $assertions);

    expect($errors)->toBe([]);
})->with('h2 client assertions')->group('Http2');

it('opens streams in the order their headers are sent', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $peer->request(h2UploadRequest(function () {
            delay(0.1);
            yield 'slow';
        }))->ignore();
        delay(0.02);
        $peer->request(new Request('https://localhost/'))->ignore();

        $seen = 0;
        $frames = $peer->framesUntil(function (array $f) use (&$seen) {
            return $f['type'] === Http2Parser::HEADERS && ++$seen === 2;
        });

        expect(array_column(h2FrameTypes($frames, Http2Parser::HEADERS), 'stream'))->toBe([1, 3]);
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('sends nothing for a request that is cancelled before its body is ready', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $cancellation = new DeferredCancellation;
        $response = $peer->request(h2UploadRequest(function () {
            delay(0.3);
            yield 'late';
        }), $cancellation->getCancellation());

        delay(0.02);
        $cancellation->cancel();

        expect(h2Failure($response))->toBeInstanceOf(CancelledException::class);

        $frames = $peer->framesUntilPong();

        expect(h2FrameTypes($frames, Http2Parser::RST_STREAM))->toBe([])
            ->and(h2FrameTypes($frames, Http2Parser::HEADERS))->toBe([])
            ->and($peer->processor->isIdle())->toBeTrue();

        $peer->request(new Request('https://localhost/'))->ignore();
        $peer->waitForHeaders(1);
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('applies the request timeouts while the body is not ready', function (string $setter) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) use ($setter) {
        $request = h2UploadRequest(function () {
            delay(0.5);
            yield 'late';
        });
        $request->{$setter}(0.05);

        expect(h2Failure($peer->request($request), 0.4))->toBeInstanceOf(TimeoutException::class)
            ->and($peer->processor->isIdle())->toBeTrue();
    });

    expect($errors)->toBe([]);
})->with(['setTransferTimeout', 'setInactivityTimeout'])->group('Http2');

it('fails a request whose body is not ready when the connection goes away', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $request = h2UploadRequest(function () {
            delay(0.5);
            yield 'late';
        });
        $response = $peer->request($request);

        delay(0.02);
        $peer->sendGoAway(0);

        expect(h2Failure($response, 0.4))->toBeInstanceOf(SocketException::class)
            ->and($request->isUnprocessed())->toBeTrue()
            ->and($peer->processor->isIdle())->toBeTrue();
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('fails open streams when the connection is lost after a GOAWAY', function (bool $assertions) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $response = $peer->request(new Request('https://localhost/'));
        $peer->waitForHeaders(1);
        $peer->sendGoAway(1);
        delay(0.05);

        expect($response->isComplete())->toBeFalse();

        $peer->socket->close();

        expect(h2Failure($response))->toBeInstanceOf(SocketException::class);
    }, $assertions);

    expect($errors)->toBe([]);
})->with('h2 client assertions')->group('Http2');

it('applies a second GOAWAY with a lower last stream', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $first = $peer->request(new Request('https://localhost/'));
        $second = $peer->request(new Request('https://localhost/'));
        $peer->waitForHeaders(3);

        $peer->sendGoAway(0x7FFFFFFF);
        delay(0.02);
        $peer->sendGoAway(1);

        expect(h2Failure($second))->toBeInstanceOf(SocketException::class);

        $peer->sendHeaders(1, [[':status', '200']], endStream: true);

        expect($first->await(new TimeoutCancellation(2))->getStatus())->toBe(200)
            ->and($peer->reachesEnd())->toBeTrue();
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('closes the connection with open streams after a GOAWAY', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $response = $peer->request(new Request('https://localhost/'));
        $peer->waitForHeaders(1);
        $peer->sendGoAway(1);
        delay(0.05);

        $peer->processor->close();

        expect(h2Failure($response))->toBeInstanceOf(SocketException::class)
            ->and($peer->reachesEnd())->toBeTrue();
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('sends GOAWAY and closes the socket of an idle connection', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $peer->processor->close();

        $frames = $peer->framesUntil(fn (array $f) => $f['type'] === Http2Parser::GOAWAY);

        expect(h2FrameTypes($frames, Http2Parser::GOAWAY))->toHaveCount(1)
            ->and($peer->reachesEnd())->toBeTrue();
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('closes the socket of an idle connection on GOAWAY', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $peer->sendGoAway(0);

        expect($peer->reachesEnd())->toBeTrue();
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('closes the socket when the server does not read the GOAWAY', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $response = $peer->request(h2UploadRequest(function () {
            for ($i = 0; $i < 60; $i++) {
                yield str_repeat('a', 1000);
            }

            delay(5);
        }));
        delay(0.1);

        $peer->processor->close();

        expect(h2Failure($response))->toBeInstanceOf(SocketException::class);

        delay(1.2);

        expect($peer->clientSocket->isClosed())->toBeTrue();
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('ends a request without a body on the HEADERS frame of a split header block', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $request = new Request('https://localhost/');
        $request->setHeader('x-large', str_repeat('~', 40_000));
        $peer->request($request)->ignore();

        $frames = $peer->framesUntil(
            fn (array $f) => $f['stream'] === 1 && ($f['flags'] & Http2Parser::END_HEADERS) !== 0,
        );
        $block = array_values(array_filter($frames, fn (array $f) => $f['stream'] === 1));

        expect(count($block))->toBeGreaterThan(2)
            ->and($block[0]['type'])->toBe(Http2Parser::HEADERS)
            ->and($block[0]['flags'])->toBe(Http2Parser::END_STREAM);

        foreach (array_slice($block, 1) as $index => $frame) {
            expect($frame['type'])->toBe(Http2Parser::CONTINUATION)
                ->and($frame['flags'])->toBe($index === count($block) - 2 ? Http2Parser::END_HEADERS : Http2Parser::NO_FLAG);
        }
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('delivers the response after the informational response handler finished', function (bool $assertions) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $events = [];

        $request = new Request('https://localhost/');
        $request->setInformationalResponseHandler(function (Response $response) use (&$events) {
            delay(0.05);
            $events[] = $response->getStatus();
        });

        $response = $peer->request($request);
        $peer->waitForHeaders(1);
        $peer->sendHeaders(1, [[':status', '103']]);
        $peer->sendHeaders(1, [[':status', '200']], endStream: true);

        $events[] = $response->await(new TimeoutCancellation(2))->getStatus();

        expect($events)->toBe([103, 200])
            ->and($peer->processor->isClosed())->toBeFalse();
    }, $assertions);

    expect($errors)->toBe([]);
})->with('h2 client assertions')->group('Http2');

it('accepts a content-length on a response that never has a body', function (string $status) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) use ($status) {
        $response = $peer->request(new Request('https://localhost/'));
        $peer->waitForHeaders(1);
        $peer->sendHeaders(1, [[':status', $status], ['content-length', '10']], endStream: true);

        $response = $response->await(new TimeoutCancellation(2));

        expect($response->getStatus())->toBe((int) $status)
            ->and($response->getBody()->buffer())->toBe('');
    });

    expect($errors)->toBe([]);
})->with(['204', '304'])->group('Http2');

it('resets the stream when the response ends before the upload', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $response = $peer->request(h2UploadRequest(function () {
            yield 'a';
            delay(0.5);
            yield 'b';
        }));
        $peer->waitForHeaders(1);
        $peer->sendHeaders(1, [[':status', '200']], endStream: true);

        expect($response->await(new TimeoutCancellation(2))->getStatus())->toBe(200);

        $frames = $peer->framesUntilPong();
        $resets = h2FrameTypes($frames, Http2Parser::RST_STREAM, 1);

        expect($resets)->toHaveCount(1)
            ->and(unpack('N', $resets[0]['payload'])[1])->toBe(Http2Parser::CANCEL)
            ->and($peer->processor->isIdle())->toBeTrue();
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('does not reset a stream whose request and response are both complete', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $response = $peer->request(h2UploadRequest(fn () => yield 'a'));

        $peer->framesUntil(fn (array $f) => $f['type'] === Http2Parser::DATA && ($f['flags'] & Http2Parser::END_STREAM) !== 0);
        $peer->sendHeaders(1, [[':status', '200']], endStream: true);
        $response->await(new TimeoutCancellation(2));

        expect(h2FrameTypes($peer->framesUntilPong(), Http2Parser::RST_STREAM))->toBe([]);
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('does not answer window updates with empty DATA frames', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $peer->request(h2UploadRequest(function () {
            yield 'a';
            delay(0.5);
            yield 'b';
        }))->ignore();
        $peer->framesUntil(fn (array $f) => $f['type'] === Http2Parser::DATA);

        for ($i = 0; $i < 20; $i++) {
            $peer->send(Http2Parser::WINDOW_UPDATE, 0, 1, pack('N', 1));
        }

        expect(h2FrameTypes($peer->framesUntilPong(), Http2Parser::DATA))->toBe([]);

        $frames = $peer->framesUntil(fn (array $f) => ($f['flags'] & Http2Parser::END_STREAM) !== 0);

        expect(implode('', array_column(h2FrameTypes($frames, Http2Parser::DATA), 'payload')))->toBe('b')
            ->and(end($frames)['flags'])->toBe(Http2Parser::END_STREAM);
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('sends no DATA on a pushed stream', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $request = new Request('https://localhost/');
        $request->setPushHandler(fn (Request $request, Future $response) => $response->ignore());

        $peer->request($request)->ignore();
        $peer->waitForHeaders(1);
        $peer->sendPush(1, 2);
        $peer->send(Http2Parser::WINDOW_UPDATE, 0, 2, pack('N', 1));

        expect(h2FrameTypes($peer->framesUntilPong(), Http2Parser::DATA))->toBe([]);
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('frees the stream slot of a request that cannot be sent', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $remaining = $peer->processor->getRemainingStreams();

        expect(h2Failure($peer->request(new Request('https://localhost/', 'CONNECT'))))->toBeInstanceOf(HttpException::class)
            ->and($peer->processor->getRemainingStreams())->toBe($remaining)
            ->and($peer->processor->isIdle())->toBeTrue();
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('checks the connection with a PING after a timeout', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $request = new Request('https://localhost/');
        $request->setTransferTimeout(0.05);

        expect(h2Failure($peer->request($request)))->toBeInstanceOf(TimeoutException::class)
            ->and($peer->processor->getRemainingStreams())->toBe(0);

        $frames = $peer->framesUntil(fn (array $f) => $f['type'] === Http2Parser::PING, 0.5);
        $pings = h2FrameTypes($frames, Http2Parser::PING);

        expect($pings)->toHaveCount(1);

        $peer->send(Http2Parser::PING, Http2Parser::ACK, 0, $pings[0]['payload']);
        delay(0.02);

        expect($peer->processor->getRemainingStreams())->toBeGreaterThan(0)
            ->and($peer->processor->isClosed())->toBeFalse();
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('closes the connection when the server does not answer the PING after a timeout', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $request = new Request('https://localhost/');
        $request->setTransferTimeout(0.05);
        $other = $peer->request(new Request('https://localhost/'));

        expect(h2Failure($peer->request($request)))->toBeInstanceOf(TimeoutException::class)
            ->and(h2Failure($other))->toBeInstanceOf(SocketException::class)
            ->and($peer->processor->isClosed())->toBeTrue()
            ->and($peer->reachesEnd())->toBeTrue();
    }, options: ['pongTimeout' => 0.1]);

    expect($errors)->toBe([]);
})->group('Http2');

it('keeps the connection when other data arrives instead of the PING reply', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $request = new Request('https://localhost/');
        $request->setTransferTimeout(0.05);

        expect(h2Failure($peer->request($request)))->toBeInstanceOf(TimeoutException::class);

        $peer->send(Http2Parser::WINDOW_UPDATE, 0, 0, pack('N', 1));
        delay(0.2);

        expect($peer->processor->isClosed())->toBeFalse()
            ->and($peer->processor->getRemainingStreams())->toBeGreaterThan(0);
    }, options: ['pongTimeout' => 0.1]);

    expect($errors)->toBe([]);
})->group('Http2');

it('stops the timeouts of a stream when it ends', function (string $setter, bool $assertions) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) use ($setter) {
        // The upload still runs, and keeps the stream in memory, when the response is complete.
        $request = new Request('https://localhost/', 'POST', h2BodyThatIgnoresCancellation(0.2));
        $request->{$setter}(0.05);

        $response = $peer->request($request);
        $peer->waitForHeaders(1);
        $peer->sendHeaders(1, [[':status', '200']], endStream: true);

        expect($response->await(new TimeoutCancellation(2))->getStatus())->toBe(200);

        delay(0.1);

        expect(h2FrameTypes($peer->framesUntilPong(), Http2Parser::PING))->toHaveCount(1);
    }, $assertions);

    expect($errors)->toBe([]);
})->with(['setTransferTimeout', 'setInactivityTimeout'])->with('h2 client assertions')->group('Http2');

/** Applies a limit of 0.1 seconds to the request; returns the cancellation to send it with and the expected failure. */
function h2LimitRequest(Request $request, string $limit): array
{
    $request->setTransferTimeout(0);
    $request->setInactivityTimeout(0);

    if ($limit === 'cancellation') {
        return [new TimeoutCancellation(0.1), CancelledException::class];
    }

    $request->{$limit}(0.1);

    return [new NullCancellation, TimeoutException::class];
}

dataset('h2 request limits', ['setTransferTimeout', 'setInactivityTimeout', 'cancellation']);

it('limits the wait for the informational response handler', function (string $limit, string $received, bool $assertions) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) use ($limit, $received) {
        $request = new Request('https://localhost/');
        $request->setInformationalResponseHandler(fn () => delay(0.6));
        [$cancellation, $expected] = h2LimitRequest($request, $limit);

        $response = $peer->request($request, $cancellation);
        $peer->waitForHeaders(1);
        $peer->sendHeaders(1, [[':status', '103']]);
        $peer->sendHeaders(1, [[':status', '200']], endStream: $received === 'response');

        if ($received !== 'response') {
            $peer->sendData(1, 'body', endStream: $received === 'response with body');
        }

        expect(h2Failure($response, 0.4))->toBeInstanceOf($expected)
            ->and($response->isComplete())->toBeTrue() // Not the timeout of h2Failure().
            ->and($peer->processor->isIdle())->toBeTrue();

        // A timeout of an unfinished response is followed by a PING.
        $peer->send(Http2Parser::PING, Http2Parser::ACK, 0, '12345678');
        delay(0.4); // The handler finishes after the failure.

        $next = $peer->request(new Request('https://localhost/'));
        $peer->waitForHeaders(3);
        $peer->sendHeaders(3, [[':status', '200']], endStream: true);

        expect($next->await(new TimeoutCancellation(1))->getStatus())->toBe(200);
    }, $assertions);

    expect($errors)->toBe([]);
})->with('h2 request limits')
    ->with(['response', 'response with body', 'unfinished body'])
    ->with('h2 client assertions')
    ->group('Http2');

it('limits the wait for request headers that are not sent yet when the response ends', function (string $limit) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) use ($limit) {
        $peer->sendSetting(Http2Parser::INITIAL_WINDOW_SIZE, 0x7FFFFFFF);
        $peer->send(Http2Parser::WINDOW_UPDATE, 0, 0, pack('N', 1 << 30));
        delay(0.02);

        // The test does not read, so this upload fills the socket and the next request stays in the write queue.
        $upload = h2UploadRequest(function () {
            for ($i = 0; $i < 64; $i++) {
                yield str_repeat('a', 1 << 18);
            }
        });
        $upload->setTransferTimeout(0);
        $upload->setInactivityTimeout(0);
        $peer->request($upload)->ignore();
        delay(0.1);

        $request = new Request('https://localhost/');
        [$cancellation, $expected] = h2LimitRequest($request, $limit);
        $response = $peer->request($request, $cancellation);
        delay(0.02);
        $peer->sendHeaders(3, [[':status', '200']], endStream: true);

        expect(h2Failure($response, 0.5))->toBeInstanceOf($expected)
            ->and($response->isComplete())->toBeTrue(); // Not the timeout of h2Failure().
    });

    expect($errors)->toBe([]);
})->with('h2 request limits')->group('Http2');

it('does not count the time a delivered body waits to be read as inactivity', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $request = new Request('https://localhost/');
        $request->setInactivityTimeout(0.1);
        $request->setInformationalResponseHandler(fn () => delay(0.03));

        $response = $peer->request($request);
        $peer->waitForHeaders(1);
        $peer->sendHeaders(1, [[':status', '103']]);
        $peer->sendHeaders(1, [[':status', '200']]);
        $peer->sendData(1, 'body');

        $body = $response->await(new TimeoutCancellation(1))->getBody();
        delay(0.2);
        $peer->sendData(1, '', endStream: true);

        expect($body->buffer(new TimeoutCancellation(1)))->toBe('body');
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('applies the header table size of the server', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $peer->sendSetting(Http2Parser::HEADER_TABLE_SIZE, 0);
        delay(0.02);

        foreach ([1, 3] as $stream) {
            $request = new Request('https://localhost/');
            $request->setHeader('x-repeated', 'some value');
            $peer->request($request)->ignore();

            $frames = $peer->framesUntil(fn (array $f) => $f['type'] === Http2Parser::HEADERS);
            $block = end($frames)['payload'];

            if ($stream === 1) {
                expect($block[0])->toBe("\x20");
            }

            // A fresh decoder has an empty table, so this fails if the block refers to an earlier one.
            expect((new HPack)->decode($block, 16384))->toContain(['x-repeated', 'some value']);
        }
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('fails only the request whose response headers exceed its limit', function (bool $informational) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) use ($informational) {
        $request = new Request('https://localhost/');
        $request->setHeaderSizeLimit(100);
        $limited = $peer->request($request);
        $other = $peer->request(new Request('https://localhost/'));
        $peer->waitForHeaders(3);

        $headers = [[':status', $informational ? '103' : '200'], ['x-large', str_repeat('a', 200)]];
        $peer->sendHeaders(1, $headers);
        $peer->sendHeaders(3, [[':status', '200'], $headers[1]], endStream: true);

        expect(h2Failure($limited, 0.5)?->getMessage())->toContain('size limit')
            ->and($other->await(new TimeoutCancellation(2))->getStatus())->toBe(200)
            ->and(h2ResetCode($peer->framesUntilPong(), 1))->toBe(Http2Parser::CANCEL);
    });

    expect($errors)->toBe([]);
})->with(['informational' => true, 'final' => false])->group('Http2');

it('accepts response headers above 16 KiB if the request allows them', function (int $limit) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) use ($limit) {
        $request = new Request('https://localhost/');
        $request->setHeaderSizeLimit($limit);
        $response = $peer->request($request);
        $peer->waitForHeaders(1);
        $peer->sendHeaders(1, [[':status', '200'], ['x-large', str_repeat('~', 40_000)]], endStream: true);

        expect(strlen($response->await(new TimeoutCancellation(2))->getHeader('x-large')))->toBe(40_000);
    });

    expect($errors)->toBe([]);
})->with(['64 KiB' => 65536, 'no limit' => 0])->group('Http2');

it('accepts a body of exactly the size limit and no more', function (string $body, bool $accepted) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) use ($body, $accepted) {
        $request = new Request('https://localhost/');
        $request->setBodySizeLimit(5);
        $response = $peer->request($request);
        $peer->waitForHeaders(1);
        $peer->sendHeaders(1, [[':status', '200']]);
        $peer->sendData(1, $body, endStream: true);

        $result = async(fn () => $response->await()->getBody()->buffer());

        if ($accepted) {
            expect($result->await(new TimeoutCancellation(2)))->toBe($body);
        } else {
            expect(h2Failure($result)?->getMessage())->toContain('Body size limit exceeded');
        }
    });

    expect($errors)->toBe([]);
})->with([['12345', true], ['123456', false]])->group('Http2');

it('does not answer RST_STREAM with RST_STREAM', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $response = $peer->request(new Request('https://localhost/'));
        $peer->waitForHeaders(1);
        $peer->sendReset(1, Http2Parser::REFUSED_STREAM);

        expect(h2Failure($response)?->getMessage())->toContain('Stream refused')
            ->and(h2FrameTypes($peer->framesUntilPong(), Http2Parser::RST_STREAM))->toBe([]);
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('ends an upload while the stream window is negative', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $peer->request(h2UploadRequest(function () {
            yield 'abc';
            delay(0.1);
        }))->ignore();

        $peer->framesUntil(fn (array $f) => $f['type'] === Http2Parser::DATA);
        $peer->sendSetting(Http2Parser::INITIAL_WINDOW_SIZE, 0);

        $frames = $peer->framesUntil(fn (array $f) => $f['type'] === Http2Parser::DATA, 0.5);
        $data = h2FrameTypes($frames, Http2Parser::DATA, 1);

        expect($data)->toHaveCount(1)
            ->and($data[0]['flags'])->toBe(Http2Parser::END_STREAM)
            ->and($data[0]['payload'])->toBe('');
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('sends no DATA after the stream is reset', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $content = h2BodyThatIgnoresCancellation();
        $cancellation = new DeferredCancellation;
        $response = $peer->request(new Request('https://localhost/', 'POST', $content), $cancellation->getCancellation());
        $peer->framesUntil(fn (array $f) => $f['type'] === Http2Parser::DATA);

        $cancellation->cancel();

        expect(h2Failure($response))->toBeInstanceOf(CancelledException::class);

        delay(0.4);
        $frames = $peer->framesUntilPong();

        expect(h2ResetCode($frames, 1))->toBe(Http2Parser::CANCEL)
            ->and(h2FrameTypes($frames, Http2Parser::DATA))->toBe([])
            ->and($content->reads)->toBeLessThan(4);
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('opens no streams after the last stream ID and closes once the open ones are done', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        (new ReflectionProperty($peer->processor, 'streamId'))->setValue($peer->processor, 0x7FFFFFFF - 2);

        $response = $peer->request(new Request('https://localhost/'));
        $peer->waitForHeaders(0x7FFFFFFF);

        expect($peer->processor->getRemainingStreams())->toBe(0)
            ->and($peer->processor->isClosed())->toBeTrue();

        $peer->sendHeaders(0x7FFFFFFF, [[':status', '200']], endStream: true);

        expect($response->await(new TimeoutCancellation(2))->getStatus())->toBe(200)
            ->and($peer->reachesEnd())->toBeTrue();
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('fails only the stream with a malformed response', function (Closure $send, bool $assertions) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) use ($send) {
        $malformed = $peer->request(new Request('https://localhost/'));
        $other = $peer->request(new Request('https://localhost/'));
        $peer->waitForHeaders(3);

        $send($peer);

        expect(h2Failure(async(fn () => $malformed->await()->getBody()->buffer())))->toBeInstanceOf(Exception::class)
            ->and(h2ResetCode($peer->framesUntilPong(), 1))->toBe(Http2Parser::CANCEL);

        $peer->sendHeaders(3, [[':status', '200']], endStream: true);

        expect($other->await(new TimeoutCancellation(2))->getStatus())->toBe(200);
    }, $assertions);

    expect($errors)->toBe([]);
})->with([
    'DATA before HEADERS' => [fn (H2ClientLifecyclePeer $peer) => $peer->sendData(1, 'a')],
    'END_STREAM before HEADERS' => [fn (H2ClientLifecyclePeer $peer) => $peer->sendData(1, '', endStream: true)],
    'END_STREAM on an informational response' => [
        fn (H2ClientLifecyclePeer $peer) => $peer->sendHeaders(1, [[':status', '103']], endStream: true),
    ],
    'trailers that do not end the stream' => [function (H2ClientLifecyclePeer $peer) {
        $peer->sendTogether(function () use ($peer) {
            $peer->sendHeaders(1, [[':status', '200']]);
            $peer->sendHeaders(1, [['x-trailer', 'a']]);
            $peer->sendHeaders(1, [['x-trailer', 'b']]);
        });
    }],
    'invalid header value' => [
        fn (H2ClientLifecyclePeer $peer) => $peer->sendHeaders(1, [[':status', '200'], ['x-header', "a\nb"]]),
    ],
    'invalid informational header value' => [
        fn (H2ClientLifecyclePeer $peer) => $peer->sendHeaders(1, [[':status', '103'], ['x-header', "a\nb"]]),
    ],
    'numeric header name' => [
        fn (H2ClientLifecyclePeer $peer) => $peer->sendHeaders(1, [[':status', '200'], ['123', 'a']]),
    ],
])->with('h2 client assertions')->group('Http2');

it('closes the connection when a setting makes a stream window too large', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $response = $peer->request(h2UploadRequest(function () {
            yield 'a';
            delay(0.3);
        }));
        $peer->framesUntil(fn (array $f) => $f['type'] === Http2Parser::DATA);

        $peer->send(Http2Parser::WINDOW_UPDATE, 0, 1, pack('N', 0x7FFFFFFF - 65535));
        $peer->sendSetting(Http2Parser::INITIAL_WINDOW_SIZE, 0x7FFFFFFF);

        $frames = $peer->framesUntil(fn (array $f) => $f['type'] === Http2Parser::GOAWAY, 0.5);
        $goAways = h2FrameTypes($frames, Http2Parser::GOAWAY);

        expect($goAways)->toHaveCount(1)
            ->and(unpack('N', $goAways[0]['payload'], 4)[1])->toBe(Http2Parser::FLOW_CONTROL_ERROR)
            ->and(h2Failure($response))->toBeInstanceOf(SocketException::class);
    });

    expect($errors)->toBe([]);
})->group('Http2');
