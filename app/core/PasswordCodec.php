<?php
declare(strict_types=1);

namespace App\Core;

/**
 * PasswordCodec — 统一不可逆密码哈希编解码器
 *
 * 两层不可逆设计：
 *   1. 客户端（及 build.sh）：PBKDF2-HMAC-SHA256(password, "lcsc-auth-v1:" + lower(username), 50000, 32bytes)
 *      明文密码不落盘（.env 只存第 2 层 bcrypt 哈希），且登录/改密/建用户请求体不传输明文密码。
 *   2. 服务端存储：对第 1 层 64 位十六进制摘要再做 bcrypt ($2y$10$...) 存储于 users.password_hash 与 .env。
 */
final class PasswordCodec
{
    public const CLIENT_ALG = 'pbkdf2-sha256-v1';
    public const ITERATIONS = 50000;

    /** 计算客户端同款第 1 层不可逆摘要（64 位小写 hex） */
    public static function clientDigest(string $plainPassword, string $username): string
    {
        $salt = 'lcsc-auth-v1:' . mb_strtolower(trim($username), 'UTF-8');
        return hash_pbkdf2('sha256', $plainPassword, $salt, self::ITERATIONS, 64, false);
    }

    /** 校验是否为合法的 64 位 SHA-256/PBKDF2 hex 摘要 */
    public static function isValidClientDigest(string $digest): bool
    {
        return preg_match('/^[0-9a-f]{64}$/i', $digest) === 1;
    }

    /** 校验是否为合法的 bcrypt 不可逆哈希 */
    public static function isValidBcryptHash(string $hash): bool
    {
        return preg_match('#^\$2[ayb]\$\d{2}\$[./A-Za-z0-9]{53}$#', $hash) === 1;
    }

    /** 将客户端第 1 层摘要转为服务端 bcrypt 存储哈希 */
    public static function hashDigestForStorage(string $clientDigest): string
    {
        return password_hash(strtolower(trim($clientDigest)), PASSWORD_BCRYPT, ['cost' => 10]);
    }

    /** 将服务端生成的明文密码（如重置密码/降级兼容）转为两层不可逆存储哈希 */
    public static function hashPlainForStorage(string $plainPassword, string $username): string
    {
        return self::hashDigestForStorage(self::clientDigest($plainPassword, $username));
    }

    /** 校验登录输入（支持前端已哈希 pbkdf2-sha256-v1 及明文兼容模式） */
    public static function verifyLoginInput(
        string $username,
        string $supplied,
        string $hashAlg,
        string $storedHash
    ): bool {
        if ($supplied === '' || $storedHash === '') {
            return false;
        }
        if ($hashAlg === self::CLIENT_ALG) {
            if (!self::isValidClientDigest($supplied)) {
                return false;
            }
            return password_verify(strtolower($supplied), $storedHash);
        }

        // 明文回退（兼容直接脚本调用或旧数据平滑升级）
        $digest = self::clientDigest($supplied, $username);
        return password_verify($digest, $storedHash) || password_verify($supplied, $storedHash);
    }
}
