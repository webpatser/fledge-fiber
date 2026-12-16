<?php declare(strict_types=1);

namespace Fledge\Async\Http\Client\Connection;

use Fledge\Async\Cancellation;
use Fledge\Async\CompositeException;
use Fledge\Async\DeferredFuture;
use Fledge\Async\ForbidSerialization;
use Fledge\Async\Future;
use Fledge\Async\Http\Client\Request;
use Fledge\Async\Http\Client\Response;
use Fledge\Async\Http\Client\SocketException;
use Fledge\Loop;
use function Fledge\Async\async;
use function Fledge\Async\Http\Client\events;

final class ConnectionLimitingPool implements ConnectionPool
{
    use ForbidSerialization;

    /** Connections without any stream that one request opens before it fails. */
    private const MAX_UNUSABLE_CONNECTIONS = 3;

    /**
     * Create a connection pool that limits the number of connections per authority.
     *
     * @param int $connectionLimit Maximum number of connections allowed to a single authority.
     */
    public static function byAuthority(int $connectionLimit, ?ConnectionFactory $connectionFactory = null): self
    {
        return new self($connectionLimit, $connectionFactory);
    }

    private static function formatUri(Request $request): string
    {
        $uri = $request->getUri();
        $scheme = $uri->getScheme();

        $isHttps = $scheme === 'https';
        $defaultPort = $isHttps ? 443 : 80;

        $host = $uri->getHost();
        $port = $uri->getPort() ?? $defaultPort;

        $authority = $host . ':' . $port;

        return $scheme . '://' . $authority;
    }

    private ConnectionFactory $connectionFactory;

    /** @var array<string, \ArrayObject<int, Future<Connection>>> */
    private array $connections = [];

    /** @var array<int, Connection> Idle connections, indexed by connection object ID. */
    private array $idleConnections = [];

    /** @var array<int, int> Map of connection object IDs to request counts. */
    private array $activeRequestCounts = [];

    /**
     * Waiters with the cancellation of their request and whether they are opening a connection meanwhile. Completed
     * with a connection to use, or with null if a waiter that opens none has to look for a connection again.
     *
     * @var array<string, array<int, array{DeferredFuture<Connection|null>, Cancellation, bool}>>
     */
    private array $waiting = [];

    /** @var array<string, bool> Map of URIs to flags to wait for potential HTTP/2 connection. */
    private array $waitForPriorConnection = [];

    /** @var \WeakMap<Connection, true> Connections that have provided a stream to any request. */
    private readonly \WeakMap $usedConnections;

    private int $totalConnectionAttempts = 0;

    private int $totalStreamRequests = 0;

    private int $openConnectionCount = 0;

    private function __construct(private readonly int $connectionLimit, ?ConnectionFactory $connectionFactory = null)
    {
        if ($connectionLimit < 1) {
            throw new \Error('The connection limit must be greater than 0');
        }

        $this->usedConnections = new \WeakMap();
        $this->connectionFactory = $connectionFactory ?? new DefaultConnectionFactory();
    }

    public function __clone()
    {
        $this->connections = [];
        $this->totalConnectionAttempts = 0;
        $this->totalStreamRequests = 0;
        $this->openConnectionCount = 0;
    }

    public function __destruct()
    {
        foreach ($this->connections as $connectionFutures) {
            foreach ($connectionFutures as $connectionFuture) {
                (void) $connectionFuture->map(static function (Connection $connection): void {
                    if ($connection->isIdle()) {
                        $connection->close();

                        return;
                    }

                    // A response body may still be streaming on this connection; closing now
                    // would abort it. The connection exposes no idle callback, so poll with an
                    // unreferenced timer and close once the in-flight streams have finished.
                    $callbackId = Loop::repeat(0.1, static function (string $callbackId) use ($connection): void {
                        if ($connection->isIdle()) {
                            Loop::cancel($callbackId);
                            $connection->close();
                        }
                    });
                    Loop::unreference($callbackId);
                    $connection->onClose(static fn () => Loop::cancel($callbackId));
                });
            }
        }
    }

    public function getTotalConnectionAttempts(): int
    {
        return $this->totalConnectionAttempts;
    }

    public function getTotalStreamRequests(): int
    {
        return $this->totalStreamRequests;
    }

    public function getOpenConnectionCount(): int
    {
        return $this->openConnectionCount;
    }

