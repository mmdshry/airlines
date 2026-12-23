#!/usr/bin/env bash
set -euo pipefail

# Zero-downtime-safe production deployment script for airlinex.ir
# Target server: AlmaLinux 9.9 + cPanel / LiteSpeed, PHP 8.5, Node 24, MariaDB, Redis, Supervisor

APP_DIR="${APP_DIR:-/home/airlinex/app}"
APP_USER="${APP_USER:-airlinex}"
APP_GROUP="${APP_GROUP:-airlinex}"
DEPLOY_BRANCH="${DEPLOY_BRANCH:-main}"
HEALTH_URL="${HEALTH_URL:-https://airlinex.ir/up}"

PHP_BIN="/opt/cpanel/ea-php85/root/usr/bin/php"
COMPOSER_BIN="/usr/local/bin/composer"

log() {
    printf '[deploy %s] %s\n' "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" "$*"
}

fail() {
    printf '[deploy ERROR] %s\n' "$*" >&2
    exit 1
}

resolve_php() {
    if [[ -x "$PHP_BIN" ]]; then
        printf '%s\n' "$PHP_BIN"
    elif command -v php >/dev/null 2>&1; then
        command -v php
    else
        fail "PHP binary not found (${PHP_BIN} or PATH)."
    fi
}

resolve_composer() {
    if [[ -x "$COMPOSER_BIN" ]]; then
        printf '%s\n' "$COMPOSER_BIN"
    elif [[ -x "/opt/cpanel/composer/bin/composer" ]]; then
        printf '%s\n' "/opt/cpanel/composer/bin/composer"
    elif command -v composer >/dev/null 2>&1; then
        command -v composer
    else
        fail "Composer binary not found (${COMPOSER_BIN}, /opt/cpanel/composer/bin/composer, or PATH)."
    fi
}

discover_node_bin_dir() {
    local candidate=""
    local matches=()

    # 1. Prefer Node 24 from NVM (root or app user) or cPanel EasyApache Node 24
    for dir in \
        /root/.nvm/versions/node/v24*/bin \
        "/home/${APP_USER}/.nvm/versions/node/v24"*/bin \
        /opt/cpanel/ea-nodejs24/bin
    do
        if [[ -x "${dir}/node" && -x "${dir}/npm" ]]; then
            matches+=("${dir}")
        fi
    done

    if [[ "${#matches[@]}" -gt 0 ]]; then
        candidate="$(printf '%s\n' "${matches[@]}" | sort -V | tail -n 1)"
        printf '%s\n' "$candidate"
        return 0
    fi

    # 2. Check /usr/local/bin
    if [[ -x "/usr/local/bin/node" && -x "/usr/local/bin/npm" ]]; then
        printf '%s\n' "/usr/local/bin"
        return 0
    fi

    # 3. Check any available NVM or cPanel Node installation (newest version first)
    matches=()
    for dir in \
        /root/.nvm/versions/node/*/bin \
        "/home/${APP_USER}/.nvm/versions/node/"*/bin \
        /opt/cpanel/ea-nodejs*/bin
    do
        if [[ -x "${dir}/node" && -x "${dir}/npm" ]]; then
            matches+=("${dir}")
        fi
    done

    if [[ "${#matches[@]}" -gt 0 ]]; then
        candidate="$(printf '%s\n' "${matches[@]}" | sort -V | tail -n 1)"
        printf '%s\n' "$candidate"
        return 0
    fi

    # 4. Fallback to current PATH
    if command -v node >/dev/null 2>&1 && command -v npm >/dev/null 2>&1; then
        dirname "$(command -v node)"
        return 0
    fi

    fail "Node.js and npm binaries not found in /root/.nvm, /home/${APP_USER}/.nvm, /opt/cpanel, /usr/local/bin, or PATH."
}

restart_supervisor_program() {
    local program="$1"
    shift
    local -a sup_cmd=("$@")
    local status_out=""

    status_out="$("${sup_cmd[@]}" status "$program" 2>&1 || true)"

    if [[ -z "$status_out" || "$status_out" == *"ERROR (no such process)"* ]]; then
        # Support Supervisor process groups (e.g. when numprocs > 1)
        status_out="$("${sup_cmd[@]}" status "${program}:*" 2>&1 || true)"
        if [[ -n "$status_out" && "$status_out" != *"ERROR (no such process)"* && "$status_out" != *"refused connection"* && "$status_out" != *"Permission denied"* && "$status_out" != *"no such file"* ]]; then
            log "Restarting Supervisor group: ${program}:*"
            "${sup_cmd[@]}" restart "${program}:*"
            return 0
        fi
        log "Supervisor program '${program}' is not configured; skipping restart."
        return 0
    fi

    if [[ "$status_out" == *"refused connection"* || "$status_out" == *"Permission denied"* || "$status_out" == *"no such file"* ]]; then
        log "Supervisor unavailable for '${program}' (${status_out}); skipping restart."
        return 0
    fi

    log "Restarting Supervisor program: ${program}"
    "${sup_cmd[@]}" restart "$program"
}

