<?php

declare(strict_types=1);

use Fledge\Async\Stream\Socks5SocketConnector;
use Fledge\Async\Stream\SocketException;

function socks5Target(string $target): array
{
    return (new ReflectionMethod(Socks5SocketConnector::class, 'parseTarget'))->invoke(null, $target);
}

it('splits a tunnel target into host and explicit port', function (string $target, string $host, int $port): void {
    expect(socks5Target($target))->toBe([$host, $port]);
})->with([
    'tcp uri' => ['tcp://example.com:443', 'example.com', 443],
    'bare authority' => ['example.com:443', 'example.com', 443],
    'ipv4' => ['127.0.0.1:8080', '127.0.0.1', 8080],
    'ipv6 literal' => ['tcp://[::1]:1080', '::1', 1080],
    'default port of a known scheme is kept' => ['http://example.com:80', 'example.com', 80],
]);

it('rejects a target without a usable port or host', function (string $target): void {
    socks5Target($target);
})->throws(SocketException::class)->with([
    'no port' => ['tcp://example.com'],
    'bare host' => ['example.com'],
    'port out of range' => ['tcp://example.com:70000'],
    'port zero' => ['tcp://example.com:0'],
    'no host' => ['tcp://:443'],
]);
