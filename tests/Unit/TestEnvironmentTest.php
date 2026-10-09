<?php

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Tests\Support\TestEnvironment;

afterEach(function () {
    Mockery::close();
});

function testEnvironmentConfig(string $driver): Repository
{
    return new Repository([
        'app' => ['env' => 'testing'],
        'database' => [
            'default' => $driver,
            'connections' => [
                'sqlite' => [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                    'url' => '',
                    'password' => 'REPLACE_WITH_YOUR_LOCAL_TEST_PASSWORD',
                ],
                'mysql' => [
                    'driver' => 'mysql',
                    'host' => '127.0.0.1',
                    'port' => '3306',
                    'database' => 'cics_reservation_testing',
                    'username' => 'cics_laan_test',
                    'password' => 'synthetic-unit-test-value',
                    'url' => '',
                    'unix_socket' => '',
                ],
            ],
        ],
    ]);
}

test('allows SQLite memory and the dedicated MySQL configuration without connecting', function (string $driver) {
    expect(fn () => TestEnvironment::assertSafeConfiguration(testEnvironmentConfig($driver), $driver))
        ->not->toThrow(RuntimeException::class);
})->with(['sqlite', 'mysql']);

test('rejects unsafe effective test settings without revealing values', function (string $driver, string $key, mixed $value) {
    $config = testEnvironmentConfig($driver);
    $config->set($key, $value);

    expect(fn () => TestEnvironment::assertSafeConfiguration($config, $driver))
        ->toThrow(RuntimeException::class);
})->with([
    'production environment' => ['mysql', 'app.env', 'production'],
    'different default driver' => ['sqlite', 'database.default', 'mysql'],
    'driver override' => ['mysql', 'database.connections.mysql.driver', 'pgsql'],
    'SQLite file' => ['sqlite', 'database.connections.sqlite.database', 'database/database.sqlite'],
    'SQLite URL' => ['sqlite', 'database.connections.sqlite.url', 'sqlite:///private.sqlite'],
    'development database' => ['mysql', 'database.connections.mysql.database', 'cics_reservation'],
    'root account' => ['mysql', 'database.connections.mysql.username', 'root'],
    'different host' => ['mysql', 'database.connections.mysql.host', '192.0.2.1'],
    'different port' => ['mysql', 'database.connections.mysql.port', '3307'],
    'socket override' => ['mysql', 'database.connections.mysql.unix_socket', '/tmp/mysql.sock'],
    'URL override' => ['mysql', 'database.connections.mysql.url', 'mysql://root:synthetic@localhost/cics_reservation'],
    'read override' => ['mysql', 'database.connections.mysql.read', ['database' => 'cics_reservation']],
    'write override' => ['mysql', 'database.connections.mysql.write', ['username' => 'root']],
    'missing password' => ['mysql', 'database.connections.mysql.password', null],
    'empty password' => ['mysql', 'database.connections.mysql.password', ''],
    'whitespace password' => ['mysql', 'database.connections.mysql.password', '   '],
    'placeholder password' => ['mysql', 'database.connections.mysql.password', 'REPLACE_WITH_YOUR_LOCAL_TEST_PASSWORD'],
]);

test('rejects an unknown profile driver', function () {
    expect(fn () => TestEnvironment::assertSafeConfiguration(testEnvironmentConfig('sqlite'), 'pgsql'))
        ->toThrow(RuntimeException::class);
});

test('configuration errors do not reveal the password', function () {
    $config = testEnvironmentConfig('mysql');
    $config->set('database.connections.mysql.username', 'root');

    try {
        TestEnvironment::assertSafeConfiguration($config, 'mysql');
        $this->fail('Unsafe configuration was accepted.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->not->toContain('synthetic-unit-test-value');
    }
});

test('rejects configuration caching without loading an application or cache file', function () {
    $app = Mockery::mock(Application::class);
    $app->shouldReceive('getCachedConfigPath')->once()->andReturn(__DIR__.'/missing-config-cache.php');
    $app->shouldReceive('configurationIsCached')->once()->andReturn(true);

    expect(fn () => TestEnvironment::assertNoCachedConfiguration($app))
        ->toThrow(RuntimeException::class);
});

test('checks the cache path even if the framework previously found no cache', function () {
    $app = Mockery::mock(Application::class);
    // This existing PHP source is only checked for existence; it is never included as config.
    $app->shouldReceive('getCachedConfigPath')->once()->andReturn(__FILE__);
    $app->shouldNotReceive('configurationIsCached');

    expect(fn () => TestEnvironment::assertNoCachedConfiguration($app))
        ->toThrow(RuntimeException::class);
});
