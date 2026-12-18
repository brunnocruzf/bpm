# Explorar todos os recursos do agente

Este roteiro percorre **cada capacidade** do agente, uma por vez, com o pedido exato para colar e o que você deve ver. Foi pensado para a **demonstração**, onde o provedor de teste responde e o **marcador** `#mock:...` no pedido escolhe o tipo de resposta. Num ambiente com provedor real, escreva o pedido normalmente, sem o marcador: o resultado é equivalente, mas varia com o modelo.

## Preparação (uma vez)

> **Importante:** vários recursos só mostram a proposta quando o rascunho tem o que eles usam (uma tarefa com campos, uma regra publicada, outro fluxo publicado). Quando falta algo, o agente **responde em texto dizendo o que falta**, o que também é um resultado válido. Para ter uma base boa, comece pelo item **A1** e aplique a proposta: isso cria uma tarefa com um campo, que serve de base aos itens C5 a C7, D3, D5 a D7 e E4.

1. Entre na demonstração (`/demo`) com um perfil que desenha fluxos ou administra.
2. Faça a **Parte 4 do tour guiado** (menu Ajuda → Tour guiado). Ela cria o fluxo de exemplo e te deixa com um rascunho aberto.
3. Se preferir explorar fora do tour: **Catálogo → fluxo → Nova versão** (o agente só trabalha em rascunho), depois clique em **Agente de IA** e aceite o aviso.
4. Cole cada pedido abaixo no campo do agente e clique em **Enviar**. Revise a proposta; para repetir um teste, use **Desfazer** ou **Descartar**.

> O marcador pode ficar em qualquer lugar do texto. Escreva só um por pedido.

## Roteiro por recurso

### A. Ciclo básico da proposta

| # | Recurso | Pedido para colar | O que você deve ver |
|---|---|---|---|
| A1 | Proposta simples | `Adicione uma revisão do gestor com parecer.` | Uma proposta com a etapa de **revisão do gestor** e um campo **Parecer**. Nada aplicado até você marcar e clicar em **Aplicar selecionadas**. |
| A2 | Ajustar textos existentes | `#mock:edit Ajuste os rótulos.` | Mudança só de **rótulo** do primeiro campo e de **nome** da primeira tarefa. A chave técnica não muda. |
| A3 | Só texto | `#mock:text_only Como funciona o agente?` | Resposta em texto, sem proposta. |
| A4 | Não suportado | `#mock:unsupported Crie um gateway inclusivo.` | "Não suportado", com a explicação do que o agente faz no lugar. |
| A5 | Resposta recusada | `#mock:invalid Monte algo.` | O servidor recusa a resposta **por inteiro** (aqui: "Etapa inexistente no rascunho"), sem mudar nada. |
| A6 | Proposta desatualizada | `#mock:stale Ajuste algo.` | A proposta nasce **desatualizada**: o aplicar fica bloqueado e aparece **Gerar de novo** e **Descartar**. |
| A7 | Em andamento | `#mock:preparing Demore.` | O pedido fica **preparando** até você **cancelar**; mostra o ponto no botão do agente. |
| A8 | Falha do provedor | `#mock:provider_unavailable Teste.` | "Sem resposta do provedor". **Não consome** o limite do dia. |
| A9 | Limite do provedor | `#mock:limit_reached Teste.` | Falha por limite de chamadas do provedor, sem proposta. |
| A10 | Pergunta de volta | `#mock:design_choice Ligue a tarefa com condição.` | O agente explica que no BPM **só uma decisão condiciona as saídas** e **pergunta** como você quer desenhar o fluxo. Responda no mesmo painel. |

### B. Explicar e se corrigir

| # | Recurso | Pedido | O que você deve ver |
|---|---|---|---|
| B1 | Explicar problema | Clique em **Perguntar ao agente** num problema da validação, ou: `#mock:explain Por que a validação reclama?` (modo explicar) | Explicação em português simples citando uma **etapa real** do rascunho. Funciona também em versão publicada. |
| B2 | Consulta de ferramentas | `#mock:tools Falta algo para publicar?` | O agente faz **duas consultas** (validação e grupos) antes de propor. A conversa mostra que usou consultas. |
| B3 | Autocorreção | `#mock:self_correct Crie uma etapa.` | Erra na primeira resposta e **acerta na segunda**, sem gastar outro pedido. O cartão indica "corrigida". |
| B4 | Autocorreção que falha | `#mock:self_correct_fail Crie uma etapa.` | Erra duas vezes: você vê a **segunda recusa**. |

