# Administrar o agente de IA

Este guia é para quem tem a permissão de configurações. A tela fica em **Configurações → Agente de BPMN (IA)**.

## Demonstração: configuração fixa

Na instância de **demonstração** o agente já vem **ligado com o provedor de teste (mock)** e a tela fica em modo leitura. Isso é proposital: o visitante entra como administrador, e uma chave de API real ficaria exposta a qualquer visitante. O provedor mock não usa rede nem chave.

Nessa instância:

- não há como trocar o provedor, salvar chave, ligar a reserva nem ligar a aplicação automática;
- o aviso de ciência, os limites por pessoa e a validação das propostas funcionam como em qualquer ambiente;
- **Uso de hoje** e **Medição** funcionam e contam os pedidos feitos com o mock.

## Ambiente com provedor real

1. **Provedor e modelo.** Escolha Anthropic ou compatível com a API da OpenAI (informe o endereço do serviço).
2. **Chave de API.** É somente escrita: vai ao cofre de segredos e nunca volta em tela, log ou auditoria.
3. **Limites.** Pedidos por pessoa por dia (padrão 30), tamanho máximo do pedido (padrão 2.000 caracteres) e guarda das conversas (padrão 30 dias). Preços por milhão de tokens são opcionais e só alimentam o custo estimado.
4. **Testar conexão.** O teste é mínimo, sem dado de fluxo, com limite de 15 segundos. Falhas voltam com um código: `credential_invalid`, `target_blocked`, `timeout`, `throttled` ou `provider_error`.
5. **Ligar.** Só liga com um teste bem-sucedido **dos valores salvos**. Mudar provedor, endereço, modelo ou chave invalida o teste.

Provedores reais continuam **bloqueados** até a aprovação de DPO e Segurança. Enquanto `BPM_AI_REAL_PROVIDERS` não for `true`, o teste de um provedor real responde "não aprovado" e nenhuma chamada externa acontece.

## Provedor reserva

Segundo provedor, que nasce desligado, com chave e teste próprios. Entra em ação só por falha do **provedor** (erro, tempo esgotado ou limite de chamadas), nunca por chave inválida. Recebe **os mesmos dados** que o principal; confirme isso com o DPO antes de ligar.

## Aplicação das propostas

- **Confirmar sempre** (padrão): toda proposta espera a revisão de uma pessoa.
- **Aplicar sozinho o que for só texto** (baixo risco): rótulo, descrição, texto de exemplo de campo e nome e descrição de etapa. Cada pessoa pode manter a confirmação nas Preferências. Desfazer funciona do mesmo jeito.

## Medição e avaliação

- **Medição**: pedidos, respondidos, propostas, taxa de aplicação, taxa de desfeito, taxa de inválidas, tempo (média exata; p50 e p95 por faixa), tokens, cache e custo estimado. Nunca guarda o texto dos pedidos.
- **Avaliação**: o comando `php artisan bpm:ai-eval` roda casos sintéticos para saber se uma troca de modelo ou de prompt piorou o agente. Offline por padrão, sem rede.

## Operação

- **Fila própria `ai`** com worker próprio no serviço `queue-worker`, para um pedido lento não parar as outras filas.
- **Guarda**: o agendador apaga as conversas vencidas de hora em hora (`bpm:ai-purge`) e encerra pedidos presos em "preparando" há mais de 30 minutos.
- **Auditoria**: pedido, proposta, aplicada e descartada, com quem e quando. O texto do pedido **não** entra na auditoria.

## Se algo não funciona

| Sintoma | O que verificar |
|---|---|
| O botão Agente de IA não aparece no editor | A pessoa precisa do perfil de desenho; o agente precisa estar ligado na organização. Na demonstração está sempre ligado. |
| O botão aparece apagado, com "limite" | Os pedidos do dia acabaram; zera à meia-noite. |
| A proposta nunca chega ("preparando") | O worker da fila `ai` precisa estar rodando. Pedidos presos há mais de 30 minutos são encerrados sozinhos. |
| O agente só responde em texto no mock | O recurso exige algo no rascunho (uma tarefa com campos, uma regra publicada, outro fluxo). A resposta diz o que falta. |
| "Esta opção só vale para um fluxo recém-criado" | `#mock:new_flow` e o pedido de fluxo novo só valem para o fluxo recém-criado e em branco. |
| 429 ao enviar pedidos em sequência | Há um limite de 30 criações de pedido por minuto. Espere um minuto. |
