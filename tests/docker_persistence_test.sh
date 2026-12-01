#!/usr/bin/env bash
# End-to-end persistence test: proves the database lives on the /data volume
# and survives the container being destroyed and recreated — which is exactly
# what happens when the Home Assistant add-on is updated or rebuilt.
#
#   1. Build the add-on image the same way the Supervisor does.
#   2. Run it with a host directory mounted at /data (as the Supervisor does).
#   3. Hit index.php so the app bootstraps its database.
#   4. Assert bud.db was created on the mounted volume and that NO SQLite
#      databases exist anywhere else in the container.
#   5. Check PHP: PHP-FPM has BUD's extensions and runs with
#      /etc/bud/php-fpm.conf, nginx and PHP-FPM stay up, every page answers
#      through them, and PHP logs nothing (with every warning and
#      deprecation shown, which Alpine's php.ini otherwise hides).
#   6. Write a canary row, destroy the container, start a brand-new one on
#      the same volume, and assert the canary survived.
#
# Requires: docker, curl. Override BUILD_FROM / PHP_VERSIONS / PORT via
# environment if needed (PHP_VERSIONS=85 builds the image with PHP 8.5).
set -euo pipefail
cd "$(dirname "$0")/.."

# By default BUILD_FROM is NOT passed — exactly how the HA Supervisor builds
# the add-on. The Dockerfile's default base image must therefore be valid
# (0.14.0 shipped without one and every real install failed to build, while
# CI stayed green because it always supplied its own BUILD_FROM).
BUILD_FROM="${BUILD_FROM:-}"
PHP_VERSIONS="${PHP_VERSIONS:-}"
IMAGE=bud-addon-test
NAME=bud-addon-test-run
PORT="${PORT:-8420}"
DATA_DIR=$(mktemp -d)
INI_DIR=$(mktemp -d)

cleanup() {
    docker rm -f "$NAME" >/dev/null 2>&1 || true
    docker run --rm -v "$DATA_DIR":/data "$IMAGE" sh -c 'rm -rf /data/*' 2>/dev/null || true
    rm -rf "$DATA_DIR" "$INI_DIR" 2>/dev/null || true
}
trap cleanup EXIT

build_args=()
[ -n "$BUILD_FROM" ] && build_args+=(--build-arg "BUILD_FROM=$BUILD_FROM")
[ -n "$PHP_VERSIONS" ] && build_args+=(--build-arg "PHP_VERSIONS=$PHP_VERSIONS")
if [ ${#build_args[@]} -gt 0 ]; then
    echo "== Docker persistence test (${build_args[*]}) =="
else
    echo "== Docker persistence test (Supervisor-style build, Dockerfile default base) =="
fi
docker build "${build_args[@]}" -t "$IMAGE" bud_addon

# The PHP the image picked (bud_addon/Dockerfile), and a setting for this
# test only that logs every PHP warning and deprecation
php=$(docker run --rm --entrypoint cat "$IMAGE" /etc/bud-php)
echo "  the image has $php"
printf 'error_reporting = -1\nlog_errors = On\n' > "$INI_DIR/99-test.ini"

start_container() {
    docker run -d --name "$NAME" -v "$DATA_DIR":/data \
        -v "$INI_DIR/99-test.ini:/etc/$php/conf.d/99-test.ini:ro" \
        -p "$PORT":8420 "$IMAGE" >/dev/null
}

wait_ready() {
    for i in $(seq 1 30); do
        curl -fsS "http://127.0.0.1:$PORT/index.php" >/dev/null 2>&1 && return 0
        sleep 2
    done
    echo "Container never became ready; logs:" >&2
    docker logs "$NAME" >&2
    return 1
}

start_container
wait_ready

# 1. The database must have been created on the mounted /data volume
docker exec "$NAME" test -f /data/bud.db
echo "  ok: bud.db created on the /data volume"

# 2. No SQLite databases anywhere else in the container (ephemeral storage)
strays=$(docker exec "$NAME" sh -c \
    "find / \( -path /proc -o -path /sys -o -path /dev -o -path /data \) -prune \
     -o \( -name '*.db' -o -name '*.sqlite' -o -name '*.sqlite3' \) -type f -print 2>/dev/null" || true)
if [ -n "$strays" ]; then
    echo "FAIL: database file(s) found on ephemeral container storage:" >&2
    echo "$strays" >&2
    exit 1
fi
echo "  ok: no database files on ephemeral storage"

# 3. PHP: BUD's extensions in PHP-FPM, its own settings file, both services
#    staying up (not restarting), and every page through nginx and PHP-FPM
modules=$(docker exec "$NAME" php-fpm -m)
for module in PDO pdo_sqlite session SimpleXML zip; do
    if ! grep -qx "$module" <<< "$modules"; then
        echo "FAIL: PHP-FPM doesn't have $module" >&2
        exit 1
    fi
done
echo "  ok: PHP-FPM has pdo, pdo_sqlite, session, simplexml and zip"
if ! docker exec "$NAME" ps -o args | grep -q '^php-fpm: master process (/etc/bud/php-fpm.conf)'; then
    echo "FAIL: PHP-FPM isn't running with /etc/bud/php-fpm.conf" >&2
    docker exec "$NAME" ps -o args >&2
    exit 1
fi
echo "  ok: PHP-FPM runs with /etc/bud/php-fpm.conf"
sleep 5
for service in nginx php-fpm; do
    status=$(docker exec "$NAME" s6-svstat "/run/service/$service" 2>&1 || true)
    if [[ ! $status =~ ^up\ \(pid\ [0-9]+.*\)\ ([0-9]+)\ seconds ]] || [ "${BASH_REMATCH[1]}" -lt 3 ]; then
        echo "FAIL: $service isn't staying up: $status" >&2
        exit 1
    fi
done
echo "  ok: nginx and PHP-FPM stay up"
PAGES="index.php tracking.php reporting.php administration.php company.php suppliers.php stock.php custody.php bundles.php receivers.php destruction.php s29.php reports.php analytics.php admin.php"
for page in $PAGES; do
    code=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/$page" || true)
    if [ "$code" != 200 ]; then
        echo "FAIL: $page answered $code through nginx and PHP-FPM" >&2
        exit 1
    fi
done
echo "  ok: every page answers through nginx and PHP-FPM"
# PHP's own messages reach the log through nginx ("FastCGI sent in stderr")
if docker logs "$NAME" 2>&1 | grep -E 'PHP (Warning|Notice|Deprecated|Fatal error|Parse error)'; then
    echo "FAIL: PHP reported problems while serving the pages (above)" >&2
    exit 1
fi
echo "  ok: nothing from PHP in the log"

# 4. Write a canary row, then destroy the container entirely
docker exec "$NAME" sqlite3 /data/bud.db \
    "INSERT INTO suppliers (name, notes) VALUES ('persistence-canary', 'written by docker_persistence_test.sh');"
docker rm -f "$NAME" >/dev/null
echo "  ok: canary written, container destroyed"

# 5. Brand-new container on the same volume, like an app update
start_container
wait_ready
count=$(docker exec "$NAME" sqlite3 /data/bud.db \
    "SELECT COUNT(*) FROM suppliers WHERE name = 'persistence-canary';")
if [ "$count" != "1" ]; then
    echo "FAIL: canary row did not survive container recreation (count=$count)" >&2
    exit 1
fi
echo "  ok: data survived container destruction and recreation"

echo "Docker persistence test OK"
