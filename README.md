# LCSC 硬件资产管理 — 单容器无头 API 后端（Docker + SQLite）

基于 PHP 8.3 FPM + Nginx + SQLite 3 的**单容器**无头 REST/Action API 服务，专为个人库存轻量自部署设计，支持无状态 Bearer JWT 鉴权、第三方 `X-API-Key` 鉴权与跨域 CORS 控制。

## 1. 一键构建、启动与关闭（推荐）

运行交互式脚本 [build.sh](build.sh)，按提示输入宿主机映射端口、管理员用户名和密码，并选择是否使用国内镜像源（DaoCloud Docker + 阿里云 APK/Composer）构建（脚本使用与前端一致的 `PBKDF2-HMAC-SHA256` + `bcrypt` 不可逆加密保存至 `.env` 的 `LCSC_ADMIN_PASS_HASH`，不落盘明文密码），随后自动构建单容器镜像并启动服务：

```bash
chmod +x build.sh
./build.sh          # 构建并启动单容器后端
./build.sh stop     # 一键关闭后端容器（保留 SQLite 持久化数据卷）
./build.sh restart  # 重启容器
./build.sh status   # 查看容器状态
./build.sh logs     # 查看容器日志
```

## 2. Docker Compose 手动启动

```bash
cp .env.example .env
# 编辑 .env 修改 LCSC_ADMIN_PASS（或通过 build.sh 生成 LCSC_ADMIN_PASS_HASH）、LCSC_JWT_SECRET 与 CORS_ALLOW_ORIGINS
docker compose up -d --build
```

服务默认监听 `8080` 端口：
- 健康检查：`GET http://localhost:8080/api.php?action=auth.ping`
- 统一 API：`http://localhost:8080/api.php?action=<module>.<method>`
- 第三方 API：`http://localhost:8080/external_api.php?action=<module>.<method>`

## 3. 单独打包运行单容器 Docker 镜像

```bash
docker build -t lcsc-backend:latest .
docker run -d \
  --name lcsc-backend \
  -p 8080:80 \
  -e LCSC_AUTOINSTALL=1 \
  -e LCSC_EDITION=personal \
  -e LCSC_DB_PATH=/var/www/html/data/lcsc.sqlite \
  -e LCSC_ADMIN_USER=admin \
  -e LCSC_ADMIN_PASS='Str0ng#Pass123' \
  -e LCSC_JWT_SECRET='replace-with-random-secret' \
  -e CORS_ALLOW_ORIGINS='https://your-frontend.pages.dev,https://your-frontend.workers.dev' \
  -v lcsc_data:/var/www/html \
  lcsc-backend:latest
```

## 4. 环境变量说明

| 变量 | 说明 |
|---|---|
| `LCSC_DB_PATH` | SQLite 数据库文件路径（默认 `/var/www/html/data/lcsc.sqlite`） |
| `CORS_ALLOW_ORIGINS` | 允许跨域的前端域名，`*` 或逗号分隔（支持通配符如 `https://*.pages.dev`） |
| `LCSC_JWT_SECRET` | Bearer JWT HMAC-SHA256 签名密钥（留空时首次启动自动生成 `.jwt_secret`） |
| `LCSC_AUTOINSTALL` | 设为 `1` 时容器启动自动初始化 SQLite 库表与管理员；设为 `0` 时可通过前端 `/install` 向导安装 |
| `LCSC_EDITION` | 默认 `personal`（个人版）；也支持 `studio`（团队版） |
