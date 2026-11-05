<?php

namespace Tests\Support;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use RuntimeException;

final class TestEnvironment
{
    public static function assertNoCachedConfiguration(Application $app): void
    {
        // Check the path directly as well: configurationIsCached() memoizes its answer.
        if (is_file($app->getCachedConfigPath()) || $app->configurationIsCached()) {
            throw new RuntimeException('Application tests require uncached configuration. Review and clear the config cache before retrying.');
        }
    }

    public static function assertSafeConfiguration(Repository $config, string $expectedConnection): void
    {
        $name = $config->get('database.default');

        if ($config->get('app.env') !== 'testing'
            || ! in_array($expectedConnection, ['sqlite', 'mysql'], true)
            || $name !== $expectedConnection) {
            throw new RuntimeException('Test environment or database driver differs from the selected PHPUnit profile.');
        }

        // The permission migration clears cache; validate its store before providers boot.
        if ($config->get('cache.default') !== 'array'
            || $config->get('cache.stores.array.driver') !== 'array'
            || ! in_array($config->get('permission.cache.store'), ['default', 'array'], true)) {
            throw new RuntimeException('Application tests require array caching for both Laravel and permissions.');
        }

        if ($config->get('mail.default') !== 'array'
            || $config->get('mail.mailers.array.transport') !== 'array') {
            throw new RuntimeException('Application tests require the array mailer and its array transport.');
        }

        $connection = $config->get("database.connections.{$name}", []);

        if (($connection['driver'] ?? null) !== $name
            || ! in_array($connection['url'] ?? null, [null, ''], true)
            || isset($connection['read']) || isset($connection['write'])) {
            throw new RuntimeException('Test connections must use the selected driver without URL or read/write overrides.');
        }

        if ($name === 'sqlite') {
            if (($connection['database'] ?? null) !== ':memory:') {
                throw new RuntimeException('SQLite tests must use the in-memory database.');
            }

            return;
        }

        if (($connection['host'] ?? null) !== '127.0.0.1'
            || (string) ($connection['port'] ?? '') !== '3306'
            || ($connection['database'] ?? null) !== 'cics_reservation_testing'
            || ($connection['username'] ?? null) !== 'cics_laan_test'
            || ! in_array($connection['unix_socket'] ?? null, [null, ''], true)) {
            throw new RuntimeException('MySQL tests require the dedicated local cics_reservation_testing database and cics_laan_test account.');
        }

        $password = $connection['password'] ?? null;

        if (! is_string($password) || trim($password) === ''
            || $password === 'REPLACE_WITH_YOUR_LOCAL_TEST_PASSWORD') {
            throw new RuntimeException('Set the test account password locally in .env.testing before running MySQL application tests.');
        }
    }
}