    public function getStream(Request $request, Cancellation $cancellation): Stream
    {
        $this->totalStreamRequests++;

        $uri = self::formatUri($request);

        [$connection, $stream] = $this->getStreamFor($uri, $request, $cancellation);

        $connectionId = \spl_object_id($connection);
        $this->activeRequestCounts[$connectionId] = ($this->activeRequestCounts[$connectionId] ?? 0) + 1;
        unset($this->idleConnections[$connectionId]);

        $poolRef = \WeakReference::create($this);
        $releaseCallback = static function () use ($poolRef, $connection, $uri): void {
            $pool = $poolRef->get();
            if ($pool) {
                $pool->onReadyConnection($connection, $uri);
            } elseif ($connection->isIdle()) {
                $connection->close();
            }
        };

        return HttpStream::fromStream(
            $stream,
            function (Request $request, Cancellation $cancellation) use (
                $releaseCallback,
                $connection,
                $stream,
                $uri
            ): Response {
                try {
                    $response = $stream->request($request, $cancellation);
                } catch (\Throwable $e) {
                    $this->onReadyConnection($connection, $uri);
                    throw $e;
                }

                $response->getTrailers()->finally($releaseCallback)->ignore();

                return $response;
            },
            $releaseCallback,
        );
    }

    /**
     * @return array{Connection, Stream}
     */
    private function getStreamFor(string $uri, Request $request, Cancellation $cancellation): array
    {
        $isHttps = $request->getUri()->getScheme() === 'https';

        $unusableConnections = 0;

        while (true) {
            $connections = $this->connections[$uri] ?? []; // Replaced once the last connection is dropped.

            foreach ($connections as $connectionFuture) {
                \assert($connectionFuture instanceof Future);

                try {
                    if ($isHttps && ($this->waitForPriorConnection[$uri] ?? true)) {
                        // Wait for first successful connection if using a secure connection (maybe we can use HTTP/2).
                        $connection = $connectionFuture->await($cancellation);
                    } elseif ($connectionFuture->isComplete()) {
                        $connection = $connectionFuture->await();
                    } else {
                        continue;
                    }
                } catch (\Exception $exception) {
                    $cancellation->throwIfRequested(); // This request was cancelled while waiting.

                    continue; // Ignore cancellations and errors of other requests.
                }

                \assert($connection instanceof Connection);

                $stream = $this->getStreamFromConnection($connection, $request);

                if ($stream === null) {
                    if (!$this->isAdditionalConnectionAllowed($uri) && $this->isConnectionIdle($connection)) {
                        $connection->close();
                        break;
                    }

                    continue; // No stream available for the given request.
                }

                return [$connection, $stream];
            }

            $deferred = new DeferredFuture;
            $futureFromDeferred = $deferred->getFuture();
            $deferredId = \spl_object_id($deferred);

            $connecting = $this->isAdditionalConnectionAllowed($uri);
            $this->waiting[$uri][$deferredId] = [$deferred, $cancellation, $connecting];

            if (!$connecting) {
                try {
                    // Queue time counts against the request's cancellation, as curl counts it in CURLOPT_TIMEOUT.
                    $connection = $futureFromDeferred->await($cancellation);
                } finally {
                    $this->removeWaiting($uri, $deferredId);
                }

                $stream = $connection === null ? null : $this->getStreamFromConnection($connection, $request);

                if ($stream === null) {
                    continue; // Look for a different connection, or wait for one to become available.
                }

                return [$connection, $stream];
            }

            $this->totalConnectionAttempts++;

            $connectionFuture = async($this->connectionFactory->create(...), $request, $cancellation);

            $futureId = \spl_object_id($connectionFuture);
            $this->connections[$uri] ??= new \ArrayObject();
            $this->connections[$uri][$futureId] = $connectionFuture;

            Loop::queue(function () use (
                $connectionFuture,
                $uri,
                $futureId,
                $isHttps
            ): void {
                try {
                    /** @var Connection $connection */
                    $connection = $connectionFuture->await();
                } catch (\Throwable) {
                    $this->dropConnection($uri, null, $futureId);
                    return;
                }

                $connectionId = \spl_object_id($connection);
                $this->openConnectionCount++;

                if ($isHttps) {
                    $this->waitForPriorConnection[$uri] = \in_array('2', $connection->getProtocolVersions(), true);
                }

                $poolRef = \WeakReference::create($this);
                $connection->onClose(static function () use ($poolRef, $uri, $connectionId, $futureId): void {
                    $pool = $poolRef->get();
                    if ($pool) {
                        $pool->openConnectionCount--;
                        $pool->dropConnection($uri, $connectionId, $futureId);
                    }
                });

                if ($connection instanceof Http2Connection) {
                    $connection->onAvailable(static fn () => $poolRef->get()?->wakeWaiting($uri));
                }

                // The connection may offer more streams than the request it was opened for needs.
                $this->wakeWaiting($uri);
            });

            try {
                // Await both new connection future and deferred to reuse an existing connection.
                $connection = Future\awaitFirst([$connectionFuture, $futureFromDeferred], $cancellation);
            } catch (CompositeException $exception) {
                [$exception] = $exception->getReasons(); // The first reason is why the connection failed.
                throw $exception;
            } finally {
                $this->removeWaiting($uri, $deferredId); // DeferredFuture no longer needed for this request.
            }

            \assert($connection instanceof Connection);

            $stream = $this->getStreamFromConnection($connection, $request);

            if ($stream === null) {
                // Potentially reused connection did not have an available stream for the given request.
                $connection = $connectionFuture->await($cancellation); // Wait for new connection request instead.

                $stream = $this->getStreamFromConnection($connection, $request);

                if ($stream === null) {
                    if (!isset($this->usedConnections[$connection])) {
                        // Nobody got a stream, so the server refuses requests; do not reconnect forever.
                        $connection->close();

                        if (++$unusableConnections === self::MAX_UNUSABLE_CONNECTIONS) {
                            events()->requestRejected($request); // Nothing was sent, so it can safely be retried.

                            throw new SocketException(\sprintf(
                                "Giving up on '%s': %d new connections offered no streams",
                                $uri,
                                $unusableConnections,
                            ));
                        }
                    }

                    // Otherwise other requests used the new connection first. Go around again.
                    continue;
                }
            }

            return [$connection, $stream];
        }
    }

