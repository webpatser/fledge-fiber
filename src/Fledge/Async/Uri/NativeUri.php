<?php

declare(strict_types=1);

namespace Fledge\Async\Uri;

use Psr\Http\Message\UriInterface;
use Uri\Rfc3986\Uri as Rfc3986Uri;

/**
 * PSR-7 URI backed by PHP's native RFC 3986 parser (Uri\Rfc3986\Uri), replacing league/uri's Http and Uri.
 *
 * Parity with league/uri where callers rely on it: scheme and host are lower-cased, the host is IDN-mapped to
 * punycode, the default port of a known scheme is dropped, characters RFC 3986 does not allow in the path, query
 * or fragment are percent-encoded, raw backslashes become "%5C", the path keeps its dot segments, and an
 * http(s)/ws(s)/ftp URI without a host is rejected. Every failure throws UriSyntaxError.
 */
final class NativeUri implements UriInterface, \Stringable
{
    private const array DEFAULT_PORTS = [
        'ftp' => 21,
        'git' => 9418,
        'gopher' => 70,
        'http' => 80,
        'https' => 443,
        'imap' => 143,
        'imaps' => 993,
        'ldap' => 389,
        'ldaps' => 636,
        'nntp' => 119,
        'pop' => 110,
        'redis' => 6379,
        'sftp' => 22,
        'smtp' => 25,
        'ssh' => 22,
        'telnet' => 23,
        'ws' => 80,
        'wss' => 443,
    ];

    private const array WEB_SCHEMES = ['http', 'https', 'ws', 'wss', 'ftp'];

    private ?string $string = null;

    /**
     * @param string|null $host null means "no authority component".
     */
    private function __construct(
        private readonly string $scheme,
        private readonly string $userInfo,
        private readonly ?string $host,
        private readonly ?int $port,
        private readonly string $path,
        private readonly ?string $query,
        private readonly ?string $fragment,
    ) {
    }

    /**
     * Parse a URI reference (absolute or relative), the replacement for league's Http::new() and Uri::new().
     *
     * @throws UriSyntaxError
     */
    public static function new(\Stringable|string $uri = ''): self
    {
        $uri = (string) $uri;

        if ($uri === '') {
            return new self('', '', null, null, '', null, null);
        }

        return self::fromNative(self::parseNative(self::normalize(self::normalizeAuthorityBackslashes($uri)), $uri));
    }

    /**
     * Build a URI from league/uri style components (scheme, user, pass, host, port, path, query, fragment).
     *
     * The path and query may hold raw characters; they are percent-encoded like league's Http::fromComponents().
     *
     * @param array{scheme?: ?string, user?: ?string, pass?: ?string, host?: ?string, port?: ?int, path?: ?string, query?: ?string, fragment?: ?string} $components
     *
     * @throws UriSyntaxError
     */
    public static function fromComponents(array $components): self
    {
        $host = $components['host'] ?? null;
        if ($host !== null && \strpbrk($host, '/?#@\\') !== false) {
            throw new UriSyntaxError('The host "' . $host . '" contains a URI delimiter');
        }

        $uri = '';
        if (($components['scheme'] ?? '') !== '') {
            $uri .= $components['scheme'] . ':';
        }

        if ($host !== null) {
            $uri .= '//';
            if (($components['user'] ?? null) !== null) {
                $uri .= self::encodeComponent($components['user']);
                if (($components['pass'] ?? null) !== null) {
                    $uri .= ':' . self::encodeComponent($components['pass'], ':');
                }
                $uri .= '@';
            }
            $uri .= $host;
            if (($components['port'] ?? null) !== null) {
                $uri .= ':' . $components['port'];
            }
        }

        $path = \str_replace(['?', '#'], ['%3F', '%23'], $components['path'] ?? '');
        if ($host !== null && $path !== '' && $path[0] !== '/') {
            $path = '/' . $path;
        }
        $uri .= $path;

        if (($components['query'] ?? null) !== null) {
            $uri .= '?' . \str_replace('#', '%23', $components['query']);
        }

        if (($components['fragment'] ?? null) !== null) {
            $uri .= '#' . $components['fragment'];
        }

        return self::new($uri);
    }

    /**
     * Resolve $uri against $baseUri (RFC 3986 section 5.2), the replacement for league's Http::fromBaseUri().
     *
     * @throws UriSyntaxError When the base URI is not absolute or either URI is invalid.
     */
    public static function fromBaseUri(UriInterface|string $uri, UriInterface|string|null $baseUri = null): self
    {
        if ($baseUri === null) {
            return $uri instanceof self ? $uri : self::new($uri);
        }

        return ($baseUri instanceof self ? $baseUri : self::new($baseUri))->resolve($uri);
    }

