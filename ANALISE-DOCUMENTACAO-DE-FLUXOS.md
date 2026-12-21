# Fluxos de documentação — análise de viabilidade

**Data:** 2026-12-18 · **Base lida:** branch `hmg`, commit `c612cc5` (tag v0.41.0) · **Autor:** agente "Viabilidade Fluxos de Documentação BPM" (`b5ba4cfd`)

**Situação:** análise para a sua decisão. Nada do produto foi alterado, migrado, commitado ou publicado. Só este arquivo e o `BRIEFING-DESIGN.md` foram criados, ambos sem commit. Tudo o que está marcado como proposta precisa da sua validação.

**Marcas usadas:** **[C]** confirmado no código ou na documentação (o arquivo vem junto) · **[I]** inferência minha · **[V]** a validar com você ou com as áreas · **não conferido** = não consegui confirmar, e a frase diz o que faltou.

---

## Resumo

- **Veredito: viável com condições.** Nenhuma condição é bloqueio técnico; todas são decisões ou trabalho de cercar o novo tipo para ele não vazar para a execução.
- **Recomendação: opção (a2)** da seção 2. O tipo entra no catálogo atual por uma marca (`kind`), e o conteúdo (XML do diagrama, documentação, revisões, acesso) vive num módulo próprio. Reaproveita áreas, edição exclusiva, histórico, auditoria e arquivar; não toca etapas, formulários, validador nem publicação.
- **Esforço: G no total**, em 4 fatias (M, M, M, P/M). A fatia 1 já entrega um editor de documentação usável por quem edita fluxos hoje.
- **O ponto estrutural:** hoje as etapas são a fonte da verdade e o XML é gerado (ADR-0009). Para documentação o XML passa a ser a fonte. Isso exige caminho próprio de gravação, validação, histórico, comparação e exportação. Não é "ligar uma marca".
- **Conflitos com o roadmap:** a Parte 4, ainda sem aprovação, tem o **N26** (dono e ciclo de revisão), o **N27** (manual do processo), o **M30** e o **M32** (elementos descritivos e pools no diagrama executável). Eles se sobrepõem a este item (seção 8). E o **M20** (papéis por fluxo) foi removido por você; o acesso por documento é da mesma família (seção 5).
- **Próximo ID livre:** **N37** (N36 é o último cartão; o N35 foi citado no diagnóstico, mas nunca virou cartão, e não há M37). **ADR:** número provisório 0035 (seção 8).
- **Prototipagem:** o veredito permite. O `BRIEFING-DESIGN.md` foi entregue ao agente de Design; a confirmação está no fim da resposta no chat.

---

## 1. É viável?

**Veredito: viável com condições.**

**Por que é viável**

- O editor já usa o `Modeler` do bpmn-js. O limite de 7 elementos é configuração nossa, não do bpmn-js: `TmsaPaletteProvider`, `ALLOWED_CONTEXT_PAD`, `ALLOWED_REPLACE` e `TmsaEditRules` em `apps/web/src/components/diagram/editing.ts` [C]. Um modo de documentação é outro conjunto de módulos sobre o mesmo bpmn-js (`DiagramTab.vue:98-106` já escolhe `Modeler` ou `NavigatedViewer` e injeta `additionalModules`) [C].
- O ciclo de rascunho é reaproveitável: edição exclusiva por aba (ADR-0024), histórico por eventos, auditoria, áreas com renomear/excluir (N31), arquivar, fixar, ícones [C].
- A implantação no engine só nasce na publicação. O comando `DEPLOY` é criado em exatamente três lugares: `PublishService::publish`, o "Testar rascunho" (`DraftTestService.php:100`) e o exemplo do tour (`TourExampleService.php:108`) [C]. Um tipo que nunca chama nenhum dos três nunca gera `DEPLOY`.

**Condições (o que torna "com condições")**

1. **XML como fonte da verdade, só para o novo tipo.** Hoje o rascunho é gerado das etapas (`DefinitionController::bpmn` chama `BpmnGenerator` para rascunho) e o XML importado vira etapas (`BpmnImporter`), com layout regenerado (ADR-0009) [C]. Documentação precisa guardar o XML como o usuário desenhou, com as posições. Exige ADR própria (seção 8).
2. **Cercar o tipo novo.** 42 arquivos de `apps/api/app` citam `ProcessCatalog`; o escopo `regular()` (que já exclui o exemplo do tour) só é usado em 6 pontos de 4 arquivos; 7 arquivos do SPA consomem o catálogo [C: contagem por grep]. Sem marca de tipo, filtros e guardas, um documento apareceria no catálogo de solicitações, na busca, em seletores, nas contas da API pública e nas contagens de áreas.
3. **Acesso por documento é decisão sua.** Cruza com o M20, removido em 2026-11-13 (seção 5).
4. **"Revisões" não existe hoje e se sobrepõe ao N26 da Parte 4** (seção 4 e seção 8).
5. **Vocabulário.** O menu chama a base de guias de "Base de conhecimento" (`AppShell.vue:151`), mas o código e a URL a chamam de `docs` (`DocPage`, `docs.manage`, rota `/docs`) [C]. E o editor executável já usa "revisão" para outra coisa: o rodapé mostra "Versão N · revisão {lockVersion}" (`FlowEditorView.vue:1374`) [C]. A aba "Revisões" colide com isso (D2).
6. **Limites do bpmn-js** (Anexo A): coreografia e conversação não existem nele, e a edição por toque não é oferecida abaixo de 760 px no produto.

**Por que não é "não recomendado":** existe uma necessidade documentada. O contexto do projeto registra que nenhum BPMN oficial aprovado pelas áreas foi encontrado e que os diagramas do repositório são reconstruções (`BPM_PROJECT_CONTEXT.md`, seção de processos, e a pergunta aberta sobre o BPMN do PO 159 validado em oficina) [C]. Falta um lugar para guardar o desenho oficial, com dono, revisão e aprovação, sem executar. A necessidade para as áreas é **[H]** (hipótese que o seu pedido sustenta, não validada com usuários).

---

## 2. Formas de fazer

(a) do seu pedido, "tipo novo dentro do modelo atual", tem duas variantes que se comportam de modo muito diferente. Por isso aparecem como a1 e a2.

| | **(a1) Tipo no modelo atual, conteúdo no mesmo modelo** | **(a2) Tipo no catálogo + módulo de conteúdo próprio** *(recomendada)* | **(b) Módulo separado completo** |
|---|---|---|---|
| **Ideia** | Coluna `kind`; reaproveita as rotas e serviços de execução com `if kind` | `kind` em `process_catalog` para identidade, área, ícone, arquivar e auditoria; uma linha de rascunho em `process_definition_version` só para lock e histórico; todo o conteúdo e as regras em `App\FlowDoc`, rotas `/doc-flows/...`, telas próprias | Tabelas, rotas, listagem, áreas e telas próprias |
| **Prós** | Menos código novo no começo | Reaproveita o que é caro e estável (N31 move documentos junto com a área; ADR-0024; histórico; auditoria; arquivar; ícones). Isola o que muda. Revisões e acesso nascem sem herdar o legado. Garantia forte contra `DEPLOY` | Isolamento total. Modelo limpo |
| **Contras** | 44 rotas sob `definitions/{key}/versions/{version}` (`routes/api.php:198-244`); cerca de 31 assumem etapas, formulários, engine, testes ou IA e cada uma ganharia guarda. Alto risco de um documento cair em validação, publicação ou `DEPLOY`. Contradiz a ADR-0009 dentro do mesmo código. Evoluir revisões e acesso polui `process_definition_version` | Ainda exige a revisão de superfície (filtros nos 42 arquivos e 7 do SPA). Colunas de execução ficam vazias nas linhas de documento. Histórico precisa de estratégia por tipo | Duplica edição exclusiva, histórico, auditoria, arquivar, fixar, ícones e listagem. **Quebra o N31:** o rótulo da área é um texto copiado em cada registro (`process_catalog.category`); uma segunda tabela com o seu próprio texto precisaria entrar na transação de renomear/excluir, senão os documentos viram "Outros" sem aviso. Manutenção em dobro |
| **Esforço** | M (com risco alto de regressão) | **G** (fatia 1 = M) | G (maior que a2) |

