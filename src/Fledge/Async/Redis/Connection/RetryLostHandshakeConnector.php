<?php declare(strict_types=1);

namespace Fledge\Async\Redis\Connection;

use Fledge\Async\Cancellation;
use Fledge\Async\ForbidCloning;
use Fledge\Async\ForbidSerialization;
use Fledge\Async\Redis\Protocol\QueryException;
use Fledge\Async\Redis\RedisException;
use Fledge\Async\Stream\SocketException;

/**
 * Connects once more when the connection is lost during the handshake (AUTH,
 * SELECT, CLIENT SETNAME), as Laravel's PhpRedisConnector does. No user command
 * has been sent at that point, so the retry is safe for every command.
 *
 * A failed socket connect (refused, timed out, TLS) and an error reply (wrong
 * password, unknown database) are not lost connections and fail at once.
 */
final readonly class RetryLostHandshakeConnector implements RedisConnector
{
    use ForbidCloning;
    use ForbidSerialization;

    public function __construct(private RedisConnector $connector)
    {
    }

    public function connect(?Cancellation $cancellation = null): RedisConnection
    {
        try {
            return $this->connector->connect($cancellation);
        } catch (RedisException $exception) {
            if ($exception instanceof QueryException
                || $exception instanceof RedisWireException
                || $exception->getPrevious() instanceof SocketException
            ) {
                throw $exception;
            }
        }

        return $this->connector->connect($cancellation);
    }
}
