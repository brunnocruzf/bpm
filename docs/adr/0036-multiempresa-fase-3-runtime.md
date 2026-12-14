# ADR-0036 — Multiempresa: contexto em jobs, agendador, cache e Flowable (Fase 3, parte 1)

- **Status:** proposto (2026-12-12). Continua sem substituir a ADR-0019.
- **Relaciona:** ADR-0044 (escopos), `docs/multi-tenancy/ROADMAP_MULTI_TENANT.md` (seções 9, 12 e 13)

## Decisão (tudo inerte com a chave desligada)
1. **Filas e workers** (`TenancyQueue`, registrado no provider): o payload de todo job leva `bpm_tenant_id`; despachar sem contexto **falha**. O worker recusa job sem tenant ou de tenant não ativo, liga o contexto durante o job e restaura o anterior ao terminar (sucesso, falha ou exceção). Vale para os 9 jobs e qualquer outro, sem alterar cada um. Teste do worker (exigido pelo roadmap): três jobs seguidos de tenants diferentes no mesmo processo não herdam o contexto um do outro.
2. **Agendador** (`TenantSchedule`): os 17 comandos de tenant rodam **uma vez por tenant ativo**, com contexto; tenant suspenso não executa nada (timers e filas ficam parados); falha de um tenant não impede os demais. Ficam na instância: `bpm:backup-tick`, `bpm:openapi-check` e `bpm:audit-retention`.
3. **Flowable** (`FlowableRestClient`): `tenantId` em deploy, busca de implantação por nome, busca por `businessKey` (runtime e histórico), tarefas, `acquire` e listagem de jobs externos; sem contexto não sai chamada. Tarefa de outro tenant ou sem tenant é tratada como inexistente. Verificado contra o Flowable 7.2.0 real: o `tenantId` entra por query string, o mesmo `deploymentName` coexiste em dois tenants e a consulta por `businessKey` **colide** entre tenants sem o filtro; instância iniciada por `processDefinitionId` herda o tenant da definição.
4. **Cache** (`TenantCache::prefix()`): configurações, foto do usuário, prévia de OpenAPI, política de integração e bloqueio de login ganham o prefixo `t:<id>:`. Chaves da plataforma (JWKS, throttle do SuperAdmin, dublês) ficam sem prefixo; um teste de lint exige prefixo ou entrada na lista da plataforma.

## Ainda não feito (continua bloqueando ligar a chave — G4)
- **Dados já existentes no Flowable não têm `tenantId`** e a REST não permite reescrever o de um deployment. Com a chave ligada, as definições e instâncias atuais do tenant legado não apareceriam nos filtros. Decisão D6: redeploy das definições ativas com o tenant (a ensaiar com cópia real na Fase 5) ou tratar "sem tenant" como legado.
- Prefixo de blob `tenants/<uuid>/` e migração dos anexos, Entra/Graph com credencial e cursor por tenant, e-mail, canais do Reverb, relatórios/Carbone, AX e integrações por tenant, logs com `tenant_id`.
- FKs compostas, remoção do `DEFAULT` de `tenant_id`, `app_setting` → `tenant_setting`, RLS.
