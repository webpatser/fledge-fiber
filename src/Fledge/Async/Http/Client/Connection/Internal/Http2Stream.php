<?php declare(strict_types=1);

namespace Fledge\Async\Http\Client\Connection\Internal;

use Fledge\Async\Cancellation;
use Fledge\Async\CompositeCancellation;
use Fledge\Async\DeferredCancellation;
use Fledge\Async\DeferredFuture;
use Fledge\Async\ForbidCloning;
use Fledge\Async\ForbidSerialization;
use Fledge\Async\Future;
use Fledge\Async\Http\Client\Connection\Stream;
use Fledge\Async\Http\Client\Request;
use Fledge\Async\Http\Client\Response;
use Fledge\Async\Queue;
use Fledge\Loop;

/**
 * Used in Http2ConnectionProcessor.
 *
 * @internal
 */
final class Http2Stream
{
    use ForbidSerialization;
    use ForbidCloning;

    public ?Response $response = null;

    public ?DeferredFuture $pendingResponse;

    public ?Future $preResponseResolution = null;

    public bool $responsePending = true;

    public ?Queue $body;

    public bool $bodyStarted = false;

    public ?DeferredFuture $trailers;

    /** @var int Bytes received on the stream. */
    public int $received = 0;

    public int $bufferSize = 0;

    public bool $ended = false;

    public string $requestBodyBuffer = '';

    public readonly DeferredFuture $requestHeaderCompletion;

    public readonly DeferredFuture $requestBodyCompletion;

    /** @var int Integer between 1 and 256 */
    public int $weight = 16;

    public int $dependency = 0;

    public ?int $expectedLength = null;

    public ?DeferredFuture $windowSizeIncrease = null;

    private readonly DeferredCancellation $deferredCancellation;

    public readonly Cancellation $cancellation;

    public function __construct(
        public readonly int $id,
        public readonly Request $request,
        public readonly Stream $stream,
        /** Cancellation given by the user; $cancellation is also cancelled when this stream ends. */
        public readonly Cancellation $requestCancellation,
        private ?string $transferWatcher,
        private ?string $inactivityWatcher,
        public int $serverWindow,
        public int $clientWindow,
    ) {
        $this->pendingResponse = new DeferredFuture();
        // Not always awaited: the request may fail before a response is received.
        $this->requestHeaderCompletion = new DeferredFuture();
        $this->requestHeaderCompletion->getFuture()->ignore();
        $this->requestBodyCompletion = new DeferredFuture();
        $this->requestBodyCompletion->getFuture()->ignore();
        $this->body = new Queue();

        $this->deferredCancellation = new DeferredCancellation();
        $this->cancellation = new CompositeCancellation($requestCancellation, $this->deferredCancellation->getCancellation());

        // Trailers future may never be exposed to the user if the request fails, so ignore.
        $this->trailers = new DeferredFuture();
        $this->trailers->getFuture()->ignore();
    }

    /** Stops everything that still works on the request. */
    public function cancel(): void
    {
        $this->deferredCancellation->cancel();
    }

    public function stopTimeouts(): void
    {
        if ($this->transferWatcher !== null) {
            Loop::cancel($this->transferWatcher);
            $this->transferWatcher = null;
        }

        if ($this->inactivityWatcher !== null) {
            Loop::cancel($this->inactivityWatcher);
            $this->inactivityWatcher = null;
        }
    }

    public function __destruct()
    {
        $this->stopTimeouts();
        $this->cancel();

        // Setting these to null due to PHP's random destruct order on shutdown to avoid errors from double completion.
        $this->pendingResponse = null;
        $this->body = null;
        $this->trailers = null;
    }

    public function disableInactivityWatcher(): void
    {
        if ($this->inactivityWatcher === null) {
            return;
        }

        Loop::disable($this->inactivityWatcher);
    }

    public function enableInactivityWatcher(): void
    {
        if ($this->inactivityWatcher === null) {
            return;
        }

        $watcher = $this->inactivityWatcher;

        Loop::disable($watcher);
        Loop::enable($watcher);
    }
}
