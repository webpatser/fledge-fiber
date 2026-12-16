<?php

use Fledge\Async\TimeoutCancellation;
use Fledge\Fiber\Database\Connectors\FledgeMariaDbConnector;
use Fledge\Fiber\Database\Connectors\FledgeMySqlConnector;
use Fledge\Fiber\Database\Native\NativePdo;

use function Fledge\Async\async;

/**
 * JSON_QUERY() is a built-in on MariaDB only: there a statement that calls it
 * leaves the session clean, on MySQL the name is a stored function and the
 * session counts as changed. Runs against real MySQL (13306) and MariaDB
 * (13307), through the connectors and PDO classes an application uses.
 */

/**
 * What MariaDbGrammar::wrapJsonSelector() emits since Laravel v13.47.0, on a literal document.
 */
function jsonQuerySelector(): string
{
    $doc = "'{\"tags\":[\"a\"]}'";

    return "select coalesce(json_value({$doc}, '$.\"tags\"'), json_query({$doc}, '$.\"tags\"')) as `tags`";
}

beforeEach(function () {
    $this->pdo = null;
});

afterEach(function () {
    $this->pdo?->close();
});

it('resets a connection that ran json_query() on MySQL only', function (string $flavor, int $resetRoundTrips) {
    if (! ($flavor === 'mysql' ? mysqlAvailable() : mariadbAvailable())) {
        $this->markTestSkipped("{$flavor} test server not reachable");
    }

    $config = ['pool_size' => 1] + ($flavor === 'mysql' ? mysqlConfig() : mariadbConfig());
    $this->pdo = $pdo = ($flavor === 'mysql' ? new FledgeMySqlConnector : new FledgeMariaDbConnector)->connect($config);

    $run = fn (string $sql) => async(function () use ($pdo, $sql) {
        try {
            $statement = $pdo->prepare($sql);
            $statement->execute();

            return $statement->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            return $e->errorInfo[1] ?? null;
        }
    })->await(new TimeoutCancellation(10));

    $selected = $run(jsonQuerySelector());

    // With a pool of one, the next lease waits until a changed session was reset.
    $next = $run('select 1 as `v`');

    // MySQL has no such function (1305), but judged the statement before sending it.
    expect($selected)->toBe($flavor === 'mysql' ? 1305 : ['tags' => '["a"]'])
        ->and($next)->toBe(['v' => 1])
        ->and($pdo->sessionResetRoundTrips())->toBe($resetRoundTrips);
})->with([
    'mariadb' => ['mariadb', 0],
    'mysql' => ['mysql', 2],
]);

it('detects MariaDB from the server version in the native PDO', function (string $flavor, bool $sessionChanged, string $method) {
    if (! extension_loaded('pdo_mysql')) {
        $this->markTestSkipped('pdo_mysql extension not loaded');
    }

    if (! ($flavor === 'mysql' ? mysqlAvailable() : mariadbAvailable())) {
        $this->markTestSkipped("{$flavor} test server not reachable");
    }

    $config = $flavor === 'mysql' ? mysqlConfig() : mariadbConfig();

    $pdo = new NativePdo(
        "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']}",
        $config['username'],
        $config['password'],
    );

    $pdo->query('select 1')->fetchAll();
    $before = $pdo->leaseGuard()->sessionChanged();

    try {
        $pdo->{$method}(jsonQuerySelector());
        $error = null;
    } catch (PDOException $e) {
        $error = $e->errorInfo[1] ?? null;
    }

    expect($before)->toBeFalse()
        // Only MySQL rejects the call; an emulated prepare() does not reach the server.
        ->and($error)->toBe($flavor === 'mysql' && $method !== 'prepare' ? 1305 : null)
        ->and($pdo->leaseGuard()->sessionChanged())->toBe($sessionChanged);
})->with([
    'mariadb' => ['mariadb', false],
    'mysql' => ['mysql', true],
])->with(['prepare', 'exec', 'query']);
