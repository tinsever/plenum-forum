#!/usr/bin/env bash
# Install WoltLab Core and the current Plenum into disposable build containers.
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd)"
core="${WCF_DIR:-$root/vendor-ref/WCF}"
out="${1:-$root/build/playground/playground}"
mkdir -p "$out"
out="$(cd "$out" && pwd)"
work="$(mktemp -d "${TMPDIR:-/tmp}/plenum-playground.XXXXXXXX")"
network='' database='' web=''
cleanup() {
    if [ -n "$web" ]; then docker rm -fv "$web" >/dev/null || true; fi
    if [ -n "$database" ]; then docker rm -fv "$database" >/dev/null || true; fi
    if [ -n "$network" ]; then docker network rm "$network" >/dev/null || true; fi
    rm -rf "$work"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM HUP

cp -R "$root/scripts" "$root/forum" "$root/account-switcher" "$work/"
WCF_DIR="$core" "$work/scripts/build-setup.sh" >/dev/null
site='dev/www/playground/site'
mkdir -p "$work/app/$site"
cp "$work/build/WCFSetup.tar.gz" "$work/build/install.php" "$work/build/test.php" "$work/app/$site/"
cp "$root/scripts/dev_install.py" "$root/scripts/dev-router.php" "$root/scripts/playground/seed.php" "$work/app/"
cat > "$work/app/dev/www/wsc-dev-config-55.json" <<'JSON'
{
    "setup": {
        "database": { "auto": true, "host": "db", "username": "root", "password": "fixture" },
        "useDefaultInstallPath": true,
        "forceStaticCookiePrefix": true
    },
    "configuration": { "option": { "page_title": "Plenum", "mail_use_php_mail": "1" } },
    "user": [
        { "username": "Demo", "password": "plenum-demo", "email": "demo@example.test" },
        { "username": "Mara", "password": "plenum-mara", "email": "mara@example.test" }
    ]
}
JSON

image="${PLENUM_PLAYGROUND_PHP_IMAGE:-}"
if [ -z "$image" ]; then
    image="$(docker build --load -q - < "$root/scripts/integration.Dockerfile")"
fi
network="$(docker network create --internal "${work##*/}")"
database="$(docker create --network "$network" --network-alias db -e MARIADB_ROOT_PASSWORD=fixture mariadb:11.4)"
web="$(docker create --network "$network" --workdir /app "$image" php -S 127.0.0.1:80 -t dev/www /app/dev-router.php)"
docker cp "$work/app/." "$web:/app"
docker start "$database" "$web" >/dev/null
deadline=$((SECONDS + 60))
until docker exec "$database" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; do
    if (( SECONDS >= deadline )); then docker logs "$database" >&2; exit 1; fi
    sleep 1
done

docker exec "$web" python3 /app/dev_install.py 'http://localhost/playground/site/'
docker exec "$web" php /app/seed.php "/app/$site" > "$work/seed.log"
if ! grep -Fxq "Sample forum created." "$work/seed.log"; then
    sed -n '/<title>/p; /exceptionFieldValue.*SQLSTATE/p' "$work/seed.log" >&2
    exit 1
fi
mkdir "$work/snapshot"
docker cp "$web:/app/$site/." "$work/snapshot"
db_name="$(docker exec "$web" php -r 'require $argv[1]; echo $dbName;' "/app/$site/config.inc.php")"
patch --batch -d "$work/snapshot" -p1 < "$root/scripts/playground/core-playground.patch"
docker exec -e MYSQL_PWD=fixture "$database" mariadb-dump -uroot --default-character-set=utf8mb4 --hex-blob --compact --skip-add-drop-table \
    --skip-add-locks --skip-disable-keys --skip-lock-tables "$db_name" > "$work/database.sql"
python3 "$root/scripts/playground/pack-snapshot.py" "$work/snapshot" "$work/database.sql" "$out"
