# Auditoria técnica de conformidade — BPMN 2.0.2 (OMG)

**Produto:** BPM Btech  
**Repositório:** `C:\projetos\bpmn`, branch `hmg`, commit `734af318` (referência de análise: tag `v0.20.0`, 2026-11-14, commit `5dd7808`, conforme `BPM_PROJECT_CONTEXT.md §1`)  
**Data da auditoria:** 2026-12-21  
**Autor:** Produto, Negócio e BPM (agente Orca)  
**Escopo:** leitura apenas. Nenhum arquivo alterado, commitado ou publicado.  
**Fonte normativa consultada:** OMG BPMN 2.0.2, formal/13-12-09, janeiro 2014 — https://www.omg.org/spec/BPMN/2.0.2/ (PDF em https://www.omg.org/spec/BPMN/2.0.2/PDF; não baixado nem republicado — licença não verificada, conforme restrição #4 do prompt de execução).  
**Inventário técnico de suporte:** `RELATORIO_TECNICO_BPMN.md` (raiz do repositório), produzido em leitura apenas em 2026-12-21.

Legenda de confiança (SOUL.md §5): **[C]** confirmado em fonte do projeto | **[I]** inferido de fontes | **[V]** a validar.

---

## 1. Veredito e escopo exato avaliado

### Veredito global: Conformidade parcial / baseado em BPMN 2.0.2

O BPM Btech é **baseado em BPMN 2.0.2** com suporte delimitado. Não atinge a categoria "conformidade técnica delimitada verificada" porque:
- não há schema XSD normativo versionado no repositório (licença de redistribuição não verificada);
- a semântica de execução depende de extensões proprietárias `tmsa:*` e `flowable:*` (não portável a outro engine);
- o importador descarta em silêncio construções padrão BPMN não reconhecidas (`standardLoopCharacteristics`, `message`, `messageFlow`, `participant` extra) — GAP-03;
- os testes de execução ponta-a-ponta contra o Flowable real não foram executados (sem engine dedicado; `FLOWABLE_IT_URL` não definido).

Não há **nenhuma certificação oficial OMG demonstrada**. Não há autorização formal da OMG para uso de marca, logo ou designação de certificação. Alegação máxima permitida (sujeita a aprovação técnica + jurídica da Btech): "Compatibilidade técnica BPMN 2.0.2 verificada — escopo: [classe]; auditoria interna [data]". Ver seção 9.

### Escopo exato avaliado (componentes)

| Componente | Versão | Fonte | Julgado |
|---|---|---|---|
| Modelador visual (bpmn-js) | 18.31.0 | `apps/web/package.json:32`; `node_modules/bpmn-js/package.json:3` | conforme |
| Metamodelo (bpmn-moddle) | 10.3.1 | `node_modules/bpmn-moddle/package.json:3` (uso só em testes) | conforme (teste) |
| Engine BPMN (Flowable REST) | 7.2.0 | `apps/flowable/Dockerfile:3`; `apps/flowable/README.md:3` | conforme (config) |
| Backend (Laravel) | 13 | `BPM_PROJECT_CONTEXT.md §8` | — |
| Frontend (Vue 3 + PrimeVue) | — | `apps/web/README.md` | — |

### Classes de conformidade da BPMN 2.0.2 (seção 2 da norma) — aplicabilidade

| Classe | Aplicável? | Justificativa | Componente avaliado |
|---|---|---|---|
| Process Modeling Conformance | **Sim** [I] | O produto gera, importa, exporta e armazena BPMN XML (`BpmnGenerator`, `BpmnImporter`, `BpmnLayout`). | `BpmnGenerator.php`, `BpmnImporter.php`, `bpmn-js` |
| Process Execution Conformance | **Sim** [I] | O engine Flowable executa definições BPMN implantadas via outbox. | Flowable REST 7.2.0, `FlowableRestClient`, `ExternalJobWorker` |
| BPEL Process Execution Conformance | Não [I] | O produto não fornece capacidade BPEL. | — |
| Choreography Modeling Conformance | Não [I] | O produto não modela coreografia entre participantes (usa `collaboration` com 1 participant; `messageFlow` descartado). | — |

