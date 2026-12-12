# ADR-0034 — Multiempresa: unicidades por tenant (Fase 2, parte 2)

- **Status:** proposto (2026-12-12). Continua sem substituir a ADR-0019.
- **Relaciona:** ADR-0033 (`tenant_id` nas tabelas), `docs/multi-tenancy/ROADMAP_MULTI_TENANT.md` (seção 4)

## Auditoria dos pontos que dependem de unicidade
- `upsert` / `ON CONFLICT (cols)`: só `ai_preferences` (chave primária `user_id`), fora do escopo.
- `insertOrIgnore` (`ON CONFLICT DO NOTHING`, sem alvo): `ai_consent`, `user_pinned_flows` (chaves primárias), `app_setting` e `sequence_counter` (escopadas). Continuam deduplicando, porque o `DEFAULT` coloca o código antigo no tenant legado.
- `firstOrCreate` / `updateOrCreate`: consultam antes de inserir e não dependem do índice exato.
- Único tratamento de violação de unicidade: `CallFlows` (`instance_link.child_instance_id`), que não muda.
- Nenhuma chave estrangeira aponta para coluna que não seja a chave primária, então soltar um índice único não quebra FK.

## Decisão
1. **26 unicidades de negócio** passam a `(tenant_id, colunas)` (migração `scope_unique_keys_by_tenant`): configurações, grupos, catálogo de processos, número de instância (índice parcial `WHERE NOT is_test` preservado), contador de sequência, integrações, destinos de armazenamento, usuários (`username`, `entra_oid+entra_tid`, `idp_subject+idp_tenant`), idempotência, outbox, notificações, tabelas de decisão e outras.
2. O índice novo é criado **antes** de soltar o antigo; no PostgreSQL, constraint é solta com `DROP CONSTRAINT` e índice com `DROP INDEX`. Reversível (`migrate:rollback --step=1`).
3. **Ficam globais, de propósito:** unicidades amarradas a um pai ou usuário do mesmo tenant (`catalog_id+version`, `user_id+...`), segredos aleatórios (`token_hash`) e identificadores do engine (`engine_process_instance_id`, `engine_task_id`, `child_instance_id`), a revalidar com `tenantId` do Flowable na Fase 3. A lista está em `TenantUniqueKeysTest::KEPT_GLOBAL`; unicidade nova fora dela sem `tenant_id` falha o CI.

## Consequência
Com um único tenant (hoje) nada muda: `(tenant_id, chave)` equivale à unicidade anterior. Dois tenants passam a poder repetir a mesma chave no banco. **Consultas por chave sem filtro de tenant ainda não são seguras com mais de um tenant** (escopos nos models, Fase 2 parte 3), por isso ligar a chave segue recusado (G4).
