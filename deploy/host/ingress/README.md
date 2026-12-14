# Ingress automático dos clientes (vhost do Apache + certificado)

Quando alguém cadastra um endereço em **Administração → Clientes (tenants)**, o console pede o vhost e o certificado sozinho. Nada de SSH ou comandos.

## Como funciona
1. A API (container) deixa um pedido em `/var/ingress/requests/<host>.req` (pasta do host `/var/lib/bpm-ingress`, montada no compose).
2. O agente `bpm-ingress-agent.sh` (root, systemd, a cada 20 s) **revalida o nome** (só `<cliente>.<BPM_TENANT_BASE_DOMAIN>`, um nível, fora da lista reservada, sem colidir com vhost de outro site), cria `bpm-tenant-<host>.conf` (porta 80 com o desafio ACME), pede o certificado ao Let's Encrypt (`certbot --webroot`, a conta que já existe no servidor) e então escreve o vhost 443 (proxy para `127.0.0.1:8090` com `ProxyPreserveHost On`, igual ao do bpm). Antes de cada recarga roda `apache2ctl configtest`; se falhar, **desfaz** o arquivo. Grava o estado em `status/<host>.json`.
3. **Validar o endereço** no console ("Verificar DNS e HTTPS") confere DNS e o certificado ao vivo, mostra o estado do agente e, se não há HTTPS nem pedido, já faz o pedido. **Ativar** o endereço é recusado (`ingress_not_ready`) enquanto o HTTPS não for válido, a menos que se confirme a ativação forçada (fica na auditoria).

## Instalação (uma vez por servidor)
```
install -m 0755 deploy/host/ingress/bpm-ingress-agent.sh /usr/local/sbin/
install -m 0644 deploy/host/ingress/bpm-ingress.{service,timer} /etc/systemd/system/
install -m 0755 deploy/host/ingress/renew-reload.sh /etc/letsencrypt/renewal-hooks/deploy/bpm-ingress-reload.sh
mkdir -p /var/lib/bpm-ingress/status && install -d -m 1777 /var/lib/bpm-ingress/requests
systemctl daemon-reload && systemctl enable --now bpm-ingress.timer
```
No `.env` do compose: `BPM_INGRESS_AUTO=true` (e, se o container não alcançar o próprio IP público, `BPM_INGRESS_CHECK_ADDRESS=<IP do host>`). Recrie a `api`.

## Limites e cuidados
- É um agente **root** no host: por isso não confia no arquivo de pedido (revalida tudo) e só cria/remove arquivos `bpm-tenant-*`. Nunca altera o vhost do `bpm.<base>` nem de outros sites.
- Um certificado por cliente (HTTP-01). Curinga `*.<base>` exigiria desafio DNS-01 com API do provedor de DNS; não é necessário.
- O certbot renova sozinho; o gancho `renew-reload.sh` recarrega o Apache depois.
- Liberar ou arquivar o endereço **não remove** o vhost (use `a2dissite bpm-tenant-<host>` e apague o arquivo se quiser).
- Limite do Let's Encrypt: 50 certificados por semana por domínio registrado.
