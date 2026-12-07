<?php
declare(strict_types=1);

namespace App\Core\Schema;

/** 数据结构定义：溯源与治理域（SQLite 3） */
function schemaAudit(\PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS migration_history (
        id             INTEGER PRIMARY KEY AUTOINCREMENT,
        source_version TEXT NOT NULL,
        target_version TEXT NOT NULL,
        file_name      TEXT DEFAULT '',
        status         TEXT NOT NULL DEFAULT 'pending',
        start_time     DATETIME DEFAULT (datetime('now','localtime')),
        end_time       DATETIME DEFAULT NULL,
        operator       TEXT DEFAULT 'system',
        result         TEXT
    )");
    ensureIndex($db, 'migration_history', 'idx_mh_status', '(status)');

    $db->exec("CREATE TABLE IF NOT EXISTS order_meta (
        id              INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id    INTEGER NOT NULL DEFAULT 1,
        user_id         INTEGER NOT NULL,
        operator_id     INTEGER DEFAULT NULL,
        platform_id     INTEGER NOT NULL DEFAULT 0,
        platform_code   TEXT DEFAULT '',
        order_no        TEXT NOT NULL,
        order_status    TEXT DEFAULT '',
        receiver        TEXT DEFAULT '',
        customer_rep    TEXT DEFAULT '',
        ship_date       TEXT DEFAULT '',
        express_company TEXT DEFAULT '',
        express_no      TEXT DEFAULT '',
        sign_date       TEXT DEFAULT '',
        invoice_no      TEXT DEFAULT '',
        invoice_time    TEXT DEFAULT '',
        origin_order_no TEXT DEFAULT '',
        bom_flag        TEXT DEFAULT '',
        contract_no     TEXT DEFAULT '',
        created_time    DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
        updated_time    DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
        UNIQUE (user_id, workspace_id, platform_id, order_no)
    )");
    ensureIndex($db, 'order_meta', 'idx_om_ws', '(workspace_id)');
    ensureIndex($db, 'order_meta', 'idx_om_order', '(order_no)');

    $db->exec("CREATE TABLE IF NOT EXISTS order_meta_ext (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id  INTEGER NOT NULL DEFAULT 1,
        user_id       INTEGER NOT NULL,
        order_meta_id INTEGER NOT NULL,
        field_key     TEXT NOT NULL,
        field_value   TEXT,
        created_time  DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
        updated_time  DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
        UNIQUE (order_meta_id, field_key)
    )");
    ensureIndex($db, 'order_meta_ext', 'idx_ome_ws', '(workspace_id)');
    ensureIndex($db, 'order_meta_ext', 'idx_ome_user', '(user_id)');
    ensureIndex($db, 'order_meta_ext', 'idx_ome_field', '(field_key)');

    $db->exec("CREATE TABLE IF NOT EXISTS deprecated_fields (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        table_name       TEXT NOT NULL,
        column_name      TEXT NOT NULL,
        deprecated_since TEXT NOT NULL,
        replacement      TEXT DEFAULT '',
        reason           TEXT DEFAULT '',
        can_delete       INTEGER NOT NULL DEFAULT 0,
        marked_time      DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
        UNIQUE (table_name, column_name)
    )");
    ensureIndex($db, 'deprecated_fields', 'idx_df_can_del', '(can_delete)');
}
