# ADR-0039 — Multiempresa: cofre, e-mail e canais de tempo real por tenant (Fase 3, parte 3)

- **Status:** proposto (2026-12-12). Continua sem substituir a ADR-0019.
- **Relaciona:** ADR-0028 (tempo real), ADR-0038, `docs/multi-tenancy/ROADMAP_MULTI_TENANT.md` (seção 12, controles por área)

## Decisão (inerte com a chave desligada)
1. **Cofre de segredos (`SecretStore`):** a chave de cada tenant é derivada da mestra (`HMAC-SHA256` com o id do tenant), então comprometer o contexto de A não abre os segredos de B e o `key_id` de cada tenant é diferente. O **tenant legado e a multiempresa desligada seguem com a chave mestra**: os segredos já gravados continuam legíveis. Referências `file:` (segredos montados em `/run/secrets`) são da plataforma: só o tenant legado as lê; outro tenant só lê arquivos com o próprio prefixo `tenant-<id>--`.
2. **E-mail:** a configuração já é por tenant (`app_setting`). O remetente padrão da plataforma (`bpm@...`) deixou de ser o padrão de um tenant novo: só o legado o herda; os demais precisam configurar o próprio (provedor `disabled` em produção continua sendo o padrão, então nada sai).
3. **Canais do Reverb:** com a multiempresa ligada o canal é `tenants.{tenant}.users.{id}` e só assina quem pertence ao tenant do contexto; o nome antigo (`users.{id}`) deixa de valer. O servidor informa o nome ao SPA em `GET /me` (`realtime.channel`), e o SPA assina esse nome (campo opcional: sem ele usa `users.{id}`). **A mudança do SPA só entra em vigor com uma nova imagem do front**, que é necessária apenas antes de ligar a chave.

## Ainda não feito (continua bloqueando ligar a chave — G4)
Relatórios e Carbone com diretório temporário e fila por tenant, AX e allowlist de integrações por tenant, logs com `tenant_id` pseudonimizado, remoção do `DEFAULT` de `tenant_id`, `app_setting` → `tenant_setting`, RLS.
