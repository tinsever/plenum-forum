#!/usr/bin/env bash
# Build the current sources and test them on disposable WSC installations:
# fresh installs, and updates from the published releases in $UPDATES.
# PHP_VERSION, DB_IMAGE and WCF_TAG select the environment.
set -euo pipefail
export COPYFILE_DISABLE=1
PHP_VERSION="${PHP_VERSION:-8.4}"
DB_IMAGE="${DB_IMAGE:-mariadb:11.4}"
# <forum release>:<account switcher release>. Beta 1 still contained the
# switcher, the first separate archive was released with Beta 3.
UPDATES="${UPDATES:-v1.0.0-beta.1:v1.0.0-beta.3 v1.0.0-beta.9:v1.0.0-beta.9}"
RELEASES=https://github.com/tinsever/plenum-forum/releases/download
FORUM=com.tinsever.forum.tar
SWITCHER=com.tinsever.wcf.accountSwitcher.tar

TMPDIR="$(cd "${TMPDIR:-/tmp}" && pwd)"
cd "$(dirname "$0")/.."
work="$(mktemp -d "$TMPDIR/plenum-check.XXXXXXXX")"
network='' db='' web=''
cleanup() {
	if [ -n "$web" ]; then docker rm -fv "$web" >/dev/null || true; fi
	if [ -n "$db" ]; then docker rm -fv "$db" >/dev/null || true; fi
	if [ -n "$network" ]; then docker network rm "$network" >/dev/null || true; fi
	rm -rf "$work"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM HUP

# Copy the working sources, including uncommitted changes. Never reuse build/ or dev/.
cp -R scripts forum account-switcher patches "$work/"
cd "$work"
echo "Building the PHP $PHP_VERSION integration image..."
image="$(docker build --load -q --build-arg "PHP_VERSION=$PHP_VERSION" - < scripts/integration.Dockerfile)"
./scripts/fetch-vendor.sh
./scripts/build-importer.sh
WCF_DIR="$work/vendor-ref/WCF" ./scripts/build-setup.sh

mkdir -p app/build/packages/current app/dev/www
curl -fsSL --retry 3 https://raw.githubusercontent.com/WoltLab/WCF/5.2.21/wcfsetup/setup/db/install.sql \
	-o app/build/install-5.2.sql
cat > app/dev/www/wsc-dev-config-55.json <<'JSON'
{
	"setup": {
		"database": { "auto": true, "host": "db", "username": "root", "password": "fixture" },
		"useDefaultInstallPath": true,
		"forceStaticCookiePrefix": true
	},
	"configuration": { "option": { "enable_debug_mode": "1", "enable_developer_tools": "1" } },
	"user": [
		{ "username": "alice", "password": "alice", "email": "alice@example.test" },
		{ "username": "bob", "password": "bob", "email": "bob@example.test" }
	]
}
JSON

# WSC derives each database name from its install directory.
for site in unreadcheck importcheck; do
	mkdir "app/dev/www/$site"
	cp build/WCFSetup.tar.gz build/install.php build/test.php "app/dev/www/$site/"
done

# The update sites start with the core and the old forum release.
bundled=build/wcfsetup-stage/install/packages
find "$bundled" -type f ! -name com.woltlab.wcf.tar -delete
site_name() { echo "updatecheck$(tr -dc '[:alnum:]' <<<"${1%%:*}")"; }
for update in $UPDATES; do
	site="app/dev/www/$(site_name "$update")"
	mkdir -p "$site" "app/build/packages/$update"
	curl -fsSL --retry 3 "$RELEASES/${update%%:*}/$FORUM" -o "app/build/packages/$update/$FORUM"
	curl -fsSL --retry 3 "$RELEASES/${update##*:}/$SWITCHER" -o "app/build/packages/$update/$SWITCHER"
	cp "app/build/packages/$update/$FORUM" "$bundled/"
	tar --format=ustar -czf "$site/WCFSetup.tar.gz" -C build/wcfsetup-stage setup install
	cp build/install.php build/test.php "$site/"
done

# Besides the packages as they are, build them as the stable release and as the
# patch release after it. This checks that every version can update to the next.
version() { sed -n 's|.*<version>\(.*\)</version>.*|\1|p' | head -1; }
cp "build/packages/$FORUM" "build/packages/$SWITCHER" app/build/packages/current/
for step in stable next; do
	for package in forum account-switcher; do
		number="$(version < "$package/package.xml")"
		number="${number%% *}"
		if [ "$step" = next ]; then number="${number%.*}.$((${number##*.} + 1))"; fi
		sed -i.bak "s|<version>.*</version>|<version>$number</version>|" "$package/package.xml"
	done
	./scripts/build-package.sh
	mkdir "app/build/packages/$step"
	cp "build/packages/$FORUM" "build/packages/$SWITCHER" "app/build/packages/$step/"
done
mv scripts app/

network="$(docker network create --internal "${work##*/}")"
db="$(docker create --network "$network" --network-alias db -e MYSQL_ROOT_PASSWORD=fixture "$DB_IMAGE")"
web="$(docker create --network "$network" -e PHP_CLI_SERVER_WORKERS=6 "$image")"
docker cp app/. "$web:/app"
docker start "$db" "$web" >/dev/null
deadline=$((SECONDS + 90))
until docker exec "$web" php -r 'new PDO("mysql:host=db", "root", "fixture");' >/dev/null 2>&1; do
	if (( SECONDS >= deadline )); then
		docker logs "$db" >&2
		exit 1
	fi
	sleep 1
done

install_site() { docker exec "$web" python3 scripts/dev_install.py "http://localhost/$1/"; }

check_import() {
	install_site importcheck
	docker exec "$web" php scripts/check-importer-labels.php dev/www/importcheck
	docker exec "$web" php scripts/check-import.php dev/www/importcheck /app/build/install-5.2.sql
}

# Install the old packages, add data and update through the package upload.
check_updates() {
	local update="$1" site previous step archive from to updated
	site="$(site_name "$update")"
	install() { docker exec "$web" python3 scripts/install_package.py "build/packages/$1" "http://localhost/$site/"; }
	check() { docker exec "$web" php scripts/check-update.php "dev/www/$site" "$@"; }
	install_site "$site"
	check seed
	install "$update/$SWITCHER"
	check snapshot
	previous="$update"
	for step in current stable next; do
		updated=''
		for archive in "$FORUM" "$SWITCHER"; do
			from="$(tar -xOf "app/build/packages/$previous/$archive" package.xml | version)"
			to="$(tar -xOf "app/build/packages/$step/$archive" package.xml | version)"
			if [ "$from" = "$to" ]; then
				echo "$archive: $from is already installed"
				continue
			fi
			echo "Updating $archive from $from to $to"
			install "$step/$archive"
			updated=1
		done
		if [ -z "$updated" ]; then continue; fi
		check compare dev/www/unreadcheck "$step"
		previous="$step"
	done
}

# Each site has its own directory and database, so they can run at the same time.
# The output of each job is printed as a whole once all of them have finished.
pids=() names=()
start() {
	local name="$1"
	shift
	( set -e; trap - EXIT; "$@" ) > "$work/$name.log" 2>&1 &
	pids+=($!)
	names+=("$name")
}
finish() {
	local failed='' i
	for i in "${!pids[@]}"; do
		if ! wait "${pids[$i]}"; then failed="$failed ${names[$i]}"; fi
		echo "=== ${names[$i]}"
		cat "$work/${names[$i]}.log"
	done
	pids=() names=()
	if [ -n "$failed" ]; then
		echo "Failed:$failed" >&2
		exit 1
	fi
}

install_site unreadcheck
start import check_import
for update in $UPDATES; do start "$(site_name "$update")" check_updates "$update"; done
finish

# The unread checks change the fresh install, which is the reference for the updates.
docker exec "$web" php scripts/check-unread.php dev/www/unreadcheck

# The site has to work after both packages are gone.
uninstall() {
	local id
	id="$(docker exec "$web" php -r 'require $argv[1];
		$db = new PDO("mysql:host=$dbHost;dbname=$dbName", $dbUser, $dbPassword);
		$statement = $db->prepare("SELECT packageID FROM wcf1_package WHERE package = ?");
		$statement->execute([$argv[2]]);
		echo $statement->fetchColumn();
	' dev/www/unreadcheck/config.inc.php "$1")"
	echo "Uninstalling $1"
	docker exec "$web" python3 scripts/uninstall_package.py "$id" http://localhost/unreadcheck/
	docker exec "$web" python3 -c 'import urllib.request; urllib.request.urlopen("http://localhost/unreadcheck/")'
}
uninstall com.tinsever.wcf.accountSwitcher
uninstall com.tinsever.forum
