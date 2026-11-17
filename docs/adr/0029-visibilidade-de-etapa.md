# ADR-0029 — Visibilidade da etapa

- **Status:** proposto (2026-11-16); API implementada, tela do editor aguardando o protótipo do Designer
- **Relaciona:** ADR-0004 (identidade e autorização no servidor), ADR-0009 (modelo de definição e subset BPMN), ADR-0020 (atribuição dinâmica de etapas), ADR-0027 (central de notificações)

## Contexto

A visibilidade era só por solicitação: quem vê a solicitação (`Access::canViewInstance`/`visibleInstances`) vê todas as etapas,
as respostas, o histórico, o diagrama e os resultados. Faltava poder restringir uma etapa (uma avaliação interna, uma aprovação
de alçada) a algumas pessoas ou a certos casos, sem esconder a solicitação inteira. O pedido vem do editor de fluxos: na
configuração da etapa, "Visibilidade da etapa", padrão **visível para todos**.

## Decisão

1. **A etapa tem uma regra de visibilidade**, em `config.visibility`, só em `user_task` e `service_task` (integração e chamada
   de fluxo). Sem a chave a etapa é visível para todos, então as versões já publicadas não mudam. Não vale na etapa de abertura
   (quem abre a solicitação a preenche) nem em início, fim, timer e decisão.
   ```php
   'visibility' => [
       'show' => true,            // true = "Mostrar quando"; false = "Ocultar quando"
       'by' => 'people',          // people | field (um dos dois)
       'users' => ['<uuid>'],     // by = people, até 20
       'groups' => ['CQ'],        // by = people, até 20
       'conjunction' => 'all',    // by = field: all | any
       'conditions' => [['component' => 'valor', 'operator' => 'greaterThan', 'value' => 1000]], // by = field, até 10
   ],
   ```
2. **Semântica.** `people` + mostrar: só quem está em `users` ou em algum `groups` vê. `people` + ocultar: todos veem, menos quem
   está na lista. `field` + mostrar: a etapa fica visível enquanto a condição for verdadeira sobre `process_instance.data`;
   `field` + ocultar: o inverso. A condição usa o formato do Form.io v5 e o `ConditionalEvaluator` (não o `ConditionCompiler`,
   que é dos gateways). Uma regra sem alvo (lista vazia ou nenhuma condição) não restringe nada; a publicação a recusa.
3. **A regra é avaliada na leitura.** Para `field`, a visibilidade muda quando os dados mudam. Um campo ainda não preenchido
   conta como vazio: "Mostrar quando X = Y" fica oculta até X existir.
4. **Quem sempre vê a etapa:** o executor (responsável, membro do grupo candidato de uma tarefa da etapa na solicitação, quem
   concluiu, autor da submissão) e quem já vê todas as solicitações (`Access::seesAll`: administrador, auditor e gestor de
   processos). **O solicitante não é exceção.**
5. **Tudo da etapa some para quem não a vê.** `App\Runtime\StageVisibility` é o ponto único: `hiddenKeys`/`hiddenKeysFor`
   (lote), `hiddenTaskIds`, `eventHidden` e `maskDiagram`. Aplica-se em: detalhe e resumo da solicitação (tarefas, respostas,
   aprovações, chamadas de fluxo, anexos, comandos pendentes), histórico, linha do tempo, tarefa por id (**404**, nunca 403),
   caixa "Que abri", lista e métricas, devolução (a etapa oculta não é alvo), resultados e a lista de etapas do filtro, busca
   (o valor do campo de etapa restrita não acha a solicitação nem aparece no "achado em"), relatório da solicitação, anexos
   (download), avisos (e-mail, sino e Teams) e o diagrama. No diagrama o nó permanece, para o desenho não quebrar, mas perde o
   nome ("Etapa restrita"), a documentação e a configuração; a etapa sai dos elementos ativos e concluídos.
6. **Falha fechada.** Em `field` + mostrar, campo ausente deixa a etapa oculta. Em ocultar, campo ausente nunca é verdadeiro e
   deixaria a etapa visível, então a publicação recusa campo que não existe em nenhum formulário do fluxo (aviso quando o campo só
   é preenchido na própria etapa ou depois dela).
7. **Fica só no banco.** Não vai no BPMN (`tmsa:`), como `separation`. Entra no hash da versão porque o hash inclui `config`, e a
   versão publicada é imutável. O Flowable não participa.
8. **Pacote `.bpmpkg`.** `visibility.groups` é remapeado como as demais referências de grupo (`GroupRefs`). O UUID de um usuário não
   existe em outro ambiente: o exportador leva `users` vazio e a validação do rascunho importado recusa a regra que ficou sem alvo.
9. **A busca marca o campo.** `instance_search.stage_key` guarda a etapa **só** quando ela é restrita; nas demais é nula e a busca
   comum não paga nada a mais.
10. **Pessoas para o editor.** `GET /directory/people` (admin e designer) devolve usuários ativos e grupos (id, nome, área e
    situação). O designer não acessa `/admin/users`, e `/form-people` exige um formulário.

## Validação de publicação

`FlowValidator::validateVisibility`: erro para etapa de abertura, `people` sem usuário ou grupo, grupo inexistente, usuário
inexistente, `field` sem condição e campo inexistente; aviso para usuário inativo e para campo só preenchido na própria etapa ou
depois. O PATCH da etapa recusa entrada malformada com 422 em `config.visibility`; estado incompleto é aceito no rascunho.

## Consequências

- **Fora do filtro:** os comentários da solicitação (sem vínculo com etapa), as ações do plano do fornecedor (idem), os
  relatórios operacionais agregados (por papel, sem dado de solicitação) e a tela de auditoria (o auditor já vê tudo). Os
  identificadores técnicos dos elementos do diagrama (a chave da etapa) continuam no XML.
- **Quem executa uma etapa posterior vê a solicitação, mas não a restrita.** Ele só tem a tarefa dele.
- **A devolução para uma etapa restrita não é oferecida** a quem não a vê.
- **Custo.** Um fluxo sem etapa restrita paga uma consulta por versão e por requisição. Em fluxo com regra, as listas avaliam em
  lote (duas consultas por página).
- **A tela do editor só vai para a homologação junto da aplicação no servidor**, para a opção nunca prometer sigilo que ainda
  não existe.
