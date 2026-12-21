# Inventário técnico SO-LE-ITURA — BPMN 2.0.2 no repositório BPM Btech

**Escopo:** leitura apenas. Nenhum arquivo foi alterado, commitado ou publicado.  
**Contexto do repositório:** branch `hmg`, commit `734af318` (o contexto `BPM_PROJECT_CONTEXT.md` cita commit `5dd7808` / tag `v0.20.0` de 2026-11-14 como referência de análise).  
**Data:** 2026-12-21.  
**Autor:** worker dispatchado (sessão Orca `orca_session_id:64e6b046-ae23-4f6e-a6ef-b1c829d3c81f`, task `task_9c8a91ada332`).

Legenda de status: `conforme` | `parcial` | `nao suportado` | `nao determinado`.

---

## Sumário

O BPM Btech gera BPMN 2.0 executável a partir de etapas/transições modeladas na API Laravel (`BpmnGenerator`), o consome pelo modelador/visualizador `bpmn-js` (frontend Vue) e o executa no motor **Flowable REST 7.2.0** (imagem Docker isolada, rede interna). O subset executável é de **exatamente 7 elementos** (ADR-0009). O XML gerado usa namespaces BPMN padrão mais extensões proprietárias `tmsa:*` e `flowable:*`. A importação de volta (`BpmnImporter`) recusa tudo o que está fora do subset e regenera o layout (posições manuais não são preservadas). A publicação congela o XML com hash SHA-256 e agenda o deploy no engine via outbox. Testes de conformidade/importação executados localmente passaram; os testes de execução ponta-a-pontade contra o Flowable real exigem ambiente dedicado e não foram executados (sem engine disponível).

---

## 1. BIBLIOTECAS BPMN

