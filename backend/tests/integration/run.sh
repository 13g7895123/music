#!/usr/bin/env bash
# ==========================================================
# Portal SSO 後端整合測試（拋棄式 Docker）
#
# 只建立／刪除 music-sso-test-* 容器與網路，使用 mariadb:10.6。
# 不輸出私鑰、ticket、link token 或 access token。
# ==========================================================
set -euo pipefail

BACKEND_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

IMAGE="music-sso-test-php:local"
DB_CONTAINER="music-sso-test-db"
APP_CONTAINER="music-sso-test-app"
APP_LINE_CONTAINER="music-sso-test-app-line"
NETWORK="music-sso-test-net"
BASE="http://127.0.0.1:38180"
BASE_LINE="http://127.0.0.1:38181"

TMP="$(mktemp -d /tmp/music-sso-test.XXXXXX)"
APP_DIR="$TMP/app"
PASS_COUNT=0

cleanup() {
    set +e
    docker rm -f "$APP_CONTAINER" "$APP_LINE_CONTAINER" "$DB_CONTAINER" >/dev/null 2>&1
    docker network rm "$NETWORK" >/dev/null 2>&1
    # composer 在容器內以 root 寫入 vendor，先由容器清除再刪暫存目錄
    docker run --rm -v "$TMP:/work" "$IMAGE" sh -c 'rm -rf /work/* /work/.[!.]*' >/dev/null 2>&1
    rm -rf "$TMP"
}
trap cleanup EXIT

die() {
    echo "✗ $*" >&2
    exit 1
}

pass() {
    PASS_COUNT=$((PASS_COUNT + 1))
    echo "  ✓ $1 ($2)"
}

check_status() { # label expected actual [body]
    if [[ "$3" == "$2" ]]; then
        pass "$1" "$3"
    else
        echo "  ✗ $1：預期 HTTP $2，實際 $3" >&2
        if [[ -n "${4:-}" && -f "${4}" ]]; then
            echo "    code/message: $(jq -r '((.code // "-") + " / " + (.message // "-"))' "$4" 2>/dev/null || echo '-')" >&2
        fi
        die "整合測試中止"
    fi
}

check_json() { # label body jq-filter expected
    local actual
    actual="$(jq -r "$3" "$2")"
    if [[ "$actual" == "$4" ]]; then
        pass "$1" "$actual"
    else
        echo "  ✗ $1：預期 $4，實際 $actual" >&2
        die "整合測試中止"
    fi
}

check_file_nonempty() {
    [[ -s "$2" ]] && pass "$1" "ok" || die "$1：檔案為空"
}

http() { # base method path jar|- out body|- [curl args...]
    local base="$1" method="$2" path="$3" jar="$4" out="$5" body="${6:--}"
    shift 6

    local args=(-sS -o "$out" -w '%{http_code}' -X "$method" "$base$path" -H 'Accept: application/json')
    if [[ "$jar" != "-" ]]; then
        args+=(-b "$jar" -c "$jar")
    fi
    if [[ "$body" != "-" ]]; then
        args+=(-H 'Content-Type: application/json' --data-binary "@$body")
    fi

    curl "${args[@]}" "$@"
}

make_ticket() { # output-path sub name
    local name_in_container
    name_in_container="/work/$(basename "$1")"
    docker run --rm --network none \
        -v "$TMP:/work" \
        -v "$APP_DIR:/app:ro" \
        "$IMAGE" \
        php /app/tests/integration/make_ticket.php /work/portal.key "$name_in_container" "$2" "$3"
}

ticket_json() { # ticket-file out
    jq -n --rawfile t "$1" '{ticket: ($t | rtrimstr("\n"))}' > "$2"
}

link_json() { # ticket-file link-token-file out
    jq -n --rawfile t "$1" --rawfile l "$2" \
        '{ticket: ($t | rtrimstr("\n")), link_token: ($l | rtrimstr("\n"))}' > "$3"
}

extract_link_token() { # body out
    jq -r '.data.link_token // empty' "$1" > "$2"
    [[ -s "$2" ]] || die "link/start 未回傳 link token"
}

db_scalar() { # sql
    docker exec "$DB_CONTAINER" mariadb -uroot -ptestroot -N -B free_youtube -e "$1"
}

table_exists() {
    [[ "$(db_scalar "SHOW TABLES LIKE '$1'")" == "$1" ]]
}

