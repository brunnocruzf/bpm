# BPM TMSA — contexto de produto, negócio e processos

Referência viva para tarefas de produto, negócio, requisitos e BPM. Resume o que as fontes do repositório sustentam. **Não substitui a leitura das fontes**: toda afirmação aponta para o arquivo de origem, e a fonte original prevalece sobre este resumo.

**Marcação de confiança**

- **[C] Confirmado**: escrito numa fonte do projeto (documento, ADR, código, teste ou histórico do Git).
- **[I] Inferido**: conclusão tirada de fontes, sem afirmação explícita. Diz de onde veio.
- **[V] A validar**: premissa, lacuna ou divergência que depende de decisão humana.

"Decisão registrada" significa que há ADR ou regra escrita no repositório. Nenhuma fonte consultada registra quem aprovou cada ADR nem a data de aprovação pelas áreas de negócio.

---

## 1. Metadados e manutenção

| Item | Valor |
|---|---|
| Projeto | BPM TMSA [C] ([README.md](README.md)) |
| Data da análise | 2026-11-15 (atualizado em 2026-12-11) |
| Escopo examinado | Repositório `C:\projetos\bpmn`, branch `hmg`, commit `5dd7808`, última tag `v0.20.0` (2026-11-14). Documentação (`README.md`, `docs/`), referências locais em `.github/`, seeds de processos, catálogos do código, matriz de testes, histórico do Git e o roadmap do Traycer (fora do repositório). |
| Responsável/editor | Não identificado nas fontes consultadas. O autor dos commits é "Brunno da Cruz" (`git log`); isso não prova autoridade de decisão. |
| Repositório remoto | Azure DevOps `TMSADEV/Redmine/_git/bpmn` [C] ([SETUP_IMS.md](SETUP_IMS.md)). Branches `hmg` (trabalho), `prod` (principal), `hmg_ims` (IMS) [C] ([.github/agents/BPM.agent.md](.github/agents/BPM.agent.md) §Git; `git branch -a`). |

**Regra de atualização.** Atualize este arquivo só quando uma tarefa produzir mudança **confirmada** no conhecimento do projeto (decisão registrada, comportamento entregue, pendência resolvida). Cada mudança cita a fonte e a data e entra no histórico da seção 15. Não apague histórico útil: marque como substituído. Hipóteses e recomendações não entram como fato.

---

## 2. Resumo do produto e objetivo de negócio

**Problema e proposta de valor**

- [C] Substituir o módulo **Workflows do SoftExpert** no escopo definido pela TMSA, com um BPM corporativo em que o usuário de negócio monta fluxos **por etapas**, cada tarefa humana tem formulário, e o sistema gera e executa **BPMN 2.0** com auditoria, controle de acesso e integrações rastreáveis. Fonte: [plano §1](.github/copilot/references/BPMN_TMSA_Arquitetura_e_Plano.md) (arquivo local, ver seção 13), [README.md](README.md) §1.
- [C] Primeiro caso: **PO 159 — Item Reprovado no Recebimento**, para padronizar a devolução e a tratativa de itens não conformes. A especificação aponta que o processo atual **pode levar até seis meses**. Fonte: plano §1.
- [C] Não há meta quantitativa de redução de lead time: "não assumida". Fonte: plano §1; [docs/pendencias-validacao.md](docs/pendencias-validacao.md) item 13.

**Usuários e clientes**

- [C] Organizações atendidas: **TMSA** e **IMS**, cada uma numa instância isolada (banco, engine, storage, cofre). Fonte: [docs/adr/0019-uma-instancia-por-organizacao.md](docs/adr/0019-uma-instancia-por-organizacao.md), [SETUP_IMS.md](SETUP_IMS.md).
- [C] Áreas com processos no sistema: Qualidade/Recebimento, PPCPM, Comitê, GEF, Suprimentos, Fiscal, Expedição, Faturamento (PO 159); RH (FOR-784, FOR-023). Fonte: seção 5.

**Resultados esperados e métricas**

- [C] Indicadores a instrumentar desde o piloto estão listados no plano §15 (lead time, espera por etapa, volume, falhas AX, eficácia). São **intenção de instrumentação, não metas aprovadas**. Ver seção 11.
- [V] Não identificado nas fontes: linha de base do processo atual, metas, patrocinador e critério de sucesso do piloto.

---

## 3. Stakeholders, personas e responsabilidades

**Papéis do sistema** [C] — [.github/agents/BPM.agent.md](.github/agents/BPM.agent.md) §Papéis e permissões; [README.md](README.md) tabela do visitante.

| Papel (App Role Entra) | O que faz no sistema |
|---|---|
| `Bpm.Designer` | Cria e edita fluxos, etapas, formulários e rotas |
| `Bpm.Publisher` | Valida e publica versões |
| `Bpm.TaskWorker` | Executa tarefas das raias |
| `Bpm.Admin` | Configurações, grupos/Entra, integrações, reconciliação |
| `Bpm.ProcessAdmin` | Reatribuição, reprocessamento de e-mails e comandos |
| `Bpm.Reporter` | Relatórios operacionais |
| `Bpm.Auditor` | Consulta todas as solicitações, trilha de auditoria e exportação |
| `Bpm.SensitiveDataReader` | Recebe a permissão `data.sensitive` (campos sensíveis) |

- [C] Permissões: `settings.manage`, `processes.manage`, `audit.read`, `audit.export`, `reports.instance`, `reports.operational`, `reports.templates`, `data.sensitive`. Papéis efetivos = App Roles do token + mapeamentos explícitos de grupo; grupo sem mapeamento não concede nada. Fonte: BPM.agent.md.
- [V] O plano §6.1 lista também `Bpm.Initiator`, que aparece no código mas não na lista do BPM.agent.md. Confirmar se é papel vigente.
- [C] Raias do PO 159 são **grupos** (CQ/Recebimento, PPCPM, Comitê, GEF, Fornecedor, SUP, Fiscal, Qualidade, Expedição, Faturamento), associados aos grupos do Entra por ambiente. Fonte: [docs/po159/modelo-po159.md](docs/po159/modelo-po159.md) §Raias.
- [C] **Fornecedor** não tem login no MVP: o grupo `FORNECEDOR` é formado por usuários internos que respondem em nome do fornecedor. Fonte: modelo-po159 §Fornecedor como usuário.

