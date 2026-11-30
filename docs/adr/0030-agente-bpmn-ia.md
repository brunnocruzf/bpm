# ADR-0030 — Agente de BPMN com IA

- **Status:** aceito para F1 e F2 (2026-11-18)
- **Relaciona:** ADR-0009 (modelo e subset BPMN), ADR-0014 (configurações e segredos), ADR-0016 (política de destinos), ADR-0022 (demonstração), ADR-0024 (edição e histórico)

## Contexto

O editor poderá receber pedidos em linguagem natural e propor mudanças estruturadas no rascunho BPMN. O provedor é externo e pode receber conteúdo do processo, portanto o escopo enviado, os segredos, a retenção, a validação e a aplicação precisam ser controlados pelo servidor. O pedido de produto de 2026-11-17 e as decisões do usuário definem F1 (configuração) e F2 (conversa); ingestão de arquivo fica para F3.

## Decisão

1. O agente é um cliente servidor-a-servidor dos provedores Anthropic ou compatíveis com OpenAI. A implementação usa drivers explícitos por provedor e um driver MOCK determinístico. F1/F2 são inicialmente exercitados apenas com MOCK; não configurar nem testar credenciais reais antes da aprovação de DPO e Segurança (pendências 17 e 28).
2. A configuração tipada `ai.agent` segue ADR-0014: valores não secretos em `app_setting` e revisões redigidas; chave somente escrita via `SecretStore` (`db:` ou `file:`), sem valor em resposta, log ou auditoria. Configuração e operação administrativa exigem `settings.manage`. A configuração começa desligada. Alterar provedor, endpoint, modelo ou chave invalida a validação de conexão. O agente só poderá ser habilitado após teste bem-sucedido com os valores salvos; testar significa chamada mínima, sem definição de fluxo, com timeout de 15 segundos.
3. Para provedores externos, o destino é validado pela `TargetPolicy` e precisa constar em `BPM_INTEGRATION_ALLOWED_HOSTS`, inclusive Anthropic. O `ai.agent` não é uma conexão REST; portanto não usa a exceção da ADR-0016 para host declarado em `integration_connection`. Não seguir redirecionamentos. A credencial nunca é incluída na URL. Instância de demonstração é sempre indisponível, independentemente da configuração persistida.
4. Apenas `Bpm.Designer` e `Bpm.Admin` podem usar o agente. O servidor decide disponibilidade com base em permissão, edição exclusiva, estado publicado, configuração e limite diário. Limite padrão: 30 solicitações por pessoa/dia; limite de pedido padrão: 2.000 caracteres. Uso é contado apenas após resultado válido do provedor; falha de disponibilidade não consome cota. Conversas expiram após 30 dias por padrão (configurável). Auditoria registra evento, ator, rascunho, data e resumo; nunca o texto do pedido.
5. Pedidos são processados em fila própria `ai`; o cliente acompanha por polling e pode cancelar. Conversas ficam visíveis somente para seu autor e no rascunho de origem. O corpo enviado ao provedor contém apenas texto do pedido e definição do rascunho (etapas, rotas, grupos e schemas); nunca instâncias, respostas, anexos, dados de pessoas ou segredos. A pessoa registra ciência no primeiro uso.
6. A resposta do provedor é um documento estruturado de operações permitidas, nunca texto executável. O servidor valida integralmente e sem efeitos parciais tipos de etapa, referências, campos, operadores, grupos e schemas por `FormioSchemaSanitizer`. Grupos não são criados. Operações fora do suporte resultam em resposta explicativa sem proposta aplicável.
7. Aplicar requer seleção explícita e confirmação. O servidor compara a revisão do rascunho capturada na proposta com a atual; divergência resulta em HTTP 409, com ator/data da alteração quando disponíveis. Operações selecionadas são aplicadas pelos serviços do editor e registradas em um único evento `DraftHistory::capture`, atribuídas ao Designer e marcadas como originadas pelo agente. O evento registra quantidade e resumo, não o prompt. Aplicação é atômica; depois roda `FlowValidator`. Um único Desfazer restaura o estado anterior.
8. O agente não publica, não testa o rascunho, não altera versões publicadas, configurações, grupos ou integrações. O escopo inicial não aceita PDF ou DOCX.

## Consequências

- A API e a UI podem evoluir inicialmente com MOCK sem transmitir definições de processo a terceiros.
- Provedores reais exigem aprovação de DPO e Segurança antes de qualquer credencial ou teste externo.
- Conversas e propostas precisam de armazenamento próprio com expiração, controle de acesso por autor e rascunho, e trilha resumida durável.
- Toda proposta pode ser rejeitada se qualquer operação falhar na validação; não há aplicação parcial.
- F3 (arquivo) requer decisão e ticket próprios.

## Pendências antes de ativar provedor real

- Registrar aprovação de DPO e Segurança para dados enviados, provedores, suboperadores, retenção e transferência internacional.
- Verificar as pendências 17 e 28 em `docs/pendencias-validacao.md` e atualizar a documentação de privacidade aplicável.
- Configurar allowlist e credencial apenas depois das aprovações; executar teste real somente então.

