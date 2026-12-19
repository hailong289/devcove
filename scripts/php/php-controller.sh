#!/bin/sh

set -u

SCRIPT_DIR="$(CDPATH= cd -- "$(dirname "$0")" && pwd)"
BASE_DIR="/runtime"
REQUEST_DIR="$BASE_DIR/requests"
STATUS_DIR="$BASE_DIR/status"

mkdir -p "$REQUEST_DIR" "$STATUS_DIR"
# php-controller runs with a read-only rootfs; point Docker CLI config at tmpfs.
mkdir -p "${DOCKER_CONFIG:-/tmp/docker-config}"
# Always prefer BuildKit with plain line-by-line progress so UI logs stream live
# instead of appearing frozen on a TTY progress bar.
export DOCKER_BUILDKIT=1
export COMPOSE_DOCKER_CLI_BUILD=1
export BUILDKIT_PROGRESS=plain

# Optional remote Docker endpoint. Explicit DOCKER_HOST from the helper wins.
if [ -z "${DOCKER_HOST:-}" ] && [ -f "$BASE_DIR/docker.env" ]; then
    # shellcheck disable=SC1090
    set -a
    # shellcheck disable=SC1091
    . "$BASE_DIR/docker.env"
    set +a
fi
# Docker CLI treats every non-empty DOCKER_TLS_VERIFY as "verify TLS", including
# 0. Commands then look for $DOCKER_CONFIG/ca.pem and fail, so status refresh
# never runs and the UI stays on Processing.
if [ "${DOCKER_TLS_VERIFY:-}" != "1" ]; then
    unset DOCKER_TLS_VERIFY
    unset DOCKER_CERT_PATH
fi

# PID 1 is this shell loop. Without a TERM trap, docker stop waits the default
# ~10s then SIGKILL (same class of bug as nginx wrapping sh without exec).
shutdown_controller() {
    trap - TERM INT
    # Stop in-flight docker/compose children in this process group, then exit.
    kill -TERM -$$ 2>/dev/null || true
    exit 0
}
trap shutdown_controller TERM INT

# If SSH identity was provided for remote Docker, wire OpenSSH defaults.
if [ -n "${IDENTITY_FILE:-}" ] && [ -f "$IDENTITY_FILE" ]; then
    mkdir -p /tmp/.ssh-docker
    cp "$IDENTITY_FILE" /tmp/.ssh-docker/id_rsa
    chmod 600 /tmp/.ssh-docker/id_rsa
    printf '%s\n' 'Host *' '  StrictHostKeyChecking accept-new' '  IdentityFile /tmp/.ssh-docker/id_rsa' > /tmp/.ssh-docker/config
    export GIT_SSH_COMMAND="ssh -F /tmp/.ssh-docker/config"
    # docker CLI uses ssh from PATH; force config via home override when possible.
    export HOME=/tmp
    mkdir -p /tmp/.ssh
    cp /tmp/.ssh-docker/config /tmp/.ssh/config
    cp /tmp/.ssh-docker/id_rsa /tmp/.ssh/id_rsa
    chmod 700 /tmp/.ssh
    chmod 600 /tmp/.ssh/id_rsa /tmp/.ssh/config
fi

container_for_service() {
    case "$1" in
        nginx) printf '%s' 'nginx_container' ;;
        mysql) printf '%s' 'mysql_container' ;;
        postgres) printf '%s' 'postgres_container' ;;
        redis) printf '%s' 'redis_container' ;;
        rabbitmq) printf '%s' 'rabbitmq_container' ;;
        kafka) printf '%s' 'kafka_container' ;;
        mailpit) printf '%s' 'mailpit_container' ;;
        minio) printf '%s' 'minio_container' ;;
        supervisor) printf '%s' 'supervisor_container' ;;
        supervisor-*)
            # supervisor-8.1 → supervisor81_container
            # supervisor-8.2.33-alpine → supervisor8233alpine_container
            # BusyBox tr treats leading '-' in SET as options; use sed instead.
            printf 'supervisor%s_container' "$(printf '%s' "${1#supervisor-}" | sed 's/[-.]//g')"
            ;;
        php-*)
            # php-8.3 → php8.3_container ; php-8.3-alpine → php8.3alpine_container
            printf 'php%s_container' "$(printf '%s' "${1#php-}" | sed 's/-//g')"
            ;;
        *) return 1 ;;
    esac
}

profile_for_service() {
    case "$1" in
        nginx) printf '%s' 'nginx' ;;
        mysql|postgres|redis|rabbitmq|kafka|mailpit|minio|supervisor)
            printf '%s' "$1"
            ;;
        supervisor-*)
            printf '%s' "$1"
            ;;
        php-*)
            printf '%s' "$1"
            ;;
        *) return 1 ;;
    esac
}

is_infra_service() {
    case "$1" in
        mysql|postgres|redis|rabbitmq|kafka|mailpit|minio) return 0 ;;
        *) return 1 ;;
    esac
}

is_supervisor_service() {
    case "$1" in
        supervisor|supervisor-*) return 0 ;;
        *) return 1 ;;
    esac
}

