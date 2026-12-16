<?php declare(strict_types=1);

namespace Fledge\Async\Http\Server\Driver\Internal;

use Fledge\Async\Http\Server\Driver\Client;
use function Fledge\Async\async;
use function Fledge\Async\weakClosure;

/** @internal */
final class StreamTimeoutTracker
{
    private readonly \Closure $onStreamTimeout;

    /** @var array<int, \Closure(int): void> */
    private array $callbacks = [];

    /** Monotonic time in nanoseconds at which the connection times out, if no stream is open. */
    private int $connectionDeadline;

    private bool $closed = false;

    /**
     * @param \Closure():void $onConnectionTimeout
     */
    public function __construct(
        private readonly Client $client,
        private readonly TimeoutQueue $timeoutQueue,
        private readonly int $connectionTimeout,
        private readonly int $streamTimeout,
        \Closure $onConnectionTimeout,
    ) {
        $this->onStreamTimeout = weakClosure(function (Client $client, int $streamId): void {
            \assert(isset($this->callbacks[$streamId]), "Callback missing for stream ID " . $streamId);

            $callback = $this->callbacks[$streamId];
            unset($this->callbacks[$streamId]);

            async($callback, $streamId)->ignore();
        });

        $this->connectionDeadline = \hrtime(true) + $this->connectionTimeout * 1_000_000_000;
        $timeoutQueue->insert($this->client, 0, $onConnectionTimeout, $this->connectionTimeout);
    }

    /**
     * Ends the connection timeout. The queue outlives the connection and would keep the driver in memory otherwise.
     */
    public function close(): void
    {
        $this->closed = true;
        $this->timeoutQueue->remove($this->client, 0);
    }

    /**
     * Keeps an idle connection open for at least the given number of seconds.
     */
    public function ping(int $timeout): void
    {
        if (!$this->callbacks) {
            $remaining = (int) \ceil(($this->connectionDeadline - \hrtime(true)) / 1_000_000_000);
            $this->timeoutQueue->update($this->client, 0, \max($remaining, $timeout));
        }
    }

    public function insert(int $streamId, \Closure $onTimeout): void
    {
        \assert($streamId > 0 && $streamId & 1);

        $this->timeoutQueue->insert($this->client, $streamId, $this->onStreamTimeout, $this->streamTimeout);
        $this->callbacks[$streamId] = $onTimeout;

        if (!$this->closed) {
            $this->timeoutQueue->suspend($this->client, 0);
        }
    }

    public function update(int $streamId): void
    {
        \assert($streamId > 0 && $streamId & 1);

        $this->timeoutQueue->update($this->client, $streamId, $this->streamTimeout);
    }

    public function suspend(int $streamId): void
    {
        \assert($streamId > 0 && $streamId & 1);

        $this->timeoutQueue->suspend($this->client, $streamId);
    }

    public function remove(int $streamId): void
    {
        \assert($streamId > 0 && $streamId & 1);

        $this->timeoutQueue->remove($this->client, $streamId);
        unset($this->callbacks[$streamId]);

        if (!$this->callbacks) {
            $this->connectionDeadline = \hrtime(true) + $this->connectionTimeout * 1_000_000_000;
            $this->timeoutQueue->update($this->client, 0, $this->connectionTimeout);
        }
    }
}
