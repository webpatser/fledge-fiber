<?php

declare(strict_types=1);

use Fledge\Async\Http\Internal\HPackNative;
use Fledge\Async\Http\Internal\HPackNghttp2;

const HPACK_NATIVE_HEADERS = [[':method', 'GET'], ['accept-encoding', 'gzip'], ['x-a', 'b']];

/**
 * Decodes header blocks with one nghttp2 decoder whose own table size was lowered to 0, so it requires a size update.
 *
 * @param  list<string>  $blocks
 * @return list<list<array{string, string}>|int> The headers, or the nghttp2 error code, per block.
 */
function hpackStrictDecode(array $blocks): array
{
    $header = file_get_contents(dirname((new ReflectionClass(HPackNghttp2::class))->getFileName()).'/fledge-hpack.h')
        ."\nint nghttp2_hd_inflate_change_table_size(nghttp2_hd_inflater *inflater, size_t size);";

    $ffi = null;
    foreach (['libnghttp2.so.14', 'libnghttp2.so', 'libnghttp2.dylib', '/opt/homebrew/lib/libnghttp2.dylib'] as $file) {
        try {
            $ffi = FFI::cdef($header, $file);
            break;
        } catch (FFI\Exception) {
        }
    }

    $inflater = $ffi->new('nghttp2_hd_inflater*');
    $ffi->nghttp2_hd_inflate_new(FFI::addr($inflater));
    $ffi->nghttp2_hd_inflate_change_table_size($inflater, 0);

    $pair = $ffi->new('nghttp2_nv');
    $flags = $ffi->new('int');
    $results = [];

    try {
        foreach ($blocks as $block) {
            $length = strlen($block);
            $buffer = $ffi->new("uint8_t[$length]");
            FFI::memcpy($buffer, $block, $length);
            $offset = 0;
            $headers = [];

            do {
                $read = $ffi->nghttp2_hd_inflate_hd2(
                    $inflater,
                    FFI::addr($pair),
                    FFI::addr($flags),
                    $ffi->cast('uint8_t*', $buffer) + $offset,
                    $length - $offset,
                    1,
                );

                if ($read < 0) {
                    $results[] = $read;

                    continue 2;
                }

                $offset += $read;

                if ($flags->cdata & 0x02) { // NGHTTP2_HD_INFLATE_EMIT
                    $headers[] = [
                        FFI::string($pair->name, $pair->namelen),
                        FFI::string($pair->value, $pair->valuelen),
                    ];
                }
            } while (! ($flags->cdata & 0x01)); // NGHTTP2_HD_INFLATE_FINAL

            $ffi->nghttp2_hd_inflate_end_headers($inflater);
            $results[] = $headers;
        }
    } finally {
        $ffi->nghttp2_hd_inflate_del($inflater);
    }

    return $results;
}

it('satisfies a strict decoder after the table size was lowered', function (int $size) {
    $encoder = new HPackNative;
    $encoder->resizeEncoderTable($size);
    $blocks = [$encoder->encode(HPACK_NATIVE_HEADERS), $encoder->encode(HPACK_NATIVE_HEADERS)];

    expect(hpackStrictDecode($blocks))->toBe([HPACK_NATIVE_HEADERS, HPACK_NATIVE_HEADERS]);
})->with([0, 2048])->skip(fn () => ! HPackNghttp2::isSupported(), 'FFI or libnghttp2 is not available');

it('stays decodable by the native decoder after the table size was lowered', function () {
    $encoder = new HPackNative;
    $decoder = new HPackNative;
    $encoder->resizeEncoderTable(0);

    for ($block = 0; $block < 2; $block++) {
        expect($decoder->decode($encoder->encode(HPACK_NATIVE_HEADERS), 4096))->toBe(HPACK_NATIVE_HEADERS);
    }
});

it('signals a lowered table size once, on the first block', function () {
    $plain = (new HPackNative)->encode(HPACK_NATIVE_HEADERS);
    $encoder = new HPackNative;

    // Lowered and raised again before a block is sent: the reduction must still be signalled.
    $encoder->resizeEncoderTable(100);
    $encoder->resizeEncoderTable(4096);

    expect($encoder->encode(HPACK_NATIVE_HEADERS))->toBe("\x20".$plain)
        ->and($encoder->encode(HPACK_NATIVE_HEADERS))->toBe($plain);

    // The table is already at 0, so later changes need no update.
    $encoder->resizeEncoderTable(4096);
    $encoder->resizeEncoderTable(0);

    expect($encoder->encode(HPACK_NATIVE_HEADERS))->toBe($plain);
});

