<?php declare(strict_types=1);

namespace Fledge\Async\Http\Http2;

/**
 * Implemented by processors that account for the padding of DATA frames, which counts toward the flow-control windows
 * (RFC 9113, section 6.9.1) although it is not part of the data.
 */
interface Http2PaddingProcessor extends Http2Processor
{
    /**
     * Invoked before {@see Http2Processor::handleData()} for a padded DATA frame.
     *
     * @param int $length Bytes of the frame payload that are not data: the pad length field and the padding itself.
     */
    public function handlePadding(int $streamId, int $length): void;
}
