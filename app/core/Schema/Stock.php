<?php
declare(strict_types=1);

namespace App\Core\Schema;

/** 数据结构定义：库存与盘点域（SQLite 3） */
function schemaStock(\PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS backup_log (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id INTEGER NOT NULL DEFAULT 1,
        user_id      INTEGER NOT NULL,
        file_name    TEXT,
        file_size    INTEGER DEFAULT 0,
        action       TEXT DEFAULT 'backup',
        created_at   DATETIME DEFAULT (datetime('now','localtime'))
    )");
    ensureIndex($db, 'backup_log', 'idx_bl_user', '(user_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS locations (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id INTEGER NOT NULL DEFAULT 1,
        name         TEXT NOT NULL,
        type         TEXT NOT NULL DEFAULT 'shelf',
        parent_id    INTEGER DEFAULT NULL,
        description  TEXT DEFAULT '',
        created_time DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
    )");
    ensureIndex($db, 'locations', 'idx_loc_ws', '(workspace_id)');
    ensureIndex($db, 'locations', 'idx_loc_parent', '(parent_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS stock (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id INTEGER NOT NULL DEFAULT 1,
        part_id     INTEGER NOT NULL,
        location_id INTEGER DEFAULT NULL,
        quantity    INTEGER NOT NULL DEFAULT 0,
        damaged     INTEGER NOT NULL DEFAULT 0,
        update_time DATETIME DEFAULT (datetime('now','localtime')),
        UNIQUE (part_id, location_id)
    )");
    ensureIndex($db, 'stock', 'idx_stk_ws', '(workspace_id)');
    ensureIndex($db, 'stock', 'idx_stk_part', '(part_id)');
    ensureIndex($db, 'stock', 'idx_stk_loc', '(location_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS check_sessions (
        id             INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id   INTEGER NOT NULL DEFAULT 1,
        user_id        INTEGER NOT NULL,
        title          TEXT NOT NULL DEFAULT '',
        scope_json     TEXT DEFAULT NULL,
        status         TEXT NOT NULL DEFAULT 'counting',
        total_items    INTEGER NOT NULL DEFAULT 0,
        counted_items  INTEGER NOT NULL DEFAULT 0,
        diff_items     INTEGER NOT NULL DEFAULT 0,
        adjusted_items INTEGER NOT NULL DEFAULT 0,
        remark         TEXT DEFAULT '',
        create_time    DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
        confirm_time   DATETIME DEFAULT NULL,
        confirm_uid    INTEGER DEFAULT NULL
    )");
    ensureIndex($db, 'check_sessions', 'idx_cs_ws', '(workspace_id)');
    ensureIndex($db, 'check_sessions', 'idx_cs_user', '(user_id)');
    ensureIndex($db, 'check_sessions', 'idx_cs_status', '(status)');

    $db->exec("CREATE TABLE IF NOT EXISTS check_session_items (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        session_id   INTEGER NOT NULL,
        part_id      INTEGER NOT NULL,
        snapshot_qty INTEGER NOT NULL DEFAULT 0,
        counted_qty  INTEGER DEFAULT NULL,
        item_status  TEXT NOT NULL DEFAULT 'pending',
        diff         INTEGER NOT NULL DEFAULT 0,
        remark       TEXT DEFAULT '',
        count_time   DATETIME DEFAULT NULL
    )");
    ensureIndex($db, 'check_session_items', 'idx_csi_session', '(session_id)');
    ensureIndex($db, 'check_session_items', 'idx_csi_part', '(part_id)');
}
