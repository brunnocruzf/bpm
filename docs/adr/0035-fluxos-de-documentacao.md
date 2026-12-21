# ADR-0035 — Fluxos de documentação (tipo `documentation`)

- **Status:** aceito (2026-12-18); Back-end 1 em implementação local, Back-end 2 pendente
- **Relaciona:** ADR-0009 (modelo de definição e subset BPMN), ADR-0024 (edição exclusiva e histórico), ADR-0010 (auditoria), ADR-0019 (uma instância por organização), ADR-0026 (pacotes), ADR-0030 (agente de IA)

## Contexto

O produto executa processos, mas não tinha onde guardar o desenho oficial de um processo de trabalho sem criar uma definição executável. No fluxo executável, as etapas são a fonte da verdade, o XML é gerado e o `BpmnImporter` aceita só o subset implantado no Flowable. A documentação precisa preservar o desenho feito no bpmn-js, inclusive colaboração, vários pools, raias e os demais tipos BPMN que não são executados pelo produto.

As decisões D1 a D10 foram registradas nos tickets N37 de 2026-12-18: tipo no catálogo com módulo próprio (a2), descrição no XML e campos estruturados em tabela, áreas compartilhadas, edição exclusiva e histórico, um revisor com autor diferente do aprovador no Back-end 2, e exportação do diagrama no navegador.

## Decisão

1. **Dois tipos no mesmo catálogo.** `process_catalog.kind` é `process` (padrão) ou `documentation`, imutável depois da criação, com índice `(kind, category)`. `instance_prefix` aceita nulo para documentos. `ProcessCatalog::regular()` significa somente fluxo executável; `documents()`, somente documentação; `listed()` serve ao que compartilha os dois, como Áreas.
2. **Documento nunca executa.** Não tem etapas, rotas, formulários, solicitações, tarefas, prazos, integrações, regras de decisão, cenários, teste de rascunho, pacote `.bpmpkg`, implantação nem linha publicada. Publicação, teste, abertura de solicitação e exportação de pacote recusam o tipo com `flow_is_documentation`. As rotas de um tipo não abrem a chave do outro.
3. **XML preservado e validado por regras próprias.** O rascunho guarda o BPMN como desenhado, inclusive o layout. O `BpmnImporter` e o `FlowValidator` do executável não rodam. `FlowDocXml` exige XML bem formado, recusa DTD/entidades, listeners, scripts, ids repetidos e conteúdo acima de 2 MB; aceita colaboração, vários pools e todos os tipos documentáveis do bpmn-js.
4. **Documentação em dois níveis.** O perfil fica em `flow_doc_profile`. Os campos estruturados por elemento ficam em `flow_doc_element`. A descrição fica em `bpmn:documentation` e é espelhada na linha do elemento; anotação de texto usa `bpmn:text` e não vira documentação estruturada. Todo texto de entrada é simples, sem HTML.
5. **Um rascunho, sem publicação.** Cada documento tem uma linha `process_definition_version` v1 em `draft`, com o XML vivo em `bpmn_xml`. `lock_version` é o token `draftVersion` da concorrência. Revisões imutáveis, vigência, aprovador e decisões são o Back-end 2 e não reutilizam `status = published` nem o outbox.
6. **Bloquear revisão não é bloquear salvamento.** O validador separa `blockers` (objetivo, escopo, dono, descrição e responsável das atividades) de `warnings` (sem nome, sem ligação, saída sem rótulo, gateway sem critério e documentação órfã). Responsável herdado da raia conta. Só a forma e a segurança do XML recusam salvar.
7. **Edição e histórico compartilhados, com estratégia por tipo.** `DraftEditLocks` vale igual, inclusive os erros 423 e `X-Edit-Session`. O retrato do documento usa `diagram`, `flowdoc` e `element:<id>`; eventos ficam nas áreas `diagram`, `doc` e `elems`, com fusão de dez minutos por entidade. Desfazer, refazer e voltar a um ponto restauram XML e documentação juntos. Órfãs preservam os dados quando o elemento sai do desenho e só saem por descarte explícito nesta fatia ou ao fechar revisão no Back-end 2.
8. **Catálogo e áreas compartilhados.** Documentos usam `/doc-flows`, fixar, arquivar e os mesmos ícones. Nome, área, ícone e resumo mudam na hora, fora do rascunho e do histórico, com auditoria `docflow.*`. Renomear ou excluir uma área move fluxos e documentos na mesma transação, sem mudar versões, revisões ou histórico.
9. **Isolamento das demais superfícies.** Catálogo de processos e de instâncias, busca de solicitações, relatórios, pacotes, seletor de fluxo chamado, agente de IA e contas de serviço filtram `kind = process`. Documento não entra na API pública nem em webhooks nesta fase.
10. **Exportações e fases seguintes.** `.bpmn`, SVG e PNG saem no navegador; PDF só com texto fica para a fase de exportações. Revisões, aprovação, comparação e acesso por documento ficam no Back-end 2. IA e importação de BPMN ficam fora da F1.

## Consequências

- A ADR-0009 continua valendo para `kind = process`; ela não limita os tipos BPMN aceitos em `documentation`.
- Toda consulta nova de catálogo precisa escolher explicitamente o escopo `regular`, `documents` ou `listed`. A cobertura de regressão inclui vazamento entre os catálogos e a ausência de comandos no engine.
- O histórico pode guardar até 2 MB de XML por evento de diagrama; a fusão de salvamentos limita entradas consecutivas, e a limpeza de carimbos antigos segue sendo necessária.
- `flow_doc_profile` e `flow_doc_element` ficam no mesmo banco `bpm_app`. O agente de Backup confirmou em 2026-12-18 que o dump completo e a restauração já incluem as duas tabelas, sem alteração de escopo.
- A reversão da migration de `kind` não apaga documentos nem os transforma em fluxos executáveis: ela falha explicitamente enquanto houver documentos.

## Pendências

- Back-end 2: revisões numeradas, vigência, aprovação/devolução, comparação, acesso por documento, PDF e avisos.
- Revisão dos textos da API pela Designer e validação integrada com o Front-end e QA.
