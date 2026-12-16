<?php declare(strict_types=1);

namespace Fledge\Async\Http\Server\Driver\Internal;

use Fledge\Async\Http\Server\Driver\Client;
use Fledge\Async\Sync\PriorityQueue;
use Fledge\Loop;
use function Fledge\Async\async;
use function Fledge\Async\weakClosure;

/** @internal */
final class TimeoutQueue
{
    private readonly PriorityQueue $priorityQueue;

    private readonly \WeakMap $streamNames;

    private readonly string $callbackId;

    /** @var array<string, array{Client, int, \Closure(Client, int):void}> */
    private array $callbacks = [];

    public function __construct()
    {
        $this->priorityQueue = new PriorityQueue();
        $this->streamNames = new \WeakMap();

        $this->callbackId = Loop::unreference(
            Loop::repeat(1, weakClosure(function (): void {
                $now = self::now();

                while ($id = $this->priorityQueue->extract($now)) {
                    \assert(isset($this->callbacks[$id]), "Timeout cache contains an invalid client ID");

                    // Client is either idle or taking too long to send request, so simply close the connection.
                    [$client, $streamId, $onTimeout] = $this->callbacks[$id];

                    async($onTimeout, $client, $streamId)->ignore();
                }
            }))
        );
    }

    public function __destruct()
    {
        Loop::cancel($this->callbackId);
    }

    /**
     * Monotonic time in milliseconds. Whole seconds, or the time of the last check, would end a timeout early.
     */
    private static function now(): int
    {
        return \intdiv(\hrtime(true), 1_000_000);
    }

    /**
     * Insert a client and stream pair. The given closure is invoked when the timeout elapses.
     *
     * @param int $timeout Timeout in seconds.
     * @param \Closure(Client, int):void $onTimeout
     */
    public function insert(Client $client, int $streamId, \Closure $onTimeout, int $timeout): void
    {
        $cacheId = $this->makeId($client, $streamId);
        \assert(!isset($this->callbacks[$cacheId]));

        $this->callbacks[$cacheId] = [$client, $streamId, $onTimeout];
        $this->priorityQueue->insert($cacheId, self::now() + $timeout * 1000);
    }

    private function makeId(Client $client, int $streamId): string
    {
        /** @psalm-suppress InaccessibleProperty $streamNames is a WeakMap */
        $streamMap = $this->streamNames[$client] ??= new \ArrayObject();
        return $streamMap[$streamId] ??= $client->getId() . ':' . $streamId;
    }

    /**
     * Update the timeout for the associated client and stream ID. Does nothing if that timeout was never inserted or
     * has been removed, such as when request body data arrives after the connection was upgraded: an entry without a
     * callback would throw on the event loop once it elapses.
     */
    public function update(Client $client, int $streamId, int $timeout): void
    {
        $cacheId = $this->streamNames[$client][$streamId] ?? null;

        if ($cacheId === null || !isset($this->callbacks[$cacheId])) {
            return;
        }

        $this->priorityQueue->insert($cacheId, self::now() + $timeout * 1000);
    }

    public function suspend(Client $client, int $streamId): void
    {
        $cacheId = $this->makeId($client, $streamId);
        \assert(isset($this->callbacks[$cacheId], $this->streamNames[$client][$streamId]));

        $this->priorityQueue->remove($cacheId);
    }

    /**
     * Remove the given stream ID.
     */
    public function remove(Client $client, int $streamId): void
    {
        $cacheId = $this->makeId($client, $streamId);

        $this->priorityQueue->remove($cacheId);
        unset($this->callbacks[$cacheId], $this->streamNames[$client][$streamId]);
    }
}
