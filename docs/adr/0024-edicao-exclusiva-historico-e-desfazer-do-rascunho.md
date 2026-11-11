# ADR-0024 — Edição exclusiva do rascunho, histórico e desfazer

- **Status:** aceito (fase A: edição exclusiva; fase B: histórico, desfazer e voltar a um ponto)
- **Relaciona:** ADR-0009 (modelo de definição), ADR-0010 (auditoria)

## Contexto

Dois designers podiam editar o mesmo rascunho de fluxo ao mesmo tempo. Só havia a trava otimista (`lock_version`), que
avisa tarde e por erro. Também não havia como saber quem mudou o quê nem como voltar atrás. O desenho das telas foi
aprovado em 2026-11-11.

## Decisão (fase A)

1. **Uma aba por rascunho.** A edição é da **aba**, não só do usuário: o SPA gera um `sessionId` por aba e o manda em
   `X-Edit-Session`. A mesma pessoa em duas abas vê a segunda como "editando em outra aba". A tabela
   `draft_edit_lock` tem no máximo uma linha por rascunho (`definition_version_id` é a chave). Versão publicada não tem
   edição (`edit` nulo).
2. **Tomar e liberar.** `POST .../edit-lock` toma (idempotente para a mesma aba), `DELETE .../edit-lock` e
   `POST .../edit-lock/release` liberam, `GET .../edit-lock` só lê. Criar o rascunho com `sessionId` já devolve a
   edição. Publicar e descartar encerram a edição. A leitura do rascunho nunca é bloqueada.
3. **Assumir (`takeover: true`).** A mesma pessoa assume a própria outra aba. Assumir a edição de outra pessoa exige
   `processes.manage` **e** papel de edição (designer ou admin); sem isso, 403 `takeover_forbidden`. Quem perdeu a
   edição descobre no próximo `renew` ou na próxima alteração.
4. **Alterar exige a edição.** Etapas, rotas, ordem, formulários, importação de BPMN, descarte e publicação conferem a
   edição pelo `X-Edit-Session`. Erros, todos 423 com o `EditState` em `edit`:
   - `edit_lock_required`: o rascunho está livre; é preciso tomar a edição antes;
   - `draft_locked`: outra pessoa ou aba está com a edição;
   - `edit_lock_lost`: a edição desta aba foi assumida (a linha guarda `previous_session_id`).

   Quem só publica (papel de publicação sem edição) age em rascunho livre; ocupado, 423. A validação só exige a edição de
   quem pode editar. A trava otimista (`lockVersion`) continua valendo.
5. **Expiração por inatividade.** Só o `renew` conta como atividade; ler não renova. O prazo é
   `BPM_DRAFT_EDIT_IDLE_MINUTES` (15). A expiração é preguiçosa: vencido vale como livre. O comando
   `bpm:draft-locks-expire` (a cada minuto) limpa e audita. `renew` sem edição vigente e com o rascunho livre retoma a
   edição.
6. **Fora da trava:** `PATCH /flows/{key}` (nome, categoria, descrição, prefixo e grupos iniciadores). São do catálogo,
   valem na hora e não são parte da versão rascunho; continuam só na auditoria `flow.updated`.
7. **Catálogo.** Cada item de `GET /catalog/processes` (e `flow` em `GET /flows/{key}`) traz `draftEditor`
   (`{id, name, since, mine}` ou nulo) para quem lê definições.
8. **Auditoria (ADR-0010):** `draft.edit_acquired`, `draft.edit_released`, `draft.edit_taken_over` (com quem perdeu) e
   `draft.edit_expired`. Sem dados sensíveis.

## Decisão (fase B: histórico, desfazer e voltar a um ponto)

1. **Evento por alteração.** Toda alteração do rascunho grava uma linha em `definition_version_event`, na mesma
   transação. A linha guarda `seq` por versão, autor, área (`stage`, `form`, `diagram`, `edit`, `history`), tipo, o
   resumo em português e `touches` (as entidades tocadas). Guarda também `before` e `after`, só com o que mudou.
   As entidades endereçáveis são `stage:<chave>`, `form:<chave>`, `transition:<elementId>` e `order`. Uma alteração
   que não muda nada não grava evento.
2. **Registros informativos.** Assumir, liberar, expirar, criar o rascunho e publicar entram na área `edit`. Esses
   registros não têm antes e depois e nunca se desfazem.
3. **Desfazer é um evento novo.** Desfazer aplica o `before` do alvo e grava `history/undo`. Desfazer um desfazer é o
   Refazer (`history/redo`). Nada é apagado. `undone_by_event_id` é recalculado a cada desfazer ou volta.
4. **Conflito.** Uma alteração não se desfaz sozinha se uma alteração posterior, ainda ativa, toca uma entidade em
   comum. Nesse caso a API devolve 409 `undo_conflict` com `blockedBy`.
5. **Voltar a um ponto.** A API desfaz, em ordem inversa, tudo o que mudou o estado depois do ponto, de qualquer
   pessoa, inclusive desfazer e refazer. Tudo roda numa transação só e grava um evento `history/restore`, que lista
   as alterações revertidas. Esse evento não se desfaz: para sair dele, volta-se a outro ponto.
6. **Textos.** O servidor compõe a frase inteira, com os nomes de etapas e campos, sem horário. A tela insere a hora,
   no fuso de quem lê, a partir de `at`, `reverts.at` e `restoredTo.at`.
7. **Vida do histórico.** O histórico fica com a versão. Some quando o rascunho é descartado (cascade) e continua
   legível, só para leitura, depois da publicação. Rascunhos anteriores a esta entrega só têm histórico a partir dela.
8. **Auditoria:** `draft.change_undone` e `draft.restored_to_point`.

## Consequências

- Um publicador que também edita precisa que o designer saia do editor (ou a edição expire) antes de publicar, a menos
  que administre processos e assuma.
- O fechamento da aba chama `edit-lock/release` com `fetch keepalive` (o `sendBeacon` não leva `Authorization`); sem
  isso a edição só volta a ficar livre em até 15 minutos.
- Os testes de rascunho tomam a edição com o auxiliar `takeEdit()` do `TestCase`.
