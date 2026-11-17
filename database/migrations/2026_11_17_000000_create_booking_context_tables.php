<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $connection = Schema::getConnection();
        $driver = $connection->getDriverName();
        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Booking context storage supports only MySQL and SQLite.');
        }

        $mysql = $driver === 'mysql';
        $id = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $foreign = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $revision = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $date = $mysql ? 'DATETIME(6)' : 'DATETIME';
        $json = $mysql ? 'JSON' : 'TEXT';
        $exact = $mysql ? ' CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin' : ' COLLATE BINARY';
        $engine = $mysql ? ' ENGINE=InnoDB' : '';
        $table = fn (string $name): string => $connection->getQueryGrammar()->wrapTable($name);
        $users = $table('users');
        $resources = $table('resources');
        $terms = $table('terms');
        $policies = $table('policy_versions');
        $imports = $table('schedule_imports');
        $settings = $table('system_settings');
        $exceptions = $table('calendar_exceptions');
        $blocks = $table('class_blocks');
        $revisionCheck = $mysql ? 'revision >= 0' : "typeof(revision) = 'integer' AND revision >= 0";
        $settingsRevisionCheck = $mysql
            ? 'config_revision >= 0 AND calendar_revision >= 0'
            : "typeof(config_revision) = 'integer' AND config_revision >= 0 AND typeof(calendar_revision) = 'integer' AND calendar_revision >= 0";
        $jsonCheck = $mysql ? '' : ', CONSTRAINT policy_rules_json_check CHECK (json_valid(rules))';
        $reviewedRoomsCheck = $mysql ? '' : ', CONSTRAINT schedule_imports_rooms_json_check CHECK (json_valid(reviewed_room_ids))';
        $aligned = static function (string $column) use ($mysql): string {
            return $mysql
                ? "MINUTE({$column}) IN (0, 30) AND SECOND({$column}) = 0 AND MICROSECOND({$column}) = 0"
                : "strftime('%Y-%m-%d %H:%M:%S', {$column}) IS NOT NULL AND strftime('%Y-%m-%d %H:%M:%S', {$column}) = substr({$column}, 1, 19) AND substr({$column}, 15, 2) IN ('00', '30') AND substr({$column}, 18, 2) = '00' AND (length({$column}) = 19 OR (length({$column}) = 26 AND substr({$column}, 20) = '.000000'))";
        };
        $startAligned = $aligned('starts_at');
        $endAligned = $aligned('ends_at');

        // SQLite accepts a reference to a later-created table. MySQL needs its
        // circular active-import constraint added after both tables exist.
        $activeImportForeign = $mysql ? '' : ", CONSTRAINT terms_active_import_foreign FOREIGN KEY (active_import_id, id) REFERENCES {$imports}(id, term_id) ON DELETE RESTRICT ON UPDATE RESTRICT";
        $create = function () use ($connection, $id, $foreign, $revision, $date, $json, $exact, $engine, $users, $resources, $terms, $policies, $imports, $settings, $exceptions, $blocks, $revisionCheck, $settingsRevisionCheck, $jsonCheck, $reviewedRoomsCheck, $startAligned, $endAligned, $activeImportForeign, $mysql): void {
            $connection->statement(<<<SQL
                CREATE TABLE {$terms} (
                    id {$id},
                    name VARCHAR(160) NOT NULL,
                    starts_at {$date} NOT NULL,
                    ends_at {$date} NOT NULL,
                    active_import_id {$foreign} NULL,
                    revision {$revision} NOT NULL DEFAULT 0,
                    CONSTRAINT terms_interval_check CHECK (starts_at < ends_at),
                    CONSTRAINT terms_revision_check CHECK ({$revisionCheck})
                    {$activeImportForeign}
                ){$engine}
                SQL);
            $connection->statement(<<<SQL
                CREATE TABLE {$policies} (
                    id {$id},
                    code VARCHAR(40){$exact} NOT NULL,
                    rules {$json} NOT NULL,
                    created_by {$foreign} NOT NULL,
                    created_at {$date} NOT NULL,
                    CONSTRAINT policy_versions_code_unique UNIQUE (code),
                    CONSTRAINT policy_versions_creator_foreign FOREIGN KEY (created_by) REFERENCES {$users}(id) ON DELETE RESTRICT ON UPDATE RESTRICT
                    {$jsonCheck}
                ){$engine}
                SQL);
            $connection->statement(<<<SQL
                CREATE TABLE {$imports} (
                    id {$id},
                    term_id {$foreign} NOT NULL,
                    uploaded_by {$foreign} NOT NULL,
                    checksum CHAR(64){$exact} NOT NULL,
                    storage_key VARCHAR(255) NOT NULL,
                    reviewed_room_ids {$json} NOT NULL,
                    state VARCHAR(16){$exact} NOT NULL,
                    validated_at {$date} NULL,
                    CONSTRAINT schedule_imports_id_term_unique UNIQUE (id, term_id),
                    CONSTRAINT schedule_imports_state_check CHECK (state IN ('staged', 'validated', 'active', 'rejected')),
                    CONSTRAINT schedule_imports_validation_check CHECK (state NOT IN ('validated', 'active') OR validated_at IS NOT NULL),
                    CONSTRAINT schedule_imports_term_foreign FOREIGN KEY (term_id) REFERENCES {$terms}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT schedule_imports_uploader_foreign FOREIGN KEY (uploaded_by) REFERENCES {$users}(id) ON DELETE RESTRICT ON UPDATE RESTRICT
                    {$reviewedRoomsCheck}
                ){$engine}
                SQL);
            if ($mysql) {
                $connection->statement("ALTER TABLE {$terms} ADD CONSTRAINT terms_active_import_foreign FOREIGN KEY (active_import_id, id) REFERENCES {$imports}(id, term_id) ON DELETE RESTRICT ON UPDATE RESTRICT");
            }
            $connection->statement(<<<SQL
                CREATE TABLE {$settings} (
                    id {$foreign} PRIMARY KEY,
                    active_term_id {$foreign} NOT NULL,
                    active_policy_version_id {$foreign} NOT NULL,
                    config_revision {$revision} NOT NULL DEFAULT 0,
                    calendar_revision {$revision} NOT NULL DEFAULT 0,
                    CONSTRAINT system_settings_singleton_check CHECK (id = 1),
                    CONSTRAINT system_settings_revision_check CHECK ({$settingsRevisionCheck}),
                    CONSTRAINT system_settings_term_foreign FOREIGN KEY (active_term_id) REFERENCES {$terms}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT system_settings_policy_foreign FOREIGN KEY (active_policy_version_id) REFERENCES {$policies}(id) ON DELETE RESTRICT ON UPDATE RESTRICT
                ){$engine}
                SQL);
            $connection->statement(<<<SQL
                CREATE TABLE {$exceptions} (
                    id {$id},
                    term_id {$foreign} NOT NULL,
                    resource_id {$foreign} NULL,
                    kind VARCHAR(16){$exact} NOT NULL,
                    starts_at {$date} NOT NULL,
                    ends_at {$date} NOT NULL,
                    reason TEXT NOT NULL,
                    supersedes_id {$foreign} NULL,
                    CONSTRAINT calendar_exceptions_interval_check CHECK (starts_at < ends_at),
                    CONSTRAINT calendar_exceptions_kind_check CHECK (kind IN ('holiday', 'exam', 'closure')),
                    CONSTRAINT calendar_exceptions_term_foreign FOREIGN KEY (term_id) REFERENCES {$terms}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT calendar_exceptions_resource_foreign FOREIGN KEY (resource_id) REFERENCES {$resources}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT calendar_exceptions_predecessor_foreign FOREIGN KEY (supersedes_id) REFERENCES {$exceptions}(id) ON DELETE RESTRICT ON UPDATE RESTRICT
                ){$engine}
                SQL);
            $connection->statement(<<<SQL
                CREATE TABLE {$blocks} (
                    id {$id},
                    import_id {$foreign} NOT NULL,
                    resource_id {$foreign} NOT NULL,
                    starts_at {$date} NOT NULL,
                    ends_at {$date} NOT NULL,
                    CONSTRAINT class_blocks_interval_check CHECK (starts_at < ends_at),
                    CONSTRAINT class_blocks_alignment_check CHECK ({$startAligned} AND {$endAligned}),
                    CONSTRAINT class_blocks_interval_unique UNIQUE (import_id, resource_id, starts_at, ends_at),
                    CONSTRAINT class_blocks_import_foreign FOREIGN KEY (import_id) REFERENCES {$imports}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT class_blocks_resource_foreign FOREIGN KEY (resource_id) REFERENCES {$resources}(id) ON DELETE RESTRICT ON UPDATE RESTRICT
                ){$engine}
                SQL);
            $connection->statement("CREATE INDEX calendar_exceptions_lookup_index ON {$exceptions} (term_id, starts_at, ends_at)");
            $connection->statement("CREATE INDEX calendar_exceptions_resource_index ON {$exceptions} (resource_id, starts_at, ends_at)");
            $connection->statement("CREATE INDEX class_blocks_resource_interval_index ON {$blocks} (resource_id, starts_at, ends_at)");
        };

        // MySQL DDL commits implicitly; SQLite can preserve the complete context
        // when any statement fails. Neither migration creates demo data or grants.
        if ($mysql) {
            $create();
        } else {
            $connection->transaction($create);
        }
    }

    public function down(): void
    {
        $connection = Schema::getConnection();
        $terms = $connection->getQueryGrammar()->wrapTable('terms');
        $exceptions = $connection->getQueryGrammar()->wrapTable('calendar_exceptions');

        Schema::dropIfExists('class_blocks');
        Schema::dropIfExists('system_settings');
        // Rollback removes this entire context. Break only its circular history
        // links; never disable foreign keys or alter the earlier foundations.
        $connection->statement("UPDATE {$exceptions} SET supersedes_id = NULL");
        Schema::dropIfExists('calendar_exceptions');
        $connection->statement("UPDATE {$terms} SET active_import_id = NULL");
        if ($connection->getDriverName() === 'mysql') {
            $connection->statement("ALTER TABLE {$terms} DROP FOREIGN KEY terms_active_import_foreign");
        }
        Schema::dropIfExists('schedule_imports');
        Schema::dropIfExists('policy_versions');
        Schema::dropIfExists('terms');
    }
};