list_php_services() {
    for f in /project/compose/php-*.yml; do
        [ -e "$f" ] || continue
        base=$(basename "$f" .yml)
        case "$base" in
            php-*.*) printf '%s\n' "$base" ;;
        esac
    done
}

list_infra_services() {
    printf '%s\n' mysql postgres redis rabbitmq kafka mailpit minio
}

list_supervisor_services() {
    for f in /project/compose/php-*.yml; do
        [ -f "$f" ] || continue
        sed -n 's/^  \(supervisor[^:]*\):[[:space:]]*$/\1/p' "$f"
    done
}

list_managed_services() {
    list_php_services
    printf '%s\n' nginx
    list_infra_services
    list_supervisor_services
}

# BuildKit resolves base images through Docker Desktop's internal DNS
# (192.168.65.7). That UDP path is often down while `docker pull` on the engine
# still works. Pull the missing base image, then retry the build.
hub_dns_failure() {
    grep -Eq 'auth\.docker\.io|network is unreachable|failed to fetch anonymous token|failed to resolve source metadata' "$1"
}

pull_base_images_from_log() {
    log_file="$1"
    pulled=0
    images=$(grep -oE 'docker\.io/[A-Za-z0-9._/-]+:[A-Za-z0-9._-]+' "$log_file" | sort -u)
    for image in $images; do
        echo "BuildKit cannot resolve ${image}; pulling it with the Docker engine"
        if docker pull "$image"; then
            pulled=1
        fi
    done
    [ "$pulled" -eq 1 ]
}

run_retrying_hub() {
    attempt=1
    max=4
    while :; do
        log=$(mktemp /tmp/hub-retry.XXXXXX) || return 1
        # tee so the caller redirect (status/*.last-*.log) grows while compose
        # runs. The progress panel polls that file; buffering until exit left it empty.
        set -o pipefail
        "$@" 2>&1 | tee "$log"
        status=$?
        set +o pipefail
        if [ "$status" -eq 0 ]; then
            rm -f "$log"
            return 0
        fi
        if [ "$attempt" -ge "$max" ] || ! hub_dns_failure "$log"; then
            rm -f "$log"
            return 1
        fi
        if pull_base_images_from_log "$log"; then
            echo "Base image is local; retrying build (attempt ${attempt}/${max})"
            rm -f "$log"
            attempt=$((attempt + 1))
            continue
        fi
        wait_s=$((attempt * 3))
        echo "Docker Hub DNS unreachable (attempt ${attempt}/${max}); retrying in ${wait_s}s"
        rm -f "$log"
        sleep "$wait_s"
        attempt=$((attempt + 1))
    done
}

