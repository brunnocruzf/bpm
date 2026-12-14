# ADR-0037 — Multiempresa: dados existentes no Flowable (decisão D6)

- **Status:** proposto (2026-12-12), com a opção escolhida pelo responsável: **reimplantar as definições ativas com o tenant legado**.
- **Relaciona:** ADR-0036, `docs/multi-tenancy/ROADMAP_MULTI_TENANT.md` (seção 9, "Flowable")

## Problema
Tudo que já existe no engine foi criado sem `tenantId`, e a REST do Flowable não reescreve o tenant de um deployment ou de uma instância. Com a chave ligada, os filtros por tenant não encontrariam as definições e instâncias do tenant legado.

## Decisão
1. **Definições ativas** (versão publicada vigente de cada fluxo, `process_catalog.current_published_version_id`): `php artisan bpm:tenancy flowable-redeploy` cria um deployment **novo** (mesmo nome `{chave}:v{n}:{hash12}`, mesmo BPMN guardado em `bpmn_xml`) com o `tenantId` do tenant legado e aponta a versão para ele (`engine_deployment_id`, `engine_definition_id`). Sem `--apply` só mostra o plano (inclui quantas instâncias estão em andamento em cada definição); com `--apply` executa. É idempotente (reaproveita o deployment do tenant que já existe), grava `engine.tenant_redeployed` com os ids anteriores (para reverter) e **não apaga nada** no engine.
2. **Instâncias em andamento** continuam na definição antiga e **não têm como receber tenantId**. Elas e suas tarefas, sem `tenantId`, passam a pertencer ao tenant legado (`FlowableRestClient::ownedByTenant`): o tenant legado as enxerga, qualquer outro tenant as trata como inexistentes. Novas instâncias nascem na definição com tenant. Quando as antigas terminarem, o caso some.
3. O cliente ganhou `asTenant($id)` (tenant fixo, independente da chave) para operações administrativas como esta.

## Consequências e limites
- Rodar o redeploy com a chave desligada é seguro: novas instâncias iniciam por `processDefinitionId`, que o engine resolve igual com ou sem tenant.
- Versões antigas (aposentadas) não são reimplantadas: só atendem instâncias em andamento, que seguem sem tenant.
- Consultas do engine que o legado faz por filtro de tenant (buscas por nome ou `businessKey`) não enxergam o que ainda não foi reimplantado; por isso o redeploy é pré-requisito para ligar a chave, e deve ser ensaiado com cópia real na Fase 5.
