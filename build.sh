#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$SCRIPT_DIR"

usage() {
    cat <<'EOF'
用法: ./build.sh [命令]

命令:
  start | up        首次交互式配置并启动；若已存在配置与数据，默认提示无损升级（无需重填）
  upgrade           直接使用现有 .env 配置与数据备份无损升级重建并重启后端（零交互）
  stop  | down      一键关闭并移除运行中的后端容器（保留持久化数据卷）
  restart           重启后端容器
  status            查看容器运行状态
  logs              实时查看容器日志
  -h | --help       显示帮助
EOF
}

ACTION="${1:-up}"
if [ "$ACTION" = "-h" ] || [ "$ACTION" = "--help" ]; then
    usage
    exit 0
fi

# 1) 检查 Docker 与 Compose 命令
if ! command -v docker >/dev/null 2>&1; then
    echo "[ERROR] 未检测到 docker，请先安装 Docker。" >&2
    exit 1
fi

if docker compose version >/dev/null 2>&1; then
    COMPOSE_CMD="docker compose"
elif command -v docker-compose >/dev/null 2>&1; then
    COMPOSE_CMD="docker-compose"
else
    echo "[ERROR] 未检测到 docker compose 或 docker-compose。" >&2
    exit 1
fi

case "$ACTION" in
    stop|down)
        echo "=================================================="
        echo "  LCSC 单容器后端 — 一键关闭"
        echo "=================================================="
        $COMPOSE_CMD down --remove-orphans
        echo "[OK] 后端容器已关闭并清理（SQLite 数据卷已保留）。"
        exit 0
        ;;
    restart)
        echo "[INFO] 正在重启 LCSC 后端容器..."
        $COMPOSE_CMD restart
        $COMPOSE_CMD ps
        exit 0
        ;;
    status|ps)
        $COMPOSE_CMD ps
        exit 0
        ;;
    logs)
        $COMPOSE_CMD logs -f --tail=100
        exit 0
        ;;
    start|up|upgrade)
        ;;
    *)
        echo "[ERROR] 未知命令: $ACTION" >&2
        usage
        exit 1
        ;;
esac

# 2) 读取已有 .env 中的默认值并保留 JWT 密钥等非密码项
read_env_val() {
    local key="$1" file="$2"
    if [ -f "$file" ]; then
        grep -E "^${key}=" "$file" | head -n1 | cut -d'=' -f2- | tr -d '\r' | sed -e "s/^'//" -e "s/'$//" -e 's/^"//' -e 's/"$//' || true
    fi
}

gen_secret() {
    if command -v openssl >/dev/null 2>&1; then
        openssl rand -hex 24
    else
        tr -dc 'A-Za-z0-9' </dev/urandom | head -c 32
    fi
}

backup_sqlite_before_upgrade() {
    local db_file="lcsc_data/data/lcsc.sqlite"
    if [ -f "$db_file" ]; then
        mkdir -p lcsc_data/backups
        local ts
        ts="$(date +%Y%m%d_%H%M%S)"
        local bak="lcsc_data/backups/lcsc_upgrade_${ts}.sqlite"
        if cp -p "$db_file" "$bak" 2>/dev/null; then
            echo "[INFO] 升级前已自动备份数据库：$bak"
        fi
    fi
}

EXISTING_PORT="$(read_env_val LCSC_PORT .env)"
EXISTING_BIND_IP="$(read_env_val LCSC_BIND_IP .env)"
EXISTING_USER="$(read_env_val LCSC_ADMIN_USER .env)"
EXISTING_PASS_HASH="$(read_env_val LCSC_ADMIN_PASS_HASH .env)"
EXISTING_JWT="$(read_env_val LCSC_JWT_SECRET .env)"
EXISTING_CORS="$(read_env_val CORS_ALLOW_ORIGINS .env)"
EXISTING_TZ="$(read_env_val LCSC_TZ .env)"
EXISTING_PHP_IMAGE="$(read_env_val PHP_IMAGE .env)"
EXISTING_COMPOSER_IMAGE="$(read_env_val COMPOSER_IMAGE .env)"
EXISTING_APK_MIRROR="$(read_env_val APK_MIRROR .env)"
EXISTING_COMPOSER_MIRROR="$(read_env_val COMPOSER_MIRROR .env)"

