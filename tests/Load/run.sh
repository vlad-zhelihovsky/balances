#!/bin/bash
set -euo pipefail

workers=${WORKER_REPLICAS-3}
publishers=${PUBLISHER_REPLICAS-3}
args=("$LOAD_SCENARIO" "$LOAD_COUNT" "$LOAD_RATE" "$workers" "$publishers")
id=$(openssl rand -hex 10)
[[ $id =~ ^[a-f0-9]{20}$ ]]
project=balances-load-$id
export LOAD_IMAGE=balances-php:load-$id
unset COMPOSE_PROFILES

load_compose() {
    docker compose -p "$project" -f compose.yaml -f compose.load.yaml "$@"
}

load_php() {
    load_compose run --rm -T --no-deps php php "$@"
}

cleanup() {
    local status=$? cleanup_failed=0
    trap - EXIT INT TERM
    if ((status)); then
        load_compose logs --tail=5 php worker publisher rabbitmq postgres >&2 || true
    fi
    load_compose down -v --remove-orphans || cleanup_failed=1
    if docker image inspect "$LOAD_IMAGE" >/dev/null 2>&1; then
        docker image rm "$LOAD_IMAGE" || cleanup_failed=1
    fi
    if ((status == 0)); then
        status=$cleanup_failed
    fi
    if ((status)); then
        echo "FAIL $project" >&2
        exit "$status"
    fi
    echo "PASS $project"
}

check_replicas() {
    local service=$1 expected=$2 actual
    actual=$(load_compose ps --status running -q "$service" | wc -l)
    if ((actual != 10#$expected)); then
        echo "$service replicas expected=$expected actual=$actual" >&2
        return 1
    fi
}

check_queues() {
    load_compose exec -T rabbitmq rabbitmqctl list_queues -p /balances_test \
        name messages_ready messages_unacknowledged |
        awk '/^balance\./ {print; n++; if ($2 != 0 || $3 != 0) bad=1} END {exit (bad || n!=5)}'
}

trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# Run the same validation on hosts with and without PHP 8.4.
if php -r 'exit(PHP_VERSION_ID < 80400 ? 1 : 0);' 2>/dev/null; then
    validator=(php)
else
    validator=(docker run --rm -i --network none --entrypoint php "$LOAD_IMAGE")
    load_compose build php
fi
"${validator[@]}" tests/Load/validate.php "${args[@]}"
load_compose config --format json | "${validator[@]}" tests/Load/config.php "$project" "$LOAD_IMAGE"

load_compose up -d --build --wait --wait-timeout 180 worker publisher
load_php bin/console lint:container
load_php bin/console balances:health
check_replicas worker "$workers"
check_replicas publisher "$publishers"
check_queues

load_php bin/console balances:load "$id" "${args[@]}"
check_queues
load_compose stop worker publisher
check_queues
load_php bin/console balances:load "$id" "${args[@]}" --final
if [[ $LOAD_SCENARIO == retry ]]; then
    load_compose logs --no-log-prefix --no-color worker | load_php tests/Load/retries.php "$id" "${args[@]}"
fi
