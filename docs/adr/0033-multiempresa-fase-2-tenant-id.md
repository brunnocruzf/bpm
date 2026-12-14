# ADR-0033 — Multiempresa: `tenant_id` em todo o domínio (Fase 2, parte 1)

- **Status:** proposto (2026-12-12). Continua sem substituir a ADR-0019.
- **Relaciona:** ADR-0032 (Fase 1), `docs/multi-tenancy/ROADMAP_MULTI_TENANT.md` (passos 1 a 3 e 7 da migração)

## Decisão
1. **Nome da coluna.** `tenant_id` é, em toda tabela, o tenant INTERNO do BPM. A coluna que já se chamava `directory_group.tenant_id` guardava o tenant EXTERNO do Entra (`tid`) e foi renomeada para `entra_tenant_id` (índice único acompanha).
2. **Classificação.** Toda tabela é da plataforma (lista explícita `App\Tenancy\TenantTables::GLOBAL`: framework, `tenant`, `tenant_domain`, `backup_catalog`, `backup_job`, `audit_purge_guard`) ou de tenant. O teste `TenantTablesTest` falha se existir tabela nova fora da lista sem `tenant_id` NOT NULL.
3. **Backfill sem UPDATE.** A migração cria (ou reaproveita) o tenant legado da organização e adiciona `tenant_id uuid NOT NULL DEFAULT '<tenant legado>'` a cada tabela de negócio. No PostgreSQL 11+ é só metadado: as linhas existentes já leem o legado, não há reescrita nem lock longo e `audit_event` (append-only) não precisa ser atualizada. Índice em `tenant_id` e FK para `tenant(id)` (`NOT VALID` seguido de `VALIDATE`, no PostgreSQL).
4. **Escritas antigas continuam válidas:** Eloquent e `DB::` cru que não informam `tenant_id` caem no tenant legado pelo DEFAULT. Isso só é correto com a chave desligada (um tenant); o DEFAULT sai quando a multiempresa ligar.
5. **Reconciliação:** `php artisan bpm:tenancy reconcile` lista, por tabela, linhas sem tenant ou com tenant inexistente e falha se houver.

## Ainda não feito (continua bloqueando ligar a chave — G4)
- Unicidades por tenant (~30 chaves: `process_catalog.key`, `app_setting.key`, `bpm_groups.key` etc.). Trocar o índice quebraria `upsert`/`ON CONFLICT` que dependem da coluna exata; exige auditar as chamadas antes.
- FKs compostas `(tenant_id, id)`, escopos globais nos models, revisão dos pontos `DB::` e remoção do DEFAULT.
- `app_setting` → `tenant_setting`, RLS e as Fases 3 a 7.

## Consequências
- A coluna aparece em `toArray()` dos models; testes de contrato cobrem as respostas da API.
- Reversível: `migrate:rollback --step=2` remove as colunas e devolve o nome antigo.
