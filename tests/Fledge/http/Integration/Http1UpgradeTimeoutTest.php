<?php

declare(strict_types=1);

use Fledge\Async\Http\Server\Driver\DefaultHttpDriverFactory;
use Fledge\Async\Http\Server\RequestHandler\ClosureRequestHandler;
use Fledge\Async\Http\Server\Response as ServerResponse;
use Fledge\Async\Http\Server\SocketHttpServer;
use Fledge\Async\TimeoutCancellation;
use Fledge\Loop;
use Psr\Log\NullLogger;

use function Fledge\Async\delay;
use function Fledge\Async\Stream\connect;

require_once __DIR__.'/../Fixtures/raw_http1.php';

it('arms no connection timeout for body bytes that arrive after the connection was upgraded', function () {
    $handler = new ClosureRequestHandler(function (): ServerResponse {
        $response = new ServerResponse;
        $response->upgrade(fn () => delay(4));

        return $response;
    });

    [$server, $port] = startHttp1RawServer($handler, SocketHttpServer::createForDirectAccess(
        new NullLogger,
        httpDriverFactory: new DefaultHttpDriverFactory(new NullLogger, streamTimeout: 1, connectionTimeout: 1),
    ));

    $errors = [];
    Loop::setErrorHandler(function (Throwable $e) use (&$errors): void {
        $errors[] = $e::class.': '.$e->getMessage();
    });
    $assertions = ini_set('zend.assertions', '0'); // As in production.

    try {
        $cancellation = new TimeoutCancellation(LOOPBACK_TIMEOUT);
        $socket = connect("tcp://127.0.0.1:{$port}", null, $cancellation);
        $socket->write("GET / HTTP/1.1\r\nHost: localhost\r\nConnection: upgrade\r\nUpgrade: test\r\nContent-Length: 10\r\n\r\n");

        expect($socket->read($cancellation))->toContain('101');

        delay(0.05); // Let the server run the upgrade handler, which ends the connection timeout.
        $socket->write('abc');
        delay(2.5); // Let the connection timeout elapse and the timeout queue tick.

        expect($errors)->toBe([]);
        $socket->close();
    } finally {
        ini_set('zend.assertions', (string) $assertions);
        Loop::setErrorHandler(null);
        $server->stop();
    }
});
