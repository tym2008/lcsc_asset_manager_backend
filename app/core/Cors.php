<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Cors — 前后端分离跨域资源共享响应头处理
 */
final class Cors
{
    public static function handle(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        $configured = trim((string)(getenv('CORS_ALLOW_ORIGINS') ?: '*'));
        $requestOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));

        $allowOrigin = '*';
        if ($configured !== '' && $configured !== '*') {
            $patterns = array_values(array_filter(array_map('trim', explode(',', $configured))));
            $matched = '';
            if ($requestOrigin !== '') {
                foreach ($patterns as $pattern) {
                    if ($pattern === '*' || strcasecmp($pattern, $requestOrigin) === 0) {
                        $matched = $requestOrigin;
                        break;
                    }
                    // 支持通配符（例如 https://*.pages.dev, https://*.workers.dev）
                    if (str_contains($pattern, '*')) {
                        $regex = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . '$#i';
                        if (preg_match($regex, $requestOrigin) === 1) {
                            $matched = $requestOrigin;
                            break;
                        }
                    }
                }
            }
            $allowOrigin = $matched !== '' ? $matched : ($patterns[0] ?? '*');
            if ($matched !== '') {
                header('Vary: Origin');
            }
        }

        header('Access-Control-Allow-Origin: ' . $allowOrigin);
        header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Origin, Content-Type, Accept, Authorization, X-API-Key, X-Requested-With, X-CSRF-TOKEN, Cache-Control, Pragma');
        header('Access-Control-Expose-Headers: Content-Disposition, Content-Type');
        header('Access-Control-Allow-Private-Network: true');
        header('Access-Control-Max-Age: 86400');

        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
    }
}
