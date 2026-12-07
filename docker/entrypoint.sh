#!/bin/sh
set -eu

CODE=/var/www/html
PRISTINE=/opt/lcsc
BOOTSTRAP="$CODE/.lcsc-bootstrap"

# 1) 同步镜像内置代码到持久化卷（首次全量复制；后续重启仅更新程序文件，不动数据与配置）
if [ ! -f "$BOOTSTRAP" ] && [ ! -f "$CODE/.installed" ]; then
    echo "[lcsc-backend] preparing code volume ..."
    mkdir -p "$CODE"
    cp -a "$PRISTINE"/. "$CODE"/
    touch "$BOOTSTRAP"
    echo "[lcsc-backend] code volume prepared"
else
    echo "[lcsc-backend] syncing application code ..."
    mkdir -p "$CODE"
    rm -rf "$CODE/app" "$CODE/modules" "$CODE/vendor"
    cp -a "$PRISTINE/app" "$PRISTINE/modules" "$PRISTINE/vendor" "$CODE"/
    cp -a "$PRISTINE/api.php" "$PRISTINE/external_api.php" "$PRISTINE/config.php" \
          "$PRISTINE/install.php" "$PRISTINE/composer.json" "$PRISTINE/version.json" \
          "$PRISTINE/release-manifest.json" "$PRISTINE/.htaccess" "$CODE"/
    touch "$BOOTSTRAP"
fi

# 2) 确保可写目录存在（含 SQLite 数据目录）
mkdir -p "$CODE/data" "$CODE/uploads/import" "$CODE/uploads/thumbs" "$CODE/backups" "$CODE/updates"
[ -f "$CODE/uploads/.htaccess" ] || cp "$PRISTINE/uploads/.htaccess" "$CODE/uploads/.htaccess"
[ -f "$CODE/updates/.htaccess" ] || cp "$PRISTINE/updates/.htaccess" "$CODE/updates/.htaccess"

if [ "$(stat -c '%u' "$CODE")" != "$(id -u www-data)" ]; then
    chown -R www-data:www-data "$CODE"
fi
chown www-data:www-data \
    "$CODE" "$CODE/data" "$CODE/uploads" "$CODE/uploads/import" "$CODE/uploads/thumbs" \
    "$CODE/backups" "$CODE/updates" 2>/dev/null || true
mkdir -p /var/lib/php/sessions /run/nginx /etc/nginx/http.d
chown -R www-data:www-data /var/lib/php/sessions

# 3) 根据 CORS_ALLOW_ORIGINS 生成 Nginx 跨域映射（保障 OPTIONS 预检与所有状态码均有 CORS 头）
php -r '
$raw = trim((string)(getenv("CORS_ALLOW_ORIGINS") ?: "*"));
$out = "/etc/nginx/http.d/00-cors-map.conf";
if ($raw === "" || $raw === "*") {
    file_put_contents($out, "map \$http_origin \$lcsc_cors_origin {\n    default \"*\";\n}\nmap \$http_origin \$lcsc_cors_vary {\n    default \"\";\n}\n");
    exit(0);
}
$items = array_values(array_filter(array_map("trim", explode(",", $raw))));
if (!$items || in_array("*", $items, true)) {
    file_put_contents($out, "map \$http_origin \$lcsc_cors_origin {\n    default \"*\";\n}\nmap \$http_origin \$lcsc_cors_vary {\n    default \"\";\n}\n");
    exit(0);
}
$first = str_replace(["\\", "\""], ["\\\\", "\\\""], $items[0]);
$lines = ["map \$http_origin \$lcsc_cors_origin {", "    default \"{$first}\";"];
foreach ($items as $p) {
    if (strpos($p, "*") !== false) {
        $regex = "~*^" . str_replace(["\\*", "\\:", "\""], [".*", ":", "\\\""], preg_quote($p, "~")) . "\$";
        $lines[] = "    \"{$regex}\" \$http_origin;";
    } else {
        $exact = str_replace(["\\", "\""], ["\\\\", "\\\""], strtolower($p));
        $lines[] = "    \"{$exact}\" \$http_origin;";
    }
}
$lines[] = "}";
$lines[] = "map \$http_origin \$lcsc_cors_vary {";
$lines[] = "    default \"Origin\";";
$lines[] = "}";
file_put_contents($out, implode("\n", $lines) . "\n");
'

# 4) 免向导自动安装（LCSC_AUTOINSTALL=1 且未安装，SQLite 本地建库无需等待外部 DB）
if [ "${LCSC_AUTOINSTALL:-}" = "1" ] && [ ! -f "$CODE/.installed" ]; then
    echo "[lcsc-backend] running non-interactive SQLite install ..."
    su-exec www-data php "$CODE/install.php" || {
        echo "[lcsc-backend] auto install failed" >&2
        exit 1
    }
fi

echo "[lcsc-backend] starting single-container php-fpm + nginx on :80 ..."
php-fpm -D
exec nginx -g 'daemon off;'