command -v docker >/dev/null || die "找不到 docker"
command -v curl >/dev/null || die "找不到 curl"
command -v jq >/dev/null || die "找不到 jq"

for name in "$DB_CONTAINER" "$APP_CONTAINER" "$APP_LINE_CONTAINER"; do
    if docker ps -a --format '{{.Names}}' | grep -qx "$name"; then
        die "容器 $name 已存在；請先確認並移除，測試不會動別人的容器"
    fi
done
if docker network ls --format '{{.Name}}' | grep -qx "$NETWORK"; then
    die "網路 $NETWORK 已存在；請先確認並移除"
fi
for port in 38180 38181; do
    if ss -ltn 2>/dev/null | grep -q ":$port "; then
        die "port $port 已被佔用"
    fi
done

echo "→ 準備測試映像與暫存 app"
if ! docker image inspect "$IMAGE" >/dev/null 2>&1; then
    # 建置時用 host network，避免 build 容器內 apk 連線卡住
    docker build --network host -q -t "$IMAGE" \
        -f "$BACKEND_DIR/tests/integration/Dockerfile" "$BACKEND_DIR/tests/integration" >/dev/null
fi

mkdir -p "$APP_DIR"
cp -a "$BACKEND_DIR/." "$APP_DIR/"
rm -rf "$APP_DIR/vendor" "$APP_DIR/writable" "$APP_DIR/.env"
mkdir -p "$APP_DIR/writable/cache" "$APP_DIR/writable/logs" "$APP_DIR/writable/session" "$APP_DIR/writable/uploads"
chmod -R 777 "$APP_DIR/writable"

if ! docker run --rm -v "$APP_DIR:/app" -w /app "$IMAGE" \
    composer install --no-interaction --no-progress --no-scripts >"$TMP/composer.log" 2>&1; then
    tail -30 "$TMP/composer.log" >&2
    die "composer install 失敗"
fi
docker run --rm -v "$APP_DIR:/app" -w /app "$IMAGE" \
    composer dump-autoload --no-scripts --optimize >/dev/null 2>&1

echo "→ PHPUnit"
if ! docker run --rm -v "$APP_DIR:/app" -w /app "$IMAGE" \
    vendor/bin/phpunit --colors=never >"$TMP/phpunit.log" 2>&1; then
    cat "$TMP/phpunit.log" >&2
    die "PHPUnit 失敗"
fi
grep -E '^(OK|Tests:)' "$TMP/phpunit.log" | tail -1 || true

echo "→ 產生測試金鑰（不輸出內容）"
docker run --rm --network none -v "$TMP:/work" -v "$APP_DIR:/app:ro" "$IMAGE" \
    php /app/tests/integration/generate_key.php /work/portal.key /work/portal.pub
check_file_nonempty "測試金鑰已產生" "$TMP/portal.pub"

echo "→ backend/.env 同步（PEM／base64，暫存目錄）"
SYNC_DIR="$TMP/sync"
mkdir -p "$SYNC_DIR"
PUBLIC_B64="$(cat "$TMP/portal.pub")"
PUBLIC_PEM="-----BEGIN PUBLIC KEY----- $PUBLIC_B64 -----END PUBLIC KEY-----"

REAL_BACKEND_ENV="$BACKEND_DIR/.env"
REAL_DOCKER_ENV="$BACKEND_DIR/../docker/.env"

file_hash() {
    if [[ -f "$1" ]]; then
        sha256sum "$1" | awk '{print $1}'
    else
        echo "missing"
    fi
}
real_backend_before="$(file_hash "$REAL_BACKEND_ENV")"
real_docker_before="$(file_hash "$REAL_DOCKER_ENV")"

run_sync_case() {
    local label="$1" value="$2"
    local case_dir="$SYNC_DIR/$label"
    mkdir -p "$case_dir/docker" "$case_dir/dotenv"

    {
        echo "DB_NAME=free_youtube"
        echo "DB_USER=root"
        echo "DB_PASS=testpass"
        printf 'SSO_PUBLIC_KEY=%s\n' "$value"
    } > "$case_dir/docker/.env"

    (
        set +u
        # shellcheck source=/dev/null
        source "$BACKEND_DIR/../scripts/_common.sh"
        ROOT_DIR="$case_dir"
        DOCKER_DIR="$case_dir/docker"
        BACKEND_ENV="$case_dir/backend.env"
        sync_backend_env >/dev/null
    )

    cp "$case_dir/backend.env" "$case_dir/dotenv/.env"
    docker run --rm --network none \
        -v "$APP_DIR:/app:ro" -v "$SYNC_DIR:/sync:ro" \
        "$IMAGE" php /app/tests/integration/verify_sync_env.php "/sync/$label/dotenv" >/dev/null
}

