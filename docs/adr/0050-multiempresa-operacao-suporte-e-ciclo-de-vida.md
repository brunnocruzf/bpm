# ADR-0050 — Multiempresa: operação, suporte e ciclo de vida do tenant

- **Status:** **proposto** (2026-12-14); acompanha a ADR-0047 e só vale quando ela for aceita.
- **Relaciona:** ADR-0021 (backup), ADR-0045 (RLS), ADR-0046 (console), ADR-0047, ADR-0049; `docs/multi-tenancy/RUNBOOKS_OPERACAO.md`

## Contexto
Com banco compartilhado, a operação deixa de ser "uma instância por cliente": suporte, observabilidade, cotas, encerramento e
restauração passam a acontecer **dentro** de um ambiente que serve vários clientes. Cada decisão abaixo existe para que um erro de
operador ou um cliente barulhento não atravesse a fronteira de tenant.

## Decisões
1. **Suporte por break-glass.** O operador da plataforma não tem acesso padrão aos dados do cliente. O acesso é um pedido justificado,
   com duração máxima (`BPM_SUPPORT_MAX_MINUTES`), **aprovado por outro operador** (autoaprovação só com `BPM_SUPPORT_SELF_APPROVAL`,
   para homologação), revogável e auditado em cada uso (`tenant_support_access`, eventos `tenant.support_*`).
2. **Observabilidade sem identificar o cliente.** Log, métrica e trace levam `tenant_id` **pseudonimizado** (`TenantPseudonym`) junto do
   `X-Correlation-Id`; o health de prontidão só traz contagens e modo, **nunca** nomes de tenants ou domínios.
3. **Cotas por tenant** (`TenantQuota`): taxa da API, relatórios simultâneos e bytes de anexo por tenant, para conter vizinho ruidoso.
4. **Ciclo de vida em estados** (`provisioning → active ⇄ suspended → decommissioning → archived`); suspender nunca apaga histórico.
   **Arquivar exige uma exportação concluída e verificada.**
5. **Exportação lógica por tenant** (`TenantExporter`): ordem topológica das tabelas, blobs, manifesto com contagens e `sha256`.
   Dois perfis: **entrega** (para o cliente, sem segredos) e **restauração** (completo; segredos cifrados com a chave do tenant).
6. **Restauração de um tenant sem tocar nos outros** (`TenantImporter`): confere o pacote, importa na ordem das dependências
   dentro de transação; `--replace` limpa antes só as tabelas do tenant (preserva a auditoria).
7. **Exclusão definitiva é uma operação separada**: só tenant arquivado, com exportação verificada, **dupla aprovação** (quem pede não
   aprova), apaga dados e blobs do tenant e **mantém a trilha de auditoria**. O tenant original da instância é imune.
8. **Guarda G4 real.** `DataFoundation` lê o catálogo do banco (toda tabela de negócio com `tenant_id` NOT NULL e sem DEFAULT);
   a constante que valia `false` deixa de existir. Falha fechada: se o esquema não pôde ser lido, não liga.

## Consequências
- Operar passa a exigir dois operadores para os atos mais sensíveis (suporte e exclusão): custo de coordenação aceito.
- O pacote de **restauração** é segredo: guarda e transporte seguem o runbook.
- RPO/RTO por tenant **não** é prometido (D8); quem exigir restauração pontual vai para banco dedicado.
- A ativação continua sendo processo formal ([RUNBOOK_ATIVACAO.md](../multi-tenancy/RUNBOOK_ATIVACAO.md)).