    private function getStreamFromConnection(Connection $connection, Request $request): ?Stream
    {
        if ($connection->isClosed()) {
            return null; // Connection closed during iteration over available connections.
        }

        if (!\array_intersect($request->getProtocolVersions(), $connection->getProtocolVersions())) {
            return null; // Connection does not support any of the requested protocol versions.
        }

        $stream = $connection->getStream($request);

        if ($stream !== null) {
            $this->usedConnections[$connection] = true;
        }

        return $stream;
    }

    private function isAdditionalConnectionAllowed(string $uri): bool
    {
        return \count($this->connections[$uri] ?? []) < $this->connectionLimit;
    }

    private function onReadyConnection(Connection $connection, string $uri): void
    {
        $connectionId = \spl_object_id($connection);
        if (isset($this->activeRequestCounts[$connectionId])) {
            $this->activeRequestCounts[$connectionId]--;

            if ($this->activeRequestCounts[$connectionId] === 0) {
                while (\count($this->idleConnections) > 64) { // not customizable for now
                    $idleConnection = \reset($this->idleConnections);
                    $key = \key($this->idleConnections);
                    unset($this->idleConnections[$key]);
                    $idleConnection->close();
                }

                $this->idleConnections[$connectionId] = $connection;
            }
        }

        while (!empty($this->waiting[$uri])) {
            /** @var DeferredFuture $deferred */
            [$deferred, $waiterCancellation] = \reset($this->waiting[$uri]);
            $this->removeWaiting($uri, \spl_object_id($deferred));

            if ($waiterCancellation->isRequested()) {
                // The waiter is leaving and would drop the connection; offer it to the next one.
                continue;
            }

            $deferred->complete($connection);

            return;
        }
    }

    /** Lets waiters look for a connection again; those that find none wait again, in the same order. */
    private function wakeWaiting(string $uri): void
    {
        foreach ($this->waiting[$uri] ?? [] as $deferredId => [$deferred, , $connecting]) {
            if (!$connecting) {
                $this->removeWaiting($uri, $deferredId);
                $deferred->complete(null);
            }
        }
    }

    private function isConnectionIdle(Connection $connection): bool
    {
        $connectionId = \spl_object_id($connection);

        \assert(
            !isset($this->activeRequestCounts[$connectionId])
            || $this->activeRequestCounts[$connectionId] >= 0
        );

        return ($this->activeRequestCounts[$connectionId] ?? 0) === 0;
    }

    private function removeWaiting(string $uri, int $deferredId): void
    {
        unset($this->waiting[$uri][$deferredId]);
        if (empty($this->waiting[$uri])) {
            unset($this->waiting[$uri]);
        }
    }

    private function dropConnection(string $uri, ?int $connectionId, int $futureId): void
    {
        unset($this->connections[$uri][$futureId]);
        if ($connectionId !== null) {
            unset($this->activeRequestCounts[$connectionId], $this->idleConnections[$connectionId]);
        }

        if (\count($this->connections[$uri]) === 0) {
            unset($this->connections[$uri], $this->waitForPriorConnection[$uri]);
        }

        $this->wakeWaiting($uri); // One of them may open a new connection now.
    }
}
