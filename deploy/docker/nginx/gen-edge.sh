#!/bin/sh
# Gera o nginx de borda ENDURECIDO para a multiempresa (ADR-0049): só os nomes informados são atendidos; qualquer outro Host recebe 421.
# Uso:  sh nginx/gen-edge.sh bpm.tmsa.ind.br '*.tmsa.ind.br' > nginx/edge.generated.conf
#       e no .env:  BPM_EDGE_CONF=./nginx/edge.generated.conf     (depois: docker compose up -d reverse-proxy)
# Sem BPM_EDGE_CONF o compose usa nginx/edge.conf, como sempre (server_name _, comportamento atual).
set -eu
[ "$#" -ge 1 ] || { echo "informe ao menos um nome de host" >&2; exit 2; }
for h in "$@"; do
  case "$h" in *[!A-Za-z0-9.*-]*|'') echo "nome de host inválido: $h" >&2; exit 2 ;; esac
done
names="$*"
dir="$(cd "$(dirname "$0")" && pwd)"
cat <<CONF
# GERADO por nginx/gen-edge.sh — não edite; gere de novo. Hosts atendidos: $names
server {
  listen 80 default_server;
  server_name _;
  server_tokens off;
  # Host desconhecido nunca chega à aplicação (421 Misdirected Request), nem revela se o nome existe
  return 421;
}

CONF
sed "s/server_name _;/server_name $names;/" "$dir/edge.conf"
