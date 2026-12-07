<?php
declare(strict_types=1);

namespace App\Api;

use App\Core\Edition;
use App\Core\PasswordCodec;
use App\Core\Response;
use App\Core\TokenAuth;

/**
 * AuthRoutes — 身份认证、站点信息与会话上下文 API
 */
final class AuthRoutes
{
    /** 公开接口（无需登录） */
    public static function handlePublic(string $method): void
    {
        switch ($method) {
            case 'ping':
                Response::ok([
                    'status'  => 'ok',
                    'version' => defined('APP_VERSION') ? APP_VERSION : '1.2.0',
                    'time'    => time(),
                ]);
                break;

            case 'site_info':
                self::handleSiteInfo();
                break;

            case 'login':
                self::handleLogin();
                break;

            default:
                Response::error('未知 auth 公开方法：' . $method, 404);
        }
    }

    /** 需登录接口 */
    public static function handle(string $method, array $user): void
    {
        switch ($method) {
            case 'me':
                self::handleMe($user);
                break;

            case 'refresh':
                self::handleRefresh($user);
                break;

            case 'logout':
                \traceLog((int)$user['id'], 'logout', 'user', (int)$user['id'], '用户退出登录');
                Response::ok(['logged_out' => true], '已退出登录');
                break;

            default:
                Response::error('未知 auth 方法：' . $method, 404);
        }
    }

    /** GET auth.site_info — 登录前读取安装状态与站点外观 */
    private static function handleSiteInfo(): void
    {
        $root = dirname(__DIR__, 2);
        $installed = file_exists($root . '/.installed') && file_exists($root . '/config.db.php');
        $ver = defined('APP_VERSION') ? APP_VERSION : '1.2.0';

        if (!$installed) {
            Response::ok([
                'installed'   => false,
                'app_version' => $ver,
            ]);
            return;
        }

        if (!defined('INSTALL_MODE')) {
            define('INSTALL_MODE', true);
        }
        require_once $root . '/config.php';

        try {
            \initDB();
            $siteTitle = \getSetting('site_title', 'LCSC 硬件资产管理');
            $siteLogo  = \getSetting('site_logo', '');
            $theme     = \getSetting('theme_default', 'light');
            $edition   = \getEdition();
            Response::ok([
                'installed'     => true,
                'app_version'   => $ver,
                'site_title'    => $siteTitle,
                'site_logo'     => $siteLogo,
                'theme_default' => $theme,
                'edition'       => $edition,
                'edition_name'  => Edition::displayName(),
            ]);
        } catch (\Throwable $e) {
            Response::ok([
                'installed'   => false,
                'app_version' => $ver,
                'db_error'    => $e->getMessage(),
            ]);
        }
    }

    /** POST auth.login — 账号密码登录并签发 Bearer Token */
    private static function handleLogin(): void
    {
        $root = dirname(__DIR__, 2);
        $installed = file_exists($root . '/.installed') && file_exists($root . '/config.db.php');
        if (!$installed) {
            Response::error('系统尚未安装，请先完成安装向导', 503, ['installed' => false]);
        }

        require_once $root . '/config.php';
        \initDB();

        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            Response::error('请使用 POST 请求登录', 405);
        }

        $username   = \safeStr($_POST['username'] ?? '');
        $hashAlg    = trim((string)($_POST['hash_alg'] ?? ''));
        $passwordIn = $hashAlg === PasswordCodec::CLIENT_ALG
            ? trim((string)($_POST['password_hash'] ?? ''))
            : (string)($_POST['password'] ?? '');
        $rememberMe = !empty($_POST['remember_me']) && $_POST['remember_me'] !== '0' && $_POST['remember_me'] !== 'false';

        if ($username === '' || $passwordIn === '') {
            Response::error('请输入用户名和密码', 400);
        }

        $throttleMsg = \checkLoginThrottle($username);
        if ($throttleMsg !== null) {
            Response::error($throttleMsg, 429);
        }

        $db = \getDB();
        $stmt = $db->prepare('SELECT * FROM users WHERE username=? LIMIT 1');
        $stmt->execute([$username]);
        $user = $stmt->fetch(\PDO::FETCH_ASSOC);

        $dummyHash = '$2y$10$' . str_repeat('a', 53);
        $hashToCheck = $user ? (string)$user['password_hash'] : $dummyHash;
        $pwOk = PasswordCodec::verifyLoginInput($username, $passwordIn, $hashAlg, $hashToCheck);

        // 平滑迁移旧版明文直接 bcrypt 的账户到两层不可逆哈希
        if ($user && $pwOk && $hashAlg === '' && password_verify($passwordIn, $hashToCheck)) {
            try {
                $upgraded = PasswordCodec::hashPlainForStorage($passwordIn, $username);
                $db->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([$upgraded, $user['id']]);
            } catch (\Throwable $e) {
                // ignore
            }
        }

        if (!$user || !$pwOk) {
            \logLoginAttempt($username, false);
            Response::error('用户名或密码错误', 401);
        }

        \logLoginAttempt($username, true);
        $db->prepare('UPDATE users SET last_login=NOW(), last_activity=NOW() WHERE id=?')->execute([$user['id']]);
        \traceLog((int)$user['id'], 'login', 'user', (int)$user['id'], '用户登录 (Token)');

