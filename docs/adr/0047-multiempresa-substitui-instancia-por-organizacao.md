# ADR-0047 — Multiempresa lógica no lugar de uma instância por organização

- **Status:** **aceito** (2026-12-14), por decisão do responsável do produto de adotar o padrão assumido em D1, D5, D7, D8, D9, D10 e D12. Substitui a ADR-0019 **como arquitetura-alvo**; a ADR-0019 segue valendo como operação vigente até a ativação formal (ver "O que a aceitação não faz").
- **Substitui:** ADR-0019. **Consolida:** ADR-0032 a 0041, 0045, 0046, 0048, 0049 e 0050.
- **Relaciona:** ADR-0021 (backup), ADR-0022 (endereços), `docs/multi-tenancy/ROADMAP_MULTI_TENANT.md`, `docs/multi-tenancy/RUNBOOK_ATIVACAO.md`

## Contexto
A ADR-0019 decidiu uma instância por organização (banco, engine, cofre e volumes próprios). Isso dá isolamento **físico**, o mais forte possível, e já atende o endereçamento por cliente. Ela mesma registrou três gatilhos para reavaliar: operar várias empresas na mesma tela, relatório operacional consolidado e mais de ~5 organizações.

## Decisão
Banco compartilhado, **schema compartilhado com `tenant_id`**, mais **Row-Level Security** como segunda camada, mais **rota de banco dedicado** para o cliente que exigir isolamento físico (híbrido). O tenant é resolvido pelo **nome de host**, contra o cadastro `tenant_domain`. A chave `BPM_MULTI_TENANT_ENABLED` liga o modo; desligada (o estado inicial e o de rollback), o comportamento é o da ADR-0019. Ligar é um processo formal, não uma feature flag.

**Regressão de segurança aceita:** o isolamento lógico depende de software correto; o físico da ADR-0019 depende de infraestrutura. Em troca ganham-se custo por cliente, relatório consolidado e uma operação única. Mitigações implementadas: escopo global nos models, `TenantDB`, RLS com guarda de boot, FKs compostas, unicidades por tenant, contexto em jobs, cache, armazenamento, cofre, canais e Flowable, suporte por break-glass, exportação e exclusão com dupla aprovação, suíte de isolamento por rota e roteiro T1–T13.

## Decisões D1 a D12
Todas as marcadas "padrão assumido" foram adotadas pelo responsável do produto em 2026-12-14, **sem prazo, responsável ou número contratual adicionais**. Onde a decisão depende de contrato ou de infraestrutura de terceiros, o padrão registra o que o sistema garante e o que fica para o contrato.

| # | Decisão | Estado | Resposta adotada (padrão assumido) |
| --- | --- | --- | --- |
| D1 | Qual gatilho da ADR-0019 passou a valer | **adotado o padrão** | Nenhum gatilho está comprovado hoje (3 organizações, uma é demonstração). A multiempresa fica **implementada e desligada**; ativar em produção exige que um gatilho passe a valer e seja registrado por escrito no pedido de ativação. |
| D2 | Usuário em um ou vários tenants | assumido | **Um tenant por usuário.** Operadores da TMSA entram por break-glass, não por membership. |
| D3 | O que é da plataforma e o que é do cliente em `app_setting` | assumido | Só `backups` é da plataforma; as outras 15 chaves são do cliente (ADR-0048). |
| D4 | Entra do cliente ou da TMSA | assumido | **Entra do cliente** (um IdP por tenant). Sem configuração própria, o tenant não herda o da plataforma. |
| D5 | Cliente exige isolamento físico por contrato | **adotado o padrão** | **Não há exigência hoje.** A rota de banco dedicado (`tenant.strategy = dedicated`) fica pronta e documentada; passa a ser obrigatória para o primeiro cliente que a exigir em contrato. |
| D6 | Flowable compartilhado ou por tenant | decidido | Compartilhado com `tenantId` (ADR-0037); engine por tenant só para quem exigir. |
| D7 | Quem opera DNS e certificado, e o TTL | **adotado o padrão** | Curinga `*.<base>` terminando no ingress, operado pela infraestrutura da TMSA, **com alarme de expiração** do certificado; TTL curto (a combinar com a infraestrutura) nos registros de endereço novo. |
| D8 | RPO/RTO por tenant e restauração pontual | **adotado o padrão** | **Sem número comprometido.** Backup do ambiente (dump completo, ADR-0021) e restauração de **um** tenant por exportação/importação lógica. Quem exigir restauração pontual vai para banco dedicado. |
| D9 | A TMSA é operadora de dados (LGPD) de terceiros | **adotado o padrão** | **Sim, a TMSA atua como operadora** dos dados dos clientes. Retenção, exclusão, exportação e residência dos dados ficam definidas em contrato; o sistema entrega exportação (entrega/restauração) e exclusão definitiva com dupla aprovação. |
| D10 | AX: um por cliente ou o da TMSA com `DataAreaId` | **adotado o padrão** | **Configuração por tenant nos dois casos** (ADR-0049): allowlist de endereços e `DataAreaId` por tenant. |
| D11 | Domínio próprio do cliente | decidido | Fora da v1. |
| D12 | Janela de manutenção compartilhada | **adotado o padrão** | Migrações compatíveis em duas etapas; janela comum fora do horário comercial, com fila e agendador pausados e backup verificado, **a negociar** com os clientes quando houver mais de um em produção. |

## O que a aceitação não faz
A aceitação fixa a **arquitetura e as respostas de decisão**. Ela **não liga** a multiempresa e **não** desliga as stacks da ADR-0019. Continuam sendo condições, em ordem, para ativar em produção:
1. Ativação em homologação com dois tenants, pelo `RUNBOOK_ATIVACAO.md`, com o rollback medido (MT-16).
2. Pentest externo sem achado alto, teste de carga e ensaio da migração em cópia de produção (MT-17).
3. Piloto de duas semanas sem incidente de isolamento (MT-18).
4. Um gatilho da ADR-0019 registrado por escrito (D1).
5. As stacks da ADR-0019 mantidas vivas como rollback até o fim da fase de produção.

## Consequências
- A ADR-0019 deixa de ser a arquitetura-alvo, mas continua descrevendo a operação até a ativação. O boot continua recusando ligar a chave sem as guardas G2–G8 e o G4 real.
- Uma migration passa a afetar todos os clientes de uma vez; mitigação: mudanças de esquema compatíveis em duas etapas e a janela do D12.
- Um incidente deixa de ser de um cliente: existe a categoria "vazamento entre clientes" nos runbooks (`RUNBOOKS_OPERACAO.md` §6).
- D5, D8 e D9 passam a depender de contrato: o padrão adotado não promete RPO/RTO nem residência de dados.
