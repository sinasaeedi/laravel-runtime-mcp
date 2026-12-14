#!/usr/bin/env bash
# The fresh-app check of the v1.0.0 release (release/v1.0.0-checklist.md). Not shipped (.gitattributes).
#
# It installs this checkout into a new Laravel app the way an operator does, and proves that install, key, doctor,
# token and make-tool work there, and that the endpoint answers a 2026-07-28 client and a legacy client.
#
#   scripts/fresh-app-check.sh <laravel major: 12|13> <database: pgsql|mysql|mariadb>
#   scripts/fresh-app-check.sh all       every pair, one after the other
#   scripts/fresh-app-check.sh clean     drop the check's databases and roles, and remove its folder
#
# Needs PHP with pdo_pgsql and pdo_mysql (8.3 or later for Laravel 13), Composer, curl, git and the databases of
# docker-compose.yml:  docker compose up -d --wait pgsql mysql mariadb
#
# The package is what `git archive` gives for the checkout (export-ignore applied), with the uncommitted changes to
# tracked files (`git stash create`). A new file that is not tracked yet is not in it.
#
# Environment (all optional):
#   RMCP_FRESH_DIR     the folder for the apps (default: $HOME/rmcp-fresh-app-check). Never /tmp: it can be cleared.
#   RMCP_DB_HOST       127.0.0.1
#   RMCP_PGSQL_PORT    55432     RMCP_MYSQL_PORT 53306     RMCP_MARIADB_PORT 53307   (as docker-compose.yml)
#   RMCP_HTTP_PORT     8000
#   RMCP_VERSION       1.0.0-beta.1   the version the path repository gives the package
#
# The keys and tokens it makes stay in the app folders (install.out, .env); it never prints one.
set -euo pipefail

PACKAGE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
FRESH_DIR="${RMCP_FRESH_DIR:-$HOME/rmcp-fresh-app-check}"
DB_HOST="${RMCP_DB_HOST:-127.0.0.1}"
HTTP_PORT="${RMCP_HTTP_PORT:-8000}"
VERSION="${RMCP_VERSION:-1.0.0-beta.1}"
HOST="fresh.test"
DB_PASSWORD="secret"
ROLE_PASSWORD="fresh-secret"

# The marker lines of runtime-mcp:install (InstallCommand::SQL_BEGIN and the others). ReleaseFilesTest keeps them equal.
SQL_BEGIN='-- runtime-mcp:install role SQL begins'
SQL_END='-- runtime-mcp:install role SQL ends'
CONNECTION_BEGIN='// runtime-mcp:install connection begins'
CONNECTION_END='// runtime-mcp:install connection ends'
ENV_BEGIN='# runtime-mcp:install env lines begin'
ENV_END='# runtime-mcp:install env lines end'

SERVER_PID=""

fail() { echo "FAIL: $*" >&2; exit 1; }
step() { echo "== $*"; }

stop_server() {
    if [ -n "$SERVER_PID" ]; then
        kill "$SERVER_PID" 2>/dev/null || true
        wait "$SERVER_PID" 2>/dev/null || true
        SERVER_PID=""
    fi
}
trap stop_server EXIT

port_of() {
    case "$1" in
        pgsql) echo "${RMCP_PGSQL_PORT:-55432}" ;;
        mysql) echo "${RMCP_MYSQL_PORT:-53306}" ;;
        mariadb) echo "${RMCP_MARIADB_PORT:-53307}" ;;
        *) fail "unknown database [$1]: pgsql, mysql or mariadb" ;;
    esac
}

