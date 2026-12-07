<?php
declare(strict_types=1);

namespace App\Core\Schema;

use Throwable;

/** SQLite 幂等补列辅助 */
function ensureColumn(\PDO $db, string $table, string $col, string $ddl): void
{
    try {
        $cols = $db->query("SELECT name FROM pragma_table_info('{$table}')")->fetchAll(\PDO::FETCH_COLUMN) ?: [];
        if (!in_array($col, $cols, true)) {
            $db->exec("ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$ddl}");
        }
    } catch (Throwable $e) {
        error_log("schema ensureColumn [{$table}.{$col}]: " . $e->getMessage());
    }
}

/** SQLite 幂等建索引辅助 */
function ensureIndex(\PDO $db, string $table, string $idxName, string $colsExpr, bool $unique = false): void
{
    try {
        $prefix = $unique ? 'CREATE UNIQUE INDEX IF NOT EXISTS' : 'CREATE INDEX IF NOT EXISTS';
        $db->exec("{$prefix} `{$idxName}` ON `{$table}` {$colsExpr}");
    } catch (Throwable $e) {
        error_log("schema ensureIndex [{$table}.{$idxName}]: " . $e->getMessage());
    }
}

/** 数据结构定义：系统与用户域（SQLite 3） */
function schemaSystem(\PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS settings (
        k TEXT PRIMARY KEY,
        v TEXT
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS users (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id  INTEGER NOT NULL DEFAULT 1,
        username      TEXT UNIQUE NOT NULL,
        password_hash TEXT NOT NULL,
        role          TEXT DEFAULT 'admin',
        must_change_pw INTEGER DEFAULT 0,
        parent_id     INTEGER DEFAULT NULL,
        permissions   TEXT DEFAULT NULL,
        created_at    DATETIME DEFAULT (datetime('now','localtime')),
        last_login    DATETIME DEFAULT NULL,
        last_activity DATETIME DEFAULT NULL
    )");
    ensureIndex($db, 'users', 'idx_users_parent', '(parent_id)');
    ensureIndex($db, 'users', 'idx_users_workspace', '(workspace_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        username   TEXT NOT NULL,
        ip         TEXT NOT NULL,
        success    INTEGER DEFAULT 0,
        created_at DATETIME DEFAULT (datetime('now','localtime'))
    )");
    ensureIndex($db, 'login_attempts', 'idx_la_username_time', '(username, created_at)');
    ensureIndex($db, 'login_attempts', 'idx_la_ip_time', '(ip, created_at)');

    $db->exec("CREATE TABLE IF NOT EXISTS notice_seen (
        user_id INTEGER NOT NULL,
        version TEXT NOT NULL,
        seen_at DATETIME DEFAULT (datetime('now','localtime')),
        PRIMARY KEY (user_id, version)
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS user_settings (
        user_id INTEGER NOT NULL,
        k       TEXT NOT NULL,
        v       TEXT,
        PRIMARY KEY (user_id, k)
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS daily_stats (
        stat_date    TEXT PRIMARY KEY,
        total_visits INTEGER DEFAULT 0,
        unique_ips   INTEGER DEFAULT 0,
        updated_at   DATETIME DEFAULT (datetime('now','localtime'))
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS daily_ip_log (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        stat_date TEXT NOT NULL,
        ip        TEXT NOT NULL,
        UNIQUE (stat_date, ip)
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS trace_log (
        id              INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id    INTEGER NOT NULL DEFAULT 1,
        user_id         INTEGER NOT NULL DEFAULT 0,
        action          TEXT NOT NULL,
        target_type     TEXT NOT NULL DEFAULT '',
        target_id       INTEGER NOT NULL DEFAULT 0,
        detail          TEXT,
        ip              TEXT,
        business_table  TEXT DEFAULT NULL,
        business_id     INTEGER DEFAULT NULL,
        snapshot_before TEXT DEFAULT NULL,
        snapshot_after  TEXT DEFAULT NULL,
        operator_id     INTEGER DEFAULT NULL,
        created_at      DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
    )");
    ensureIndex($db, 'trace_log', 'idx_tl_user', '(user_id)');
    ensureIndex($db, 'trace_log', 'idx_tl_action', '(action)');
    ensureIndex($db, 'trace_log', 'idx_tl_target', '(target_type, target_id)');
    ensureIndex($db, 'trace_log', 'idx_tl_time', '(created_at)');
    ensureIndex($db, 'trace_log', 'idx_tl_operator', '(operator_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS external_cache (
        cache_key  TEXT PRIMARY KEY,
        payload    TEXT,
        fetched_at DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
        expires_at DATETIME NOT NULL
    )");
    ensureIndex($db, 'external_cache', 'idx_ec_expires', '(expires_at)');

    $defaults = [
        'site_title'        => 'LCSC 硬件资产管理',
        'site_logo'         => '',
        'notice_content'    => '',
        'notice_show_mode'  => 'once',
        'default_low_stock' => '10',
        'theme_default'     => 'light',
        'session_timeout'   => '0',
        'label_template'    => 'default',
        'label_qr_content'  => 'internal_id',
    ];
    foreach ($defaults as $k => $v) {
        $db->prepare("INSERT OR IGNORE INTO settings (k,v) VALUES (?,?)")->execute([$k, $v]);
        \clearSettingCache($k);
    }

    $existing = (int)$db->query("SELECT COUNT(*) FROM users")->fetchColumn();
    if ($existing === 0 && !defined('INSTALL_MODE')) {
        $hash = \App\Core\PasswordCodec::hashPlainForStorage('admin', 'admin');
        $db->prepare("INSERT INTO users (username,password_hash,role,must_change_pw) VALUES (?,?,?,?)")
           ->execute(['admin', $hash, 'admin', 1]);
    }

    $uploadDir = dirname(__DIR__, 3) . '/uploads';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0755, true);
    }
}
