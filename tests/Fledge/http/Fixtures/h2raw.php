<?php

/**
 * Raw HTTP/2 frame harness: runs a real Http2Driver on one end of an
 * in-process socket pair and lets a test write hand-built frames from the
 * other end. Every read is time-bounded.
 */

use Fledge\Async\Http\HPack;
use Fledge\Async\Http\Http2\Http2Parser;
use Fledge\Async\Http\Server\DefaultErrorHandler;
use Fledge\Async\Http\Server\Driver\Client;
use Fledge\Async\Http\Server\Driver\Http1Driver;
use Fledge\Async\Http\Server\Driver\Http2Driver;
use Fledge\Async\Http\Server\Driver\HttpDriver;
use Fledge\Async\Http\Server\RequestHandler\ClosureRequestHandler;
use Fledge\Async\Http\Server\Response as ServerResponse;
use Fledge\Async\Stream\InternetAddress;
use Fledge\Async\Stream\SocketAddress;
use Fledge\Async\Stream\TlsInfo;
use Fledge\Async\TimeoutCancellation;
use Psr\Log\NullLogger;

use function Fledge\Async\async;
use function Fledge\Async\Http\Server\Driver\createClientId;
use function Fledge\Async\Stream\createSocketPair;

if (! class_exists('H2RawPeer')) {
    final class H2RawPeer
    {
        private string $buffer = '';

        private ?\Throwable $serverError = null;

        public function __construct(
            public readonly HttpDriver $driver,
            private readonly \Fledge\Async\Stream\ResourceSocket $socket,
        ) {}

        public function send(string $bytes): void
        {
            try {
                $this->socket->write($bytes);
            } catch (\Throwable $exception) {
                throw $this->serverError ?? $exception;
            }
        }

        /** A failed server side closes the socket, so a blocked write or read ends instead of hanging. */
        public function serverFailed(\Throwable $exception): void
        {
            $this->serverError = $exception;
            $this->socket->close();
        }

        public function sendFrame(int $type, int $flags, int $stream, string $payload = ''): void
        {
            $this->send(Http2Parser::compileFrame($payload, $type, $flags, $stream));
        }

        /** Open stream $id with a POST request that keeps the request body open. */
        public function openStream(int $id, array $extra = [], bool $endStream = false): void
        {
            $headers = [
                [':method', 'POST'],
                [':scheme', 'https'],
                [':authority', 'localhost'],
                [':path', '/'],
                ...$extra,
            ];

            $flags = Http2Parser::END_HEADERS | ($endStream ? Http2Parser::END_STREAM : 0);
            $this->sendFrame(Http2Parser::HEADERS, $flags, $id, (new HPack)->encode($headers));
        }

        /**
         * Read frames until $match returns true for one; returns it or null on timeout/EOF.
         *
         * @param  callable(array{type:int,flags:int,stream:int,payload:string}):bool  $match
         * @return array{type:int,flags:int,stream:int,payload:string}|null
         */
        public function waitFor(callable $match, float $timeout = 3.0): ?array
        {
            $cancellation = new TimeoutCancellation($timeout);

            while (true) {
                while (strlen($this->buffer) >= 9) {
                    $head = unpack('Nlen/cflags/Nid', $this->buffer);
                    $length = ($head['len'] >> 8) & 0xffffff;

                    if (strlen($this->buffer) < 9 + $length) {
                        break;
                    }

                    $frame = [
                        'type' => $head['len'] & 0xff,
                        'flags' => $head['flags'] & 0xff,
                        'stream' => $head['id'] & 0x7fffffff,
                        'payload' => substr($this->buffer, 9, $length),
                    ];
                    $this->buffer = substr($this->buffer, 9 + $length);

                    if ($match($frame)) {
                        return $frame;
                    }
                }

                try {
                    $chunk = $this->socket->read($cancellation);
                } catch (\Throwable) {
                    return null;
                }

                if ($chunk === null) {
                    return null;
                }

                $this->buffer .= $chunk;
            }
        }

        /** @return int|null The error code of the next GOAWAY frame. */
        public function goAwayCode(float $timeout = 3.0): ?int
        {
            $frame = $this->waitFor(fn (array $f) => $f['type'] === Http2Parser::GOAWAY, $timeout);

            return $frame === null ? null : unpack('Nlast/Ncode', $frame['payload'])['code'];
        }

        /** @return int|null The error code of the next RST_STREAM frame on $stream. */
        public function resetCode(int $stream, float $timeout = 3.0): ?int
        {
            $frame = $this->waitFor(
                fn (array $f) => $f['type'] === Http2Parser::RST_STREAM && $f['stream'] === $stream,
                $timeout,
            );

            return $frame === null ? null : unpack('Ncode', $frame['payload'])['code'];
        }

        /** Reads the head of an HTTP/1.1 response; frames that follow it stay in the buffer. */
        public function readHttp1Head(float $timeout = 3.0): string
        {
            $cancellation = new TimeoutCancellation($timeout);

            while (($end = strpos($this->buffer, "\r\n\r\n")) === false) {
                $this->buffer .= $this->socket->read($cancellation) ?? throw new \RuntimeException('Connection closed');
            }

            $head = substr($this->buffer, 0, $end);
            $this->buffer = substr($this->buffer, $end + 4);

            return $head;
        }

        /** Closes the sending direction only, so the rest of the output can still be read. */
        public function endInput(): void
        {
            $this->socket->end();
        }

        public function close(): void
        {
            $this->socket->close();

            if ($this->serverError !== null) {
                throw $this->serverError;
            }
        }
    }
}

