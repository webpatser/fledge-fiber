<?php

declare(strict_types=1);

use Fledge\Async\CancelledException;
use Fledge\Async\DeferredCancellation;
use Fledge\Async\Future;
use Fledge\Async\Http\Client\Request;
use Fledge\Async\Http\Client\SocketException;
use Fledge\Async\Http\Http2\Http2Parser;
use Fledge\Async\TimeoutCancellation;

use function Fledge\Async\async;
use function Fledge\Async\delay;

require_once __DIR__.'/../Fixtures/h2client.php';

/** @param  Closure(Request, Future):void  $handler */
function h2RequestWithPush(Closure $handler): Request
{
    $request = new Request('https://localhost/');
    $request->setPushHandler($handler);

    return $request;
}

dataset('h2 push assertions', ['assertions on' => true, 'assertions off' => false]);

it('delivers a pushed response to a handler that waits for it', function (bool $assertions) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $body = null;
        $peer->request(h2RequestWithPush(function (Request $request, Future $response) use (&$body) {
            $body = $response->await(new TimeoutCancellation(0.5))->getBody()->buffer();
        }))->ignore();
        $peer->waitForHeaders(1);

        $peer->sendPush(1, 2);
        $peer->sendHeaders(2, [[':status', '200']]);
        $peer->sendData(2, 'pushed', endStream: true);
        delay(0.05);

        expect($body)->toBe('pushed')
            ->and(h2FrameTypes($peer->framesUntilPong(), Http2Parser::RST_STREAM))->toBe([]);
    }, $assertions);

    expect($errors)->toBe([]);
})->with('h2 push assertions')->group('Http2');

it('delivers a pushed response that arrives together with its promise', function (bool $assertions) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $pushed = null;
        $peer->request(h2RequestWithPush(function (Request $request, Future $response) use (&$pushed) {
            $pushed = $response;
        }))->ignore();
        $peer->waitForHeaders(1);

        $peer->sendTogether(function () use ($peer) {
            $peer->sendPush(1, 2);
            $peer->sendHeaders(2, [[':status', '200']]);
            $peer->sendData(2, 'pushed', endStream: true);
        });
        delay(0.05);

        expect($pushed?->await(new TimeoutCancellation(0.5))->getBody()->buffer())->toBe('pushed');
    }, $assertions);

    expect($errors)->toBe([]);
})->with('h2 push assertions')->group('Http2');

it('keeps a push open when the handler returns or the parent stream ends', function (bool $parentEnds) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) use ($parentEnds) {
        $pushed = null;
        $response = $peer->request(h2RequestWithPush(function (Request $request, Future $response) use (&$pushed) {
            $pushed = $response;
        }));
        $peer->waitForHeaders(1);
        $peer->sendPush(1, 2);

        if ($parentEnds) {
            $peer->sendHeaders(1, [[':status', '200']], endStream: true);
            $response->await(new TimeoutCancellation(2));
        } else {
            $response->ignore();
        }

        delay(0.05);

        expect(h2FrameTypes($peer->framesUntilPong(), Http2Parser::RST_STREAM))->toBe([]);

        $peer->sendHeaders(2, [[':status', '200']]);
        $peer->sendData(2, 'pushed', endStream: true);

        expect($pushed->await(new TimeoutCancellation(0.5))->getBody()->buffer())->toBe('pushed')
            ->and($peer->processor->isIdle())->toBe($parentEnds);
    });

    expect($errors)->toBe([]);
})->with(['parent open' => false, 'parent ended' => true])->group('Http2');

it('cancels a push with the cancellation of the request', function (bool $headersReceived) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) use ($headersReceived) {
        $pushed = null;
        $cancellation = new DeferredCancellation;
        $response = $peer->request(h2RequestWithPush(function (Request $request, Future $response) use (&$pushed) {
            $pushed = $response;
        }), $cancellation->getCancellation());
        $peer->waitForHeaders(1);
        $peer->sendPush(1, 2);
        $peer->sendHeaders(1, [[':status', '200']], endStream: true);
        $response->await(new TimeoutCancellation(2));

        if ($headersReceived) {
            $peer->sendHeaders(2, [[':status', '200']]);
            delay(0.02);
        }

        expect(h2FrameTypes($peer->framesUntilPong(), Http2Parser::RST_STREAM))->toBe([]);

        $cancellation->cancel();

        expect(h2Failure(async(fn () => $pushed->await()->getBody()->buffer()), 0.5))->toBeInstanceOf(CancelledException::class)
            ->and(h2ResetCode($peer->framesUntilPong(), 2))->toBe(Http2Parser::CANCEL)
            ->and($peer->processor->isIdle())->toBeTrue();
    });

    expect($errors)->toBe([]);
})->with(['before the response' => false, 'during the body' => true])->group('Http2');