run_sync_case "pem" "$PUBLIC_PEM"
run_sync_case "base64" "$PUBLIC_B64"
pass "backend/.env 同步（PEM／base64）" "ok"

# 對照組：未加引號的 PEM 應被 CI4 DotEnv 拒絕（證明引號是必要的）
mkdir -p "$SYNC_DIR/unquoted"
printf 'SSO_PUBLIC_KEY=%s\n' "$PUBLIC_PEM" > "$SYNC_DIR/unquoted/.env"
if docker run --rm --network none \
    -v "$APP_DIR:/app:ro" -v "$SYNC_DIR:/sync:ro" \
    "$IMAGE" php /app/tests/integration/verify_sync_env.php /sync/unquoted >/dev/null 2>&1; then
    die "未加引號的 PEM 竟可被 DotEnv 載入"
fi
pass "未加引號 PEM 會被 DotEnv 拒絕（預期）" "ok"

real_backend_after="$(file_hash "$REAL_BACKEND_ENV")"
real_docker_after="$(file_hash "$REAL_DOCKER_ENV")"
[[ "$real_backend_before" == "$real_backend_after" ]] || die "真實 backend/.env 被修改"
[[ "$real_docker_before" == "$real_docker_after" ]] || die "真實 docker/.env 被修改"
pass "未覆寫真實 backend/.env／docker/.env" "ok"

echo "→ 啟動拋棄式 MariaDB 10.6"
docker network create "$NETWORK" >/dev/null
docker run -d --name "$DB_CONTAINER" --network "$NETWORK" \
    -e MARIADB_ROOT_PASSWORD=testroot \
    -e MARIADB_DATABASE=free_youtube \
    -e TZ=Asia/Taipei \
    mariadb:10.6 >/dev/null

for _ in $(seq 1 60); do
    if docker exec "$DB_CONTAINER" mariadb-admin ping -h 127.0.0.1 -ptestroot --silent >/dev/null 2>&1; then
        break
    fi
    sleep 1
done
docker exec "$DB_CONTAINER" mariadb-admin ping -h 127.0.0.1 -ptestroot --silent >/dev/null \
    || die "MariaDB 未就緒"

COMMON_ENV=(
    -e CI_ENVIRONMENT=development
    -e JWT_SECRET_KEY=test-only-jwt-secret-key-0123456789abcdef
    -e JWT_ACCESS_TOKEN_EXPIRE=900
    -e JWT_REFRESH_TOKEN_EXPIRE=2592000
    -e COOKIE_DOMAIN=
    -e database.default.hostname=music-sso-test-db
    -e database.default.database=free_youtube
    -e database.default.username=root
    -e database.default.password=testroot
    -e database.default.DBDriver=MySQLi
    -e database.default.port=3306
    -e database.default.charset=utf8mb4
    -e database.default.DBCollat=utf8mb4_unicode_ci
    -e SSO_PUBLIC_KEY="$(cat "$TMP/portal.pub")"
    -e SSO_ISSUER=https://portal.example
    -e SSO_AUDIENCE=music
    -e SSO_PORTAL_URL=
    -e LINE_LOGIN_CHANNEL_ID=test-channel
    -e LINE_LOGIN_CHANNEL_SECRET=test-secret
    -e FRONTEND_URL=http://127.0.0.1:5173
)

echo "→ 啟動 app（mock 模式）"
docker run -d --name "$APP_CONTAINER" --network "$NETWORK" -p 127.0.0.1:38180:8080 \
    -v "$APP_DIR:/var/www/html" \
    "${COMMON_ENV[@]}" \
    -e AUTH_MODE=mock \
    -e MOCK_USER_ID=1 \
    -e 'app.baseURL=http://127.0.0.1:38180/' \
    -e LINE_LOGIN_CALLBACK_URL=http://127.0.0.1:38180/api/auth/line/callback \
    "$IMAGE" \
    sh -c 'php spark migrate && php -S 0.0.0.0:8080 -t public public/router.php' >/dev/null

