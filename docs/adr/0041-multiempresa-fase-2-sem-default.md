# ADR-0041 — Multiempresa: `tenant_id` sem DEFAULT (Fase 2, parte 4b)

- **Status:** proposto (2026-12-12). Continua sem substituir a ADR-0019.
- **Relaciona:** ADR-0033 (coluna com DEFAULT), ADR-0040 (gravação explícita e FKs compostas)

## Decisão
1. A migração `drop_tenant_id_default` remove o `DEFAULT` de `tenant_id` das tabelas de tenant (PostgreSQL). Desde a ADR-0040 o código grava o tenant explicitamente; sem o `DEFAULT`, uma gravação sem tenant **falha no banco** (NOT NULL) em vez de cair em silêncio no tenant legado. O SQLite não altera `DEFAULT` por `ALTER`: nos testes ele continua, e a gravação explícita é coberta por testes. Reversível (`down` restaura o `DEFAULT` com o tenant legado).
2. **Gravação independente de eventos:** `BelongsToTenant` grava o tenant também em `performInsert`, não só no evento `creating`. Os testes que usam `Event::fake()` desligam os eventos do Eloquent e, sem isso, gravariam sem tenant.
3. **`TenantStamp` mais robusto:** com a multiempresa desligada usa o tenant da chave da organização e, se a chave não bate com nenhum (organização renomeada, banco restaurado), o tenant ativo mais antigo; resultado nulo não é guardado.

## Verificação
Suíte completa no **PostgreSQL 17 com o `DEFAULT` removido**: 0 falhas de `tenant_id` nulo. Havia 3 gravações que dependiam do `DEFAULT` (eventos de auditoria sob `Event::fake()` e o seeder da demonstração); corrigidas. As demais falhas dessa execução (36) são as mesmas sem a migração (diferenças de tipo e ordenação do PostgreSQL contra o SQLite, mais testes instáveis) e não fazem parte desta mudança.

## Ordem de entrega
Só entra em produção **depois** da ADR-0040 estar no ar: a API antiga ainda grava sem tenant durante a troca de imagem e quebraria com o `DEFAULT` já removido. A ADR-0040 já está em produção (verify-fks: 0 relações sem FK composta).
