<?php declare(strict_types=1);

namespace Fledge\Async\Http;

use Fledge\Async\Http\Internal\HPackNative;
use Fledge\Async\Http\Internal\HPackNghttp2;

/**
 * @psalm-type HeaderArray = list<array{string, string}>
 */
final class HPack
{
    /** Accounting overhead per field, RFC 9113 section 6.5.2. */
    private const FIELD_OVERHEAD = 32;

    private const MIN_FIELD_LIMIT = 128;

    /**
     * Maximum number of fields in a header block. Every decoded field costs far more memory than the single byte it
     * can take on the wire, which the byte limit alone does not account for.
     *
     * @internal
     */
    public static function getFieldLimit(int $maxSize): int
    {
        return \max(self::MIN_FIELD_LIMIT, \intdiv($maxSize, self::FIELD_OVERHEAD));
    }

    /** @var HPackNative|HPackNghttp2 */
    private $implementation;

    public function __construct(int $tableSizeLimit = 4096)
    {
        if (HPackNghttp2::isSupported()) {
            $this->implementation = new HPackNghttp2($tableSizeLimit);
        } else {
            $this->implementation = new HPackNative($tableSizeLimit);
        }
    }

    /**
     * @param string $input Input to decode.
     * @param int    $maxSize Maximum length of all decoded names and values. Also limits the number of fields, to
     *     one per 32 bytes of this size with a minimum of 128.
     *
     * @return array|null Decoded headers, or null if decoding fails or a limit is exceeded.
     */
    public function decode(string $input, int $maxSize): ?array
    {
        return $this->implementation->decode($input, $maxSize);
    }

    /**
     * @param HeaderArray $headers Headers to encode.
     *
     * @return string Encoded headers.
     *
     * @throws HPackException If encoding fails.
     */
    public function encode(array $headers): string
    {
        return $this->implementation->encode($headers);
    }

    /**
     * Applies the SETTINGS_HEADER_TABLE_SIZE value received from the peer to the encoder. The table never grows above
     * 4096 bytes, whatever the peer allows.
     *
     * @throws HPackException If resizing fails.
     */
    public function resizeEncoderTable(int $size): void
    {
        $this->implementation->resizeEncoderTable($size);
    }
}