**Recomendação: (a2).** É o (a) do seu pedido com uma fronteira: a marca de tipo desliga a execução e o conteúdo mora em módulo próprio. Duas verificações sustentam a escolha:

- A edição exclusiva e o histórico têm chave estrangeira para `process_definition_version` (`draft_edit_lock.definition_version_id` é chave primária e FK; `definition_version_event.definition_version_id` é FK) [C: migrations `2026_11_12_000100` e `2026_11_12_000200`]. Reaproveitá-los exige uma linha de versão por documento.
- Renomear ou excluir área move os fluxos com um `UPDATE` em `process_catalog.category` dentro de uma transação com trava (`CatalogAreas::change`) [C]. Documentos na mesma tabela entram nessa transação sem código novo (só os contadores mudam).

**Fatias sugeridas (para o item do roadmap)**

| Fatia | Entrega | Esforço |
|---|---|---|
| F1 Núcleo | Tipo e guardas; criar documento; editor com paleta completa; documentação do fluxo e do elemento; salvar rascunho; edição exclusiva; histórico; aba no catálogo por área; "Controle de acesso" informativo (só papéis atuais). Visível a quem lê definições | M |
| F2 Revisões | Fechar revisão, revisor, aprovar ou devolver com comentário, vigente; avisos no sino e por e-mail; leitura do vigente aberta a quem tem acesso | M |
| F3 Acesso e saídas | Controle de acesso editável por documento; comparar revisões; exportar `.bpmn`, SVG/PNG e PDF | M |
| F4 Entrada e busca | Importar `.bpmn` de outras ferramentas (liga ao M31), busca pelo conteúdo, vínculo entre documentos | P/M |

---

## 3. O que muda e o que fica de fora, por camada

### 3.1 Dados e migrations

- **Muda**
  - `process_catalog.kind` (`process` por padrão; `documentation`), imutável depois de criado, com índice `(kind, category)`. Sem backfill: todo fluxo atual é `process`.
  - `process_catalog.instance_prefix` é `NOT NULL string(10)` hoje (`2026_10_13_000100_create_definition_tables.php`) [C]. Para documento, melhor aceitar nulo, para nada gerar número de solicitação.
  - Uma linha de rascunho por documento em `process_definition_version` (status `draft`, nunca `published`). O XML vivo fica em `bpmn_xml`, coluna que hoje só recebe valor na publicação [C].
  - Tabelas novas do módulo (nomes provisórios): `flow_doc_profile` (documentação do fluxo), `flow_doc_element` (documentação por `elementId`), `flow_doc_revision` e `flow_doc_review` (retratos e decisões), `flow_doc_access` (só se D4 = C). Prefixo `flow_doc` e namespace `App\FlowDoc`, para não confundir com `Doc*` e `App\Docs`, que são a Base de conhecimento (N29) [C].
  - `definition_version_event.area` é `string(12)`: cabe um valor novo (`doc`). `DefinitionVersionEvent::CHANGE_AREAS` e a lista `in:stage,form,diagram,edit,history,agent` de `DraftHistoryController::index` ganham o valor [C].
  - `AuditCatalog` ganha os eventos `docflow.*`: o catálogo de eventos é uma lista fixa [C: `app/Audit/AuditCatalog.php`].
- **Fica de fora:** `process_stage_version`, `process_transition_version`, `form_schema_version`, `engine_command`, instâncias, tarefas, cenários, teste de rascunho, migração de solicitações.
- **Cuidado:** linha de documento nunca usa `status = published`. `GroupUsage`, `DecisionTableService`, `FormPackages`, `CallFlowConfig` e `MigrationCheck` leem versões publicadas [C: busca por `STATUS_PUBLISHED`].

### 3.2 Validador

- **Hoje são dois portões** [C]:
  - `BpmnImporter` (ao aplicar o diagrama): lista `SUPPORTED` com 7 tipos, mais raias, documentação e extensões. Recusa o resto com "não é suportado nesta versão do produto", exige **exatamente um processo (pool)** e recusa listeners, scripts e DTD.
  - `FlowValidator` (validar e publicar): início único, ao menos um fim e uma etapa humana, formulário e responsável, condições, caminho até o fim.
- **Documentação:** nenhum dos dois roda. Entra um `FlowDocValidator` próprio:
  - bloqueia só forma e segurança: XML bem formado, sem `<!DOCTYPE`/`<!ENTITY` (mesma regra do importador), até 2 MB, ids únicos, sem listeners nem scripts;
  - aceita colaboração, vários pools, várias raias e todos os tipos do bpmn-js;
  - **avisa** (não bloqueia): elemento sem nome, atividade sem descrição ou sem responsável, nó sem ligação, saída de decisão sem rótulo, documentação sem elemento;
  - os pré-requisitos para fechar uma revisão são a D5.

### 3.3 Publicação, outbox e DEPLOY

- O documento nunca chama `PublishService`, `DraftTestService` nem `TourExampleService`. Em vez de "publicar", fecha-se uma **revisão** (seção 4): um retrato imutável que não toca `engine_command`, `hash` nem `engine_*` da versão.
- **Defesa em profundidade:** `PublishService::publish`, `DraftTestService` e `InstanceService::startLocked` recusam `kind != process`, como já recusam o exemplo do tour (`isTourExample()`, "Neste exemplo do tour não se publica") [C]. Um teste afirma que `engine_command` continua vazio depois de criar, editar, fechar e aprovar revisão.
- `InstanceService::startLocked` já recusa fluxo sem versão publicada (`not_published`, 409) [C]; a guarda por tipo dá o motivo certo, em vez de uma recusa por acidente.
- Arquivar e desarquivar reaproveitam `FlowController::setArchived` (administrador) [C].

### 3.4 Catálogo (API e SPA)

- **API [C]:** `GET /catalog/processes` devolve os fluxos regulares; quem não edita vê só os publicados e ativos (`FlowController::catalog`). Proposta: esse endpoint e `GET /catalog/instance-flows` passam a devolver só `kind = process` (o contrato atual não muda); documentos vêm de `GET /doc-flows`, com campos próprios. `findCatalog()` ganha o tipo esperado: abrir a chave de um documento no editor executável (ou o inverso) dá 404.
- **SPA [C]:** 7 arquivos consomem o catálogo: `CatalogView`, `InboxView`, `MonitorView`, `ReportsView`, `PublicApiSettings`, `components/callflow/calledFlow.ts` e `api/types.ts`. Nenhum pode listar documento (filtros de caixa, monitor e relatórios, seletor "Chamar fluxo", contas de serviço da API pública).
- A rota do editor é `flows/:flowKey/edit` com permissão `design|publish|audit` (`router.ts`) [C]. O documento ganha `doc-flows/:flowKey` com regra própria.
- **Navegação por área:** seção 9.

### 3.5 Busca (M11)

- **[C]** `InstanceSearch` acha **solicitações** (protocolo, solicitante, campos marcados como pesquisáveis) e devolve, à parte, até 5 fluxos pelo nome (`InstanceSearch::flows()`, sobre `ProcessCatalog::regular()`). A tabela de índice (`instance_search`) é ligada a `process_instance`.
- **Muda:** `flows()` filtra `kind = process` (senão documentos aparecem como "fluxos" na busca do topo).
- **Documentos:** busca própria na aba Documentação (nome, descrição, dono, área, etiquetas) na F1. Busca pelo texto dos elementos pede um índice novo (F4); o índice atual não serve, por ser de instância.
- **Fica de fora:** o índice de solicitações.

