<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOStatement;

/**
 * SqlitePDO — SQLite 3 轻量单文件数据库适配器（兼容原有 MySQL 业务查询）
 */
final class SqlitePDO extends PDO
{
    /** 表名 → ON CONFLICT 冲突列映射（用于兼容 ON DUPLICATE KEY UPDATE） */
    private const CONFLICT_KEYS = [
        'settings'           => 'k',
        'user_settings'      => 'user_id, k',
        'daily_stats'        => 'stat_date',
        'daily_ip_log'       => 'stat_date, ip',
        'platforms'          => 'user_id, code',
        'categories'         => 'user_id, name',
        'parts'              => 'user_id, platform_id, platform_part_no',
        'part_categories'    => 'part_id, category_id',
        'stock'              => 'part_id, location_id',
        'part_alternatives'  => 'source_part_id, target_part_id',
        'pending_items'      => 'part_id, reason',
        'external_cache'     => 'cache_key',
        'field_keywords'     => 'standard_field, keyword',
        'user_mapping_rules' => 'workspace_id, source_type, source_column',
        'import_template'    => 'workspace_id, platform_id',
        'import_history'     => 'user_id, order_no, platform_part_no',
        'order_meta'         => 'user_id, workspace_id, platform_id, order_no',
        'order_meta_ext'     => 'order_meta_id, field_key',
        'deprecated_fields'  => 'table_name, column_name',
        'notice_seen'        => 'user_id, version',
    ];

