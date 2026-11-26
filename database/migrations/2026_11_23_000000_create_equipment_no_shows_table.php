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
            throw new RuntimeException('Equipment no-show storage supports only MySQL and SQLite.');
        }

        $mysql = $driver === 'mysql';
        $foreign = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $date = $mysql ? 'DATETIME(6)' : 'DATETIME';
        // WITHOUT ROWID keeps a missing occurrence key from becoming a generated SQLite row id.
        $storage = $mysql ? 'ENGINE=InnoDB' : 'WITHOUT ROWID';
        $length = $mysql ? 'CHAR_LENGTH' : 'LENGTH';
        $textType = $mysql ? '' : "AND typeof(reason) = 'text'";
        $bytes = $mysql ? 'BINARY' : 'BLOB';
        // Compare ASCII whitespace numerically so this check is independent of text collation.
        $characterCode = $mysql ? 'ASCII' : 'UNICODE';
        $edgeWhitespace = '9, 10, 11, 12, 13, 32';
        $grammar = $db->getQueryGrammar();
        $noShows = $grammar->wrapTable('equipment_no_shows');
        $occurrences = $grammar->wrapTable('reservation_occurrences');
        $users = $grammar->wrapTable('users');

        $db->statement(<<<SQL
            CREATE TABLE {$noShows} (
                occurrence_id {$foreign} NOT NULL PRIMARY KEY,
                recorded_by {$foreign} NOT NULL,
                recorded_at {$date} NOT NULL,
                reason TEXT NOT NULL,
                CHECK ({$length}(reason) BETWEEN 1 AND 1000 {$textType}
                    AND INSTR(CAST(reason AS {$bytes}), X'00') = 0
                    AND {$characterCode}(SUBSTR(reason, 1, 1)) NOT IN ({$edgeWhitespace})
                    AND {$characterCode}(SUBSTR(reason, -1, 1)) NOT IN ({$edgeWhitespace})),
                FOREIGN KEY (occurrence_id) REFERENCES {$occurrences}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                FOREIGN KEY (recorded_by) REFERENCES {$users}(id) ON DELETE RESTRICT ON UPDATE RESTRICT
            ) {$storage}
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_no_shows');
    }
};
