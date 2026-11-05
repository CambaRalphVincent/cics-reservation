<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// A standalone class avoids Pest's Feature-wide RefreshDatabase transactions.
class UserIdentityMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const ORIGINAL_MIGRATION = 'database/migrations/0001_01_01_000000_create_users_table.php';

    private const IDENTITY_MIGRATION = 'database/migrations/2026_10_08_000000_add_identity_eligibility_fields_to_users_table.php';

    private const IDENTITY_COLUMNS = [
        'eligibility_state',
        'eligibility_confirmed_by',
        'eligibility_confirmed_at',
        'identity_revision',
        'email_revision',
    ];

    protected function migrateFreshUsing(): array
    {
        // Keep this upgrade fixture independent of later domain migrations.
        return ['--path' => [self::ORIGINAL_MIGRATION, self::IDENTITY_MIGRATION]];
    }

    public function test_new_accounts_start_pending_regardless_of_email_verification(): void
    {
        foreach ([null, '2026-10-08 09:00:00'] as $verifiedAt) {
            $user = User::factory()->create(['email_verified_at' => $verifiedAt]);
            $stored = DB::table('users')->find($user->id);

            $this->assertPendingIdentity($stored);
            $this->assertSame($verifiedAt, $stored->email_verified_at);
        }
    }

    public function test_upgrade_and_rollback_preserve_existing_authentication_data(): void
    {
        $this->rollbackIdentityMigration();

        $user = User::factory()->create([
            'name' => str_repeat('N', 255),
            'email' => str_repeat('e', 64).'@'.str_repeat('d', 62).'.'.str_repeat('f', 62).'.'.str_repeat('g', 59).'.test',
            'email_verified_at' => '2026-10-08 09:00:00',
        ]);
        $original = (array) DB::table('users')->find($user->id);
        $this->assertSame(255, strlen($original['email']));

        $this->artisan('migrate', ['--path' => [self::IDENTITY_MIGRATION]])->assertExitCode(0);

        $this->assertSame($original, (array) DB::table('users')->where('id', $user->id)->first(array_keys($original)));
        $this->assertPendingIdentity(DB::table('users')->find($user->id));
        $confirmer = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update([
            'eligibility_state' => 'confirmed',
            'eligibility_confirmed_by' => $confirmer->id,
            'eligibility_confirmed_at' => '2026-10-08 09:30:00.123456',
            'identity_revision' => 7,
            'email_revision' => 2,
        ]);

        $this->rollbackIdentityMigration();

        foreach (self::IDENTITY_COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('users', $column));
        }
        $this->assertFalse(Schema::hasIndex('users', ['eligibility_state', 'id']));
        $this->assertSame($original, (array) DB::table('users')->find($user->id));
        $this->assertDatabaseHas('users', ['id' => $confirmer->id]);

        // Rollback must preserve the original unique email constraint too.
        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23000');
        User::factory()->create(['email' => $original['email']]);
    }

    public function test_confirmation_stores_an_existing_actor_and_microseconds(): void
    {
        $confirmer = User::factory()->create();
        $user = User::factory()->create();
        $confirmedAt = '2026-10-08 09:30:00.123456';

        DB::table('users')->where('id', $user->id)->update([
            'eligibility_state' => 'confirmed',
            'eligibility_confirmed_by' => $confirmer->id,
            'eligibility_confirmed_at' => $confirmedAt,
            'identity_revision' => 1,
        ]);

        $stored = DB::table('users')->find($user->id);
        $this->assertSame('confirmed', $stored->eligibility_state);
        $this->assertSame($confirmer->id, (int) $stored->eligibility_confirmed_by);
        $this->assertSame($confirmedAt, $stored->eligibility_confirmed_at);
        $this->assertSame(1, (int) $stored->identity_revision);
        $this->assertSame(0, (int) $stored->email_revision);
    }

    public function test_confirmation_rejects_a_nonexistent_actor(): void
    {
        $user = User::factory()->create();
        $missingActor = (int) DB::table('users')->max('id') + 1;

        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23000');

        DB::table('users')->where('id', $user->id)->update([
            'eligibility_state' => 'confirmed',
            'eligibility_confirmed_by' => $missingActor,
            'eligibility_confirmed_at' => '2026-10-08 09:30:00.123456',
        ]);
    }

    public function test_a_referenced_confirmer_cannot_be_deleted(): void
    {
        $confirmer = User::factory()->create();
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update([
            'eligibility_state' => 'confirmed',
            'eligibility_confirmed_by' => $confirmer->id,
            'eligibility_confirmed_at' => '2026-10-08 09:30:00.123456',
        ]);

        try {
            DB::table('users')->where('id', $confirmer->id)->delete();
            $this->fail('Deleting a referenced confirmation actor was allowed.');
        } catch (QueryException $exception) {
            $this->assertSame('23000', (string) $exception->getCode());
        }

        $this->assertDatabaseHas('users', ['id' => $confirmer->id]);
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'eligibility_confirmed_by' => $confirmer->id,
        ]);
    }

    public function test_the_review_queue_has_an_ordered_state_and_id_index(): void
    {
        $this->assertTrue(Schema::hasIndex('users', ['eligibility_state', 'id']));
    }

    public function test_mysql_storage_types_and_nonnegative_revisions(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite does not enforce MySQL widths, unsigned types or datetime precision.');
        }

        foreach ([
            'name' => 'varchar(255)',
            'email' => 'varchar(255)',
            'eligibility_state' => 'varchar(16)',
            'eligibility_confirmed_by' => 'bigint unsigned',
            'eligibility_confirmed_at' => 'datetime(6)',
            'identity_revision' => 'bigint unsigned',
            'email_revision' => 'bigint unsigned',
        ] as $column => $type) {
            $this->assertSame($type, Schema::getColumnType('users', $column, fullDefinition: true));
        }

        $user = User::factory()->create();
        foreach (['identity_revision', 'email_revision'] as $column) {
            try {
                DB::table('users')->where('id', $user->id)->update([$column => -1]);
                $this->fail('A negative revision was accepted.');
            } catch (QueryException $exception) {
                $this->assertSame('22003', (string) $exception->getCode());
            }

            $this->assertSame(0, (int) DB::table('users')->where('id', $user->id)->value($column));
        }
    }

    private function rollbackIdentityMigration(): void
    {
        $this->artisan('migrate:rollback', [
            '--path' => [self::IDENTITY_MIGRATION],
            '--step' => 1,
        ])->assertExitCode(0);
    }

    private function assertPendingIdentity(object $user): void
    {
        $this->assertSame('pending', $user->eligibility_state);
        $this->assertNull($user->eligibility_confirmed_by);
        $this->assertNull($user->eligibility_confirmed_at);
        $this->assertSame(0, (int) $user->identity_revision);
        $this->assertSame(0, (int) $user->email_revision);
    }
}
