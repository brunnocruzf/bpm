#!/bin/sh
# Opera as instâncias por organização (ADR-0019): cada organização é uma stack Compose isolada
# (banco, engine, anexos, cofre e volumes próprios) com as mesmas imagens.
#   TMSA → .env        (projeto bpm-tmsa)
#   IMS  → .env.ims    (projeto bpm-ims; modelo em .env.ims.example)
#   DEMO → .env.demo   (projeto bpm-demo; demonstração só com dados fictícios, modelo em .env.demo.example — ADR-0022)
#
#   ./orgs.sh list                       organizações configuradas
#   ./orgs.sh up [org]                   sobe/atualiza (todas, ou só uma)
#   ./orgs.sh ps|pull|build|down [org]
#   ./orgs.sh logs <org> [serviço]
#   ./orgs.sh backup [org]               pg_dump dos dois bancos em ./backups/<org>/<data>/
#   ./orgs.sh exec <org> <cmd...>        ex.: ./orgs.sh exec ims api php artisan bpm:superadmin set-password
#   ./orgs.sh reset demo                 recria a demonstração do zero (só a instância demo; apaga os dados dela)
set -e
cd "$(dirname "$0")"

orgs() {
  if [ -f .env ]; then echo tmsa; fi
  for f in .env.*; do
    case "$f" in *.example | '.env.*') continue ;; esac
    echo "${f#.env.}"
  done
}

env_file() {
  if [ "$1" = tmsa ]; then echo .env; else echo ".env.$1"; fi
}

compose() {
  org=$1
  shift
  file=$(env_file "$org")
  if [ ! -f "$file" ]; then
    echo "Organização '$org' sem $file (copie de .env.$org.example ou .env.example)." >&2
    exit 1
  fi
  docker compose -p "bpm-$org" --env-file "$file" "$@"
}

# A demonstração é descartável; as outras instâncias nunca. Só apaga volumes se o .env.demo for mesmo o da demonstração.
reset_demo() {
  if [ "$1" != demo ] || [ ! -f .env.demo ] || ! tr -d '\r' < .env.demo | grep -qx 'BPM_ORGANIZATION_KEY=demo' \
    || ! tr -d '\r' < .env.demo | grep -qx 'BPM_DEMO_LOGIN_ENABLED=true'; then
    echo "reset só vale para a demonstração: ./orgs.sh reset demo, com BPM_ORGANIZATION_KEY=demo e BPM_DEMO_LOGIN_ENABLED=true no .env.demo." >&2
    exit 1
  fi
  compose demo down -v
  compose demo up -d
}

backup() {
  dir="backups/$1/$(date +%Y%m%d-%H%M%S)"
  mkdir -p "$dir"
  compose "$1" exec -T postgres pg_dump -U postgres -Fc bpm_app > "$dir/bpm_app.dump"
  compose "$1" exec -T postgres pg_dump -U postgres -Fc flowable > "$dir/flowable.dump"
  echo "$1: $dir (inclua também o volume storagedata e, separada, a chave do cofre)"
}

each() {
  action=$1
  target=$2
  for org in ${target:-$(orgs)}; do
    echo "== $org"
    case "$action" in
      up) compose "$org" up -d ;;
      ps | pull | build | down) compose "$org" "$action" ;;
      backup) backup "$org" ;;
    esac
  done
}

cmd=${1:-}
[ $# -gt 0 ] && shift
case "$cmd" in
  list) orgs ;;
  up | ps | pull | build | down | backup) each "$cmd" "${1:-}" ;;
  logs)
    org=$1
    shift
    compose "$org" logs --tail=200 "$@"
    ;;
  exec)
    org=$1
    shift
    compose "$org" exec "$@"
    ;;
  reset) reset_demo "${1:-}" ;;
  *)
    sed -n '2,14p' "$0"
    exit 1
    ;;
esac