### 3.6 Permissões

- **[C]** Papéis globais (`config/bpm.php`): `admin`, `designer`, `publisher`, `initiator`, `task_worker`, `auditor`, `process_admin`, `reporter`, `sensitive_reader`. Ler definições: `designer`, `publisher`, `admin`, `auditor` (`ApiController::canReadDefinitions`). Editar: `designer` ou `admin` (`DraftEditLocks::canEdit`). Publicar: `publisher` ou `admin`. Assumir edição de outra pessoa: editar e `processes.manage` (ADR-0024).
- **Muda:** uma política de acesso por documento (`FlowDocAccess`), aplicada no servidor em toda rota `/doc-flows/...`. A interface só reflete o que `/me` e o item devolvem (princípio do Designer: o servidor manda). Detalhes na seção 5.
- **Fica de fora:** `initiator_groups` e visibilidade de etapa (ADR-0029), que são de execução.

### 3.7 Histórico

- **[C]** `DraftHistory::capture` tira um retrato do rascunho (`DraftSnapshot::take`: `stage:`, `form:`, `transition:`, `settings`, `order`), executa a alteração, tira outro retrato e grava só o que mudou em `definition_version_event`. Desfazer, refazer e "voltar a este ponto" aplicam o `before` por `DraftStateApplier`.
- **Muda:** o histórico ganha uma estratégia por tipo. Para documento, as entidades endereçáveis seriam `diagram` (o XML inteiro), `flowdoc` (documentação do fluxo) e `element:<id>` (documentação de cada elemento). Textos novos em português no `HistoryText`, e área nova `doc`.
- **Reaproveita sem mudança:** a trava por aba, os erros 423, o merge de salvamentos seguidos (`form_saved`, janela de 10 minutos) como modelo para evitar um evento a cada tecla, a tela da aba Histórico.
- **Custo a vigiar (R3):** o evento guarda o antes e o depois do que mudou; aqui o "que mudou" é o XML inteiro. Os diagramas de exemplo do repositório têm de 4 a 48 KB [C: `components/diagram/fixtures/*.bpmn`] e o importador aceita até 2 MB. O cartão INF-02 ("apagar carimbos antigos de desfazer") já trata o crescimento desse histórico no servidor.

### 3.8 Comparação de versões (M03)

- **[C]** `VersionDiff` compara retratos por chave estável de etapa, formulário e campo, com nomes de tipo de etapa e o selo "incompatível" (para migrar solicitações em andamento). `VersionDiffController` monta a tela e o PDF.
- **Muda:** `FlowDocDiff` próprio, entre duas revisões ou entre rascunho e vigente: elementos adicionados, removidos, renomeados, com tipo trocado, ligações novas, textos de documentação alterados. Mudança só de posição vira "diagrama reorganizado", sem poluir a lista.
- **Fica de fora:** o selo "incompatível" (não há solicitação em andamento) e o texto de tipos de etapa. O PDF reaproveita `ReportDocument`.

### 3.9 Exportação

- **[C]** O pacote `.bpmpkg` (ADR-0026) é montado de etapas, formulários, notificações, grupos, integrações e cenários (`PackageExporter`). Não faz sentido para documento: fica de fora, e a rota recusa `kind = documentation`.
- **Entra:** `.bpmn` (XML como está, com a documentação em `bpmn:documentation` e, opcionalmente, os campos estruturados em extensão), SVG do diagrama pelo `saveSVG` do bpmn-js [C: `BaseViewer.js:488`] e PNG derivado dele no navegador, e PDF do documento.
- **Limite do PDF [C]:** `ReportDocument` só tem título, parágrafo, pares chave-valor, tabela e quebra de página; **não há imagem**. PDF com o diagrama exige estender o PDF nativo (M) ou outra rota. Se o renderizador Carbone (ADR-0011) aceita imagem: **não conferido** (não li o renderizador). Na F3 o PDF sai com a documentação em texto e o diagrama vai à parte em SVG/PNG, até a D9.
- **Licença do bpmn-js [C]:** a marca d'água do bpmn.io "deve permanecer totalmente visível e não sobreposta por outros elementos" (`node_modules/bpmn-js/LICENSE`). Vale para a interface. Se a regra alcança SVG, PNG e PDF exportados: **não conferido** (falta ler a política do bpmn.io fora do arquivo de licença).

### 3.10 API pública (N07)

- **[C]** N07 está feito e publicado na v0.37.0 (`roadmap-dados.js`). `ServiceApiController::flow()` só acha fluxo que esteja em `account->flow_ids`. A tela de contas (`PublicApiSettings.vue`) lista fluxos por `/catalog/processes`.
- **Muda:** a lista de fluxos para escolher nas contas de serviço filtra `kind = process` (efeito do filtro da seção 3.4); `InstanceService::startLocked` recusa documento com motivo claro; a criação de conta recusa `flow_id` de documento.
- **Fica de fora:** webhooks e eventos de documento (não existe execução). Quais eventos o `WebhookOutbox` publica: **não conferido** (não li a lista de eventos; como documento não gera solicitação nem tarefa, a expectativa é nenhum). API pública de leitura de documentos: fora desta proposta.

### 3.11 Agente de IA (ADR-0030 e ADR-0032)

- **[C]** O agente trabalha sobre etapas, rotas e formulários: as rotas ficam em `definitions/{key}/versions/{v}/ai-agent/...` e `AiAgentService::status()` decide a disponibilidade por versão e por papel.
- **Muda:** documento fica sem agente na v1. O diálogo "Novo fluxo" com a opção de IA não aparece para o tipo documentação; as rotas do agente recusam `kind != process`.
- **Depois:** o roadmap de IA já prevê a ponta certa. `DG8` "Documentar o diagrama" (gera a descrição de cada etapa e uma matriz de responsabilidades) e a fase 4 "Agente como revisor e redator" (`IA-FASE4`, aguardando decisão) servem a documentação [C: `roadmap-ia/index.html` e `roadmap-dados.js`]. A `IA-FASE3` (fluxo a partir de arquivo) está fora do escopo por ordem sua.

### 3.12 Demais pontos

- **Relatórios (`OperationalReports`, `ReportScheduler`) e `UserViewController`:** citam `ProcessCatalog` [C]; precisam filtrar `kind = process`. Quais consultas exatamente: **não conferido** arquivo a arquivo (fica para o ticket do Dev Backend).
- **Tour guiado (N30):** os passos apontam para o catálogo (`menu-catalogo`, `catalogo-exemplo-abrir`, `menu-area-compras`) [C: `tour/script.ts`]. Uma aba nova não pode mudar a aba padrão (Publicados). Não conferido no navegador.
- **Backup e restauração:** as tabelas novas precisam entrar no escopo. Se o backup lista as tabelas ou copia o banco inteiro: **não conferido** (consultar o agente de backup).
- **Contrato (`openapi.yaml`, 295 KB) e `docs/`:** rotas novas entram no contrato; `docs/catalogo-areas.md` ganha a frase sobre documentos; guia novo para a Base de conhecimento. Quem muda fonte de `docs/` coberta pelo `sync-docs.mjs` roda o `docs:sync` (regra do Dev Backend).
- **Instâncias:** Btech, IMS, INBRAS e demonstração usam a mesma imagem; documentos são de cada organização (ADR-0019). Levar documento de uma instância a outra é a F4.

---

## 4. "Revisões" × "Histórico"

**Sua leitura está certa e é a que o código sustenta.** Histórico é cada alteração. Revisões são versões fechadas, com revisor, aprovação e comentário.

**O que já existe [C]**

