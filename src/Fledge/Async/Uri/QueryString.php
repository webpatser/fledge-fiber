<?php

declare(strict_types=1);

namespace Fledge\Async\Uri;

/**
 * Query string pair parsing and building with league/uri QueryString semantics.
 *
 * Pairs are lists of [key, value]; a null value means the key has no "=" at all ("a"), an empty string means
 * an empty value ("a="). Keys are never expanded into nested arrays ("a[]" stays a literal key).
 */
final class QueryString
{
    private function __construct()
    {
    }

    /**
     * @return list<array{string, string|null}>
     */
    public static function parse(string $query, string $separator = '&', int $encType = \PHP_QUERY_RFC3986): array
    {
        if ($query === '') {
            return [];
        }

        if ($separator === '') {
            throw new UriSyntaxError('The query separator must not be empty');
        }

        $decode = $encType === \PHP_QUERY_RFC1738 ? \urldecode(...) : \rawurldecode(...);

        $pairs = [];
        foreach (\explode($separator, $query) as $pair) {
            [$key, $value] = \explode('=', $pair, 2) + [1 => null];
            $pairs[] = [$decode($key), $value === null ? null : $decode($value)];
        }

        return $pairs;
    }

    /**
     * Returns null for an empty pair list (league/uri parity), so callers write `build(...) ?? ''`.
     *
     * @param iterable<array{0: string|int, 1: string|int|float|bool|\Stringable|null}> $pairs
     */
    public static function build(iterable $pairs, string $separator = '&', int $encType = \PHP_QUERY_RFC3986): ?string
    {
        $encode = $encType === \PHP_QUERY_RFC1738
            ? static fn (string $value): string => \str_replace('%20', '+', \rawurlencode($value))
            : \rawurlencode(...);

        $parts = [];
        foreach ($pairs as $pair) {
            if (!\is_array($pair) || !\array_key_exists(0, $pair)) {
                throw new UriSyntaxError('A query pair must be a list of [key, value]');
            }

            $key = $encode(self::toString($pair[0]));
            $value = $pair[1] ?? null;

            $parts[] = $value === null ? $key : $key . '=' . $encode(self::toString($value));
        }

        return $parts === [] ? null : \implode($separator, $parts);
    }

    private static function toString(mixed $value): string
    {
        return match (true) {
            \is_string($value) => $value,
            \is_bool($value) => $value ? '1' : '0',
            \is_int($value), \is_float($value), $value instanceof \Stringable => (string) $value,
            default => throw new UriSyntaxError('Unsupported query value of type ' . \get_debug_type($value)),
        };
    }
}