| Componente | Versão | Licença | Caminho + evidência | Como é usado | Status |
|---|---|---|---|---|---|
| `bpmn-js` | 18.31.0 (instalado exato) | bpmn.io (MIT com condição de manter a marca d'água visível — `LICENSE`, Camunda Services GmbH) | `apps/web/package.json:32` (`"bpmn-js": "^18.31.0"`); `apps/web/node_modules/bpmn-js/package.json:3` (versão instalada 18.31.0) | Modelador de diagrama (aba Diagrama do editor) via `bpmn-js/lib/Modeler` e visualizador runtime via `bpmn-js/lib/NavigatedViewer`. `DiagramTab.vue:114` instancia o Modeler em modo editar; `BpmnViewer.vue:36` instancia o NavigatedViewer em modo visualizar. Paleta restrita a 7 elementos (`editing.ts:5-13`). Regras de conexão e contexto pad restritas (`editing.ts:107`, `ALLOWED_CONTEXT_PAD`, `ALLOWED_REPLACE`). | conforme |
| `bpmn-moddle` | 10.3.1 (instalado exato) | bpmn.io (mesmo mantenedor; sem arquivo `LICENSE` no node_modules; campo `license` ausente do `package.json`) | `apps/web/node_modules/bpmn-moddle/package.json:3` (versão 10.3.1) | Metamodelo BPMN 2.0 usado nos testes de conformidade frontend para ler/exportar XML (`bpmnConformance.spec.ts:11`, `fromXML`/`toXML`). | conforme (uso de teste) |
| `diagram-js` | dependência transitória de `bpmn-js` (versão exata não verificada) | bpmn.io | — | Base de renderização do `bpmn-js` (canvas, regras, palette, context pad). Usado indiretamente por `editing.ts` (`RuleProvider` de `diagram-js`). | nao determinado (versão exata) |
| `@formio/js` | ^5.7.0 | — | `apps/web/package.json:18` | Formulários (não é biblioteca BPMN; citado para separar responsabilidades). | — |

**Observação sobre licenças:** o `BPM.agent.md` (§Stack) fixa `bpmn-js@18.x` com a instrução "manter a marca d'água bpmn.io", coerente com a condição da licença bpmn.io lida em `LICENSE`. Não há pacote PHP do Flowable em `composer.json` da API (o motor é uma imagem Docker separada, não uma dependência Composer).

---

## 2. ENGINE BPMN (Flowable)

| Item | Valor / evidência | Status |
|---|---|---|
| Motor | Flowable REST 7.2.0 | conforme |
| Imagem Docker | `flowable/flowable-rest:7.2.0` (fixada; produção deve fixar digest) | `apps/flowable/Dockerfile:3`, `apps/flowable/README.md:3` | conforme |
| Lógica Btech no engine | Nenhuma (sem lógica customizada; sem Modeler/Admin UI em produção) | `apps/flowable/README.md:3`, `apps/flowable/Dockerfile:1-2` | conforme |
| Rede | Interna apenas; proxy de borda bloqueia `/flowable-rest` | `apps/flowable/README.md:6`, `BPM.agent.md:47` | conforme |
| Actuator | Apenas `health`/`info`, com autenticação, sem detalhes | `apps/flowable/README.md:7`, `Dockerfile:6-7` | conforme |
| Executor async | `FLOWABLE_ASYNC_EXECUTOR_ACTIVATE=true` | `Dockerfile:8` | conforme |
| Configuração da API (cliente) | `apps/api/config/bpm.php:228-237`: `base_url` (`FLOWABLE_REST_URL`, default `http://flowable-rest:8080/flowable-rest`), `username`/`password` (`FLOWABLE_REST_USER/PASSWORD`), timeouts, `external_worker_topic=tmsa-integration`, `external_worker_lock=PT5M`, `outbox_max_attempts=10` | conforme |
| Credencial | Usuário técnico só; identidade do usuário final nunca repassada ao engine | `FlowableRestClient.php:13-14`, `BPM.agent.md:48` | conforme |
| Cliente HTTP | `apps/api/app/Engine/FlowableRestClient.php` — deploy, start, complete/assign/change-state/migrate tarefas, acquire/complete/fail jobs externos, timer jobs, health, versão do engine | conforme |
| Worker de jobs externos | `apps/api/app/Engine/ExternalJobWorker.php` — adquire jobs do tópico `tmsa-integration`, executa operações do catálogo (API/MOCK), conclui/falha jobs com retentativa, nunca chama o Flowable direto num request de usuário | conforme |
| Outbox de comandos | `engine_command_outbox` (`DEPLOY | START | COMPLETE`), `EngineCommandDispatcher.php` dispensa `ProcessEngineCommand` na fila `engine`; reconcilia antes de repetir (ADR-0005) | `BPM.agent.md:49`, `EngineCommandDispatcher.php:12-13` | conforme |
| Nunca DML nas tabelas do Flowable | Bancos `bpm_app` × `flowable` separados | `BPM.agent.md:48` | conforme |

**Versão exata do engine:** `7.2.0` (fixada na imagem). Não há forma de consultar a versão em tempo de execução sem um Flowable rodando (`FlowableRestClient::version()` retorna `null` quando não responde).

---

## 3. FORMATO XML / BPMN

### 3.1 Namespaces
Declarados em `BpmnGenerator.php:21-33`:

| Namespace | Prefixo | Valor | Uso |
|---|---|---|---|
| BPMN 2.0.2 MODEL | (padrão) | `http://www.omg.org/spec/BPMN/20100524/MODEL` | elementos do processo |
| BPMNDI | `bpmndi` | `http://www.omg.org/spec/BPMN/20100524/DI` | diagrama/trocas |
| DC | `dc` | `http://www.omg.org/spec/DD/20100524/DC` | bounds |
| DI | `di` | `http://www.omg.org/spec/DD/20100524/DI` | waypoints |
| XSI | `xsi` | `http://www.w3.org/2001/XMLSchema-instance` | `xsi:type` nas expressões |
| Flowable | `flowable` | `http://flowable.org/bpmn` | extensões do engine |
| Btech | `tmsa` | `https://tmsa.com.br/bpm/schema/1.0` | metadados proprietários |

### 3.2 Extensões proprietárias `tmsa:*`
- `tmsa:stage` (`stageKey`, `formKey`, `formSchemaVersionId`, `actionPlan`, `notifyOnComplete`, `notifyAssignee`, `notifyPolicy`, `notifyOnReassign`) + `tmsa:mailSubject`/`tmsa:mailBody` — `BpmnGenerator.php:180-201`.
- `tmsa:assignment` (regra de atribuição JSON) — `BpmnGenerator.php:203-208`.
- `tmsa:multiApproval` (aprovação múltipla JSON, N11) — `BpmnGenerator.php:212-214`.
- `tmsa:integration` (`operation`) — `BpmnGenerator.php:235-237`.
- `tmsa:callFlow` (chamada de fluxo filha JSON, N12) — `BpmnGenerator.php:240-242`.
- `tmsa:end` (`result`, `notify`) — `BpmnGenerator.php:287-292`.
- `tmsa:condition` (condição de gateway em DSL, JSON dentro de CDATA) — `BpmnGenerator.php:119-123`.
- Atributos `flowable`: `candidateGroups`, `formKey`, `dueDate`, `initiator`, `type=external-worker`, `topic`.

### 3.3 Onde o XML é gerado
- `BpmnGenerator::generate(FlowGraph $g, bool $test = false): string` — `apps/api/app/Flow/BpmnGenerator.php:44-140`. Produz `<definitions>` com `collaboration` (1 participant), `<process isExecutable="true">`, `laneSet`, nós, `sequenceFlow`, e `bpmndi:BPMNDiagram` com DI (layout automático via `BpmnLayout`).
- Rota de exportação/leitura: `GET /api/v1/definitions/{key}/{v}/bpmn` — `DefinitionController.php:269-278`. Rascunho gera na hora; publicada devolve o `bpmn_xml` congelado.
- Frontend: `DiagramTab.vue:113` consome `.../bpmn`; `model.ts:142` (`layoutAndImport`) importa e rearranja o DI; `DiagramTab.vue:268` (`exportXml`) chama `modeler.saveXML`.

### 3.4 Onde o XML é importado
- `BpmnImporter::import(ProcessDefinitionVersion $version, string $xml, User $user): array` — `apps/api/app/Flow/BpmnImporter.php:44-112`. Transacional: deleta transições, recria estágios/rotas, preserva formulários por `element_id`, registra auditoria `version.bpmn_imported`.
- Rota: `POST /api/v1/definitions/{key}/{v}/bpmn/import` — `DefinitionController.php:280-287`.
- Frontend: `DiagramTab.vue:278` (`importXml`) POSTa o XML do modelador (`modeler.saveXML`).

### 3.5 Regras de validação / schemas
- **Não há schema XSD normativo (BPMN20.xsd etc.) versionado no repositório** — licença de redistribuição não verificada. `Bpmn202XsdAndInteropTest.php:22-23, 73-77` (teste documenta a ausência; passou).
- Validação estrutural do importador: XML bem formado, sem DTD/entidades (`BpmnImporter.php:123-142`), exatamente 1 processo, não aceita `flowable:executionListener|taskListener|eventListener`, `b:script`, `flowable:field` (`:160-163`), atributos `flowable:class|expression|delegateExpression|assignee|candidateUsers` proibidos (`:226-230`), exatamente 1 `startEvent`, referências `sourceRef`/`targetRef` resolvem (`:318-326`).
- Validação de publicação: `FlowValidator::validate()` — `apps/api/app/Flow/FlowValidator.php:37-144` (início único, fim, tarefa com responsável+formulário, alcançabilidade, condições DSL, timers/integrações/resultados, consistência de campos, reachability).
- O `BpmnImporter` **não valida contra XSD**; valida só o subset e a estrutura (SUPPORTED list, `:29`).

---

## 4. ELEMENTOS BPMN

### 4.1 O que o editor (bpmn-js) permite criar/editar
A paleta é restrita a exatamente 7 elementos + 4 ferramentas, definidos em `apps/web/src/components/diagram/editing.ts`:

| Elemento | Tipo bpmn-js | Linha editing.ts | No subset executável? |
|---|---|---|---|
| Início | `bpmn:StartEvent` | `:6` | sim |
| Tarefa humana | `bpmn:UserTask` | `:7` | sim |
| Integração (service task) | `bpmn:ServiceTask` | `:8` | sim (external-worker) |
| Decisão | `bpmn:ExclusiveGateway` | `:9` | sim |
| Caminhos paralelos | `bpmn:ParallelGateway` | `:10` | sim |
| Timer | `bpmn:IntermediateCatchEvent` + `bpmn:TimerEventDefinition` | `:11` | sim |
| Fim | `bpmn:EndEvent` | `:12` | sim |

Ferramentas: mão, laço, espaço, ligar etapas (`editing.ts:15-20`). Regras de conexão: nada sai de um Fim, nada chega a um Início (`editing.ts:107`). Nome de raia só entre grupos cadastrados (`editing.ts:127-133`, `TmsaLaneNaming`).

### 4.2 O que o importador preserva / rejeita / transforma
`BpmnImporter.php` (`SUPPORTED` list na `:29`):

**Preservados (dentro do subset):** startEvent, endEvent, userTask, serviceTask, exclusiveGateway, parallelGateway, intermediateCatchEvent (timer), sequenceFlow, laneSet. Formulários preservados por `element_id` (ADR-0009:10). Condições DSL em `tmsa:condition` + `conditionExpression` Flowable. Timers (duração ISO ou `${campo}`). Atribuição `tmsa:assignment`, multi-aprovação `tmsa:multiApproval`, integração `tmsa:integration`, `tmsa:callFlow`, `tmsa:end`. DI (posição x/y) usada só para ordenação visual, não preservada como layout.

**Rejeitados (erro 422 com explicação):** boundaryEvent, subProcess, callActivity, inclusiveGateway, eventBasedGateway, complexGateway, intermediateThrowEvent, scriptTask, message start, timeCycle, condição em expressão livre, 2 processos, DOCTYPE/entidades (testes de recusa em `Bpmn202ConformanceTest.php:264-289` — passaram).

**Descartados em silêncio (sem erro nem aviso):** `standardLoopCharacteristics`, `message`, `messageFlow`, `participant` extra — `Bpmn202ConformanceTest.php:318-334` (GAP-03, passou).

**Transformados:** layout DI é **regenerado** por `BpmnLayout` (posições manuais não preservadas) — GAP-05 (`Bpmn202ConformanceTest.php:355-365`, passou). Round-trip não é idempotente no XML (modelo de e-mail vazio volta materializado com texto padrão) — GAP-07 (`:250-262`, passou). Config de etapa não serializada no BPMN se perde (ex.: `slaUnit`=`hours`, `allowReturn`) — GAP-04 (`:337-352`, passou).

### 4.3 O que o runtime executa
O engine Flowable executa o subset de 7 elementos, mas sua semântica depende de extensões não padrão (`Bpmn202XsdAndInteropTest.php:118-157`, GAP-02):
- Atribuição via `flowable:candidateGroups` (extensão Flowable), não `potentialOwner`/`performer` padrão BPMN.
- `userTask` depende de `flowable:candidateGroups` / `flowable:formKey`.
- `serviceTask` é `flowable:type="external-worker"` + `flowable:topic="tmsa-integration"` (não `operationRef`/`interface` padrão).
- Condições são JUEL/Flowable `${vars:...}`, sem `expressionLanguage` declarado (não é XPath padrão).
- Dados do processo vivem fora do modelo BPMN (sem `ioSpecification`/`dataObject`/`property`).

---

## 5. DIFERENÇAS: desenhado vs XML salvo vs implantado

| Camada | Onde fica | Característica | Status |
|---|---|---|---|
| Diagrama desenhado pelo usuário | estado transient do `bpmn-js` Modeler (memória do navegador); posições manuais | posições livres, edição direta | conforme (edição) |
| XML salvo (rascunho) | `process_definition_version.bpmn_xml` (gerado por `BpmnGenerator`, não o XML bruto do editor) | layout **regenerado** por `BpmnLayout`; posições manuais do editor não entram (GAP-05); `tmsa:*` + `flowable:*` preservados | parcial (perde config não serializada — GAP-04) |
| XML congelado (publicado) | `process_definition_version.bpmn_xml` + `hash` (SHA-256 de `xml + formHashes`) | imutável; alteração = nova versão (clone); `PublishService.php:97-105, 110-114` | conforme |
| Definição implantada no engine | Flowable REST (`service/repository/deployments`, `process-definitions`) | deploy via outbox `DEPLOY` (`EngineCommand::DEPLOY`, `EngineCommandDispatcher.php:12`, `PublishService.php:128-140`); instâncias ficam na versão em que iniciaram; migração N14 existe mas "fora do MVP" de uso (ADR-0009:12) | conformes com ressalva (migração fora do MVP) |

O fluxo é: etapas (fonte de verdade do rascunho) → `BpmnGenerator` gera XML → `BpmnLayout` calcula DI → congelado na publicação com hash → deploy via outbox para o Flowable → engine executa (via worker Laravel para service tasks externas). O importador lê o XML de volta para o rascunho, mas **não** recupera posições manuais nem config não serializada.

---

## 6. TESTES EXISTENTES

### 6.1 Testes executados por este worker (ambiente local, sem Flowable real)

| Teste | Comando | Resultado observado | Escopo |
|---|---|---|---|
| `Bpmn202ConformanceTest` | `php artisan test --filter=Bpmn202ConformanceTest` (em `apps/api`) | **16 passaram, 1376 asserções** (~26 s) | Conformidade BPMN 2.0.2 do XML gerado: namespaces, IDs únicos, referências resolvem, DI para todo nó/fluxo, regras de sequência, ordem de filhos, import/export round-trip, importador rejeita construções não suportadas, GAPs caracterizados (GAP-01..07). |
| `Bpmn202XsdAndInteropTest` | `php artisan test --filter=Bpmn202XsdAndInteropTest` (em `apps/api`) | **5 passaram, 391 asserções** (~4 s) | XSD não empacotado (licença não verificada), XML bem-formed/namespaces, subset == 7 tipos FlowNode, dependência de extensões Flowable/Btech (não portável), leitura por segundo consumidor sem IDs duplicados/referências pendentes. |

Ambos usam SQLite em memória, **não precisam do Flowable real**.

### 6.2 Testes de import/export e round-trip (Feature, sem engine)

- `Bpmn202ConformanceTest::test_aud06_generate_import_generate_round_trip_preserves_semantics` (`:238-248`) — passou.
- `TaskAssignmentTest::test_the_rule_survives_saving_a_new_version_and_the_bpmn_round_trip` (`:349-371`) — verifica `<tmsa:assignment>` sobrevivendo ao round-trip BPMN.
- `DraftTestTest::test_draft_runs_isolated_end_to_end...` (`DraftTestTest.php:66-115`) — usa `FakeFlowable`, testa rascunho isolado, versão publicada intacta.

### 6.3 Testes contra Flowable REAL (Integration — não executados, requerem ambiente dedicado)

- `Po159EndToEndTest` (`apps/api/tests/Integration/Po159EndToEndTest.php`) — cenário ponta-a-ponta do PO 159 contra Flowable REST real: abertura, 05–08 urgente → Comitê → 11, trilhas paralelas, plano de ação, integração com o ERP (worker `ExternalJobWorker`), timer FOB, faturamento, encerramento `end_ok`. Requer `FLOWABLE_IT_URL/USER/PASSWORD`; pula (`markTestSkipped`) sem essas variáveis (`:36-38`). **Não executado** (sem engine disponível; o contexto QA §6 confirma que a suíte Integration é pulada por padrão).
- Outros testes Integration: `For784EndToEndTest`, `For1264EndToEndTest`, `MultiApprovalEndToEndTest`, `CallFlowEndToEndTest`, `InstanceMigrationEndToEndTest`, `DecisionAlcadaEndToEndTest`, `DraftTestEndToEndTest`, `TaskReturnEndToEndTest` — mesmos requisitos de ambiente.

### 6.4 Testes frontend (Vitest)

- `bpmnConformance.spec.ts` (`apps/web/src/components/diagram/bpmnConformance.spec.ts`) — lê 4 fixtures (PO 159, FOR-784, homologação fornecedor, aprovação frete especial) com `bpmn-moddle`, verifica leitura sem avisos, DI para todo nó/fluxo, e exportar/relê preserva ids, tipos, extensões `tmsa:`/`flowable:` e DI. Parte de `npm test` (579 testes passaram segundo QA §6, mas não reexecutado por este worker).
- `layout.spec.ts`, `model.spec.ts`, `theme.spec.ts`, `DocTheme.spec.ts`, `DocCompareView.spec.ts` — usam `bpmn-moddle`/`bpmn-js`.

### 6.5 Comando para executar (canônico, `BPM.agent.md:153-168`)
```bash
# apps/api (Unit + Feature; Integration pula sem FLOWABLE_IT_URL)
php artisan test
# Específico BPMN:
php artisan test --filter=Bpmn202ConformanceTest
php artisan test --filter=Bpmn202XsdAndInteropTest
# Integration (só contra Flowable dedicado):
FLOWABLE_IT_URL=http://... FLOWABLE_IT_USER=... FLOWABLE_IT_PASSWORD=... php artisan test --testsuite=Integration
# apps/web
npm test
```

**Ambiente observado:** Windows, PHP local, sem Docker/Flowable rodando. Testes de execução contra engine real não puderam ser executados (nenhum engine disponível; `FLOWABLE_IT_URL` não definido).

---

## 7. DIFERENÇA MODELADOR (bpmn-js) × RUNTIME (Flowable)

| Dimensão | Modelador bpmn-js (editor Btech) | Runtime Flowable 7.2.0 | Status da diferença |
|---|---|---|---|
| Escopo de elementos | Metamodelo BPMN 2.0.2 completo (~70 tipos, `docPaletteData.ts:2-4`), mas **o editor Btech restringe a 7** (`editing.ts:5-13`) | Executa exatamente o subset de 7 elementos (ADR-0009:9) | o modelador não é um modelador BPMN completo (prova em `Bpmn202XsdAndInteropTest.php:91-116`) |
| Atribuição de tarefa | não modelada visualmente (raia = grupo) | `flowable:candidateGroups` (extensão Flowable) + regra `tmsa:assignment` resolvida pelo Laravel | parcial (não é resourceRole padrão) |
| Formulário | associado visualmente à tarefa humana | `flowable:formKey`; dados vivem fora do modelo BPMN | conforme |
| Condições de gateway | DSL visual no editor, serializada em `tmsa:condition` + `conditionExpression` Flowable (`${vars:...}`) | JUEL/Flowable, sem `expressionLanguage` declarado | não portável a outro engine (GAP-01/GAP-02) |
| Integração | service task com operação do catálogo | `flowable:type=external-worker`, `topic=tmsa-integration`; executado pelo worker Laravel (`ExternalJobWorker`), nunca pelo engine diretamente | conforme (arquitetura outbox) |
| Timer | intermediateCatchEvent com duração/data | executor async do Flowable (`FLOWABLE_ASYNC_EXECUTOR_ACTIVATE=true`) | conforme |
| Scripts/listeners/classes Java | não oferecidos na paleta | recusados pelo importador | nao suportado (por design) |
| Subprocessos / call activity / eventos de borda | não oferecidos na paleta | recusados pelo importador | nao suportado (por design) |
| Layout / posições | arraste livre no bpmn-js | DI regenerado por `BpmnLayout`; posições manuais não preservadas | parcial (GAP-05) |
| Portabilidade | XML lido por `bpmn-moddle` (segundo consumidor, testes passaram) | semântica de execução acoplada a extensões Flowable/Btech | parcial (GAP-02) |

---

## Conclusão do inventário

- **Bibliotecas BPMN:** `bpmn-js` 18.31.0 (licença bpmn.io, com marca d'água obrigatória) e `bpmn-moddle` 10.3.1 (metamodelo, usado em testes). Nenhuma biblioteca BPMN em PHP/Composer (o engine é externo via REST).
- **Engine:** Flowable REST 7.2.0, imagem Docker fixada, rede interna, actuator restrito, executor async ativado, credencial técnica só para Laravel/worker. Config em `apps/api/config/bpm.php:228-237`.
- **XML/BPMN:** namespaces BPMN padrão + extensões `flowable:*` e `tmsa:*`; sem schemas XSD normativos versionados (licença não verificada). Gerado em `BpmnGenerator.php` (rota `GET .../bpmn`, `DefinitionController.php:269`); importado em `BpmnImporter.php` (rota `POST .../bpmn/import`, `DefinitionController.php:280`); layout automático em `BpmnLayout.php`.
- **Elementos:** editor permite exatamente 7 (start, userTask, serviceTask external-worker, exclusiveGateway, parallelGateway, intermediateCatchEvent timer, endEvent). Importador rejeita tudo fora do subset e descarta em silêncio construções padrão não reconhecidas (GAP-03). Runtime executa o subset com dependência de extensões Flowable/Btech (não portável).
- **Diferenças das 3 camadas:** desenho manual (posições livres) → XML salvo (layout regenerado, perde posições e config não serializada — GAP-04/GAP-05) → implantado (congelado com hash, imutável, deploy via outbox; migração entre versões fora do MVP de uso).
- **Testes:** 16 + 5 testes de conformidade/interop executados localmente, todos passaram. Testes de execução ponta-a-ponta contra Flowable real (`Po159EndToEndTest` e outros Integration) não executados por falta de engine dedicado (`FLOWABLE_IT_URL` não definido).

Não foram feitas alterações no repositório.
