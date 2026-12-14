#!/bin/sh
# Migrações com o papel DONO (bpm_app), nunca com o runtime (ADR-0045). Rode na pasta deploy/docker:
#   sh migrate.sh                       # usa ./.env
#   BPM_ENV_FILE=.env.ims sh migrate.sh -p bpm-ims   # outra organização (o -p vai ao docker compose)
# A senha do dono sai do .env e só existe neste contêiner de uma execução; os serviços de longa duração (api, workers) usam o papel de runtime.
set -eu
ENV_FILE="${BPM_ENV_FILE:-./.env}"
[ -f "$ENV_FILE" ] || { echo "arquivo $ENV_FILE não encontrado" >&2; exit 2; }
set -a; . "$ENV_FILE"; set +a
: "${BPM_APP_DB_PASSWORD:?BPM_APP_DB_PASSWORD ausente em $ENV_FILE}"
PROJECT=""
if [ "${1:-}" = "-p" ]; then PROJECT="-p $2"; shift 2; fi
# shellcheck disable=SC2086
exec docker compose $PROJECT --env-file "$ENV_FILE" run --rm --no-deps \
  -e DB_USERNAME=bpm_app -e DB_PASSWORD="$BPM_APP_DB_PASSWORD" \
  api php artisan migrate --force "$@"
