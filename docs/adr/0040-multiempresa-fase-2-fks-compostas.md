# ADR-0040 — Multiempresa: chaves estrangeiras compostas e gravação explícita do tenant (Fase 2, parte 4a)

- **Status:** proposto (2026-12-12). Continua sem substituir a ADR-0019.
- **Relaciona:** ADR-0033, ADR-0035, `docs/multi-tenancy/ROADMAP_MULTI_TENANT.md` (seção 10, "Constraints de banco")

## Decisão
1. **FK composta** `(tenant_id, coluna) → (tenant_id, id)` em toda relação simples entre tabelas de tenant (102 relações, 23 índices únicos `(tenant_id, id)` nos pais), só no PostgreSQL (o SQLite não adiciona FK por `ALTER`). Impede que uma instância de A aponte para uma definição de B **mesmo que o código erre**; verificado: o banco recusa com `process_definition_version_catalog_id_tenant_fk`. A FK simples antiga fica, com a regra de exclusão que já tinha (CASCADE/SET NULL, intactas); a composta é NO ACTION. Reversível.
2. **Guarda estrutural:** `php artisan bpm:tenancy verify-fks` lista as relações sem FK composta (falha se houver; 0 com a migração, 102 sem) e roda no CI/PostgreSQL (`CompositeForeignKeysTest`).
3. **Gravação explícita do tenant:** `BelongsToTenant` e `TenantDB::stamp` passam a gravar `tenant_id` também com a chave desligada (tenant legado, buscado uma vez por requisição/job em `TenantStamp`), sem depender do `DEFAULT` do banco.

## Próximo passo (parte 4b, em entrega separada)
Remover o `DEFAULT` de `tenant_id`. Só depois desta entrega estar em produção: durante um deploy a API antiga ainda grava sem tenant e quebraria com o `DEFAULT` já removido. Os 11 inserts crus dos testes precisam informar o tenant.
