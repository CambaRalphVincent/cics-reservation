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
            throw new RuntimeException('Room reservation storage supports only MySQL and SQLite.');
        }

        $mysql = $driver === 'mysql';
        $id = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $foreign = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $integer = $mysql ? 'INT' : 'INTEGER';
        $date = $mysql ? 'DATETIME(6)' : 'DATETIME';
        $json = $mysql ? 'JSON' : 'TEXT';
        $exact = $mysql ? ' CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin' : ' COLLATE BINARY';
        $engine = $mysql ? ' ENGINE=InnoDB' : '';
        $table = fn (string $name): string => $connection->getQueryGrammar()->wrapTable($name);
        $users = $table('users');
        $memberships = $table('user_affiliations');
        $resources = $table('resources');
        $terms = $table('terms');
        $policies = $table('policy_versions');
        $exceptions = $table('calendar_exceptions');
        $blocks = $table('class_blocks');
        $audits = $table('audit_events');
        $groups = $table('reservation_groups');
        $occurrences = $table('reservation_occurrences');
        $claims = $table('room_claims');
        $outbox = $table('notification_outbox');
        $groupTypes = $mysql ? '' : " AND typeof(requested_qty) = 'integer' AND typeof(version) = 'integer'";
        $sequenceType = $mysql ? '' : " AND typeof(sequence) = 'integer'";
        $attemptsType = $mysql ? '' : " AND typeof(attempts) = 'integer'";
        $snapshotCheck = $mysql ? '' : ', CONSTRAINT reservation_groups_snapshots_check CHECK (json_valid(snapshots))';
        $payloadCheck = $mysql ? '' : ', CONSTRAINT notification_outbox_payload_check CHECK (json_valid(payload))';
        $slotAlignment = $mysql
            ? 'MINUTE(slot_start) IN (0, 30) AND SECOND(slot_start) = 0 AND MICROSECOND(slot_start) = 0'
            : "strftime('%Y-%m-%d %H:%M:%S', slot_start) IS NOT NULL AND strftime('%Y-%m-%d %H:%M:%S', slot_start) = substr(slot_start, 1, 19) AND substr(slot_start, 15, 2) IN ('00', '30') AND substr(slot_start, 18, 2) = '00' AND (length(slot_start) = 19 OR (length(slot_start) = 26 AND substr(slot_start, 20) = '.000000'))";

        $create = function () use ($connection, $id, $foreign, $integer, $date, $json, $exact, $engine, $users, $memberships, $resources, $terms, $policies, $exceptions, $blocks, $audits, $groups, $occurrences, $claims, $outbox, $groupTypes, $sequenceType, $attemptsType, $snapshotCheck, $payloadCheck, $slotAlignment): void {
            $connection->statement(<<<SQL
                CREATE TABLE {$groups} (
                    id {$id},
                    public_reference CHAR(36){$exact} NOT NULL,
                    requester_id {$foreign} NOT NULL,
                    user_affiliation_id {$foreign} NOT NULL,
                    resource_id {$foreign} NOT NULL,
                    term_id {$foreign} NOT NULL,
                    policy_version_id {$foreign} NOT NULL,
                    requested_qty {$integer} NOT NULL,
                    purpose TEXT NOT NULL,
                    snapshots {$json} NOT NULL,
                    decision_state VARCHAR(16){$exact} NOT NULL,
                    fixed_expiry {$date} NOT NULL,
                    pending_reminder_at {$date} NOT NULL,
                    submitted_at {$date} NOT NULL,
                    version {$integer} NOT NULL DEFAULT 0,
                    CONSTRAINT reservation_groups_reference_unique UNIQUE (public_reference),
                    CONSTRAINT reservation_groups_numeric_check CHECK (requested_qty BETWEEN 1 AND 2147483647 AND version BETWEEN 0 AND 2147483647 {$groupTypes}),
                    CONSTRAINT reservation_groups_state_check CHECK (decision_state IN ('pending', 'approved', 'rejected', 'cancelled', 'expired')),
                    CONSTRAINT reservation_groups_times_check CHECK (submitted_at < fixed_expiry AND pending_reminder_at < fixed_expiry),
                    CONSTRAINT reservation_groups_requester_foreign FOREIGN KEY (requester_id) REFERENCES {$users}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT reservation_groups_membership_foreign FOREIGN KEY (user_affiliation_id) REFERENCES {$memberships}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT reservation_groups_resource_foreign FOREIGN KEY (resource_id) REFERENCES {$resources}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT reservation_groups_term_foreign FOREIGN KEY (term_id) REFERENCES {$terms}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT reservation_groups_policy_foreign FOREIGN KEY (policy_version_id) REFERENCES {$policies}(id) ON DELETE RESTRICT ON UPDATE RESTRICT
                    {$snapshotCheck}
                ){$engine}
                SQL);
            $connection->statement(<<<SQL
                CREATE TABLE {$occurrences} (
                    id {$id},
                    group_id {$foreign} NOT NULL,
                    sequence {$integer} NOT NULL,
                    starts_at {$date} NOT NULL,
                    ends_at {$date} NOT NULL,
                    state VARCHAR(16){$exact} NOT NULL,
                    exclusion_reason TEXT NULL,
                    primary_exception_id {$foreign} NULL,
                    CONSTRAINT reservation_occurrences_sequence_unique UNIQUE (group_id, sequence),
                    CONSTRAINT reservation_occurrences_id_group_unique UNIQUE (id, group_id),
                    CONSTRAINT reservation_occurrences_sequence_check CHECK (sequence BETWEEN 1 AND 8 {$sequenceType}),
                    CONSTRAINT reservation_occurrences_interval_check CHECK (starts_at < ends_at),
                    CONSTRAINT reservation_occurrences_state_check CHECK (state IN ('pending', 'approved', 'rejected', 'cancelled', 'expired', 'excluded')),
                    CONSTRAINT reservation_occurrences_exclusion_check CHECK ((state = 'excluded' AND exclusion_reason IS NOT NULL) OR (state <> 'excluded' AND exclusion_reason IS NULL AND primary_exception_id IS NULL)),
                    CONSTRAINT reservation_occurrences_group_foreign FOREIGN KEY (group_id) REFERENCES {$groups}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT reservation_occurrences_exception_foreign FOREIGN KEY (primary_exception_id) REFERENCES {$exceptions}(id) ON DELETE RESTRICT ON UPDATE RESTRICT
                ){$engine}
                SQL);
            $connection->statement(<<<SQL
                CREATE TABLE {$claims} (
                    resource_id {$foreign} NOT NULL,
                    slot_start {$date} NOT NULL,
                    occurrence_id {$foreign} NULL,
                    class_block_id {$foreign} NULL,
                    pending_expires_at {$date} NULL,
                    PRIMARY KEY (resource_id, slot_start),
                    CONSTRAINT room_claims_source_check CHECK ((occurrence_id IS NOT NULL AND class_block_id IS NULL) OR (occurrence_id IS NULL AND class_block_id IS NOT NULL AND pending_expires_at IS NULL)),
                    CONSTRAINT room_claims_alignment_check CHECK ({$slotAlignment}),
                    CONSTRAINT room_claims_resource_foreign FOREIGN KEY (resource_id) REFERENCES {$resources}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT room_claims_occurrence_foreign FOREIGN KEY (occurrence_id) REFERENCES {$occurrences}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT room_claims_class_foreign FOREIGN KEY (class_block_id) REFERENCES {$blocks}(id) ON DELETE RESTRICT ON UPDATE RESTRICT
                ){$engine}
                SQL);
            $connection->statement(<<<SQL
                CREATE TABLE {$outbox} (
                    id {$id},
                    recipient_id {$foreign} NOT NULL,
                    audit_event_id {$foreign} NULL,
                    group_id {$foreign} NOT NULL,
                    occurrence_id {$foreign} NULL,
                    kind VARCHAR(80){$exact} NOT NULL,
                    logical_key VARCHAR(191){$exact} NOT NULL,
                    payload {$json} NOT NULL,
                    due_at {$date} NOT NULL,
                    attempts {$integer} NOT NULL DEFAULT 0,
                    delivery_state VARCHAR(16){$exact} NOT NULL DEFAULT 'pending',
                    claimed_at {$date} NULL,
                    delivered_at {$date} NULL,
                    last_error VARCHAR(255) NULL,
                    CONSTRAINT notification_outbox_logical_unique UNIQUE (logical_key),
                    CONSTRAINT notification_outbox_attempts_check CHECK (attempts BETWEEN 0 AND 2147483647 {$attemptsType}),
                    CONSTRAINT notification_outbox_state_check CHECK (delivery_state IN ('pending', 'sending', 'sent', 'failed', 'suppressed')),
                    CONSTRAINT notification_outbox_recipient_foreign FOREIGN KEY (recipient_id) REFERENCES {$users}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT notification_outbox_audit_foreign FOREIGN KEY (audit_event_id) REFERENCES {$audits}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT notification_outbox_group_foreign FOREIGN KEY (group_id) REFERENCES {$groups}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT notification_outbox_occurrence_group_foreign FOREIGN KEY (occurrence_id, group_id) REFERENCES {$occurrences}(id, group_id) ON DELETE RESTRICT ON UPDATE RESTRICT
                    {$payloadCheck}
                ){$engine}
                SQL);
            $connection->statement("CREATE INDEX reservation_groups_requester_expiry_index ON {$groups} (requester_id, fixed_expiry, id)");
            $connection->statement("CREATE INDEX reservation_groups_expiry_index ON {$groups} (decision_state, fixed_expiry, id)");
            $connection->statement("CREATE INDEX reservation_groups_resource_index ON {$groups} (resource_id, id)");
            $connection->statement("CREATE INDEX reservation_occurrences_state_interval_index ON {$occurrences} (state, starts_at, ends_at)");
            $connection->statement("CREATE INDEX room_claims_occurrence_index ON {$claims} (occurrence_id)");
            $connection->statement("CREATE INDEX room_claims_class_index ON {$claims} (class_block_id)");
            $connection->statement("CREATE INDEX notification_outbox_delivery_index ON {$outbox} (delivery_state, due_at, id)");
        };

        if ($mysql) {
            $create();
        } else {
            $connection->transaction($create);
        }
    }

    public function down(): void
    {
        // This drops booking history. It is a test/recovery operation, not an
        // undo mechanism for retained data; the earlier D01-D05/D21/D23 stay.
        Schema::dropIfExists('notification_outbox');
        Schema::dropIfExists('room_claims');
        Schema::dropIfExists('reservation_occurrences');
        Schema::dropIfExists('reservation_groups');
    }
};