prepare_compose_tmp() {
    host_project=$(to_daemon_bind_path "$1")
    tmp_dir="$2"
    mkdir -p "$tmp_dir/compose"
    # Bind mounts must use host paths (daemon-side). Build context and
    # include project_directory must stay container-visible (/project/...)
    # because the Docker CLI reads them from this container — not from the
    # rewritten files under /tmp/compose-*.
    rewrite_compose_paths() {
        # '|' is the sed delimiter; escape replacement metacharacters.
        repl=$(printf '%s' "$host_project" | sed -e 's/[\\&|]/\\&/g')
        sed \
            -e "s|- \\./|- ${repl}/|g" \
            -e "s|- \\.:|- ${repl}:|g" \
            -e "s|:-\\./|:-${repl}/|g" \
            -e 's|project_directory:[[:space:]]*\.[[:space:]]*$|project_directory: /project|' \
            -e 's|context:[[:space:]]*\.[[:space:]]*$|context: /project|' \
            -e 's|context:[[:space:]]*"\."[[:space:]]*$|context: /project|' \
            -e "s|context:[[:space:]]*'\\.'[[:space:]]*$|context: /project|" \
            -e 's|context:[[:space:]]*\./|context: /project/|g' \
            "$1"
    }
    rewrite_compose_paths /project/docker-compose.yml > "$tmp_dir/docker-compose.yml"
    if [ -f /project/docker-compose.dev.yml ]; then
        rewrite_compose_paths /project/docker-compose.dev.yml > "$tmp_dir/docker-compose.dev.yml"
    fi
    for f in /project/compose/*.yml; do
        [ -f "$f" ] || continue
        rewrite_compose_paths "$f" > "$tmp_dir/compose/$(basename "$f")"
    done
}

run_compose_build_up() {
    project_name="$1"
    compose_file="$2"
    profile="$3"
    service="$4"

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_file" --profile "$profile" build --progress=plain "$service"
    run_retrying_hub "$@" || return 1

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_file" --profile "$profile" up -d --no-deps "$service"
    "$@"
}

# Bind path accepted by the Linux engine behind docker.sock.
# macOS and Linux paths already start with / and are returned unchanged.
# A Windows D:\ or D:/ path is not absolute here: sed drops the backslashes,
# Compose then prefixes the project dir, and the leftover colon becomes
# "mount denied: too many colons". Docker Desktop exposes that drive at
# /run/desktop/mnt/host/<drive>/...
to_daemon_bind_path() {
    raw=$(printf '%s' "$1" | tr '\\' '/')
    case "$raw" in
        [A-Za-z]:*)
            drive=$(printf '%s' "$raw" | cut -c1 | tr '[:upper:]' '[:lower:]')
            rest=$(printf '%s' "$raw" | sed 's|^[A-Za-z]:/*||')
            printf '/run/desktop/mnt/host/%s/%s' "$drive" "$rest"
            ;;
        *)
            printf '%s' "$raw"
            ;;
    esac
}

project_mount_source() {
    docker inspect php_controller_container \
        --format '{{range .Mounts}}{{if eq .Destination "/project"}}{{.Source}}{{end}}{{end}}' \
        2>/dev/null || true
}

resolve_host_project() {
    host_project="${HOST_PROJECT_PATH:-}"
    if [ -z "$host_project" ] || [ "$host_project" = "/project" ]; then
        host_project=$(project_mount_source)
    fi

    slashed=$(printf '%s' "$host_project" | tr '\\' '/')
    case "$slashed" in
        [A-Za-z]:*)
            # Prefer the path the engine already used for /project when it is
            # a Unix path. If inspect still has D:\..., keep the slashed form
            # so backslashes are not lost before to_daemon_bind_path.
            inspected=$(printf '%s' "$(project_mount_source)" | tr '\\' '/')
            case "$inspected" in
                /*)
                    printf '%s' "$inspected"
                    return 0
                    ;;
                [A-Za-z]:/*)
                    host_project=$inspected
                    ;;
            esac
            ;;
    esac

    if [ -n "$host_project" ]; then
        to_daemon_bind_path "$host_project"
    fi
}

is_dev_build_env() {
    [ -f /project/.env ] && grep -Eq '^[[:space:]]*(DEVCOVE_IMAGE_REPO=["'\'']?devcove-local["'\'']?|DEVCOVE_PULL_POLICY=["'\'']?build["'\'']?)[[:space:]]*$' /project/.env
}

is_local_build_only() {
    _lbo_compose_file="$1"
    _lbo_service="$2"
    _lbo_service_file="$(dirname "$_lbo_compose_file")/compose/${_lbo_service}.yml"
    if [ -f "$_lbo_service_file" ] && grep -q 'image: devcove-local:' "$_lbo_service_file"; then
        return 0
    fi
    is_dev_build_env
}

service_has_build_definition() {
    _sbd_compose_file="$1"
    _sbd_service="$2"
    _sbd_service_file="$(dirname "$_sbd_compose_file")/compose/${_sbd_service}.yml"
    if [ -f "$_sbd_service_file" ] && grep -Eq '^[[:space:]]+build:[[:space:]]*$' "$_sbd_service_file"; then
        return 0
    fi
    if is_dev_build_env && [ -f "$(dirname "$_sbd_compose_file")/docker-compose.dev.yml" ]; then
        return 0
    fi
    return 1
}

run_compose_create() {
    project_name="$1"
    compose_file="$2"
    profile="$3"
    service="$4"
    dev_compose="$(dirname "$compose_file")/docker-compose.dev.yml"

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_file"
    if is_dev_build_env && [ -f "$dev_compose" ]; then
        set -- "$@" -f "$dev_compose"
    fi
    set -- "$@" --profile "$profile" build --progress=plain "$service"
    run_retrying_hub "$@" || return 1

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_file"
    if is_dev_build_env && [ -f "$dev_compose" ]; then
        set -- "$@" -f "$dev_compose"
    fi
    set -- "$@" --profile "$profile" create "$service"
    "$@"
}

# Pre-built Hub images (PHP, Nginx, MySQL, Redis, RabbitMQ, Kafka, etc.): prefer pull, then create.
# devcove-local:* or DEVCOVE_PULL_POLICY=build is built locally on this machine.
run_compose_pull_create() {
    project_name="$1"
    compose_file="$2"
    profile="$3"
    service="$4"

    if is_local_build_only "$compose_file" "$service"; then
        run_compose_create "$project_name" "$compose_file" "$profile" "$service"
        return $?
    fi

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_file" --profile "$profile" pull "$service"
    run_retrying_hub "$@" || true

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_file" --profile "$profile" create --no-build "$service"
    if "$@"; then
        return 0
    fi

    if ! service_has_build_definition "$compose_file" "$service"; then
        return 1
    fi

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_file" --profile "$profile" build --progress=plain "$service"
    run_retrying_hub "$@" || return 1

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_file" --profile "$profile" create "$service"
    "$@"
}

# Hub / pre-built images: create without build. Pull if the image is missing.
run_compose_create_or_pull() {
    project_name="$1"
    compose_file="$2"
    profile="$3"
    service="$4"

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_file" --profile "$profile" create --no-build "$service"
    if "$@"; then
        return 0
    fi

    run_compose_pull_create "$project_name" "$compose_file" "$profile" "$service"
}

run_compose_recreate_start() {
    project_name="$1"
    compose_file="$2"
    profile="$3"
    service="$4"
    dev_compose="$(dirname "$compose_file")/docker-compose.dev.yml"

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_file"
    if is_dev_build_env && [ -f "$dev_compose" ]; then
        set -- "$@" -f "$dev_compose"
    fi
    if [ -n "$profile" ]; then
        set -- "$@" --profile "$profile"
    fi
    set -- "$@" up -d --no-deps --force-recreate "$service"
    "$@"
}

run_compose_recreate_start_no_build() {
    project_name="$1"
    compose_file="$2"
    profile="$3"
    service="$4"

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_file"
    if [ -n "$profile" ]; then
        set -- "$@" --profile "$profile"
    fi
    set -- "$@" up -d --no-deps --no-build --force-recreate "$service"
    "$@"
}

# Pull latest image then force-recreate + start the service (apply compose.yml changes).
run_compose_pull_recreate() {
    project_name="$1"
    compose_file="$2"
    profile="$3"
    service="$4"

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_file" --profile "$profile" pull "$service"
    run_retrying_hub "$@" || return 1

    run_compose_recreate_start "$project_name" "$compose_file" "$profile" "$service"
}

run_compose_rm() {
    project_name="$1"
    compose_file="$2"
    profile="$3"
    service="$4"

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_file" --profile "$profile" rm -sf "$service"
    "$@"
}

run_compose_file_rm() {
    project_name="$1"
    compose_yml="$2"
    profile="$3"
    service="$4"

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_yml"
    if [ -n "$profile" ]; then
        set -- "$@" --profile "$profile"
    fi
    set -- "$@" rm -sf "$service"
    "$@"
}

run_compose_file_pull() {
    project_name="$1"
    compose_yml="$2"
    profile="$3"
    service="$4"

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_yml"
    if [ -n "$profile" ]; then
        set -- "$@" --profile "$profile"
    fi
    set -- "$@" pull "$service"
    run_retrying_hub "$@"
}

run_compose_file_build() {
    project_name="$1"
    compose_yml="$2"
    profile="$3"
    service="$4"
    dev_compose="$(dirname "$compose_yml")/docker-compose.dev.yml"

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_yml"
    if is_dev_build_env && [ -f "$dev_compose" ]; then
        set -- "$@" -f "$dev_compose"
    fi
    if [ -n "$profile" ]; then
        set -- "$@" --profile "$profile"
    fi
    set -- "$@" build --progress=plain "$service"
    run_retrying_hub "$@"
}

run_compose_file_create() {
    project_name="$1"
    compose_yml="$2"
    profile="$3"
    service="$4"

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_yml"
    if [ -n "$profile" ]; then
        set -- "$@" --profile "$profile"
    fi
    set -- "$@" create "$service"
    "$@"
}

run_compose_file_create_no_build() {
    project_name="$1"
    compose_yml="$2"
    profile="$3"
    service="$4"

    set -- docker compose -p "$project_name"
    if [ -f /project/.env ]; then
        set -- "$@" --env-file /project/.env
    fi
    set -- "$@" -f "$compose_yml"
    if [ -n "$profile" ]; then
        set -- "$@" --profile "$profile"
    fi
    set -- "$@" create --no-build "$service"
    "$@"
}

compose_file_safe_name() {
    name=$(basename "$1")
    case "$name" in
        *.yml|*.yaml) ;;
        *) return 1 ;;
    esac
    printf '%s' "$name" | grep -Eq '^[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.(yml|yaml)$' || return 1
    printf '%s' "$name"
}

write_compose_file_status() {
    # Do not assign state/request_id: this shell has no locals, and the caller
    # uses those names for the in-flight request.
    _cfs_queue_key="$1"
    _cfs_state="$2"
    _cfs_message_key="$3"
    _cfs_request_id="$4"
    _cfs_compose_file="$5"
    _cfs_updated_at=$(date -u '+%Y-%m-%dT%H:%M:%SZ')
    _cfs_temp_file="$STATUS_DIR/$_cfs_queue_key.json.tmp"
    printf '{"compose_file":"%s","queue_key":"%s","state":"%s","message_key":"%s","request_id":"%s","updated_at":"%s"}\n' \
        "$_cfs_compose_file" "$_cfs_queue_key" "$_cfs_state" "$_cfs_message_key" "$_cfs_request_id" "$_cfs_updated_at" > "$_cfs_temp_file"
    mv "$_cfs_temp_file" "$STATUS_DIR/$_cfs_queue_key.json"
}

parse_compose_file_request() {
    request="$1"
    compose_file=$(printf '%s' "$request" | sed -n 's/^.*"compose_file":"\([^"]*\)".*$/\1/p')
    queue_key=$(printf '%s' "$request" | sed -n 's/^.*"queue_key":"\([^"]*\)".*$/\1/p')
    action=$(printf '%s' "$request" | sed -n 's/^.*"action":"\([^"]*\)".*$/\1/p')
    request_id=$(printf '%s' "$request" | sed -n 's/^.*"request_id":"\([0-9a-f]*\)".*$/\1/p')

    compose_file=$(compose_file_safe_name "$compose_file") || return 1
    printf '%s' "$request_id" | grep -Eq '^[0-9a-f]{32}$' || return 1
    case "$action" in
        create|start|stop|restart|recreate) ;;
        *) return 1 ;;
    esac
    printf '%s' "$queue_key" | grep -Eq '^compose-file__[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.(yml|yaml)$' || return 1
    [ -f "/project/compose/$compose_file" ] || return 1
    return 0
}

handle_compose_file_request() {
    request="$1"
    request_file="$2"

    target_compose_file=$(printf '%s' "$request" | sed -n 's/^.*"compose_file":"\([^"]*\)".*$/\1/p')
    queue_key=$(printf '%s' "$request" | sed -n 's/^.*"queue_key":"\([^"]*\)".*$/\1/p')
    action=$(printf '%s' "$request" | sed -n 's/^.*"action":"\([^"]*\)".*$/\1/p')
    request_id=$(printf '%s' "$request" | sed -n 's/^.*"request_id":"\([0-9a-f]*\)".*$/\1/p')

    write_compose_file_status "$queue_key" "busy" "services.processing" "$request_id" "$target_compose_file"
    ok=0
    host_project=$(resolve_host_project) || true
    if [ -n "$host_project" ]; then
        project_name=$(docker inspect manager_container --format '{{index .Config.Labels "com.docker.compose.project"}}' 2>/dev/null) || true
        if [ -z "$project_name" ]; then
            project_name=$(basename "$host_project")
        fi
        tmp_dir="/tmp/compose-file.$$"
        prepare_compose_tmp "$host_project" "$tmp_dir"
        log_file="$STATUS_DIR/$queue_key.last-$action.log"
        : >"$log_file"
        while IFS='|' read -r service profile container has_build can_build; do
            [ -n "$service" ] || continue
            case "$action" in
                create)
                    if [ "$has_build" = "1" ] || { [ "$can_build" = "1" ] && is_dev_build_env; }; then
                        if run_compose_file_build "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1 \
                            && run_compose_file_create "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1; then
                            ok=1
                        fi
                    elif run_compose_file_create_no_build "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1; then
                        ok=1
                    elif run_compose_file_pull "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1 \
                        && run_compose_file_create_no_build "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1; then
                        ok=1
                    elif [ "$can_build" = "1" ] \
                        && run_compose_file_build "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1 \
                        && run_compose_file_create "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1; then
                        ok=1
                    fi
                    ;;
                recreate)
                    run_compose_file_rm "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1 || true
                    if [ "$has_build" = "1" ] || { [ "$can_build" = "1" ] && is_dev_build_env; }; then
                        if run_compose_file_build "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1 \
                            && run_compose_recreate_start "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1; then
                            ok=1
                        fi
                    elif run_compose_file_pull "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1 \
                        && run_compose_recreate_start_no_build "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1; then
                        ok=1
                    elif [ "$can_build" = "1" ] \
                        && run_compose_file_build "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1 \
                        && run_compose_recreate_start "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1; then
                        ok=1
                    fi
                    ;;
                start)
                    if [ -n "$container" ] && docker start "$container" >>"$log_file" 2>&1; then
                        if container_running "$container"; then
                            ok=1
                        else
                            docker logs --tail 40 "$container" >>"$log_file" 2>&1 || true
                        fi
                    fi
                    ;;
                stop)
                    if [ -n "$container" ] && docker stop "$container" >>"$log_file" 2>&1; then
                        ok=1
                    fi
                    ;;
                restart)
                    if [ -n "$container" ] && docker restart "$container" >>"$log_file" 2>&1; then
                        if container_running "$container"; then
                            ok=1
                        else
                            docker logs --tail 40 "$container" >>"$log_file" 2>&1 || true
                        fi
                    fi
                    ;;
            esac
        done <<EOF
$(awk '
BEGIN { svc=""; profile=""; container=""; has_build="0"; has_image="0" }
/^services:[[:space:]]*$/ { in_services=1; next }
in_services && /^[^ #]/ && !/^  / { exit }
in_services && /^  [a-zA-Z0-9][a-zA-Z0-9._-]*:[[:space:]]*$/ {
    if (svc != "") print svc "|" profile "|" container "|" (has_build == "1" && has_image != "1" ? "1" : "0") "|" has_build
    svc=$1
    sub(/:$/, "", svc)
    profile=""
    container=""
    has_build="0"
    has_image="0"
    next
}
in_services && /^    profiles:/ {
    if (match($0, /"([^"]+)"/)) {
        profile=substr($0, RSTART + 1, RLENGTH - 2)
    }
    next
}
in_services && /^    container_name:/ {
    container=$2
    gsub(/"/, "", container)
    next
}
in_services && /^    image:/ { has_image="1" }
in_services && /^    build:/ { has_build="1" }
END { if (svc != "") print svc "|" profile "|" container "|" (has_build == "1" && has_image != "1" ? "1" : "0") "|" has_build }
' "/project/compose/$target_compose_file")
EOF
        rm -rf "$tmp_dir"
    fi

    final_state="error"
    if [ "$ok" -eq 1 ]; then
        final_state="not_created"
        while IFS='|' read -r _svc _profile container _has_build _can_build; do
            [ -n "$container" ] || continue
            s=$(container_state "$container")
            if [ "$s" = "running" ]; then
                final_state="running"
                break
            fi
            if [ "$s" = "stopped" ]; then
                final_state="stopped"
            fi
        done <<EOF2
$(awk '
BEGIN { svc=""; profile=""; container=""; has_build="0"; has_image="0" }
/^services:[[:space:]]*$/ { in_services=1; next }
in_services && /^[^ #]/ && !/^  / { exit }
in_services && /^  [a-zA-Z0-9][a-zA-Z0-9._-]*:[[:space:]]*$/ {
    if (svc != "") print svc "|" profile "|" container "|" (has_build == "1" && has_image != "1" ? "1" : "0") "|" has_build
    svc=$1
    sub(/:$/, "", svc)
    profile=""
    container=""
    has_build="0"
    has_image="0"
    next
}
in_services && /^    profiles:/ {
    if (match($0, /"([^"]+)"/)) {
        profile=substr($0, RSTART + 1, RLENGTH - 2)
    }
    next
}
in_services && /^    container_name:/ {
    container=$2
    gsub(/"/, "", container)
    next
}
in_services && /^    image:/ { has_image="1" }
in_services && /^    build:/ { has_build="1" }
END { if (svc != "") print svc "|" profile "|" container "|" (has_build == "1" && has_image != "1" ? "1" : "0") "|" has_build }
' "/project/compose/$target_compose_file")
EOF2
        write_compose_file_status "$queue_key" "$final_state" "php_controller.action_success" "$request_id" "$target_compose_file"
    else
        write_compose_file_status "$queue_key" "error" "php_controller.action_failed" "$request_id" "$target_compose_file"
    fi
    drop_request_file "$request_file"
}

container_state() {
    container="$1"
    state=$(docker inspect --format '{{.State.Status}}' "$container" 2>/dev/null) || {
        printf '%s' 'not_created'
        return
    }
    if [ "$state" = "running" ]; then
        printf '%s' 'running'
    else
        printf '%s' 'stopped'
    fi
}

container_running() {
    container="$1"
    state=$(docker inspect --format '{{.State.Status}}' "$container" 2>/dev/null) || return 1
    [ "$state" = "running" ]
}

write_status() {
    # Do not assign state=: the main loop uses an empty state as "not read yet".
    # Overwriting it with "busy" made a failed create persist as Processing.
    _ws_service="$1"
    _ws_state="$2"
    _ws_message_key="$3"
    _ws_request_id="$4"
    _ws_updated_at=$(date -u '+%Y-%m-%dT%H:%M:%SZ')
    _ws_temp_file="$STATUS_DIR/$_ws_service.json.tmp"
    printf '{"service":"%s","state":"%s","message_key":"%s","request_id":"%s","updated_at":"%s"}\n' \
        "$_ws_service" "$_ws_state" "$_ws_message_key" "$_ws_request_id" "$_ws_updated_at" > "$_ws_temp_file"
    mv "$_ws_temp_file" "$STATUS_DIR/$_ws_service.json"
}

# One `docker ps` for every managed service. Per-container inspect on each
# idle tick blocked the request queue (start sat behind ~20 inspects).
refresh_managed_services() {
    snapshot=$(docker ps -a --format '{{.Names}}|{{.State}}' 2>/dev/null) || return 0
    for service in $(list_managed_services); do
        container=$(container_for_service "$service") || continue
        line=$(printf '%s\n' "$snapshot" | grep -m 1 "^${container}|" || true)
        case "$line" in
            "${container}|running") state="running" ;;
            "") state="not_created" ;;
            *) state="stopped" ;;
        esac
        write_status "$service" "$state" "php_controller.status_refreshed" ""
    done
}

drop_request_file() {
    if [ -n "${1:-}" ]; then
        rm -f "$1"
    fi
}

reject_request() {
    request_file="$1"
    updated_at=$(date -u '+%Y-%m-%dT%H:%M:%SZ')
    temp_file="$STATUS_DIR/last-error.json.tmp"
    printf '{"state":"error","message_key":"php_controller.invalid_request","updated_at":"%s"}\n' \
        "$updated_at" > "$temp_file"
    mv "$temp_file" "$STATUS_DIR/last-error.json"
    drop_request_file "$request_file"
}

write_modules_sidecar() {
    service="$1"
    container="$2"
    request_id="$3"
    updated_at=$(date -u '+%Y-%m-%dT%H:%M:%SZ')
    modules_json=$(docker exec "$container" php -m 2>/dev/null | tr -d '\r' | awk '
        BEGIN { printf "[" }
        /^\[/ { next }
        NF==0 { next }
        {
          if (n++) printf ","
          gsub(/\\/,"\\\\"); gsub(/"/,"\\\"")
          printf "\"%s\"", $0
        }
        END { printf "]" }
    ')
    if [ -z "$modules_json" ]; then
        modules_json='[]'
        ok=0
    else
        ok=1
    fi
    temp_file="$STATUS_DIR/$service.modules.json.tmp"
    printf '{"service":"%s","modules":%s,"updated_at":"%s","request_id":"%s","ok":%s}\n' \
        "$service" "$modules_json" "$updated_at" "$request_id" "$ok" > "$temp_file"
    mv "$temp_file" "$STATUS_DIR/$service.modules.json"
    [ "$ok" -eq 1 ]
}

extension_allowed() {
    # Any php extension name: starts with a letter, then a-z / digits / underscore.
    printf '%s' "$1" | grep -Eq '^[a-z][a-z0-9_]*$'
}

write_available_sidecar() {
    service="$1"
    container="$2"
    request_id="$3"
    updated_at=$(date -u '+%Y-%m-%dT%H:%M:%SZ')
    # docker-php-ext-install prints "Possible values for ext-name:" then a space-separated list.
    ext_json=$(docker exec "$container" sh -c 'docker-php-ext-install 2>&1' | tr -d '\r' | awk '
        BEGIN { printf "["; n=0 }
        /^Possible values for ext-name:/ { grab=1; next }
        grab && NF {
            for (i=1; i<=NF; i++) {
                name=tolower($i)
                if (name ~ /^[a-z][a-z0-9_]*$/) {
                    if (n++) printf ","
                    printf "\"%s\"", name
                }
            }
            grab=0
        }
        END { printf "]" }
    ')
    if [ -z "$ext_json" ] || [ "$ext_json" = '[]' ]; then
        ext_json='[]'
        ok=0
    else
        ok=1
    fi
    temp_file="$STATUS_DIR/$service.available-ext.json.tmp"
    printf '{"service":"%s","extensions":%s,"updated_at":"%s","request_id":"%s","ok":%s}\n' \
        "$service" "$ext_json" "$updated_at" "$request_id" "$ok" > "$temp_file"
    mv "$temp_file" "$STATUS_DIR/$service.available-ext.json"
    [ "$ok" -eq 1 ]
}

# install-ext / uninstall-ext require a valid extension name ([a-z][a-z0-9_]*).
parse_request_fields() {
    request="$1"
    request_id=$(printf '%s' "$request" | sed -n 's/^.*"request_id":"\([0-9a-f]*\)".*$/\1/p')
    service=$(printf '%s' "$request" | sed -n 's/^.*"service":"\([^"]*\)".*$/\1/p')
    action=$(printf '%s' "$request" | sed -n 's/^.*"action":"\([^"]*\)".*$/\1/p')
    extension=$(printf '%s' "$request" | sed -n 's/^.*"extension":"\([a-z0-9_]*\)".*$/\1/p')

    printf '%s' "$request_id" | grep -Eq '^[0-9a-f]{32}$' || return 1
    case "$service" in
        nginx) ;;
        mysql|postgres|redis|rabbitmq|kafka|mailpit|minio) ;;
        supervisor) ;;
        supervisor-*)
            printf '%s' "$service" | grep -Eq '^supervisor-[0-9]+(\.[0-9]+)+(-alpine|-trixie)?$' || return 1
            ;;
        php-*)
            printf '%s' "$service" | grep -Eq '^php-[0-9]+(\.[0-9]+)+(-alpine|-trixie)?$' || return 1
            ;;
        *) return 1 ;;
    esac
    case "$action" in
        start|stop|restart|create|recreate|install-version|pull-recreate|delete)
            [ -z "$extension" ] || return 1
            if [ "$action" = "install-version" ] && { is_infra_service "$service" || is_supervisor_service "$service"; }; then
                return 1
            fi
            if [ "$action" = "pull-recreate" ] && ! is_infra_service "$service"; then
                return 1
            fi
            if [ "$action" = "recreate" ] && { is_infra_service "$service" || is_supervisor_service "$service"; }; then
                return 1
            fi
            if [ "$action" = "delete" ] && ! is_infra_service "$service"; then
                return 1
            fi
            ;;
        modules|available-ext)
            [ "$service" != "nginx" ] || return 1
            is_infra_service "$service" && return 1
            is_supervisor_service "$service" && return 1
            [ -z "$extension" ] || return 1
            ;;
        install-ext|uninstall-ext)
            [ "$service" != "nginx" ] || return 1
            is_infra_service "$service" && return 1
            is_supervisor_service "$service" && return 1
            extension_allowed "$extension" || return 1
            ;;
        *) return 1 ;;
    esac
    return 0
}


if [ "${1:-}" = "once" ]; then
    # The script is bind-mounted without +x (and the mount may be noexec).
    # timeout must invoke it through sh, same as the container command.
    # Send SIGKILL 10s after SIGTERM so a hung child build cannot stay alive.
    exec timeout -k 10 600 /bin/sh "$0" once-run
fi
if [ "${1:-}" != "once-run" ]; then
    printf '%s\n' "usage: php-controller.sh once" >&2
    exit 1
fi

on_term() {
    trap - TERM INT
    if [ -n "${log_file:-}" ]; then
        printf '\n%s\n' 'Action timed out or was interrupted.' >>"$log_file" 2>/dev/null || true
    fi
    if [ -n "${queue_key:-}" ]; then
        write_compose_file_status "$queue_key" "error" "php_controller.action_failed" "${request_id:-}" "${target_compose_file:-}"
    elif [ -n "${service:-}" ]; then
        write_status "$service" "error" "php_controller.action_failed" "${request_id:-}"
    fi
    kill -TERM 0 2>/dev/null || true
    exit 143
}
trap on_term TERM INT

request=$(tr -d '\r\n' < "$STATUS_DIR/exec.json") || exit 1
request_file=""
state=""

if printf '%s' "$request" | grep -q '"compose_file"'; then
    if parse_compose_file_request "$request"; then
        handle_compose_file_request "$request" "$request_file"
        exit 0
    fi
    exit 1
fi

if ! parse_request_fields "$request"; then
    exit 1
fi

request_id=$(printf '%s' "$request" | sed -n 's/^.*"request_id":"\([0-9a-f]*\)".*$/\1/p')
service=$(printf '%s' "$request" | sed -n 's/^.*"service":"\([^"]*\)".*$/\1/p')
action=$(printf '%s' "$request" | sed -n 's/^.*"action":"\([^"]*\)".*$/\1/p')
extension=$(printf '%s' "$request" | sed -n 's/^.*"extension":"\([a-z0-9_]*\)".*$/\1/p')

case "$action" in
    create|recreate|install-version|pull-recreate) ;;
    *) exit 1 ;;
esac

container=$(container_for_service "$service") || exit 1
write_status "$service" "busy" "php_controller.processing" "$request_id"
ok=0
profile=$(profile_for_service "$service") || {
    write_status "$service" "$(container_state "$container")" "php_controller.action_failed" "$request_id"
    exit 1
}
host_project=$(resolve_host_project) || true
if [ -z "$host_project" ]; then
    write_status "$service" "$(container_state "$container")" "php_controller.action_failed" "$request_id"
    exit 1
fi
project_name=$(docker inspect manager_container --format '{{index .Config.Labels "com.docker.compose.project"}}' 2>/dev/null) || true
if [ -z "$project_name" ]; then
    project_name=$(basename "$host_project")
fi
tmp_dir="/tmp/compose-create.$$"
prepare_compose_tmp "$host_project" "$tmp_dir"
if [ "$action" = "pull-recreate" ]; then
    log_file="$STATUS_DIR/$service.last-pull-recreate.log"
    : >"$log_file"
    if is_infra_service "$service" && run_compose_pull_recreate "$project_name" "$tmp_dir/docker-compose.yml" \
        "$profile" "$service" >>"$log_file" 2>&1; then
        ok=1
    else
        cp "$log_file" "$STATUS_DIR/last-pull-recreate-error.log" 2>/dev/null || true
    fi
elif [ "$action" = "recreate" ]; then
    log_file="$STATUS_DIR/$service.last-recreate.log"
    : >"$log_file"
    if { [ "$service" = "nginx" ] || is_infra_service "$service"; } && ! is_dev_build_env; then
        if run_compose_recreate_start_no_build "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1; then
            ok=1
        elif run_compose_file_pull "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1 \
            && run_compose_recreate_start_no_build "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1; then
            ok=1
        else
            cp "$log_file" "$STATUS_DIR/last-recreate-error.log" 2>/dev/null || true
        fi
    elif run_compose_file_build "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1 \
        && run_compose_recreate_start "$project_name" "$tmp_dir/docker-compose.yml" "$profile" "$service" >>"$log_file" 2>&1; then
        ok=1
    else
        cp "$log_file" "$STATUS_DIR/last-recreate-error.log" 2>/dev/null || true
    fi
elif [ "$action" = "install-version" ]; then
    log_file="$STATUS_DIR/$service.last-install-version.log"
    : >"$log_file"
    if run_compose_build_up "$project_name" "$tmp_dir/docker-compose.yml" \
        "$profile" "$service" >"$log_file" 2>&1; then
        ok=1
    fi
elif is_infra_service "$service"; then
    log_file="$STATUS_DIR/$service.last-create.log"
    : >"$log_file"
    if run_compose_pull_create "$project_name" "$tmp_dir/docker-compose.yml" \
        "$profile" "$service" >>"$log_file" 2>&1; then
        ok=1
    else
        cp "$log_file" "$STATUS_DIR/last-create-error.log" 2>/dev/null || true
    fi
elif is_supervisor_service "$service"; then
    log_file="$STATUS_DIR/$service.last-create.log"
    : >"$log_file"
    if run_compose_create_or_pull "$project_name" "$tmp_dir/docker-compose.yml" \
        "$profile" "$service" >>"$log_file" 2>&1; then
        ok=1
    else
        cp "$log_file" "$STATUS_DIR/last-create-error.log" 2>/dev/null || true
    fi
else
    log_file="$STATUS_DIR/$service.last-create.log"
    : >"$log_file"
    if run_compose_pull_create "$project_name" "$tmp_dir/docker-compose.yml" \
        "$profile" "$service" >>"$log_file" 2>&1; then
        ok=1
    else
        cp "$log_file" "$STATUS_DIR/last-create-error.log" 2>/dev/null || true
    fi
fi
rm -rf "$tmp_dir"
state=$(container_state "$container")
if [ "$ok" -eq 1 ]; then
    write_status "$service" "$state" "php_controller.action_success" "$request_id"
    exit 0
fi
if [ "$state" = "not_created" ]; then
    state="error"
fi
write_status "$service" "$state" "php_controller.action_failed" "$request_id"
exit 1