### C. Formulários

| # | Recurso | Pedido | O que você deve ver |
|---|---|---|---|
| C1 | Lista de opções | `#mock:field_select Crie um campo Tipo de despesa com opções.` | Campo de **lista** com opções, valores derivados do rótulo e a prévia no formulário. |
| C2 | CPF (sensível) | `#mock:field_cpf Peça o CPF do fornecedor.` | Campo **CPF**, que nasce **sensível**. |
| C3 | Campo calculado | `#mock:field_calculated Calcule o total.` | Campo **calculado** somente leitura, com a fórmula em português ("= Quantidade × Preço unitário"). |
| C4 | Regra de exibição | `#mock:field_visible Mostre o campo só se for Outro.` | Campo que **aparece quando** outro campo tem um valor. |
| C5 | Organizar o formulário (precisa de uma tarefa com campos) | `#mock:layout Organize o formulário em seções.` | Campos reunidos em **seções** de 1 a 3 colunas; nenhum campo muda, só a posição. |
| C6 | Pacote pronto (precisa de uma tarefa com campos) | `#mock:package Inclua o plano de ação.` | Bloco do pacote **plano de ação**, o mesmo da paleta do editor. |
| C7 | Consulta externa (precisa de uma tarefa com campos) | `#mock:lookup Busque o colaborador pela matrícula.` | Campo de **consulta** que preenche campos de destino; exige o pacote de integração ERP ativo (a demonstração usa ERP simulado). |

### D. Etapas e comportamento

| # | Recurso | Pedido | O que você deve ver |
|---|---|---|---|
| D1 | Integração | `#mock:integration Chame a integração de fornecedor.` | Etapa de **integração** com uma operação que **já existe e está ativa**. Sem operação, o item avisa. |
| D2 | Espera | `#mock:timer Espere 2 dias.` | Etapa de **espera** por duração (ou até a data de um campo). |
| D3 | Prazo (SLA) | `#mock:sla Dê 3 dias úteis para a tarefa.` | Prazo com valor, unidade e lembrete; o resto da configuração da etapa é preservado. Em dias úteis, avisa se faltar calendário. |
| D4 | Subprocesso | `#mock:call_flow Chame o fluxo de aprovação.` | Etapa que abre outro fluxo **publicado e implantado**, com mapa de campos. Se não houver nenhum que este fluxo possa chamar, o agente responde "Não há fluxo publicado que este fluxo possa chamar." |
| D5 | E-mail da etapa | `#mock:notify Avise por e-mail quem recebe a tarefa.` | Assunto e corpo com os **placeholders permitidos**; nunca dado do formulário. |
| D6 | Devolução | `#mock:return Permita devolver a etapa.` | Liga **devolver a etapa anterior** numa tarefa. |
| D7 | Aprovação por várias pessoas | `#mock:multi_approval Dois dos três diretores aprovam.` | Etapa de aprovação com regra "mínimo 2" e aprovadores de um **grupo**. |

### E. Quem executa, regras e visibilidade

| # | Recurso | Pedido | O que você deve ver |
|---|---|---|---|
| E1 | Pessoa indicada num campo | `#mock:assignee_field Quem indicar no formulário executa.` | "Quem executa" por **campo de pessoa** preenchido antes da tarefa. Sem uma consulta de colaborador antes da tarefa, o agente pede que você a inclua primeiro. |
| E2 | Regra de decisão | `#mock:assignee_decision A alçada decide quem aprova.` | "Quem executa" por **regra de decisão publicada**, com o mapa de colunas para campos. Sem regra publicada, responde "Não há regra de decisão publicada disponível neste ambiente." Para ver a proposta, publique antes uma regra (Administração → Regras de decisão). |
| E3 | Criar regra de alçada | `#mock:decision_table Até 5 mil o gestor, acima o diretor.` | Três itens: campos de entrada, a **regra de decisão em rascunho** e a atribuição da etapa. O item da regra vem **desmarcado**, com o aviso de que o **Desfazer não a desfaz** e de que é preciso publicá-la. |
| E4 | Visibilidade da etapa | `#mock:visibility Só o Financeiro vê esta etapa.` | Etapa **visível só para um grupo** (ou por regra sobre campos), em português na prévia. |

### F. Remoção com impacto

