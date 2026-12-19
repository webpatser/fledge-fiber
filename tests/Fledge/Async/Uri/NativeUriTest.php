<?php

declare(strict_types=1);

use Fledge\Async\Uri\NativeUri;
use Fledge\Async\Uri\UriSyntaxError;
use Psr\Http\Message\UriInterface;

describe('parse', function (): void {
    it('implements PSR-7 and exposes the components', function (): void {
        $uri = NativeUri::new('https://user:pa%40ss@Example.COM:8443/a/b?x=1&y#frag');

        expect($uri)->toBeInstanceOf(UriInterface::class)
            ->and($uri->getScheme())->toBe('https')
            ->and($uri->getUserInfo())->toBe('user:pa%40ss')
            ->and($uri->getHost())->toBe('example.com')
            ->and($uri->getPort())->toBe(8443)
            ->and($uri->getAuthority())->toBe('user:pa%40ss@example.com:8443')
            ->and($uri->getPath())->toBe('/a/b')
            ->and($uri->getQuery())->toBe('x=1&y')
            ->and($uri->getFragment())->toBe('frag')
            ->and((string) $uri)->toBe('https://user:pa%40ss@example.com:8443/a/b?x=1&y#frag');
    });

    it('lower-cases scheme and host, decodes unreserved host escapes and keeps dot segments', function (): void {
        $uri = NativeUri::new('HTTP://Exa%6dple.COM/a/../b/./c');

        expect((string) $uri)->toBe('http://example.com/a/../b/./c');
    });

    it('drops the default port of known schemes', function (string $input, string $expected, ?int $port): void {
        $uri = NativeUri::new($input);

        expect((string) $uri)->toBe($expected)->and($uri->getPort())->toBe($port);
    })->with([
        ['http://h:80/', 'http://h/', null],
        ['https://h:443', 'https://h', null],
        ['ws://h:80/x', 'ws://h/x', null],
        ['wss://h:443/x', 'wss://h/x', null],
        ['redis://h:6379', 'redis://h', null],
        ['ws://h:443/x', 'ws://h:443/x', 443],
        ['http://h:8080', 'http://h:8080', 8080],
        ['http://h:0/', 'http://h:0/', 0],
        ['http://h:/p', 'http://h/p', null],
    ]);

    it('parses relative references and non-web schemes', function (string $input, string $host, string $path): void {
        $uri = NativeUri::new($input);

        expect((string) $uri)->toBe($input)
            ->and($uri->getHost())->toBe($host)
            ->and($uri->getPath())->toBe($path);
    })->with([
        ['', '', ''],
        ['/rel?x', '', '/rel'],
        ['//host/p', 'host', '/p'],
        ['tcp://1.2.3.4:5', '1.2.3.4', ''],
        ['unix:///tmp/s', '', '/tmp/s'],
        ['http://[::1]:81/', '[::1]', '/'],
    ]);

    it('drops an empty query or fragment', function (): void {
        expect((string) NativeUri::new('http://a?'))->toBe('http://a')
            ->and((string) NativeUri::new('http://a#'))->toBe('http://a');
    });
});

describe('normalisation', function (): void {
    it('maps an IDN host to punycode and percent-encodes unicode', function (): void {
        $uri = NativeUri::new('http://bébé.be/é?q=é#é');

        expect((string) $uri)->toBe('http://xn--bb-bjab.be/%C3%A9?q=%C3%A9#%C3%A9')
            ->and($uri->getHost())->toBe('xn--bb-bjab.be');
    });

    it('leaves unicode userinfo out of IDN mapping', function (): void {
        expect((string) NativeUri::new('http://j%C3%B6hn@bébé.be/'))->toBe('http://j%C3%B6hn@xn--bb-bjab.be/');
    });

    it('maps an IDN host after userinfo with a password and before a port', function (): void {
        $uri = NativeUri::new('http://user:pw@bébé.be:8080/');

        expect((string) $uri)->toBe('http://user:pw@xn--bb-bjab.be:8080/')
            ->and($uri->getHost())->toBe('xn--bb-bjab.be')
            ->and($uri->getPort())->toBe(8080)
            ->and(NativeUri::parseComponents('tcp://u:p@ünï.de:1080')['host'])->toBe('xn--n-nga1b.de');
    });

    it('rejects a fullwidth lookalike that would move the host boundary', function (): void {
        NativeUri::new('http://victim.com＠evil.com/');
    })->throws(UriSyntaxError::class);

    it('percent-encodes brackets, braces, pipes, spaces and lone percent signs', function (string $input, string $expected): void {
        expect((string) NativeUri::new($input))->toBe($expected);
    })->with([
        ['http://a/[x]', 'http://a/%5Bx%5D'],
        ['http://a?x{y}', 'http://a?x%7By%7D'],
        ['https://x.com/a|b^c`d', 'https://x.com/a%7Cb%5Ec%60d'],
        ['http://a/b c', 'http://a/b%20c'],
        ['http://a/%zz', 'http://a/%25zz'],
        ['http://a/%41', 'http://a/%41'],
    ]);

    it('keeps an IPv6 literal host', function (): void {
        expect((string) NativeUri::new('http://[FE80::1]:8080/'))->toBe('http://[fe80::1]:8080/');
    });

    it('encodes backslashes in the path and treats authority backslashes like browsers do', function (): void {
        expect((string) NativeUri::new('http://a/\\b'))->toBe('http://a/%5Cb')
            ->and((string) NativeUri::new('http:\\\\evil.com\\x'))->toBe('http://evil.com/x');
    });

    it('exposes the normaliser on its own', function (): void {
        expect(NativeUri::normalize('http://bébé.be/a b\\c'))->toBe('http://xn--bb-bjab.be/a%20b%5Cc')
            ->and(NativeUri::normalize(''))->toBe('');
    });
});

