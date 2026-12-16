<?php

use Fledge\Fiber\Database\Connectors\FledgeMariaDbConnector;
use Fledge\Fiber\Database\Connectors\FledgeMySqlConnector;
use Fledge\Fiber\Database\Native\NativePdo;
use Fledge\Fiber\Database\Pdo\FledgePdo;

it('extends the MySQL connector', function () {
    expect(new FledgeMariaDbConnector)->toBeInstanceOf(FledgeMySqlConnector::class);
});

it('never includes NO_AUTO_CREATE_USER in strict mode', function () {
    $connector = new FledgeMariaDbConnector;
    $method = new ReflectionMethod($connector, 'getSqlMode');

    $strict = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

    expect($method->invoke($connector, ['strict' => true]))->toBe($strict)
        ->and($method->invoke($connector, ['strict' => true, 'version' => '5.7.44']))->toBe($strict)
        ->and($method->invoke($connector, ['strict' => true, 'version' => '10.11.6']))->toBe($strict);
});

it('counts the MariaDB JSON selector as leaving the session unchanged on MariaDB only', function (string $pdo) {
    // What MariaDbGrammar::wrapJsonSelector() emits since Laravel v13.47.0.
    $sql = "select coalesce(json_value(`data`, '$.\"tags\"'), json_query(`data`, '$.\"tags\"')) as `tags` from `t`";

    expect($pdo::leavesSessionUnchanged($sql, true))->toBeTrue()
        ->and($pdo::leavesSessionUnchanged($sql))->toBeFalse()
        ->and($pdo::leavesSessionUnchanged("select json_query(my_fn(`data`), '$.a') from `t`", true))->toBeFalse();
})->with([FledgePdo::class, NativePdo::class]);

it('tells the PDO shim whether the server is MariaDB', function () {
    // Called on the object: ReflectionMethod::invoke() on FledgePdo's method would skip FledgeMySqlPdo's override.
    $isMariaDb = fn (FledgePdo $pdo): bool => (fn (): bool => $this->isMariaDb())->call($pdo);

    expect($isMariaDb((new FledgeMariaDbConnector)->connect([])))->toBeTrue()
        ->and($isMariaDb((new FledgeMySqlConnector)->connect([])))->toBeFalse();
});

it('returns non-strict and custom modes like the MySQL connector', function () {
    $connector = new FledgeMariaDbConnector;
    $method = new ReflectionMethod($connector, 'getSqlMode');

    expect($method->invoke($connector, ['strict' => false]))->toBe('NO_ENGINE_SUBSTITUTION')
        ->and($method->invoke($connector, ['modes' => ['STRICT_TRANS_TABLES', 'NO_ZERO_DATE']]))->toBe('STRICT_TRANS_TABLES,NO_ZERO_DATE')
        ->and($method->invoke($connector, []))->toBeNull();
});