**Pontos de decisão conhecidos (sem dono identificado)** [V]

- Oficina de validação do PO 159 com os "donos das raias" ([pendências](docs/pendencias-validacao.md) §Negócio).
- RH para FOR-784 (contingências de aprovação, grade de ocorrências) — pendências item 34.
- DPO/jurídico para LGPD e retenção — item 17.
- Time da API do AX para contratos e escritas — itens 19–21 e 33.
- Segurança/infra para Entra, e-mail, Azure, produção — itens 14, 22, 24–27.
- Aceite formal por donos funcionais de cada raia e por segurança/infra — plano §13 Critérios de aceite.

Não identificado nas fontes: nomes de donos de processo, patrocinador ou comitê de produto.

---

## 4. Escopo funcional

### 4.1 Capacidades atuais (entregues) [C]

Fonte principal: [README.md](README.md) §Arquitetura e §Mapa do código; [docs/adr/](docs/adr/); roadmap do Traycer (estado "publicado").

- **Modelagem**: fluxo → versão → etapas → formulários; `POST /flows` cria fluxo, versão 1 rascunho, "Etapa 1" e formulário vazio numa transação; BPMN gerado a partir das etapas; subset BPMN validado; import/export ([ADR-0009](docs/adr/0009-modelo-de-definicao-e-subset-bpmn.md)).
- **Formulários Form.io** no navegador, sem Form.io Server; schema sanitizado e submissão validada no servidor ([ADR-0003](docs/adr/0003-formularios-formio-client-side.md)).
- **Condições de gateway** por DSL em lista branca, sem JUEL/SpEL/JS (README §Regras).
- **Publicação**: versões publicadas imutáveis; alterar cria nova versão.
- **Edição exclusiva do rascunho, histórico e desfazer** ([ADR-0024](docs/adr/0024-edicao-exclusiva-historico-e-desfazer-do-rascunho.md)); **testar rascunho** em cópia isolada ([ADR-0025](docs/adr/0025-testar-rascunho.md)).
- **Atribuição dinâmica** de etapas ("Quem executa?") ([ADR-0020](docs/adr/0020-atribuicao-dinamica-de-etapas.md)).
- **Execução**: catálogo, abertura, caixa de tarefas, instância, acompanhar, respostas, monitor; numeração sequencial por ano.
- **Auditoria** append-only tipada ([ADR-0010](docs/adr/0010-auditoria-funcional.md)); **relatórios** PDF/CSV/XLSX e Carbone opcional ([ADR-0011](docs/adr/0011-relatorios-e-carbone.md)).
- **Notificações**: e-mail por etapa com outbox ([ADR-0012](docs/adr/0012-email-e-notificacoes.md)), central (sino) e Teams opcional ([ADR-0027](docs/adr/0027-central-de-notificacoes-e-teams.md)), tempo real por WebSocket ([ADR-0028](docs/adr/0028-notificacoes-em-tempo-real.md)).
- **Identidade**: Entra ID, contas locais, visitante em instância de demonstração separada, SuperAdmin de emergência ([ADR-0004](docs/adr/0004-identidade-entra-id.md), [0015](docs/adr/0015-metodos-de-login.md), [0017](docs/adr/0017-contas-locais-administradas.md), [0022](docs/adr/0022-ambiente-de-demonstracao-e-enderecos-de-acesso.md)).
- **Integrações**: catálogo REST com importação de Swagger ([ADR-0016](docs/adr/0016-catalogo-de-integracoes-rest.md)); AX como conector opcional ([ADR-0026](docs/adr/0026-onda-3-pacotes-comparacao-e-cenarios.md) M17); guias em [docs/integracoes/](docs/integracoes/README.md).
- **Anexos** em S3 local ou Azure Blob ([ADR-0007](docs/adr/0007-storage-de-anexos.md), [0018](docs/adr/0018-armazenamento-de-anexos-azure-blob.md)); **backup e recuperação** ([ADR-0021](docs/adr/0021-backup-e-recuperacao.md)).
- **Roadmap "Parte 3" publicado** (ondas 1 a 5, versões 0.16.0 a 0.20.0): rascunho de abertura, filtros salvos, antivírus obrigatório, segregação autor/publicador, cancelar solicitação, lembretes, prazo com ação e em horas, calendário útil e escalonamento, comparar versões, cenários de teste, pacotes de formulário e de processo, devolver à etapa anterior, busca global, passar tarefa, relatórios agendados, comentários, componentes de uso geral, campos calculados, ações em lote, idempotência por conexão, aprovação por várias pessoas, subprocesso reutilizável, regras de decisão editáveis, migração de solicitações entre versões. Fonte: roadmap do Traycer (`artifacts/roadmap-produto/itens.js`, fora do repositório); confirmado por commits `0edf0e9`, `5c2ab20`, `546efa8`, `05c6abe`, `1a1dadc` e migrations `*_m11`, `*_m16`, `*_m18`, `*_n09`, `*_n11` a `*_n14`.

### 4.2 Em andamento ou planejado (não entregue) [C]

Fonte: roadmap do Traycer.

**Decisão de escopo do N16 (2026-12-11) [C].** Por decisão do usuário registrada no roadmap `roadmap-ia`, a fase 3 (B18–B23 e F08–F10), incluindo entrada de material, fica fora deste fechamento. A ADR-0032 permanece proposta, junto com os tickets e o protótipo para eventual retomada. Permanecem em trilhas separadas as melhorias adiadas do editor e a validação de carga. Para uso de credenciais reais continuam valendo as pendências 17 e 28 e a [ADR-0030](docs/adr/0030-agente-bpmn-ia.md).

