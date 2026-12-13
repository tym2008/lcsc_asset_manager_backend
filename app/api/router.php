<?php
declare(strict_types=1);

/** 统一 API 路由入口（前后端分离无状态入口） */

$GLOBALS['__lcsc_api_mode'] = true;

require_once __DIR__ . '/../core/Cors.php';
require_once __DIR__ . '/../core/Response.php';
\App\Core\Cors::handle();

$action = (string)($_GET['action'] ?? ($_POST['action'] ?? ''));
if ($action === '' || !str_contains($action, '.')) {
    \App\Core\Response::error('缺少 action 参数（格式：action=module.method）', 400);
}

[$module, $method] = explode('.', $action, 2);
$module = strtolower(trim($module));
$method = strtolower(trim($method));

// ── 公开路由（安装检测 / 登录 / 站点元信息）──
$publicActions = [
    'auth.ping',
    'auth.site_info',
    'auth.login',
    'install.status',
    'install.check_env',
    'install.test_db',
    'install.run',
];

if (in_array("{$module}.{$method}", $publicActions, true)) {
    // 若为 JSON 请求体且尚未加载 config.php，提前解析 $_POST
    $ct = (string)($_SERVER['CONTENT_TYPE'] ?? '');
    if (stripos($ct, 'application/json') !== false && empty($_POST)) {
        $raw = file_get_contents('php://input');
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $k => $v) {
                    $_POST[$k] = $v;
                }
            }
        }
    }

    if ($module === 'install') {
        if (!defined('INSTALL_MODE')) {
            define('INSTALL_MODE', true);
        }
        require_once __DIR__ . '/InstallRoutes.php';
        \App\Api\InstallRoutes::handlePublic($method);
        exit;
    }

    if ($module === 'auth') {
        if ($method === 'ping' || $method === 'site_info') {
            if (!defined('INSTALL_MODE')) {
                define('INSTALL_MODE', true);
            }
        }
        $root = dirname(__DIR__, 2);
        if (file_exists($root . '/config.db.php') && file_exists($root . '/.installed')) {
            require_once $root . '/config.php';
        } elseif ($method === 'site_info' || $method === 'ping') {
            require_once __DIR__ . '/../core/Edition.php';
            require_once __DIR__ . '/../core/TokenAuth.php';
        }
        require_once __DIR__ . '/AuthRoutes.php';
        \App\Api\AuthRoutes::handlePublic($method);
        exit;
    }
}

require_once __DIR__ . '/../../config.php';

use App\Core\Middleware;

require_once __DIR__ . '/../../modules/inventory/Service/PartManager.php';

// ── 统一前置守卫（Bearer Token + API Key + Session 兜底） ──
$guardResult = Middleware::apiGuard();
$user       = $guardResult['user'];
$apiKeyInfo = $guardResult['apiKeyInfo'];

$routes = [
    'auth'      => [\App\Api\AuthRoutes::class, 'handle'],
    'dashboard' => [\App\Api\DashboardRoutes::class, 'handle'],
    'scan'      => [\App\Api\ScanRoutes::class, 'handle'],
    'system'    => [\App\Api\SystemRoutes::class, 'handle'],
    'parts'     => [\App\Api\PartsRoutes::class, 'handle'],
    'apikey'    => [\App\Api\ApiKeyRoutes::class, 'handle'],
    'category'  => [\App\Api\CategoryRoutes::class, 'handle'],
    'location'  => [\App\Api\LocationRoutes::class, 'handle'],
    'platform'  => [\App\Api\PlatformRoutes::class, 'handle'],
    'log'       => [\App\Api\LogRoutes::class, 'handle'],
    'stock'     => [\App\Api\StockRoutes::class, 'handle'],
    'bom'       => [\App\Api\BomRoutes::class, 'handle'],
    'admin'     => [\App\Api\AdminRoutes::class, 'handle'],
    'export'    => [\App\Api\ExportRoutes::class, 'handle'],
    'asset'     => [\App\Api\AssetRoutes::class, 'handle'],
    'backup'    => [\App\Api\BackupRoutes::class, 'handle'],
    'detail'    => [\App\Api\DetailRoutes::class, 'handle'],
    'import'    => [\App\Api\ImportRoutes::class, 'handle'],
    'alt'       => [\App\Api\AlternativeRoutes::class, 'handle'],
    'pending'   => [\App\Api\PendingRoutes::class, 'handle'],
    'health'    => [\App\Api\HealthRoutes::class, 'handle'],
    'account'   => [\App\Api\AccountRoutes::class, 'handle'],
    'external'  => [\App\Api\ExternalRoutes::class, 'handle'],
    'migration' => [\App\Api\MigrationRoutes::class, 'handle'],
    'update'    => [\App\Api\UpdateRoutes::class, 'handle'],
];

