# ADR-0035 — Multiempresa: escopos nos models e revisão do SQL cru (Fase 2, parte 3)

- **Status:** proposto (2026-12-12). Continua sem substituir a ADR-0019.
- **Relaciona:** ADR-0033, ADR-0034, `docs/multi-tenancy/ROADMAP_MULTI_TENANT.md` (seções 9, 10 e 12)

## Decisão
1. **`BelongsToTenant`** nos 70 models de tabela de tenant (os 4 de plataforma — `Tenant`, `TenantDomain`, `BackupJob`, `BackupCatalogEntry` — não usam). Escopo global `TenantScope`: com a multiempresa **desligada** não faz nada (um tenant só, comportamento de hoje, sem exigir contexto); **ligada**, toda consulta filtra por `tenant_id` do `TenantContext` e, sem contexto, **falha** (`LogicException`) em vez de devolver tudo. A criação grava o tenant do contexto e **recusa** outro tenant (a tentativa é sinal, não é corrigida em silêncio).
2. **`TenantDB::table()` / `TenantDB::stamp()`** para `DB::table` de tabela de tenant: mesmo comportamento (inerte desligada; filtra e carimba ligada). 27 pontos convertidos; 6 inserções (`ai_consent`, `ai_preferences`, `ai_usage_daily`, `app_setting`, `user_pinned_flows`, `sequence_counter`) passam por `stamp`.
3. **Revisão do SQL cru** (`DB::` fora do Eloquent): sobraram 8 usos de `DB::table` direto, todos justificados: tabelas da plataforma (`migrations`, `jobs`, `backup_job`, `audit_purge_guard`, `tenant`) e duas operações deliberadamente entre tenants (expurgo de auditoria por instância e estimativa de espaço do backup), mais o comando de reconciliação. `DB::raw` restantes são incrementos de coluna dentro de consultas Eloquent (já escopadas); `DB::select('select 1')` é o health check.
4. **Lint no CI** (`TenantScopeTest`): model de tabela de tenant sem o trait, qualquer `withoutGlobalScope` e `DB::table('<tabela de tenant>')` fora da lista revisada falham o teste.

## Ainda não feito (continua bloqueando ligar a chave — G4)
- **Workers, scheduler e jobs** reivindicam trabalho entre tenants (`EngineCommandProcessor`, `NotificationSender`, `ReportService`, `RunDirectorySync`, expurgos): ligados, falhariam por falta de contexto. O contexto por job vem na Fase 3 (tenant obrigatório no payload, limpeza entre jobs, teste do worker).
- FKs compostas `(tenant_id, id)` entre tabelas de tenant, remoção do `DEFAULT` de `tenant_id`, `app_setting` → `tenant_setting` e o RLS como segunda camada.

## Consequências
Desligada a chave nada muda (suíte completa verde). O escopo é a primeira camada; a autorização da aplicação continua valendo e o RLS será a rede de segurança para o SQL que escapar.