# Runs the SQL on stdin as the database superuser of docker-compose.yml, one statement per ';' at a line end, with
# comment lines left out (as tests/Support/InstallOutput::runSql() does). Arguments: driver, port, database ('' = none).
super_sql() {
    php -r '
        [, $driver, $port, $db, $host, $password] = $argv;
        $dsn = $driver === "pgsql"
            ? "pgsql:host={$host};port={$port};dbname=".($db === "" ? "postgres" : $db)
            : "mysql:host={$host};port={$port}".($db === "" ? "" : ";dbname={$db}");
        $pdo = new PDO($dsn, $driver === "pgsql" ? "postgres" : "root", $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $lines = array_filter(explode("\n", stream_get_contents(STDIN)), fn (string $l): bool => ! str_starts_with(ltrim($l), "--"));
        foreach (preg_split("/;\s*(?:\n|$)/", implode("\n", $lines)) ?: [] as $statement) {
            if (trim($statement) !== "") {
                $pdo->exec($statement);
            }
        }
    ' -- "$1" "$2" "$3" "$DB_HOST" "$DB_PASSWORD"
}

# Sets KEY=VALUE in .env: replaces the line (also a commented "# KEY=" line), or appends it.
set_env() {
    php -r '
        [, $file, $key, $value] = $argv;
        $text = (string) file_get_contents($file);
        $new = preg_replace_callback("/^#?\s*".preg_quote($key, "/")."=.*$/m", fn (): string => "{$key}={$value}", $text, 1, $count);
        file_put_contents($file, $count === 1 ? $new : rtrim($text, "\n")."\n{$key}={$value}\n");
    ' -- "$APP/.env" "$1" "$2"
}

# Replaces one exact text in a file; fails when the text is not there exactly once.
replace_in() {
    php -r '
        [, $file, $old, $new] = $argv;
        $text = file_get_contents($file);
        if (substr_count($text, $old) !== 1) { fwrite(STDERR, "not exactly once in {$file}: {$old}\n"); exit(1); }
        file_put_contents($file, str_replace($old, $new, $text));
    ' -- "$1" "$2" "$3"
}

# The lines strictly between two marker lines of a file (white space around a marker ignored).
between() {
    awk -v b="$2" -v e="$3" '{ l = $0; sub(/^[ \t]+/, "", l); sub(/[ \t\r]+$/, "", l) } l == e { f = 0 } f { print } l == b { f = 1 }' "$1"
}

artisan() { (cd "$APP" && php artisan "$@" --no-ansi); }

# A Composer command, tried three times: a slow answer from Packagist (curl error 28) fails one try.
composer_retry() {
    local try
    for try in 1 2 3; do
        if COMPOSER_PROCESS_TIMEOUT=0 composer "$@"; then return 0; fi
        echo "   composer failed (try $try of 3)" >&2
        sleep 5
    done
    fail "composer $* failed three times"
}

# Exit code of runtime-mcp:doctor, its output in doctor-<label>.out.
doctor_exit() {
    local code=0
    artisan runtime-mcp:doctor > "$APP/doctor-$1.out" 2>&1 || code=$?
    echo "$code"
}

expect_doctor() {
    local got
    got="$(doctor_exit "$2")"
    [ "$got" = "$1" ] || fail "doctor ($2) exited $got, expected $1 (see $APP/doctor-$2.out)"
    echo "   doctor ($2): exit $got"
}

# POST one JSON-RPC body to /mcp. Arguments: output file, credential, body, extra header lines (each 'Name: value').
# Prints the HTTP status. The Host is the host of APP_URL; --noproxy keeps a proxy out (it would change the Host).
post() {
    local out="$1" credential="$2" body="$3"
    shift 3
    local headers=(-H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream')
    [ -n "$credential" ] && headers+=(-H "Authorization: Bearer $credential")
    for h in "$@"; do headers+=(-H "$h"); done
    curl -sS --noproxy '*' --resolve "$HOST:$HTTP_PORT:127.0.0.1" -o "$out" -D "$out.headers" -w '%{http_code}' \
        "${headers[@]}" --data "$body" "http://$HOST:$HTTP_PORT/mcp"
}

# Checks a JSON-RPC result. Arguments: file, what ('envelope' | 'prompt-listed' | 'prompt-not-listed' | 'prompt-text' | 'error').
check_json() {
    php -r '
        [, $file, $what, $environment] = $argv;
        $json = json_decode((string) file_get_contents($file), true);
        $ok = match ($what) {
            "envelope" => ($json["result"]["structuredContent"]["environment"] ?? null) === $environment
                && ($json["result"]["structuredContent"]["status"] ?? null) === "ok"
                && ($json["result"]["isError"] ?? false) === false,
            "prompt-listed" => in_array("health_check", array_column($json["result"]["prompts"] ?? [], "name"), true),
            "prompt-not-listed" => is_array($json["result"]["prompts"] ?? null)
                && ! in_array("health_check", array_column($json["result"]["prompts"], "name"), true),
            "prompt-text" => is_string($json["result"]["messages"][0]["content"]["text"] ?? null),
            "error" => isset($json["error"]),
        };
        if (! $ok) { fwrite(STDERR, "unexpected answer ({$what}) in {$file}\n"); exit(1); }
    ' -- "$1" "$2" "staging"
}

MODERN_META='"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{},"io.modelcontextprotocol/clientInfo":{"name":"fresh-app-check","version":"1.0.0"}}'

# One tools/call in both eras: a 2026-07-28 request, then initialize and a legacy request.
call_tool_both_eras() {
    local credential="$1" tool="$2" arguments="$3" label="$4" code
    code="$(post "$APP/http-$label-$tool-modern.json" "$credential" \
        "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/call\",\"params\":{\"name\":\"$tool\",\"arguments\":$arguments,$MODERN_META}}" \
        'MCP-Protocol-Version: 2026-07-28' 'Mcp-Method: tools/call' "Mcp-Name: $tool")"
    [ "$code" = 200 ] || fail "$tool (2026-07-28, $label): HTTP $code"
    check_json "$APP/http-$label-$tool-modern.json" envelope
    code="$(post "$APP/http-$label-initialize.json" "$credential" \
        '{"jsonrpc":"2.0","id":2,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"fresh-app-check","version":"1.0.0"}}}')"
    [ "$code" = 200 ] || fail "initialize ($label): HTTP $code"
    code="$(post "$APP/http-$label-$tool-legacy.json" "$credential" \
        "{\"jsonrpc\":\"2.0\",\"id\":3,\"method\":\"tools/call\",\"params\":{\"name\":\"$tool\",\"arguments\":$arguments}}" \
        'MCP-Protocol-Version: 2025-11-25')"
    [ "$code" = 200 ] || fail "$tool (legacy, $label): HTTP $code"
    check_json "$APP/http-$label-$tool-legacy.json" envelope
    echo "   $tool ($label): ok in both eras, environment staging"
}

start_server() {
    # The PHP built-in server, as `php artisan serve` runs it, started directly so its PID is known.
    if curl -s --noproxy '*' -o /dev/null "http://127.0.0.1:$HTTP_PORT/up"; then
        fail "port $HTTP_PORT is already in use: stop that server, or set RMCP_HTTP_PORT"
    fi
    (cd "$APP" && exec php -S "127.0.0.1:$HTTP_PORT" -t public public/index.php > "$APP/serve.log" 2>&1) &
    SERVER_PID=$!
    for _ in $(seq 1 50); do
        if curl -s --noproxy '*' -o /dev/null "http://127.0.0.1:$HTTP_PORT/up"; then return 0; fi
        sleep 0.2
    done
    fail "the server did not start on port $HTTP_PORT (see $APP/serve.log)"
}

gates() {
    local lines=""
    for tool in "$@"; do
        lines+="        \\Illuminate\\Support\\Facades\\Gate::define('runtime-mcp.$tool', fn (\$who): bool => true);"$'\n'
    done
    printf '%s' "$lines"
}

check_pair() {
    local major="$1" db="$2" port database role started
    port="$(port_of "$db")"
    database="rmcp_fresh_${major}_${db}"
    role="rmcp_fresh_ro_${major}"
    APP="$FRESH_DIR/app-$major-$db"
    case "$major" in 12|13) ;; *) fail "unknown Laravel major [$major]: 12 or 13" ;; esac

    step "Laravel $major + $db: 1. a fresh app"
    rm -rf "$APP"
    composer_retry create-project "laravel/laravel:^$major.0" "$APP" --no-interaction --prefer-dist --quiet
    local laravel
    laravel="$(artisan --version)"
    [[ "$laravel" == "Laravel Framework $major."* ]] || fail "the app runs [$laravel], not Laravel $major"
    echo "   $laravel"

    step "2. its own database and role"
    if [ "$db" = pgsql ]; then
        printf 'DROP DATABASE IF EXISTS "%s" WITH (FORCE);\nDROP ROLE IF EXISTS "%s";\nCREATE DATABASE "%s";\n' "$database" "$role" "$database" | super_sql "$db" "$port" ""
    else
        printf 'DROP DATABASE IF EXISTS `%s`;\nDROP USER IF EXISTS '"'"'%s'"'"'@'"'"'%%'"'"';\nCREATE DATABASE `%s`;\n' "$database" "$role" "$database" | super_sql "$db" "$port" ""
    fi

    step "3. .env: a strict environment and the database"
    # staging, not local: in a relaxed environment doctor shows a failed privilege check as a warning and exits 0.
    set_env APP_NAME FreshApp
    set_env APP_ENV staging
    set_env APP_DEBUG false
    set_env APP_URL "http://$HOST:$HTTP_PORT"
    set_env DB_CONNECTION "$db"
    set_env DB_HOST "$DB_HOST"
    set_env DB_PORT "$port"
    set_env DB_DATABASE "$database"
    set_env DB_USERNAME "$([ "$db" = pgsql ] && echo postgres || echo root)"
    set_env DB_PASSWORD "$DB_PASSWORD"
    artisan config:clear > /dev/null
    artisan migrate --force > /dev/null

    step "4. the package from a path repository"
    started="$(date +%s)"
    rm -rf "$FRESH_DIR/package"
    mkdir -p "$FRESH_DIR/package"
    local tree
    tree="$(git -C "$PACKAGE_DIR" stash create)"
    git -C "$PACKAGE_DIR" archive --format=tar "${tree:-HEAD}" | tar -x -C "$FRESH_DIR/package"
    (cd "$APP" && composer config repositories.runtime-mcp \
        "{\"type\":\"path\",\"url\":\"$FRESH_DIR/package\",\"options\":{\"symlink\":false,\"versions\":{\"sinasaeedi/laravel-runtime-mcp\":\"$VERSION\"}}}")
    composer_retry --working-dir="$APP" require 'sinasaeedi/laravel-runtime-mcp:^1.0@beta' --no-interaction --quiet

    step "5. install, the role SQL, the connection, the env lines, the Gates, doctor"
    artisan runtime-mcp:install "--role=$role" --key-name=first-dev --no-interaction > "$APP/install.out" 2>&1 \
        || fail "runtime-mcp:install exited non-zero (see $APP/install.out)"
    between "$APP/install.out" "$SQL_BEGIN" "$SQL_END" | sed "s/'CHANGE_ME'/'$ROLE_PASSWORD'/" > "$APP/role.sql"
    grep -q "$role" "$APP/role.sql" || fail "install printed no role SQL (see $APP/install.out)"
    super_sql "$db" "$port" "$database" < "$APP/role.sql"
    local connection
    connection="$(between "$APP/install.out" "$CONNECTION_BEGIN" "$CONNECTION_END")"
    [ -n "$connection" ] || fail "install printed no connection"
    replace_in "$APP/config/database.php" "    'connections' => [" "    'connections' => [
