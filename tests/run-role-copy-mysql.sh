#!/bin/sh
set -eu

repo_root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
test_image=${SPORTCRM_TEST_IMAGE:-sportcrm-app:latest}
test_vendor=${SPORTCRM_TEST_VENDOR:-$repo_root/vendor}
mysql_image=${SPORTCRM_MYSQL_TEST_IMAGE:-mysql:8.4}
task_workdir=$(mktemp -d /tmp/sportcrm-role-copy-mysql.XXXXXX)
rehearsal_container="sportcrm-role-copy-$(basename "$task_workdir")"

cleanup() {
    docker rm -f "$rehearsal_container" >/dev/null 2>&1 || true
    rm -rf "$task_workdir"
}
trap cleanup EXIT HUP INT TERM
mkdir "$task_workdir/socket"
chmod 0777 "$task_workdir/socket"

# Both containers have no network and no application data volumes. The database
# exists only in tmpfs; the socket directory is the only shared writable mount.
docker run -d --rm --pull=never --network none --read-only \
    --name "$rehearsal_container" \
    --tmpfs /tmp:rw,mode=1777 \
    --tmpfs /var/run/mysqld:rw,mode=1777 \
    --tmpfs /var/lib/mysql:rw,mode=1777,size=768m \
    --mount "type=bind,src=$task_workdir/socket,dst=/test-socket" \
    --env MYSQL_ROOT_PASSWORD=role-copy-rehearsal-only \
    --env MYSQL_DATABASE=role_copy_rehearsal \
    "$mysql_image" --skip-networking --socket=/test-socket/mysql.sock \
    --skip-log-bin --mysqlx=OFF --innodb-buffer-pool-size=64M --innodb-redo-log-capacity=64M >/dev/null

attempt=0
until docker exec "$rehearsal_container" sh -c 'test "$(cat /proc/1/comm)" = mysqld' >/dev/null 2>&1 \
    && docker exec "$rehearsal_container" mysql --socket=/test-socket/mysql.sock \
        --user=root --password=role-copy-rehearsal-only --database=role_copy_rehearsal \
        --batch --skip-column-names --execute='SELECT 1' >/dev/null 2>&1; do
    attempt=$((attempt + 1))
    if [ "$attempt" -ge 60 ]; then
        docker logs --tail 20 "$rehearsal_container"
        exit 1
    fi
    sleep 1
done

docker run --rm --pull=never --network none --read-only \
    --tmpfs /tmp:rw,mode=1777 \
    --tmpfs /var/www/html/storage:rw,mode=1777 \
    --tmpfs /var/www/html/bootstrap/cache:rw,mode=1777 \
    --mount "type=bind,src=$repo_root,dst=/var/www/html,readonly" \
    --mount "type=bind,src=$test_vendor,dst=/var/www/html/vendor,readonly" \
    --mount "type=bind,src=$task_workdir/socket,dst=/test-socket,readonly" \
    --workdir /var/www/html \
    --env SPORTCRM_ISOLATED_ROLE_COPY=yes \
    --env APP_ENV=testing \
    --env APP_CONFIG_CACHE=/tmp/role-copy-config.php \
    --env APP_KEY=base64:MTIzNDU2Nzg5MDEyMzQ1Njc4OTAxMjM0NTY3ODkwMTI= \
    --env DB_CONNECTION=mysql --env DB_URL= --env DB_HOST=localhost \
    --env DB_DATABASE=role_copy_rehearsal --env DB_SOCKET=/test-socket/mysql.sock \
    --env DB_USERNAME=root --env DB_PASSWORD=role-copy-rehearsal-only \
    --env CACHE_STORE=array --env SESSION_DRIVER=array --env QUEUE_CONNECTION=sync --env SYNC_ENABLED=false \
    --entrypoint sh "$test_image" -c '
        mkdir -p storage/framework/views storage/framework/cache/data storage/logs bootstrap/cache
        exec php tests/integration/role-copy-mysql.php
    '
