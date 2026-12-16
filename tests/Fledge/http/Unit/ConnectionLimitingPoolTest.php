<?php

use Fledge\Async\Cancellation;
use Fledge\Async\CancelledException;
use Fledge\Async\DeferredCancellation;
use Fledge\Async\Http\Client\Connection\Connection;
use Fledge\Async\Http\Client\Connection\ConnectionFactory;
use Fledge\Async\Http\Client\Connection\ConnectionLimitingPool;
use Fledge\Async\Http\Client\Connection\ConnectionPool;
use Fledge\Async\Http\Client\Connection\Http1Connection;
use Fledge\Async\Http\Client\Connection\Http2Connection;
use Fledge\Async\Http\Client\Connection\UnlimitedConnectionPool;
use Fledge\Async\Http\Client\HttpClientBuilder;
use Fledge\Async\Http\Client\Request;
use Fledge\Async\Http\Client\SocketException;
use Fledge\Async\Http\Client\TimeoutException;
use Fledge\Async\Http\HPack;
use Fledge\Async\Http\Http2\Http2Parser;
use Fledge\Async\NullCancellation;
use Fledge\Async\TimeoutCancellation;
use Fledge\Fiber\Http\FledgeHandler;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Fledge\Loop;

use function Fledge\Async\async;
use function Fledge\Async\delay;
use function Fledge\Async\Http\Client\events;
use function Fledge\Async\Stream\createSocketPair;

/**
 * Connection factory over socket pairs with a tiny HTTP/1.1 server on the far
 * end. The server answers every request with "ok" after an optional delay and
 * stops when the client side closes. It counts how many client connections
 * are open at once, so a test can prove the pool limit is never exceeded.
 */
function poolTestFactory(float $responseDelay = 0.0): ConnectionFactory
{
    return new class($responseDelay) implements ConnectionFactory
    {
        public int $created = 0;

        public int $open = 0;

        public int $maxOpen = 0;

        public int $served = 0;

        /** @var list<\Fledge\Async\Stream\Socket> */
        public array $servers = [];

        public function __construct(private readonly float $responseDelay) {}

        public function create(Request $request, Cancellation $cancellation): Connection
        {
            [$server, $client] = createSocketPair();

            $this->created++;
            $this->open++;
            $this->maxOpen = max($this->maxOpen, $this->open);
            $this->servers[] = $server;

            async(function () use ($server): void {
                $buffer = '';

                try {
                    while (null !== $chunk = $server->read()) {
                        $buffer .= $chunk;

                        while (($end = strpos($buffer, "\r\n\r\n")) !== false) {
                            $buffer = substr($buffer, $end + 4);

                            if ($this->responseDelay > 0) {
                                delay($this->responseDelay);
                            }

                            $server->write("HTTP/1.1 200 OK\r\nConnection: keep-alive\r\nContent-Length: 2\r\n\r\nok");
                            $this->served++;
                        }
                    }
                } catch (\Throwable) {
                    // The client went away mid-response.
                } finally {
                    $server->close();
                }
            })->ignore();

            $connection = new Http1Connection($client, 0.0, null, 5.0);

            // Count from the client side: registered before the pool's own onClose
            // callback, so it runs before the pool frees the slot.
            $connection->onClose(function (): void {
                $this->open--;
            });

            return $connection;
        }

        public function closeAll(): void
        {
            foreach ($this->servers as $server) {
                $server->close();
            }
        }
    };
}

function poolTestRequest(): Request
{
    $request = new Request('http://localhost/');
    events()->requestStart($request);

    return $request;
}

function poolTestWaiting(ConnectionLimitingPool $pool): array
{
    return (new ReflectionProperty($pool, 'waiting'))->getValue($pool);
}

it('stops waiting for a connection slot when the request is cancelled', function () {
    $factory = poolTestFactory();
    $pool = ConnectionLimitingPool::byAuthority(1, $factory);

    $streamA = $pool->getStream(poolTestRequest(), new NullCancellation);

    $cancelB = new DeferredCancellation;
    $requestB = poolTestRequest();
    $futureB = async(fn () => $pool->getStream($requestB, $cancelB->getCancellation()));

    delay(0.01);
    expect($futureB->isComplete())->toBeFalse();

    $cancelB->cancel();
    delay(0.01);

    expect($futureB->isComplete())->toBeTrue()
        ->and(fn () => $futureB->await())->toThrow(CancelledException::class)
        ->and(poolTestWaiting($pool))->toBe([]);

    // The slot is still usable: releasing A lets a new request reuse the one connection.
    unset($streamA);
    delay(0.01);

    $streamC = $pool->getStream(poolTestRequest(), new NullCancellation);

    expect($streamC)->not->toBeNull()
        ->and($factory->created)->toBe(1);

    unset($streamC);
    $factory->closeAll();
});

