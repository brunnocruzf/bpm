# API pública e webhooks

O contrato OpenAPI público está disponível em `GET /api/v1/public/openapi.json`. Ele descreve as operações de contas de serviço e o formato dos eventos. A equipe de administração provisiona os acessos em **Configurações → API e webhooks**.

## Testar no Swagger UI

Abra **Configurações → API e webhooks → Testar no Swagger** ou acesse `/swagger.html` no endereço da aplicação. A página carrega o contrato público do mesmo ambiente. As operações executadas ali usam os dados desse ambiente.

1. Use uma conta de teste autorizada para o fluxo. Em **Authorize**, cole apenas a chave, sem o prefixo Bearer.
2. Comece por `GET /public/instances/{id}`. Clique em **Try it out**, informe o identificador de uma solicitação de teste e clique em **Execute**.
3. Para abrir uma solicitação ou concluir uma tarefa de sistema, preencha o formulário conforme a versão publicada e informe uma `Idempotency-Key` por operação. Repita a chave somente ao repetir a mesma operação com o mesmo conteúdo.
4. Ao terminar, use **Authorize → Logout** e feche a aba. Evite compartilhar o comando curl gerado ou capturas que exibam a credencial.

## Contas de serviço

Solicite uma conta com os fluxos e escopos necessários à integração. A chave aparece uma única vez. Guarde-a no cofre do sistema consumidor e envie-a em `Authorization: Bearer <chave>` por HTTPS. Cada conta aceita até 60 chamadas por minuto e pode restringir o acesso a IPs exatos. Uma chave expirada ou revogada retorna 401. Escopo ou IP recusado retorna 403. Recursos fora dos fluxos autorizados retornam 404. Em 429, aguarde o período do cabeçalho `Retry-After`.

| Operação a partir de `/api/v1/public` | Escopo |
| --- | --- |
| `POST /flows/{key}/instances` | `instances.start` |
| `GET /instances/{id}` e `GET /instances/{id}/timeline` | `instances.read` |
| `POST /attachments` | `attachments.write` |
| `POST /tasks/{id}/complete` | `tasks.complete` |

A abertura e a conclusão recebem `{"data":{...}}` com as chaves do formulário publicado. Envie `Idempotency-Key` com 8 a 160 caracteres (letras, números, ponto, hífen, sublinhado e dois-pontos). Repita a mesma chave da conta após uma falha de transporte com a mesma operação e dados. A repetição devolve o mesmo recurso com seu status atual. Uma chave reaproveitada para outra operação ou conteúdo retorna 409. O 202 indica que o BPM aceitou a operação para processamento. Consulte a situação ou aguarde o evento de confirmação.

Envie o arquivo em multipart no campo `file`. Use `flowKey` para enviar um anexo antes da abertura ou `instanceId` para anexá-lo a uma solicitação existente. Para preencher um componente de arquivo do formulário, use o objeto `file` retornado, dentro da lista de arquivos do campo. Cada anexo de conta de serviço pode ser usado em formulários pela conta que o enviou, no fluxo autorizado.

A conclusão pela API exige uma etapa de usuário com `config.systemTask: true`. Etapas restritas, aprovações simples ou múltiplas e tarefas atribuídas a outra pessoa ficam fora dessa operação. A linha do tempo lista tarefas por página com os estados e datas da execução.

## Assinar e receber webhooks

Cadastre a URL HTTPS pública de destino, os fluxos e os eventos desejados. Em produção, a plataforma precisa incluir o domínio em `BPM_INTEGRATION_ALLOWED_HOSTS`. A URL usa a porta 443 e um nome DNS público, sem credenciais, query ou fragmento. Guarde o segredo exibido uma vez. Para substituí-lo, crie uma assinatura e desative a anterior.

Os eventos são `instance.started`, `stage.completed`, `instance.completed`, `instance.cancelled` e `task.overdue`. A conclusão de uma etapa de usuário, integração ou chamada de fluxo emite `stage.completed` com `stageKey`. Eventos de tarefa incluem o objeto `task`. A entrega é um POST com JSON e os cabeçalhos `X-BPM-Delivery`, `X-BPM-Timestamp` (segundos Unix) e `X-BPM-Signature` (`sha256=` seguido do HMAC hexadecimal). Calcule o HMAC-SHA256 com o segredo textual sobre `timestamp + "." + corpo bruto`, compare em tempo constante e valide a janela de tempo antes de processar. Registre o ID da entrega para processá-la uma vez, inclusive se a confirmação se perder. Responda com 2xx após aceitar o evento.

A fila tenta entregar até cinco vezes, com esperas de 30 s, 2 min, 10 min e 30 min, mais a cadência do agendador. Após esgotar as tentativas, a entrega fica em `dead` e aceita reenvio manual para o destino original. A entrega usa o mesmo ID nas tentativas e no reenvio. Configure o consumidor para tolerar duplicatas e eventos fora de ordem.

### Campos expostos

Marque os campos escalares permitidos com `properties.apiExposed: "true"` no formulário. Os valores aparecem em `fields`, por chave da etapa e do campo, a partir da submissão mais recente da etapa. Campos sensíveis, dados estruturados como anexos, pessoas e repetidores, e etapas restritas ficam fora da consulta e do webhook. Publique uma nova versão para alterar as marcações.

## Manutenção do contrato

Após editar `apps/api/openapi.yaml`, execute `php scripts/sync-public-openapi.php` em `apps/api` com as dependências de desenvolvimento instaladas. O endpoint serve o JSON gerado em `resources/public-api/openapi.json`.
