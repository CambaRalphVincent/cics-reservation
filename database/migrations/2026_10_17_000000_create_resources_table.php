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
            throw new RuntimeException('D04 resource storage supports only MySQL and SQLite.');
        }

        $table = $connection->getQueryGrammar()->wrapTable('resources');
        $mysql = $driver === 'mysql';
        $id = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $kind = $mysql ? 'VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin' : 'VARCHAR(16) COLLATE BINARY';
        $label = $mysql ? 'VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_as_ci' : 'VARCHAR(120) COLLATE NOCASE';
        $integer = $mysql ? 'INT' : 'INTEGER';
        $dateTime = $mysql ? 'DATETIME(6)' : 'DATETIME';
        $engine = $mysql ? ' ENGINE=InnoDB' : '';
        $labelLength = $mysql ? 'CHAR_LENGTH(label)' : 'LENGTH(label)';
        $labelBytes = $mysql ? 'OCTET_LENGTH(label)' : 'LENGTH(CAST(label AS BLOB))';
        $trimmedBytes = $mysql ? 'OCTET_LENGTH(TRIM(label))' : 'LENGTH(CAST(TRIM(label) AS BLOB))';
        $labelChecks = [
            "{$labelLength} BETWEEN 1 AND 120",
            "{$labelBytes} = {$trimmedBytes}",
            "INSTR(label, '  ') = 0",
        ];

        if (! $mysql) {
            // SQLite text affinity still accepts blobs, which bypass NOCASE comparison.
            $labelChecks[] = "typeof(label) = 'text'";
        }

        // Future services must normalize whitespace before persistence. Reject noncanonical
        // storage so direct writes cannot bypass the unique display-label key.
        // These are Unicode White_Space characters other than the single ASCII
        // space allowed above, plus NUL (a SQLite NOCASE string terminator).
        $forbiddenWhitespace = [
            "\0", "\t", "\n", "\v", "\f", "\r", "\u{0085}", "\u{00A0}", "\u{1680}",
            "\u{2000}", "\u{2001}", "\u{2002}", "\u{2003}", "\u{2004}", "\u{2005}",
            "\u{2006}", "\u{2007}", "\u{2008}", "\u{2009}", "\u{200A}",
            "\u{2028}", "\u{2029}", "\u{202F}", "\u{205F}", "\u{3000}",
        ];

        foreach ($forbiddenWhitespace as $character) {
            $hex = strtoupper(bin2hex($character));
            $labelChecks[] = $mysql
                ? "INSTR(CAST(label AS BINARY), X'{$hex}') = 0"
                : "INSTR(label, CAST(X'{$hex}' AS TEXT)) = 0";
        }

        $labelCheck = implode("\n                    AND ", $labelChecks);
        $quantityTypes = $mysql ? '' : "AND typeof(total_qty) = 'integer' AND typeof(unavailable_on_hand) = 'integer'";
        $versionType = $mysql ? '' : "AND typeof(version) = 'integer'";

        // Blueprint has no CHECK API; SQLite needs these checks in CREATE TABLE.
        // Keep the table and unique key in one statement for both profiles.
        $connection->statement(<<<SQL
            CREATE TABLE {$table} (
                id {$id},
                kind {$kind} NOT NULL,
                label {$label} NOT NULL,
                total_qty {$integer} NULL DEFAULT NULL,
                unavailable_on_hand {$integer} NULL DEFAULT NULL,
                retired_at {$dateTime} NULL DEFAULT NULL,
                version {$integer} NOT NULL DEFAULT 0,
                CONSTRAINT resources_kind_label_unique UNIQUE (kind, label),
                CONSTRAINT resources_kind_check CHECK (kind IN ('room', 'equipment')),
                CONSTRAINT resources_label_check CHECK (
                    {$labelCheck}
                ),
                CONSTRAINT resources_quantity_shape_check CHECK (
                    (kind = 'room' AND total_qty IS NULL AND unavailable_on_hand IS NULL)
                    OR (
                        kind = 'equipment'
                        AND total_qty IS NOT NULL AND unavailable_on_hand IS NOT NULL
                        AND total_qty BETWEEN 0 AND 2147483647
                        AND unavailable_on_hand BETWEEN 0 AND 2147483647
                        {$quantityTypes}
                    )
                ),
                CONSTRAINT resources_version_check CHECK (
                    version BETWEEN 0 AND 2147483647 {$versionType}
                )
            ){$engine}
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('resources');
    }
};
