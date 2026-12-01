#!/usr/bin/env bash
# Static guard: the app image builds on whichever PHP Home Assistant's Alpine
# has (1.1.2).
#
# Up to 1.1.1 the Dockerfile asked for PHP 8.3 by name (php83-fpm and the
# rest, /etc/php83, a php-fpm83 service), so the day Alpine drops PHP 8.3,
# as Alpine 3.23 dropped 8.2, every install's update would fail to build.
# Now it takes PHP 8.4, then 8.3, then 8.5, and nothing else in the image
# names a PHP version. tests/docker_persistence_test.sh runs the real image.
#
# Requires: bash, grep, find (no PHP or Docker needed).
set -uo pipefail
cd "$(dirname "$0")/.."

DOCKERFILE=bud_addon/Dockerfile
ETC=bud_addon/files/general/etc

fail=0
err() { echo "FAIL: $*" >&2; fail=1; }
ok()  { echo "  ok: $*"; }

echo "== App image checks =="

# 1. It tries PHP 8.4, then 8.3, then 8.5, and stops at the first one
if grep -qx 'ARG PHP_VERSIONS="84 83 85"' "$DOCKERFILE" \
    && grep -q 'for v in $PHP_VERSIONS; do' "$DOCKERFILE" \
    && grep -q 'echo "php$v" > /etc/bud-php;' "$DOCKERFILE" \
    && grep -A1 'echo "php$v" > /etc/bud-php;' "$DOCKERFILE" | grep -q 'break;'; then
    ok "tries PHP 8.4, then 8.3, then 8.5, and keeps the first one Alpine has"
else
    err "the Dockerfile doesn't pick from PHP_VERSIONS=\"84 83 85\" any more"
fi
if grep -q 'test -s /etc/bud-php || {' "$DOCKERFILE"; then
    ok "the build fails if Alpine has none of them"
else
    err "the build doesn't stop when Alpine has none of PHP_VERSIONS"
fi

# 2. The same extensions as before: PHP-FPM, pdo, pdo_sqlite, session,
#    simplexml and zip, and only those load
packages=$(grep -oE 'if apk add --no-cache [^;]+; then' "$DOCKERFILE" | sed 's/^if apk add --no-cache //; s/; then$//')
if [ "$packages" = '"php$v-fpm" "php$v-pdo" "php$v-pdo_sqlite" "php$v-session" "php$v-simplexml" "php$v-zip"' ]; then
    ok "installs PHP-FPM, pdo, pdo_sqlite, session, simplexml and zip"
else
    err "the PHP packages changed: $packages"
fi
loads=$(grep -oE "printf 'extension=%s\\\\n' [^>]+>" "$DOCKERFILE" | sed "s/^printf 'extension=%s\\\\n' //; s/ *>$//" | tr '\n' ' ')
if [ "$loads" = "pdo.so pdo_sqlite.so session.so simplexml.so zip.so " ] && grep -q '"/etc/$php/conf.d"/\*' "$DOCKERFILE"; then
    ok "loads only those extensions"
else
    err "the extensions the image loads changed: $loads"
fi

# 3. Nothing else names a PHP version
named=$(grep -rlE 'php-?(fpm)?8[0-9]|/etc/php8' "$DOCKERFILE" "$ETC" 2>/dev/null || true)
if [ -z "$named" ] && [ ! -e bud_addon/files/php83 ]; then
    ok "no PHP version names in the Dockerfile or the image's settings and services"
else
    err "a PHP version is named in: ${named:-bud_addon/files/php83}"
fi
if grep -qx 'COPY files/general /' "$DOCKERFILE"; then
    ok "the image gets files/general"
else
    err "the Dockerfile no longer copies files/general (and only that)"
fi

# 4. PHP-FPM: linked without its version (in a folder the Dockerfile makes,
#    the base image has no /usr/local/sbin) and started with BUD's own
#    settings, which listen where nginx sends pages
if grep -q 'mkdir -p /usr/local/sbin;' "$DOCKERFILE" \
    && grep -q 'ln -sf "/usr/sbin/php-fpm${php#php}" /usr/local/sbin/php-fpm;' "$DOCKERFILE"; then
    ok "PHP-FPM is linked as /usr/local/sbin/php-fpm"
else
    err "PHP-FPM isn't linked as /usr/local/sbin/php-fpm (or its folder isn't made)"
fi
# (git keeps the run scripts as plain files, the Dockerfile makes them
# executable)
if grep -qx 'exec /usr/local/sbin/php-fpm -R -F -y /etc/bud/php-fpm.conf' "$ETC/services.d/php-fpm/run" 2>/dev/null \
    && grep -q 'chmod +x /etc/services.d/\*/run' "$DOCKERFILE"; then
    ok "the php-fpm service starts it with /etc/bud/php-fpm.conf"
else
    err "services.d/php-fpm/run doesn't start /usr/local/sbin/php-fpm with /etc/bud/php-fpm.conf"
fi
conf="$ETC/bud/php-fpm.conf"
if grep -qx 'listen = 127.0.0.1:9000' "$conf" 2>/dev/null \
    && [ "$(grep -c 'fastcgi_pass 127.0.0.1:9000;' "$ETC/nginx/nginx.conf")" -ge 1 ] \
    && grep -qx 'ping.path = /php-fpm-ping' "$conf" \
    && ! grep -qE '^\s*include\s*=' "$conf"; then
    ok "PHP-FPM listens where nginx sends pages and reads no other settings file"
else
    err "$conf doesn't match nginx (listen 127.0.0.1:9000, ping.path) or includes another file"
fi

if [ "$fail" -ne 0 ]; then
    echo "App image checks FAILED" >&2
    exit 1
fi
echo "App image checks OK"
