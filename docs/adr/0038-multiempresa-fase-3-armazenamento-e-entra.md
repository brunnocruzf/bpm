# ADR-0038 — Multiempresa: armazenamento e Entra por tenant (Fase 3, parte 2)

- **Status:** proposto (2026-12-12). Continua sem substituir a ADR-0019.
- **Relaciona:** ADR-0036, ADR-0037, `docs/multi-tenancy/ROADMAP_MULTI_TENANT.md` (seção 9, itens 9, 11 e 12)

## Decisão (inerte com a chave desligada)
1. **Prefixo de objeto** (`TenantStorage`): anexos, identidade visual, fotos, relatórios e imagens da base de conhecimento passam a nascer em `tenants/<uuid>/...` (6 pontos de criação). Toda leitura, exclusão ou verificação por `object_key` (9 pontos) passa por `TenantStorage::guard()`: chave com prefixo de outro tenant, ou chave antiga (sem prefixo) lida por quem não é o tenant legado, responde como inexistente (404 genérico). **Objetos antigos não são movidos** (a coluna guarda a chave completa); pertencem ao tenant legado.
2. **Entra por tenant:** a configuração já é `app_setting` (escopada por tenant). Faltava o **fallback**: sem configuração própria, `EntraAuthConfig` caía no Entra do ambiente (o da TMSA). Agora só o tenant legado (`LegacyTenant`) usa o ambiente; um tenant novo sem Entra próprio fica sem login (tenant_id e audiências vazios), nunca no Entra da plataforma.
3. **Graph/diretório:** a credencial vem de `app_setting` (por tenant), o cursor e as tabelas são escopados, o lock da sincronização ganhou prefixo de tenant e o token app-only em memória já é chaveado por tenant+cliente+credencial+escopo.
4. **Cache:** fechado o buraco do lint para chaves não literais (configuração do Entra, destino ativo de armazenamento, lock do diretório, token das integrações REST e memória de ferramentas do agente de IA passaram a levar o prefixo). O teste agora cobre chaves literais e não literais.

## Ainda não feito (continua bloqueando ligar a chave — G4)
- Chave de cofre derivada por tenant (`BPM_SECRETS_KEY_FILE`), e-mail/SMTP por tenant (hoje cai no ambiente), canais do Reverb com `tenant_id`, Carbone e relatórios com diretório temporário por tenant, AX e allowlist de integrações por tenant, logs com `tenant_id` pseudonimizado.
- FKs compostas, remoção do `DEFAULT` de `tenant_id`, `app_setting` → `tenant_setting`, RLS.