$connection
"
    between "$APP/install.out" "$ENV_BEGIN" "$ENV_END" | sed "s/^RUNTIME_MCP_DB_PASSWORD=.*/RUNTIME_MCP_DB_PASSWORD=$ROLE_PASSWORD/" >> "$APP/.env"
    local keys key
    keys="$(grep -oE 'RUNTIME_MCP_API_KEYS=[^ ]+' "$APP/install.out" | head -1)"
    key="$(grep -oE 'rmcp_[A-Za-z0-9_-]{40,}' "$APP/install.out" | head -1)"
    [ -n "$keys" ] && [ -n "$key" ] || fail "install printed no key"
    # The key step prints the API key line outside the env block, and no step prints RUNTIME_MCP_ENABLED.
    printf '%s\nRUNTIME_MCP_ENABLED=true\n' "$keys" >> "$APP/.env"
    replace_in "$APP/app/Providers/AppServiceProvider.php" "    public function boot(): void
    {
        //
    }" "    public function boot(): void
    {
$(gates app_info db_query queue_overview)    }"
    artisan config:clear > /dev/null
    expect_doctor 0 installed

    step "6. doctor catches a write right and a new sensitive column"
    local table who
    if [ "$db" = pgsql ]; then table='"public"."failed_jobs"'; who="\"$role\""; else table="\`$database\`.\`failed_jobs\`"; who="'$role'@'%'"; fi
    echo "GRANT INSERT ON $table TO $who;" | super_sql "$db" "$port" "$database"
    expect_doctor 1 write-right
    echo "REVOKE INSERT ON $table FROM $who;" | super_sql "$db" "$port" "$database"
    expect_doctor 0 revoked
    cat > "$APP/database/migrations/2030_01_01_000000_add_api_token_to_failed_jobs.php" <<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('failed_jobs', fn (Blueprint $table) => $table->string('api_token')->nullable());
    }

    public function down(): void
    {
        Schema::table('failed_jobs', fn (Blueprint $table) => $table->dropColumn('api_token'));
    }
};
PHP
    artisan migrate --force > /dev/null
    expect_doctor 1 sensitive-column
    artisan migrate:rollback --step=1 --force > /dev/null
    rm "$APP/database/migrations/2030_01_01_000000_add_api_token_to_failed_jobs.php"
    expect_doctor 0 rolled-back

    step "7. HTTP: app_info and db_query with the key, in both protocol eras"
    start_server
    call_tool_both_eras "$key" app_info '{}' key
    call_tool_both_eras "$key" db_query '{"sql":"select count(*) as n from failed_jobs"}' key
    local elapsed=$(( $(date +%s) - started ))
    echo "   steps 4 to 7 took ${elapsed}s"

    step "8. prompts: health_check listed and answered; hidden when a Gate is gone"
    local code
    code="$(post "$APP/http-prompts-list.json" "$key" '{"jsonrpc":"2.0","id":4,"method":"prompts/list"}' 'MCP-Protocol-Version: 2025-11-25')"
    [ "$code" = 200 ] || fail "prompts/list: HTTP $code"
    check_json "$APP/http-prompts-list.json" prompt-listed
    code="$(post "$APP/http-prompts-get.json" "$key" '{"jsonrpc":"2.0","id":5,"method":"prompts/get","params":{"name":"health_check"}}' 'MCP-Protocol-Version: 2025-11-25')"
    [ "$code" = 200 ] || fail "prompts/get: HTTP $code"
    check_json "$APP/http-prompts-get.json" prompt-text
    # The server keeps OPcache, which looks at a changed file only every opcache.revalidate_freq seconds (2 by
    # default): restart it after each code change, as a deploy does.
    replace_in "$APP/app/Providers/AppServiceProvider.php" "$(gates queue_overview)" ""
    stop_server
    start_server
    post "$APP/http-prompts-list-hidden.json" "$key" '{"jsonrpc":"2.0","id":6,"method":"prompts/list"}' 'MCP-Protocol-Version: 2025-11-25' > /dev/null
    check_json "$APP/http-prompts-list-hidden.json" prompt-not-listed
    post "$APP/http-prompts-get-hidden.json" "$key" '{"jsonrpc":"2.0","id":7,"method":"prompts/get","params":{"name":"health_check"}}' 'MCP-Protocol-Version: 2025-11-25' > /dev/null
    check_json "$APP/http-prompts-get-hidden.json" error
    replace_in "$APP/app/Providers/AppServiceProvider.php" "$(gates db_query)" "$(gates db_query queue_overview)"
    stop_server
    echo "   health_check: listed, answered, then hidden and refused without the queue_overview Gate"

    step "9. Sanctum: a runtime-mcp token works, a * token gets 401"
    # install:api runs `composer require laravel/sanctum` itself and exits 0 when that fails: install it first.
    composer_retry --working-dir="$APP" require 'laravel/sanctum:^4.1' --no-interaction --quiet
    artisan install:api --without-migration-prompt --no-interaction > "$APP/install-api.out" 2>&1
    [ -f "$APP/vendor/laravel/sanctum/src/HasApiTokens.php" ] || fail "laravel/sanctum is not installed (see $APP/install-api.out)"
    replace_in "$APP/app/Models/User.php" "use HasFactory, Notifiable;" "use HasFactory, Notifiable, \\Laravel\\Sanctum\\HasApiTokens;"
    artisan migrate --force > /dev/null
    artisan db:seed --force > /dev/null
    replace_in "$APP/config/runtime-mcp.php" "'driver' => 'api_key'," "'driver' => 'sanctum',"
    artisan config:clear > /dev/null
    expect_doctor 0 sanctum
    artisan runtime-mcp:token test@example.com --no-interaction > "$APP/token.out" 2>&1 || fail "runtime-mcp:token exited non-zero (see $APP/token.out)"
    local token star
    token="$(grep -oE '[0-9]+\|[A-Za-z0-9]{40,}' "$APP/token.out" | head -1)"
    [ -n "$token" ] || fail "runtime-mcp:token printed no token"
    start_server
    call_tool_both_eras "$token" app_info '{}' token
    call_tool_both_eras "$token" db_query '{"sql":"select count(*) as n from failed_jobs"}' token
    star="$(cd "$APP" && php artisan tinker --execute 'echo App\Models\User::first()->createToken("star")->plainTextToken;' | tr -d '\r\n')"
    code="$(post "$APP/http-star-token.json" "$star" "{\"jsonrpc\":\"2.0\",\"id\":8,\"method\":\"tools/call\",\"params\":{\"name\":\"app_info\",\"arguments\":{}}}")"
    [ "$code" = 401 ] || fail "a * token got HTTP $code, not 401"
    grep -qi '^WWW-Authenticate: Bearer realm="runtime-mcp", error="invalid_token"' "$APP/http-star-token.json.headers" \
        || fail "the 401 has no package WWW-Authenticate header"
    echo "   a * token: 401 with the package's WWW-Authenticate header"
    stop_server

    step "10. make-tool writes a tool and a test, and the test passes"
    artisan runtime-mcp:make-tool Ping --tier=read --no-interaction > "$APP/make-tool.out" 2>&1
    [ -f "$APP/app/RuntimeMcp/Tools/Ping.php" ] && [ -f "$APP/tests/Feature/RuntimeMcp/PingTest.php" ] \
        || fail "make-tool wrote no tool or no test (see $APP/make-tool.out)"
    (cd "$APP" && php artisan test --filter=PingTest --fail-on-empty-test-suite > "$APP/ping-test.out" 2>&1) \
        || fail "PingTest failed or did not run (see $APP/ping-test.out)"
    echo "   PingTest passed ($([ -f "$APP/tests/Pest.php" ] && echo Pest || echo PHPUnit))"

    local package
    package="$(cd "$APP" && composer show sinasaeedi/laravel-runtime-mcp --no-ansi | awk '/^versions/ {print $NF}')"
    echo "PASS $major $db | $laravel | package $package | steps 4 to 7: ${elapsed}s" | tee -a "$FRESH_DIR/results.txt"
}

clean() {
    for major in 12 13; do
        echo "DROP DATABASE IF EXISTS \"rmcp_fresh_${major}_pgsql\" WITH (FORCE);
DROP ROLE IF EXISTS \"rmcp_fresh_ro_${major}\";" | super_sql pgsql "$(port_of pgsql)" ""
        for db in mysql mariadb; do
            echo "DROP DATABASE IF EXISTS \`rmcp_fresh_${major}_${db}\`;
DROP USER IF EXISTS 'rmcp_fresh_ro_${major}'@'%';" | super_sql "$db" "$(port_of "$db")" ""
        done
    done
    rm -rf "$FRESH_DIR"
    echo "Dropped the databases and roles of the check, and removed $FRESH_DIR."
}

mkdir -p "$FRESH_DIR"
case "${1:-}" in
    all)
        for major in 12 13; do for db in pgsql mysql mariadb; do check_pair "$major" "$db"; done; done ;;
    clean) clean ;;
    12|13) [ -n "${2:-}" ] || fail "name the database: pgsql, mysql or mariadb"; check_pair "$1" "$2" ;;
    *) sed -n '2,24p' "$0" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
