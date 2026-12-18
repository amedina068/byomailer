#!/usr/bin/env bash
# Boot one isolated BYOMailer instance for the QA persona council.
#
# Usage: qa/up.sh <name> <port> [--source <path>]
#
# The instance gets its own folder, SQLite database, storage, .env and port.
# It reads the code of the source checkout through symbolic links and never
# writes to it, except for a frontend build when the build is missing or old.
# stdout gets one JSON object with the instance facts. All other output goes
# to stderr and to the boot log of the instance. qa/BOOT.md has the contract.
set -Eeuo pipefail

usage() {
    echo "Usage: qa/up.sh <name> <port> [--source <path>]" >&2
    exit 64
}

[[ $# -ge 2 ]] || usage
NAME="$1"
PORT="$2"
shift 2

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SOURCE="$(cd "$SCRIPT_DIR/.." && pwd)"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --source)
            [[ $# -ge 2 ]] || usage
            SOURCE="$(cd "$2" && pwd)"
            shift 2
            ;;
        *) usage ;;
    esac
done

[[ "$NAME" =~ ^[a-z0-9][a-z0-9-]{0,39}$ ]] || { echo "The name must have 1 to 40 characters: a-z, 0-9 and '-'." >&2; exit 64; }
[[ "$PORT" =~ ^[0-9]+$ ]] && (( PORT >= 1024 && PORT <= 65535 )) || { echo "The port must be a number from 1024 to 65535." >&2; exit 64; }

QA_HOME="${QA_COUNCIL_HOME:-${TMPDIR:-/tmp}/qa-council}/byomailer"
INSTANCE="$QA_HOME/$NAME"
ROOT="$INSTANCE/app"
LOG="$INSTANCE/boot.log"
STARTED=$SECONDS

say() { echo "[qa/up.sh $NAME] $*" >&2; echo "[$(date +%T)] $*" >>"$LOG"; }

port_is_open() { (exec 3<>"/dev/tcp/127.0.0.1/$1") 2>/dev/null; }

fail() {
    trap - ERR
    # A failed subshell only exits. The main shell reports and cleans up.
    [[ "$BASHPID" == "$$" ]] || exit 1
    echo "[qa/up.sh $NAME] FAILED: $*" >&2
    if [[ -f "$LOG" ]]; then
        echo "[qa/up.sh $NAME] The last lines of $LOG:" >&2
        tail -n 25 "$LOG" >&2 || true
    fi
    "$SCRIPT_DIR/down.sh" "$NAME" --keep-log >&2 || true
    exit 1
}
trap 'fail "line $LINENO: $BASH_COMMAND"' ERR

if [[ -e "$INSTANCE" ]]; then
    echo "The instance '$NAME' exists. Run qa/down.sh $NAME first." >&2
    exit 65
fi
if port_is_open "$PORT"; then
    echo "Port $PORT is in use. Select a different port." >&2
    exit 65
fi
for file in artisan vendor/autoload.php bootstrap/app.php .env.example; do
    [[ -e "$SOURCE/$file" ]] || { echo "The source $SOURCE has no $file. Run composer install there first." >&2; exit 66; }
done

mkdir -p "$INSTANCE"
chmod 700 "$INSTANCE"
: >"$LOG"
say "Source: $SOURCE"

# 1. Build the frontend one time for each source. A lock stops two boots from
#    building at the same time. The build runs again only when the frontend
#    inputs change: the fingerprint is the git hash of each input folder plus
#    the uncommitted changes. Without git, a file newer than the manifest
#    starts a build.
INPUTS=(resources routes app/Http package-lock.json vite.config.ts)
fingerprint() {
    if git -C "$SOURCE" rev-parse --git-dir >/dev/null 2>&1; then
        {
            for input in "${INPUTS[@]}"; do git -C "$SOURCE" rev-parse "HEAD:$input" 2>/dev/null; done
            git -C "$SOURCE" diff HEAD -- "${INPUTS[@]}"
            git -C "$SOURCE" ls-files --others --exclude-standard -- "${INPUTS[@]}"
        } | sha1sum | cut -c1-40
    else
        find "$SOURCE/resources" -type f -newer "$SOURCE/public/build/manifest.json" -print 2>/dev/null | sha1sum | cut -c1-40
    fi
}
build_assets() {
    local manifest="$SOURCE/public/build/manifest.json"
    local stamp="$SOURCE/public/build/.qa-fingerprint"
    local wanted
    wanted="$(fingerprint)"
    if [[ -f "$manifest" && -f "$stamp" && "$(cat "$stamp")" == "$wanted" ]]; then
        return 0
    fi
    say "Building the frontend assets in $SOURCE (one time for each change, about 1 minute)."
    (
        cd "$SOURCE"
        if command -v mise >/dev/null 2>&1; then
            eval "$(mise env -s bash node@24)"
        fi
        [[ -d node_modules ]] || npm ci --no-audit --no-fund
        npm run build
    ) >>"$LOG" 2>&1
    echo "$wanted" >"$stamp"
}
mkdir -p "$QA_HOME"
LOCK="$QA_HOME/build-$(printf '%s' "$SOURCE" | sha1sum | cut -c1-12).lock"
(
    flock 9
    build_assets
) 9>"$LOCK"
[[ -f "$SOURCE/public/build/manifest.json" ]] || fail "The frontend build did not make public/build/manifest.json."

# 2. Make the app root of the instance. The code folders are links to the
#    source. bootstrap/, public/, storage/, artisan and .env are real files of
#    the instance, so Laravel uses the instance folder as its base path.
say "Making the instance folder $INSTANCE"
mkdir -p "$ROOT"
shopt -s dotglob nullglob
for entry in "$SOURCE"/*; do
    base="$(basename "$entry")"
    case "$base" in
        .git | .env | .env.* | bootstrap | public | storage | artisan | node_modules | .council | .claude | test-results) ;;
        *) ln -s "$entry" "$ROOT/$base" ;;
    esac
done
ln -s "$SOURCE/.env.example" "$ROOT/.env.example"
cp "$SOURCE/artisan" "$ROOT/artisan"
mkdir -p "$ROOT/bootstrap/cache"
cp "$SOURCE"/bootstrap/*.php "$ROOT/bootstrap/"
mkdir -p "$ROOT/public"
for entry in "$SOURCE"/public/*; do
    base="$(basename "$entry")"
    case "$base" in
        index.php) cp "$entry" "$ROOT/public/index.php" ;;
        hot | storage) ;;
        *) ln -s "$entry" "$ROOT/public/$base" ;;
    esac
done
shopt -u dotglob nullglob
mkdir -p "$ROOT"/storage/{app/public,app/private,framework/cache/data,framework/sessions,framework/views,framework/testing,logs}
ln -s ../storage/app/public "$ROOT/public/storage"

# 3. Write the .env of the instance: .env.example plus the overrides below.
#    No value comes from the .env of the source.
APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"
SESSION_NAME="byomailer_qa_${NAME//-/_}_session"
OVERRIDES="$INSTANCE/overrides.env"
cat >"$OVERRIDES" <<EOF
APP_ENV=qa
APP_KEY=$APP_KEY
APP_DEBUG=false
DEBUGBAR_ENABLED=false
APP_URL=http://127.0.0.1:$PORT
BCRYPT_ROUNDS=4
LOG_CHANNEL=stack
LOG_STACK=single
LOG_LEVEL=debug
DB_CONNECTION=sqlite
DB_DATABASE="$INSTANCE/database.sqlite"
SESSION_DRIVER=file
SESSION_COOKIE=$SESSION_NAME
SESSION_SECURE_COOKIE=false
BROADCAST_CONNECTION=null
QUEUE_CONNECTION=sync
CACHE_STORE=file
MAIL_MAILER=log
MAIL_USE_SES_API=false
INERTIA_SSR_ENABLED=false
AWS_ENDPOINT_URL=http://aws-calls-are-blocked-in-qa.localhost:1
MCP_ADMIN_ENABLED=false
EOF
awk -F= '
    NR == FNR { if ($1 != "") { value[$1] = $0 } next }
    /^[A-Z0-9_]+=/ && ($1 in value) { print value[$1]; done[$1] = 1; next }
    { print }
    END { for (key in value) if (!(key in done)) print value[key] }
' "$OVERRIDES" "$SOURCE/.env.example" >"$ROOT/.env"
chmod 600 "$ROOT/.env"
rm -f "$OVERRIDES"
: >"$INSTANCE/database.sqlite"

ARTISAN=(php -d variables_order=EGPCS "$ROOT/artisan")

# 4. Make the database and the demo data.
say "Running the migrations and the demo seeder."
(cd "$ROOT" && "${ARTISAN[@]}" migrate --force --no-interaction) >>"$LOG" 2>&1
(cd "$ROOT" && "${ARTISAN[@]}" db:seed --force --no-interaction --class='Database\Seeders\QaCouncilSeeder') >>"$LOG" 2>&1
FACTS="$ROOT/storage/qa-facts.json"
[[ -s "$FACTS" ]] || fail "The seeder did not write $FACTS."

# 5. Start the web server and the loop that sends due mail. Each one runs in
#    its own process group, so qa/down.sh can stop all of its children.
say "Starting the web server on port $PORT."
(
    cd "$ROOT/public"
    PHP_CLI_SERVER_WORKERS=4 exec setsid php -d variables_order=EGPCS -d memory_limit=256M \
        -S "127.0.0.1:$PORT" "$ROOT/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php"
) >>"$INSTANCE/server.log" 2>&1 </dev/null &
echo $! >"$INSTANCE/server.pid"

(
    cd "$ROOT"
    exec setsid bash -c '
        while true; do
            for command in contact-mails:send-due-newsletters contact-mails:send-due-sequence-steps visual-automations:process; do
                php -d variables_order=EGPCS artisan "$command" --no-interaction || true
            done
            sleep 60
        done'
) >>"$INSTANCE/due-mail.log" 2>&1 </dev/null &
echo $! >"$INSTANCE/due-mail.pid"

for _ in $(seq 1 60); do
    if curl -fsS -o /dev/null "http://127.0.0.1:$PORT/up" 2>/dev/null; then
        break
    fi
    sleep 0.5
done
curl -fsS -o /dev/null "http://127.0.0.1:$PORT/up" || fail "The server did not answer on http://127.0.0.1:$PORT/up."

BOOT_SECONDS=$((SECONDS - STARTED))
say "Ready in ${BOOT_SECONDS}s: http://127.0.0.1:$PORT"

# 6. Print the instance facts.
jq \
    --arg name "$NAME" \
    --argjson port "$PORT" \
    --arg url "http://127.0.0.1:$PORT" \
    --arg source "$SOURCE" \
    --arg data_dir "$INSTANCE" \
    --argjson boot_seconds "$BOOT_SECONDS" \
    '{
        name: $name,
        port: $port,
        url: $url,
        login_url: ($url + "/login"),
        api_base: ($url + "/api/v1"),
        api_docs_url: ($url + "/docs/api"),
        openapi_url: ($url + "/docs/api.json"),
        docs_url: ($url + "/documentation"),
        mcp_url: ($url + "/mcp"),
        accounts: .accounts,
        second_org_account: (.accounts | map(select(.org == "B")) | first),
        api_tokens: .api_tokens,
        records: .records,
        mail: "The log mailer accepts each mail. The mail text is in data_dir/app/storage/logs/laravel.log. Nothing reaches SES.",
        source: $source,
        data_dir: $data_dir,
        boot_seconds: $boot_seconds
    }' "$FACTS"
