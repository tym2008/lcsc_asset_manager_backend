<?php
declare(strict_types=1);

namespace App\Api;

use App\Core\PasswordCodec;
use App\Core\Response;
use PDO;

/**
 * InstallRoutes — 无头安装向导 API（供前后端分离 SPA 在首次部署时引导安装）
 */
final class InstallRoutes
{
    public static function handlePublic(string $method): void
    {
        $root = dirname(__DIR__, 2);
        $lockFile = $root . '/.installed';
        $installed = file_exists($lockFile) && file_exists($root . '/config.db.php');

        if ($method === 'status') {
            Response::ok([
                'installed'   => $installed,
                'app_version' => defined('APP_VERSION') ? APP_VERSION : '1.2.0',
                'php_version' => PHP_VERSION,
            ]);
        }

        if ($installed) {
            Response::error('系统已完成安装，禁止重复执行安装向导', 403, ['installed' => true]);
        }

        switch ($method) {
            case 'check_env':
                self::handleCheckEnv($root);
                break;

            case 'test_db':
                self::handleTestDb();
                break;

            case 'run':
                self::handleRun($root, $lockFile);
                break;

            default:
                Response::error('未知 install 方法：' . $method, 404);
        }
    }

    private static function handleCheckEnv(string $root): void
    {
        $phpOk = PHP_VERSION_ID >= 80000;
        $required = ['pdo_sqlite', 'mbstring', 'json', 'fileinfo'];
        $optional = ['gd', 'curl', 'zip', 'xml'];

        $exts = [];
        $allReqOk = $phpOk;
        foreach ($required as $ext) {
            $ok = extension_loaded($ext);
            if (!$ok) $allReqOk = false;
            $exts[] = ['name' => $ext, 'required' => true, 'ok' => $ok];
        }
        foreach ($optional as $ext) {
            $exts[] = ['name' => $ext, 'required' => false, 'ok' => extension_loaded($ext)];
        }

        $dirs = ['data', 'uploads', 'uploads/import', 'uploads/thumbs', 'backups', 'updates'];
        $dirChecks = [];
        foreach ($dirs as $d) {
            $abs = $root . '/' . $d;
            if (!is_dir($abs)) {
                @mkdir($abs, 0755, true);
            }
            $writable = is_dir($abs) && is_writable($abs);
            if (!$writable) $allReqOk = false;
            $dirChecks[] = ['path' => $d, 'ok' => $writable];
        }
        $rootWritable = is_writable($root);
        if (!$rootWritable) $allReqOk = false;
        $dirChecks[] = ['path' => '.', 'ok' => $rootWritable];

        Response::ok([
            'ok'          => $allReqOk,
            'php_version' => PHP_VERSION,
            'php_ok'      => $phpOk,
            'extensions'  => $exts,
            'directories' => $dirChecks,
        ]);
    }

    private static function resolveSqlitePath(string $root, string $rawPath): string
    {
        $defaultPath = (string)(getenv('LCSC_DB_PATH') ?: ($root . '/data/lcsc.sqlite'));
        $p = trim($rawPath);
        if ($p === '') {
            return $defaultPath;
        }
        if ($p[0] !== '/' && !preg_match('/^[A-Za-z]:[\\\\\/]/', $p)) {
            $p = $root . '/' . ltrim($p, '/');
        }
        return $p;
    }

    private static function handleTestDb(): void
    {
        $root = dirname(__DIR__, 2);
        $dbPath = self::resolveSqlitePath($root, (string)($_POST['db_path'] ?? ''));

        try {
            $dir = dirname($dbPath);
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            if (!is_dir($dir) || !is_writable($dir)) {
                Response::error('SQLite 数据目录不可写：' . $dir, 400);
            }

            $exists = is_file($dbPath);
            $pdo = new \App\Core\SqlitePDO($dbPath);
            $hasUsersTable = (bool)$pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();

            Response::ok([
                'connected'       => true,
                'database_exists' => $exists,
                'has_existing_db' => $hasUsersTable,
                'db_path'         => $dbPath,
            ], 'SQLite 数据库就绪');
        } catch (\Throwable $e) {
            Response::error('SQLite 初始化失败：' . $e->getMessage(), 400);
        }
    }

    private static function handleRun(string $root, string $lockFile): void
    {
        $dbPath    = self::resolveSqlitePath($root, (string)($_POST['db_path'] ?? ''));
        $edition   = trim((string)($_POST['edition'] ?? 'personal'));
        $siteTitle = trim((string)($_POST['site_title'] ?? 'LCSC 硬件资产管理'));
        $adminUser    = trim((string)($_POST['username'] ?? 'admin'));
        $hashAlg      = trim((string)($_POST['hash_alg'] ?? ''));
        $adminPassIn  = $hashAlg === PasswordCodec::CLIENT_ALG
            ? trim((string)($_POST['password_hash'] ?? ''))
            : (string)($_POST['password'] ?? '');

        if (!in_array($edition, ['personal', 'studio'], true)) {
            Response::error('无效版本类型', 400);
        }
        if (strlen($adminUser) < 3) {
            Response::error('管理员用户名至少 3 个字符', 400);
        }

        try {
            $pdo = new \App\Core\SqlitePDO($dbPath);
            unset($pdo);
        } catch (\Throwable $e) {
            Response::error('SQLite 数据库打开失败：' . $e->getMessage(), 400);
        }

        $configContent = "<?php\n"
            . "// SQLite 数据库配置（API 安装向导生成，请勿手动修改）\n"
            . "// 生成时间：" . date('Y-m-d H:i:s') . "\n"
            . "define('DB_SQLITE_PATH', " . var_export($dbPath, true) . ");\n";

        if (file_put_contents($root . '/config.db.php', $configContent) === false) {
            Response::error('无法写入 config.db.php（目录不可写）', 500);
        }

        if (!defined('INSTALL_MODE')) {
            define('INSTALL_MODE', true);
        }
        require_once $root . '/config.php';

        try {
            \initDB(true);
            $db = \getDB();
            $hasAdmin = (int)$db->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn() > 0;
            if (!$hasAdmin) {
                if ($hashAlg === PasswordCodec::CLIENT_ALG) {
                    if (!PasswordCodec::isValidClientDigest($adminPassIn)) {
                        Response::error('管理员密码摘要格式无效', 400);
                    }
                    $storedHash = PasswordCodec::hashDigestForStorage($adminPassIn);
                } else {
                    if (!\isStrongPassword($adminPassIn)) {
                        Response::error('管理员密码至少 8 位，且须包含大小写字母、数字、特殊字符中的至少 3 类', 400);
                    }
                    $storedHash = PasswordCodec::hashPlainForStorage($adminPassIn, $adminUser);
                }
                $db->prepare("INSERT INTO users (username, password_hash, role, permissions) VALUES (?, ?, 'admin', '{}')")
                   ->execute([$adminUser, $storedHash]);
            }

            if ($siteTitle !== '') {
                \setSetting('site_title', $siteTitle);
            }
            \setSetting('edition', $edition);
            foreach (\featureDefaults() as $fk => $fv) {
                \setSetting($fk, $fv);
            }

            \traceLog(1, 'system_install', 'setting', 0, "Web安装 版本:{$edition}");
            file_put_contents($lockFile, date('Y-m-d H:i:s') . " webinstall edition={$edition}");

            Response::ok(['installed' => true, 'edition' => $edition], '安装成功');
        } catch (\Throwable $e) {
            Response::error('初始化数据库失败：' . $e->getMessage(), 500);
        }
    }
}
