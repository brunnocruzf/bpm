# Agente de BPMN (IA): guia do administrador

O agente ajuda quem desenha fluxos a montar etapas, rotas, condições, "quem executa" e campos de formulário a partir de um pedido em texto. Ele **só propõe**: nada entra no rascunho sem a revisão de uma pessoa, e uma proposta aplicada é um único evento do histórico, desfeito com um único Desfazer. Decisões em [ADR-0030](adr/0030-agente-bpmn-ia.md).

## Situação atual: só o provedor de teste

Provedores reais (Anthropic e compatíveis com a API da OpenAI) ficam **bloqueados** até a aprovação de DPO e Segurança (pendências 17 e 28 de [pendencias-validacao.md](pendencias-validacao.md)). Enquanto `BPM_AI_REAL_PROVIDERS` não for `true`, o teste de conexão de um provedor real responde `409 ai_provider_not_approved` e nenhuma chamada externa acontece. O provedor **mock** é determinístico e não usa rede: serve à homologação e à stack local.

Não configure nem teste chave real antes das aprovações.

## Como configurar (Configurações → Agente de BPMN (IA))

1. Escolha o provedor e o modelo. Para o compatível com OpenAI, informe também o endereço do serviço.
2. Cadastre a chave de API (somente escrita: ela vai ao cofre de segredos e nunca volta em tela, log ou auditoria). O provedor mock não usa chave.
3. Ajuste os limites: pedidos por pessoa por dia (padrão 30), tamanho máximo do pedido (padrão 2.000 caracteres) e guarda das conversas (padrão 30 dias).
4. Salve com o agente desligado e use **Testar conexão**. O teste é mínimo, sem dado de fluxo, com limite de 15 segundos. Falhas voltam com um código: `credential_invalid`, `target_blocked`, `timeout`, `throttled` ou `provider_error`.
5. Só então ligue. Ligar exige um teste bem-sucedido **dos valores salvos**: mudar provedor, endereço, modelo ou chave invalida o teste.

Desligar é imediato e não apaga nada. Na instância de demonstração o agente fica sempre indisponível, mesmo com configuração salva.

## O que é enviado ao provedor

Só o texto do pedido e a definição do rascunho: etapas, rotas, nomes de grupos e os campos dos formulários (chave, rótulo, tipo e obrigatoriedade). **Nunca**: solicitações, respostas de formulário, anexos, dados de pessoas, e-mails ou segredos. Cada pessoa registra uma ciência no primeiro uso.

Para provedores externos, o destino precisa passar pela política de destinos e constar em `BPM_INTEGRATION_ALLOWED_HOSTS`, inclusive o host da Anthropic. O agente não é uma conexão REST, então não usa a exceção de host declarado pelo cadastro (ADR-0016). Redirecionamentos não são seguidos e a chave nunca vai na URL.

## O que o agente faz com o que já existe

Além de criar etapas, rotas, condições e campos, o agente altera o **texto** do que já está no rascunho: o rótulo, o texto de ajuda, o texto de exemplo e a obrigatoriedade de um campo de formulário, e o nome e a descrição de uma etapa. A **chave** de um campo (e a de uma etapa) nunca muda, porque condições de rota, regras de decisão, mapeamentos e respostas de solicitações a usam: um pedido para "renomear" um campo muda só o rótulo, e o agente explica isso. Tipo, validações e qualquer outra propriedade do campo não são tocados. Campos dentro de um repetidor ainda não são editáveis. Remover campo ou etapa não faz parte do agente.

## O que o agente nunca faz

Publica, testa o rascunho, mexe em versão publicada, em configurações, em grupos ou em integrações. Ele não cria grupo: se faltar um, avisa. Respostas fora do formato ou com etapa, campo, operador ou grupo inexistente são recusadas por inteiro, sem mudança parcial.

## Operação

- **Fila própria `ai`**, com worker próprio dentro do serviço `queue-worker` (conexão `database_ai`), para um pedido lento não parar as outras filas. O SPA acompanha por polling, sem prazo próprio.
- **Tempo do provedor**: `BPM_AI_REQUEST_TIMEOUT` (segundos, de 60 a 3300; padrão 1800 = 30 minutos) é o único ajuste. O timeout do job (+60 s), o `retry_after` da conexão `database_ai` (+180 s) e o prazo para dar um pedido preso como falho (+300 s) derivam dele. O teste de conexão fica em 15 s. Esperar 30 minutos na gaveta é muito: se o provedor for lento por fila, 5 a 10 minutos (300 a 600) costuma bastar.
- **Uso do dia**: pedidos, pessoas e maior uso por pessoa, desde a meia-noite local. Só resultados válidos do provedor contam; falha de provedor não consome o limite.
- **Guarda**: o agendador apaga de hora em hora as conversas vencidas (`bpm:ai-purge`) e encerra pedidos presos em "preparando" há mais de 30 minutos. O histórico do rascunho e a auditoria continuam.
- **Auditoria**: pedido, proposta, aplicada e descartada, com quem, quando, rascunho e resumo. O texto do pedido **não** entra na auditoria; fica só na conversa de quem pediu. O evento no histórico do rascunho leva um resumo de até 160 caracteres do pedido.

## Estados simulados (provedor mock)

Um pedido que contém `#mock:<estado>` devolve esse estado: `preparing` (fica em andamento até cancelar), `text_only`, `proposal`, `stale` (nasce desatualizada), `unsupported`, `invalid`, `provider_unavailable` e `limit_reached`. `edit` propõe ajustar o rótulo do primeiro campo existente e o nome da primeira tarefa. Sem marca, devolve uma proposta de uma etapa de revisão do gestor com um campo de parecer.
