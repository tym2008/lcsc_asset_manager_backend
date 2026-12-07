<?php
declare(strict_types=1);

namespace App\Core\Schema;

/** 数据结构归一化：workspace_id 列归一（SQLite 3） */
function schemaWorkspaceIsolation(\PDO $db): void
{
    $tables = [
        'parts', 'categories', 'platforms', 'stock_log', 'scan_log',
        'bom_projects', 'bom_items', 'price_history', 'trace_log', 'attachments',
        'import_history', 'imported_files', 'import_errors', 'backup_log', 'api_keys',
    ];
    foreach ($tables as $tbl) {
        ensureColumn($db, $tbl, 'workspace_id', 'INTEGER NOT NULL DEFAULT 1');
        ensureIndex($db, $tbl, "idx_{$tbl}_ws", '(workspace_id)');
    }
    ensureColumn($db, 'users', 'workspace_id', 'INTEGER NOT NULL DEFAULT 1');
    ensureIndex($db, 'users', 'idx_users_ws', '(workspace_id)');
}
