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

# O banco pode demorar a aceitar conexões (pooler acordando, container do banco subindo). O
# migrate sai com 75 quando o problema é temporário (conexão recusada, servidor iniciando): só
# nesse caso tenta de novo, até 8 vezes com espera crescente (2, 4, 6... s, cerca de 1 minuto).
# Qualquer outro erro (senha errada, migration alterada, configuração inválida) para na hora,
# com a mensagem do próprio migrate logo acima.
attempt=1
max_attempts=8
while :; do
    status=0
    php bin/console migrate || status=$?
    if [ "$status" -eq 0 ]; then
        break
    fi
    if [ "$status" -ne 75 ]; then
        log "O migrate falhou com um erro que não se resolve tentando de novo (código $status). Veja a mensagem acima."
        exit "$status"
    fi
    if [ "$attempt" -ge "$max_attempts" ]; then
        log "Banco indisponível depois de $attempt tentativas. Confira DATABASE_URL e se o banco está no ar (no Supabase gratuito, se o projeto não está pausado)."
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
