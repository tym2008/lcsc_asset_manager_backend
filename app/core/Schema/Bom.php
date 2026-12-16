<?php
declare(strict_types=1);

namespace App\Core\Schema;

/** 数据结构定义：BOM 与替代料域（SQLite 3） */
function schemaBom(\PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS bom_projects (
        id                 INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id       INTEGER NOT NULL DEFAULT 1,
        user_id            INTEGER NOT NULL,
        name               TEXT NOT NULL,
        description        TEXT DEFAULT '',
        current_version_id INTEGER DEFAULT NULL,
        version_managed    INTEGER NOT NULL DEFAULT 1,
        start_version      TEXT NOT NULL DEFAULT 'V1.0',
        plat_id            INTEGER DEFAULT 1,
        profit_margin      REAL DEFAULT 0,
        project_type       TEXT NOT NULL DEFAULT 'bom',
        status             TEXT NOT NULL DEFAULT 'draft',
        priority           INTEGER NOT NULL DEFAULT 0,
        created_at         DATETIME DEFAULT (datetime('now','localtime')),
        updated_at         DATETIME DEFAULT (datetime('now','localtime'))
    )");
    ensureColumn($db, 'bom_projects', 'default_copies', 'INTEGER NOT NULL DEFAULT 1');
    ensureIndex($db, 'bom_projects', 'idx_bp_user', '(user_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS bom_items (
        id                 INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id       INTEGER NOT NULL DEFAULT 1,
        customer_part_no   TEXT DEFAULT '',
        is_incomplete_part INTEGER DEFAULT 0,
        project_id         INTEGER NOT NULL,
        version_id         INTEGER DEFAULT NULL,
        part_id            INTEGER DEFAULT NULL,
        platform_part_no   TEXT,
        model              TEXT,
        qty                INTEGER NOT NULL DEFAULT 1,
        reference          TEXT DEFAULT '',
        remark             TEXT DEFAULT '',
        pending_json       TEXT DEFAULT NULL,
        matched            INTEGER DEFAULT 0,
        sort_order         INTEGER DEFAULT 0
    )");
    ensureColumn($db, 'bom_items', 'total_qty_override', 'INTEGER DEFAULT NULL');
    ensureIndex($db, 'bom_items', 'idx_bi_project', '(project_id)');
    ensureIndex($db, 'bom_items', 'idx_bi_version', '(version_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS bom_exports (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id      INTEGER NOT NULL,
        file_name    TEXT NOT NULL,
        total_rows   INTEGER DEFAULT 0,
        matched      INTEGER DEFAULT 0,
        not_found    INTEGER DEFAULT 0,
        insufficient INTEGER DEFAULT 0,
        total_qty    INTEGER DEFAULT 0,
        created_at   DATETIME DEFAULT (datetime('now','localtime'))
    )");
    ensureIndex($db, 'bom_exports', 'idx_be_user', '(user_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS part_alternatives (
        id                 INTEGER PRIMARY KEY AUTOINCREMENT,
        source_part_id     INTEGER NOT NULL,
        target_part_id     INTEGER NOT NULL,
        level              TEXT NOT NULL DEFAULT 'full',
        compatibility_rule TEXT DEFAULT NULL,
        priority           INTEGER NOT NULL DEFAULT 0,
        status             TEXT NOT NULL DEFAULT 'confirmed',
        confirmed_at       DATETIME DEFAULT NULL,
        remark             TEXT DEFAULT '',
        created_time       DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
        UNIQUE (source_part_id, target_part_id)
    )");
    ensureIndex($db, 'part_alternatives', 'idx_pa_source', '(source_part_id)');
    ensureIndex($db, 'part_alternatives', 'idx_pa_target', '(target_part_id)');
    ensureIndex($db, 'part_alternatives', 'idx_pa_status', '(status)');
    ensureIndex($db, 'part_alternatives', 'idx_pa_priority', '(source_part_id, priority)');

    $db->exec("CREATE TABLE IF NOT EXISTS bom_versions (
        id              INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id    INTEGER NOT NULL DEFAULT 1,
        project_id      INTEGER NOT NULL,
        version         TEXT NOT NULL DEFAULT '1.0',
        status          TEXT NOT NULL DEFAULT 'draft',
        base_version_id INTEGER DEFAULT NULL,
        created_by      INTEGER DEFAULT NULL,
        released_at     DATETIME DEFAULT NULL,
        released_by     INTEGER DEFAULT NULL,
        change_note     TEXT DEFAULT '',
        description     TEXT DEFAULT '',
        created_time    DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
    )");
    ensureIndex($db, 'bom_versions', 'idx_bv_project', '(project_id)');
    ensureIndex($db, 'bom_versions', 'idx_bv_ws', '(workspace_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS pending_items (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        part_id     INTEGER NOT NULL,
        reason      TEXT NOT NULL,
        detail      TEXT DEFAULT NULL,
        status      TEXT NOT NULL DEFAULT 'pending',
        created_at  DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
        resolved_at DATETIME DEFAULT NULL,
        UNIQUE (part_id, reason)
    )");
    ensureIndex($db, 'pending_items', 'idx_pi_status', '(status)');
    ensureIndex($db, 'pending_items', 'idx_pi_reason', '(reason)');
}
