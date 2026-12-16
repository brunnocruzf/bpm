# Telas e processos que usam o agente

Este guia mostra **onde** o agente aparece no sistema e **como** cada processo acontece, do pedido até o Desfazer.

## Mapa das telas

| Tela | Caminho | O que o agente faz ali | Quem vê |
|---|---|---|---|
| **Editor de fluxos: botão Agente de IA** | Catálogo → abrir um fluxo (qualquer aba do editor) | Abre o painel do agente ao lado do editor. Fica no canto inferior direito. Mostra um ponto quando há uma proposta sendo preparada e a marca "limite" quando os pedidos do dia acabaram. | Perfil de desenho e administradores |
| **Editor: painel Agente de BPMN** | Dentro do editor | Aviso de primeiro uso, campo do pedido, conversas anteriores (**Conversas**), **Nova** conversa, **Preferências** pessoais, propostas e o Desfazer. | Idem |
| **Editor: aba Etapas** | Editor → Etapas | Ao escolher uma etapa o pedido ganha **foco** nela (o agente trabalha só naquela etapa). A prévia da proposta mostra a etapa afetada. | Idem |
| **Editor: aba Formulários** | Editor → Formulários | A prévia mostra o formulário como ficará (campos novos, rótulos, seções e colunas) antes de aplicar. | Idem |
| **Editor: aba Diagrama BPMN** | Editor → Diagrama BPMN | A prévia mostra no desenho as etapas e rotas propostas, e o que seria removido. | Idem |
| **Editor: validação e botão "Perguntar ao agente"** | Editor → painel de problemas da validação | Cada problema acusado pelo validador tem **Perguntar ao agente**: abre o painel com a pergunta pronta ("por que isso acusa erro?") no modo **explicar**. | Idem |
| **Editor: aba Histórico** | Editor → Histórico | Cada aplicação do agente aparece como **um evento** ("feito pelo agente"), com o resumo do pedido, e pode ser desfeita. | Idem |
| **Catálogo: Novo fluxo** | Catálogo → Novo fluxo → opção **Montar o fluxo com o agente de IA** | Cria o fluxo em branco (nome e área são seus) e já abre o editor com o primeiro pedido marcado como "fluxo novo". | Perfil de desenho |
| **Configurações → Agente de BPMN (IA)** | Configurações → Agente de BPMN (IA) | Liga e desliga, provedor e modelo, chave, limites, aplicação das propostas, provedor reserva, uso do dia e medição. **Na demonstração é só leitura**: o provedor de teste fica ligado e fixo. | Quem tem permissão de configurações |
| **Tour guiado: Parte 4** | Menu → Ajuda → Tour guiado → Parte 4 | Guia a primeira experiência com o agente, no fluxo de exemplo. | Perfil de desenho, com o agente ligado |
| **Base de conhecimento** | Menu → Base de conhecimento → Agente de IA | Esta documentação. | Todos |

## Processo 1: primeiro uso (ciência)

1. Você abre o editor de um **rascunho** e clica em **Agente de IA**.
2. O painel mostra **Antes de usar o agente**: o que ele recebe (o pedido e a definição do rascunho) e o que **nunca** recebe (solicitações, respostas, anexos, dados de pessoas, e-mails, senhas), e para qual provedor os pedidos vão.
3. Clique em **Entendi, continuar**. A ciência fica registrada **uma vez por pessoa**; o aviso não volta.

No diálogo **Novo fluxo** o mesmo aviso aparece antes do primeiro pedido, se você ainda não deu a ciência.

## Processo 2: pedido, proposta, revisão, aplicação e Desfazer

Este é o ciclo principal. Cada etapa tem uma garantia.

| # | O que acontece | Garantia |
|---|---|---|
| 1 | Você escreve o pedido e clica em **Enviar** (ou Ctrl+Enter). | O contador mostra o limite de caracteres e os "pedidos de hoje". Se o texto parece ter dado pessoal, o painel avisa antes de enviar. |
| 2 | O pedido entra numa **fila própria** (`ai`). O painel mostra "preparando" e você pode continuar usando o editor. | Um pedido lento não para as outras filas. Dá para cancelar. |
| 3 | O servidor monta o contexto (rascunho + validação), consulta o provedor e **valida a resposta**. | Resposta inválida é recusada por inteiro. O agente tenta **se corrigir uma vez** antes de desistir. |
| 4 | Chega a **proposta**: uma lista de itens, cada um com o que muda e avisos. | **Nada foi aplicado ainda.** |
| 5 | Você revisa: marca ou desmarca itens, clica num item para vê-lo no diagrama e no formulário, ou usa **Pedir ajuste**, **Gerar de novo** ou **Descartar**. | Se o rascunho mudou desde o pedido, a proposta fica **desatualizada** e o aplicar é bloqueado. |
| 6 | Clique em **Aplicar selecionadas (n)**. | O servidor valida cada item **de novo**. Todos os itens viram **um único evento** no histórico. |
| 7 | Se não gostou: **Desfazer o que o agente aplicou**. | **Um Desfazer reverte tudo** o que aquele pedido aplicou. |

**Quando o agente não pode ajudar:**

- **Versão publicada** (somente leitura): o agente fica indisponível para propor, mas ainda **explica**.
- **Rascunho em edição por outra pessoa**: o agente só explica. A edição é exclusiva.
- **Limite do dia**: o botão mostra "limite" e o pedido é recusado até a meia-noite.
- **Pedido que o agente não sabe fazer** (por exemplo, gateway inclusivo ou evento de mensagem): volta como **não suportado**, com explicação.