main() {
    [[ -d "$APP_DIR" ]] || fail "Application directory does not exist: ${APP_DIR}"
    [[ -d "$APP_DIR/.git" ]] || fail "Application directory is not a git repository: ${APP_DIR}"
    [[ -f "$APP_DIR/.env" ]] || fail "Missing production .env file: ${APP_DIR}/.env"

    mkdir -p "$APP_DIR/storage/logs"
    local lock_file="${LOCK_FILE:-${APP_DIR}/storage/logs/deploy.lock}"
    if command -v flock >/dev/null 2>&1; then
        exec 9>"$lock_file"
        flock -w 180 9 || fail "Could not acquire deploy lock (${lock_file}) within 180 seconds."
    fi

    PHP_BIN="$(resolve_php)"
    COMPOSER_BIN="$(resolve_composer)"
    local node_bin_dir
    node_bin_dir="$(discover_node_bin_dir)"

    export PATH="${node_bin_dir}:$(dirname "$PHP_BIN"):/usr/local/bin:${PATH}"
    export COMPOSER_ALLOW_SUPERUSER=1
    export COMPOSER_NO_INTERACTION=1

    local php_version composer_version node_version npm_version
    php_version="$("$PHP_BIN" -r 'echo PHP_VERSION;')"
    composer_version="$("$PHP_BIN" "$COMPOSER_BIN" --version --no-ansi)"
    node_version="$(node -v)"
    npm_version="$(npm -v)"

    log "Starting production deploy in ${APP_DIR} (branch: ${DEPLOY_BRANCH})"
    log "Runtime: PHP ${php_version} (${PHP_BIN}) | ${composer_version} | Node ${node_version} / npm ${npm_version}"

    cd "$APP_DIR"

    log "Syncing repository with origin/${DEPLOY_BRANCH}..."
    git -c safe.directory="$APP_DIR" fetch origin "$DEPLOY_BRANCH"
    git -c safe.directory="$APP_DIR" reset --hard "origin/${DEPLOY_BRANCH}"
    log "Checked out commit: $(git -c safe.directory="$APP_DIR" rev-parse --short HEAD)"

    log "Installing Composer production dependencies..."
    "$PHP_BIN" "$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction --prefer-dist

    log "Installing npm dependencies and building production assets..."
    npm ci --no-audit --no-fund
    npm run build

    log "Running database migrations..."
    "$PHP_BIN" artisan migrate --force

    log "Seeding idempotent core reference data ONLY (Airports, DiversionAirports, Airplanes)..."
    "$PHP_BIN" artisan db:seed --class=AirportSeeder --force
    "$PHP_BIN" artisan db:seed --class=DiversionAirportSeeder --force
    "$PHP_BIN" artisan db:seed --class=AirplaneSeeder --force

    log "Refreshing Laravel framework caches..."
    "$PHP_BIN" artisan optimize:clear
    "$PHP_BIN" artisan config:cache
    "$PHP_BIN" artisan route:cache
    "$PHP_BIN" artisan view:cache
    "$PHP_BIN" artisan event:cache

    log "Fixing ownership and writable permissions..."
    mkdir -p \
        "$APP_DIR/storage/framework/cache/data" \
        "$APP_DIR/storage/framework/sessions" \
        "$APP_DIR/storage/framework/views" \
        "$APP_DIR/storage/logs" \
        "$APP_DIR/bootstrap/cache"

    if [[ "$(id -u)" -eq 0 ]]; then
        chown -R "${APP_USER}:${APP_GROUP}" "$APP_DIR"
    fi
    chmod -R ug+rwX "$APP_DIR/storage" "$APP_DIR/bootstrap/cache"

    if command -v supervisorctl >/dev/null 2>&1; then
        local -a sup_cmd=(supervisorctl)
        if [[ "$(id -u)" -ne 0 ]] && command -v sudo >/dev/null 2>&1 && sudo -n supervisorctl status >/dev/null 2>&1; then
            sup_cmd=(sudo -n supervisorctl)
        fi
        restart_supervisor_program "airlinex-reverb" "${sup_cmd[@]}"
        restart_supervisor_program "airlinex-queue" "${sup_cmd[@]}"
    else
        log "supervisorctl not installed; signaling queue workers to restart."
        "$PHP_BIN" artisan queue:restart || true
    fi

    log "Verifying live health endpoint: ${HEALTH_URL}"
    curl -fsS --max-time 15 --retry 3 --retry-delay 2 "$HEALTH_URL" >/dev/null
    log "Health check OK (${HEALTH_URL}). Deployment completed successfully."
}

main "$@"