| # | Recurso | Pedido | O que você deve ver |
|---|---|---|---|
| F1 | Remover etapa | `#mock:remove_stage Remova a etapa.` | O servidor **simula** a remoção. Se ela quebrar o fluxo (por exemplo, remover a única tarefa depois da abertura), a proposta é **recusada** com o motivo. Se for possível, o item vem **desmarcado**, com as rotas religadas e o "onde era usado". |
| F2 | Remover campo | `#mock:remove_field Tire o campo.` | Mesma lógica: recusa com o motivo se quebrar o fluxo; senão, item **desmarcado** com o impacto. |
| F3 | Remoção com aviso | `#mock:remove_stage_warn Remova a etapa.` | Precisa de um rascunho em que o campo de uma etapa seja usado pela **regra de exibição** de outra. Sem isso o agente diz o que criar para ver o aviso. O que fica pendente aparece como **aviso** e você decide. |
| F4 | Campo usado em lógica | `#mock:remove_field_logic Remova o campo.` | Precisa de um campo usado em condição de rota, fórmula ou regra de decisão. Então o item mostra **onde é usado**. Sem isso, o agente avisa que nenhum campo é usado assim. |
| F5 | Remoção bloqueada | `#mock:remove_stage_blocked Remova a etapa.` | Precisa de uma etapa que seja o **destino da ação ao vencer o prazo** de outra. Aí a proposta é **recusada por inteiro**, dizendo o que quebraria. Sem isso, o agente diz o que configurar. |

### G. Fluxo novo, reserva e aplicação automática

| # | Recurso | Como | O que você deve ver |
|---|---|---|---|
| G1 | Montar um fluxo inteiro | **Catálogo → Novo fluxo → Montar o fluxo com o agente de IA**, nome e área, e o pedido `#mock:new_flow Fluxo de compra.` | Fluxo de compra completo: etapa reaproveitada, decisão por valor, campos de vários tipos, grupos existentes, **descrição e ícone**, e a caixa **"o agente assumiu coisas"**. |
| G2 | Queda do principal | `#mock:primary_down Teste.` | Na demonstração **não há provedor reserva**, então o pedido termina como **"Sem resposta do provedor"** e não consome o limite. Com reserva ligada (ambiente real), a reserva responde e a conversa mostra qual provedor respondeu. |
| G3 | Queda das duas | `#mock:both_down Teste.` | Também termina como "Sem resposta do provedor". Com reserva ligada, as duas falham e vale a última falha. |
| G4 | Texto de baixo risco | `#mock:auto_low_risk Ajuste o rótulo.` | Mudança só de texto (rótulo de um campo e nome de uma etapa). Na demonstração a **aplicação automática está desligada**, então ainda exige a sua revisão. |
| G5 | Fora do baixo risco | `#mock:auto_not_low_risk Crie uma etapa.` | Proposta com etapa e campo novos: exige revisão mesmo com a aplicação automática ligada. |

### H. Conversa, foco e preferências

1. Depois de qualquer proposta, escreva um novo pedido na **mesma conversa**: o agente lembra os turnos anteriores (até seis) e responde no contexto.
2. Clique em **Nova** para começar outra conversa e em **Conversas** para retomar uma anterior.
3. Na aba **Etapas**, escolha uma etapa antes de enviar: o agente trabalha só nela (**foco**).
4. Abra **Preferências** para ver o modo de aplicação da organização e a sua preferência pessoal.
5. Veja o histórico: aba **Histórico** mostra cada aplicação do agente como **um evento**, com **Desfazer**.

## Roteiro para administradores (Configurações)

1. **Configurações → Agente de BPMN (IA)**: na demonstração aparece **Ligado (provedor de teste)** e a configuração fica **travada**.
2. Em **Uso de hoje** veja quantos pedidos você e as outras pessoas fizeram.
3. Em **Medição** acompanhe pedidos, propostas, taxa de aplicação e de desfeito. Em tempo e tokens, o provedor de teste informa valores simulados.
4. Em **O que o agente envia ao provedor**, confira o texto da ciência exibido a cada pessoa.

## Boas práticas

- Use um marcador por pedido e comece sempre por um **rascunho**.
- Depois de cada teste, **Desfazer** ou **Descartar** para voltar ao estado anterior.
- Os pedidos de hoje têm limite (padrão 30 por pessoa). Falhas simuladas não consomem o limite.
- Não escreva dados pessoais nos pedidos, nem na demonstração.
