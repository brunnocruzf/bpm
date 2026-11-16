# ADR-0027 — Central de notificações (sino) e canal opcional do Teams

- **Status:** aceito. Publicado na v0.17.0; atualizado em 2026-11-16 (tipos de aviso e coluna `type`)
- **Relaciona:** ADR-0012 (e-mail e outbox de notificações), ADR-0016 (catálogo de integrações REST)

## Decisão

1. **Mesmo ponto, mesmos destinatários.** A notificação interna é criada em `Notifier::enqueue`, logo depois do e-mail, para
   cada destinatário que é uma pessoa (`recipient_user_id`). Avisos que vão à caixa de um grupo (etapa concluída, solicitação
   encerrada para o grupo) não têm pessoa e ficam só no e-mail. Quem não tem e-mail cadastrado ainda recebe o sino.
2. **Só título, tipo e referência.** Tabela `user_notification`: tipo, título, subtítulo (número e nome do fluxo), a
   solicitação e a tarefa. Nenhum dado de formulário. Expira em 90 dias (`BPM_NOTIFICATION_CENTER_DAYS`), apagada por
   `bpm:notification-center-expire` (diário, 03:50). Tipos: `task_assigned`, `task_reassigned`, `task_passed`, `task_returned`,
   `task_reminder`, `task_overdue`, `task_escalated`, `instance_cancelled`, `instance_ended`, `instance_comment_mentioned`,
   `instance_commented`, `approval_decided`, `approval_cancelled`, `comment_hidden`, `integration_failed`,
   `instance_waiting_fix` e `call_flow_failed`. A coluna `type` aceita 40 caracteres (eram 24, e "instance_comment_mentioned"
   não cabia: no PostgreSQL o sino da menção falhava em silêncio). Testes de rascunho não geram sino.
3. **Notificação não é autorização.** `GET me/notifications` só mostra as de solicitações a que a pessoa ainda tem acesso
   (`Access::canViewInstance`); perder o acesso esconde a notificação e tira o número do contador. O link é `/tasks/{id}`
   quando ela ainda pode trabalhar na tarefa e `/instances/{id}` caso contrário. A conta olha as 1000 mais recentes.
4. **Teams, por organização.** Configurações → "Notificações no Teams" (`notifications.teams`, slug `teams`): só a conexão
   escolhida e a chave ligar/desligar; desligado por padrão. Ligado, os mesmos avisos vão também ao Teams, aos mesmos
   destinatários, sem aviso novo. A conexão precisa estar habilitada e usar OAuth2 client credentials.
5. **Contrato do Teams (não testado contra um tenant real).** `POST /users/{oid}/teamwork/sendActivityNotification` do
   Microsoft Graph, com tópico de texto, link para o BPM e os parâmetros `titulo` e `detalhe`. Exige a permissão de aplicativo
   `TeamsActivity.Send` e um aplicativo do Teams da organização cujo manifesto declare o tipo de atividade
   (`BPM_TEAMS_ACTIVITY_TYPE`, padrão `bpmNotification`). Os testes usam fakes. O envio usa o `oid` do Entra da pessoa.
6. **O Teams nunca atrapalha os outros canais.** Envio em job próprio (`SendTeamsNotification`, fila `notifications`), com
   nova tentativa só para falha transitória. A falha fica em `user_notification.teams_state` e na auditoria
   (`notification.teams_failed`); o e-mail e o sino já existem.
7. **Ponto da preferência por canal (M15).** `InAppNotifier` é onde, no futuro, a preferência de cada pessoa decide entre sino,
   Teams e e-mail. Hoje vale para todos.

## Atualização (2026-11-16): avisos que antes eram silenciosos

Novos avisos, todos no mesmo ponto (`Notifier::notifyUsers`: sino e, onde o item pede, e-mail), com idempotência por evento e
destinatário, sem dado de formulário nem voto individual, e sem sino em solicitação de teste:

- Menção em comentário, inclusive a si mesmo (só sino para o autor); comentário sem menção (sino ao solicitante e a quem está
  com a tarefa, pessoa; tarefa só de grupo não gera sino, pela decisão 1); comentário ocultado (sino ao autor).
- Aprovação múltipla decidida: e-mail e sino ao solicitante, sino a quem teve a tarefa cancelada por "decisão já tomada".
- Integração parada (comando FAILED, comando em conciliação a partir da 3ª tentativa, ou job sem tentativas): e-mail e sino aos
  administradores (`Bpm.Admin`, `Bpm.ProcessAdmin`) e a quem publicou o fluxo; sino sem detalhe técnico ao solicitante
  (`instance_waiting_fix`).
- Chamar fluxo (N12): filha cancelada, com erro ou chamada sem tentativas; e-mail e sino ao solicitante da mãe e a `Bpm.ProcessAdmin`.
- Migração de versões (N14): **só e-mail**, a quem pediu e a `Bpm.ProcessAdmin`. O sino exige uma solicitação (itens 2 e 3 desta
  decisão); aceitar um destino de fluxo ou de migração, como o aviso de edição de rascunho tomada, fica para outra decisão.

## Fora do escopo

Menções e conversa (N09), "passar tarefa" (M13) e a preferência por canal (M15) não existem; os títulos do protótipo que
dependem deles não foram criados.
