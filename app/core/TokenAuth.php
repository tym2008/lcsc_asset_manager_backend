<?php
declare(strict_types=1);

namespace App\Core;

/**
 * TokenAuth — 无状态 HMAC-SHA256 JWT 鉴权（用于前后端分离跨域部署）
 */
final class TokenAuth
{
    private const ALG = 'HS256';
    private const DEFAULT_TTL = 86400;        // 24 小时
    private const REMEMBER_TTL = 2592000;     // 30 天

    /** 获取或自动生成签名密钥 */
    private static function secret(): string
    {
        $envSecret = trim((string)(getenv('LCSC_JWT_SECRET') ?: ''));
        if ($envSecret !== '') {
            return hash('sha256', $envSecret, true);
        }

        $rootDir = dirname(__DIR__, 2);
        $secretFile = $rootDir . '/.jwt_secret';
        if (is_file($secretFile)) {
            $raw = trim((string)@file_get_contents($secretFile));
            if ($raw !== '') {
                return hash('sha256', $raw, true);
            }
        }

        $generated = bin2hex(random_bytes(32));
        @file_put_contents($secretFile, $generated);
        @chmod($secretFile, 0600);
        return hash('sha256', $generated, true);
    }

    private static function b64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function b64UrlDecode(string $data): string|false
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }
        return base64_decode(strtr($data, '-_', '+/'), true);
    }

    /** 计算密码哈希指纹（用于改密/重置密码后自动吊销旧 JWT，不暴露原哈希） */
    public static function passwordFingerprint(string $passwordHash): string
    {
        return substr(hash_hmac('sha256', $passwordHash, self::secret()), 0, 16);
    }

    /** 签发 Bearer Token */
    public static function issue(array $user, bool $remember = false): array
    {
        $now = time();
        $ttl = $remember ? self::REMEMBER_TTL : self::DEFAULT_TTL;
        if (!$remember && function_exists('getSetting')) {
            try {
                $cfgTimeout = (int)\getSetting('session_timeout', '0');
                if ($cfgTimeout >= 300 && $cfgTimeout <= 86400) {
                    $ttl = $cfgTimeout;
                }
            } catch (\Throwable $e) {
                // ignore
            }
        }
        $exp = $now + $ttl;

        $claims = [
            'uid'      => (int)($user['id'] ?? 0),
            'username' => (string)($user['username'] ?? ''),
            'role'     => (string)($user['role'] ?? 'user'),
            'remember' => $remember ? 1 : 0,
            'iat'      => $now,
            'exp'      => $exp,
        ];
        if (!empty($user['password_hash'])) {
            $claims['pv'] = self::passwordFingerprint((string)$user['password_hash']);
        }

        $header = self::b64UrlEncode((string)json_encode(['typ' => 'JWT', 'alg' => self::ALG]));
        $payload = self::b64UrlEncode((string)json_encode($claims, JSON_UNESCAPED_UNICODE));

        $sig = self::b64UrlEncode(hash_hmac('sha256', "{$header}.{$payload}", self::secret(), true));
        return [
            'token'      => "{$header}.{$payload}.{$sig}",
            'expires_at' => $exp,
            'expires_in' => $ttl,
        ];
    }

    /** 校验 Token，成功返回 payload 数组，失败返回 null */
    public static function verify(string $token): ?array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 3) {
            return null;
        }
        [$headerB64, $payloadB64, $sigB64] = $parts;
        if ($headerB64 === '' || $payloadB64 === '' || $sigB64 === '') {
            return null;
        }

        $expectedSig = self::b64UrlEncode(hash_hmac('sha256', "{$headerB64}.{$payloadB64}", self::secret(), true));
        if (!hash_equals($expectedSig, $sigB64)) {
            return null;
        }

        $headerJson = self::b64UrlDecode($headerB64);
        $payloadJson = self::b64UrlDecode($payloadB64);
        if ($headerJson === false || $payloadJson === false) {
            return null;
        }

        $header = json_decode($headerJson, true);
        $payload = json_decode($payloadJson, true);
        if (!is_array($header) || !is_array($payload)) {
            return null;
        }
        if (($header['alg'] ?? '') !== self::ALG) {
            return null;
        }
        if ((int)($payload['exp'] ?? 0) < time()) {
            return null;
        }
        if ((int)($payload['uid'] ?? 0) <= 0) {
            return null;
        }

        return $payload;
    }

    /** 从请求头或（仅限 GET 下载/媒体）查询参数提取 Bearer Token */
    public static function extractFromRequest(): string
    {
        $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($auth === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $k => $v) {
                if (strcasecmp((string)$k, 'Authorization') === 0) {
                    $auth = (string)$v;
                    break;
                }
            }
        }
        if (preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m)) {
            return trim($m[1]);
        }

        // GET 请求仅对缩略图/导出下载白名单接口允许 ?token=...（避免普通 API 把 JWT 写入反代日志）
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET') {
            $action = strtolower(trim((string)($_GET['action'] ?? '')));
            $allowQueryTokenActions = [
                'asset.thumb',
                'admin.backup_download',
                'backup.download',
                'system.export_download',
                'stock.export_checklist',
                'stock.stale_export',
                'bom.shortage_csv',
                'bom.export_items_csv',
            ];
            if (in_array($action, $allowQueryTokenActions, true)) {
                $qToken = trim((string)($_GET['token'] ?? ''));
                if ($qToken !== '') {
                    return $qToken;
                }
            }
        }

        return '';
    }
}
