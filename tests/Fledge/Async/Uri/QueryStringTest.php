<?php

declare(strict_types=1);

use Fledge\Async\Uri\QueryString;
use Fledge\Async\Uri\UriSyntaxError;

describe('parse', function (): void {
    it('keeps null (no "=") apart from an empty value', function (): void {
        expect(QueryString::parse('a&b=&c=3'))->toBe([['a', null], ['b', ''], ['c', '3']])
            ->and(QueryString::parse('=x&&y'))->toBe([['', 'x'], ['', null], ['y', null]])
            ->and(QueryString::parse('a=1&'))->toBe([['a', '1'], ['', null]]);
    });

    it('decodes "+" as a space only for RFC 1738', function (): void {
        expect(QueryString::parse('a+b=c+d&e%20f=g%2Bh', '&', \PHP_QUERY_RFC1738))->toBe([['a b', 'c d'], ['e f', 'g+h']])
            ->and(QueryString::parse('a+b=c+d&e%20f=g%2Bh', '&', \PHP_QUERY_RFC3986))->toBe([['a+b', 'c+d'], ['e f', 'g+h']]);
    });

    it('keeps array-style keys literal, splits on the first "=" and leaves bad escapes alone', function (): void {
        expect(QueryString::parse('a[]=1&a%5B%5D=2'))->toBe([['a[]', '1'], ['a[]', '2']])
            ->and(QueryString::parse('a=b=c&x=%26%3D'))->toBe([['a', 'b=c'], ['x', '&=']])
            ->and(QueryString::parse('a=%zz&b=%'))->toBe([['a', '%zz'], ['b', '%']]);
    });

    it('returns no pairs for an empty query and honours a custom separator', function (): void {
        expect(QueryString::parse(''))->toBe([])
            ->and(QueryString::parse('a=1;b=2', ';'))->toBe([['a', '1'], ['b', '2']]);
    });

    it('rejects an empty separator', function (): void {
        QueryString::parse('a=1', '');
    })->throws(UriSyntaxError::class);
});

describe('build', function (): void {
    $pairs = [['a b', 'c+d'], ['e', null], ['f', ''], ['é', 'x/y?z'], ['k', "~*'()!"]];

    it('builds RFC 1738 with "+" for spaces', function () use ($pairs): void {
        expect(QueryString::build($pairs, '&', \PHP_QUERY_RFC1738))
            ->toBe('a+b=c%2Bd&e&f=&%C3%A9=x%2Fy%3Fz&k=~%2A%27%28%29%21');
    });

    it('builds RFC 3986 with "%20" for spaces', function () use ($pairs): void {
        expect(QueryString::build($pairs, '&', \PHP_QUERY_RFC3986))
            ->toBe('a%20b=c%2Bd&e&f=&%C3%A9=x%2Fy%3Fz&k=~%2A%27%28%29%21');
    });

    it('casts scalars and Stringable values, re-encodes "%" and returns null when empty', function (): void {
        $stringable = new class () implements Stringable {
            public function __toString(): string
            {
                return 's';
            }
        };

        expect(QueryString::build([['t', true], ['b', false], ['n', 1.5], [3, 'x'], ['s', $stringable], ['p', '%41']]))
            ->toBe('t=1&b=0&n=1.5&3=x&s=s&p=%2541')
            ->and(QueryString::build([]))->toBeNull();
    });

    it('round-trips through parse', function () use ($pairs): void {
        foreach ([\PHP_QUERY_RFC1738, \PHP_QUERY_RFC3986] as $encType) {
            expect(QueryString::parse(QueryString::build($pairs, '&', $encType), '&', $encType))->toBe($pairs);
        }
    });

    it('rejects unsupported values and malformed pairs', function (array $pairs): void {
        QueryString::build($pairs);
    })->throws(UriSyntaxError::class)->with([
        'object' => [[['a', new ArrayObject()]]],
        'array value' => [[['a', ['x']]]],
        'not a pair' => [['a']],
    ]);
});