| Peça | O que é | Serve para Revisões? |
|---|---|---|
| Histórico do rascunho (`definition_version_event`, ADR-0024) | Um evento por alteração, com antes e depois, desfazer, refazer e voltar a um ponto. Fica com a versão | É o **Histórico**. Não é controle: muda a cada edição |
| Versões (`process_definition_version`) | Rascunho → publicada → aposentada, imutável depois de publicar | Parcialmente: publicar é ato técnico, com `DEPLOY` |
| Segregação autor ≠ publicador (M24, `PublishService::assertDistinctPublisher`) | Quem alterou o rascunho não o publica, se a regra estiver ligada | É o precedente da regra "quem fecha não aprova" |
| Aprovação por várias pessoas (N11, `ApprovalRound`, `ApprovalVote`) | Quórum em **tarefa** de uma solicitação | Não: é de execução |
| Comentários (N09, `instance_comment`) | Em **solicitação** | Não |
| Versões da Base de conhecimento (`DocPageVersion`, com nota e autor) | Versão de página com nota | Modelo de "nota da versão" |

**O que não existe:** revisor, pedido de aprovação, decisão, comentário de decisão e "vigente" para fluxo. Também não há "dono do processo" (`BPM_PROJECT_CONTEXT.md` registra a ausência; é o N26 da Parte 4). E a palavra "revisão" já aparece no editor com outro sentido (`lockVersion`).

**Mínimo proposto [V]**

- **Revisão** = retrato imutável (XML + documentação do fluxo + documentação dos elementos + hash), com número sequencial (Rev. 1, 2, 3…), título curto obrigatório ("o que mudou"), autor, data e área na data (só para exibição).
- **Estados:** `em revisão` (pedida) → `aprovada` (vira a **vigente**; a anterior vira `substituída`) ou `devolvida` (com comentário obrigatório); `retirada` se o autor desiste do pedido.
- **Ações:** *Fechar revisão e pedir aprovação* (autor escolhe o revisor; o validador confere os pré-requisitos); *Aprovar*; *Devolver com comentário*; *Retirar pedido*; *Criar rascunho a partir desta revisão*; *Comparar com…*.
- **Regras:** autor da revisão ≠ quem aprova; uma única vigente por documento; o rascunho continua editável enquanto uma revisão espera (ela é um retrato).
- **Avisos:** sino (tipos novos no M33) e e-mail para o revisor, ao pedir; e para o autor, ao decidir [C: o sino e o e-mail já existem; os tipos novos entram na lista `user_notification.type`, já alargada uma vez].
- **Fica de fora do mínimo:** vários revisores com quórum (estilo N11), comentários por elemento, data de próxima revisão com lembrete (isso é o N26), assinatura digital.
- **Decisão D5:** um revisor, ou vários; e o quanto o fechamento é rígido.

---

## 5. Controle de acesso

**O que dá para reaproveitar [C]**

| Peça | Como entra |
|---|---|
| Papéis globais `designer`, `publisher`, `admin`, `auditor` | Já definem quem lê definições, edita e publica. Entra como piso |
| Grupos (`bpm_groups`, membros, importação do Entra, N32 arquivar) | Servem para "revisores" e "leitores restritos" por grupo, como `initiator_groups` já faz para quem abre um fluxo (`Access::canStart`) |
| Edição exclusiva e "assumir" (ADR-0024) | Vale igual: uma aba edita por vez; assumir exige `processes.manage` |
| Segregação autor ≠ aprovador (M24) | Vira a regra da revisão |
| Seletor de pessoas (`DirectoryPeopleController`, `PeopleOptions`) | Escolher dono, editores e revisores. Hoje só designer e admin usam o endpoint |

**O que não existe:** acesso por fluxo. `M20 Papéis por fluxo` foi removido por você em 2026-11-13 (`roadmap-dados.js`) e a ADR-0026 o lista como fora do escopo [C]. Um editor "só quem é do documento edita" é, na prática, o M20 com outro nome. Por isso a decisão é sua (D4). O N26 da Parte 4 diz de propósito "as permissões não mudam (M20 segue fora do escopo)".

**Opções**

- **A. Só papéis globais.** A aba "Controle de acesso" é informativa. Quem edita é todo designer e administrador. Menor custo, mas amarra quem documenta à permissão de desenhar fluxos executáveis.
- **B. Papéis globais + três campos por documento** *(recomendada na v1)*: **dono**, **revisores/aprovadores** (pessoas ou grupos) e **leitura** (todos os autenticados, ou restrita a grupos). A edição segue com designer e administrador, e o dono pode listar **editores adicionais** só entre quem já tem o papel (a lista estreita, não amplia).
- **C. ACL completa por documento** (dono, editores, revisores, leitores; pessoas e grupos), com concessão que independe do papel. É o M20 reaberto. Só com ordem sua.

**Matriz recomendada (opção B) [V]**

| Ação | Quem | Observação |
|---|---|---|
| Ler o documento **vigente** | Qualquer pessoa autenticada; ou só os grupos da lista, se o documento for restrito | Como a Base de conhecimento: leitura para todos [C: roadmap N29] |
| Ler rascunho, histórico e revisões | Quem lê definições, mais dono, editores e revisores do documento | `canReadDefinitions` + lista do documento |
| Criar documento | `designer` ou `admin` | Mesma regra de `POST /flows` |
| Editar rascunho | `designer`/`admin` que seja dono ou editor listado (ou qualquer um, se a lista estiver vazia), com edição exclusiva | |
| Pedir aprovação | Quem edita | |
| Aprovar ou devolver | Revisor designado, diferente do autor da revisão; `publisher` e `admin` como reserva | Reaproveita o papel `publisher` como "quem aprova" |
| Assumir a edição de outra pessoa | `designer`/`admin` com `processes.manage` | ADR-0024 |
| Mudar dono, revisores e leitura | Dono e `admin` | Registrado na auditoria |
| Arquivar | `admin` | Igual ao fluxo executável |
| Excluir | Só se nunca teve revisão aprovada; senão, arquivar | Espelha `FlowDeletionService` (`flow_published`) |
| Ver auditoria | `auditor`, `admin` | `audit.read` |

**Quem escreve a documentação?** Se forem as pessoas de BPM que já são designers, a opção B basta. Se forem analistas das áreas que não têm o papel de designer, aparece o problema real: dar `designer` a elas também dá poder sobre fluxos executáveis. Nesse caso o caminho é um papel novo `Bpm.DocAuthor` (pequeno, usa o mesmo mapeamento Entra → papel), ou a opção C. Custo de um papel novo na tela de administração de papéis: **não conferido** (não li essa tela). **Pergunta 4 do fim.**

**Esconder botão não é segurança.** Cada rota `/doc-flows/...` autoriza no servidor, com teste de permissão por papel, como no restante da API.

---

## 6. Campos da documentação (proposta para você validar)

**Convenção:** **Obrig.** = exigido para **fechar uma revisão** (no rascunho nada é obrigatório, só nome e área). **Aviso** = o validador avisa, não bloqueia. **Opc.** = opcional. Os limites de tamanho são proposta [V]. Todo texto é texto simples com quebras de linha e listas; sem HTML, para não abrir caminho a script em tela, PDF ou e-mail (o aproveitamento do editor de texto da Base de conhecimento, `@tiptap`, e a forma como ele saneia o conteúdo: **não conferido**).

### 6.1 Documentação do fluxo (o foco da tela)