    /**
     * Parse into league UriString::parse() shaped components; missing components are null.
     *
     * Lenient like UriString::parse(): no host check for web schemes, the scheme keeps its case and the host is
     * not lower-cased. Unicode is normalized first, so an IDN host comes back as punycode.
     *
     * @return array{scheme: ?string, user: ?string, pass: ?string, host: ?string, port: ?int, path: string, query: ?string, fragment: ?string}
     *
     * @throws UriSyntaxError
     */
    public static function parseComponents(string $uri): array
    {
        $native = $uri === '' ? null : self::parseNative(self::normalize($uri), $uri);

        return [
            'scheme' => $native?->getRawScheme(),
            'user' => $native?->getRawUsername(),
            'pass' => $native?->getRawPassword(),
            'host' => $native?->getRawHost(),
            'port' => $native?->getPort(),
            'path' => $native?->getRawPath() ?? '',
            'query' => $native?->getRawQuery(),
            'fragment' => $native?->getRawFragment(),
        ];
    }

    /**
     * Make a URI string acceptable to the strict RFC 3986 parser, as fledge-framework's Support\Uri does:
     * raw backslashes become "%5C", disallowed characters after the authority are percent-encoded, and an
     * internationalized host is mapped to punycode.
     *
     * @throws UriSyntaxError
     */
    public static function normalize(string $uri): string
    {
        if ($uri === '') {
            return $uri;
        }

        $uri = \str_replace('\\', '%5C', $uri);
        $uri = self::encodePathQueryAndFragment($uri);

        return self::encodeIdnHost($uri);
    }

    /**
     * Resolve a reference against this URI, which must be absolute.
     *
     * @throws UriSyntaxError
     */
    public function resolve(UriInterface|string $reference): self
    {
        if ($this->scheme === '') {
            throw new UriSyntaxError('The base URI must be absolute: ' . $this);
        }

        $reference = (string) $reference;

        try {
            $resolved = $this->toNative()->resolve(self::normalize(self::normalizeAuthorityBackslashes($reference)));
        } catch (\Uri\UriException $exception) {
            throw new UriSyntaxError('Unable to resolve "' . $reference . '": ' . $exception->getMessage(), 0, $exception);
        }

        return self::fromNative($resolved);
    }

    public function toNative(): Rfc3986Uri
    {
        return self::parseNative((string) $this, (string) $this);
    }

    public function getScheme(): string
    {
        return $this->scheme;
    }

    public function getAuthority(): string
    {
        if ($this->host === null) {
            return '';
        }

        return ($this->userInfo !== '' ? $this->userInfo . '@' : '')
            . $this->host
            . ($this->port !== null ? ':' . $this->port : '');
    }

    public function getUserInfo(): string
    {
        return $this->userInfo;
    }

    public function getHost(): string
    {
        return $this->host ?? '';
    }