it('fails the pushed response when the push is reset together with its promise', function (bool $assertions) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $failure = null;
        $peer->request(h2RequestWithPush(function (Request $request, Future $response) use (&$failure) {
            $failure = h2Failure($response, 0.5);
        }))->ignore();
        $peer->waitForHeaders(1);

        $peer->sendTogether(function () use ($peer) {
            $peer->sendPush(1, 2);
            $peer->sendReset(2);
        });
        delay(0.05);

        expect($failure)->toBeInstanceOf(SocketException::class);
    }, $assertions);

    expect($errors)->toBe([]);
})->with('h2 push assertions')->group('Http2');

it('resets a push it rejects and keeps the connection', function (array $headers) {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) use ($headers) {
        $calls = 0;
        $response = $peer->request(h2RequestWithPush(function () use (&$calls) {
            $calls++;
        }));
        $peer->waitForHeaders(1);
        $peer->sendPush(1, 2, $headers);

        expect(h2ResetCode($peer->framesUntilPong(), 2))->not->toBeNull()
            ->and($calls)->toBe(0);

        $peer->sendHeaders(1, [[':status', '200']], endStream: true);

        expect($response->await(new TimeoutCancellation(2))->getStatus())->toBe(200);
    });

    expect($errors)->toBe([]);
})->with([
    'unsafe method' => [[':method' => 'POST']],
    'other authority' => [[':authority' => 'example.com']],
    'invalid authority' => [[':authority' => 'local host']],
    'empty path' => [[':path' => '']],
    'unknown pseudo header' => [[':status' => '200']],
    'invalid header name' => [['X Header' => 'a']],
    'invalid header value' => [['x-header' => "a\nb"]],
    'numeric header name' => [['123' => 'a']],
    'headers over the size limit' => [['x-header' => str_repeat('a', 20_000)]],
])->group('Http2');

it('resets a push for a stream that is no longer open', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $cancellation = new DeferredCancellation;
        $response = $peer->request(h2RequestWithPush(fn () => null), $cancellation->getCancellation());
        $peer->waitForHeaders(1);
        $cancellation->cancel();
        h2Failure($response);
        $peer->sendPush(1, 2);

        expect(h2ResetCode($peer->framesUntilPong(), 2))->toBe(Http2Parser::CANCEL)
            ->and($peer->processor->isClosed())->toBeFalse();
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('finishes open pushes after a GOAWAY', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $pushed = null;
        $response = $peer->request(h2RequestWithPush(function (Request $request, Future $response) use (&$pushed) {
            $pushed = $response;
        }));
        $peer->waitForHeaders(1);
        $peer->sendPush(1, 2);
        delay(0.02);
        $peer->sendGoAway(1);
        $peer->sendHeaders(1, [[':status', '200']], endStream: true);

        expect($response->await(new TimeoutCancellation(2))->getStatus())->toBe(200);

        $peer->sendHeaders(2, [[':status', '200']]);
        $peer->sendData(2, 'pushed', endStream: true);

        expect($pushed->await(new TimeoutCancellation(0.5))->getBody()->buffer())->toBe('pushed')
            ->and($peer->reachesEnd())->toBeTrue();
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('closes the connection when a promised stream ID is used again', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $response = $peer->request(h2RequestWithPush(fn (Request $request, Future $response) => h2Failure($response)));
        $peer->waitForHeaders(1);
        $peer->sendPush(1, 2);
        $peer->sendPush(1, 2);

        $frames = $peer->framesUntil(fn (array $f) => $f['type'] === Http2Parser::GOAWAY, 0.5);
        $goAways = h2FrameTypes($frames, Http2Parser::GOAWAY);

        expect($goAways)->toHaveCount(1)
            ->and(unpack('N', $goAways[0]['payload'], 4)[1])->toBe(Http2Parser::PROTOCOL_ERROR)
            ->and(h2Failure($response))->toBeInstanceOf(SocketException::class);
    });

    expect($errors)->toBe([]);
})->group('Http2');

it('refuses pushes above the advertised number of concurrent streams', function () {
    $errors = h2ClientLoopErrors(function (H2ClientLifecyclePeer $peer) {
        $peer->request(h2RequestWithPush(fn (Request $request, Future $response) => $response->await()))->ignore();
        $peer->waitForHeaders(1);

        for ($pushId = 2; $pushId <= 2 * 257; $pushId += 2) {
            $peer->sendPush(1, $pushId);
        }

        $resets = h2FrameTypes($peer->framesUntilPong(), Http2Parser::RST_STREAM);

        expect(array_column($resets, 'stream'))->toBe([514])
            ->and(unpack('N', $resets[0]['payload'])[1])->toBe(Http2Parser::REFUSED_STREAM);
    });

    // Ending the test closes the connection, which fails the handlers that still wait.
    expect(array_filter($errors, fn (string $error) => ! str_contains($error, 'SocketException')))->toBe([]);
})->group('Http2');
