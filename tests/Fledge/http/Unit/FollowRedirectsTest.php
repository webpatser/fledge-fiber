<?php

use Fledge\Async\Cancellation;
use Fledge\Async\Http\Client\DelegateHttpClient;
use Fledge\Async\Http\Client\Interceptor\FollowRedirects;
use Fledge\Async\Http\Client\Request;
use Fledge\Async\Http\Client\Response;
use Fledge\Async\NullCancellation;
use Fledge\Async\Uri\NativeUri;

/**
 * A delegate that answers the first request with a redirect and records every request it receives.
 */
function redirectingDelegate(string $location): object
{
    return new class($location) implements DelegateHttpClient
    {
        /** @var list<Request> */
        public array $requests = [];

        public function __construct(private string $location) {}

        public function request(Request $request, Cancellation $cancellation): Response
        {
            $this->requests[] = clone $request;

            if (count($this->requests) === 1) {
                return new Response('1.1', 302, null, ['location' => $this->location], '', $request);
            }

            return new Response('1.1', 200, null, [], 'done', $request);
        }
    };
}

it('strips credentials when a redirect downgrades https to http on the same host', function () {
    $delegate = redirectingDelegate('http://example.com/next');

    $request = new Request('https://example.com/start');
    $request->setHeader('Authorization', 'Bearer secret');
    $request->setHeader('Cookie', 'session=abc');

    (new FollowRedirects(5))->request($request, new NullCancellation, $delegate);

    expect($delegate->requests)->toHaveCount(2)
        ->and($delegate->requests[1]->hasHeader('authorization'))->toBeFalse()
        ->and($delegate->requests[1]->hasHeader('cookie'))->toBeFalse();
});

it('drops the request body when a POST is redirected to another origin', function () {
    $delegate = redirectingDelegate('https://other.example/next');

    $request = new Request('https://example.com/start', 'POST', 'secret=payload');

    (new FollowRedirects(5))->request($request, new NullCancellation, $delegate);

    expect($delegate->requests)->toHaveCount(2)
        ->and($delegate->requests[1]->getMethod())->toBe('GET')
        ->and($delegate->requests[1]->getBody()->getContentLength())->toBe(0)
        ->and($delegate->requests[1]->getBody()->getContent()->read())->toBeNull();
});

it('keeps credentials on a same-origin redirect', function () {
    $delegate = redirectingDelegate('/next');

    $request = new Request('https://example.com/start');
    $request->setHeader('Authorization', 'Bearer secret');

    (new FollowRedirects(5))->request($request, new NullCancellation, $delegate);

    expect($delegate->requests)->toHaveCount(2)
        ->and($delegate->requests[1]->getHeader('authorization'))->toBe('Bearer secret');
});

it('resolves redirect locations against the request uri per RFC 3986', function (string $location, string $expected) {
    $base = NativeUri::new('http://example.com/a/b/c?q=1#frag');

    expect((string) FollowRedirects::resolve($base, NativeUri::new($location)))->toBe($expected);
})->with([
    'relative path' => ['d', 'http://example.com/a/b/d'],
    'dot segments' => ['../../x/./y', 'http://example.com/x/y'],
    'absolute path' => ['/z?k=v', 'http://example.com/z?k=v'],
    'query only' => ['?n=2', 'http://example.com/a/b/c?n=2'],
    'network path' => ['//other.test/p', 'http://other.test/p'],
    'absolute uri' => ['https://other.test/a/../b', 'https://other.test/b'],
    'idn host' => ['https://bücher.de/', 'https://xn--bcher-kva.de/'],
]);

it('returns the base uri for an empty location', function () {
    $base = NativeUri::new('http://example.com/a');

    expect(FollowRedirects::resolve($base, NativeUri::new('')))->toBe($base);
});
