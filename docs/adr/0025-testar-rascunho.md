# ADR-0025 — Testar rascunho: execução real e isolada

- **Status:** aceito (2026-11-12)
- **Relaciona:** ADR-0001 (engine), ADR-0005 (outbox), ADR-0009 (subconjunto BPMN), ADR-0012 (e-mail), ADR-0024 (edição exclusiva)

## Contexto

Para saber se um rascunho funciona, era preciso publicá-lo. O usuário pediu para rodar o fluxo ainda em rascunho, de
verdade no Flowable, sem tocar a versão publicada e sem que o teste apareça como solicitação real.

## Decisão

1. **Cópia oculta.** Testar copia o rascunho salvo para uma versão com status `test` (`test_of_version_id` aponta o
   rascunho). Ela repete o número da versão do rascunho; por isso o unique `(catalog_id, version)` passou a valer só
   onde `status <> 'test'`. `ProcessCatalog::versions()` e a busca de versão por número a ignoram.
2. **Implantação própria.** O BPMN da cópia usa o processo `{key}__teste` e o tópico `tmsa-integration-test`, então
   nem a definição publicada nem o worker de integração de produção são tocados. O nome da implantação é
   `{key}:teste:v{N}:{hash12}`, com o mesmo hash de conteúdo da publicação; se o rascunho não mudou, o teste seguinte
   reaproveita a cópia e a implantação. A implantação passa pelo outbox (ADR-0005) como qualquer outra.
3. **Solicitação de teste.** `process_instance.is_test`, numerada `{PREFIXO}-T0003` (sequência por fluxo, sem ano; a
   tela mostra `T-0003`). Fica fora de `/tasks`, grade e métricas de solicitações, relatórios e contadores do
   catálogo (`ProcessInstance::real()`), e só quem criou o teste a vê. Quem testa age em qualquer etapa dela, sem ser do
   grupo, inclusive anexos e plano de ação pelas rotas normais de tarefa; a auditoria registra `actedAsTester`.
4. **Quem testa:** quem pode editar o fluxo (designer ou admin), sem exigir a edição exclusiva. No máximo
   `BPM_DRAFT_TEST_MAX_RUNNING` (3) testes em andamento por pessoa e fluxo.
5. **E-mails.** Nunca saem para os destinatários reais: vão só ao testador, com "[TESTE]" no assunto, links para a tela
   do teste e o destinatário original registrado (`notification_outbox.test_original`).
6. **Integrações.** O AX nunca é chamado no teste. A etapa de integração fica parada (`paused_ax`) mostrando a
   operação, o que seria enviado e as saídas com os padrões do mock; o testador responde (o BPM completa o job no
   motor) ou simula falha. Como o subconjunto BPMN não tem caminho de erro (ADR-0009), a falha simulada reproduz a vida
   real: a solicitação fica parada na etapa. Consultas de formulário (Consulta AX) continuam reais.
7. **Esperas.** "Avançar o tempo" move o timer para executável e executa os jobs da instância pela REST do Flowable.
8. **Fim do teste.** Encerrar, publicar o rascunho, descartá-lo ou excluir o fluxo terminam a instância no motor pela
   REST (`DELETE runtime/process-instances`, nunca DML). Publicar encerra os testes em andamento (ficam legíveis);
   descartar e excluir apagam os testes e as cópias. A retenção (`BPM_DRAFT_TEST_RETENTION_DAYS`, 14) expira o teste e
   apaga a solicitação de teste; 30 dias depois o registro some, com a cópia e a implantação de teste no motor
   (`bpm:draft-tests-cleanup`, diário).
9. **Auditoria:** `draft.test.started`, `draft.test.completed`, `draft.test.stopped`, `draft.test.deleted`.

## Consequências

- A auditoria é append-only: eventos das solicitações de teste permanecem depois da limpeza.
- Anexos de teste perdem o vínculo na limpeza e são removidos pela limpeza de órfãos.
- Responder uma integração adquire jobs do tópico de teste por 10 s; dois testes respondendo no mesmo instante podem
  receber 409 `integration_busy` e tentar de novo.
- O aceite roda na suíte Integration (`DraftTestEndToEndTest`, PO 159 contra Flowable dedicado).
