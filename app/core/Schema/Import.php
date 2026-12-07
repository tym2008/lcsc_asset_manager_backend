<?php
declare(strict_types=1);

namespace App\Core\Schema;

use Throwable;

/** 数据结构定义：导入中间层域（SQLite 3） */
function schemaImport(\PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS import_history (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id     INTEGER NOT NULL DEFAULT 1,
        user_id          INTEGER NOT NULL,
        order_no         TEXT NOT NULL,
        platform_part_no TEXT NOT NULL,
        import_time      DATETIME DEFAULT (datetime('now','localtime')),
        UNIQUE (user_id, order_no, platform_part_no)
    )");
    ensureIndex($db, 'import_history', 'idx_imphist_user_ws', '(user_id, workspace_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS imported_files (
        id             INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id   INTEGER NOT NULL DEFAULT 1,
        user_id        INTEGER NOT NULL,
        file_name      TEXT NOT NULL DEFAULT '',
        platform       TEXT DEFAULT '',
        total_rows     INTEGER DEFAULT 0,
        inserted       INTEGER DEFAULT 0,
        updated        INTEGER DEFAULT 0,
        skipped        INTEGER DEFAULT 0,
        errors         INTEGER DEFAULT 0,
        import_id      TEXT NOT NULL DEFAULT '',
        status         TEXT NOT NULL DEFAULT 'done',
        template_id    INTEGER NOT NULL DEFAULT 0,
        import_mode    TEXT NOT NULL DEFAULT 'stock',
        is_sample      INTEGER NOT NULL DEFAULT 0,
        file_path      TEXT NOT NULL DEFAULT '',
        operator       INTEGER NOT NULL DEFAULT 0,
        rolled_back_at DATETIME DEFAULT NULL,
        rolled_back_by INTEGER NOT NULL DEFAULT 0,
        created_at     DATETIME DEFAULT (datetime('now','localtime'))
    )");
    ensureIndex($db, 'imported_files', 'idx_impfiles_user', '(user_id)');
    ensureIndex($db, 'imported_files', 'idx_impfiles_user_ws', '(user_id, workspace_id, id)');

    $db->exec("CREATE TABLE IF NOT EXISTS import_errors (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id INTEGER NOT NULL DEFAULT 1,
        user_id      INTEGER NOT NULL,
        import_id    TEXT NOT NULL,
        row_num      INTEGER,
        raw_data     TEXT,
        reason       TEXT,
        created_at   DATETIME DEFAULT (datetime('now','localtime'))
    )");
    ensureIndex($db, 'import_errors', 'idx_ie_import', '(import_id)');
    ensureIndex($db, 'import_errors', 'idx_ie_user', '(user_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS import_document (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id INTEGER NOT NULL DEFAULT 1,
        filename     TEXT NOT NULL,
        source_type  TEXT DEFAULT NULL,
        hash         TEXT DEFAULT NULL,
        upload_time  DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
        status       TEXT NOT NULL DEFAULT 'uploaded',
        file_path    TEXT NOT NULL DEFAULT '',
        created_time DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
    )");
    ensureIndex($db, 'import_document', 'idx_id_ws', '(workspace_id)');
    ensureIndex($db, 'import_document', 'idx_id_hash', '(hash)');
    ensureIndex($db, 'import_document', 'idx_impdoc_created', '(created_time)');

    $db->exec("CREATE TABLE IF NOT EXISTS import_raw_data (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        document_id   INTEGER NOT NULL,
        row_number    INTEGER NOT NULL,
        column_number INTEGER NOT NULL DEFAULT 0,
        value         TEXT,
        created_time  DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
    )");
    ensureIndex($db, 'import_raw_data', 'idx_ird_doc', '(document_id)');
    ensureIndex($db, 'import_raw_data', 'idx_ird_row', '(document_id, row_number)');
    ensureIndex($db, 'import_raw_data', 'idx_ird_created', '(created_time)');

    $db->exec("CREATE TABLE IF NOT EXISTS import_mapping (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id  INTEGER NOT NULL DEFAULT 1,
        document_id   INTEGER DEFAULT NULL,
        source_type   TEXT NOT NULL,
        source_column TEXT NOT NULL,
        source_header TEXT DEFAULT '',
        target_field  TEXT NOT NULL,
        confidence    REAL DEFAULT 1.0,
        match_rule    TEXT DEFAULT '',
        is_manual     INTEGER NOT NULL DEFAULT 0,
        created_time  DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
    )");
    ensureIndex($db, 'import_mapping', 'idx_im_doc', '(document_id)');
    ensureIndex($db, 'import_mapping', 'idx_im_source', '(source_type)');
    ensureIndex($db, 'import_mapping', 'idx_im_ws', '(workspace_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS field_keywords (
        id             INTEGER PRIMARY KEY AUTOINCREMENT,
        standard_field TEXT NOT NULL,
        keyword        TEXT NOT NULL,
        language       TEXT NOT NULL DEFAULT 'auto',
        priority       INTEGER NOT NULL DEFAULT 0,
        created_time   DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
        UNIQUE (standard_field, keyword)
    )");
    ensureIndex($db, 'field_keywords', 'idx_fk_field', '(standard_field)');

    try {
        $legacyKw = (int)$db->query("SELECT COUNT(*) FROM field_keywords WHERE standard_field IN ('part_number','category','description','value','supplier')")->fetchColumn();
        $canonKw  = (int)$db->query("SELECT COUNT(*) FROM field_keywords WHERE standard_field='platform_part_no' AND keyword='商品编号'")->fetchColumn();
        if ($legacyKw > 0 || $canonKw === 0) {
            \App\Helper\Parser\FieldRegistry::seedKeywords($db);
        }
    } catch (Throwable $e) {}

    $db->exec("CREATE TABLE IF NOT EXISTS system_meta (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        database_version TEXT NOT NULL,
        created_time     DATETIME DEFAULT (datetime('now','localtime')),
        updated_time     DATETIME DEFAULT (datetime('now','localtime'))
    )");

    $metaCount = (int)$db->query("SELECT COUNT(*) FROM system_meta")->fetchColumn();
    if ($metaCount === 0) {
        $db->prepare("INSERT INTO system_meta (database_version) VALUES (?)")->execute([DATABASE_VERSION]);
    } else {
        $db->prepare("UPDATE system_meta SET database_version = ?, updated_time = datetime('now','localtime') WHERE id = (SELECT id FROM system_meta ORDER BY id DESC LIMIT 1)")
           ->execute([DATABASE_VERSION]);
    }

    $db->exec("CREATE TABLE IF NOT EXISTS normalized_import_items (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id     INTEGER NOT NULL DEFAULT 1,
        document_id      INTEGER NOT NULL,
        row_number       INTEGER NOT NULL,
        part_number      TEXT DEFAULT '',
        name             TEXT DEFAULT '',
        brand            TEXT DEFAULT '',
        package          TEXT DEFAULT '',
        quantity         INTEGER DEFAULT 0,
        unit_price       REAL DEFAULT 0,
        parameters_text  TEXT DEFAULT '',
        category_name    TEXT DEFAULT '',
        location_name    TEXT DEFAULT '',
        description      TEXT,
        reference        TEXT DEFAULT '',
        order_no         TEXT DEFAULT '',
        supplier         TEXT DEFAULT '',
        match_status     TEXT NOT NULL DEFAULT 'pending',
        matched_part_id  INTEGER DEFAULT NULL,
        match_confidence REAL DEFAULT 0,
        match_rule       TEXT DEFAULT '',
        user_confirmed   INTEGER NOT NULL DEFAULT 0,
        raw_data_json    TEXT,
        created_time     DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
        UNIQUE (document_id, row_number)
    )");
    ensureIndex($db, 'normalized_import_items', 'idx_nii_doc', '(document_id)');
    ensureIndex($db, 'normalized_import_items', 'idx_nii_ws', '(workspace_id)');
    ensureIndex($db, 'normalized_import_items', 'idx_nii_match', '(match_status)');
    ensureIndex($db, 'normalized_import_items', 'idx_nii_part', '(matched_part_id)');
    ensureIndex($db, 'normalized_import_items', 'idx_nii_created', '(created_time)');

    $db->exec("CREATE TABLE IF NOT EXISTS user_mapping_rules (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id  INTEGER NOT NULL DEFAULT 1,
        source_type   TEXT NOT NULL,
        source_column TEXT NOT NULL,
        target_field  TEXT NOT NULL,
        hit_count     INTEGER NOT NULL DEFAULT 0,
        created_time  DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
        updated_time  DATETIME DEFAULT (datetime('now','localtime')),
        UNIQUE (workspace_id, source_type, source_column)
    )");
    ensureIndex($db, 'user_mapping_rules', 'idx_umr_ws', '(workspace_id)');
    ensureIndex($db, 'user_mapping_rules', 'idx_umr_src', '(source_type)');

    $db->exec("CREATE TABLE IF NOT EXISTS import_template (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        workspace_id  INTEGER NOT NULL DEFAULT 1,
        platform_id   INTEGER NOT NULL,
        platform_code TEXT NOT NULL DEFAULT '',
        profiles_json TEXT,
        is_builtin    INTEGER NOT NULL DEFAULT 0,
        revision      INTEGER NOT NULL DEFAULT 1,
        updated_by    INTEGER NOT NULL DEFAULT 0,
        created_time  DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
        updated_time  DATETIME DEFAULT (datetime('now','localtime')),
        UNIQUE (workspace_id, platform_id)
    )");
    ensureIndex($db, 'import_template', 'idx_it_ws', '(workspace_id)');

    $db->exec("CREATE TABLE IF NOT EXISTS import_batch_rows (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        batch_id     INTEGER NOT NULL,
        row_num      INTEGER NOT NULL DEFAULT 0,
        part_id      INTEGER NOT NULL DEFAULT 0,
        action       TEXT NOT NULL DEFAULT '',
        qty_change   INTEGER NOT NULL DEFAULT 0,
        qty_before   INTEGER NOT NULL DEFAULT 0,
        qty_after    INTEGER NOT NULL DEFAULT 0,
        stock_log_id INTEGER NOT NULL DEFAULT 0,
        payload_json TEXT,
        processed    INTEGER NOT NULL DEFAULT 0,
        undone       INTEGER NOT NULL DEFAULT 0,
        raw_data     TEXT DEFAULT '',
        claimed_at   DATETIME DEFAULT NULL,
        reason       TEXT NOT NULL DEFAULT '',
        created_at   DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
    )");
    ensureIndex($db, 'import_batch_rows', 'idx_ibr_proc', '(batch_id, processed)');
    ensureIndex($db, 'import_batch_rows', 'idx_ibr_act', '(batch_id, action)');
    ensureIndex($db, 'import_batch_rows', 'idx_ibr_part', '(part_id)');
    ensureIndex($db, 'import_batch_rows', 'idx_batch_claimed', '(batch_id, processed, claimed_at)');

    try {
        $cutoff = date('Y-m-d H:i:s', time() - 7 * 86400);
        $db->prepare("DELETE FROM normalized_import_items WHERE created_time < ? AND user_confirmed = 1")->execute([$cutoff]);
        $db->prepare("DELETE FROM import_raw_data WHERE created_time < ?")->execute([$cutoff]);
        $db->prepare("DELETE FROM import_mapping WHERE created_time < ?")->execute([$cutoff]);
    } catch (Throwable $e) {}
}