it('hands a released connection to the next waiter when the first waiter was cancelled', function () {
    $factory = poolTestFactory();
    $pool = ConnectionLimitingPool::byAuthority(1, $factory);

    $streamA = $pool->getStream(poolTestRequest(), new NullCancellation);

    $cancelB = new DeferredCancellation;
    $requestB = poolTestRequest();
    $futureB = async(fn () => $pool->getStream($requestB, $cancelB->getCancellation()));

    $requestC = poolTestRequest();
    $futureC = async(fn () => $pool->getStream($requestC, new NullCancellation));

    delay(0.01);

    // Cancel B, then release A before B's fiber has resumed to leave the queue.
    $cancelB->cancel();
    Loop::queue(function () use (&$streamA): void {
        $streamA = null;
    });

    delay(0.05);

    expect(fn () => $futureB->await())->toThrow(CancelledException::class)
        ->and($futureC->isComplete())->toBeTrue()
        ->and($futureC->await())->not->toBeNull()
        ->and($factory->created)->toBe(1)
        ->and(poolTestWaiting($pool))->toBe([]);

    $factory->closeAll();
});

it('never opens more connections than the limit and loses no queued request', function () {
    $factory = poolTestFactory(0.02);
    $pool = ConnectionLimitingPool::byAuthority(2, $factory);

    $client = (new HttpClientBuilder)
        ->retry(0)
        ->usingPool($pool)
        ->build();

    $cancellations = [];
    $futures = [];

    foreach (range(1, 6) as $i) {
        $cancellations[$i] = new DeferredCancellation;
        $futures[$i] = async(fn () => $client->request(new Request('http://localhost/'), $cancellations[$i]->getCancellation())
            ->getBody()
            ->buffer());
    }

    // Requests 4 and 5 are queued behind the two busy connections; cancel them there.
    delay(0.005);
    $cancellations[4]->cancel();
    $cancellations[5]->cancel();

    $results = [];

    foreach ($futures as $i => $future) {
        try {
            $results[$i] = $future->await(new TimeoutCancellation(5));
        } catch (CancelledException) {
            $results[$i] = 'cancelled';
        }
    }

    expect($results)->toBe([1 => 'ok', 2 => 'ok', 3 => 'ok', 4 => 'cancelled', 5 => 'cancelled', 6 => 'ok'])
        ->and($factory->maxOpen)->toBeLessThanOrEqual(2)
        ->and($factory->created)->toBeLessThanOrEqual(2)
        ->and(poolTestWaiting($pool))->toBe([]);

    $factory->closeAll();
});

it('counts the wait for a pool slot against the Guzzle timeout', function () {
    $factory = poolTestFactory(0.5);
    $pool = ConnectionLimitingPool::byAuthority(1, $factory);

    $handler = new FledgeHandler(
        (new HttpClientBuilder)->retry(0)->usingPool($pool)->build()
    );

    $promiseA = $handler(new Psr7Request('GET', 'http://localhost/a'), []);
    $promiseB = $handler(new Psr7Request('GET', 'http://localhost/b'), ['timeout' => 0.1]);

    // A's body is only read once A is waited on, so A keeps the slot until then.
    // A request that ignores its timeout while queued would wait forever: fail instead of hanging.
    $watchdog = Loop::delay(3, static function (): void {
        throw new \RuntimeException('Request B was still queued 3 s after its 0.1 s timeout');
    });

    try {
        expect(fn () => $promiseB->wait())->toThrow(ConnectException::class, 'Allowed transfer timeout exceeded');
    } finally {
        Loop::cancel($watchdog);
    }

    // B timed out while still queued: A, which holds the only slot, has not been answered yet.
    expect($factory->served)->toBe(0);

    $responseA = $promiseA->wait();

    expect((string) $responseA->getBody())->toBe('ok')
        ->and($factory->served)->toBe(1)
        ->and($factory->created)->toBe(1);

    $factory->closeAll();
});