describe('invalid input', function (): void {
    it('throws UriSyntaxError, an InvalidArgumentException', function (string $input): void {
        expect(fn () => NativeUri::new($input))->toThrow(UriSyntaxError::class);
        expect(new UriSyntaxError())->toBeInstanceOf(InvalidArgumentException::class);
    })->with([
        'web scheme without host' => ['http:/a'],
        'web scheme with empty host' => ['http:///a'],
        'wss without host' => ['wss:/x'],
        'port out of range' => ['http://h:99999/'],
        'control character' => ["http://a/\n"],
        'space in host' => ['http://a b/'],
    ]);
});

describe('fromComponents', function (): void {
    it('builds request URIs like the server drivers do', function (): void {
        $uri = NativeUri::fromComponents([
            'scheme' => 'http',
            'host' => 'Ex.com',
            'port' => 80,
            'path' => '/a b',
            'query' => 'x=é',
        ]);

        expect((string) $uri)->toBe('http://ex.com/a%20b?x=%C3%A9')->and($uri->getPort())->toBeNull();
    });

    it('handles asterisk form, null components and rootless paths', function (): void {
        expect((string) NativeUri::fromComponents(['scheme' => 'http', 'host' => 'ex.com', 'port' => 8080]))
            ->toBe('http://ex.com:8080')
            ->and((string) NativeUri::fromComponents(['scheme' => 'https', 'host' => 'ex.com', 'port' => null, 'path' => '/x', 'query' => null]))
            ->toBe('https://ex.com/x')
            ->and((string) NativeUri::fromComponents(['scheme' => 'http', 'host' => 'a', 'path' => 'x']))
            ->toBe('http://a/x')
            ->and((string) NativeUri::fromComponents(['scheme' => 'http', 'host' => 'a', 'user' => 'u@x', 'pass' => 'p:w', 'path' => '/']))
            ->toBe('http://u%40x:p:w@a/');
    });

    it('rejects a host containing a URI delimiter or invalid characters', function (string $host): void {
        NativeUri::fromComponents(['scheme' => 'http', 'host' => $host, 'path' => '/']);
    })->throws(UriSyntaxError::class)->with(['a b', 'evil.com/x', 'a@b', 'a?b']);
});

describe('resolve', function (): void {
    it('resolves references per RFC 3986', function (string $reference, string $base, string $expected): void {
        expect((string) NativeUri::fromBaseUri($reference, $base))->toBe($expected)
            ->and((string) NativeUri::new($base)->resolve($reference))->toBe($expected);
    })->with([
        ['/x/../y?q', 'http://a/b/c', 'http://a/y?q'],
        ['../d', 'http://a/b/c/', 'http://a/b/d'],
        ['//o/p', 'https://a/', 'https://o/p'],
        ['', 'http://a/b?q', 'http://a/b?q'],
        ['?z', 'http://a/b?q', 'http://a/b?z'],
        ['http://other/x', 'http://a/', 'http://other/x'],
        ['é/ü', 'http://a/b/', 'http://a/b/%C3%A9/%C3%BC'],
    ]);

    it('accepts PSR-7 objects and a null base', function (): void {
        $base = NativeUri::new('https://example.com/dir/');

        expect((string) NativeUri::fromBaseUri(NativeUri::new('page?x'), $base))->toBe('https://example.com/dir/page?x')
            ->and((string) NativeUri::fromBaseUri('/only'))->toBe('/only');
    });

    it('requires an absolute base', function (): void {
        NativeUri::fromBaseUri('x', '/rel');
    })->throws(UriSyntaxError::class);

    it('round-trips to the native Uri', function (): void {
        $native = NativeUri::new('https://example.com:8443/a?b#c')->toNative();

        expect($native)->toBeInstanceOf(Uri\Rfc3986\Uri::class)
            ->and($native->toRawString())->toBe('https://example.com:8443/a?b#c');
    });
});