    public function __construct(string $sqlitePath)
    {
        $dir = dirname($sqlitePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        parent::__construct('sqlite:' . $sqlitePath, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);

        parent::exec('PRAGMA journal_mode = WAL');
        parent::exec('PRAGMA synchronous = NORMAL');
        parent::exec('PRAGMA busy_timeout = 10000');
        parent::exec('PRAGMA foreign_keys = OFF');

        $this->registerFunctions();
    }

    private function registerFunctions(): void
    {
        $this->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'), 0);
        $this->sqliteCreateFunction('CURDATE', static fn(): string => date('Y-m-d'), 0);
        $this->sqliteCreateFunction('VERSION', static function (): string {
            $v = class_exists('\SQLite3') ? (\SQLite3::version()['versionString'] ?? '3') : '3';
            return 'SQLite ' . $v;
        }, 0);
        $this->sqliteCreateFunction('UNIX_TIMESTAMP', static function (?string $dt = null): int {
            if ($dt === null || $dt === '') return time();
            $ts = strtotime($dt);
            return $ts !== false ? $ts : 0;
        });
        $this->sqliteCreateFunction('DATE_FORMAT', static function (?string $dt, string $fmt): string {
            if ($dt === null || $dt === '') return '';
            $ts = strtotime($dt);
            if ($ts === false) return '';
            $phpFmt = strtr($fmt, [
                '%Y' => 'Y', '%y' => 'y', '%m' => 'm', '%d' => 'd',
                '%H' => 'H', '%i' => 'i', '%s' => 's', '%W' => 'l',
            ]);
            return date($phpFmt, $ts);
        }, 2);
        $this->sqliteCreateFunction('DATEDIFF', static function (?string $a, ?string $b): int {
            if (!$a || !$b) return 0;
            $ta = strtotime(substr($a, 0, 10));
            $tb = strtotime(substr($b, 0, 10));
            if ($ta === false || $tb === false) return 0;
            return (int)round(($ta - $tb) / 86400);
        }, 2);
        $this->sqliteCreateFunction('TIMESTAMPDIFF', static function (string $unit, ?string $a, ?string $b): int {
            if (!$a || !$b) return 0;
            $ta = strtotime($a);
            $tb = strtotime($b);
            if ($ta === false || $tb === false) return 0;
            $diff = $tb - $ta;
            return match (strtoupper($unit)) {
                'SECOND' => $diff,
                'MINUTE' => intdiv($diff, 60),
                'HOUR'   => intdiv($diff, 3600),
                'DAY'    => intdiv($diff, 86400),
                default  => $diff,
            };
        }, 3);
        $this->sqliteCreateFunction('HOUR', static function (?string $dt): int {
            if (!$dt) return 0;
            $ts = strtotime($dt);
            return $ts !== false ? (int)date('G', $ts) : 0;
        }, 1);
        $this->sqliteCreateFunction('FLOOR', static fn(mixed $n): int => (int)floor((float)$n), 1);
        $this->sqliteCreateFunction('GREATEST', static function (mixed ...$args): mixed {
            $filtered = array_filter($args, static fn($x) => $x !== null);
            return $filtered ? max($filtered) : null;
        });
        $this->sqliteCreateFunction('LEAST', static function (mixed ...$args): mixed {
            $filtered = array_filter($args, static fn($x) => $x !== null);
            return $filtered ? min($filtered) : null;
        });
        $this->sqliteCreateFunction('CONCAT', static function (mixed ...$args): string {
            $out = '';
            foreach ($args as $a) {
                if ($a === null) return '';
                $out .= (string)$a;
            }
            return $out;
        });
        $this->sqliteCreateFunction('CONCAT_WS', static function (?string $sep, mixed ...$args): string {
            if ($sep === null) return '';
            $parts = [];
            foreach ($args as $a) {
                if ($a !== null && $a !== '') $parts[] = (string)$a;
            }
            return implode($sep, $parts);
        });
        $this->sqliteCreateFunction('LEFT', static fn(?string $s, int $n): string => mb_substr((string)$s, 0, max(0, $n), 'UTF-8'), 2);
        $this->sqliteCreateFunction('RIGHT', static fn(?string $s, int $n): string => $n > 0 ? mb_substr((string)$s, -$n, null, 'UTF-8') : '', 2);
        $this->sqliteCreateFunction('UNHEX', static function (?string $hex): string {
            if ($hex === null || $hex === '') return '';
            $bin = @hex2bin($hex);
            return $bin !== false ? $bin : '';
        }, 1);
        $this->sqliteCreateFunction('HEX', static fn(?string $bin): string => strtoupper(bin2hex((string)$bin)), 1);
        $this->sqliteCreateFunction('IF', static fn(mixed $cond, mixed $t, mixed $f): mixed => $cond ? $t : $f, 3);
        $this->sqliteCreateFunction('JSON_UNQUOTE', static function (?string $val): ?string {
            if ($val === null) return null;
            if (strlen($val) >= 2 && $val[0] === '"' && $val[strlen($val) - 1] === '"') {
                $dec = json_decode($val, true);
                return is_string($dec) ? $dec : $val;
            }
            return $val;
        }, 1);
        $this->sqliteCreateFunction('REGEXP', static function (?string $pattern, ?string $subject): int {
            if ($pattern === null || $subject === null) return 0;
            return @preg_match('/' . str_replace('/', '\/', $pattern) . '/u', $subject) === 1 ? 1 : 0;
        }, 2);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare($this->translateSql($query), $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $sql = $this->translateSql($query);
        if ($fetchMode === null) {
            return parent::query($sql);
        }
        return parent::query($sql, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $trimmed = trim($statement);
        if ($trimmed === '' || preg_match('/^SET\s+(NAMES|CHARACTER|character_set_|FOREIGN_KEY_CHECKS|SQL_MODE)\b/i', $trimmed)) {
            return 0;
        }
        $cleaned = preg_replace('/^\s*SET\s+(?:NAMES|CHARACTER(?:\s+SET)?|character_set_\w+|FOREIGN_KEY_CHECKS|SQL_MODE)\b[^;\n]*;?\s*$/mi', '', $statement) ?? $statement;
        if (trim($cleaned) === '') {
            return 0;
        }
        return parent::exec($this->translateSql($cleaned));
    }

    /** 将遗留 MySQL SQL 习惯无缝转译为 SQLite 3 方言 */
    public function translateSql(string $sql): string
    {
        $trim = trim($sql);

        // 1. SHOW 语句兼容
        if (preg_match('/^SHOW\s+TABLES(?:\s+LIKE\s+\'([^\']+)\')?$/i', $trim, $m)) {
            if (!empty($m[1])) {
                return "SELECT name FROM sqlite_master WHERE type='table' AND name=" . $this->quote($m[1]);
            }
            return "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name";
        }
        if (preg_match('/^SHOW\s+CREATE\s+TABLE\s+`?([a-zA-Z0-9_]+)`?$/i', $trim, $m)) {
            return "SELECT name AS \"Table\", sql AS \"Create Table\" FROM sqlite_master WHERE type='table' AND name=" . $this->quote($m[1]);
        }
        if (preg_match('/^SHOW\s+COLUMNS\s+FROM\s+`?([a-zA-Z0-9_]+)`?(?:\s+LIKE\s+\'([^\']+)\')?$/i', $trim, $m)) {
            $tbl = $m[1];
            if (!empty($m[2])) {
                return "SELECT name AS Field, type AS Type FROM pragma_table_info(" . $this->quote($tbl) . ") WHERE name=" . $this->quote($m[2]);
            }
            return "SELECT name AS Field, type AS Type FROM pragma_table_info(" . $this->quote($tbl) . ")";
        }
        if (preg_match('/^SHOW\s+INDEX\s+FROM\s+`?([a-zA-Z0-9_]+)`?(?:\s+WHERE\s+Key_name\s*=\s*\'([^\']+)\')?$/i', $trim, $m)) {
            $tbl = $m[1];
            if (!empty($m[2])) {
                return "SELECT name AS Key_name FROM pragma_index_list(" . $this->quote($tbl) . ") WHERE name=" . $this->quote($m[2]);
            }
            return "SELECT name AS Key_name FROM pragma_index_list(" . $this->quote($tbl) . ")";
        }

        // 2. 基础关键字替换
        $sql = preg_replace('/\bINSERT\s+IGNORE\s+INTO\b/i', 'INSERT OR IGNORE INTO', $sql) ?? $sql;
        $sql = preg_replace('/\bUPDATE\s+IGNORE\b/i', 'UPDATE OR IGNORE', $sql) ?? $sql;
        $sql = preg_replace('/\bFOR\s+UPDATE\s*$/i', '', $sql) ?? $sql;
        $sql = preg_replace('/\bAS\s+(?:UNSIGNED|SIGNED)(?:\s+INTEGER)?\b/i', 'AS INTEGER', $sql) ?? $sql;
        $sql = preg_replace('/\bAS\s+CHAR(?:\(\d+\))?\b/i', 'AS TEXT', $sql) ?? $sql;
        $sql = preg_replace('/\bRAND\(\)/i', 'RANDOM()', $sql) ?? $sql;

        // 3. GROUP_CONCAT(expr SEPARATOR 'sep') -> GROUP_CONCAT(expr, 'sep')
        $sql = preg_replace('/GROUP_CONCAT\(([^()]+?)\s+SEPARATOR\s+(\'[^\']*\')\)/i', 'GROUP_CONCAT($1, $2)', $sql) ?? $sql;

        // 4. DATE_SUB / DATE_ADD / NOW() +- INTERVAL
        $sql = preg_replace_callback(
            '/DATE_SUB\(\s*(NOW\(\)|CURDATE\(\))\s*,\s*INTERVAL\s+(\?|\d+)\s+(SECOND|MINUTE|HOUR|DAY|MONTH|YEAR)S?\s*\)/i',
            static function (array $m): string {
                $base = stripos($m[1], 'CURDATE') !== false ? "date('now','localtime')" : "datetime('now','localtime')";
                $unit = strtolower($m[3]) . 's';
                if ($m[2] === '?') {
                    return "datetime('now','localtime', ('-' || ? || ' {$unit}'))";
                }
                return "datetime({$base}, '-{$m[2]} {$unit}')";
            },
            $sql
        ) ?? $sql;

        $sql = preg_replace_callback(
            '/DATE_ADD\(\s*(NOW\(\)|CURDATE\(\))\s*,\s*INTERVAL\s+(\?|\d+)\s+(SECOND|MINUTE|HOUR|DAY|MONTH|YEAR)S?\s*\)/i',
            static function (array $m): string {
                $base = stripos($m[1], 'CURDATE') !== false ? "date('now','localtime')" : "datetime('now','localtime')";
                $unit = strtolower($m[3]) . 's';
                if ($m[2] === '?') {
                    return "datetime('now','localtime', ('+' || ? || ' {$unit}'))";
                }
                return "datetime({$base}, '+{$m[2]} {$unit}')";
            },
            $sql
        ) ?? $sql;

        $sql = preg_replace_callback(
            '/NOW\(\)\s*([+-])\s*INTERVAL\s+(\d+)\s+(SECOND|MINUTE|HOUR|DAY|MONTH|YEAR)S?/i',
            static fn(array $m): string => "datetime('now','localtime', '{$m[1]}{$m[2]} " . strtolower($m[3]) . "s')",
            $sql
        ) ?? $sql;

        // 5. UPDATE ... ORDER BY ... LIMIT N -> WHERE id = (SELECT id FROM ... ORDER BY ... LIMIT N)
        if (preg_match('/^UPDATE\s+`?([a-zA-Z0-9_]+)`?\s+SET\s+(.+?)\s+ORDER\s+BY\s+(.+?)\s+LIMIT\s+(\d+)\s*$/is', $trim, $m)) {
            $tbl = $m[1];
            return "UPDATE `{$tbl}` SET {$m[2]} WHERE id IN (SELECT id FROM `{$tbl}` ORDER BY {$m[3]} LIMIT {$m[4]})";
        }

        // 6. ON DUPLICATE KEY UPDATE -> ON CONFLICT(...) DO UPDATE SET ...
        if (stripos($sql, 'ON DUPLICATE KEY UPDATE') !== false) {
            $sql = $this->translateOnDuplicateKey($sql);
        }

        return $sql;
    }

    private function translateOnDuplicateKey(string $sql): string
    {
        if (!preg_match('/^(\s*INSERT\s+INTO\s+`?([a-zA-Z0-9_]+)`?\s*[\s\S]*?)\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\s+([\s\S]+)$/i', $sql, $m)) {
            return $sql;
        }
        $prefix = $m[1];
        $table  = strtolower($m[2]);
        $update = trim($m[3]);
        $conflictCols = self::CONFLICT_KEYS[$table] ?? 'id';

        if (preg_match('/^([a-zA-Z0-9_]+)\s*=\s*\1$/i', $update)) {
            return "{$prefix} ON CONFLICT({$conflictCols}) DO NOTHING";
        }

        $update = preg_replace('/\bVALUES\s*\(\s*`?([a-zA-Z0-9_]+)`?\s*\)/i', 'excluded.$1', $update) ?? $update;
        return "{$prefix} ON CONFLICT({$conflictCols}) DO UPDATE SET {$update}";
    }
}
