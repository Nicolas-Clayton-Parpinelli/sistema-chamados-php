#!/bin/sh
# Prepara o banco antes de subir o Apache: aplica migrations e, no modo demonstração,
# recria os dados de exemplo se o último reset tiver mais de 24 horas.
set -e

log() {
    echo "[entrypoint] $*" >&2
}

if [ -z "$DATABASE_URL" ]; then
    log "DATABASE_URL não definida. Configure a conexão do PostgreSQL nas variáveis de ambiente."
    exit 1
fi

# O banco pode demorar a aceitar conexões (pooler acordando, container do banco subindo):
# até 8 tentativas com espera crescente (2, 4, 6... s), cerca de 1 minuto no total.
attempt=1
max_attempts=8
until php bin/console migrate; do
    if [ "$attempt" -ge "$max_attempts" ]; then
        log "Não foi possível migrar o banco após $attempt tentativas. Confira DATABASE_URL e se o banco está no ar."
        exit 1
    fi
    wait=$((attempt * 2))
    log "Banco indisponível (tentativa $attempt de $max_attempts). Nova tentativa em ${wait}s..."
    attempt=$((attempt + 1))
    sleep "$wait"
done
log "Migrations em dia."

if [ "$DEMO_MODE" = "true" ]; then
    php bin/console demo:reset-if-due
fi

log "Iniciando o servidor na porta ${PORT}."
exec "$@"