DEFAULT_PORT="${EXISTING_PORT:-8080}"
BIND_IP="${EXISTING_BIND_IP:-0.0.0.0}"
DEFAULT_USER="${EXISTING_USER:-admin}"
APP_TZ="${EXISTING_TZ:-Asia/Shanghai}"
EDITION="personal"

HAS_EXISTING_STATE=0
if [ -f ".env" ] && { [ -n "$EXISTING_PASS_HASH" ] || [ -f "lcsc_data/.installed" ] || [ -f "lcsc_data/data/lcsc.sqlite" ]; }; then
    HAS_EXISTING_STATE=1
fi

LOSSLESS_UPGRADE=0
if [ "$ACTION" = "upgrade" ]; then
    if [ "$HAS_EXISTING_STATE" -eq 1 ]; then
        LOSSLESS_UPGRADE=1
    else
        echo "[WARN] 未检测到完整的已有 .env 或持久化数据，将进入首次交互配置模式..."
    fi
elif [ "$HAS_EXISTING_STATE" -eq 1 ]; then
    echo "=================================================="
    echo "  检测到已有 LCSC 个人库存后端配置与数据："
    echo "    端口: ${DEFAULT_PORT}  |  管理员: ${DEFAULT_USER}"
    if [ -n "$EXISTING_PHP_IMAGE" ] || [ -n "$EXISTING_APK_MIRROR" ]; then
        echo "    构建源: 已配置国内镜像源"
    else
        echo "    构建源: 官方默认源"
    fi
    echo "=================================================="
    read -r -p "是否直接沿用原配置进行无损升级重建并启动（无需重填密码等参数）？[Y/n]: " INPUT_UPGRADE
    INPUT_UPGRADE="${INPUT_UPGRADE:-Y}"
    case "$INPUT_UPGRADE" in
        y|Y|yes|YES)
            LOSSLESS_UPGRADE=1
            ;;
        *)
            LOSSLESS_UPGRADE=0
            ;;
    esac
fi

if [ "$LOSSLESS_UPGRADE" -eq 1 ]; then
    HOST_PORT="${DEFAULT_PORT}"
    ADMIN_USER="${DEFAULT_USER}"
    export PHP_IMAGE="${EXISTING_PHP_IMAGE:-php:8.3-fpm-alpine}"
    export COMPOSER_IMAGE="${EXISTING_COMPOSER_IMAGE:-composer:2}"
    export APK_MIRROR="${EXISTING_APK_MIRROR}"
    export COMPOSER_MIRROR="${EXISTING_COMPOSER_MIRROR}"

    if [ -z "$EXISTING_JWT" ]; then
        EXISTING_JWT="$(gen_secret)"
        printf '\nLCSC_JWT_SECRET=%s\n' "$EXISTING_JWT" >> .env
    fi

    echo ""
    echo "=================================================="
    echo "  LCSC 个人库存后端 — 无损升级模式（沿用现有 .env 与数据）"
    echo "=================================================="
    backup_sqlite_before_upgrade
    echo "[1/2] 正在重新构建单容器后端 Docker 镜像..."
    $COMPOSE_CMD build \
        --build-arg PHP_IMAGE="$PHP_IMAGE" \
        --build-arg COMPOSER_IMAGE="$COMPOSER_IMAGE" \
        --build-arg APK_MIRROR="$APK_MIRROR" \
        --build-arg COMPOSER_MIRROR="$COMPOSER_MIRROR"

    echo "[2/2] 正在无损重启后端容器（保留 SQLite 数据、配置、附件与会话）..."
    $COMPOSE_CMD up -d --remove-orphans

    echo ""
    echo "=================================================="
    echo "  无损升级与启动完成！"
    echo "  数据库引擎：SQLite 3（/var/www/html/data/lcsc.sqlite）"
    echo "  后端 API 地址：http://127.0.0.1:${HOST_PORT}"
    echo "  健康检查接口：http://127.0.0.1:${HOST_PORT}/api.php?action=auth.ping"
    echo "  管理员账号：${ADMIN_USER}（保留原密码与数据）"
    echo "  常用命令：./build.sh upgrade | ./build.sh stop | ./build.sh logs"
    echo "=================================================="
    exit 0