| Campo | Para quê | Regra |
|---|---|---|
| Nome | Já existe no catálogo | Obrig. |
| Área | Já existe (`category`); uma só | Obrig. |
| Objetivo do processo | Para que o processo existe, em 1–3 frases (até ~600 caracteres) | Obrig. |
| Escopo | Onde começa, onde termina, o que fica de fora (até ~1.000) | Obrig. |
| Dono do processo | Pessoa responsável (seletor de pessoas) | Obrig. (liga ao N26) |
| Resumo | Texto curto do cartão. Reaproveita `description` (240 caracteres) | Opc. |
| Áreas envolvidas | Outras áreas do catálogo que participam (seleção múltipla) | Opc. |
| Gatilho e entradas | O que dá início e o que chega (documentos, informações) | Opc. |
| Saídas e resultados | O que o processo entrega e a quem | Opc. |
| Sistemas utilizados | Lista (texto livre na v1; ligação ao catálogo de integrações é futura) | Opc. |
| Glossário | Termo e definição (até ~100 termos) | Opc. |
| Regras de negócio e normas | Políticas, POPs, leis aplicáveis | Opc. |
| Indicadores e metas | Como se mede o processo (liga ao N26) | Opc. |
| Riscos e controles gerais | Lista de risco → controle | Opc. |
| Documentos relacionados | Links, páginas da Base de conhecimento, outros documentos; **fluxo executável correspondente** (chave do catálogo) | Opc. |
| Situação do mapeamento | "Como é hoje" (as-is) ou "como deve ser" (to-be) | Opc. [H] |
| Código do documento | Numeração interna da organização (ex.: "POP-COM-001") | Opc. [H] |
| Próxima revisão em | Data; sem lembrete na v1 (o lembrete é o N26) | Opc. |
| Etiquetas | Palavras-chave para busca | Opc. |

### 6.2 Documentação de cada elemento

Vale para qualquer elemento com id: atividades, eventos, gateways, fluxos de sequência e de mensagem, pools, raias, objetos e repositórios de dados, grupos e anotações. Os campos mostrados mudam com o tipo.

| Campo | Para quê | Regra |
|---|---|---|
| Nome | Já está no BPMN | Aviso se faltar em atividade, evento de início/fim e gateway |
| Descrição | O que acontece, em linguagem de negócio. Fica em `bpmn:documentation` (padrão do BPMN) | **Obrig. em atividades e subprocessos**; Opc. nos demais |
| Responsável | Papel, cargo ou área; texto livre ou grupo cadastrado. Se a atividade está numa raia, a raia vale como responsável | **Obrig. em atividades** (a menos que a raia o diga) |
| Entradas | O que recebe (documento, dado, evento) | Opc. |
| Saídas | O que entrega | Opc. |
| Sistemas | Sistemas e ferramentas usados | Opc. |
| Regras de negócio | Regras aplicadas. Em gateway, o **critério da decisão** | Opc.; Aviso em gateway de decisão sem critério |
| Riscos | O que pode dar errado | Opc. |
| Controles | Como o risco é evitado ou detectado, com a evidência | Opc. |
| Prazo ou frequência de referência | Texto (não é prazo de execução) | Opc. |
| Documentos e links | Instruções de trabalho, modelos, páginas da Base de conhecimento; **documento detalhado** (para subprocesso e atividade chamada) | Opc. |
| Observações | Anotação livre | Opc. |

**Por tipo** [V]: *evento* (o que o dispara ou o que significa); *gateway* (critério e rótulo de cada saída); *fluxo de mensagem* (o que é enviado); *objeto de dados e repositório* (descrição, sistema ou local de guarda, se tem dado pessoal); *pool* (organização ou sistema que representa); *raia* (papel ou área); *grupo* (finalidade); *anotação* (só texto).

**Onde guardar (D3):** a descrição vai em `bpmn:documentation` (padrão, sobrevive a qualquer ferramenta BPMN) e os campos estruturados em `flow_doc_element`, por `elementId`, o que facilita busca, validação, comparação e PDF. Na exportação `.bpmn`, os campos podem ir numa extensão XML do produto. **Documentação de elemento apagado:** fica guardada até a revisão seguinte e o validador avisa "documentação sem elemento"; apagar de vez só ao fechar revisão [V].

---

## 7. Riscos e decisões

### 7.1 Riscos

| # | Risco | Efeito | Mitigação |
|---|---|---|---|
| R1 | Documento vaza para a execução: catálogo, busca, seletores (Chamar fluxo, relatórios, monitor, caixa), contas da API pública, contadores de áreas, `DEPLOY` | Documento aparece onde não deve ou é implantado | `kind` + escopos + guardas nos três criadores de `DEPLOY` e em `InstanceService`; endpoints antigos só devolvem `process`; teste de arquitetura que falha se o `engine_command` de um documento deixar de ser vazio |
| R2 | Regressão no editor executável (se a1) | Fluxos reais afetados | a2 evita: nenhuma rota de execução muda além da guarda |
| R3 | Histórico cresce: XML inteiro no antes e depois (colunas `json`) | Banco e tela lentos | Mesclar salvamentos seguidos (janela como `form_saved`), teto de 2 MB, retomar o INF-02 |
| R4 | XML é entrada não confiável | XXE, bomba de entidades, XML gigante, script em extensão | Mesmas travas do `BpmnImporter` (sem DTD/entidades, `LIBXML_NONET`, 2 MB) mais lista fechada de namespaces; texto sem HTML |
| R5 | Ids de elemento e documentação órfã (apagar, copiar e colar, importar) | Documentação some ou aponta para o elemento errado | Chave pelo id; aviso "documentação sem elemento"; órfã só some ao fechar revisão |
| R6 | Acessibilidade do canvas (o bpmn-js não é pensado para leitor de tela) [I] | Quem não usa o mouse não documenta | Lista/árvore de elementos como alternativa textual, que também serve ao celular; WCAG 2.1 AA (piso do Designer) |
| R7 | Edição por toque | Diagrama difícil de editar no celular | Regra que já existe: "Editar" só a partir de 760 px [C: `DiagramTab.vue`]. Em 390 px lê e preenche campos, não desenha |
| R8 | Marca d'água do bpmn.io coberta por painéis | Descumpre a licença | Painel ao lado do canvas, nunca sobre ele (padrão atual de `DiagramStage`); em 390 px a gaveta reduz o canvas, não o cobre |
| R9 | Sobreposição com N26, N27, M30, M32 e M20 | Trabalho duplicado ou contraditório | D6 e D4 |
| R10 | Vocabulário: "Documentação" × Base de conhecimento; "revisão" × `lockVersion` | Confusão de quem usa | D2 |
| R11 | PDF com diagrama não é suportado pelo PDF nativo | Exportação mais pobre | D9 |
| R12 | Backup, tour e testes de catálogo não conferidos | Falha tardia | Conferir com o agente de backup; rodar o tour e a suíte do catálogo na F1 |
| R13 | Documentação desatualizada (sem revisão periódica) [H] | Documento vigente que não vale mais | "Próxima revisão em" na F2; lembrete no N26 |
| R14 | Dados pessoais no texto (nomes, CPF, e-mails) | LGPD | Aviso na tela ("descreva papéis e sistemas, não pessoas"); sem campo sensível; sem verificação automática na v1 |
| R15 | Desempenho do bpmn-js em diagramas grandes | Editor lento | **não conferido**; medir com um diagrama real (o PO 159) na F1 |

### 7.2 Decisões que dependem de você

**D1. Forma de implementar.** (a1) mesmo modelo; **(a2) tipo no catálogo + módulo próprio**; (b) módulo separado. **Recomendo a2** (seção 2).

**D2. Nome e vocabulário.** O tipo se chama "Documentação" no seu pedido. Opções: *"Documentação"* (curto, colide com a Base de conhecimento); *"Documentação de processo"* (recomendada, no rótulo da aba e do botão, e "Documentação" onde o contexto já diz); *"Mapa de processo"*. No código: `flow_doc`/`FlowDoc`, nunca `Doc*` nem `docs`. Para "revisão": usar "Revisões" na aba nova e não mostrar `lockVersion` no editor de documentação (o editor executável fica como está, a menos que você queira trocar o rótulo dele). **Recomendo as duas.**

**D3. Onde guardar a documentação dos elementos.** (i) tudo no XML (`bpmn:documentation` + extensões); **(ii) híbrido: descrição no XML e campos estruturados em tabela por `elementId`**; (iii) tudo em tabela, XML puro. **Recomendo (ii).**