## Implementação (F1 e F2, 2026-11-19)
- Código em `apps/api/app/Ai`: drivers (`Providers`), `AiContextBuilder` (o que vai ao provedor), `AiProposalValidator` (tudo ou nada, só a lista fechada de operações), `AiProposalApplier` (serviços do editor dentro de `DraftHistory::capture`) e `AiAgentService`. Guia do administrador em `docs/agente-bpmn-ia.md`.
- Provedores reais só com `BPM_AI_REAL_PROVIDERS=true`, que fica `false` até a aprovação de DPO e Segurança; sem isso o teste responde `409 ai_provider_not_approved` e não há chamada externa.
- Revisão do rascunho = maior `seq` do histórico fora da área `edit` (assumir e liberar a edição não tornam a proposta desatualizada).
- O evento do histórico de uma proposta aplicada tem área `agent` e tipo `ai_applied`, é desfazível como um só e carrega `context.agent` (quantidade, títulos, resumo do pedido de até 160 caracteres e itens que ficaram de fora).
- "Limite atingido" como estado da conversa vem do provedor (`throttled`). O limite diário por pessoa responde `429 ai_daily_limit` ao criar o pedido.
- "Instância de demonstração" é a chave de organização `demo` com visitante ligado (`AuthMethods::demoInstance`), não qualquer instância com visitante.

## Liberação do provedor real (2026-11-30)
- O pedido de liberar o provedor real na TMSA e na IMS veio do usuário, que assumiu a aprovação de DPO e Segurança (pendências 17 e 28). Registrar a aprovação formal em `docs/pendencias-validacao.md` continua com quem a deu.
- `BPM_AI_REAL_PROVIDERS` passa a ser repassada ao container pelo `docker-compose.yml` (bloco `x-api-env`, que `api`, `queue-worker` e `scheduler` compartilham; o job da fila `ai` precisa vê-la). O padrão continua `false`.
- Com `true`, o que muda: o teste de conexão e os pedidos chamam o provedor de verdade, e o texto do pedido e a definição do rascunho (etapas, rotas, nomes de grupos e campos dos formulários) saem para o provedor. A chave é cadastrada na tela de Configurações e o host do provedor (ex.: `openrouter.ai`) precisa constar em `BPM_INTEGRATION_ALLOWED_HOSTS`.
- A demonstração (ADR-0022) continua sem agente mesmo com a chave `true`: disponibilidade, criação de pedido, salvar a configuração e testar a conexão respondem indisponível/409 quando `AuthMethods::demoInstance()` é verdadeiro. O `.env.demo.example` mantém `false`.

## Limites de tempo (2026-11-30)
- O provedor tem `BPM_AI_REQUEST_TIMEOUT` segundos por pedido (padrão 1800, entre 60 e 3300), valor único em `bpm.ai.request_timeout_seconds`. Com o provedor gratuito do OpenRouter o limite anterior de 100 s estourava (`timeout`).
- Derivados: timeout do job = valor + 60 s; `retry_after` da conexão `database_ai` = valor + 180 s (o padrão de 90 s da conexão `database` deixaria outro worker reservar de novo o pedido no meio da espera); pedido preso em "preparando" vira `provider_unavailable/timeout` depois de valor + 300 s (`bpm:ai-purge`). O teste de conexão continua em 15 s.
- A fila `ai` tem worker próprio, dentro do serviço `queue-worker` (e não em um serviço novo, que ficaria fora das listas de parada do backup/restauração e do docker-gate), para que um pedido de até 30 minutos não pare `engine`, `notifications`, `directory` e `reports`.
- O SPA acompanha por polling enquanto a conversa estiver em "preparando", sem prazo próprio, e mantém o Cancelar. Cancelar deixa a chamada ao provedor terminar em segundo plano e descarta o resultado.

## Edição de campos e etapas existentes (2026-11-30)
- Além de `add_stage`, `set_route`, `remove_route`, `set_assignee`, `add_form_field` e `note`, o validador aceita `update_form_field {stage, key, label?, description?, placeholder?, required?}` e `rename_stage {stage, name?, description?}`. Continuam tudo ou nada, aplicadas pelos serviços do editor (`FormSchemaService::save`, `StageService::update`) dentro do único `DraftHistory::capture` e desfeitas por um só Desfazer.
- A `key` de um campo e a de uma etapa nunca mudam: condições de rota, regras de decisão, mapeamentos e respostas referenciam a chave. Qualquer outra propriedade na operação (tipo, validações, `newKey`...) recusa a proposta inteira. Campo ou etapa inexistente, ou criado na mesma proposta, rótulo ou nome vazio, texto longo demais e mudança que não altera nada também recusam.
- O schema segue pelo `FormioSchemaSanitizer`, sem mudar a saída dele. O agente só toca `label`, `description`, `placeholder` e `validate.required` do componente.
- Fora desta entrega: remover campo ou etapa (exigiria varrer condições, regras de decisão, fórmulas e mapeamentos) e campos dentro de repetidor.
- O contexto enviado ao provedor passa a trazer, por campo, texto de ajuda e de exemplo, e, por etapa, a descrição.
