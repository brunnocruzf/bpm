# Marcadores de teste do provedor mock

O **provedor de teste (mock)** não consulta nenhum serviço. Ele responde de forma **determinística**, e o texto `#mock:<nome>` no pedido escolhe a resposta. É assim que a demonstração mostra cada recurso do agente sem provedor real.

## Regras de uso

- Escreva o marcador em **qualquer ponto** do pedido, em minúsculas ou maiúsculas: `#mock:new_flow Monte o fluxo de compra`.
- Vale **um marcador por pedido**. Um nome que não existe é ignorado e o agente devolve a proposta padrão.
- Sem marcador, o mock devolve uma proposta de **uma etapa de revisão do gestor com um campo Parecer**.
- A resposta simulada leva cerca de 120 ms, mas passa pela fila e pelo mesmo caminho de validação e de aplicação de um provedor real.
- Os marcadores só têm efeito com o provedor mock. Num provedor real o texto `#mock:` é só parte do pedido.

## Estados do pedido

| Marcador | Resultado |
|---|---|
| `#mock:proposal` | Proposta padrão (revisão do gestor com parecer). |
| `#mock:text_only` | Resposta só em texto, sem proposta. |
| `#mock:unsupported` | "Não suportado", com a explicação. |
| `#mock:invalid` | Resposta recusada pelo validador ("Etapa inexistente no rascunho"). |
| `#mock:stale` | Proposta que já nasce **desatualizada**. |
| `#mock:preparing` | Fica **preparando** até você cancelar. |
| `#mock:provider_unavailable` | "Sem resposta do provedor". Não consome o limite. |
| `#mock:limit_reached` | Falha por limite de chamadas do provedor. |

## Edição e conversa

| Marcador | Resultado |
|---|---|
| `#mock:edit` | Ajusta o **rótulo** do primeiro campo e o **nome** da primeira tarefa. A chave não muda. |
| `#mock:design_choice` | Explica que só uma decisão condiciona as saídas e **pergunta** como desenhar o fluxo. |
| `#mock:explain` | Modo **explicar**: explica o primeiro problema real do rascunho, citando uma etapa. |
| `#mock:tools` | Faz **duas consultas** (validação e grupos) e propõe pela ferramenta de saída. |
| `#mock:self_correct` | Erra na primeira resposta e acerta na segunda (autocorreção). |
| `#mock:self_correct_fail` | Erra duas vezes; vale a segunda recusa. |

## Formulários

| Marcador | Resultado | Precisa de |
|---|---|---|
| `#mock:field_select` | Lista suspensa com quatro tipos de despesa. | Uma tarefa. |
| `#mock:field_cpf` | Campo **CPF** obrigatório e sensível. | Uma tarefa. |
| `#mock:field_calculated` | Quantidade, preço unitário e total **calculado**. | Uma tarefa. |
| `#mock:field_visible` | Tipo de despesa e justificativa que aparece quando o tipo é "Outro". | Uma tarefa. |
| `#mock:layout` | Organiza o formulário da tarefa em **seções**, sem mudar campos. | Uma tarefa com campos. |
| `#mock:package` | Inclui o pacote **Plano de ação**. | Uma tarefa com campos e o pacote ativo. |
| `#mock:lookup` | Campo de **consulta** que preenche outro campo. | Uma tarefa com campos e o pacote de integração ERP ativo. |

## Etapas e comportamento

| Marcador | Resultado | Precisa de |
|---|---|---|
| `#mock:integration` | Etapa de **integração** com uma operação existente e ativa. | Uma integração ativa (senão o item avisa). |
| `#mock:timer` | Etapa de **espera** de 2 dias. | |
| `#mock:sla` | **Prazo** de 3 dias para a primeira tarefa, com lembrete a 80%. | Uma tarefa. |
| `#mock:call_flow` | **Subprocesso**: chama outro fluxo. | Outro fluxo publicado e implantado. |
| `#mock:notify` | **E-mail da etapa**, sem dado do formulário. | Uma tarefa. |
| `#mock:return` | Permite **devolver** a solicitação a uma etapa anterior. | Uma tarefa depois da abertura. |
| `#mock:multi_approval` | **Aprovação por várias pessoas** (mínimo 2, em paralelo) com campo Aprovar/Reprovar. | Uma tarefa e um grupo. |

## Quem executa, regras e visibilidade

| Marcador | Resultado | Precisa de |
|---|---|---|
| `#mock:assignee_field` | "Quem executa" por **campo de pessoa**. | Consulta de colaborador antes da tarefa. |
| `#mock:assignee_decision` | "Quem executa" por **regra de decisão publicada**. | Uma regra publicada. |
| `#mock:decision_table` | Cria a **regra de alçada** (em rascunho) e a liga à etapa. | Uma tarefa. |
| `#mock:visibility` | Etapa **visível só para um grupo**. | Uma tarefa e um grupo. |

## Remoção com impacto

O resultado vem do **rascunho real**: o servidor simula a remoção e compara a validação com e sem ela.

| Marcador | Resultado |
|---|---|
| `#mock:remove_stage` | Propõe remover uma etapa. Se quebrar o fluxo, a proposta é **recusada** com o motivo. |
| `#mock:remove_field` | Propõe remover um campo, com o mesmo critério. |
| `#mock:remove_stage_warn` | Mostra o **aviso** quando o campo de uma etapa é usado pela regra de exibição de outra. |
| `#mock:remove_field_logic` | Mostra **onde um campo é usado** (condição, fórmula ou regra). |
| `#mock:remove_stage_blocked` | Mostra a **recusa** quando a etapa é destino da ação ao vencer o prazo de outra. |

Quando o rascunho não tem o uso necessário, o agente responde em texto dizendo o que criar para ver o caso.

## Fluxo novo, reserva e aplicação automática

| Marcador | Resultado |
|---|---|
| `#mock:new_flow` | Fluxo de **compra completo**: etapa reaproveitada, decisão por valor, campos de vários tipos, grupos existentes, descrição e ícone. Vale só para fluxo recém-criado em branco (Novo fluxo → Montar com o agente). |
| `#mock:primary_down` | O provedor principal simulado cai. Com reserva ligada, a reserva responde; sem reserva (demonstração), termina como falha do provedor. |
| `#mock:both_down` | As duas caem. |
| `#mock:auto_low_risk` | Proposta de **baixo risco** (só texto): candidata à aplicação automática. Na demonstração a aplicação automática é desligada. |
| `#mock:auto_not_low_risk` | Proposta que **nunca** é aplicada automaticamente. |

## Limites que valem também para o mock

- Pedidos por pessoa por dia (padrão 30) e tamanho máximo do pedido (padrão 2.000 caracteres).
- Limite de requisições por minuto na criação de pedidos (30 por minuto).
- A ciência do primeiro uso.
- Só rascunhos recebem proposta; versão publicada permite apenas **explicar**.