fi

echo "=================================================="
echo "  LCSC 个人库存后端 (SQLite 单容器) — 构建与启动"
echo "  提示：需要关闭服务时可执行 ./build.sh stop"
echo "=================================================="

# 3) 交互输入：宿主机端口
while true; do
    read -r -p "请输入映射到宿主机的端口 [默认 ${DEFAULT_PORT}]: " INPUT_PORT
    HOST_PORT="${INPUT_PORT:-$DEFAULT_PORT}"
    if [[ "$HOST_PORT" =~ ^[0-9]+$ ]] && [ "$HOST_PORT" -ge 1 ] && [ "$HOST_PORT" -le 65535 ]; then
        break
    fi
    echo "[WARN] 端口必须是 1~65535 之间的整数，请重新输入。"
done

# 4) 交互输入：管理员用户名
while true; do
    read -r -p "请输入管理员用户名 [默认 ${DEFAULT_USER}]: " INPUT_USER
    ADMIN_USER="$(printf '%s' "${INPUT_USER:-$DEFAULT_USER}" | xargs)"
    if [ "${#ADMIN_USER}" -ge 3 ]; then
        break
    fi
    echo "[WARN] 用户名至少需要 3 个字符，请重新输入。"
done

# 5) 交互输入：管理员密码（隐藏回显 + 强度校验 + 二次确认）
check_pw_strength() {
    local pw="$1"
    if [ "${#pw}" -lt 8 ]; then
        return 1
    fi
    local classes=0
    [[ "$pw" =~ [a-z] ]] && classes=$((classes + 1))
    [[ "$pw" =~ [A-Z] ]] && classes=$((classes + 1))
    [[ "$pw" =~ [0-9] ]] && classes=$((classes + 1))
    [[ "$pw" =~ [^a-zA-Z0-9] ]] && classes=$((classes + 1))
    [ "$classes" -ge 3 ]
}

REUSE_EXISTING_HASH=0
while true; do
    if [ -n "$EXISTING_PASS_HASH" ]; then
        read -r -s -p "请输入管理员密码（直接回车沿用原密码；修改需≥8位且含大小写/数字/符号至少3类）: " ADMIN_PASS
    else
        read -r -s -p "请输入管理员密码（≥8位，含大小写/数字/特殊字符至少3类）: " ADMIN_PASS
    fi
    echo ""
    if [ -z "$ADMIN_PASS" ] && [ -n "$EXISTING_PASS_HASH" ]; then
        REUSE_EXISTING_HASH=1
        break
    fi
    if ! check_pw_strength "$ADMIN_PASS"; then
        echo "[WARN] 密码强度不足：请确保至少 8 位且包含大小写字母、数字、特殊字符中的至少 3 类。"
        continue
    fi
    read -r -s -p "请再次确认管理员密码: " ADMIN_PASS_CONFIRM
    echo ""
    if [ "$ADMIN_PASS" != "$ADMIN_PASS_CONFIRM" ]; then
        echo "[WARN] 两次输入的密码不一致，请重新输入。"
        continue
    fi
    break
done
unset ADMIN_PASS_CONFIRM

