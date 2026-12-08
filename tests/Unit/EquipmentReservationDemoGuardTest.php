<?php

namespace Tests\Unit;

use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class EquipmentReservationDemoGuardTest extends TestCase
{
    public function test_equipment_demo_setup_refuses_the_testing_environment_before_opening_a_connection(): void
    {
        $manager = DB::getFacadeRoot();
        $mock = Mockery::mock(DatabaseManager::class);
        $mock->shouldNotReceive('getDriverName', 'connection', 'selectOne', 'table', 'transaction');
        DB::swap($mock);
        try {
            foreach ([[], ['--catalog' => true]] as $options) {
                $this->artisan('laan:configure-equipment-demo', ['--actor' => '4', ...$options])
                    ->expectsOutput('This bootstrap requires the reviewed local cics_reservation MySQL target.')
                    ->assertExitCode(1);
            }
        } finally {
            DB::swap($manager);
        }
    }
}