        $authUser = [
            'id'             => (int)$user['id'],
            'username'       => (string)$user['username'],
            'role'           => (string)$user['role'],
            'parent_id'      => $user['parent_id'] ?? null,
            'permissions'    => $user['permissions'] ?? null,
            'must_change_pw' => (int)($user['must_change_pw'] ?? 0),
            'workspace_id'   => (int)($user['workspace_id'] ?? 1),
        ];

        $GLOBALS['__lcsc_auth_user'] = $authUser;
        $tokenInfo = TokenAuth::issue($authUser + ['password_hash' => (string)$user['password_hash']], $rememberMe);

        Response::ok([
            'token'      => $tokenInfo['token'],
            'expires_at' => $tokenInfo['expires_at'],
            'expires_in' => $tokenInfo['expires_in'],
            'context'    => self::buildContext($authUser),
        ], '登录成功');
    }

    /** GET auth.me — 获取当前登录用户信息、权限、版本开关与站点配置 */
    private static function handleMe(array $user): void
    {
        Response::ok(self::buildContext($user));
    }

    /** POST auth.refresh — 续签 Token */
    private static function handleRefresh(array $user): void
    {
        $remember = !empty($_POST['remember_me']) && $_POST['remember_me'] !== '0';
        $stmt = \getDB()->prepare('SELECT password_hash FROM users WHERE id=? LIMIT 1');
        $stmt->execute([(int)$user['id']]);
        $pwHash = (string)($stmt->fetchColumn() ?: '');
        $tokenInfo = TokenAuth::issue($user + ['password_hash' => $pwHash], $remember);
        Response::ok([
            'token'      => $tokenInfo['token'],
            'expires_at' => $tokenInfo['expires_at'],
            'expires_in' => $tokenInfo['expires_in'],
        ]);
    }

    /** 构建前端所需的全量上下文（替代旧 PHP SSR 注入的全局变量） */
    public static function buildContext(array $user): array
    {
        $db = \getDB();
        $isPrimary = ((string)($user['role'] ?? '') === 'admin') && ((int)($user['id'] ?? 0) === 1);
        $migrationPending = false;
        try {
            $migrationPending = \App\Core\Migration\MigrationGate::pending($db);
        } catch (\Throwable $e) {
            $migrationPending = false;
        }

        $features = [
            'parts'               => \hasFeature('parts'),
            'categories'          => \hasFeature('categories'),
            'scan'                => \hasFeature('scan'),
            'manual_stock'        => \hasFeature('manual_stock'),
            'bom_basic'           => \hasFeature('bom_basic'),
            'feature_bom_version' => \hasFeature('feature_bom_version'),
            'import'              => \hasFeature('import'),
            'export_simple'       => \hasFeature('export_simple'),
            'print_label'         => \hasFeature('print_label'),
            'warning_low_stock'   => \hasFeature('warning_low_stock'),
            'feature_cost_view'   => \can_view_cost(),
            'cost_view'           => \can_view_cost(),
            'feature_asset_stats' => \hasFeature('feature_asset_stats'),
            'feature_log_view'    => \hasFeature('feature_log_view'),
            'location_manage'     => \hasFeature('location_manage'),
            'checklist'           => \hasFeature('checklist'),
            'multi_user'          => \hasFeature('multi_user'),
            'price_enforce'       => \hasFeature('price_enforce'),
        ];

        $sessionTimeout = (int)(\getSetting('session_timeout', '0') ?: '1800');
        if ($sessionTimeout <= 0) {
            $sessionTimeout = 1800;
        }

        $notices = ['global' => null, 'sub' => null];
        try {
            $notices = \resolveWelcomeNotices((int)$user['id']);
        } catch (\Throwable $e) {
            // ignore
        }

        return [
            'user' => [
                'id'             => (int)$user['id'],
                'username'       => (string)($user['username'] ?? ''),
                'role'           => (string)($user['role'] ?? 'user'),
                'parent_id'      => $user['parent_id'] !== null ? (int)$user['parent_id'] : null,
                'is_admin'       => ((string)($user['role'] ?? '') === 'admin'),
                'is_primary'     => $isPrimary,
                'must_change_pw' => !empty($user['must_change_pw']),
                'workspace_id'   => (int)($user['workspace_id'] ?? 1),
            ],
            'permissions' => \getUserPermissions(),
            'edition' => [
                'key'         => \getEdition(),
                'name'        => Edition::displayName(),
                'locked'      => \isEditionLocked(),
                'is_personal' => Edition::isPersonal(),
                'is_studio'   => Edition::isStudio(),
            ],
            'features' => $features,
            'site' => [
                'title'              => \getSetting('site_title', 'LCSC 硬件资产管理'),
                'logo'               => \getSetting('site_logo', ''),
                'theme_default'      => \getSetting('theme_default', 'light'),
                'session_timeout'    => $sessionTimeout,
                'default_low_stock'  => \getGlobalThreshold(),
                'parts_show_images'  => \getSetting('parts_show_images', '0') === '1',
                'label_template'     => \getSetting('label_template', 'default'),
                'label_qr_content'   => \getSetting('label_qr_content', 'internal_id'),
                'app_version'        => defined('APP_VERSION') ? APP_VERSION : '1.2.0',
            ],
            'migration_pending' => $migrationPending,
            'notices'           => $notices,
        ];
    }
}