| ID | Item | Estado |
|---|---|---|
| M01 | Caminho de erro na etapa de integração | pendente |
| M15 | Preferências de notificação e resumo diário | pendente |
| N04 | Painel de desempenho do processo | parcial |
| N05 | Ausência e substituto | pendente |
| N10 | Portal do participante externo | bloqueado |
| N16 | Agente de BPMN (IA): fechamento das fases 0 a 2 | API B01–B17 versionada em `5cd4754` em 2026-12-11 [C]. SPA F01–F07 e aceite integrado em acompanhamento na [matriz](docs/po159/matriz-requisitos-testes.md#agente-de-bpmn-n16--fechamento-das-fases-0-a-2). |
| N30 | Tour guiado no primeiro acesso e no bloco Ajuda (exemplo Homologação de fornecedor; Fase 1: motor e Partes 0, 2 e 3; Fase 2: Parte 1) | andamento (tickets com Dev Back-end e Dev Front-end em 2026-11-30; D1 a D6 adotadas pelas recomendações) |
| N07 | API pública e webhooks | Back-end e contrato público implementados em 16/12/2026. Interface em trilha própria. [Guia](docs/integracoes/api-publica-e-webhooks.md) |
| M20, M21, M23, M25, N15 | Papéis por fluxo, 2º fator local, retenção/LGPD, menu conforme permissão, SSO genérico | "nc" (sem onda) |

[V] M25 aparece como "nc" no roadmap, mas o commit `c0f460b` cita M25 entre os itens entregues no front. Confirmar o estado.

### 4.3 Fora de escopo conhecido [C]

- Contratos AX reais, autenticação de fornecedor externo, registro no tenant Entra, e-mail corporativo, parecer da licença Carbone, SLAs/calendário e prazos de retenção: "limites desta entrega" ([README.md](README.md) §Limites).
- Compose em servidor único não é arquitetura de produção (sem HA) (README §Limites).
- Plano §14: multi-tenancy, portal externo completo, analytics avançado, marketplace de conectores, app móvel offline e HA automática ficam fora do MVP. [V] "Migração de instância em voo" também constava como fora do MVP, mas N14 foi publicado (ver seção 12, divergência D1).

---

## 5. Processos de negócio

Todos os processos abaixo foram **reconstruídos a partir dos seeds e documentos do repositório**. Nenhum BPMN oficial aprovado pelas áreas foi encontrado. Os arquivos `.bpmn` em [apps/web/src/components/diagram/fixtures/](apps/web/src/components/diagram/fixtures/) são **fixtures de teste do diagrama**, gerados pelo sistema, e não diagramas oficiais.

### 5.1 PO 159 — Item Reprovado no Recebimento

| Campo | Conteúdo |
|---|---|
| Fontes | [docs/po159/modelo-po159.md](docs/po159/modelo-po159.md) (versão de trabalho para oficina); plano §2.1 e §8; seed `apps/api/database/seeders/Blueprints/Po159.php` (chave `item_reprovado_recebimento`, prefixo `IRR`, categoria Qualidade) [C] |
| Origem | Especificação funcional de 08/07/2026 e diagrama `document.send.php.pdf`, **não encontrados no repositório**; o plano informa que o PDF está em baixa resolução [C/V] |
| Objetivo | Padronizar devolução e tratativa de itens não conformes no recebimento [C] |
| Evento inicial | CQ/Recebimento abre a atividade 01 (botão Iniciar) [C] |
| Raias | CQ/Recebimento, PPCPM, Comitê, GEF, Fornecedor (interno), SUP, Fiscal, Qualidade, Expedição, Faturamento [C] |
| Entradas | Nº CAN, TPR (→ Cliente via AX), código do item (→ descrição via AX), NF, OC (→ fornecedor via AX) [C] |
| Saídas / fins | `concluido` (duas trilhas sincronizadas), `nao_procedente`; catálogo de resultados inclui ainda `cancelado`, `encerrado_sem_acao`, `encerramento_administrativo` [C] |
| Sistemas | BPM, Flowable, AX (somente MOCK hoje), e-mail [C] |
| Controles | Validação no servidor; RACF numerado `RACF-000001/26` estável entre revisões; histórico preservado em revisões; "Concluir etapa" bloqueado até todas as ações do plano concluídas [C] |
| Métricas | SLAs (`slaDays`) do seed são **provisórios** [C] |
| Testes | `Po159EndToEndTest` contra Flowable 7.2 real cobre o caminho principal; demais ramos 33–47 e loop 30.3 só parcialmente ([matriz](docs/po159/matriz-requisitos-testes.md)) [C] |

**Etapas (resumo)** [C], de modelo-po159 §Mapeamento:

1. **01** abertura (CQ) → **05–08** análise prévia (PPCPM): tipo 01/03/09, urgente?
2. **Urgente** → **09** avaliação do Comitê → **11**; não urgente → **11** gerar RACF (GEF).
3. **24/29** Fornecedor: procede? Não → **26** GEF concorda com a NP? Concorda → fim "não procedente"; discorda → **10** Comitê ou volta a **11**.
4. **Procede** → paralelo:
   - **Trilha A** (causa raiz): **30** análise e plano → **31/32** validação GEF (não → revisa RACF e volta a 30) → **30.1** execução ação a ação → **30.2** eficácia → **30.3** monitoramento (até 6 ciclos, timer de 30 dias).
   - **Trilha B** (material): **33** garantia ou devolução → roteamento por quem envia e tipo → **37/38** SENF, **39** OCDev Fiscal, **45/46/47** OCDev SUP e NF espelho, **40** separação com integração AX, **41–43** frete CIF/FOB, **44** faturamento.
5. Sincronização das trilhas → fim "Concluído".

**Premissas marcadas [VALIDAR]** [V] (modelo-po159; [pendências](docs/pendencias-validacao.md) itens 1–13): natureza da atividade 09 (aprovação, parecer ou registro); entrada e retorno da 10; 24 × 29 como a mesma tarefa; posição da pergunta preventiva (30 × 30.1); regra de encerramento da 30.3; SENF (37/38) fecha o ramo ou o processo; FOB bloqueia ou só avisa; textos das notificações; SLAs, feriados e calendário; duplicidade de CAN/TPR/NF/OC; máscara do número e virada de ano.

### 5.2 FOR-784 — Ocorrência de Ponto

| Campo | Conteúdo |
|---|---|
| Fontes | Seed `apps/api/database/seeders/Blueprints/For784.php` (prefixo `OCP`, categoria RH); migration `2026_11_04_000100`; [pendências](docs/pendencias-validacao.md) item 34 [C] |
| Raias | `PONTO_SOLICITANTE`, `PONTO_GESTOR`, `RH`, `PONTO_INTEGRACAO` [C] |
| Etapas | Registrar marcações → "O solicitante é gestor?" (o servidor compara com o gestor imediato) → aprovação do gestor com prazo de 2 dias (timer) → aprovação do RH → integração com o sistema de ponto (service task) → "Verificar Erro de Integração" se `statusIntegracao` ≠ `sucesso`; correção volta ao solicitante (reenviar ou cancelar) [C] |
| Fins | Concluído, Reprovado, Cancelado [C] |
| Regras | Aprovador resolvido por atribuição dinâmica: gestor substituto ou imediato ([ADR-0020](docs/adr/0020-atribuicao-dinamica-de-etapas.md)); matrícula com prefixo de empresa (01 TMSA, 02 IMS) [C] |
| Pendências [V] | Contingências `PONTO_GESTOR`/`PONTO_SOLICITANTE` com o RH; reprovação automática no prazo; um par entrada/saída por linha basta?; colaborador e gestor digitados até haver API do RH; contrato do sistema de ponto (`map:integracaoPonto` inativo); cancelamento automático do SoftExpert não modelado (item 34) |
| Risco operacional | Alterar o sanitizador de formulários publica nova versão do FOR-784 onde roda `db:seed` [I] (memória do agente, não documentado no repositório) |

### 5.3 FOR-023 — Banco de Horas

| Campo | Conteúdo |
|---|---|
| Fontes | Seed `apps/api/database/seeders/Blueprints/For023.php` (prefixo `BCH`, categoria RH); commit `4a23e79` "instalar fluxo FOR-023 Banco de Horas" [C] |
| Raias | `BH_SOLICITANTE`, `BH_GESTOR`, `RH` [C] |
| Etapas | Registrar horas (um colaborador por linha) → aprovação do gestor com prazo de 2 dias → aprovação do RH → "Registrar no Senior" (tarefa humana) → registrado?; correção volta ao solicitante [C] |
| Fins | Concluído, Reprovado, Cancelado, Fim do prazo [C] |
| Lacunas [V] | Nenhuma especificação de negócio ou pendência documentada foi encontrada para o FOR-023. O registro no Senior é manual; não há integração. |

### 5.4 Fluxos de demonstração

Seed `apps/api/database/seeders/Blueprints/DemoFlows.php` [C]: **Homologação de fornecedor** (`HF`, Compras: solicitar → avaliar documentação → aprovado?) e **Aprovação de frete especial** (`AFE`, Operações: registrar solicitação → fim). [I] São exemplos para demonstração; não há evidência de que representem processos reais.

### 5.5 Processo de publicação do produto (operação interna)

[C] Trabalho na `hmg`; commits `feat:`/`fix:`; tag `vX.Y.Z` criada pelo agente de publicação; tag nunca é movida ([ADR-0023](docs/adr/0023-versionamento-semantico.md); BPM.agent.md §Git). Procedimento de deploy e ambientes: [README.md](README.md), [SETUP_IMS.md](SETUP_IMS.md), [docs/runbook.md](docs/runbook.md).

---

## 6. Regras de negócio e políticas

| ID / nome | Regra | Condições e exceções | Fonte | Status |
|---|---|---|---|---|
| RN-01 Criação de fluxo | Novo fluxo nasce com versão 1 rascunho, Etapa 1 e formulário vazio; falha reverte tudo | Gateway, timer e integração não têm formulário | ADR-0009; plano §4.3; `FlowAuthoringTest` | [C] |
| RN-02 Imutabilidade | Versão publicada não muda; alterar = nova versão; instância fica na versão em que começou | Migração entre versões existe desde N14 | README §Regras; plano §4.4; roadmap N14 | [C] / [V] ver D1 |
| RN-03 Segregação | Publicação por usuário distinto do autor | Configurável (`BPM_REQUIRE_DISTINCT_PUBLISHER`); entregue em M24 | pendências 18; roadmap M24 | [C] entregue / [V] política de uso |
| RN-04 Numeração | Número sequencial por ano por tipo, alocado em transação, sem `MAX+1`; RACF e instância têm sequências distintas | Máscara final e virada de ano a aprovar | plano §5; matriz §5 | [C] / [V] máscara |
| RN-05 Urgência PO 159 | Urgente = Sim exige data-prazo e justificativa e passa pelo Comitê (09) | — | modelo-po159 05–09 | [C] modelado / [V] natureza da 09 |
| RN-06 Liberação condicional | Decisão "Liberado condicional" exige responsável | — | modelo-po159 11 | [C] |
| RN-07 Não procedência | Fornecedor "Não" exige justificativa; GEF concorda → encerra; discorda → Comitê ou revisão do RACF | Retorno da 10 a validar | modelo-po159 24–26, 10 | [C] modelado / [V] |
| RN-08 Plano de ação | Cada ação concluída individualmente com evidência; conclusão da etapa bloqueada no servidor até todas concluídas | Pergunta preventiva: posição a validar | modelo-po159 30.1 | [C] / [V] |
| RN-09 Monitoramento 30.3 | Encerra quando conforme ou após 6 ciclos; intervalo de 30 dias | SLA e encerramento manual a validar | modelo-po159 30.3; pendências 6 | [V] |
| RN-10 Roteamento de garantia | Devolução → 45; Garantia+Fornecedor → 39; Garantia+TMSA+tipo 01 → 38; demais → 37 | — | modelo-po159 33 | [C] modelado |
| RN-11 FOB | FOB aguarda a data de coleta (timer) antes do faturamento | Bloquear ou só avisar a validar | modelo-po159 41; pendências 8 | [V] |
| RN-12 SENF | SENF por tipo **não** é executada automaticamente | — | modelo-po159 05; plano §2.1 | [C] |
| RN-13 Fornecedor | Sem login externo no MVP; grupo `FORNECEDOR` com usuários internos | Decisão de autenticação externa pendente; N10 bloqueado | modelo-po159; pendências 15 | [C] / [V] |
| RN-14 Aprovação de ponto | Aprova só o gestor substituto ou imediato; prazo de 2 dias | Contingências a validar com RH | pendências 34; ADR-0020 | [C] / [V] |
| RN-15 Autorização | Negar por padrão, no servidor; o frontend não é fonte de verdade | — | README §Regras | [C] |
| RN-16 AX | Não inventar contratos; escritas bloqueadas até aprovação, idempotentes, sem repetição em resultado incerto | Hoje só MOCK | README §Regras; ADR-0006, 0016 | [C] |
| RN-17 Dados pessoais | Sem PII/tokens em logs; segredos só escrita; template de notificação fechado e sem PII | — | README §Regras; ADR-0012, 0014 | [C] |
| RN-18 Demonstração | Modo visitante proibido em produção e em base com dados reais; demo em instância separada | — | ADR-0022 | [C] |

---

## 7. Requisitos e critérios de aceite

- **Matriz requisito → teste** (fonte de rastreabilidade): [docs/po159/matriz-requisitos-testes.md](docs/po159/matriz-requisitos-testes.md). Os IDs são as **seções da especificação/plano** (ex.: "§4.3", "§13") e das customizações (`BPMN_TMSA_customs_1.md` §2–§11). Legenda: ✅ automatizado, 🟡 parcial/manual, ⏳ pendente. [C]
- **Pendentes ou parciais na matriz** [C]: demais ramos 33–47 (🟡), loop 30.3 (🟡), virada de ano/anexo infectado/logs sem PII (⏳), contratos AX reais (⏳), autenticação do fornecedor (⏳), Carbone integrado e e-mail no Compose (🟡 manual), **E2E de navegador sem suíte automatizada no repositório** (🟡).
- **Critérios de aceite do produto**: plano §13 (criação guiada, Form.io versionado, publicação versionada, validação e autorização no servidor, decisões auditadas, PO 159 testado em todas as rotas **aprovadas pelo dono do processo**, runbook e backup testados, **aceite formal por donos funcionais e segurança/infra**). [C]
- **Requisitos das ondas do roadmap**: cada item tem especificação em `artifacts/roadmap-produto/<id>-<nome>/` no Traycer (fora do repositório). [C] Os itens do roadmap **não estão na matriz** do repositório. [I] (a matriz termina em Backup e recuperação)
- **Requisitos não funcionais**: ver seção 10.
- [V] Não há histórias de usuário formais nem backlog exportado no repositório.

---

## 8. Arquitetura e sistemas

[C] Fonte: [README.md](README.md) §Arquitetura, §Estrutura, §Mapa do código; [ADR-0001](docs/adr/0001-engine-flowable-rest-e-laravel.md), [0002](docs/adr/0002-stack-e-versoes.md), [0005](docs/adr/0005-consistencia-outbox-reconciliacao.md).

```text
Navegador → Nginx → web (Vue 3 SPA) / api (Laravel 13)
api + queue-worker + scheduler → flowable-rest 7.2.0 (rede interna) · PostgreSQL (bpm_app | flowable)
                               → storage (RustFS/S3 ou Azure Blob) · e-mail · Entra ID/Graph (leitura) · API do AX (MOCK)
```

| Componente | Papel | Referência |
|---|---|---|
| `apps/web` | SPA Vue 3 + TS + PrimeVue 4 + Form.io + bpmn-js + MSAL | [apps/web/README.md](apps/web/README.md) |
| `apps/api` | Única API pública; domínio, autorização, outbox, auditoria, integrações | [apps/api/openapi.yaml](apps/api/openapi.yaml) |
| `apps/flowable` | Engine BPMN, sem lógica TMSA, só rede interna | [apps/flowable/README.md](apps/flowable/README.md) |
| `deploy/docker` | Compose, Nginx, scripts por organização e recuperação | [docs/runbook.md](docs/runbook.md) |

- [C] Consistência: submissão + auditoria + comando no `engine_command_outbox` na mesma transação; o worker envia ao Flowable e reconcilia antes de repetir. Sem transação distribuída; nunca DML nas tabelas do Flowable.
- [C] Projeção das tarefas (`task_projection`) mantida pelo `ProjectionSync`; e-mail e notificações por outbox próprio.
- [C] Integrações: Entra ID (login) e Graph (sincronização somente leitura, app separado) ([ADR-0013](docs/adr/0013-entra-login-e-sincronizacao.md)); catálogo REST com anti-SSRF; AX por `AxGateway` com transporte por operação, hoje só MOCK; sistema de ponto (FOR-784) por mapeamento inativo.
- [C] Ambientes: local (Compose), homologação TMSA e IMS, demonstração isolada. Endereços e procedimento em [docs/acesso/README.md](docs/acesso/README.md), [SETUP_IMS.md](SETUP_IMS.md) e [ADR-0022](docs/adr/0022-ambiente-de-demonstracao-e-enderecos-de-acesso.md).
- [V] Alvo de produção (Kubernetes/OpenShift/plataforma corporativa, banco HA, secrets manager, observabilidade) não definido (pendências 22).

---

## 9. Dados e terminologia

**Entidades principais** [C] — [.github/agents/BPM.agent.md](.github/agents/BPM.agent.md) §Modelo de dados; plano §5.

`process_catalog` (fluxo) → `process_definition_version` (versão) → `process_stage_version` (etapa) + `process_transition_version` (rota) → `form_schema_version` (formulário, 1:1 com etapa humana) → `form_submission`. Execução: `task_projection`, `engine_command_outbox`, `supplier_action` (ações do plano RACF), `attachment`, `sequence_counter`. Integração: `integration_connection`, `integration_endpoint`, `integration_binding`, `integration_execution`. Governança: `audit_event`, `app_setting` (+ revisões), `notification_outbox`, `report_job`. Identidade: `users` (`auth_source`, `user_category` = `supplier|customer|internal`), `bpm_groups`, `bpm_group_membership`, `directory_role_mapping`.

**Glossário do domínio** [C] (plano §2.1 Glossário, salvo indicação)

| Termo | Significado |
|---|---|
| CAN | Certificado de análise |
| TPR | Campo da abertura do PO 159 que resolve o Cliente no AX. **Expansão da sigla não identificada** [V] |
| RACF | Relatório de ação corretiva de fornecedor |
| NC / NP | Não conformidade / não procedente |
| SENF | Solicitação de emissão de nota fiscal |
| OC / OCDev | Ordem de compra / ordem de compra de devolução |
| NF espelho | NF emitida na base de apoio do AX |
| MP / OP | Matéria-prima / ordem de produção |
| CIF / FOB | Responsabilidade do frete (CIF-TMSA, FOB-Fornecedor) |
| Tipos 01, 03, 09 | 01 = MP/componente comprado (→ SUP); 03 e 09 = industrializado/manufaturado com OP (→ PPCPM) |
| PPCPM, GEF, SUP, CQ | Áreas/raias do PO 159. **Expansão de PPCPM e GEF não identificada** [V]; SUP = Suprimentos; CQ = Controle de Qualidade/Recebimento [I] |
| IRR, OCP, BCH, HF, AFE | Prefixos de numeração dos fluxos (seeds) |
| AX | Microsoft Dynamics AX 2012 R3 (ERP) |
| Senior | Sistema de RH onde o banco de horas é registrado manualmente (FOR-023) [I] |

**Termos do produto** [C]: *Fluxo* (definição no catálogo), *Versão* (rascunho, teste, publicada), *Etapa* (tarefa humana, decisão, integração, timer, fim), *Raia* (grupo responsável), *Solicitação* (instância de processo em execução), *Consulta AX* / `api:<id>` (lookup em formulário), *Mapeamento/vínculo* (operação do BPM ligada a endpoint), *Pacote* (formulário ou processo exportável).

**Ambiguidades de nomenclatura** [V]

- **"Instância"** tem três sentidos: execução de um processo (solicitação), implantação por organização (ADR-0019) e instância de demonstração (ADR-0022).
- **Fluxo × processo × definição**: usados como sinônimos em README, plano e código.
- **"Fornecedor"**: raia e grupo `FORNECEDOR` formados por usuários **internos**, diferente de `user_category = supplier`.
- **24 × 29**: duas atividades da especificação modeladas como uma tarefa.

---

## 10. Restrições e requisitos não funcionais

Somente o que está documentado [C]:

- **Segurança**: Laravel única API pública; Flowable em rede interna; autorização no servidor com negar por padrão; JWT Entra validado (assinatura, issuer, audience, tenant, `alg`); anti-SSRF nas integrações e no e-mail; Form.io sem JS do designer; segredos só escrita em cofre criptografado (README §Regras; ADR-0004, 0014, 0016).
- **Privacidade**: sem PII/tokens em logs (`Masker`); campos sensíveis por `data.sensitive`; notificação sem PII. Retenção legal e LGPD **pendentes** com DPO/jurídico (pendências 17, 28; roadmap M23 sem onda).
- **Auditoria**: append-only (modelo + trigger), catálogo tipado, ator humano ou de sistema, correlation ID, retenção com arquivo (ADR-0010).
- **Disponibilidade e continuidade**: backup e recuperação com ensaio documentado ([docs/backup/processo-de-implementacao.md](docs/backup/processo-de-implementacao.md)); HA fora do Compose; produção sem alvo definido.
- **Anexos**: tipo/MIME/permissão validados; antivírus obrigatório entregue (M22); tamanho, retenção e classificação pendentes (pendências 16).
- **Erros**: RFC 7807 com correlation ID; `401` nunca redireciona.
- **Licenças**: verificar antes de adicionar dependência; PrimeVue fixado em 4.x MIT; Carbone liberado **sem** parecer jurídico (risco assumido) ([ADR-0008](docs/adr/0008-licencas-de-dependencias.md), [0011](docs/adr/0011-relatorios-e-carbone.md)).
- **Acessibilidade**: contraste WCAG AA verificado na identidade visual (matriz §5). Outros requisitos de acessibilidade: não identificados.
- **Desempenho**: não identificado nas fontes consultadas.

---

## 11. Métricas e controles de processo

**Existentes no produto** [C]

- Prazos por etapa (`slaDays`, provisórios no PO 159), prazo em horas e meta do processo (M14), calendário útil e escalonamento (N03), lembretes (N02).
- Relatórios operacionais em PDF/CSV/XLSX (ADR-0011) e relatórios agendados (M16).
- Painel de desempenho do processo (N04): **parcial**.
- Controles: auditoria, outbox com reconciliação, execuções de integração registradas, travas do sync de diretório (30%).

**Candidatas (plano §15, não aprovadas como metas)** [C como intenção / V como meta]

| Indicador | Fórmula sugerida | Observação |
|---|---|---|
| Lead time total | fim − abertura (média, mediana, percentis) | Definição de pausas a aprovar |
| Espera e trabalho por etapa/raia | tempo na fila × tempo em execução | — |
| Idade e % de tarefas vencidas | tarefas abertas além do prazo / abertas | Depende de SLAs aprovados |
| Volume, conclusão, cancelamento, retornos | contagens por motivo | — |
| Chamadas AX/ERP | tempo, falhas, reprocessamentos | AX real ainda não ligado |
| Eficácia e recorrência | eficácia do plano 30.2; recorrência por fornecedor/item | Respeitar direitos de acesso |

[C] O plano veda ranking de pessoas sem governança e aprovação de RH/privacidade. Periodicidade de medição: não identificada.

---

## 12. Riscos, dependências, decisões e pendências

**Divergências entre fontes** [V]

| ID | Divergência | Fonte mais recente | Próximo passo |
|---|---|---|---|
| D1 | Pendências 23 e plano §4.4/§14 dizem que migração de instâncias entre versões está **fora do MVP**; roadmap N14 está **publicado** (v0.20.0), com migration `*_n14` e telas de migração | Roadmap e código (2026-11-14) | Atualizar `docs/pendencias-validacao.md` e confirmar política de uso |
| D2 | Pendências 18 trata segregação autor/publicador como pergunta aberta; M24 está publicado | Roadmap (v0.16.0) | Registrar decisão da política (ligado ou não por ambiente) |
| D3 | Matriz e pendências 16 tratam antivírus (ClamAV) como pendente; M22 "antivírus obrigatório" está publicado | Roadmap (v0.16.0) | Atualizar a matriz com a evidência de teste |
| D4 | modelo-po159 lista 5 resultados de encerramento; `App\Flow\StageCatalog` tem 6 (inclui `reprovado`) | Código | Atualizar o modelo (o `reprovado` é usado por FOR-784/FOR-023 [I]) |
| D5 | M25 "nc" no roadmap × commit `c0f460b` cita M25 | — | Confirmar estado do item |
| D6 | `Bpm.Initiator` no plano e no código × ausente da lista de papéis do BPM.agent.md | — | Confirmar papel vigente |

**Riscos** [C salvo indicação] — plano §14; pendências; README §Limites.

| Risco | Evidência | Impacto provável | Próximo passo recomendado |
|---|---|---|---|
| Regras do PO 159 sem validação | 13 itens [VALIDAR]; oficina não registrada | Retrabalho de modelagem e de testes | Oficina com donos das raias e BPMN legível |
| Fonte da especificação fora do Git | Plano em `.github/copilot/references/` ignorado pelo `.gitignore`; PDF e especificação de 08/07/2026 ausentes | Perda de rastreabilidade para outros colaboradores | Decidir onde guardar as fontes de negócio |
| AX sem contrato real | ADR-0006; pendências 19–21, 33 | PO 159 não roda ponta a ponta em produção | Obter contratos, usuário de serviço e ambiente de homologação |
| Fornecedor externo sem autenticação | pendências 15; N10 bloqueado | Operação depende de usuários internos | Decisão de segurança (External ID/B2B ou token de uso único) |
| LGPD e retenção indefinidas | pendências 17, 28 | Risco de conformidade | DPO/jurídico |
| Uso de chave real do Agente de BPMN (IA) | pendências 17, 28 | Risco de conformidade e segurança antes do parecer do DPO e da segurança corporativa | Aguardar aprovação formal antes de habilitar chave real em ambiente corporativo/conectado |
| Carbone sem parecer de licença | ADR-0011; pendências 29 | Risco jurídico assumido | Obter parecer |
| Produção sem plataforma definida | pendências 22 | Sem HA nem observabilidade | Decisão de infraestrutura |
| WebSocket do sino bloqueado no proxy de homologação | Memória do agente (não documentado no repositório) [I] | Notificação em tempo real indisponível em hmg | Validar e registrar no runbook |
| Credencial exposta em print de referência | pendências 33(a) | Vazamento de token | Revogar/rotacionar e retirar os prints (a localização está na pendência) |

**Decisões registradas** [C]: ADR-0001 a ADR-0028 em [docs/adr/](docs/adr/). Nenhuma ADR traz campo de status ou de aprovador.

**Pendências abertas**: [docs/pendencias-validacao.md](docs/pendencias-validacao.md), itens 1–34 (negócio, segurança, AX, plataforma). Sem dono nem data nas fontes.

---

## 13. Fontes consultadas

| Fonte | Tipo | Versão/data | Sustenta |
|---|---|---|---|
| [README.md](README.md) | Visão geral, regras, mapa do código | commit `5dd7808` | §2, 4, 8, 10 |
| [.github/agents/BPM.agent.md](.github/agents/BPM.agent.md) | Instruções do agente técnico | idem | §3, 5.5, 9, 10 |
| `.github/copilot/references/BPMN_TMSA_Arquitetura_e_Plano.md` | Plano e transcrição da especificação PO 159 | **local, não versionado** (`.gitignore`) | §2, 3, 5.1, 7, 9, 11, 12 |
| `.github/copilot/references/BPMN_TMSA_customs_1.md` | Requisitos da fase 2 (customizações) | **local, não versionado** | §7 |
| [docs/po159/modelo-po159.md](docs/po159/modelo-po159.md) | Modelo de trabalho do PO 159 | idem | §3, 5.1, 6 |
| [docs/po159/matriz-requisitos-testes.md](docs/po159/matriz-requisitos-testes.md) | Rastreabilidade | idem | §6, 7, 12 |
| [docs/pendencias-validacao.md](docs/pendencias-validacao.md) | Pendências antes do aceite | idem | §3, 5, 10, 12 |
| [docs/adr/](docs/adr/) 0001–0028 | Decisões | idem | §4, 6, 8, 10 |
| [docs/acesso/](docs/acesso/README.md), [docs/integracoes/](docs/integracoes/README.md), [docs/runbook.md](docs/runbook.md), [docs/backup/](docs/backup/processo-de-implementacao.md) | Guias de operação | idem | §4, 8 |
| [SETUP_IMS.md](SETUP_IMS.md) | Ambiente IMS | idem | §1, 8 |
| [apps/api/AGENTS.md](apps/api/AGENTS.md) | Instruções locais da API | idem | AGENTS.md |
| `apps/api/database/seeders/Blueprints/{Po159,For784,For023,DemoFlows}.php` | Definição dos fluxos | idem | §5 |
| `apps/api/app/Flow/StageCatalog.php` | Resultados de encerramento | idem | §5, 12 D4 |
| `apps/api/database/migrations/` (53 arquivos) | Itens entregues por código | idem | §4 |
| `git log`, `git tag` | Histórico e versões | até `v0.20.0`, 2026-11-14 | §1, 4 |
| Roadmap do Traycer `artifacts/roadmap-produto/itens.js` | Estado dos 41 itens da Parte 3 | lido em 2026-11-15; **fora do repositório** | §4, 11, 12 |

Fontes externas: nenhuma consultada. A afirmação sobre a detecção automática do `AGENTS.md` pelo Traycer veio do pedido da tarefa e não foi verificada.

---

## 14. Perguntas abertas e nível de confiança

Ordenadas por impacto no desenho de processo ou na decisão de produto.

| # | Pergunta | Impacto | Confiança atual |
|---|---|---|---|
| 1 | O BPMN do PO 159 (`document.send.php.pdf`) foi validado em oficina? Quais [VALIDAR] já foram decididos? | Alto | Baixa: só o modelo de trabalho |
| 2 | Quem são os donos de processo e o patrocinador, e quem aprova ADRs e regras? | Alto | Nenhuma evidência |
| 3 | Qual a meta e a linha de base do lead time do PO 159? | Alto | Baixa: só "até seis meses" |
| 4 | Como o fornecedor externo vai se autenticar (N10 bloqueado)? | Alto | Pendente |
| 5 | Quando haverá contrato e ambiente da API do AX, e qual operação faz "diário + OCDev + bloqueio"? | Alto | Pendente |
| 6 | SLAs, calendário corporativo e textos de notificação aprovados? | Médio | Provisórios no seed |
| 7 | Regras de FOR-784/FOR-023 validadas com o RH? Há especificação do FOR-023? | Médio | FOR-784 parcial; FOR-023 sem especificação |
| 8 | Onde devem ficar as fontes de negócio hoje fora do Git (plano, especificação, PDF)? | Médio | Arquivos só locais |
| 9 | Divergências D1 a D6 da seção 12 | Médio | Fonte mais recente identificada, sem confirmação humana |
| 10 | Expansão das siglas TPR, PPCPM e GEF | Baixo | Não identificada |
| 11 | Política de retenção, LGPD e classificação de campos sensíveis | Alto (conformidade) | Pendente |

**Confiança geral**: alta no estado técnico entregue (código, testes, ADRs e Git concordam); média nas regras do PO 159 (modeladas e testadas, mas premissas abertas); baixa em objetivos de negócio, metas, stakeholders e governança de decisão.

---

## 15. Histórico deste documento

| Data | Mudança | Fonte |
|---|---|---|
| 2026-12-17 | Editor de integração de fluxo exibe campos dos formulários das etapas humanas anteriores e salva o de/para de entrada em `config.inputMap`; o worker resolve os valores durante a execução. `integration_binding.input_map` mantém seu contrato REST existente. | [Editor](apps/web/src/components/editor/StagesWorkspace.vue), [worker](apps/api/app/Engine/ExternalJobWorker.php), [ADR-0016](docs/adr/0016-catalogo-de-integracoes-rest.md), [testes](apps/api/tests/Feature/ExternalJobWorkerTest.php) |
| 2026-12-16 | API de contas de serviço e webhooks N07 implementada no back-end. | [Contrato](apps/api/openapi.yaml) e [testes](apps/api/tests/Feature/PublicApiTest.php) |
| 2026-12-16 | Reativação do N07 completo, com aprovação do protótipo antes do front-end. | Decisão do usuário e ticket Traycer roadmap-produto/n07-api-publica-e-webhooks/index.md |
| 2026-11-15 | Criação a partir da descoberta no workspace | Seção 13 |
| 2026-11-18 | N16 volta ao escopo e entra em implementação (F1+F2 com Dev Back e Dev Front); pendência de segurança/DPO registrada | Aprovação do usuário e tickets do Designer |
| 2026-11-30 | N30 (tour guiado) entra em implementação, em duas fases, com exemplo isolado por pessoa; progresso no servidor | Aprovação do usuário do protótipo e tickets do Designer (design-ui-ux/tour-guiado-telas) |
| 2026-12-11 | N16: API B01–B17 versionada e trilhas de aceite em aberto registradas. Fase 3 retirada do fechamento por decisão do usuário, substituindo a previsão de fase posterior na linha N16. | Commit `5cd4754`, roadmap Traycer `roadmap-ia` e tickets de fechamento 05, 06, 07, 09 e 10 |
| 2026-12-14 | Catálogo corporativo de 15 fluxos reutilizáveis (`CatalogoCorporativo`, org `dinamize`; comando `bpm:catalogo:instalar`). Grupos genéricos, alçadas e SLAs provisórios [VALIDAR]; sem integração ERP/ponto. Ainda não instalado em ambiente real. | `apps/api/database/seeders/Blueprints/CatalogoCorporativo.php`, `tests/Feature/CatalogoCorporativoTest.php` |
| 2026-12-21 | Auditoria técnica de conformidade BPMN 2.0.2 (OMG) concluída: inventário técnico somente-leitura (`RELATORIO_TECNICO_BPMN.md`), relatório de conformidade (`docs/compliance/BPMN_2.0.2_AUDIT_REPORT.md`), plano de gaps (`docs/compliance/BPMN_2.0.2_GAP_PLAN.md`) e referência normativa (`docs/standards/README.md`). Veredito: conformidade parcial / baseado em BPMN 2.0.2 (subset de 7 elementos, ADR-0009; engine Flowable REST 7.2.0). Nenhuma certificação oficial OMG demonstrada; nenhum selo de interface inserido. Testes de conformidade/interop executados localmente passaram (16 + 5); testes de execução contra Flowable real não executados (sem engine dedicado). | `RELATORIO_TECNICO_BPMN.md`, `docs/compliance/BPMN_2.0.2_AUDIT_REPORT.md`, `docs/compliance/BPMN_2.0.2_GAP_PLAN.md`, `docs/standards/README.md` |
