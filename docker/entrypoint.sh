#!/bin/sh
# Prepara o banco antes de subir o Apache: aplica migrations e, no modo demonstração,
# recria os dados de exemplo se o último reset tiver mais de 24 horas.
set -e

if [ -z "$DATABASE_URL" ]; then
    echo "[entrypoint] DATABASE_URL não definida." >&2
    exit 1
fi

attempt=1
until php bin/console migrate; do
    if [ "$attempt" -ge 5 ]; then
        echo "[entrypoint] Banco indisponível após $attempt tentativas." >&2
        exit 1
    fi
    echo "[entrypoint] Banco indisponível, nova tentativa em 3 s..." >&2
    attempt=$((attempt + 1))
    sleep 3
done

if [ "$DEMO_MODE" = "true" ]; then
    php bin/console demo:reset-if-due
fi

exec "$@"