/** API Key scope → 模块映射 */
const API_KEY_SCOPE_MAP = [
    'auth'      => 'read_part',
    'dashboard' => 'read_part',
    'scan'      => 'write_stock',
    'system'    => 'read_part',
    'parts'     => 'read_part',
    'apikey'    => 'manage_api',
    'category'  => 'manage_category',
    'location'  => 'read_part',
    'platform'  => 'manage_platform',
    'log'       => 'read_stock',
    'stock'     => 'write_stock',
    'bom'       => 'read_part',
    'admin'     => 'admin',
    'export'    => 'read_stock',
    'asset'     => 'read_part',
    'backup'    => 'admin',
    'detail'    => 'read_part',
    'import'    => 'write_part',
    'alt'       => 'read_part',
    'pending'   => 'read_part',
    'health'    => 'read_part',
    'account'   => 'admin',
    'external'  => 'read_part',
    'migration' => 'admin',
    'update'    => 'admin',
];

if (!isset($routes[$module])) {
    \App\Core\Response::error('未知模块：' . $module, 404);
    exit;
}

/** API Key scope 校验（细分到 module.method，防 read_part 权限误放行写/删操作） */
function resolveRequiredApiKeyScope(string $module, string $method): ?string
{
    $readOnlyByModule = [
        'parts'  => ['bootstrap', 'list', 'stats', 'detail', 'lcsc_lookup', 'alt_lookup', 'cost_summary', 'edit_detail', 'search_paged', 'alt_search', 'location_options', 'advanced_search', 'duplicate_groups'],
        'asset'  => ['logs', 'stats', 'charts', 'filter_options', 'value', 'category_dist', 'top_high', 'stale', 'warnings', 'thumb'],
        'bom'    => ['overview', 'export_items_csv', 'projects', 'shortage', 'items', 'cost_summary', 'list_versions', 'shortage_csv', 'diff_versions', 'project_detail', 'version_detail'],
        'health' => ['summary', 'detail'],
        'stock'  => ['export_checklist', 'stale_export', 'order_detail', 'review_list', 'session_list', 'session_detail', 'order_columns'],
        'system' => ['export_overview', 'export_download', 'pending_summary', 'print_data', 'label_config_get', 'receipt_config_get'],
    ];
    if (isset($readOnlyByModule[$module])) {
        $isRead = in_array($method, $readOnlyByModule[$module], true);
        return match ($module) {
            'stock' => $isRead ? 'read_stock' : 'write_stock',
            default => $isRead ? 'read_part' : 'write_part',
        };
    }
    return API_KEY_SCOPE_MAP[$module] ?? null;
}

/** API Key scope 校验（未携带 API Key 时为 null，直接放行） */
function assertApiKeyScope(string $module, string $method, ?array $apiKeyInfo): void
{
    if (empty($apiKeyInfo)) return;
    $requiredScope = resolveRequiredApiKeyScope($module, $method);
    if ($requiredScope === null) return;

    $scope = json_decode($apiKeyInfo['scope'] ?? '[]', true);
    if (!is_array($scope)) $scope = array_map('trim', explode(',', (string)($apiKeyInfo['scope'] ?? '')));
    if (!in_array($requiredScope, $scope, true)) {
        http_response_code(403);
        jsonError('API Key缺少权限: ' . $requiredScope, 403);
        exit;
    }
}

assertApiKeyScope($module, $method, $apiKeyInfo);

// ── 封印态拦截（P1 独立迁移页）：待迁移时，非 migration.* / auth.* 接口一律 403 ──
if (!in_array($module, ['migration', 'auth'], true) && \App\Core\Migration\MigrationGate::pending(\getDB())) {
    \App\Core\Response::error('数据库待迁移，请先完成迁移', 403, ['migration_pending' => true]);
}

dispatchRoute($routes[$module], $method, $user);
exit;

function dispatchRoute(array $route, string $method, array $user): void {
    [$class, $handler] = $route;
    try {
        $class::$handler($method, $user);
    } catch (\PartException $e) {
        \App\Core\Response::error($e->getMessage(), $e->errCode);
    } catch (\Throwable $e) {
        \App\Core\Response::error($e->getMessage(), 500);
    }
}
