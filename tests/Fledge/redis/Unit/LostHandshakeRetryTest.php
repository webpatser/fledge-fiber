<?php

use Fledge\Async\Redis\Connection\RedisConnectionException;
use Fledge\Fiber\Redis\FledgeRedisConnector;
use Fledge\Loop;

/**
 * A loopback server that answers each connection's first command (AUTH) with
 * the scripted reply for that connection, or closes the connection when the
 * reply is null. Every later command gets ":1". No Redis server is needed.
 */
final class HandshakeRedisServer
{
    public int $accepted = 0;

    public readonly int $port;

    /** @var resource */
    private $listener;

    /** @var array<string, resource> */
    private array $watchers = [];

    /**
     * @param  list<?string>  $authReplies
     */
    public function __construct(private array $authReplies)
    {
        $this->listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr(stream_socket_get_name($this->listener, false), ':'), 1);

        $id = Loop::unreference(Loop::onReadable($this->listener, function (): void {
            $client = @stream_socket_accept($this->listener, 0);

            if ($client !== false) {
                $this->serve($client, $this->authReplies[$this->accepted++] ?? null);
            }
        }));
        $this->watchers[$id] = $this->listener;
    }

    public function stop(): void
    {
        foreach (array_keys($this->watchers) as $id) {
            $this->close($id);
        }
    }

    /**
     * @param  resource  $client
     */
    private function serve($client, ?string $authReply): void
    {
        $authenticated = false;

        $id = Loop::unreference(Loop::onReadable($client, function (string $id) use ($client, $authReply, &$authenticated): void {
            $data = fread($client, 8192);

            if ($data === '' || $data === false || (! $authenticated && $authReply === null)) {
                $this->close($id);

                return;
            }

            fwrite($client, $authenticated ? ":1\r\n" : $authReply."\r\n");
            $authenticated = true;
        }));
        $this->watchers[$id] = $client;
    }

    private function close(string $id): void
    {
        Loop::cancel($id);
        fclose($this->watchers[$id]);
        unset($this->watchers[$id]);
    }
}

/**
 * Run a command that is never retried itself (RPUSH) on a fresh connection.
 */
function lostHandshakeRpush(HandshakeRedisServer $server): mixed
{
    try {
        return (new FledgeRedisConnector)
            ->connect(['host' => '127.0.0.1', 'port' => $server->port, 'password' => 'secret'], [])
            ->command('rpush', ['key', 'value']);
    } finally {
        $server->stop();
    }
}

it('connects once more when the connection is lost during the handshake', function () {
    $server = new HandshakeRedisServer([null, '+OK']);

    expect(lostHandshakeRpush($server))->toBe(1)
        ->and($server->accepted)->toBe(2);
});

it('gives up when the second handshake is lost too', function () {
    $server = new HandshakeRedisServer([null, null, '+OK']);

    expect(fn () => lostHandshakeRpush($server))->toThrow(RedisConnectionException::class)
        ->and($server->accepted)->toBe(2);
});

it('does not connect again after rejected credentials', function () {
    $server = new HandshakeRedisServer(['-WRONGPASS invalid username-password pair', '+OK']);

    expect(fn () => lostHandshakeRpush($server))->toThrow(RedisConnectionException::class, 'WRONGPASS')
        ->and($server->accepted)->toBe(1);
});
