<?php

namespace App\Backup;

use PDO;
use RuntimeException;

/**
 * Writes the whole database to one .sql.gz file that phpMyAdmin can import: every table with its records, then the views and
 * triggers. Plain PHP, because the shared hosting does not promise mysqldump. Rows are read one by one, so memory stays low.
 */
class DatabaseDump
{
    /** One INSERT is closed at about this size, well under the server's packet limit. */
    private const BATCH = 500_000;

    /** @var resource */
    private $out;

    private function __construct(private PDO $db) {}

    /** @return array{tables: int, rows: int} */
    public static function write(PDO $db, string $path): array
    {
        return (new self($db))->dump($path);
    }

    /** @return array{tables: int, rows: int} */
    private function dump(string $path): array
    {
        $this->out = gzopen($path, 'wb6') ?: throw new RuntimeException('The backup file could not be made on the server.');
        try {
            $this->put('-- Rental Track database backup, '.now()->format('j M Y g:i A')."\n"
                ."-- Restore: phpMyAdmin > the app's database > Import > this file. It REPLACES all records with the ones in this backup.\n\n"
                ."SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET UNIQUE_CHECKS = 0;\nSET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n");
            $tables = $views = [];
            foreach ($this->db->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$name, $type]) {
                $type === 'VIEW' ? $views[] = $name : $tables[] = $name;
            }
            $rows = 0;
            foreach ($tables as $t) {
                $rows += $this->table($t);
            }
            foreach ($tables as $t) {
                $this->triggers($t);
            }
            $this->views($views);
            $this->put("\nSET UNIQUE_CHECKS = 1;\nSET FOREIGN_KEY_CHECKS = 1;\n"
                .sprintf("SELECT 'Backup restored: %d tables, %d records' AS result;\n", count($tables), $rows));
        } finally {
            $closed = gzclose($this->out);
        }
        if (! $closed) {
            throw new RuntimeException('The backup file could not be written completely. The server may be out of disk space.');
        }

        return ['tables' => count($tables), 'rows' => $rows];
    }

    private function put(string $sql): void
    {
        if (gzwrite($this->out, $sql) !== strlen($sql)) {
            throw new RuntimeException('The backup file could not be written. The server may be out of disk space.');
        }
    }

    private static function name(string $n): string
    {
        return '`'.str_replace('`', '``', $n).'`';
    }

    private function table(string $table): int
    {
        $t = self::name($table);
        $create = $this->db->query("SHOW CREATE TABLE $t")->fetch(PDO::FETCH_NUM)[1];
        $this->put("\nDROP TABLE IF EXISTS $t;\n$create;\n");

        $cols = $binary = [];
        foreach ($this->db->query("SHOW COLUMNS FROM $t")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if (! preg_match('/\b(GENERATED|VIRTUAL|PERSISTENT)\b/i', str_ireplace('DEFAULT_GENERATED', '', $c['Extra']))) { // worked out by the database itself
                $cols[] = self::name($c['Field']);
                $binary[] = (bool) preg_match('/blob|binary|^bit/i', $c['Type']);
            }
        }
        $list = implode(', ', $cols);
        $rows = $this->db->query("SELECT $list FROM $t");
        $count = $size = 0;
        while ($row = $rows->fetch(PDO::FETCH_NUM)) {
            foreach ($row as $i => $v) {
                $row[$i] = match (true) {
                    $v === null => 'NULL',
                    $binary[$i] => $v === '' ? "''" : '0x'.bin2hex($v),
                    default => $this->db->quote($v),
                };
            }
            $values = '('.implode(',', $row).')';
            $this->put($size ? ",\n$values" : "INSERT INTO $t ($list) VALUES\n$values");
            $size += strlen($values);
            $count++;
            if ($size > self::BATCH) {
                $this->put(";\n");
                $size = 0;
            }
        }
        if ($size) {
            $this->put(";\n");
        }

        return $count;
    }

    private function triggers(string $table): void
    {
        foreach ($this->db->query('SHOW TRIGGERS WHERE `Table` = '.$this->db->quote($table))->fetchAll(PDO::FETCH_ASSOC) as $g) {
            $n = self::name($g['Trigger']);
            $this->put("\nDELIMITER ;;\nCREATE TRIGGER $n {$g['Timing']} {$g['Event']} ON ".self::name($table)." FOR EACH ROW {$g['Statement']};;\nDELIMITER ;\n");
        }
    }

    /** A view that reads another view comes after it. @param string[] $views */
    private function views(array $views): void
    {
        $sql = [];
        foreach ($views as $v) {
            $row = $this->db->query('SHOW CREATE VIEW '.self::name($v))->fetch(PDO::FETCH_ASSOC);
            // Without the old server's database user, which may not exist where this is restored.
            $sql[$v] = "\nSET NAMES utf8mb4 COLLATE {$row['collation_connection']};\nDROP VIEW IF EXISTS ".self::name($v).";\n"
                .preg_replace('/^CREATE .*? VIEW /s', 'CREATE VIEW ', $row['Create View']).";\n";
        }
        while ($sql) {
            $ready = array_filter($sql, function ($s, $v) use ($sql) {
                foreach (array_keys($sql) as $other) {
                    if ($other !== $v && str_contains($s, self::name($other))) {
                        return false;
                    }
                }

                return true;
            }, ARRAY_FILTER_USE_BOTH) ?: $sql;
            $this->put(implode('', $ready));
            $sql = array_diff_key($sql, $ready);
        }
    }
}
