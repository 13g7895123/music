# 拋棄式整合測試用 PHP 映像（與 backend/Dockerfile 同版本）
# 只用於 music-sso-test-* 容器，不會進正式部署。
#
# CI4 啟動時需要 ext-intl（Locale），資料庫需要 mysqli／pdo_mysql。
FROM php:8.4.27-cli-alpine

RUN apk add --no-cache \
        icu-dev \
        unzip \
        curl \
    && docker-php-ext-install -j"$(nproc)" intl mysqli pdo_mysql

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
