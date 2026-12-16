<?php declare(strict_types=1);

namespace Fledge\Async\Http\Server\Driver\Internal;

use Fledge\Async\DeferredCancellation;
use Fledge\Async\Future;

/**
 * Used in Http2Driver.
 *
 * @internal
 */
final class Http2Stream
{
    public const OPEN = 0;
    public const RESERVED = 0b0001;
    public const REMOTE_CLOSED = 0b0010;
    public const LOCAL_CLOSED = 0b0100;

    /** @var int Bytes received on the stream. */
    public int $receivedByteCount = 0;

    /** @var int Bytes of padding received for which no window update has been sent yet. */
    public int $uncreditedPadding = 0;

    /** @var string Bytes of the request body that have not been handed to the body queue yet. */
    public string $bodyBuffer = '';

    /** @var bool Whether a fiber is handing the request body to the handler. */
    public bool $bodyPending = false;

    public ?Future $pendingResponse = null;

    public ?Future $pendingWrite = null;

    public ?int $expectedLength = null;

    public readonly DeferredCancellation $deferredCancellation;

    public function __construct(
        public int $bodySizeLimit,
        public int $serverWindow,
        public int $clientWindow,
        public int $state = self::OPEN,
    ) {
        $this->deferredCancellation = new DeferredCancellation();
    }

    /**
     * Whether the whole response has been written, including the end of the stream.
     */
    public function isResponded(): bool
    {
        return $this->state & self::LOCAL_CLOSED && $this->pendingWrite?->isComplete();
    }
}
