#!/bin/sh
# Migrações com o papel DONO (bpm_app), nunca com o runtime (ADR-0045). Rode na pasta deploy/docker:
#   sh migrate.sh                       # usa ./.env
#   BPM_ENV_FILE=.env.ims sh migrate.sh -p bpm-ims   # outra organização (o -p vai ao docker compose)
# A senha do dono sai do .env e só existe neste contêiner de uma execução; os serviços de longa duração (api, workers) usam o papel de runtime.
set -eu
ENV_FILE="${BPM_ENV_FILE:-./.env}"
[ -f "$ENV_FILE" ] || { echo "arquivo $ENV_FILE não encontrado" >&2; exit 2; }
# O .env é lido pelo docker compose, não é um script de shell: um valor com parênteses ou espaços quebraria um `. .env`.
# Por isso só a senha do dono é extraída (última ocorrência, sem aspas nem CR).
BPM_APP_DB_PASSWORD=$(grep -E '^BPM_APP_DB_PASSWORD=' "$ENV_FILE" | tail -n 1 | cut -d= -f2- | tr -d '\r' | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//")
: "${BPM_APP_DB_PASSWORD:?BPM_APP_DB_PASSWORD ausente em $ENV_FILE}"
PROJECT=""
if [ "${1:-}" = "-p" ]; then PROJECT="-p $2"; shift 2; fi
# --entrypoint php: o entrypoint da imagem roda config:cache/route:cache e outros comandos artisan ANTES do comando pedido, e com o papel dono
# (sem RLS forçado) a guarda G6 os recusa; o migrate não precisa desse preparo e é o único comando que a marca BPM_TENANCY_MIGRATING libera.
# shellcheck disable=SC2086
exec docker compose $PROJECT --env-file "$ENV_FILE" run --rm --no-deps --entrypoint php \
  -e DB_USERNAME=bpm_app -e BPM_TENANCY_MIGRATING=1 -e DB_PASSWORD="$BPM_APP_DB_PASSWORD" \
  api artisan migrate --force "$@"