# 5.5) 交互选择：是否使用国内镜像源构建
CN_PHP_IMAGE_DEFAULT="docker.m.daocloud.io/library/php:8.3-fpm-alpine"
CN_COMPOSER_IMAGE_DEFAULT="docker.m.daocloud.io/library/composer:2"
CN_APK_MIRROR_DEFAULT="mirrors.aliyun.com"
CN_COMPOSER_MIRROR_DEFAULT="https://mirrors.aliyun.com/composer/"

if [ -n "$EXISTING_PHP_IMAGE" ] || [ -n "$EXISTING_COMPOSER_IMAGE" ] || [ -n "$EXISTING_APK_MIRROR" ] || [ -n "$EXISTING_COMPOSER_MIRROR" ]; then
    MIRROR_PROMPT="是否使用国内镜像源构建 Docker 镜像（Docker/APK/Composer）？[Y/n]: "
    MIRROR_DEFAULT="Y"
else
    MIRROR_PROMPT="是否使用国内镜像源构建 Docker 镜像（Docker/APK/Composer）？[y/N]: "
    MIRROR_DEFAULT="N"
fi

USE_CN_MIRROR=0
while true; do
    read -r -p "$MIRROR_PROMPT" INPUT_MIRROR
    INPUT_MIRROR="${INPUT_MIRROR:-$MIRROR_DEFAULT}"
    case "$INPUT_MIRROR" in
        y|Y|yes|YES)
            USE_CN_MIRROR=1
            break
            ;;
        n|N|no|NO)
            USE_CN_MIRROR=0
            break
            ;;
        *)
            echo "[WARN] 请输入 y（使用国内镜像源）或 n（使用官方源）。"
            ;;
    esac
done

if [ "$USE_CN_MIRROR" -eq 1 ]; then
    BUILD_PHP_IMAGE="${EXISTING_PHP_IMAGE:-$CN_PHP_IMAGE_DEFAULT}"
    BUILD_COMPOSER_IMAGE="${EXISTING_COMPOSER_IMAGE:-$CN_COMPOSER_IMAGE_DEFAULT}"
    BUILD_APK_MIRROR="${EXISTING_APK_MIRROR:-$CN_APK_MIRROR_DEFAULT}"
    BUILD_COMPOSER_MIRROR="${EXISTING_COMPOSER_MIRROR:-$CN_COMPOSER_MIRROR_DEFAULT}"
    echo "[INFO] 已启用国内镜像源构建："
    echo "       PHP_IMAGE       = ${BUILD_PHP_IMAGE}"
    echo "       COMPOSER_IMAGE  = ${BUILD_COMPOSER_IMAGE}"
    echo "       APK_MIRROR      = ${BUILD_APK_MIRROR}"
    echo "       COMPOSER_MIRROR = ${BUILD_COMPOSER_MIRROR}"
else
    BUILD_PHP_IMAGE=""
    BUILD_COMPOSER_IMAGE=""
    BUILD_APK_MIRROR=""
    BUILD_COMPOSER_MIRROR=""
    echo "[INFO] 将使用官方默认源构建 Docker 镜像。"
fi

export PHP_IMAGE="${BUILD_PHP_IMAGE:-php:8.3-fpm-alpine}"
export COMPOSER_IMAGE="${BUILD_COMPOSER_IMAGE:-composer:2}"
export APK_MIRROR="${BUILD_APK_MIRROR}"
export COMPOSER_MIRROR="${BUILD_COMPOSER_MIRROR}"

# 6) 构建后端 Docker 单容器镜像
echo ""
echo "[1/4] 正在构建单容器后端 Docker 镜像..."
if [ ! -f ".env" ] && [ -f ".env.example" ]; then
    cp .env.example .env
fi
$COMPOSE_CMD build \
    --build-arg PHP_IMAGE="$PHP_IMAGE" \
    --build-arg COMPOSER_IMAGE="$COMPOSER_IMAGE" \
    --build-arg APK_MIRROR="$APK_MIRROR" \
    --build-arg COMPOSER_MIRROR="$COMPOSER_MIRROR"

