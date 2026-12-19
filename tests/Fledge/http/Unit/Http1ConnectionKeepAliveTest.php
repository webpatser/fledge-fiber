<?php

use Fledge\Async\Http\Client\Connection\Http1Connection;
use Fledge\Async\Http\Client\Request;
use Fledge\Async\NullCancellation;

use function Fledge\Async\now;
use function Fledge\Async\Http\Client\events;
use function Fledge\Async\Stream\createSocketPair;

function keepAliveConnection(): array
{
    try {
        [$server, $client] = createSocketPair();
    } catch (\Throwable $e) {
        test()->markTestSkipped('Socket pair unavailable: '.$e->getMessage());
    }

    $connection = new Http1Connection($client, 0.0, null, 2.0);

    $request = new Request('http://localhost');
    events()->requestStart($request);

    $stream = $connection->getStream($request);
    $server->write("HTTP/1.1 204 No Content\r\nKeep-Alive: timeout=5\r\nContent-Length: 0\r\n\r\n");
    $stream->request($request, new NullCancellation)->getBody()->buffer();

    return [$connection, $server];
}

function setLastUsedAt(Http1Connection $connection, float $value): void
{
    (new ReflectionProperty($connection, 'lastUsedAt'))->setValue($connection, $value);
}

it('does not reuse a connection idle past the Keep-Alive timeout', function () {
    [$connection, $server] = keepAliveConnection();

    setLastUsedAt($connection, now() - 10);

    // POST is not idempotent, so only the remaining time decides.
    expect($connection->getStream(new Request('http://localhost', 'POST')))->toBeNull();

    $server->close();
});

it('reuses a connection idle within the Keep-Alive timeout', function () {
    [$connection, $server] = keepAliveConnection();

    setLastUsedAt($connection, now() - 2);

    $next = new Request('http://localhost', 'POST');
    events()->requestStart($next);

    expect($connection->getStream($next))->not->toBeNull();

    $server->close();
});
