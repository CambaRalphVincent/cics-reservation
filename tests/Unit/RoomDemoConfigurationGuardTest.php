<?php

namespace Tests\Unit;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// Application bootstrap uses the guarded testing configuration. Every database
// collaborator below is mocked; these cases never connect to a development DB.
class RoomDemoConfigurationGuardTest extends TestCase
{
    public function test_non_local_environment_is_rejected_before_any_database_method(): void
    {
        $manager = DB::getFacadeRoot();
        $mock = Mockery::mock(DatabaseManager::class);
        $mock->shouldNotReceive('getDriverName', 'connection', 'selectOne', 'transaction');
        DB::swap($mock);
        try {
            $this->artisan('laan:configure-room-demo', ['file' => 'not-read.json', '--actor' => '4'])
                ->expectsOutput('This bootstrap requires the reviewed local cics_reservation MySQL target.')
                ->assertExitCode(1);
        } finally {
            DB::swap($manager);
        }
    }

    #[DataProvider('unapprovedTargets')]
    public function test_unapproved_configured_target_is_rejected_before_identity_query(string $driver, string $host, string $database): void
    {
        $manager = DB::getFacadeRoot();
        $environment = $this->app['env'];
        $mock = Mockery::mock(DatabaseManager::class);
        $connection = Mockery::mock(Connection::class);
        $mock->shouldReceive('getDriverName')->once()->andReturn($driver);
        if ($driver === 'mysql') {
            $mock->shouldReceive('connection')->andReturn($connection);
            $connection->shouldReceive('getConfig')->with('host')->once()->andReturn($host);
            if ($host === '127.0.0.1') {
                $connection->shouldReceive('getConfig')->with('database')->once()->andReturn($database);
            }
        }
        $mock->shouldNotReceive('selectOne', 'transaction');
        DB::swap($mock);
        $this->app['env'] = 'local';
        try {
            $this->artisan('laan:configure-room-demo', ['file' => 'not-read.json', '--actor' => '4'])
                ->expectsOutput('This bootstrap requires the reviewed local cics_reservation MySQL target.')
                ->assertExitCode(1);
        } finally {
            $this->app['env'] = $environment;
            DB::swap($manager);
        }
    }

    public static function unapprovedTargets(): array
    {
        return [
            'SQLite' => ['sqlite', '127.0.0.1', 'cics_reservation'],
            'remote host' => ['mysql', '192.0.2.10', 'cics_reservation'],
            'test database' => ['mysql', '127.0.0.1', 'cics_reservation_testing'],
        ];
    }

    #[DataProvider('unapprovedIdentities')]
    public function test_actual_database_and_account_must_match_before_file_access_or_transaction(string $database, string $account): void
    {
        $manager = DB::getFacadeRoot();
        $environment = $this->app['env'];
        $mock = Mockery::mock(DatabaseManager::class);
        $connection = Mockery::mock(Connection::class);
        $mock->shouldReceive('getDriverName')->once()->andReturn('mysql');
        $mock->shouldReceive('connection')->twice()->andReturn($connection);
        $connection->shouldReceive('getConfig')->with('host')->once()->andReturn('127.0.0.1');
        $connection->shouldReceive('getConfig')->with('database')->once()->andReturn('cics_reservation');
        $mock->shouldReceive('selectOne')->once()->with('SELECT DATABASE() AS database_name, CURRENT_USER() AS database_account')
            ->andReturn((object) ['database_name' => $database, 'database_account' => $account]);
        $mock->shouldNotReceive('transaction', 'table');
        DB::swap($mock);
        $this->app['env'] = 'local';
        try {
            $this->artisan('laan:configure-room-demo', ['file' => 'not-read.json', '--actor' => '4'])
                ->expectsOutput('The actual database/account does not match the reviewed local target.')
                ->assertExitCode(1);
        } finally {
            $this->app['env'] = $environment;
            DB::swap($manager);
        }
    }

    public static function unapprovedIdentities(): array
    {
        return [
            'wrong database' => ['cics_reservation_testing', 'cics_app@localhost'],
            'root account' => ['cics_reservation', 'root@localhost'],
            'test account' => ['cics_reservation', 'cics_laan_test@localhost'],
        ];
    }
}