it('sends no size update without a reduction', function () {
    $encoder = new HPackNative;
    $plain = $encoder->encode(HPACK_NATIVE_HEADERS);

    $encoder->resizeEncoderTable(4096);
    $encoder->resizeEncoderTable(65536);

    expect($plain[0])->not->toBe("\x20")
        ->and($encoder->encode(HPACK_NATIVE_HEADERS))->toBe($plain);
});

it('encodes every static table name so both decoders read it', function (string $name) {
    $headers = [[$name, 'not-a-static-value'], ['x-after', 'b']];
    $encoded = (new HPackNative)->encode($headers);

    expect((new HPackNative)->decode($encoded, 4096))->toBe($headers)
        ->and((new HPackNghttp2)->decode($encoded, 4096))->toBe($headers);
})->with(array_values(array_unique(array_column(HPackNative::TABLE, 0))))
    ->skip(fn () => ! HPackNghttp2::isSupported(), 'FFI or libnghttp2 is not available');

it('encodes string lengths around the 7-bit prefix boundary', function (int $length, int $compressionThreshold) {
    // "&" has an 8-bit Huffman code, so the encoded length is the same with and without compression.
    $string = str_repeat('&', $length);
    $headers = [[$string, $string], ['x-after', 'b']];
    $encoded = (new HPackNative)->encode($headers, $compressionThreshold);

    expect((new HPackNative)->decode($encoded, 4096))->toBe($headers)
        ->and((new HPackNghttp2)->decode($encoded, 4096))->toBe($headers);
})->with([126, 127, 128, 254, 255, 256])->with(['plain' => 4096, 'huffman' => 1])
    ->skip(fn () => ! HPackNghttp2::isSupported(), 'FFI or libnghttp2 is not available');

it('decodes integers around every prefix boundary like nghttp2', function (string $block, array $expected) {
    // 70 entries named "00" to "69"; index 62 is the newest one, "69".
    $fill = '';
    for ($i = 0; $i < 70; $i++) {
        $fill .= "\x40\x02".sprintf('%02d', $i)."\x01v";
    }

    foreach ([new HPackNative, new HPackNghttp2] as $decoder) {
        expect($decoder->decode($fill, 4096))->toHaveCount(70)
            ->and($decoder->decode($block, 4096))->toBe($expected);
    }
})->with([
    '4-bit 14' => ["\x0e\x01z", [[':status', 'z']]],
    '4-bit 15' => ["\x0f\x00\x01z", [['accept-charset', 'z']]],
    '4-bit 16' => ["\x0f\x01\x01z", [['accept-encoding', 'z']]],
    '4-bit 15 never indexed' => ["\x1f\x00\x01z", [['accept-charset', 'z']]],
    '5-bit 30' => ["\x3e\x82", [[':method', 'GET']]],
    '5-bit 31' => ["\x3f\x00\x82", [[':method', 'GET']]],
    '5-bit 35, the size of one entry' => ["\x3f\x04\xbe", [['69', 'v']]],
    '6-bit 61' => ["\x7d\x01z", [['www-authenticate', 'z']]],
    '6-bit 62' => ["\x7e\x01z", [['69', 'z']]],
    '6-bit 63' => ["\x7f\x00\x01z", [['68', 'z']]],
    '6-bit 64' => ["\x7f\x01\x01z", [['67', 'z']]],
    '7-bit 61' => ["\xbd", [['www-authenticate', '']]],
    '7-bit 62' => ["\xbe", [['69', 'v']]],
    '7-bit 126' => ["\xfe", [['05', 'v']]],
    '7-bit 127' => ["\xff\x00", [['04', 'v']]],
    '7-bit 128' => ["\xff\x01", [['03', 'v']]],
])->skip(fn () => ! HPackNghttp2::isSupported(), 'FFI or libnghttp2 is not available');

it('rejects truncated input like nghttp2', function (string $block) {
    expect((new HPackNative)->decode($block, 4096))->toBeNull()
        ->and((new HPackNghttp2)->decode($block, 4096))->toBeNull();
})->with([
    'size update prefix' => ["\x3f"],
    'size update continuation' => ["\x3f\x80"],
    'size update second continuation' => ["\x3f\xe1\x80"],
    'indexed prefix' => ["\xff"],
    'indexed continuation' => ["\xff\x80"],
    'indexing name prefix' => ["\x7f"],
    'indexing name continuation' => ["\x7f\x80"],
    'literal name prefix' => ["\x0f"],
    'literal name continuation' => ["\x0f\x80"],
    'missing name' => ["\x00"],
    'name length prefix' => ["\x00\x7f"],
    'name length continuation' => ["\x00\x7f\x80"],
    'huffman name length continuation' => ["\x00\xff\x80"],
    'name body' => ["\x00\x03ab"],
    'missing value after name' => ["\x00\x01a"],
    'missing value after index' => ["\x01"],
    'value length prefix' => ["\x01\x7f"],
    'value length continuation' => ["\x01\x7f\x80"],
    'huffman value length continuation' => ["\x01\xff\x80"],
    'value body' => ["\x01\x03ab"],
])->skip(fn () => ! HPackNghttp2::isSupported(), 'FFI or libnghttp2 is not available');

