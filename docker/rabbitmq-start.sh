#!/bin/sh
set -eu
if [ -n "${CCS_BROKER_PASSWORD_FILE:-}" ]; then
    RABBITMQ_DEFAULT_PASS=$(cat "$CCS_BROKER_PASSWORD_FILE")
    export RABBITMQ_DEFAULT_PASS
fi
: "${RABBITMQ_DEFAULT_PASS:?a RabbitMQ password is required}"
exec docker-entrypoint.sh "$@"
