# Agente de IA: visão geral

O **agente de IA** é um assistente dentro do editor de fluxos. Você descreve em português o que quer ("depois da avaliação, o gestor revisa e dá um parecer") e ele **propõe** mudanças em etapas, rotas, condições, "quem executa", prazos e campos de formulário. Ele só propõe: **quem decide o que entra no rascunho é você**.

## Em uma página

| Pergunta | Resposta curta |
|---|---|
| Quem usa? | Quem desenha fluxos (perfil de desenho) e administradores. |
| Onde? | No **editor de fluxos** (botão **Agente de IA**), no diálogo **Novo fluxo** do Catálogo e, para administradores, em **Configurações → Agente de BPMN (IA)**. |
| O que ele muda? | Só **rascunhos**. Nunca uma versão publicada. |
| Ele publica? | Nunca. Publicar, testar o rascunho, mexer em grupos, integrações e configurações é sempre com você. |
| Dá para voltar atrás? | Sim. Tudo o que o agente aplica vira **um único evento** no histórico do rascunho, e **um Desfazer** reverte tudo. |
| O que ele recebe? | O seu pedido, a definição do rascunho (etapas, rotas, nomes de grupos, campos) e o resultado da validação. **Nunca** solicitações, respostas de formulário, anexos, dados de pessoas, e-mails ou senhas. |

## Dois modos de funcionamento

| Ambiente | Provedor | O que acontece com o pedido |
|---|---|---|
| **Demonstração** (como `bpm.btech.net.br`) | **Provedor de teste (mock)**, sempre ligado e com configuração fixa | A resposta é **simulada e determinística**: não usa rede, não usa chave e não envia nada a ninguém. Um **marcador** no pedido, como `#mock:new_flow`, escolhe o tipo de proposta que você quer ver. |
| **Organização com provedor real** | Anthropic ou compatível com a API da OpenAI, escolhido pelo administrador | O pedido vai ao provedor. Só funciona depois da aprovação de DPO e Segurança (`BPM_AI_REAL_PROVIDERS`) e de um teste de conexão bem-sucedido. |

Os dois funcionam do mesmo jeito para quem usa: mesmo botão, mesmo painel, mesma revisão antes de aplicar. A diferença é só de onde vem a resposta.

## Por onde começar

1. Faça a **Parte 4 do tour guiado** ("Recursos de IA"): abre o agente no exemplo, envia um pedido, revisa, aplica e desfaz, em cerca de 8 minutos. O **Tour guiado** fica no bloco Ajuda do menu.
2. Leia **Telas e processos** para saber onde cada recurso aparece e como cada processo funciona.
3. Use **Explorar todos os recursos** para colar, um a um, os pedidos que mostram cada capacidade do agente.
4. Consulte **Marcadores de teste** quando quiser uma proposta específica.

## Garantias que valem sempre

- **Revisão antes de aplicar.** Cada proposta chega como lista de itens; você marca o que aplica. Itens de remoção chegam **desmarcados** e mostram antes o que depende deles.
- **Validação dupla.** O servidor valida cada item de novo ao aplicar. Resposta fora do formato, ou com etapa, campo, grupo ou integração inexistente, é recusada **por inteiro**, sem mudança parcial.
- **Chaves não mudam.** Renomear um campo ou etapa muda só o rótulo; a chave técnica (usada por condições, regras e respostas) fica como está.
- **Auditoria sem texto.** A auditoria registra pedido, proposta, aplicada e descartada, com quem e quando, mas **não** o texto do pedido.
- **Limites.** Há um limite de pedidos por pessoa por dia (padrão 30) e de tamanho do pedido (padrão 2.000 caracteres). Falha do provedor não consome o limite.
- **Primeiro uso.** Cada pessoa vê um aviso uma vez e registra ciência. Não escreva dados pessoais nos pedidos.
