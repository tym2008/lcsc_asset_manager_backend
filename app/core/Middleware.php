<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

/** Middleware — 统一前置中间件栈（支持 Bearer JWT + API Key + Session 兜底） */
final class Middleware
{
    /** 页面路由前置守卫 */
    public static function pageGuard(string $loginUrl = 'login.php'): array
    {
        \initDB();
        $user = \requireLogin($loginUrl);
        return $user;
    }

    /** API 路由前置守卫 */
    public static function apiGuard(): array
    {
        $GLOBALS['__lcsc_api_mode'] = true;
        \initDB();
        \apiBootstrap();

        $apiKey = trim((string)($_SERVER['HTTP_X_API_KEY'] ?? ''));
        $bearer = TokenAuth::extractFromRequest();
        $apiKeyInfo = null;
        $user = null;

        if ($apiKey !== '') {
            // ── 模式 1：第三方 API Key ──
            $stmt = \getDB()->prepare(
                "SELECT ak.*, u.id AS uid, u.username, u.role, u.parent_id, u.permissions, u.must_change_pw
                 FROM api_keys ak JOIN users u ON u.id=ak.user_id
                 WHERE ak.api_key=? LIMIT 1"
            );
            $stmt->execute([$apiKey]);
            $keyRow = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$keyRow) {
                Response::unauthorized('API Key 无效');
            }
            if (!empty($keyRow['expires_at']) && strtotime((string)$keyRow['expires_at']) <= time()) {
                Response::unauthorized('API Key 已过期（到期 ' . $keyRow['expires_at'] . '），请在后台续期或重新生成');
            }

            \getDB()->prepare("UPDATE api_keys SET last_used=NOW(), last_used_ip=? WHERE id=?")
                    ->execute([\getClientIP(), $keyRow['id']]);
            $user = [
                'id'             => (int)$keyRow['uid'],
                'username'       => (string)$keyRow['username'],
                'role'           => (string)$keyRow['role'],
                'parent_id'      => $keyRow['parent_id'],
                'permissions'    => $keyRow['permissions'] ?? null,
                'must_change_pw' => (int)($keyRow['must_change_pw'] ?? 0),
            ];
            $apiKeyInfo = $keyRow;
            $GLOBALS['__lcsc_stateless_auth'] = true;
            $GLOBALS['__lcsc_auth_user'] = $user;
        } elseif ($bearer !== '') {
            // ── 模式 2：无状态 Bearer JWT（前后端分离主模式）──
            $claims = TokenAuth::verify($bearer);
            if (!$claims) {
                Response::unauthorized('登录令牌无效或已过期，请重新登录');
            }
            $stmt = \getDB()->prepare(
                "SELECT id, username, role, parent_id, permissions, must_change_pw, workspace_id, password_hash
                 FROM users WHERE id=? LIMIT 1"
            );
            $stmt->execute([(int)$claims['uid']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                Response::unauthorized('用户不存在或已被删除');
            }
            $expectedPv = TokenAuth::passwordFingerprint((string)($row['password_hash'] ?? ''));
            if (empty($claims['pv']) || !hash_equals($expectedPv, (string)$claims['pv'])) {
                Response::unauthorized('登录凭证已失效，请重新登录');
            }
            $user = [
                'id'             => (int)$row['id'],
                'username'       => (string)$row['username'],
                'role'           => (string)$row['role'],
                'parent_id'      => $row['parent_id'],
                'permissions'    => $row['permissions'] ?? null,
                'must_change_pw' => (int)($row['must_change_pw'] ?? 0),
                'workspace_id'   => (int)($row['workspace_id'] ?? 1),
            ];
            $GLOBALS['__lcsc_stateless_auth'] = true;
            $GLOBALS['__lcsc_auth_user'] = $user;
            \trackVisit();
            \updateUserActivity();
        } else {
            // ── 模式 3：未携带凭证 → 返回 401（兼容同源 Session 兜底）──
            $user = \requireLogin();
            $httpMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
            if ($httpMethod !== 'GET') {
                $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? '');
                if (!hash_equals(\csrf(), (string)$csrfToken)) {
                    Response::unauthorized('CSRF 校验失败');
                }
            }
        }

        header('Cache-Control: no-store, no-cache, must-revalidate');
        header_remove('X-Powered-By');

        return ['user' => $user, 'apiKeyInfo' => $apiKeyInfo];
    }

    /** Edition 版本门控校验 */
    public static function checkEdition(string $feature): bool
    {
        return \hasFeature($feature);
    }

    /** 管理员权限校验 */
    public static function isAdmin(array $user): bool
    {
        return ($user['role'] ?? '') === 'admin';
    }

    /** 主管理员权限校验 */
    public static function isPrimaryAdmin(array $user): bool
    {
        return \isPrimaryAdmin();
    }
}
