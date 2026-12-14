#!/bin/bash
# Agente de ingress do BPM (roda NO HOST, como root, pelo systemd): cria o vhost do Apache e o certificado Let's Encrypt de cada
# cliente novo cadastrado pelo console (/admin/tenants). A API (em container) só deixa um PEDIDO em REQ_DIR; este agente
# NÃO confia no arquivo: revalida o nome, só cria arquivos próprios (bpm-tenant-<host>.conf), testa o Apache antes de recarregar
# e desfaz tudo se algo falhar. Nunca toca em outro vhost (nem no do bpm.<base>).
set -uo pipefail

STATE_DIR="${BPM_INGRESS_DIR:-/var/lib/bpm-ingress}"
REQ_DIR="$STATE_DIR/requests"
STA_DIR="$STATE_DIR/status"
ENV_FILE="${BPM_ENV_FILE:-/opt/bpm/deploy/docker/.env}"
WEBROOT="${BPM_ACME_WEBROOT:-/var/www/certbot}"
UPSTREAM="${BPM_INGRESS_UPSTREAM:-http://127.0.0.1:8090}"
SITES="/etc/apache2/sites-available"
PREFIX="bpm-tenant-"
RESERVED=" www api mail admin apidax apidaxhmg n8n demo superadmin bpm "

mkdir -p "$REQ_DIR" "$STA_DIR"
exec 9>"$STATE_DIR/.lock"; flock -n 9 || exit 0

BASE=$(grep -aE '^BPM_TENANT_BASE_DOMAIN=' "$ENV_FILE" 2>/dev/null | tail -n1 | cut -d= -f2- | tr -d '"'"'"' \r' | tr 'A-Z' 'a-z')
[ -n "$BASE" ] || { echo "BPM_TENANT_BASE_DOMAIN vazio: nada a fazer"; exit 0; }
BASE_RE=$(printf '%s' "$BASE" | sed 's/\./\\./g')

status() { # host state message [expires]
  local tmp; tmp=$(mktemp "$STA_DIR/.tmp.XXXXXX")
  printf '{"state":"%s","message":"%s","certExpiresAt":%s,"at":"%s"}\n' "$2" "$(printf '%s' "$3" | tr -d '"\\' | cut -c1-300)" "${4:+\"$4\"}" "$(date -u +%FT%TZ)" | sed 's/"certExpiresAt":,/"certExpiresAt":null,/' > "$tmp"
  chmod 644 "$tmp"; mv -f "$tmp" "$STA_DIR/$1.json"
}

cert_expiry() { openssl x509 -enddate -noout -in "/etc/letsencrypt/live/$1/fullchain.pem" 2>/dev/null | cut -d= -f2 | xargs -I{} date -u -d "{}" +%FT%TZ 2>/dev/null; }

vhost80() { cat <<V
<VirtualHost *:80>
    ServerName $1
    Alias /.well-known/acme-challenge/ $WEBROOT/.well-known/acme-challenge/
    <Directory $WEBROOT>
        Require all granted
    </Directory>
    RewriteEngine On
    RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
    RewriteRule ^ https://$1%{REQUEST_URI} [R=301,L]
    ErrorLog \${APACHE_LOG_DIR}/bpm-tenant-error.log
    CustomLog \${APACHE_LOG_DIR}/bpm-tenant-access.log combined
</VirtualHost>
V
}
vhost443() { cat <<V

<VirtualHost *:443>
    ServerName $1
    SSLEngine on
    SSLCertificateFile /etc/letsencrypt/live/$1/fullchain.pem
    SSLCertificateKeyFile /etc/letsencrypt/live/$1/privkey.pem
    ProxyRequests Off
    ProxyPreserveHost On
    ProxyTimeout 120
    RequestHeader set X-Forwarded-Proto "https"
    RequestHeader set X-Forwarded-Port "443"
    ProxyPass /ws/app/ ws://${UPSTREAM#http://}/ws/app/ timeout=3600
    ProxyPass / $UPSTREAM/
    ProxyPassReverse / $UPSTREAM/
    ErrorLog \${APACHE_LOG_DIR}/bpm-tenant-error.log
    CustomLog \${APACHE_LOG_DIR}/bpm-tenant-access.log combined
</VirtualHost>
V
}

apply() { # valida a configuração do Apache; se falhar, restaura o arquivo anterior e não recarrega
  local conf="$1" backup="$2"
  if apache2ctl configtest >/dev/null 2>&1; then systemctl reload apache2 && return 0; fi
  if [ -n "$backup" ] && [ -f "$backup" ]; then cp -f "$backup" "$conf"; else a2dissite "$(basename "$conf" .conf)" >/dev/null 2>&1; rm -f "$conf"; fi
  apache2ctl configtest >/dev/null 2>&1 && systemctl reload apache2
  return 1
}

process() {
  local f="$1" host conf backup=""
  [ -f "$f" ] && [ ! -L "$f" ] && [ "$(stat -c %s "$f")" -le 300 ] || { rm -f "$f"; return; }
  host=$(head -n1 "$f" | tr -d ' \r\n' | tr 'A-Z' 'a-z'); rm -f "$f"
  if ! printf '%s' "$host" | grep -qE "^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.${BASE_RE}\$"; then echo "recusado (fora do padrão <cliente>.$BASE): $host"; return; fi
  local label="${host%%.*}"
  if [[ "$RESERVED" == *" $label "* ]]; then status "$host" error "Nome reservado: $label"; return; fi
  conf="$SITES/$PREFIX$host.conf"
  # nunca assume um nome que outro vhost (que não é nosso) já declara
  if grep -rlaE "^\s*Server(Name|Alias)\s+.*\b${host//./\\.}\b" /etc/apache2/sites-enabled/ /etc/apache2/sites-available/ 2>/dev/null | grep -qv "/$PREFIX"; then
    status "$host" error "Outro vhost do Apache já declara este nome; nada foi alterado."; return; fi
  status "$host" working "Criando o vhost e pedindo o certificado"
  [ -f "$conf" ] && { backup=$(mktemp); cp -f "$conf" "$backup"; }
  if [ ! -f "/etc/letsencrypt/live/$host/fullchain.pem" ]; then
    vhost80 "$host" > "$conf"; a2ensite "$PREFIX$host" >/dev/null 2>&1
    apply "$conf" "$backup" || { status "$host" error "A configuração do Apache foi recusada (configtest); desfeito."; return; }
    mkdir -p "$WEBROOT/.well-known/acme-challenge"
    if ! out=$(timeout 180 certbot certonly --webroot -w "$WEBROOT" -d "$host" --non-interactive --agree-tos --register-unsafely-without-email 2>&1); then
      status "$host" error "Falha ao emitir o certificado: $(printf '%s' "$out" | tail -n 3 | tr '\n' ' ')"; return; fi
  fi
  { vhost80 "$host"; vhost443 "$host"; } > "$conf"; a2ensite "$PREFIX$host" >/dev/null 2>&1
  apply "$conf" "$backup" || { status "$host" error "A configuração HTTPS foi recusada (configtest); desfeito."; return; }
  status "$host" ok "HTTPS ativo" "$(cert_expiry "$host")"
  echo "ok: $host"
}

for f in "$REQ_DIR"/*.req; do [ -e "$f" ] || continue; process "$f"; done
