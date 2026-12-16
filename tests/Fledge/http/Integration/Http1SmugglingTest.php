<?php

use Fledge\Async\Http\Server\RequestHandler\ClosureRequestHandler;
use Fledge\Async\Http\Server\Response as ServerResponse;

require_once __DIR__.'/../Fixtures/raw_http1.php';

function echoBodyHandler(): ClosureRequestHandler
{
    return new ClosureRequestHandler(fn ($request): ServerResponse => new ServerResponse(200, [], 'body:'.$request->getBody()->buffer()));
}

it('rejects a request carrying both content-length and transfer-encoding with 400', function () {
    [$server, $port] = startHttp1RawServer(echoBodyHandler());

    try {
        $response = rawHttp1Exchange($port, "POST / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\nContent-Length: 4\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n");

        expect(rawHttp1Status($response))->toBe(400);
    } finally {
        $server->stop();
    }
});

it('still accepts a plain chunked request', function () {
    [$server, $port] = startHttp1RawServer(echoBodyHandler());

    try {
        $response = rawHttp1Exchange($port, "POST / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n0\r\n\r\n");

        expect(rawHttp1Status($response))->toBe(200)->and($response)->toContain('body:abc');
    } finally {
        $server->stop();
    }
});

it('rejects a chunk whose data is not terminated by CRLF', function () {
    [$server, $port] = startHttp1RawServer(echoBodyHandler());

    try {
        // Chunk size 3 but four data bytes follow before the next size line.
        $response = rawHttp1Exchange($port, "POST / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabcXY0\r\n\r\n");

        // The parser aborts mid-body, so the server either answers 400 or drops the connection; it must never serve the request.
        expect(rawHttp1Status($response))->not->toBe(200);
    } finally {
        $server->stop();
    }
});

it('rejects a chunk-size line that contains a bare LF', function (string $chunks) {
    [$server, $port] = startHttp1RawServer(echoBodyHandler());

    try {
        $response = rawHttp1Exchange($port, "POST / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\nTransfer-Encoding: chunked\r\n\r\n{$chunks}");

        // As above: a 400 or a dropped connection, but never a served request.
        expect(rawHttp1Status($response))->not->toBe(200);
    } finally {
        $server->stop();
    }
})->with([
    'after the size' => ["3\n\r\nabc\r\n0\r\n\r\n"],
    'after the last chunk size' => ["3\r\nabc\r\n0\n\r\n\r\n"],
    'before the last chunk size' => ["3\r\nabc\r\n\n0\r\n\r\n"],
]);

it('rejects a request line whose method is not a token', function (string $method) {
    [$server, $port] = startHttp1RawServer(echoBodyHandler(), Fledge\Async\Http\Server\SocketHttpServer::createForDirectAccess(
        new Psr\Log\NullLogger,
        allowedMethods: null,
    ));

    try {
        $response = rawHttp1Exchange($port, "{$method} / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");

        expect(rawHttp1Status($response))->toBe(400);
    } finally {
        $server->stop();
    }
})->with(['line feed' => "GE\nT", 'line break' => "X\r\nGET", 'tab' => "GET\t"]);
