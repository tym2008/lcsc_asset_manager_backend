<?php
declare(strict_types=1);

namespace App\Core\Schema;

use Throwable;

/** 数据结构定义：物料与分类域（SQLite 3） */
function schemaPart(\PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS platforms (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id  INTEGER NOT NULL DEFAULT 1,
        user_id       INTEGER NOT NULL DEFAULT 1,
        code          TEXT NOT NULL,
        name          TEXT NOT NULL,
        url_template  TEXT DEFAULT '',
        is_default    INTEGER NOT NULL DEFAULT 0,
        platform_type TEXT NOT NULL DEFAULT 'standard',
        UNIQUE (user_id, code)
    )");
    ensureIndex($db, 'platforms', 'idx_plat_user', '(user_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS categories (
        id                  INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id        INTEGER NOT NULL DEFAULT 1,
        user_id             INTEGER NOT NULL,
        parent_id           INTEGER DEFAULT NULL,
        name                TEXT NOT NULL,
        low_stock_threshold INTEGER DEFAULT NULL,
        UNIQUE (user_id, name)
    )");
    ensureIndex($db, 'categories', 'idx_cat_user', '(user_id)');
    ensureIndex($db, 'categories', 'idx_cat_parent', '(parent_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS parts (
        id                  INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id        INTEGER NOT NULL DEFAULT 1,
        user_id             INTEGER NOT NULL,
        platform_id         INTEGER DEFAULT 1,
        internal_id         INTEGER NOT NULL DEFAULT 0,
        platform_part_no    TEXT,
        customer_part_no    TEXT,
        model               TEXT,
        product_name        TEXT,
        product_type        TEXT,
        package             TEXT,
        brand               TEXT,
        unit                TEXT NOT NULL DEFAULT '',
        stock               INTEGER DEFAULT 0,
        damaged             INTEGER DEFAULT 0,
        avg_cost            REAL DEFAULT 0,
        last_purchase_price REAL DEFAULT 0.0,
        price_note          TEXT DEFAULT '',
        cost_dirty          INTEGER DEFAULT 0,
        last_cost_recalc    DATETIME DEFAULT NULL,
        low_stock_threshold INTEGER DEFAULT 10,
        location            TEXT DEFAULT '',
        location_id         INTEGER DEFAULT NULL,
        parameters          TEXT DEFAULT '',
        parameters_text     TEXT DEFAULT '',
        purchase_url        TEXT DEFAULT '',
        datasheet           TEXT DEFAULT '',
        image               TEXT DEFAULT '',
        linked_part_id      INTEGER DEFAULT NULL,
        remark              TEXT,
        alternatives        TEXT DEFAULT NULL,
        status              TEXT NOT NULL DEFAULT 'active',
        create_time         DATETIME DEFAULT (datetime('now','localtime')),
        update_time         DATETIME DEFAULT (datetime('now','localtime')),
        UNIQUE (user_id, platform_id, platform_part_no),
        UNIQUE (user_id, internal_id)
    )");
    ensureIndex($db, 'parts', 'idx_parts_user', '(user_id)');
    ensureIndex($db, 'parts', 'idx_parts_user_stock', '(user_id, stock)');
    ensureIndex($db, 'parts', 'idx_parts_location_id', '(location_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS part_categories (
        part_id     INTEGER NOT NULL,
        category_id INTEGER NOT NULL,
        PRIMARY KEY (part_id, category_id)
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS price_history (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id     INTEGER NOT NULL DEFAULT 1,
        user_id          INTEGER NOT NULL,
        part_id          INTEGER NOT NULL,
        supplier         TEXT DEFAULT '',
        platform         TEXT DEFAULT '',
        source           TEXT DEFAULT NULL,
        platform_part_no TEXT,
        order_no         TEXT,
        unit_price       REAL DEFAULT 0,
        cost_type        TEXT NOT NULL DEFAULT 'purchase',
        qty              INTEGER DEFAULT 0,
        order_time       DATETIME,
        import_time      DATETIME DEFAULT (datetime('now','localtime'))
    )");
    ensureIndex($db, 'price_history', 'idx_ph_part', '(part_id)');
    ensureIndex($db, 'price_history', 'idx_ph_user', '(user_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS stock_log (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id     INTEGER NOT NULL DEFAULT 1,
        user_id          INTEGER NOT NULL,
        part_id          INTEGER,
        location_id      INTEGER DEFAULT NULL,
        platform_part_no TEXT,
        change_type      TEXT NOT NULL,
        qty_change       INTEGER NOT NULL,
        qty_before       INTEGER NOT NULL,
        qty_after        INTEGER NOT NULL,
        unit_cost        REAL DEFAULT 0,
        is_sample        INTEGER NOT NULL DEFAULT 0,
        subtotal         REAL DEFAULT 0,
        source_type      TEXT DEFAULT NULL,
        source_id        INTEGER DEFAULT NULL,
        operator         TEXT DEFAULT NULL,
        ip               TEXT DEFAULT NULL,
        order_time       DATETIME DEFAULT NULL,
        remark           TEXT,
        import_batch     TEXT NOT NULL DEFAULT '',
        operator_id      INTEGER DEFAULT NULL,
        reviewed_at      DATETIME DEFAULT NULL,
        create_time      DATETIME DEFAULT (datetime('now','localtime'))
    )");
    ensureIndex($db, 'stock_log', 'idx_sl_part', '(part_id)');
    ensureIndex($db, 'stock_log', 'idx_sl_user', '(user_id)');
    ensureIndex($db, 'stock_log', 'idx_stock_log_part_created', '(part_id, create_time)');
    ensureIndex($db, 'stock_log', 'idx_import_batch', '(import_batch)');
    ensureIndex($db, 'stock_log', 'idx_sl_operator', '(operator_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS scan_log (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id     INTEGER NOT NULL DEFAULT 1,
        user_id          INTEGER NOT NULL,
        part_id          INTEGER NOT NULL,
        platform_part_no TEXT,
        scan_type        TEXT DEFAULT 'out',
        qty              INTEGER DEFAULT 1,
        qty_before       INTEGER DEFAULT 0,
        qty_after        INTEGER DEFAULT 0,
        remark           TEXT DEFAULT '',
        operator_id      INTEGER DEFAULT NULL,
        created_at       DATETIME DEFAULT (datetime('now','localtime'))
    )");
    ensureIndex($db, 'scan_log', 'idx_scl_user', '(user_id)');
    ensureIndex($db, 'scan_log', 'idx_scl_part', '(part_id)');
    ensureIndex($db, 'scan_log', 'idx_scl_operator', '(operator_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS api_keys (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id INTEGER NOT NULL DEFAULT 1,
        user_id      INTEGER NOT NULL,
        api_key      TEXT NOT NULL UNIQUE,
        name         TEXT NOT NULL,
        scope        TEXT,
        permissions  TEXT,
        last_used    DATETIME DEFAULT NULL,
        expires_at   DATETIME DEFAULT NULL,
        last_used_ip TEXT DEFAULT NULL,
        created_at   DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
    )");
    ensureIndex($db, 'api_keys', 'idx_ak_user', '(user_id)');
    ensureIndex($db, 'api_keys', 'idx_ak_key', '(api_key)');

    $db->exec("CREATE TABLE IF NOT EXISTS attachments (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id INTEGER NOT NULL DEFAULT 1,
        user_id      INTEGER NOT NULL,
        target_type  TEXT NOT NULL DEFAULT 'part',
        target_id    INTEGER DEFAULT NULL,
        part_id      INTEGER NOT NULL,
        filename     TEXT NOT NULL,
        filepath     TEXT NOT NULL,
        filetype     TEXT NOT NULL DEFAULT 'image',
        filesize     INTEGER NOT NULL DEFAULT 0,
        created_at   DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
    )");
    ensureIndex($db, 'attachments', 'idx_att_part', '(part_id)');
    ensureIndex($db, 'attachments', 'idx_att_user', '(user_id)');
    ensureIndex($db, 'attachments', 'idx_att_target', '(target_type, target_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS workspaces (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        name         TEXT NOT NULL DEFAULT '默认工作空间',
        type         TEXT NOT NULL DEFAULT 'personal',
        created_time DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
    )");
    if ((int)$db->query("SELECT COUNT(*) FROM workspaces")->fetchColumn() === 0) {
        $db->exec("INSERT INTO workspaces (name, type) VALUES ('默认工作空间', 'personal')");
    }

    if ((int)$db->query("SELECT COUNT(*) FROM platforms")->fetchColumn() === 0) {
        $db->exec("INSERT INTO platforms (user_id,code,name,url_template,is_default,platform_type) VALUES
            (1,'lcsc','立创商城','https://so.szlcsc.com/global.html?k={part_no}',1,'standard'),
            (1,'other','散货渠道','',0,'loose')");
    }
}
