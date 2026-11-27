<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $db = Schema::getConnection();
        $driver = $db->getDriverName();
        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Equipment inventory storage supports only MySQL and SQLite.');
        }

        $mysql = $driver === 'mysql';
        $id = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $foreign = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $date = $mysql ? 'DATETIME(6)' : 'DATETIME';
        $engine = $mysql ? ' ENGINE=InnoDB' : '';
        $integer = $mysql ? '' : "AND typeof(unavailable_delta) = 'integer' AND typeof(total_delta) = 'integer'";
        $length = $mysql ? 'CHAR_LENGTH' : 'LENGTH';
        $table = fn (string $name): string => $db->getQueryGrammar()->wrapTable($name);
        $events = $table('inventory_events');
        $resources = $table('resources');
        $receipts = $table('custody_receipts');
        $users = $table('users');
        $commands = $table('command_receipts');

        // The first ledger entry type records damage observed at physical receipt.
        $db->statement(<<<SQL
            CREATE TABLE {$events} (
                id {$id},
                resource_id {$foreign} NOT NULL,
                receipt_id {$foreign} NOT NULL UNIQUE,
                command_id {$foreign} NOT NULL UNIQUE,
                actor_id {$foreign} NOT NULL,
                total_delta INT NOT NULL,
                unavailable_delta INT NOT NULL,
                reason TEXT NOT NULL,
                recorded_at {$date} NOT NULL,
                CHECK (total_delta = 0 AND unavailable_delta BETWEEN 1 AND 2147483647 {$integer}),
                CHECK ({$length}(TRIM(reason)) BETWEEN 1 AND 1000),
                FOREIGN KEY (resource_id) REFERENCES {$resources}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                FOREIGN KEY (receipt_id) REFERENCES {$receipts}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                FOREIGN KEY (command_id) REFERENCES {$commands}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                FOREIGN KEY (actor_id) REFERENCES {$users}(id) ON DELETE RESTRICT ON UPDATE RESTRICT
            ){$engine}
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_events');
    }
};
