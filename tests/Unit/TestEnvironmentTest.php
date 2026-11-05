<?php

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Symfony\Component\Process\Process;
use Tests\Support\TestEnvironment;

afterEach(function () {
    Mockery::close();
});

function testEnvironmentConfig(string $driver): Repository
{
    return new Repository([
        'app' => ['env' => 'testing'],
        'cache' => [
            'default' => 'array',
            'stores' => ['array' => ['driver' => 'array']],
        ],
        'permission' => ['cache' => ['store' => 'default']],
        'mail' => [
            'default' => 'array',
            'mailers' => ['array' => ['transport' => 'array']],
        ],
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

test('allows the permission cache to use the default or explicit array store', function (string $driver, string $store) {
    $config = testEnvironmentConfig($driver);
    $config->set('permission.cache.store', $store);

    expect(fn () => TestEnvironment::assertSafeConfiguration($config, $driver))
        ->not->toThrow(RuntimeException::class);
})->with(['sqlite', 'mysql'])->with(['default', 'array']);

test('rejects persistent or unresolved cache settings without opening a cache store', function (string $driver, string $key, mixed $value) {
    $config = testEnvironmentConfig($driver);
    $config->set($key, $value);

    expect(fn () => TestEnvironment::assertSafeConfiguration($config, $driver))
        ->toThrow(RuntimeException::class, 'Application tests require array caching for both Laravel and permissions.');
})->with(['sqlite', 'mysql'])->with([
    'database default' => ['cache.default', 'database'],
    'Redis default' => ['cache.default', 'redis'],
    'file default' => ['cache.default', 'file'],
    'missing default' => ['cache.default', null],
    'array name mapped to a persistent driver' => ['cache.stores.array.driver', 'database'],
    'missing array driver' => ['cache.stores.array.driver', null],
    'database permission store' => ['permission.cache.store', 'database'],
    'Redis permission store' => ['permission.cache.store', 'redis'],
    'file permission store' => ['permission.cache.store', 'file'],
    'undefined permission store' => ['permission.cache.store', 'undefined-test-store'],
    'missing permission store' => ['permission.cache.store', null],
]);

test('both PHPUnit profiles force array caching over inherited environment settings', function (string $profile) {
    $xml = simplexml_load_file(__DIR__.'/../../'.$profile);
    $this->assertNotFalse($xml);
    $settings = $xml->xpath('/phpunit/php/env[@name="CACHE_STORE"]');

    $this->assertCount(1, $settings);
    $this->assertSame('array', (string) $settings[0]['value']);
    $this->assertSame('true', (string) $settings[0]['force']);
})->with(['phpunit.xml', 'phpunit.mysql.xml']);

test('rejects external or unresolved mail settings without opening a transport', function (string $driver, string $key, mixed $value) {
    $config = testEnvironmentConfig($driver);
    $config->set($key, $value);

    expect(fn () => TestEnvironment::assertSafeConfiguration($config, $driver))
        ->toThrow(RuntimeException::class, 'Application tests require the array mailer and its array transport.');
})->with(['sqlite', 'mysql'])->with([
    'SMTP default' => ['mail.default', 'smtp'],
    'sendmail default' => ['mail.default', 'sendmail'],
    'log default' => ['mail.default', 'log'],
    'missing default' => ['mail.default', null],
    'array name mapped to an external transport' => ['mail.mailers.array.transport', 'smtp'],
    'missing array transport' => ['mail.mailers.array.transport', null],
]);

test('both PHPUnit profiles override inherited mail settings before Laravel resolves its mail configuration', function (string $profile) {
    // Exercise the installed PHPUnit loader in a child: its other profile settings must not leak into this test process.
    $script = <<<'PHP'
    require $argv[1].'/vendor/autoload.php';

    $_ENV['MAIL_MAILER'] = $_SERVER['MAIL_MAILER'] = getenv('MAIL_MAILER');
    $inherited = Illuminate\Support\Env::get('MAIL_MAILER');
    $configuration = (new PHPUnit\TextUI\XmlConfiguration\Loader)->load($argv[2]);
    (new PHPUnit\TextUI\Configuration\PhpHandler)->handle($configuration->php());
    $mail = require $argv[1].'/config/mail.php';

    echo json_encode([
        'inherited' => $inherited,
        'process' => getenv('MAIL_MAILER'),
        'environment' => $_ENV['MAIL_MAILER'],
        'server' => $_SERVER['MAIL_MAILER'],
        'mailer' => $mail['default'],
        'transport' => $mail['mailers']['array']['transport'],
    ], JSON_THROW_ON_ERROR);
    PHP;

    $root = dirname(__DIR__, 2);
    $process = new Process(
        [PHP_BINARY, '-r', $script, $root, $root.'/'.$profile],
        $root,
        ['MAIL_MAILER' => 'synthetic-external-mailer'],
    );
    $process->mustRun();

    $this->assertSame([
        'inherited' => 'synthetic-external-mailer',
        'process' => 'array',
        'environment' => 'array',
        'server' => 'array',
        'mailer' => 'array',
        'transport' => 'array',
    ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
})->with(['phpunit.xml', 'phpunit.mysql.xml']);

test('mail configuration errors do not reveal configured values', function (string $key) {
    $config = testEnvironmentConfig('sqlite');
    $config->set($key, 'synthetic-private-mail-value');

    try {
        TestEnvironment::assertSafeConfiguration($config, 'sqlite');
        $this->fail('Unsafe mail configuration was accepted.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->not->toContain('synthetic-private-mail-value');
    }
})->with(['mail.default', 'mail.mailers.array.transport']);

test('cache configuration errors do not reveal store values', function () {
    $config = testEnvironmentConfig('sqlite');
    $config->set('permission.cache.store', 'synthetic-private-store-value');

    try {
        TestEnvironment::assertSafeConfiguration($config, 'sqlite');
        $this->fail('An unsafe cache store was accepted.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->not->toContain('synthetic-private-store-value');
    }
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