if (! function_exists('startH2Driver')) {
    function h2RawClient(): Client
    {
        // The driver's timeout queue is keyed by client id, so every connection needs its own.
        return new class(createClientId()) implements Client
        {
            public function __construct(private readonly int $id) {}

            public function getId(): int
            {
                return $this->id;
            }

            public function getRemoteAddress(): SocketAddress
            {
                return new InternetAddress('127.0.0.1', 50000);
            }

            public function getLocalAddress(): SocketAddress
            {
                return new InternetAddress('127.0.0.1', 8443);
            }

            public function getTlsInfo(): ?TlsInfo
            {
                return null;
            }

            public function close(): void {}

            public function isClosed(): bool
            {
                return false;
            }

            public function onClose(\Closure $onClose): void {}
        };
    }

    /**
     * Upgrades an HTTP/1.1 connection to HTTP/2 (h2c) with $request, and returns once the server has switched.
     *
     * @param  string  $request Request line and extra header lines, each ending in CRLF.
     * @param  array<string,mixed>  $driverArgs Named Http1Driver constructor overrides.
     */
    function startH2cDriver(string $request, string $body = '', array $driverArgs = [], ?\Closure $handler = null, string $settings = ''): H2RawPeer
    {
        \Fledge\Loop::setErrorHandler(null);

        [$serverSide, $peerSide] = createSocketPair();

        $driver = new Http1Driver(
            new ClosureRequestHandler($handler ?? fn (): ServerResponse => new ServerResponse(200, [], 'ok')),
            new DefaultErrorHandler,
            new NullLogger,
            ...$driverArgs,
            allowHttp2Upgrade: true,
        );

        $client = h2RawClient();
        $peer = new H2RawPeer($driver, $peerSide);

        async(fn () => $driver->handleClient($client, $serverSide, $serverSide))
            ->catch($peer->serverFailed(...))
            ->ignore();

        $settings = rtrim(strtr(base64_encode($settings), '+/', '-_'), '=');
        $peer->send("{$request}Host: localhost\r\nConnection: Upgrade, HTTP2-Settings\r\nUpgrade: h2c\r\nHTTP2-Settings: {$settings}\r\n\r\n{$body}");

        if (! str_starts_with($head = $peer->readHttp1Head(), 'HTTP/1.1 101 ')) {
            throw new \RuntimeException("Not upgraded: {$head}");
        }

        return $peer;
    }

    /**
     * @param  array<string,mixed>  $driverArgs Named Http2Driver constructor overrides.
     * @param  (\Closure():ServerResponse)|null  $handler Request handler; defaults to a 200 "ok" response.
     */
    function startH2Driver(array $driverArgs = [], ?\Closure $handler = null, ?\Psr\Log\LoggerInterface $logger = null): H2RawPeer
    {
        \Fledge\Loop::setErrorHandler(null);

        [$serverSide, $peerSide] = createSocketPair();

        $driver = new Http2Driver(
            new ClosureRequestHandler($handler ?? fn (): ServerResponse => new ServerResponse(200, [], 'ok')),
            new DefaultErrorHandler,
            $logger ?? new NullLogger,
            ...$driverArgs,
        );

        $client = h2RawClient();
        $peer = new H2RawPeer($driver, $peerSide);

        async(fn () => $driver->handleClient($client, $serverSide, $serverSide))
            ->catch($peer->serverFailed(...))
            ->ignore();
        $peer->send(Http2Parser::PREFACE);
        $peer->sendFrame(Http2Parser::SETTINGS, 0, 0);

        return $peer;
    }
}