**D4. Acesso.** A, **B** ou C (seção 5). Inclui leitura aberta ao vigente por padrão. **Recomendo B**, com o papel `Bpm.DocAuthor` só se analistas das áreas sem papel de designer forem escrever.

**D5. Revisões.** (i) **um revisor com aprovação, autor ≠ revisor**; (ii) vários revisores com quórum; (iii) só marcar versão, sem aprovação. Rigidez ao fechar: **bloquear** só objetivo, escopo, dono e responsável/descrição das atividades; **avisar** o resto. **Recomendo (i) e essa rigidez.**

**D6. Relação com a Parte 4 (N26, N27, M30, M32, M29, M31).** (i) deixar tudo como está, aceitando duplicar dono e revisão; **(ii) o N37 define dono + revisão + exportação uma vez; o N26 passa a "levar isso ao fluxo executável", o N27 reaproveita o PDF do N37, e M30 e M32 reaproveitam a lista de elementos descritivos**; (iii) retirar N26 e N27. **Recomendo (ii).** Aprovar a Parte 4 antes ou depois do N37 muda a ordem, não a decisão.

**D7. Navegação.** **(i) terceira aba "Documentação" no catálogo**, com o filtro de área e a busca compartilhados e os cartões próprios; (ii) item de menu próprio com lista própria; (iii) um filtro "Tipo" na lista atual. **Recomendo (i)** (seção 9). Quem vê a aba: hoje as abas só aparecem para quem edita (`CatalogView.vue:54-57`); como a leitura do vigente é aberta, a aba nova aparece para todos.

**D8. Áreas.** **(a) reaproveitar as áreas do catálogo** ou (b) estrutura própria; **um nível só**. **Recomendo (a) e um nível** (seção 9).

**D9. Exportações.** v1/F3: `.bpmn`, SVG e PNG (no navegador), PDF só com texto. PDF com o diagrama fica para depois, por exigir estender o PDF nativo. **Recomendo isso.**

**D10. Ordem e fronteiras.** Aprovar primeiro a ADR e as decisões D1 a D6; o protótipo do Designer já pode andar (briefing entregue); tickets só depois do protótipo aprovado. IA, importação de `.bpmn`, vínculo entre documentos e busca por conteúdo ficam fora da F1.

---

## 8. Proposta para o roadmap e rascunho de ADR

### 8.1 Item de roadmap