/**
 * Factory for HTTP/2 connections over socket pairs. The server answers "/ok" at once, "/long" after $longDelay seconds
 * and "/stall" never. It answers a PING after $pongDelay seconds, or never if that is null. The first $refusals
 * connections offer no streams: they allow 0 concurrent streams, or get a GOAWAY right after the settings.
 */
function poolTestHttp2Factory(
    ?float $pongDelay = 0.05,
    float $longDelay = 0.5,
    float $connectDelay = 0.0,
    float $pongTimeout = 5.0,
    int $refusals = 0,
    string $refusal = 'no streams',
    ?int $maxStreams = null,
): ConnectionFactory {
    return new class($pongDelay, $longDelay, $connectDelay, $pongTimeout, $refusals, $refusal, $maxStreams) implements ConnectionFactory
    {
        public int $created = 0;

        public int $open = 0;

        public int $maxOpen = 0;

        public function __construct(
            private readonly ?float $pongDelay,
            private readonly float $longDelay,
            private readonly float $connectDelay,
            private readonly float $pongTimeout,
            private readonly int $refusals,
            private readonly string $refusal,
            private readonly ?int $maxStreams,
        ) {}

        public function create(Request $request, Cancellation $cancellation): Connection
        {
            $refuse = ++$this->created <= $this->refusals;
            $this->maxOpen = max($this->maxOpen, ++$this->open);

            delay($this->connectDelay);

            [$server, $client] = createSocketPair();
            async(fn () => $this->serve($server, $refuse))->ignore();

            $connection = new Http2Connection($client, 0.0, null, $this->pongTimeout);
            $connection->onClose(function (): void {
                $this->open--;
            });
            $connection->initialize($cancellation);

            return $connection;
        }

        private function serve(\Fledge\Async\Stream\Socket $server, bool $refuse): void
        {
            $hpack = new HPack;
            $buffer = '';
            $preface = strlen(Http2Parser::PREFACE);
            $later = fn (float $seconds, string $frame) => async(function () use ($server, $seconds, $frame): void {
                delay($seconds);
                $server->write($frame);
            })->ignore();

            $maxStreams = $refuse && $this->refusal === 'no streams' ? 0 : $this->maxStreams;
            $settings = $maxStreams === null ? '' : pack('nN', Http2Parser::MAX_CONCURRENT_STREAMS, $maxStreams);
            $goAway = $refuse && $this->refusal === 'goaway'
                ? Http2Parser::compileFrame(pack('NN', 0, 0), Http2Parser::GOAWAY, 0, 0)
                : '';

            $server->write(Http2Parser::compileFrame($settings, Http2Parser::SETTINGS, 0, 0).$goAway);

            while (null !== $chunk = $server->read()) {
                $buffer .= $chunk;

                while (strlen($buffer) >= $preface + 9) {
                    $head = unpack('Nlen/Cflags/Nid', $buffer, $preface);
                    $length = $head['len'] >> 8;

                    if (strlen($buffer) < $preface + 9 + $length) {
                        break;
                    }

                    $payload = substr($buffer, $preface + 9, $length);
                    $buffer = substr($buffer, $preface + 9 + $length);
                    $preface = 0;
                    $type = $head['len'] & 0xFF;

                    if ($type === Http2Parser::PING && $head['flags'] === 0 && $this->pongDelay !== null) {
                        $later($this->pongDelay, Http2Parser::compileFrame($payload, Http2Parser::PING, Http2Parser::ACK, 0));
                    }

                    if ($type === Http2Parser::HEADERS) {
                        $path = array_column($hpack->decode($payload, 16384), 1, 0)[':path'];
                        $seconds = match ($path) {
                            '/ok' => 0.0,
                            '/long' => $this->longDelay,
                            default => null,
                        };

                        if ($seconds !== null) {
                            $later($seconds, Http2Parser::compileFrame(
                                (new HPack)->encode([[':status', '200']]),
                                Http2Parser::HEADERS,
                                Http2Parser::END_HEADERS | Http2Parser::END_STREAM,
                                $head['id'],
                            ));
                        }
                    }
                }
            }
        }
    };
}

