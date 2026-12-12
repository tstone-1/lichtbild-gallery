#!/usr/bin/env bash
# Exercise reset and snapshot without a database or any real server process.
set -eu
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
mkdir "$tmp/tools" "$tmp/bin"
cp "$(dirname "$0")/../tools/devenv.sh" "$tmp/tools/"
export LICHTBILD_DEVENV="$tmp"
source "$tmp/tools/devenv.sh" source-only
MARIADB_PREFIX="$tmp"
DB_PREFIX=example_
db_running() { touch "$tmp/database-access"; }
mysql_client() { touch "$tmp/sql"; }
mkdir -p "$SNAPSHOT_DIR"
printf 'old\n-- Dump completed on test\n' > "$BASELINE_SQL"
for failure in 'exit 0' 'echo "-- Dump completed on test"; exit 1'; do
	printf '%s\n' '#!/bin/sh' 'echo partial' "$failure" > "$tmp/bin/mariadb-dump"
	chmod +x "$tmp/bin/mariadb-dump"
	if (cmd_snapshot) 2>/dev/null; then exit 1; fi
	grep -qx old "$BASELINE_SQL"
	complete_dump "$BASELINE_SQL"
	rm "$tmp/database-access"
done
printf 'partial\n' > "$BASELINE_SQL"
if (cmd_reset) 2>/dev/null; then exit 1; fi
[ ! -e "$tmp/sql" ] && [ ! -e "$tmp/database-access" ] || exit 1
printf '%s\n' '#!/bin/sh' 'echo new' 'echo "-- Dump completed on test"' > "$tmp/bin/mariadb-dump"
cmd_snapshot
grep -qx new "$BASELINE_SQL"
echo '[OK] partial dumps preserve baseline, incomplete resets refuse, complete dumps replace'

# Simulate a reused PID and a matching server without ever signalling a process.
echo 123 > "$ENV_DIR/web.pid"
kill() { echo "$*" > "$tmp/signal"; }
ps() { echo unrelated; }
stop_web
[ ! -e "$tmp/signal" ]
ps() { echo "$PHP_BIN -S localhost:$WP_PORT -t $WP_DIR $ENV_DIR/router.php"; }
stop_web
grep -qx 123 "$tmp/signal"
echo '[OK] stop only signals this environment server'

# Route synthetic files through the same generated router the server loads.
mkdir -p "$tmp/checkout/assets" "$tmp/wordpress/wp-content/plugins"
ln -s "$tmp/checkout" "$tmp/wordpress/wp-content/plugins/lichtbild-gallery"
touch "$tmp/checkout/fixture.json" "$tmp/checkout/assets/style.css"
write_router
php -r '
foreach ( array( "fixture.json" => 404, "assets/style.css" => 200 ) as $name => $expected ) {
	http_response_code( 200 );
	$_SERVER["REQUEST_URI"] = "/wp-content/plugins/lichtbild-gallery/" . $name;
	$handled = require $argv[1];
	if ( ( 404 === $expected ) !== $handled || $expected !== http_response_code() ) {
		exit( 1 );
	}
}' "$ENV_DIR/router.php"
echo '[OK] linked plugin serves assets and keeps fixtures private'
