<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Foundation\Testing\CachedState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Foundation\Testing\WithCachedConfig;
use Illuminate\Foundation\Testing\WithCachedRoutes;
use RuntimeException;
use Tests\Support\TestEnvironment;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = require Application::inferBasePath().'/bootstrap/app.php';

        // Keep Laravel's trait initialization when adding checks before kernel bootstrap.
        $this->traitsUsedByTest = class_uses_recursive(static::class);

        if (isset(CachedState::$cachedConfig, $this->traitsUsedByTest[WithCachedConfig::class])) {
            $this->markConfigCached($app);
        }

        if (isset(CachedState::$cachedRoutes, $this->traitsUsedByTest[WithCachedRoutes::class])) {
            $app->booting(fn () => $this->markRoutesCached($app));
        }

        $app->beforeBootstrapping(LoadEnvironmentVariables::class, function (Application $app): void {
            TestEnvironment::assertNoCachedConfiguration($app);

            if (! is_file($app->basePath('.env.testing'))) {
                throw new RuntimeException('Create .env.testing from .env.testing.example before running application tests.');
            }

            // Never fall back to the development credentials in .env.
            $app->loadEnvironmentFrom('.env.testing');
        });

        $app->beforeBootstrapping(LoadConfiguration::class, function (Application $app): void {
            // Recheck after dotenv: APP_CONFIG_CACHE may have changed the cache path.
            TestEnvironment::assertNoCachedConfiguration($app);

            if ($app->environmentFile() !== '.env.testing') {
                throw new RuntimeException('Application tests must load only .env.testing.');
            }
        });

        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
            TestEnvironment::assertNoCachedConfiguration($app);
            TestEnvironment::assertSafeConfiguration($app['config'], (string) getenv('DB_CONNECTION'));
        });

        // The checks run before providers and before RefreshDatabase can migrate anything.
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}