# 7) 使用镜像内 PHP 计算与前端一致的两层不可逆哈希（PBKDF2-HMAC-SHA256 + bcrypt）
#    明文密码通过 stdin 传入，不在命令行参数或磁盘明文留存
if [ "$REUSE_EXISTING_HASH" -eq 1 ]; then
    echo "[2/4] 保留已有管理员密码哈希..."
    PASS_HASH="$EXISTING_PASS_HASH"
else
    echo "[2/4] 正在计算不可逆密码哈希（PBKDF2-HMAC-SHA256 + bcrypt）..."
    PASS_HASH="$(printf '%s\n%s' "$ADMIN_USER" "$ADMIN_PASS" | docker run --rm -i --entrypoint php lcsc-backend:local -r '
$in = stream_get_contents(STDIN);
$pos = strpos($in, "\n");
$user = substr($in, 0, $pos);
$pass = substr($in, $pos + 1);
$salt = "lcsc-auth-v1:" . mb_strtolower(trim($user), "UTF-8");
$digest = hash_pbkdf2("sha256", $pass, $salt, 50000, 64, false);
echo password_hash($digest, PASSWORD_BCRYPT, ["cost" => 10]);
')"
    unset ADMIN_PASS
fi

backup_sqlite_before_upgrade

if [[ ! "$PASS_HASH" =~ ^\$2[ayb]\$[0-9]{2}\$.{53}$ ]]; then
    echo "[ERROR] 密码哈希生成失败：$PASS_HASH" >&2
    exit 1
fi

# 8) 保留或生成 JWT 密钥
JWT_SECRET="${EXISTING_JWT:-}"
if [ -z "$JWT_SECRET" ]; then
    JWT_SECRET="$(gen_secret)"
fi

CORS_ORIGINS="${EXISTING_CORS:-*}"

echo "[3/4] 正在写入 .env（仅保存不可逆哈希 LCSC_ADMIN_PASS_HASH，不保存明文密码）..."
cat > .env <<EOF
# 由 build.sh 自动生成（仅保存不可逆密码哈希，不包含管理员明文密码）
LCSC_PORT=${HOST_PORT}
LCSC_BIND_IP=${BIND_IP}

LCSC_DB_PATH=/var/www/html/data/lcsc.sqlite

LCSC_AUTOINSTALL=1
LCSC_EDITION=${EDITION}
LCSC_ADMIN_USER=${ADMIN_USER}
LCSC_ADMIN_PASS_HASH='${PASS_HASH}'

LCSC_JWT_SECRET=${JWT_SECRET}
CORS_ALLOW_ORIGINS=${CORS_ORIGINS}
LCSC_TZ=${APP_TZ}
EOF
if [ "$USE_CN_MIRROR" -eq 1 ]; then
    cat >> .env <<EOF

# 国内构建镜像源（由 build.sh 启用）
PHP_IMAGE=${BUILD_PHP_IMAGE}
COMPOSER_IMAGE=${BUILD_COMPOSER_IMAGE}
APK_MIRROR=${BUILD_APK_MIRROR}
COMPOSER_MIRROR=${BUILD_COMPOSER_MIRROR}
EOF
fi
chmod 600 .env

# 9) 启动单容器服务
echo "[4/4] 正在启动单容器后端..."
$COMPOSE_CMD up -d

echo ""
echo "=================================================="
echo "  单容器构建与启动完成！"
echo "  数据库引擎：SQLite 3（/var/www/html/data/lcsc.sqlite）"
echo "  后端 API 地址：http://127.0.0.1:${HOST_PORT}"
echo "  健康检查接口：http://127.0.0.1:${HOST_PORT}/api.php?action=auth.ping"
echo "  管理员账号：${ADMIN_USER}"
echo "  密码存储方式：PBKDF2-HMAC-SHA256(50000) -> bcrypt (\$2y\$10\$...)"
echo "  一键关闭命令：./build.sh stop"
echo "=================================================="
