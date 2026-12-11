# LCSC 硬件资产管理 —— 单容器无头 API 后端运行镜像（Nginx + PHP-FPM 8.3 + SQLite 3）
#
# 构建：docker build -t lcsc-backend ./backend
# 运行：docker run -d -p 8080:80 -v lcsc_data:/var/www/html lcsc-backend

ARG COMPOSER_IMAGE=composer:2
ARG PHP_IMAGE=php:8.3-fpm-alpine

FROM ${COMPOSER_IMAGE} AS vendor
ARG COMPOSER_MIRROR=
ENV COMPOSER_PROCESS_TIMEOUT=600
WORKDIR /app
COPY composer.json ./
RUN set -eu; \
    echo "[lcsc] composer source: ${COMPOSER_MIRROR:-official}"; \
    if [ -n "$COMPOSER_MIRROR" ]; then export COMPOSER_REPO_PACKAGIST="$COMPOSER_MIRROR"; fi; \
    composer install \
        --no-dev --no-interaction --no-progress --prefer-dist --no-scripts \
        --ignore-platform-reqs

FROM ${PHP_IMAGE}

ARG APK_MIRROR=
ENV TZ=Asia/Shanghai

RUN set -eux; \
    echo "[lcsc] apk source: ${APK_MIRROR:-official}"; \
    if [ -n "$APK_MIRROR" ]; then \
        host="${APK_MIRROR#http://}"; host="${host#https://}"; host="${host%/}"; host="${host%/alpine}"; \
        sed -i -E "s#https?://(dl-cdn|cdn)\.alpinelinux\.org(/alpine)?/#https://${host}/alpine/#g" /etc/apk/repositories; \
        cat /etc/apk/repositories; \
    fi; \
    apk add --no-cache \
        nginx \
        ca-certificates \
        sqlite \
        libzip-dev libpng-dev libjpeg-turbo-dev freetype-dev oniguruma-dev \
        su-exec tzdata wget; \
    update-ca-certificates; \
    docker-php-ext-configure gd --with-freetype --with-jpeg; \
    docker-php-ext-install -j"$(nproc)" mbstring zip gd; \
    rm -rf /var/cache/apk/*

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-lcsc.ini
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-lcsc.conf
COPY deploy/nginx.conf /etc/nginx/http.d/default.conf
COPY deploy/nginx-cors-headers.conf /etc/nginx/snippets/lcsc-cors-headers.conf
COPY docker/entrypoint.sh /usr/local/bin/lcsc-entrypoint
RUN chmod +x /usr/local/bin/lcsc-entrypoint && mkdir -p /run/nginx /etc/nginx/snippets \
    && printf 'map $http_origin $lcsc_cors_origin {\n    default "*";\n}\nmap $http_origin $lcsc_cors_vary {\n    default "";\n}\n' > /etc/nginx/http.d/00-cors-map.conf

WORKDIR /opt/lcsc
COPY app /opt/lcsc/app
COPY modules /opt/lcsc/modules
COPY .htaccess composer.json version.json release-manifest.json /opt/lcsc/
COPY api.php external_api.php config.php install.php /opt/lcsc/
COPY uploads/.htaccess /opt/lcsc/uploads/.htaccess
COPY updates/.htaccess /opt/lcsc/updates/.htaccess
COPY backups/.gitkeep /opt/lcsc/backups/.gitkeep
COPY --from=vendor /app/vendor /opt/lcsc/vendor

RUN mkdir -p /opt/lcsc/data /var/www/html/data /var/lib/php/sessions \
    && chown -R www-data:www-data /opt/lcsc /var/www/html /var/lib/php/sessions

EXPOSE 80
STOPSIGNAL SIGTERM
HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
    CMD wget -qO- http://127.0.0.1/api.php?action=auth.ping >/dev/null || exit 1
ENTRYPOINT ["/usr/local/bin/lcsc-entrypoint"]