    public function getPort(): ?int
    {
        return $this->port;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getQuery(): string
    {
        return $this->query ?? '';
    }

    public function getFragment(): string
    {
        return $this->fragment ?? '';
    }

    public function withScheme(string $scheme): static
    {
        if ($scheme !== '' && !\preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*$/D', $scheme)) {
            throw new UriSyntaxError('The scheme "' . $scheme . '" is invalid');
        }

        $scheme = \strtolower($scheme);

        return $this->with(scheme: $scheme, port: self::filterPort($scheme, $this->port));
    }

    public function withUserInfo(string $user, ?string $password = null): static
    {
        $userInfo = $user === '' ? '' : self::encodeComponent($user)
            . ($password !== null && $password !== '' ? ':' . self::encodeComponent($password, ':') : '');

        return $this->with(userInfo: $userInfo, host: $this->host ?? ($userInfo !== '' ? '' : null));
    }

    public function withHost(string $host): static
    {
        if ($host === '') {
            return $this->with(host: $this->userInfo === '' && $this->port === null ? null : '');
        }

        if (\strpbrk($host, '/?#@\\') !== false || ($host[0] !== '[' && \str_contains($host, ':'))) {
            throw new UriSyntaxError('The host "' . $host . '" contains a URI delimiter');
        }

        if (\preg_match('/[^\x00-\x7F]/', $host)) {
            $host = self::idnHostToAscii($host) ?? throw new UriSyntaxError('The host "' . $host . '" is invalid');
        }

        return $this->with(host: \strtolower($host));
    }

    public function withPort(?int $port): static
    {
        if ($port !== null && ($port < 0 || $port > 65535)) {
            throw new UriSyntaxError('The port ' . $port . ' is outside the TCP and UDP port range');
        }

        return $this->with(port: self::filterPort($this->scheme, $port), host: $this->host ?? ($port !== null ? '' : null));
    }

    public function withPath(string $path): static
    {
        return $this->with(path: self::encodeComponent($path, ':@/'));
    }

    public function withQuery(string $query): static
    {
        return $this->with(query: $query === '' ? null : self::encodeComponent($query, ':@/?'));
    }

    public function withFragment(string $fragment): static
    {
        return $this->with(fragment: $fragment === '' ? null : self::encodeComponent($fragment, ':@/?'));
    }

    public function __toString(): string
    {
        if ($this->string !== null) {
            return $this->string;
        }

        $uri = $this->scheme !== '' ? $this->scheme . ':' : '';
        $path = $this->path;

        if ($this->host !== null) {
            $uri .= '//' . $this->getAuthority();
            if ($path !== '' && $path[0] !== '/') {
                $path = '/' . $path;
            }
        } elseif (\str_starts_with($path, '//')) {
            $path = '/' . \ltrim($path, '/');
        }

        $uri .= $path;

        if ($this->query !== null) {
            $uri .= '?' . $this->query;
        }

        if ($this->fragment !== null) {
            $uri .= '#' . $this->fragment;
        }

        return $this->string = $uri;
    }

    /**
     * Return a copy with the given components replaced, validated by the native parser.
     *
     * @throws UriSyntaxError
     */
    private function with(
        ?string $scheme = null,
        ?string $userInfo = null,
        string|null|false $host = false,
        int|null|false $port = false,
        ?string $path = null,
        string|null|false $query = false,
        string|null|false $fragment = false,
    ): self {
        $uri = new self(
            $scheme ?? $this->scheme,
            $userInfo ?? $this->userInfo,
            $host === false ? $this->host : $host,
            $port === false ? $this->port : $port,
            $path ?? $this->path,
            $query === false ? $this->query : $query,
            $fragment === false ? $this->fragment : $fragment,
        );

        $string = (string) $uri;
        if ($string !== '' && Rfc3986Uri::parse($string) === null) {
            throw new UriSyntaxError('The resulting URI is invalid: ' . $string);
        }

        self::ensureWebUriHasHost($uri->scheme, $uri->host);

        return $uri;
    }

    /**
     * @throws UriSyntaxError
     */
    private static function parseNative(string $normalized, string $original): Rfc3986Uri
    {
        return Rfc3986Uri::parse($normalized) ?? throw new UriSyntaxError('The URI "' . $original . '" is invalid');
    }

    /**
     * @throws UriSyntaxError
     */
    private static function fromNative(Rfc3986Uri $native): self
    {
        $scheme = \strtolower($native->getRawScheme() ?? '');
        $host = $native->getRawHost() === null ? null : (string) $native->getHost();
        $port = $native->getPort();

        if ($port !== null && $port > 65535) {
            throw new UriSyntaxError('The port ' . $port . ' is outside the TCP and UDP port range');
        }

        self::ensureWebUriHasHost($scheme, $host);

        return new self(
            $scheme,
            $native->getRawUserInfo() ?? '',
            $host,
            self::filterPort($scheme, $port),
            $native->getRawPath(),
            self::nonEmpty($native->getRawQuery()),
            self::nonEmpty($native->getRawFragment()),
        );
    }

    /**
     * An empty query or fragment ("http://a?") is dropped, like league's Http did.
     */
    private static function nonEmpty(?string $component): ?string
    {
        return $component === '' ? null : $component;
    }

    private static function filterPort(string $scheme, ?int $port): ?int
    {
        return $port !== null && (self::DEFAULT_PORTS[$scheme] ?? null) === $port ? null : $port;
    }

    /**
     * Reject web URIs without a host, such as "https:///evil.com" and "https:/evil.com": browsers skip any
     * number of slashes after these schemes and read "evil.com" as the host.
     *
     * @throws UriSyntaxError
     */
    private static function ensureWebUriHasHost(string $scheme, ?string $host): void
    {
        if (($host ?? '') === '' && \in_array($scheme, self::WEB_SCHEMES, true)) {
            throw new UriSyntaxError('A URI with the "' . $scheme . '" scheme must have a host');
        }
    }

    /**
     * Convert backslashes delimiting the URI authority into forward slashes, as browsers do.
     */
    private static function normalizeAuthorityBackslashes(string $uri): string
    {
        if (!\str_contains($uri, '\\')) {
            return $uri;
        }

        return \preg_replace_callback(
            '/^((?:https?|wss?|ftp):)([\/\\\\]+)([^\/\\\\?#]*)(\\\\?)/i',
            static fn (array $matches): string => $matches[1]
                . (\str_contains($matches[2], '\\') ? '//' : $matches[2])
                . $matches[3]
                . ($matches[4] === '' ? '' : '/'),
            $uri,
            1,
        ) ?? $uri;
    }

    /**
     * Percent-encode the characters RFC 3986 does not allow after the authority; the scheme and authority are
     * left alone, so encoding can never move the host.
     *
     * @throws UriSyntaxError
     */
    private static function encodePathQueryAndFragment(string $uri): string
    {
        if (\substr_count($uri, '#') < 2
            && \preg_match('~[^A-Za-z0-9\-._\~!$&\'()*+,;=:@/?#%\x00-\x1F\x7F]|%(?![A-Fa-f0-9]{2})~', $uri) === 0
        ) {
            return $uri;
        }

        if (\preg_match('~^(?:[a-z][a-z0-9+.\-]*:)?(?://[^/?#]*)?~i', $uri, $matches) !== 1) {
            throw new UriSyntaxError('The URI "' . $uri . '" is malformed');
        }

        $parts = \explode('#', \substr($uri, \strlen($matches[0])), 2);

        return $matches[0]
            . self::encodeComponent($parts[0], ':@/?')
            . (isset($parts[1]) ? '#' . self::encodeComponent($parts[1], ':@/?') : '');
    }

    /**
     * Percent-encode what may not appear in a URI component. Unreserved characters, sub-delimiters, $allowed and
     * existing percent-encoded sequences are kept; control characters are left for the native parser to reject.
     *
     * @throws UriSyntaxError
     */
    private static function encodeComponent(#[\SensitiveParameter] string $value, string $allowed = ''): string
    {
        return \preg_replace_callback(
            '~[^A-Za-z0-9\-._\~!$&\'()*+,;=%\x00-\x1F\x7F' . \preg_quote($allowed, '~') . ']+|%(?![A-Fa-f0-9]{2})~',
            static fn (#[\SensitiveParameter] array $matches): string => \rawurlencode($matches[0]),
            $value,
        ) ?? throw new UriSyntaxError('The URI component could not be encoded');
    }

    /**
     * Convert an internationalized host to punycode, leaving any userinfo untouched.
     */
    private static function encodeIdnHost(string $uri): string
    {
        if (!\preg_match('~^([a-zA-Z][a-zA-Z0-9+.-]*://)([^/?#]+)(.*)$~su', $uri, $matches)) {
            return $uri;
        }

        [, $schemeAndSlashes, $authority, $rest] = $matches;

        // Split off userinfo so IDN mapping only runs on the real host label; folding userinfo through UTS-46 can
        // relocate the host boundary (a fullwidth "@" collapsing into a real "@").
        $boundary = \strrpos($authority, '@');
        $userInfo = $boundary === false ? '' : \substr($authority, 0, $boundary + 1);
        $host = $boundary === false ? $authority : \substr($authority, $boundary + 1);

        // Split off the port too, so "user:pass@host:port" and "host:port" map only the host.
        $port = '';
        if (\preg_match('/^(.*?)(:\d*)$/sD', $host, $hostAndPort) === 1) {
            [, $host, $port] = $hostAndPort;
        }

        if (!\preg_match('/[^\x00-\x7F]/', $host)) {
            return $uri;
        }

        // A host that cannot be mapped safely passes through, so the native parser rejects it.
        $asciiHost = self::idnHostToAscii($host);

        return $asciiHost === null ? $uri : $schemeAndSlashes . $userInfo . $asciiHost . $port . $rest;
    }

    /**
     * Map an internationalized host to ASCII, or null when unsafe: STD3 rules reject fullwidth lookalikes of URI
     * delimiters, any reported error is fatal, and the result must be a plain LDH host name.
     */
    private static function idnHostToAscii(string $host): ?string
    {
        if (!\function_exists('idn_to_ascii')) {
            return null;
        }

        $info = [];
        $asciiHost = \idn_to_ascii(
            $host,
            \IDNA_NONTRANSITIONAL_TO_ASCII | \IDNA_USE_STD3_RULES | \IDNA_CHECK_BIDI | \IDNA_CHECK_CONTEXTJ,
            \INTL_IDNA_VARIANT_UTS46,
            $info,
        );

        if ($asciiHost === false || ($info['errors'] ?? 0) !== 0) {
            return null;
        }

        return \preg_match('/^[A-Za-z0-9.-]+$/D', $asciiHost) === 1 ? $asciiHost : null;
    }
}