## Processo 3: explicar um problema de validação

1. No editor, a validação acusa um problema (por exemplo, "caminho sem fim").
2. Clique em **Perguntar ao agente** ao lado do problema.
3. O agente responde em **texto simples**: o que o problema significa e o que falta. Se a correção cabe no que ele sabe fazer, **propõe a correção** para você revisar.
4. O modo **explicar** funciona também em versão publicada e em rascunho em edição por outra pessoa, usa a mesma cota diária e a mesma ciência.

## Processo 4: montar um fluxo novo

1. Em **Catálogo → Novo fluxo**, escolha **Montar o fluxo com o agente de IA**, dê nome e área e descreva o fluxo.
2. O sistema cria o fluxo em branco e abre o editor, já com o primeiro pedido enviado.
3. O agente propõe um fluxo completo: etapas (reaproveitando as que já existem), decisões por valor, campos de vários tipos, grupos existentes, **descrição e ícone**. Antes de aplicar, leia a caixa **"o agente assumiu coisas"**.
4. Aplique, ajuste com novos pedidos ou descarte. A descrição e o ícone ficam no cadastro do fluxo: o Desfazer não os reverte.

## Processo 5: remover etapa ou campo com o impacto à vista

1. Peça "remova a etapa X" ou "tire o campo Y".
2. A proposta chega com o item **desmarcado** e mostra **o que depende dele**: rotas, condições, regras de decisão, mapeamentos, campos de outras etapas.
3. Se há dependência bloqueante, o agente **recusa** em vez de quebrar o fluxo. Se há dependência que dá para ajustar, ele avisa.
4. Você marca o item de remoção de propósito. Nada é removido sem essa marca.

## Processo 6: definir quem executa a tarefa

O agente escolhe um dos cinco modos de "Quem executa", sempre com revisão: **grupo**, **quem abriu a solicitação**, **gestor de quem abriu**, **pessoa indicada num campo** e **regra de decisão publicada**. Ele **não cria** grupo nem regra, não completa lacunas por inferência e nunca recebe dados de pessoas. Grupo arquivado não pode ser escolhido. Configuração incompleta pode ser aplicada ao rascunho, mas o validador **barra a publicação** até completá-la.

## Processo 7: campos, layout, pacotes e consulta externa

- **Campos**: cria e ajusta campos (texto, seleção, CPF, calculado, visível sob condição). O agente manda só propriedades; o servidor monta o componente com o padrão do editor e passa tudo pelo mesmo sanitizador do salvamento.
- **Organizar o formulário** em seções de 1 a 3 colunas, **sem mudar nenhum campo**, só a posição.
- **Pacotes prontos** (hoje o plano de ação) e **consulta externa** (por código ou matrícula), só com fontes ativas e autorizadas.

## Processo 8: etapas especiais

Integração (com operação existente e ativa), espera por duração ou até a data de um campo, prazo (SLA) de tarefa, chamada de outro fluxo (subprocesso), e-mail da etapa, devolução e **aprovação por várias pessoas**. Em todas, o agente só usa o que já existe e avisa o que falta completar.

## Processo 9: regras de decisão e visibilidade

O agente transforma uma política ("até 5 mil o gestor aprova...") em **regra de decisão em rascunho**, liga a regra à etapa e controla a **visibilidade** da etapa por grupo ou por regra sobre campos. A regra **nunca é publicada pelo agente**, vem **desmarcada** e **o Desfazer não a desfaz**. Publicar a regra continua com você, em Administração → Regras de decisão.

## Processo 10: aplicação automática de baixo risco (opcional)

Num ambiente com provedor real, administradores podem ligar a **aplicação automática de baixo risco**: propostas só de texto (rótulo, descrição, texto de exemplo de campo, nome e descrição de etapa) são aplicadas sem esperar a revisão. Cada pessoa pode manter a confirmação manual nas **Preferências** do painel. Tudo aparece no histórico e se desfaz com o mesmo controle. **Na demonstração esta opção fica desligada**: toda proposta exige revisão.

## Processo 11: administrar, limitar e medir

- **Ligar**: salvar, **Testar conexão** (mínimo, sem dado de fluxo, 15 s) e só então ligar. Mudar provedor, modelo ou chave invalida o teste.
- **Provedor reserva**: segundo provedor que assume em falha de provedor, tempo esgotado ou limite de chamadas. Nunca para chave inválida.
- **Limites**: pedidos por pessoa por dia, tamanho do pedido e guarda das conversas (o agendador apaga as vencidas de hora em hora).
- **Medição**: pedidos, propostas, taxa de aplicação e de desfeito, tempo, tokens e custo estimado (se houver preço informado). Nunca guarda texto.
- **Avaliação**: `php artisan bpm:ai-eval` roda casos sintéticos para saber se uma troca de modelo ou de prompt piorou o agente.

## O que muda na demonstração

| Ponto | Organização com provedor real | Demonstração |
|---|---|---|
| Provedor | O que o administrador configurou | **Mock**, fixo |
| Ligar e desligar | Administrador, depois do teste de conexão | Sempre ligado; não dá para alterar |
| Chave de API | Cofre de segredos, somente escrita | Não existe |
| Provedor reserva | Opcional | Desligado |
| Aplicação automática | Opcional | Desligada (sempre revisão) |
| Resposta | Do provedor | **Simulada**, escolhida por **marcador** no pedido |
| Limite por pessoa | Configurável | O mesmo padrão (30 por dia) |

O motivo da trava é de segurança: na demonstração o visitante entra como administrador, e uma chave real ficaria exposta. Com o mock não há chave nem rede.