describe('withers', function (): void {
    it('returns modified copies and leaves the original intact', function (): void {
        $uri = NativeUri::new('http://a/');
        $changed = $uri->withHost('B.com')->withPort(80)->withScheme('HTTPS')->withPath('/p')->withQuery('x=1&y')->withFragment('f');

        expect((string) $uri)->toBe('http://a/')
            ->and((string) $changed)->toBe('https://b.com/p?x=1&y#f');
    });

    it('drops the default port when the scheme changes to match it', function (): void {
        expect(NativeUri::new('http://a:443/')->withScheme('https')->getPort())->toBeNull()
            ->and(NativeUri::new('http://a/')->withPort(8080)->getPort())->toBe(8080);
    });

    it('encodes userinfo, path, query and fragment like league/uri did', function (): void {
        $uri = NativeUri::new('http://a/');

        expect((string) $uri->withUserInfo('u@x', 'p:w'))->toBe('http://u%40x:p:w@a/')
            ->and((string) $uri->withUserInfo('u:x'))->toBe('http://u%3Ax@a/')
            ->and((string) $uri->withPath('rel'))->toBe('http://a/rel')
            ->and((string) $uri->withPath('/a?b#c'))->toBe('http://a/a%3Fb%23c')
            ->and((string) $uri->withQuery('x y#z'))->toBe('http://a/?x%20y%23z')
            ->and((string) $uri->withQuery(''))->toBe('http://a/')
            ->and((string) $uri->withFragment('x y'))->toBe('http://a/#x%20y')
            ->and((string) $uri->withHost('bébé.be'))->toBe('http://xn--bb-bjab.be/');
    });

    it('rejects invalid components', function (Closure $change): void {
        $change(NativeUri::new('http://a/'));
    })->throws(UriSyntaxError::class)->with([
        'port' => [fn (NativeUri $uri) => $uri->withPort(70000)],
        'host' => [fn (NativeUri $uri) => $uri->withHost('a b')],
        'scheme' => [fn (NativeUri $uri) => $uri->withScheme('1x')],
        'empty web host' => [fn (NativeUri $uri) => $uri->withHost('')],
    ]);
});

describe('parseComponents', function (): void {
    it('returns league UriString shaped arrays', function (): void {
        expect(NativeUri::parseComponents('tcp://[::1]:5'))->toBe([
            'scheme' => 'tcp',
            'user' => null,
            'pass' => null,
            'host' => '[::1]',
            'port' => 5,
            'path' => '',
            'query' => null,
            'fragment' => null,
        ])->and(NativeUri::parseComponents('socks5://u:p@Proxy.local:1080'))->toMatchArray([
            'scheme' => 'socks5',
            'user' => 'u',
            'pass' => 'p',
            'host' => 'Proxy.local',
            'port' => 1080,
        ])->and(NativeUri::parseComponents('')['scheme'])->toBeNull();
    });

    it('is lenient about web schemes without a host but rejects malformed input', function (): void {
        expect(NativeUri::parseComponents('http:///a')['host'])->toBe('')
            ->and(NativeUri::parseComponents('ws://ünï.de:8080/p')['host'])->toBe('xn--n-nga1b.de');

        expect(fn () => NativeUri::parseComponents("tcp://a b:1"))->toThrow(UriSyntaxError::class);
    });
});

describe('withHost', function (): void {
    it('rejects a port smuggled into the host', function (string $host): void {
        NativeUri::new('http://example.com/')->withHost($host);
    })->throws(UriSyntaxError::class)->with(['evil.com:8080', 'a:b']);

    it('keeps accepting an IPv6 literal', function (): void {
        expect(NativeUri::new('http://example.com/')->withHost('[::1]')->getHost())->toBe('[::1]');
    });
});