it('accepts at most five continuation bytes per integer, like nghttp2', function (string $prefix, string $rest) {
    $fill = '';
    for ($i = 0; $i < 70; $i++) {
        $fill .= "\x40\x02".sprintf('%02d', $i)."\x01v";
    }

    foreach ([HPackNative::class, HPackNghttp2::class] as $class) {
        // Zero-padded integers: the value is the same, only the number of continuation bytes differs.
        foreach ([5 => true, 6 => false, 12 => false] as $bytes => $accepted) {
            $decoder = new $class;
            $decoder->decode($fill, 4096);
            $block = $prefix.str_repeat("\x80", $bytes - 1)."\x00".$rest;

            expect($decoder->decode($block, 4096) !== null)->toBe($accepted, "$class with $bytes bytes");
        }
    }
})->with([
    'size update' => ["\x3f", "\x82"],
    'indexed' => ["\xff", ''],
    'indexing name' => ["\x7f", "\x01z"],
    'literal name' => ["\x0f", "\x01z"],
    'name length' => ["\x00\x7f", str_repeat('a', 127)."\x01z"],
    'value length' => ["\x01\x7f", str_repeat('a', 127)],
])->skip(fn () => ! HPackNghttp2::isSupported(), 'FFI or libnghttp2 is not available');

it('rejects integers too large for 32 bits like nghttp2', function (string $prefix) {
    $block = $prefix."\xff\xff\xff\xff\x7f\x82";

    expect((new HPackNative)->decode($block, 4096))->toBeNull()
        ->and((new HPackNghttp2)->decode($block, 4096))->toBeNull();
})->with(["\x3f", "\xff", "\x7f", "\x0f", "\x00\x7f", "\x01\x7f"])
    ->skip(fn () => ! HPackNghttp2::isSupported(), 'FFI or libnghttp2 is not available');

it('limits the number of decoded fields', function (string $class, int $maxSize, int $limit) {
    // One field "a" with an empty value, then one-byte references to it: far below the byte limit.
    $block = fn (int $fields): string => "\x40\x01a\x00".str_repeat("\xbe", $fields - 1);

    expect((new $class)->decode($block($limit), $maxSize))->toHaveCount($limit)
        ->and((new $class)->decode($block($limit + 1), $maxSize))->toBeNull();
})->with([HPackNative::class, HPackNghttp2::class])->with([
    'floor' => [1024, 128],
    'server default' => [32768, 1024],
    'client connection' => [262144, 8192],
])->skip(fn () => ! HPackNghttp2::isSupported(), 'FFI or libnghttp2 is not available');

it('keeps memory bounded while rejecting a block with too many fields', function (string $class) {
    $decoder = new $class;
    $block = "\x40\x01a\x00".str_repeat("\xbe", 262140);

    memory_reset_peak_usage();
    $before = memory_get_usage();
    $result = $decoder->decode($block, 262144);

    expect(memory_get_peak_usage() - $before)->toBeLessThan(4_000_000)
        ->and($result)->toBeNull();
})->with([HPackNative::class, HPackNghttp2::class])
    ->skip(fn () => ! HPackNghttp2::isSupported(), 'FFI or libnghttp2 is not available');

it('handles table size updates by position like nghttp2', function (string $block, ?array $expected) {
    expect((new HPackNative)->decode($block, 4096))->toBe($expected)
        ->and((new HPackNghttp2)->decode($block, 4096))->toBe($expected);
})->with([
    'after a field' => ["\x82\x20\x82", null],
    'last, after a field' => ["\x82\x20", null],
    'long form after a field' => ["\x82\x3f\xe1\x1f\x82", null],
    'only an update' => ["\x20", []],
    'only a long update' => ["\x3f\xe1\x1f", []],
    'only two updates' => ["\x20\x3f\xe1\x1f", []],
    'two updates before a field' => ["\x20\x3f\xe1\x1f\x82", [[':method', 'GET']]],
])->skip(fn () => ! HPackNghttp2::isSupported(), 'FFI or libnghttp2 is not available');