Fundamento: a especificação BPMN 2.0.2 (seção 2 Conformance) define essas quatro classes; o produto não declara BPEL nem choreography, portanto não são avaliados. [I] — não li a seção 2 na íntegra (PDF não acessível pelo webfetch); a classificação de aplicabilidade é inferida das capacidades efetivas presentes no inventário.

---

## 2. Versões exatas do modelador, engine e bibliotecas

- **bpmn-js:** 18.31.0 (instalado exato), licença bpmn.io (MIT com condição de manter a marca d'água visível — `LICENSE`, Camunda Services GmbH). Usado em `DiagramTab.vue:114` (Modeler, modo editar) e `BpmnViewer.vue:36` (NavigatedViewer, modo visualizar). Paleta restrita a 7 elementos (`editing.ts:5-13`).
- **bpmn-moddle:** 10.3.1, licença não declarada no `package.json` nem arquivo `LICENSE` no node_modules (mesmo mantenedor bpmn.io; inferido). Usado só em testes de conformidade frontend (`bpmnConformance.spec.ts:11`).
- **Flowable REST:** 7.2.0, imagem `flowable/flowable-rest:7.2.0` fixada (`apps/flowable/Dockerfile:3`). Nenhuma lógica Btech no engine. Executor async ativado (`FLOWABLE_ASYNC_EXECUTOR_ACTIVATE=true`). Config do cliente Laravel em `apps/api/config/bpm.php:228-237`.
- **Nenhum pacote PHP do Flowable** em `composer.json` da API (o motor é imagem Docker separada via REST).

---

## 3. Matriz de rastreabilidade normativa

Derivada da especificação BPMN 2.0.2 (seção 2 Conformance e capítulos de elementos/ semântica de execução). [I] — seções da norma citadas de conhecimento da norma, não lidas diretamente do PDF neste ciclo.

| # | Requisito normativo (BPMN 2.0.2) | Seção da norma (ref.) | Componente produto | Evidência (arquivo:linha) | Status | Observação |
|---|---|---|---|---|---|---|
| M1 | `definitions` com namespaces BPMN 2.0.2 (`20100524/MODEL`) | 2 Conformance / metamodelo | `BpmnGenerator` | `BpmnGenerator.php:21-33` | conforme | 6 namespaces declarados (MODEL, BPMNDI, DC, DI, XSI, flowable, tmsa) |
| M2 | `<process isExecutable="true">` | metamodelo | `BpmnGenerator` | `BpmnGenerator.php:78` (resumo) | conforme | processo executável |
| M3 | Exatamente 1 `startEvent` | metamodelo / validação | `BpmnImporter` | `BpmnImporter.php:160-163` | conforme | importador exige 1 startEvent |
| M4 | Pelo menos 1 `endEvent` | metamodelo / validação | `FlowValidator` | `FlowValidator.php:37-144` | conforme | validação de publicação exige fim |
| M5 | `laneSet` / `lane` para raias | metamodelo | `BpmnGenerator` | `BpmnGenerator.php:78`; `editing.ts:127-133` | conforme | raias = grupos cadastrados |
| M6 | `userTask` com atribuição (grupo/regra) | semântica execução | `tmsa:assignment` + `flowable:candidateGroups` | `BpmnGenerator.php:203-208`; ADR-0009:9 | parcial | `candidateGroups` é extensão Flowable, não `potentialOwner` padrão |
| M7 | `exclusiveGateway` com condições e caminho default | semântica execução | DSL whitelist + `tmsa:condition` | `BpmnGenerator.php:119-123`; ADR-0009:9 | parcial | condições `${vars:...}` JUEL/Flowable, sem `expressionLanguage` declarado |
| M8 | `parallelGateway` (divisão/sincronização) | semântica execução | `BpmnGenerator` | `BpmnGenerator.php`; ADR-0009:9 | conforme | no subset executável |
| M9 | `serviceTask` / `external-worker` com operação | semântica execução | `flowable:type=external-worker`, `topic=tmsa-integration` | `BpmnGenerator.php:235-237`; `ExternalJobWorker.php` | conforme | não é `operationRef`/`interface` padrão |
| M10 | `intermediateCatchEvent` timer (duração ISO / data de campo) | semântica execução | timer no `BpmnGenerator`; executor async Flowable | `BpmnGenerator.php`; `Dockerfile:8` | conforme | duração ISO ou `${campo}` |
| M11 | `endEvent` com resultado de negócio (opcional terminate) | semântica execução | `tmsa:end` (`result`, `notify`) | `BpmnGenerator.php:287-292` | conforme | |
| M12 | BPMN DI: shapes, edges, bounds, waypoints, IDs | metamodelo DI | `BpmnLayout` | `BpmnLayout.php` (resumo inventário) | parcial | layout regenerado; posições manuais não preservadas (GAP-05) |
| M13 | Serialização XML sem DTD/entidades externas (XXE seguro) | segurança / boas prática | `BpmnImporter` | `BpmnImporter.php:123-142` | conforme | rejeita DOCTYPE/entidades |
| M14 | IDs únicos, referências `sourceRef`/`targetRef` resolvem | metamodelo | `BpmnImporter` | `BpmnImporter.php:318-326` | conforme | |
| M15 | Round-trip import → persistência → export preserva semântica | interoperabilidade | `BpmnImporter` + `BpmnGenerator` | `Bpmn202ConformanceTest.php:238-248` | parcial | passou; mas perde config não serializada (GAP-04) e layout (GAP-05) |
| M16 | Rejeição explicativa de construções não suportadas (não descarte silencioso) | boas prática / conformidade | `BpmnImporter` | `BpmnImporter.php:160-230`; testes `:264-289` | parcial | rejeita com erro 422 algumas; descarta em silêncio `standardLoopCharacteristics`, `message`, `messageFlow`, `participant` extra (GAP-03) |
| M17 | Validação contra schema normativo (XSD) | 2 Conformance | — | — | não testado | não há XSD normativo versionado no repositório (licença não verificada); `Bpmn202XsdAndInteropTest.php:22-23` documenta a ausência |
| M18 | Interoperabilidade com segundo consumidor compatível | 2 Conformance (portabilidade) | `bpmn-moddle` (teste) | `Bpmn202XsdAndInteropTest.php:91-116` | parcial | lido sem erros por bpmn-moddle; semântica de execução acoplada a Flowable/Btech (GAP-02) |
| M19 | Diferença modelador × runtime documentada | — | editor vs engine | `RELATORIO_TECNICO_BPMN.md §7` | conforme | modelador não é BPMN completo (7 elementos); runtime executa subset com extensões |
| M20 | Hash/imutabilidade da versão publicada | produto (não norma) | `PublishService` | `PublishService.php:97-105, 110-114` | conforme | BPMN + hashes de formulários congelados |

**Denominador transparente:** 20 requisitos normativos mapeados.  
- Conforme: M1, M3, M4, M5, M8, M9, M10, M11, M13, M14, M19, M20 = 12  
- Parcial: M2 (processo executável com extensões), M6, M7, M12, M15, M16, M18 = 7  
- Não testado: M17 = 1  
- Não aplicável (fora do produto): BPEL e Choreography classes inteiras.

Percentuais (apenas se denominador explícito): 12/20 conforme (60%), 7/20 parcial (35%), 1/20 não testado (5%). [I] — denominador é a matriz acima, construída a partir do inventário; não é uma afirmação da norma.

---

## 4. Testes executados, ambiente e resultados reais

| Teste | Comando | Escopo | Resultado observado |
|---|---|---|---|
| `Bpmn202ConformanceTest` | `php artisan test --filter=Bpmn202ConformanceTest` (apps/api) | Conformidade BPMN 2.0.2 do XML: namespaces, IDs únicos, referências, DI, regras de sequência, ordem de filhos, round-trip, rejeição de construções não suportadas, GAP-01..07 | **16 passaram, 1376 asserções** (~26 s) |
| `Bpmn202XsdAndInteropTest` | `php artisan test --filter=Bpmn202XsdAndInteropTest` (apps/api) | XSD não empacotado, well-formed/namespaces, subset == 7 tipos FlowNode, dependência de extensões Flowable/Btech, leitura por segundo consumidor | **5 passaram, 391 asserções** (~4 s) |
| `TaskAssignmentTest` (round-trip `tmsa:assignment`) | Feature, apps/api | `tmsa:assignment` sobrevive ao round-trip BPMN | não reexecutado pelo worker (citado no inventário) |
| `DraftTestTest` (rascunho isolado) | Feature, apps/api, `FakeFlowable` | rascunho isolado, versão publicada intacta | não reexecutado pelo worker (citado no inventário) |
| `bpmnConformance.spec.ts` | `npm test` (apps/web) | 4 fixtures (PO 159, FOR-784, homologação fornecedor, aprovação frete especial) com bpmn-moddle | 579 testes passaram segundo QA §6 (não reexecutado por este worker) |
| Testes Integration vs Flowable REAL | `FLOWABLE_IT_URL/USER/PASSWORD php artisan test --testsuite=Integration` | PO 159 end-to-end, FOR-784, FOR-1264, multi-aprovação, call flow, migração, decisão alçada, retorno de tarefa | **não executados** — sem engine dedicado (`FLOWABLE_IT_URL` não definido); pulam por padrão |

Ambiente observado: Windows, PHP local, sem Docker/Flowable rodando. Testes de execução contra engine real não puderam ser executados.

---

## 5. Lacunas (GAP) identificadas no inventário

| GAP | Descrição | Severidade | Impacto | Componente | Seção norma (ref.) |
|---|---|---|---|---|---|
| GAP-01 | Condições de gateway em DSL `${vars:...}` (JUEL/Flowable), não portável a outro engine | alta | execução / interoperabilidade | `BpmnGenerator.php:119-123` | semântica execução [I] |
| GAP-02 | Semântica de execução acoplada a extensões Flowable/Btech (`candidateGroups`, `external-worker`, `tmsa:*`) | alta | execução / portabilidade | `FlowableRestClient`, `ExternalJobWorker` | semântica execução [I] |
| GAP-03 | Descarte silencioso de construções padrão não reconhecidas (`standardLoopCharacteristics`, `message`, `messageFlow`, `participant` extra) | média | import/export / round-trip | `BpmnImporter.php`; `Bpmn202ConformanceTest.php:318-334` | boas prática [I] |
| GAP-04 | Config de etapa não serializada no BPMN se perde (`slaUnit=hours`, `allowReturn`) | média | round-trip | `BpmnGenerator` / `BpmnImporter` | round-trip [I] |
| GAP-05 | Layout DI regenerado; posições manuais do editor não preservadas | média | BPMN DI | `BpmnLayout`; `Bpmn202ConformanceTest.php:355-365` | metamodelo DI [I] |
| GAP-06 | Não há schema XSD normativo (BPMN20.xsd etc.) versionado no repositório | baixa | validação estrutural | — | 2 Conformance [I] |
| GAP-07 | Round-trip não idempotente no XML (modelo de e-mail vazio materializado com texto padrão) | baixa | round-trip | `Bpmn202ConformanceTest.php:250-262` | round-trip [I] |

---

## 6. Gate objetivo (conclusão)

O produto **não passa** o gate de "conformidade técnica delimitada verificada" por causa de GAP-01, GAP-02 (execução dependente de extensões não portáveis), GAP-03 (descarte silencioso) e M17 (não há XSD normativo versionado), além de testes de execução contra Flowable real não executados.

**Categoria aplicável:** Conformidade parcial / baseado em BPMN 2.0.2.  
**Não exibir selo de conformidade.** Apresentar lista das lacunas (seção 5).

---

## 7. Selo de interface (implementação condicional)

Não aplicável nesta auditoria: o gate não foi aprovado (categoria = conformidade parcial). Nenhum selo positivo será inserido.

Texto máximo permitido sem autorização de marca oficial (sujeito a aprovação da Btech), se futuramente o gate passar:  
"Compatibilidade técnica BPMN 2.0.2 verificada — Escopo: [classe de conformidade e componentes avaliados]. Auditoria interna: [data]. Consulte o relatório técnico."  
Com tooltip/link para o relatório completo e aviso visível de que se trata de validação técnica interna, não certificação nem endosso OMG. Sem logo OMG, selo com aparência oficial, marca registrada ou layout que implique chancela.

---

## 8. Autorização formal de certificação OMG

**Nenhuma certificação oficial OMG foi demonstrada.** Não há prova documental de autorização formal da OMG para uso de marca/logo/designação de certificação para este produto/versão. Uso de Flowable, bpmn-js, XML BPMN, schemas XSD ou aprovação nesta auditoria interna **não** implica certificação OMG.

Referência do programa de certificação OMG (OCEB): http://www.omg.org/oceb-2/ (informativo, não se aplica a este produto).

---

## 9. Referência normativa e caminho da especificação

- **Especificação oficial (normativa):** OMG BPMN 2.0.2, formal/13-12-09, janeiro 2014 — https://www.omg.org/spec/BPMN/2.0.2/ ; PDF em https://www.omg.org/spec/BPMN/2.0.2/PDF (não baixado: licença de redistribuição não verificada).
- **Documentos normativos legíveis por máquina:** BPMN20.xsd, BPMNDI.xsd, DC.xsd, DI.xsd, Semantic.xsd em https://www.omg.org/spec/BPMN/20100501/ (XSD BPMN20 lida parcialmente neste ciclo; confirma namespace `20100524/MODEL`).
- **Caminho documental no repositório:** `docs/standards/README.md` (criado nesta auditoria) — título, versão, URL oficial, data de acesso, instrução para obter a cópia diretamente da OMG.
- **Relatório interno:** `docs/compliance/BPMN_2.0.2_AUDIT_REPORT.md` (este arquivo), identificado como auditoria técnica interna. Não é um "certificado.pdf" nem emitido pela OMG.

---

## 10. Plano de correções (gaps)

Ver `docs/compliance/BPMN_2.0.2_GAP_PLAN.md` (criado nesta auditoria). Resumo:
- Bloqueadoras para a claim pretendida: GAP-01, GAP-02, GAP-03, M17 (sem XSD), testes de execução contra Flowable real não executados.
- Fases: (1) versionar XSD normativo (se licença permitir) ou documentar ausência; (2) tratar descarte silencioso com erro explicativo; (3) documentar dependência de extensões Flowable/Btech e limitar claim ao subset; (4) executar testes Integration contra Flowable dedicado; (5) reauditar.

Não alterar semântica de processos existentes sem migração/versionamento (ADR-0009:12 — migração fora do MVP de uso).

---

## 11. Aprovações pendentes

- Revisão técnica responsável (Dev Back-end / arquiteto) — para confirmar escopo e componentes avaliados.
- Revisão jurídica/marca — para confirmar ausência de alegação de certificação OMG e validar texto do selo (se futuramente aplicável).
- Usuário — para aprovar eventual inserção de selo de interface e a categoria declarada ("conformidade parcial / baseado em BPMN 2.0.2").

---

## 12. Próximos passos

1. Revisar e aprovar este relatório com o responsável técnico e jurídico/marca.
2. Criar/aprovar `docs/compliance/BPMN_2.0.2_GAP_PLAN.md` com owners e esforços (P/M/G).
3. Decidir com o usuário se insere selo de interface (somente se o gate passar futuramente e houver aprovação técnica + jurídica).
4. Atualizar `BPM_PROJECT_CONTEXT.md` registrando esta auditoria (fonte: este relatório; data 2026-12-21).
5. Executar testes Integration contra Flowable dedicado para completar evidências de execução.

---

**Fim do relatório.** Nenhuma alegação de "certificado pela OMG", "OMG certified" ou uso de logo oficial aparece neste documento.