/** Sends a request through the pool; the returned future resolves with the response status. */
function poolTestSend(
    ConnectionPool $pool,
    string $uri,
    float $timeout = 0,
): \Fledge\Async\Future {
    $request = new Request($uri);
    $request->setTransferTimeout($timeout);
    $request->setInactivityTimeout(0);
    events()->requestStart($request);

    return async(function () use ($pool, $request): int {
        $cancellation = new TimeoutCancellation(3);

        return $pool->getStream($request, $cancellation)->request($request, $cancellation)->getStatus();
    });
}

/** @return list<int> Status of three requests sent at once, all of which must finish in time. */
function poolTestSendThree(ConnectionPool $pool, float $within): array
{
    $futures = array_map(fn () => poolTestSend($pool, 'https://localhost/ok'), range(1, 3));

    return array_values(\Fledge\Async\Future\await($futures, new TimeoutCancellation($within)));
}

it('serves queued requests after a request on the only connection timed out', function () {
    $factory = poolTestHttp2Factory();
    $pool = ConnectionLimitingPool::byAuthority(1, $factory);

    expect(fn () => poolTestSend($pool, 'https://localhost/stall', 0.05)->await())->toThrow(TimeoutException::class)
        ->and(poolTestSendThree($pool, 1))->toBe([200, 200, 200])
        ->and($factory->maxOpen)->toBe(1)
        ->and(poolTestWaiting($pool))->toBe([]);
})->group('Http2');

it('serves queued requests on a busy connection as soon as the server answers the PING', function () {
    $factory = poolTestHttp2Factory(longDelay: 1.5);
    $pool = ConnectionLimitingPool::byAuthority(1, $factory);

    $long = poolTestSend($pool, 'https://localhost/long');

    expect(fn () => poolTestSend($pool, 'https://localhost/stall', 0.05)->await())->toThrow(TimeoutException::class)
        ->and(poolTestSendThree($pool, 0.5))->toBe([200, 200, 200])
        ->and($long->isComplete())->toBeFalse()
        ->and($factory->created)->toBe(1)
        ->and($long->await())->toBe(200)
        ->and(poolTestWaiting($pool))->toBe([]);
})->group('Http2');

it('serves queued requests on a new connection when the server never answers the PING', function () {
    $factory = poolTestHttp2Factory(pongDelay: null, longDelay: 10, pongTimeout: 0.1);
    $pool = ConnectionLimitingPool::byAuthority(1, $factory);

    $long = poolTestSend($pool, 'https://localhost/long');

    expect(fn () => poolTestSend($pool, 'https://localhost/stall', 0.05)->await())->toThrow(TimeoutException::class)
        ->and(poolTestSendThree($pool, 1))->toBe([200, 200, 200])
        ->and(fn () => $long->await())->toThrow(SocketException::class)
        ->and($factory->created)->toBe(2)
        ->and($factory->maxOpen)->toBe(1)
        ->and(poolTestWaiting($pool))->toBe([]);
})->group('Http2');

it('lets a queued request connect when the connection attempt it waits for fails', function () {
    $inner = poolTestFactory();
    $factory = new class($inner) implements ConnectionFactory
    {
        public int $attempts = 0;

        public function __construct(private readonly ConnectionFactory $inner) {}

        public function create(Request $request, Cancellation $cancellation): Connection
        {
            if (++$this->attempts === 1) {
                delay(0.02);

                throw new SocketException('Connection refused');
            }

            return $this->inner->create($request, $cancellation);
        }
    };
    $pool = ConnectionLimitingPool::byAuthority(1, $factory);

    $first = poolTestSend($pool, 'http://localhost/');
    $second = poolTestSend($pool, 'http://localhost/');

    expect(fn () => $first->await())->toThrow(SocketException::class, 'Connection refused')
        ->and($second->await(new TimeoutCancellation(0.5)))->toBe(200)
        ->and(poolTestWaiting($pool))->toBe([]);

    $inner->closeAll();
});

it('offers a new connection to every queued request', function () {
    $factory = poolTestHttp2Factory(longDelay: 1, connectDelay: 0.02);
    $pool = ConnectionLimitingPool::byAuthority(1, $factory);

    $long = poolTestSend($pool, 'http://localhost/long');
    $queued = [poolTestSend($pool, 'http://localhost/ok'), poolTestSend($pool, 'http://localhost/ok')];

    expect(array_values(\Fledge\Async\Future\await($queued, new TimeoutCancellation(0.5))))->toBe([200, 200])
        ->and($long->isComplete())->toBeFalse()
        ->and($long->await())->toBe(200)
        ->and($factory->created)->toBe(1);
})->group('Http2');