for _ in $(seq 1 60); do
    if [[ "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/api/health" || true)" == "200" ]]; then
        break
    fi
    sleep 1
done
[[ "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/api/health" || true)" == "200" ]] || {
    docker logs "$APP_CONTAINER" | tail -40 >&2
    die "後端未就緒"
}
pass "health" "200"

docker exec -i "$DB_CONTAINER" mariadb -uroot -ptestroot free_youtube <<'SQL'
INSERT INTO `users` (`id`, `line_user_id`, `display_name`, `avatar_url`, `email`, `status`, `created_at`, `updated_at`) VALUES
    (1, 'line-1', 'User One', NULL, NULL, 'active', NOW(), NOW()),
    (2, 'line-2', 'User Two', NULL, NULL, 'active', NOW(), NOW()),
    (3, 'line-3', 'User Three', NULL, NULL, 'active', NOW(), NOW());
SQL

echo "→ SSO config"
code="$(http "$BASE" GET /api/auth/sso/config - "$TMP/cfg.body" - -D "$TMP/cfg.hdr")"
check_status "GET /api/auth/sso/config" 200 "$code" "$TMP/cfg.body"
check_json "SSO enabled" "$TMP/cfg.body" '.data.enabled' "true"
check_json "login_url" "$TMP/cfg.body" '.data.login_url' "https://portal.example/?sso_target=music"
grep -qi '^cache-control: no-store' "$TMP/cfg.hdr" && pass "config Cache-Control" "no-store" || die "config 缺少 Cache-Control: no-store"

echo "→ 綁定（u1 ↔ Portal One）"
touch "$TMP/u1.jar" "$TMP/ex.jar"
code="$(http "$BASE" POST /api/auth/mock/login "$TMP/u1.jar" "$TMP/mock.body" -)"
check_status "mock 登入" 200 "$code" "$TMP/mock.body"
awk '$6=="access_token"{print $7}' "$TMP/u1.jar" > "$TMP/u1.access"
check_file_nonempty "取得 u1 access token" "$TMP/u1.access"

code="$(http "$BASE" GET /api/auth/sso/link "$TMP/u1.jar" "$TMP/link0.body" -)"
check_status "GET link（未綁定）" 200 "$code" "$TMP/link0.body"
check_json "linked=false" "$TMP/link0.body" '.data.linked' "false"

code="$(http "$BASE" POST /api/auth/sso/link/start "$TMP/u1.jar" "$TMP/start1.body" -)"
check_status "POST link/start" 200 "$code" "$TMP/start1.body"
extract_link_token "$TMP/start1.body" "$TMP/u1.link1"

make_ticket "$TMP/t_p1_a" "portal-user-1" "Portal One"
link_json "$TMP/t_p1_a" "$TMP/u1.link1" "$TMP/link1.req"
code="$(http "$BASE" POST /api/auth/sso/link "$TMP/u1.jar" "$TMP/link1.body" "$TMP/link1.req")"
check_status "POST link（建立綁定）" 200 "$code" "$TMP/link1.body"
check_json "linked=true" "$TMP/link1.body" '.data.linked' "true"
check_json "portal_name" "$TMP/link1.body" '.data.portal_name' "Portal One"

echo "→ ticket 重放"
code="$(http "$BASE" POST /api/auth/sso/link/start "$TMP/u1.jar" "$TMP/start_replay.body" -)"
check_status "link/start（重放測試）" 200 "$code" "$TMP/start_replay.body"
extract_link_token "$TMP/start_replay.body" "$TMP/u1.link_replay"
link_json "$TMP/t_p1_a" "$TMP/u1.link_replay" "$TMP/link_replay.req"
code="$(http "$BASE" POST /api/auth/sso/link "$TMP/u1.jar" "$TMP/link_replay.body" "$TMP/link_replay.req")"
check_status "POST link 重放" 409 "$code" "$TMP/link_replay.body"
check_json "ticket_used" "$TMP/link_replay.body" '.code' "ticket_used"

echo "→ 以 ticket 登入"
make_ticket "$TMP/t_p1_b" "portal-user-1" "Portal One"
ticket_json "$TMP/t_p1_b" "$TMP/exchange1.req"
code="$(http "$BASE" POST /api/auth/sso/exchange "$TMP/ex.jar" "$TMP/exchange1.body" "$TMP/exchange1.req" -D "$TMP/exchange1.hdr")"
check_status "POST exchange" 200 "$code" "$TMP/exchange1.body"
check_json "exchange user id" "$TMP/exchange1.body" '.data.user.id' "1"
grep -qi '^cache-control: no-store' "$TMP/exchange1.hdr" \
    && pass "exchange Cache-Control" "no-store" \
    || die "exchange 缺少 Cache-Control: no-store"

code="$(http "$BASE" GET /api/auth/user "$TMP/ex.jar" "$TMP/user.body" -)"
check_status "exchange 後的登入 cookie" 200 "$code" "$TMP/user.body"
check_json "GET auth/user" "$TMP/user.body" '.data.id' "1"

code="$(http "$BASE" POST /api/auth/sso/exchange - "$TMP/exchange_replay.body" "$TMP/exchange1.req")"
check_status "POST exchange 重放" 409 "$code" "$TMP/exchange_replay.body"
check_json "exchange ticket_used" "$TMP/exchange_replay.body" '.code' "ticket_used"

echo "→ 綁定衝突"
docker exec "$APP_CONTAINER" php /var/www/html/tests/integration/make_access_token.php 2 /tmp/u2.access
docker cp "$APP_CONTAINER:/tmp/u2.access" "$TMP/u2.access" >/dev/null
U2_ACCESS="$(cat "$TMP/u2.access")"

code="$(http "$BASE" POST /api/auth/sso/link/start - "$TMP/start_u2.body" - -H "Cookie: access_token=$U2_ACCESS")"
check_status "u2 link/start" 200 "$code" "$TMP/start_u2.body"
extract_link_token "$TMP/start_u2.body" "$TMP/u2.link1"

make_ticket "$TMP/t_p1_c" "portal-user-1" "Portal One"
link_json "$TMP/t_p1_c" "$TMP/u2.link1" "$TMP/conflict1.req"
code="$(http "$BASE" POST /api/auth/sso/link - "$TMP/conflict1.body" "$TMP/conflict1.req" -H "Cookie: access_token=$U2_ACCESS")"
check_status "Portal 帳號已綁別人" 409 "$code" "$TMP/conflict1.body"
check_json "portal_already_linked" "$TMP/conflict1.body" '.code' "portal_already_linked"

code="$(http "$BASE" POST /api/auth/sso/link/start "$TMP/u1.jar" "$TMP/start_u1b.body" -)"
check_status "u1 link/start（第二個 Portal）" 200 "$code" "$TMP/start_u1b.body"
extract_link_token "$TMP/start_u1b.body" "$TMP/u1.link2"
make_ticket "$TMP/t_p2_a" "portal-user-2" "Portal Two"
link_json "$TMP/t_p2_a" "$TMP/u1.link2" "$TMP/conflict2.req"
code="$(http "$BASE" POST /api/auth/sso/link "$TMP/u1.jar" "$TMP/conflict2.body" "$TMP/conflict2.req")"
check_status "使用者已綁別的 Portal" 409 "$code" "$TMP/conflict2.body"
check_json "user_already_linked" "$TMP/conflict2.body" '.code' "user_already_linked"

echo "→ link token 驗證"
code="$(http "$BASE" POST /api/auth/sso/link/start - "$TMP/start_u2b.body" - -H "Cookie: access_token=$U2_ACCESS")"
check_status "u2 link/start（他人 token）" 200 "$code" "$TMP/start_u2b.body"
extract_link_token "$TMP/start_u2b.body" "$TMP/u2.link2"
make_ticket "$TMP/t_p2_b" "portal-user-2" "Portal Two"
link_json "$TMP/t_p2_b" "$TMP/u2.link2" "$TMP/other_link.req"
code="$(http "$BASE" POST /api/auth/sso/link "$TMP/u1.jar" "$TMP/other_link.body" "$TMP/other_link.req")"
check_status "他人的 link token" 403 "$code" "$TMP/other_link.body"
check_json "invalid_link_token" "$TMP/other_link.body" '.code' "invalid_link_token"

code="$(http "$BASE" POST /api/auth/sso/link/start "$TMP/u1.jar" "$TMP/start_u1c.body" -)"
check_status "u1 link/start（冒充測試）" 200 "$code" "$TMP/start_u1c.body"
extract_link_token "$TMP/start_u1c.body" "$TMP/u1.link3"
make_ticket "$TMP/t_p2_c" "portal-user-2" "Portal Two"
# 用 access token 當 link token
jq -n --rawfile t "$TMP/t_p2_c" --rawfile l "$TMP/u1.access" \
    '{ticket: ($t | rtrimstr("\n")), link_token: ($l | rtrimstr("\n"))}' > "$TMP/access_as_link.req"
code="$(http "$BASE" POST /api/auth/sso/link "$TMP/u1.jar" "$TMP/access_as_link.body" "$TMP/access_as_link.req")"
check_status "access token 冒充 link token" 403 "$code" "$TMP/access_as_link.body"
check_json "invalid_link_token（access 冒充）" "$TMP/access_as_link.body" '.code' "invalid_link_token"

U1_LINK3="$(cat "$TMP/u1.link3")"
# link token 冒充 access token 需在 line 模式驗證（mock 模式對無效 token 有 fallback）

echo "→ 解除綁定"
code="$(http "$BASE" DELETE /api/auth/sso/link "$TMP/u1.jar" "$TMP/unlink.body" -)"
check_status "DELETE link" 200 "$code" "$TMP/unlink.body"
check_json "解除後 linked=false" "$TMP/unlink.body" '.data.linked' "false"

code="$(http "$BASE" GET /api/auth/sso/link "$TMP/u1.jar" "$TMP/link_after.body" -)"
check_status "GET link（解除後）" 200 "$code" "$TMP/link_after.body"
check_json "解除後仍 linked=false" "$TMP/link_after.body" '.data.linked' "false"

code="$(http "$BASE" DELETE /api/auth/sso/link "$TMP/u1.jar" "$TMP/unlink2.body" -)"
check_status "DELETE link（沒有綁定）" 200 "$code" "$TMP/unlink2.body"

echo "→ 未綁定與停用帳號"
make_ticket "$TMP/t_orphan" "portal-user-orphan" "Orphan"
ticket_json "$TMP/t_orphan" "$TMP/orphan.req"
code="$(http "$BASE" POST /api/auth/sso/exchange - "$TMP/orphan.body" "$TMP/orphan.req")"
check_status "未綁定的 Portal 帳號" 403 "$code" "$TMP/orphan.body"
check_json "not_linked" "$TMP/orphan.body" '.code' "not_linked"

docker exec "$APP_CONTAINER" php /var/www/html/tests/integration/make_access_token.php 3 /tmp/u3.access
docker cp "$APP_CONTAINER:/tmp/u3.access" "$TMP/u3.access" >/dev/null
U3_ACCESS="$(cat "$TMP/u3.access")"

code="$(http "$BASE" POST /api/auth/sso/link/start - "$TMP/start_u3.body" - -H "Cookie: access_token=$U3_ACCESS")"
check_status "u3 link/start" 200 "$code" "$TMP/start_u3.body"
extract_link_token "$TMP/start_u3.body" "$TMP/u3.link1"
make_ticket "$TMP/t_p3_a" "portal-user-3" "Portal Three"
link_json "$TMP/t_p3_a" "$TMP/u3.link1" "$TMP/u3_link.req"
code="$(http "$BASE" POST /api/auth/sso/link - "$TMP/u3_link.body" "$TMP/u3_link.req" -H "Cookie: access_token=$U3_ACCESS")"
check_status "u3 綁定" 200 "$code" "$TMP/u3_link.body"

db_scalar "UPDATE users SET status='soft_deleted', deleted_at=NOW() WHERE id=3" >/dev/null
make_ticket "$TMP/t_p3_b" "portal-user-3" "Portal Three"
ticket_json "$TMP/t_p3_b" "$TMP/disabled.req"
code="$(http "$BASE" POST /api/auth/sso/exchange - "$TMP/disabled.body" "$TMP/disabled.req")"
check_status "軟刪除帳號不可 SSO 登入" 403 "$code" "$TMP/disabled.body"
check_json "account_disabled" "$TMP/disabled.body" '.code' "account_disabled"

echo "→ 已刪除的除錯路由"
for path in \
    /api/auth/line/logs/errors \
    /api/auth/line/logs/session/abc \
    /api/auth/line/logs/user/U123 \
    /api/debug/line-login/status \
    /api/debug/line-login/recent \
    /api/debug/line-login/errors \
    /api/debug/line-login/session/abc \
    /api/debug/line-login/sessions \
    /api/debug/line-login/diagnostic \
    /api/debug/line-login/error-summary \
    /api/debug/line-login/test-connection \
    /api/debug/line-login/test-jwt \
    /api/debug/line-login/test-database \
    /api/debug/line-login/diagnose-token \
    /api/debug/line-login/diagnose-token/1; do
    safe_name="$(echo "$path" | tr '/.' '__')"
    code="$(http "$BASE" GET "$path" - "$TMP/notfound_${safe_name}.body" -)"
    check_status "404 $path" 404 "$code" "$TMP/notfound_${safe_name}.body"
done

echo "→ LINE / mock 登入不變"
code="$(http "$BASE" GET /api/auth/line/login - "$TMP/mock_line.body" -)"
check_status "mock 模式下 LINE 登入仍被拒" 403 "$code" "$TMP/mock_line.body"

docker run -d --name "$APP_LINE_CONTAINER" --network "$NETWORK" -p 127.0.0.1:38181:8080 \
    -v "$APP_DIR:/var/www/html" \
    "${COMMON_ENV[@]}" \
    -e AUTH_MODE=line \
    -e MOCK_USER_ID=1 \
    -e 'app.baseURL=http://127.0.0.1:38181/' \
    -e LINE_LOGIN_CALLBACK_URL=http://127.0.0.1:38181/api/auth/line/callback \
    "$IMAGE" \
    php -S 0.0.0.0:8080 -t public public/router.php >/dev/null

for _ in $(seq 1 30); do
    if [[ "$(curl -s -o /dev/null -w '%{http_code}' "$BASE_LINE/api/health" || true)" == "200" ]]; then
        break
    fi
    sleep 1
done

code="$(http "$BASE_LINE" GET /api/auth/line/login - "$TMP/line_redirect.body" - -D "$TMP/line_redirect.hdr")"
check_status "line 模式 LINE 登入" 302 "$code" "$TMP/line_redirect.body"
grep -qi '^location: https://access.line.me/' "$TMP/line_redirect.hdr" \
    && pass "LINE 授權網址" "access.line.me" \
    || die "LINE 登入未導向 access.line.me"

code="$(http "$BASE_LINE" POST /api/auth/mock/login - "$TMP/line_mock.body" -)"
check_status "line 模式下 mock 登入仍被拒" 403 "$code" "$TMP/line_mock.body"

code="$(http "$BASE_LINE" GET /api/auth/sso/link - "$TMP/link_as_access.body" - -H "Cookie: access_token=$U1_LINK3")"
check_status "link token 冒充 access token" 401 "$code" "$TMP/link_as_access.body"

echo "→ SSO 未設定（停用）"
docker rm -f "$APP_LINE_CONTAINER" >/dev/null
docker run -d --name "$APP_LINE_CONTAINER" --network "$NETWORK" -p 127.0.0.1:38181:8080 \
    -v "$APP_DIR:/var/www/html" \
    "${COMMON_ENV[@]}" \
    -e SSO_PUBLIC_KEY= \
    -e AUTH_MODE=line \
    -e MOCK_USER_ID=1 \
    -e 'app.baseURL=http://127.0.0.1:38181/' \
    -e LINE_LOGIN_CALLBACK_URL=http://127.0.0.1:38181/api/auth/line/callback \
    "$IMAGE" \
    php -S 0.0.0.0:8080 -t public public/router.php >/dev/null

for _ in $(seq 1 30); do
    if [[ "$(curl -s -o /dev/null -w '%{http_code}' "$BASE_LINE/api/health" || true)" == "200" ]]; then
        break
    fi
    sleep 1
done

code="$(http "$BASE_LINE" GET /api/auth/sso/config - "$TMP/cfg_off.body" -)"
check_status "停用時 GET config" 200 "$code" "$TMP/cfg_off.body"
check_json "停用時 enabled=false" "$TMP/cfg_off.body" '.data.enabled' "false"
check_json "停用時 login_url=null" "$TMP/cfg_off.body" '.data.login_url' "null"

code="$(http "$BASE_LINE" POST /api/auth/sso/exchange - "$TMP/exchange_off.body" "$TMP/exchange1.req")"
check_status "停用時 exchange" 503 "$code" "$TMP/exchange_off.body"
check_json "sso_disabled" "$TMP/exchange_off.body" '.code' "sso_disabled"

code="$(http "$BASE_LINE" POST /api/auth/sso/link/start - "$TMP/link_start_off.body" - -H "Cookie: access_token=$U2_ACCESS")"
check_status "停用時 link/start" 503 "$code" "$TMP/link_start_off.body"
check_json "sso_disabled（link/start）" "$TMP/link_start_off.body" '.code' "sso_disabled"

code="$(http "$BASE_LINE" GET /api/auth/line/login - "$TMP/line_off.body" - -D "$TMP/line_off.hdr")"
check_status "停用 SSO 後 LINE 登入不變" 302 "$code" "$TMP/line_off.body"
grep -qi '^location: https://access.line.me/' "$TMP/line_off.hdr" \
    && pass "停用 SSO 後 LINE 授權網址" "access.line.me" \
    || die "停用 SSO 後 LINE 登入未導向 access.line.me"

echo "→ log 不得含金鑰／權杖／state 片段"
bad_logs="$(db_scalar "SELECT COUNT(*) FROM line_login_logs WHERE COALESCE(request_data,'') REGEXP 'state_preview|decoded_state|auth_url|\"state\"|code_length|received_hash|expected_hash' OR COALESCE(response_data,'') REGEXP 'key_prefix|key_length|token_preview|last_query|\"jti\"|\"prefix\"|trace'")"
[[ "$bad_logs" == "0" ]] && pass "line_login_logs 無敏感片段" "0" || die "line_login_logs 仍有 $bad_logs 筆敏感片段"

echo "→ migration down / up"
docker exec "$APP_CONTAINER" php spark migrate:rollback >/dev/null
table_exists "user_sso_identities" && die "rollback 後 user_sso_identities 仍存在"
pass "rollback 移除 SSO 資料表" "ok"
docker exec "$APP_CONTAINER" php spark migrate >/dev/null
table_exists "user_sso_identities" && pass "migrate 重建 SSO 資料表" "ok" || die "migrate 後缺少 user_sso_identities"
table_exists "sso_consumed_tickets" && pass "migrate 重建 ticket 資料表" "ok" || die "migrate 後缺少 sso_consumed_tickets"

echo "→ migration 資料清理"
docker exec -i "$DB_CONTAINER" mariadb -uroot -ptestroot free_youtube <<'SQL'
INSERT INTO `line_login_logs` (`session_id`, `step`, `status`, `request_data`, `response_data`, `created_at`) VALUES
    ('mig-1', 'generate_token_start', 'success', '{"foo":"bar"}', '{"key_prefix":"secret"}', NOW()),
    ('mig-2', 'generate_token_db_insert_fail', 'error', NULL, '{"last_query":"SELECT 1"}', NOW()),
    ('mig-3', 'generate_state', 'success', '{"state_preview":"abc"}', NULL, NOW()),
    ('mig-4', 'decode_state_start', 'success', '{"state_preview":"abc"}', '{"x":1}', NOW()),
    ('mig-5', 'validate_state', 'success', '{"decoded_state":"abc"}', '{"y":1}', NOW());
DELETE FROM `migrations` WHERE `class` LIKE '%CleanLineLoginLogsSecrets';
SQL
docker exec "$APP_CONTAINER" php spark migrate >/dev/null
remaining="$(db_scalar "SELECT COUNT(*) FROM line_login_logs WHERE (step LIKE 'generate_token%' AND response_data IS NOT NULL) OR ((step LIKE 'decode_state%' OR step IN ('generate_state','validate_state')) AND (request_data IS NOT NULL OR response_data IS NOT NULL))")"
[[ "$remaining" == "0" ]] && pass "CleanLineLoginLogsSecrets" "0" || die "清理後仍有 $remaining 筆"

echo "→ 回應不得混入 Deprecated"
if grep -l 'Deprecated' "$TMP"/*.body 2>/dev/null | grep -q .; then
    die "有 HTTP 回應含 Deprecated：$(grep -l 'Deprecated' "$TMP"/*.body | head -3 | tr '\n' ' ')"
fi
pass "所有 HTTP 回應無 Deprecated" "ok"

echo ""
echo "✅ 整合測試全部通過（$PASS_COUNT 項檢查）"
