# ADR-0047 — Multiempresa lógica no lugar de uma instância por organização

- **Status:** **proposto — aguarda aprovação** (2026-12-14). Passa a "aceito" e substitui a ADR-0019 só quando as decisões marcadas "responder" forem respondidas por escrito pelo responsável do produto.
- **Substitui (quando aceita):** ADR-0019. **Consolida:** ADR-0032 a 0041, 0045 e 0046.
- **Relaciona:** ADR-0021 (backup), ADR-0022 (endereços), `docs/multi-tenancy/ROADMAP_MULTI_TENANT.md`

## Contexto
A ADR-0019 decidiu uma instância por organização (banco, engine, cofre e volumes próprios). Isso dá isolamento **físico**, o mais forte possível, e já atende o endereçamento por cliente. Ela mesma registrou três gatilhos para reavaliar: operar várias empresas na mesma tela, relatório operacional consolidado e mais de ~5 organizações. Este documento só se justifica se **ao menos um** gatilho passou a valer (D1).

## Decisão proposta
Banco compartilhado, **schema compartilhado com `tenant_id`**, mais **Row-Level Security** como segunda camada, mais **rota de banco dedicado** para o cliente que exigir isolamento físico (híbrido). O tenant é resolvido pelo **nome de host**, contra o cadastro `tenant_domain`. A chave `BPM_MULTI_TENANT_ENABLED` liga o modo; desligada (o estado inicial e o de rollback), o comportamento é o da ADR-0019. Ligar é um processo formal, não uma feature flag.

**Regressão de segurança aceita (precisa constar na decisão de negócio):** o isolamento lógico depende de software correto; o físico da ADR-0019 depende de infraestrutura. Em troca ganham-se custo por cliente, relatório consolidado e uma operação única. Mitigações já implementadas: escopo global nos models, `TenantDB`, RLS com guarda de boot, FKs compostas, unicidades por tenant, contexto em jobs, cache, armazenamento, cofre, canais e Flowable.

## Decisões D1 a D12
| # | Decisão | Estado | Padrão assumido / recomendação |
| --- | --- | --- | --- |
| D1 | Qual gatilho da ADR-0019 passou a valer | **responder** | Sem gatilho, não executar o roadmap. Hoje são 3 organizações (uma é demonstração). |
| D2 | Usuário em um ou vários tenants | assumido | **Um tenant por usuário.** Operadores da TMSA entram por break-glass, não por membership. |
| D3 | O que é da plataforma e o que é do cliente em `app_setting` | assumido | Só `backups` é da plataforma; as outras 15 chaves são do cliente (ADR-0048). |
| D4 | Entra do cliente ou da TMSA | assumido | **Entra do cliente** (um IdP por tenant). Sem configuração própria, o tenant não herda o da plataforma. |
| D5 | Cliente exige isolamento físico por contrato | **responder** | Se sim, a rota de banco dedicado vira obrigatória. |
| D6 | Flowable compartilhado ou por tenant | **decidido** | Compartilhado com `tenantId` para os dados atuais (ADR-0037); engine por tenant só para quem exigir. |
| D7 | Quem opera DNS e certificado, e o TTL | **responder** | Curinga `*.<base>` terminando no ingress; alarme de expiração. |
| D8 | RPO/RTO por tenant e restauração pontual | **responder** | Sem número comprometido. Quem exigir restauração pontual vai para banco dedicado. |
| D9 | A TMSA é operadora de dados (LGPD) de terceiros | **responder** | Define retenção, exclusão, exportação e residência em contrato. |
| D10 | AX: um por cliente ou o da TMSA com `DataAreaId` | **responder** | Configuração por tenant nos dois casos (ADR-0049). |
| D11 | Domínio próprio do cliente | **decidido** | Fora da v1. |
| D12 | Janela de manutenção compartilhada | **responder** | Migrações compatíveis em duas etapas reduzem o impacto. |

## Condições para esta ADR virar "aceita"
1. Respostas por escrito de D1, D5, D7, D8, D9, D10 e D12, com responsável e data.
2. Os tickets MT-15 a MT-18 concluídos: suíte de isolamento e CI em PostgreSQL, ativação em homologação, pentest sem achado alto e piloto de duas semanas sem incidente.
3. As stacks da ADR-0019 mantidas vivas como rollback até o fim da fase de produção.

## Consequências
- Enquanto esta ADR não for aceita, a ADR-0019 continua valendo e nada muda em produção: a multiempresa fica desligada e o boot recusa ligá-la.
- Uma migration passa a afetar todos os clientes de uma vez; a mitigação é entregar mudanças de esquema compatíveis em duas etapas (como foi feito com o `DEFAULT` de `tenant_id`) e negociar a janela (D12).
- Um incidente deixa de ser de um cliente: surge a categoria "vazamento entre clientes" nos runbooks (MT-17).