dataset('pools', [
    'limited pool' => [fn (ConnectionFactory $factory) => ConnectionLimitingPool::byAuthority(1, $factory)],
    'unlimited pool' => [fn (ConnectionFactory $factory) => new UnlimitedConnectionPool($factory)],
]);

dataset('refusals', ['no streams', 'goaway']);

it('fails a request after three connections that offer no streams', function (Closure $createPool, string $refusal) {
    $factory = poolTestHttp2Factory(connectDelay: 0.002, refusals: PHP_INT_MAX, refusal: $refusal);
    $pool = $createPool($factory);
    $request = new Request('https://localhost/ok', 'POST');
    events()->requestStart($request);

    expect(fn () => $pool->getStream($request, new TimeoutCancellation(1)))
        ->toThrow(SocketException::class, 'offered no streams')
        ->and($request->isUnprocessed())->toBeTrue()
        ->and($factory->created)->toBe(3);

    delay(0.05);

    expect($factory->open)->toBe(0)
        ->and($pool->getOpenConnectionCount())->toBe(0);
})->with('pools')->with('refusals')->group('Http2');

it('lets every queued request end when no connection offers streams', function (Closure $createPool, string $refusal) {
    $factory = poolTestHttp2Factory(connectDelay: 0.002, refusals: PHP_INT_MAX, refusal: $refusal);
    $pool = $createPool($factory);
    $futures = array_map(fn () => poolTestSend($pool, 'https://localhost/ok'), range(1, 3));

    foreach ($futures as $future) {
        expect(fn () => $future->await(new TimeoutCancellation(1)))->toThrow(SocketException::class, 'offered no streams');
    }

    expect($factory->created)->toBeLessThanOrEqual(9);
})->with('pools')->with('refusals')->group('Http2');

it('serves the next request after one failed for lack of streams', function (Closure $createPool, string $refusal) {
    $factory = poolTestHttp2Factory(connectDelay: 0.002, refusals: 3, refusal: $refusal);
    $pool = $createPool($factory);

    expect(fn () => poolTestSend($pool, 'https://localhost/ok')->await(new TimeoutCancellation(1)))
        ->toThrow(SocketException::class, 'offered no streams')
        ->and(poolTestSendThree($pool, 1))->toBe([200, 200, 200])
        ->and($factory->created)->toBe(4);
})->with('pools')->with('refusals')->group('Http2');

it('opens another connection when a server refuses once', function (Closure $createPool, string $refusal) {
    $factory = poolTestHttp2Factory(refusals: 1, refusal: $refusal);

    expect(poolTestSend($createPool($factory), 'https://localhost/ok')->await(new TimeoutCancellation(1)))->toBe(200)
        ->and($factory->created)->toBe(2);
})->with('pools')->with('refusals')->group('Http2');

it('limits the connections of a retried request', function (string $refusal) {
    $factory = poolTestHttp2Factory(refusals: PHP_INT_MAX, refusal: $refusal);
    $client = (new HttpClientBuilder)->usingPool(ConnectionLimitingPool::byAuthority(1, $factory))->retry(2)->build();

    expect(fn () => $client->request(new Request('https://localhost/ok', 'POST'), new TimeoutCancellation(2)))
        ->toThrow(SocketException::class, 'offered no streams')
        ->and($factory->created)->toBe(9); // Three for each of the three attempts.
})->with('refusals')->group('Http2');

it('does not fail requests of a busy pool for lack of streams', function () {
    $factory = poolTestHttp2Factory(longDelay: 0.02, maxStreams: 1);
    $pool = ConnectionLimitingPool::byAuthority(2, $factory);
    $futures = array_map(fn () => poolTestSend($pool, 'https://localhost/long'), range(1, 12));

    expect(array_values(array_unique(\Fledge\Async\Future\await($futures, new TimeoutCancellation(2)))))->toBe([200])
        ->and($factory->maxOpen)->toBeLessThanOrEqual(2);
})->group('Http2');
