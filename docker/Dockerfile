FROM stevenhoyt/ccs:alpine-build-inputs-rc.6@sha256:a071e6ca65c336885edc472fd90afe6592aee8788f171306d61caa9db70a698b AS ccs_apks

FROM php:8.6-cli-alpine@sha256:19c9ad299d11db9b15a2198c1e5aa8345b1907f0ac48731f50cf024d2b64221e AS extensions
RUN --network=none --mount=type=bind,from=ccs_apks,target=/ccs-apks \
    --mount=type=bind,from=ccs_apks,source=/repositories,target=/etc/apk/repositories \
    apk upgrade --no-cache \
    && apk add --no-cache postgresql-dev oniguruma-dev $PHPIZE_DEPS \
    && docker-php-ext-install -j2 pdo_pgsql mbstring pcntl

FROM php:8.6-fpm-alpine@sha256:31d659619113bbf45ca69dfb04c7220f095c2b814d58ea373204aaa237eeb2a1
# Preserve the locked system accounts' original rc.5 creation day (20797, 2026-12-10).
# Exclude mutable repository indexes from the installed runtime.
RUN --network=none --mount=type=bind,from=ccs_apks,target=/ccs-apks \
    --mount=type=bind,from=ccs_apks,source=/repositories,target=/etc/apk/repositories \
    apk upgrade --no-cache \
    && apk add --no-cache libpq oniguruma postgresql18-client \
    && addgroup -g 10001 ccs && adduser -D -H -u 10001 -G ccs ccs \
    && sed -E -i '/^(ccs|postgres|klogd):[!*]+:[0-9]+:/s/^([^:]+:[!*]+:)[0-9]+:/\120797:/' /etc/shadow /etc/shadow- \
    && rm -f /var/cache/apk/APKINDEX.*.tar.gz /var/log/apk.log
COPY --from=extensions /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
RUN --network=none --mount=type=bind,from=ccs_apks,target=/ccs-apks \
    --mount=type=bind,from=ccs_apks,source=/repositories,target=/etc/apk/repositories \
    docker-php-ext-enable pdo_pgsql mbstring pcntl \
    && mkdir -p /run/ccs /backups /schedule /run/ccs-backup-state /run/ccs-verify-state \
    && chown ccs:ccs /run/ccs /backups /schedule /run/ccs-backup-state /run/ccs-verify-state \
    && rm -f /var/log/apk.log
WORKDIR /app
COPY --chmod=0755 docker/ccs.ini /usr/local/etc/php/conf.d/zz-ccs.ini
COPY --chmod=0755 --chown=ccs:ccs bootstrap.php composer.json ./
COPY --chmod=0755 --chown=ccs:ccs src src
COPY --chmod=0755 --chown=ccs:ccs bin bin
COPY --chmod=0755 --chown=ccs:ccs public public
COPY --chmod=0755 --chown=ccs:ccs database database
USER ccs
CMD ["php", "-S", "0.0.0.0:8080", "-t", "public", "public/index.php"]