**ID: N37.** Conferência: o último cartão N em `roadmap-dados.js` é N36 (limite configurável da API pública); N35 aparece em `DIVERGENCIAS.md` (#3) como número usado no diagnóstico, sem cartão criado; não existe M37 (#19). **N37 está livre**, como você supôs. Quem edita `roadmap-dados.js` é o agente de Produto; não alterei o arquivo.

```js
{id:"N37", titulo:"Fluxos de documentação: desenhar e documentar um processo sem executá-lo", trilha:"Produto", estado:"decisao", dono:"sem dono", dependeDe:[],
 relacionados:["N26","N27","M30","M32","M29","M31","N29","N31","N06","M03","M24","IA-FASE4","DOC.1"],
 decisao:"Aprovar a forma (D1), o acesso (D4), as revisões (D5) e a relação com a Parte 4 (D6); depois o protótipo do Designer.",
 porque:"As áreas ainda não têm onde guardar o desenho oficial do processo, com dono, revisão e aprovação, separado do que o BPM executa.",
 pronto:["Tipo Documentação que nunca gera solicitação, tarefa, integração nem implantação","Editor com Diagrama BPMN, Histórico, Revisões e Controle de acesso, e a paleta completa do bpmn-js","Documentação do fluxo e de cada elemento","Revisões com revisor, aprovação e comentário","Documentos criados e encontrados por área (N31 vale para eles)","Publicado em Btech e IMS"],
 evidencia:{testes:"Análise de viabilidade de 2026-12-18; necessidade [H]; código [C]"},
 proximo:"Sua decisão sobre D1 a D6; em seguida o protótipo do Designer.", origem:"H", esforco:"G"}
```

Sugestão de cartões-filho (estilo `M33.1`): **N37.1** núcleo (M), **N37.2** revisões (M), **N37.3** acesso e saídas (M), **N37.4** entrada e busca (P/M). Cada um só entra na fila com ordem sua.

**Efeito nos itens vizinhos [V]:** N26 e N27 ganham `dependeDe:["N37"]` se a D6 for (ii); M30 e M32 ganham a nota "elementos descritivos também existem no tipo Documentação"; DOC.1 ganha "reservar o número da ADR de documentação".

### 8.2 Rascunho de ADR

A mudança é estrutural (muda a fonte da verdade para um tipo de fluxo), então vale ADR. **Número provisório: 0035.** Hoje há três ADRs 0032 (a da hmg, o login Google na branch `feat/google-workspace-login` e a "entrada de material" do roadmap de IA); as duas últimas precisam de número novo (`DIVERGENCIAS.md` #6 e o cartão DOC.1) [C]. Reservar o número depois do DOC.1.

~~~markdown
# ADR-0035 — Fluxos de documentação (tipo `documentation`)

- **Status:** proposto
- **Relaciona:** ADR-0009 (modelo de definição e subset BPMN), ADR-0024 (edição exclusiva e histórico), ADR-0010 (auditoria),
  ADR-0026 (pacote, comparação e cenários), ADR-0019 (uma instância por organização), ADR-0030 e ADR-0032 (agente de IA)

## Contexto

O produto executa processos. Não há onde guardar o desenho oficial de um processo de trabalho, com dono, revisão e aprovação,
sem executá-lo. O editor limita o diagrama aos 7 elementos que o engine executa, e o `BpmnImporter` recusa o resto e exige um
único processo. As etapas são a fonte da verdade e o XML é gerado, com layout regenerado (ADR-0009).

## Decisão

1. **Tipo de fluxo.** `process_catalog.kind` ∈ {`process` (padrão), `documentation`}, imutável depois de criado. Documento usa
   o mesmo catálogo, as mesmas áreas (N31), arquivar, fixar e ícones.
2. **Nunca executa.** Documento não tem etapas, rotas, formulários, solicitações, tarefas, prazos, integrações, regras de decisão,
   cenários, teste de rascunho nem implantação. `PublishService`, `DraftTestService` e `InstanceService` recusam `kind != process`.
   Nenhuma linha de documento cria `engine_command`.
3. **O XML é a fonte da verdade do documento** (a ADR-0009 continua valendo para `process`). O XML é guardado como o usuário
   desenhou, com posições, depois de validado: bem formado, sem DTD nem entidades, até 2 MB, ids únicos, sem listeners nem
   scripts. Aceita colaboração, vários pools e todos os tipos que o bpmn-js oferece.
4. **Documentação em dois níveis.** Do fluxo (perfil) e de cada elemento. A descrição vai em `bpmn:documentation`; os campos
   estruturados, em tabela por `elementId`.
5. **Versões.** Um rascunho de trabalho por documento (linha de `process_definition_version`, status `draft`, nunca `published`)
   e **revisões** imutáveis e numeradas (XML + documentação + hash), com pedido, decisão (aprovar ou devolver com comentário) e
   vigência. Quem aprova é diferente de quem fechou a revisão.
6. **Reaproveitamento.** Edição exclusiva por aba e histórico por eventos (ADR-0024) com nova área `doc`; auditoria `docflow.*`;
   áreas do catálogo: o documento acompanha a área ao renomear ou excluir.
7. **Acesso.** [definido na D4]. Áreas não concedem acesso.
8. **Fora do tipo:** `.bpmpkg`, API pública e webhooks, busca de solicitações, relatórios operacionais, comparação M03
   (substituída por comparação própria de revisões) e o agente de IA (fase futura).
9. **Limites declarados do bpmn-js:** coreografia e conversação não são suportadas; eventos múltiplos não são oferecidos.

## Consequências

- A ADR-0009 ganha uma nota: vale só para `kind = process`.
- Todo ponto que lista, conta ou inicia fluxo passa a filtrar por tipo; teste de arquitetura contra vazamento.
- O histórico guarda o XML inteiro por evento: salvamentos seguidos são mesclados e há teto de tamanho.
- PDF com diagrama depende de estender o PDF nativo (decisão separada).

## Pendências

D2 (nome), D4 (acesso), D5 (revisões), D6 (relação com N26/N27/M30/M32).
~~~

---

## 9. Organização por área

**Fatos do código [C]:** a área é o texto `process_catalog.category`. A lista vem de uma configuração (`catalog.categories`, `CategoriesSettings`), sem chave estrangeira e sem hierarquia: nomes únicos de até 40 caracteres, "Todas" é só filtro e "Outros" é o resíduo fixo. As áreas **não concedem acesso**: está escrito em `docs/catalogo-areas.md` ("Elas não concedem acesso nem mudam os responsáveis pelas tarefas") e no cabeçalho de `CategoriesSettings` ("sem relação com grupos/raias de execução (autorização)"). O N31 renomeia e exclui áreas em uma transação, com trava na configuração e um `snapshot` que devolve 409 `area_changed` se algo mudou durante a confirmação. O menu lateral lista as áreas (menos "Outros") e cada uma abre o catálogo filtrado (`AppShell.vue:45`, `catalog?category=…`).

### 9.1 Reaproveitar as áreas do catálogo ou criar estrutura própria

| | **(a) Reaproveitar** *(recomendada)* | **(b) Estrutura própria** |
|---|---|---|
| Taxonomia | Uma só: "Compras" é "Compras" nos dois mundos | Duas listas que tendem a divergir |
| Renomear e excluir (N31) | Documentos entram na mesma transação. Só contadores e textos mudam | O N31 precisa ser reescrito ou estendido para a segunda estrutura, com snapshot e auditoria próprios (esforço M) |
| Telas de administração | "Gerenciar áreas" continua único | Dois lugares |
| Liberdade | Documentação pode precisar de áreas que a execução não tem (Governança, Jurídico). Cria-se a área no mesmo lugar; sem custo | Total, inclusive subáreas |
| Acesso por área | Não existe (regra atual mantida) | Poderia existir, mas aí a regra "áreas não concedem acesso" passa a valer só para um dos lados |
| Migração | Nenhuma | Copiar rótulos e criar a configuração nova |

**Recomendo (a).** O motivo decisivo é o N31: com o rótulo copiado como texto em cada registro, qualquer segunda estrutura obriga a repetir toda a lógica atômica de renomear e excluir, ou os documentos "caem" em Outros sem aviso. E a taxonomia única é o que a pessoa espera ao procurar "Compras".

### 9.2 Navegação

- **Aba "Documentação" no catálogo**, ao lado de Publicados e Em construção. Os filtros de **área**, **busca**, **lista|cartões** e **arquivados** são do catálogo e valem para a aba (a área escolhida no menu lateral ou no seletor continua ao trocar de aba). Cada aba tem a sua contagem.
- **Documentos e fluxos executáveis ficam em abas separadas.** "Publicados" significa "aceita solicitações" e "Em construção" significa "tem rascunho de fluxo executável"; documento não cabe em nenhuma das duas. A aba Documentação tem o seu próprio filtro de situação: **Todos · Vigentes · Em elaboração · Em revisão** (um documento com revisão nova em andamento aparece em "Vigentes" e em "Em revisão", como um fluxo publicado com rascunho aparece nas duas abas hoje).
- **Para quem vê:** a leitura do vigente é aberta (D4). Hoje quem não edita fluxos não vê abas [C: `CatalogView.vue:54-57`]; com a aba nova, todos veem "Publicados | Documentação" e quem edita vê as três. A aba padrão continua sendo Publicados (o tour depende disso).
- **Cartão e linha de documento:** nome, área, dono, revisão vigente (ex.: "Rev. 3, aprovada em 12/12"), situação, quem está editando; ação principal "Abrir" (não existe "Iniciar"). Sem número de instâncias.
- **Menu lateral:** as áreas valem para a aba aberta. Alternativa (ii) da D7: item próprio "Documentação de processos" com lista própria; custa uma tela a mais e duplica o filtro de área.
- **Encontrar:** busca por nome, descrição, dono, etiquetas e código na F1; texto dos elementos só na F4 (seção 3.5).

### 9.3 A área controla o acesso?

**Não.** Mantém-se a regra atual: área é rótulo de navegação. O acesso é definido **em cada documento** (D4). Convivem assim:

- A área organiza e filtra; o documento diz quem lê, edita e revisa.
- Opcional, para depois: cada área pode sugerir **padrões** (grupo editor e revisor) que são **copiados na criação** do documento. É cópia, não herança viva: renomear, excluir ou mover documento de área nunca muda o acesso de ninguém.
- "Só quem é da área edita" **não é recomendado.** A área da pessoa vem do diretório (`users.area` e `users.department`, texto livre, do claim `department` do Entra) e nada garante que bata com a lista de áreas do catálogo [C: `Models/User.php`, `config/bpm.php`]. Usar grupos é exato; casar texto de departamento com nome de área, não.

### 9.4 Renomear ou excluir uma área: o que acontece com os documentos

Segue a regra do N31 [C: `CatalogAreas::change`, `docs/catalogo-areas.md`]:

- **Renomear:** atualiza o nome em todos os fluxos e documentos da área, inclusive arquivados, na mesma transação. Versões, revisões, histórico e números ficam intactos. A trilha de auditoria registra quais chaves mudaram.
- **Excluir:** a área com fluxos ou documentos pede **destino** (outra área ou Outros); uma área vazia sai sem destino. Mantém-se ao menos uma área; "Todas" e "Outros" continuam reservados.
- **Concorrência:** o `snapshot` da confirmação passa a incluir os documentos; se alguém cria ou move um documento durante a confirmação, vale o 409 `area_changed` de sempre.
- **Muda na tela e nos contadores** (`CatalogAreas::state`): hoje todo fluxo sem versão publicada e não arquivado conta como "em construção" [C]; documentos entram com contagem própria ("3 fluxos e 2 documentos serão movidos").
- **Revisão guarda a área no momento da aprovação** só para exibir no PDF e no cabeçalho ("Compras, em 12/12"); não é usada para filtrar. Se preferir que o PDF antigo mostre a área atual: [V].
- **Outros:** o texto "Outros reúne fluxos sem área" passa a dizer "fluxos e documentos".

### 9.5 Subáreas

**Recomendo um nível só**, em linha com o catálogo atual.

- **Custo de subáreas [C + I]:** a área é uma lista plana de textos de até 40 caracteres. Hierarquia muda `CategoriesSettings` (de lista para árvore), `CatalogAreas` (renomear e excluir com descendentes, mover filhos, snapshot), o contrato `/admin/catalog/areas`, o menu lateral (árvore), o seletor de área, o diálogo de excluir, a importação de pacote (área desconhecida → Outros), o passo `menu-area-compras` do tour e os testes de N31. Estimo M/G, e a mudança também atinge o catálogo executável, que compartilha a lista.
- **Alternativa mais barata (P/M):** a hierarquia de que se precisa ao documentar (macroprocesso → processo → subprocesso) é uma relação **entre documentos**, não entre áreas. O campo "documento detalhado" do elemento (subprocesso e atividade chamada) liga um documento a outro. A área continua plana.

---

## Anexo A. O que o bpmn-js cobre e o que não cobre

**Versão instalada:** `bpmn-js` 18.31.0 (`apps/web/node_modules/bpmn-js`). As listas abaixo vêm do código instalado (`lib/features/popup-menu/PopupEntries.js`, `palette/PaletteProvider.js`, `context-pad/ContextPadProvider.js`), não de memória.

**Importante para o desenho da tela:** a paleta padrão do bpmn-js é pequena (um início, um intermediário, um fim, um gateway exclusivo, uma tarefa, subprocesso expandido, participante, objeto de dados, repositório de dados, grupo, mais as ferramentas). Os demais tipos chegam pelo **menu "trocar tipo"** e pelo **menu de contexto** (anotação de texto, evento intermediário, fim, gateway). Por isso a proposta é uma **paleta nossa**, agrupada e com nomes em português, como a `TmsaPaletteProvider` já faz para os 7 elementos de hoje.

### Suportado (criável no editor)

| Grupo | Tipos |
|---|---|
| Atividades | Tarefa, tarefa de usuário, manual, de serviço, de envio, de recebimento, de regra de negócio, de script; atividade chamada (call activity); subprocesso (recolhido e expandido); subprocesso ad hoc (recolhido e expandido); transação; subprocesso de evento. Marcadores: laço, multi-instância paralela e sequencial, compensação. O subprocesso recolhido pode abrir em plano próprio (recurso `drilldown`, `lib/features/drilldown`), o que serve a "macroprocesso → processo" dentro de um só documento |
| Eventos de início | Simples, mensagem, temporizador, condicional, sinal; erro, escalonamento e compensação (início de subprocesso de evento); variantes não interruptivas de mensagem, temporizador, condicional, sinal e escalonamento |
| Eventos intermediários (captura) | Mensagem, temporizador, condicional, link, sinal |
| Eventos intermediários (disparo) | Simples, mensagem, escalonamento, link, compensação, sinal |
| Eventos de borda | Mensagem, temporizador, escalonamento, condicional, erro, cancelamento, sinal, compensação; não interruptivas de mensagem, temporizador, escalonamento, condicional e sinal |
| Eventos de fim | Simples, mensagem, escalonamento, erro, cancelamento, compensação, sinal, término |
| Gateways | Exclusivo, paralelo, inclusivo, complexo, baseado em eventos |
| Dados | Objeto de dados (referência), repositório de dados (referência), associação de dados |
| Participantes | Pool expandido, pool recolhido ("vazio", caixa-preta), raias (dividir e inserir acima e abaixo) |
| Ligações | Fluxo de sequência (padrão e condicional), fluxo de mensagem, associação |
| Artefatos | Grupo, anotação de texto |

*Quais combinações são válidas (por exemplo, borda de cancelamento só em transação) são regras do próprio bpmn-js; não repliquei a tabela de regras.*

### O que o bpmn-js não suporta (não prometer)

| Item | Situação | Evidência |
|---|---|---|
| **Coreografia** (tarefa, subcoreografia, call choreography) | **Não suportado** | Nenhuma ocorrência de "Choreograph" em `lib/` do bpmn-js instalado |
| **Conversação** (nó de conversa, subconversa, call conversation, link de conversa) | **Não suportado** | Nenhuma ocorrência de "Conversation" em `lib/` |
| **Evento múltiplo e múltiplo paralelo** | Não são oferecidos na criação nem na troca de tipo | Ausentes de `PopupEntries.js`. Como o bpmn-js desenha um XML importado com eles: **não conferido** |
| **Dado de entrada e de saída** (`DataInput`, `DataOutput`) como elementos | Não criáveis; só objeto e repositório de dados | Ausentes de `PopupEntries.js` |
| **Painel de propriedades** (onde se edita `documentation` e campos) | O bpmn-js não traz; é outro pacote, que não está instalado | `apps/web/package.json` não lista `bpmn-js-properties-panel`. O painel de documentação seria nosso, em Vue/PrimeVue |
| **Layout automático** | Não existe no bpmn-js | O layout automático de hoje é nosso (`BpmnLayout.php`, `layoutAndImport`) e serve ao XML gerado; documento usa só o desenho manual |
| **Validação de esquema BPMN (XSD)** | O bpmn-js lê e escreve; não valida contra o XSD | Validar contra o XSD é a ideia do M31 (Parte 4) |
| **Edição por toque** | Não foi tratada pelo produto abaixo de 760 px | `DiagramTab.vue` só oferece "Editar" a partir de 760 px. Se o bpmn-js suporta toque: **não conferido** |
| **Execução e simulação** | Não é o papel dele | Fora do escopo do tipo |

**Mantém-se a marca d'água do bpmn.io** (licença do bpmn-js): visível e não coberta por outros elementos.

---

## Anexo B. O que li e o que não consegui conferir

**Lido (principais fontes)**

- SPA: `components/editor/DiagramTab.vue`, `components/diagram/{editing,theme,DiagramPalette,DiagramToolbar,DiagramStage}.*`, `views/{FlowEditorView,CatalogView}.vue`, `layouts/AppShell.vue`, `router.ts`, `permissions.ts`, `components/catalog/catalogTabs.ts`, `components/diagram/fixtures/*.bpmn`, `package.json`.
- API: `Flow/{PublishService,VersionService,FlowFactory,FlowCatalogService,CatalogAreas,BpmnImporter,FlowValidator (início),FlowDeletionService,VersionDiff (início),History/{DraftHistory,DraftSnapshot},DraftEditLocks}`, `Http/Controllers/Api/V1/{Definition,Flow,DraftHistory,VersionDiff,Package,Search,ServiceApi,DirectoryPeople,FormPeople}Controller`, `Runtime/{Access,InstanceSearch,InstanceService}`, `Models/{ProcessCatalog,ProcessDefinitionVersion,DefinitionVersionEvent}`, `Settings/Types/CategoriesSettings`, `Packages/Bpmpkg/{PackageFormat,PackageExporter}`, `Ai/AiAgentService (status)`, `Authorization/Permissions`, `config/bpm.php`, `routes/api.php`, migrations de definição, edição exclusiva e histórico, `Reports/ReportDocument`.
- ADRs: 0009, 0024, 0026 (completas); 0030 (índice). Documentos: `docs/catalogo-areas.md`, `docs/acesso/README.md`, `BPM_PROJECT_CONTEXT.md` (trechos), `roadmap-produto/{roadmap-dados.js,DIVERGENCIAS.md,PLANO-DE-ENTREGAS.md}`, `avaliacao-bpmn-roadmap-parte-4/index.html`, `roadmap-ia/index.html` (catálogo DC/DG/QA), documentos de papel de Produto e Designer.
- bpmn-js: o código instalado (palette, popup-menu, replace, context-pad, licença) e a documentação oficial (Context7).

**Não conferido** (e o que faltou)

1. Se o `FlowValidator` inteiro tem outros portões além dos que citei: li o início e a documentação; não li os 45 KB.
2. Quais consultas dos 42 arquivos de `ProcessCatalog` precisam do filtro de tipo: contei os arquivos, não classifiquei um a um.
3. Quais eventos o `WebhookOutbox` publica; se o Carbone aceita imagem; como o editor de texto da Base de conhecimento saneia o conteúdo.
4. Se o backup enumera tabelas; o custo de um papel novo na tela de administração; o efeito da aba nova no tour e nos testes do catálogo.
5. Como o bpmn-js desenha um XML com evento múltiplo; edição por toque; desempenho com diagrama grande.
6. Se a regra da marca d'água do bpmn.io alcança SVG, PNG e PDF exportados.
7. O estado de aprovação da Parte 4: ela não consta em `roadmap-dados.js`, só na página de avaliação; o documento de papel do agente de Produto a lista como aguardando aprovação.
8. **Divergência de documentação (aviso):** o documento de papel do agente de Produto e a memória ainda tratam o N07 como removido; o roadmap atual o dá como feito na v0.37.0 e voltou ao escopo em 2026-12-16. Usei o roadmap.
9. Nenhum teste foi executado (o pedido era só análise). A pilha local responde em `http://localhost:8080/` (HTTP 200, API `UP`), conferida só por requisição.
