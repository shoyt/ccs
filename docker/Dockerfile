FROM php:8.6-cli-alpine@sha256:19c9ad299d11db9b15a2198c1e5aa8345b1907f0ac48731f50cf024d2b64221e AS extensions
RUN apk upgrade --no-cache \
    && apk add --no-cache postgresql-dev oniguruma-dev $PHPIZE_DEPS \
    && docker-php-ext-install -j2 pdo_pgsql mbstring pcntl

FROM php:8.6-fpm-alpine@sha256:31d659619113bbf45ca69dfb04c7220f095c2b814d58ea373204aaa237eeb2a1
RUN apk upgrade --no-cache \
    && apk add --no-cache libpq oniguruma postgresql18-client \
    && addgroup -g 10001 ccs && adduser -D -H -u 10001 -G ccs ccs \
    && rm -f /var/log/apk.log
COPY --from=extensions /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
RUN docker-php-ext-enable pdo_pgsql mbstring pcntl \
    && mkdir -p /run/ccs /backups /schedule /run/ccs-backup-state /run/ccs-verify-state \
    && chown ccs:ccs /run/ccs /backups /schedule /run/ccs-backup-state /run/ccs-verify-state \
    && rm -f /var/log/apk.log
WORKDIR /app
COPY docker/ccs.ini /usr/local/etc/php/conf.d/zz-ccs.ini
COPY --chown=ccs:ccs bootstrap.php composer.json ./
COPY --chown=ccs:ccs src src
COPY --chown=ccs:ccs bin bin
COPY --chown=ccs:ccs public public
COPY --chown=ccs:ccs database database
USER ccs
CMD ["php", "-S", "0.0.0.0:8080", "-t", "public", "public/index.php"]
