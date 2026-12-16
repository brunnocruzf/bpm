# Agente de BPMN (IA): guia do administrador

O agente ajuda quem desenha fluxos a montar etapas, rotas, condições, "quem executa" e campos de formulário a partir de um pedido em texto. Por padrão, toda proposta exige revisão e confirmação. Cada aplicação vira um único evento do histórico e pode ser revertida com um único Desfazer. Decisões em [ADR-0030](adr/0030-agente-bpmn-ia.md).

## Situação atual: só o provedor de teste (e a demonstração roda com ele)

Provedores reais (Anthropic e compatíveis com a API da OpenAI) ficam **bloqueados** até a aprovação de DPO e Segurança (pendências 17 e 28 de [pendencias-validacao.md](pendencias-validacao.md)). Enquanto `BPM_AI_REAL_PROVIDERS` não for `true`, o teste de conexão de um provedor real responde `409 ai_provider_not_approved` e nenhuma chamada externa acontece. O provedor **mock** é determinístico e não usa rede: serve à homologação e à stack local.

Não configure nem teste chave real antes das aprovações.

## Como configurar (Configurações → Agente de BPMN (IA))

1. Escolha o provedor e o modelo. Para o compatível com OpenAI, informe também o endereço do serviço.
2. Cadastre a chave de API (somente escrita: ela vai ao cofre de segredos e nunca volta em tela, log ou auditoria). O provedor mock não usa chave.
3. Ajuste os limites: pedidos por pessoa por dia (padrão 30), tamanho máximo do pedido (padrão 2.000 caracteres) e guarda das conversas (padrão 30 dias).
4. Salve com o agente desligado e use **Testar conexão**. O teste é mínimo, sem dado de fluxo, com limite de 15 segundos. Falhas voltam com um código: `credential_invalid`, `target_blocked`, `timeout`, `throttled` ou `provider_error`.
5. Só então ligue. Ligar exige um teste bem-sucedido **dos valores salvos**: mudar provedor, endereço, modelo ou chave invalida o teste.

Desligar é imediato e não apaga nada. **Na instância de demonstração o agente fica ligado, mas só com o provedor mock**: a configuração é fixa (tela somente leitura), não há chave, reserva nem aplicação automática, e qualquer configuração real salva antes é ignorada ([ADR-0032](adr/0032-agente-ia-na-demonstracao.md)). O visitante entra como administrador, por isso uma chave real continua proibida ali.

## O que é enviado ao provedor

O provedor recebe o pedido, a definição atual da versão, o foco indicado e o resultado da validação. A definição inclui etapas, rotas, grupos e a configuração dos campos dos formulários. A validação inclui até 30 problemas, com gravidade, código, mensagem e etapa. O sistema exclui dados de execução, como solicitações, respostas de formulário e anexos, assim como credenciais, e-mails de cadastro e segredos. Cada pessoa registra ciência no primeiro uso e deve evitar escrever dados pessoais nos pedidos.

Ao continuar um fio, o provedor recebe até seis turnos anteriores da mesma pessoa na mesma versão. Cada turno leva até 1.000 caracteres do pedido, até 1.000 da resposta e uma linha com o resultado, incluindo os títulos dos itens aplicados. O orçamento padrão é de 4.000 tokens estimados (`BPM_AI_THREAD_MAX_TOKENS`). Se o histórico exceder o limite, saem os turnos mais antigos. A memória usa texto e a definição enviada é sempre a atual. O prazo de guarda do fio acompanha o das conversas.

Ao pedir um ajuste, o provedor também recebe o resumo e os títulos dos itens da proposta indicada.

Para provedores externos, o destino precisa passar pela política de destinos e constar em `BPM_INTEGRATION_ALLOWED_HOSTS`, inclusive o host da Anthropic. O agente não é uma conexão REST, então não usa a exceção de host declarado pelo cadastro (ADR-0016). Redirecionamentos não são seguidos e a chave nunca vai na URL.

## Dados pessoais no pedido

O texto do pedido sai para o provedor e fica guardado na conversa pelo prazo de retenção, então o sistema olha o que a pessoa escreveu antes de criar a conversa. Procura **CPF** e **CNPJ** (só com dígito verificador válido e sem sequência repetida), **e-mail** e **telefone brasileiro** (celular com ou sem máscara e com ou sem +55; fixo com máscara). Nomes, endereços e outros dados não são detectados.

- **Aviso que a pessoa confirma**: achou algo, o pedido volta com 409 `ai_prompt_personal_data` e a lista de **tipos e quantidades** (nunca o valor), sem criar conversa e **sem gastar o limite do dia**. Para seguir, a tela reenvia o mesmo pedido com `confirmPersonalData: true`. A auditoria `ai.requested` registra então `personalDataConfirmed` e só os tipos e as contagens. O mesmo vale para "pedir ajuste" e "gerar de novo".
- **Bloqueio por configuração**: com `BPM_AI_BLOCK_PERSONAL_DATA=true` a confirmação não vale e o pedido volta com 422 `ai_prompt_personal_data_blocked`. Não há tela para isso.
- **Ordem das verificações**: autorização, ciência, tamanho do pedido, dados pessoais e, por último, o limite do dia.
- Falso positivo é melhor que deixar passar: um número de telefone no formato de celular pode ser acusado mesmo sendo outro número. A detecção é uma ajuda, não uma garantia: continue orientando a não escrever dados de pessoas no pedido.

## Explicar problemas de validação

O agente recebe o resultado do validador de rascunho e o usa para responder "por que a validação acusa caminho sem fim?" e "o que falta para publicar?" com uma explicação em português simples; quando a correção cabe no que ele sabe fazer, propõe a correção. Ele não inventa problemas que o validador não acusou. Em fluxo novo ele ignora os problemas esperados do esqueleto. Provedor de teste: `#mock:explain` (explica o primeiro problema real do rascunho).

## Conversa com memória, foco e modo explicar

Na API, use `threadId` para continuar uma conversa mesmo após aplicar itens e mudar o rascunho. Um pedido sem fio começa outra conversa. Ajustar ou gerar novamente um pedido continua o fio de origem. O foco pode identificar uma etapa, um campo ou uma rota da versão atual.

O modo `explain` responde em texto. Designers e administradores podem usá-lo em uma versão publicada ou em um rascunho em edição por outra pessoa. O modo usa a mesma cota diária e exige a mesma ciência. O simulador `#mock:explain` cita uma etapa da versão.

## O que o agente faz com o que já existe

Além de criar etapas, rotas, condições e campos, o agente altera o **texto** do que já está no rascunho: o rótulo, o texto de ajuda, o texto de exemplo e a obrigatoriedade de um campo de formulário, e o nome e a descrição de uma etapa. A **chave** de um campo (e a de uma etapa) nunca muda, porque condições de rota, regras de decisão, mapeamentos e respostas de solicitações a usam: um pedido para "renomear" um campo muda só o rótulo, e o agente explica isso. Tipo, validações e qualquer outra propriedade do campo não são tocados. Campos dentro de um repetidor (colunas) também podem ser editados e ganhar colunas novas. Remover campo ou etapa é feito com o impacto à vista (seção "Remover etapa e campo").

## O que o agente nunca faz

Publica, testa o rascunho, mexe em versão publicada, em configurações, em grupos ou em integrações. Ele não cria grupo: se faltar um, avisa. Respostas fora do formato ou com etapa, campo, operador ou grupo inexistente são recusadas por inteiro, sem mudança parcial.

## Operação

- **Fila própria `ai`**, com worker próprio dentro do serviço `queue-worker` (conexão `database_ai`), para um pedido lento não parar as outras filas. O SPA acompanha por polling, sem prazo próprio.
- **Tempo do provedor**: `BPM_AI_REQUEST_TIMEOUT` (segundos, de 60 a 3300; padrão 1800 = 30 minutos) é o único ajuste. O timeout do job (+60 s), o `retry_after` da conexão `database_ai` (+180 s) e o prazo para dar um pedido preso como falho (+300 s) derivam dele. O teste de conexão fica em 15 s. Esperar 30 minutos na gaveta é muito: se o provedor for lento por fila, 5 a 10 minutos (300 a 600) costuma bastar.
- **Uso do dia**: pedidos, pessoas e maior uso por pessoa, desde a meia-noite local. Só resultados válidos do provedor contam; falha de provedor não consome o limite.
- **Guarda**: o agendador apaga de hora em hora as conversas vencidas (`bpm:ai-purge`) e encerra pedidos presos em "preparando" há mais de 30 minutos. O histórico do rascunho e a auditoria continuam.
- **Auditoria**: pedido, proposta, aplicada e descartada, com quem, quando, rascunho e resumo. O texto do pedido **não** entra na auditoria; fica só na conversa de quem pediu. O evento no histórico do rascunho leva um resumo de até 160 caracteres do pedido.

## Integração, espera, descrição e prazo

O agente também propõe estas mudanças, sempre para você revisar antes de aplicar:

- **Etapa de integração**: acrescenta uma etapa que chama uma integração **que já existe e está ativa** (a lista `operations` que o agente recebe tem só a chave, o rótulo e os nomes das variáveis de entrada e saída). O agente **nunca cria** conexão, mapeamento nem operação, e uma operação inexistente ou inativa recusa a proposta inteira. Sem operação escolhida, o item vem com o aviso "Selecione a integração executada pela etapa." A etapa tem uma única saída.
- **Etapa de espera**: por **duração** (dias, horas e minutos, de 1 minuto a 365 dias; por exemplo "2 dias" ou "4 horas") ou **até a data de um campo** do formulário que seja do tipo data. Qualquer outra forma recusa a proposta.
- **Descrição** da etapa nova (até 2.000 caracteres, sem HTML), em qualquer tipo de etapa.
- **Prazo (SLA) de uma tarefa**: valor, unidade (horas, dias, horas úteis ou dias úteis) e lembrete a uma porcentagem do prazo (10% a 95%). Só isso: a mudança de prazo **preserva o resto da configuração da etapa** (devolver, passar, avisos, escalonamento, ação no vencimento e plano de ação existentes não são tocados) e troca o prazo antigo em dias, se houver. Em horas ou dias **úteis**, o fluxo precisa de calendário (do fluxo ou o padrão da organização); sem ele o item vem com o aviso para associar um calendário, e o validador de rascunho acusa o erro até isso ser feito.
- **O que o agente não faz**: criar integração ou mapeamento, escalonamento, ação no vencimento, plano de ação, gateway inclusivo, evento de mensagem. Um pedido assim volta como "não suportado", com a explicação. Chamada de outro fluxo e aprovação por várias pessoas, que antes ficavam aqui, hoje o agente propõe (seção a seguir).
- **Provedor de teste**: os marcadores `#mock:integration`, `#mock:timer` e `#mock:sla` mostram cada proposta sem provedor real.

## Subprocesso, e-mail da etapa, devolução e aprovação por várias pessoas

Quatro configurações de etapa que antes só o editor fazia agora podem vir em propostas do agente, sempre para você revisar antes de aplicar:

- **Chamar outro fluxo (subprocesso)**: etapa nova que abre uma solicitação de outro fluxo **publicado e implantado** — a lista "callableFlows" do contexto e a ferramenta `list_flows` só têm esses, e nunca o próprio fluxo nem um que chame este de volta. O agente chama sempre a versão publicada mais recente. Ele também mapeia campos: `inputs` leva um campo deste fluxo a um campo do formulário de abertura do fluxo chamado; `outputs` traz um campo do fluxo chamado de volta a um campo deste fluxo, só quando a etapa espera o fluxo terminar. Chave inexistente de qualquer lado recusa a proposta. Entrada **obrigatória** do fluxo chamado sem origem não recusa: o item vem com o aviso "Faltam entradas obrigatórias do fluxo chamado: «rótulos»." e você completa o mapeamento depois. Sem fluxo escolhido, o aviso é "Escolha o fluxo que a etapa vai chamar.".
- **E-mail da etapa**: liga ou desliga o aviso por e-mail a quem recebe a tarefa, troca o assunto (até 200 caracteres) e o corpo (até 4.000) e, em tarefa de grupo, escolhe se o e-mail vai a cada membro ou à caixa do grupo. O texto só usa os oito placeholders permitidos ({{organizacao}}, {{fluxo}}, {{protocolo}}, {{etapa}}, {{grupo}}, {{responsavel}}, {{prazo}}, {{link}}), o corpo precisa de {{link}} e **nunca leva dado do formulário** (valor, descrição, CPF, anexo): se pedirem, o agente explica que o e-mail traz só o resumo e o link protegido da tarefa, e propõe o texto sem o dado. A prévia mostra o texto renderizado com valores marcados como exemplo, nunca dado real; o texto gravado não vai ao provedor.
- **Devolução**: liga ou desliga "permitir devolver a solicitação a uma etapa anterior" numa tarefa. A etapa de abertura não devolve (não há etapa anterior para onde ir) e uma aprovação por várias pessoas não devolve: cada aprovador só vota.
- **Aprovação por várias pessoas**: etapa nova desse tipo, ou transformação de uma tarefa que já existe. Os aprovadores vêm de um **grupo** que existe ou de um **campo de pessoa** do formulário — nunca de uma lista de pessoas. O modo é paralelo ou em sequência; a regra, todos aprovam, maioria, a primeira resposta ou um mínimo de 1 a 20 ("dois dos três diretores" é mínimo 2 no grupo da diretoria); há ainda se uma reprovação já encerra a etapa, se o aprovador vê quem já votou e qual campo decide. O formulário da etapa precisa de um campo de escolha **obrigatório** com as opções Aprovar e Reprovar: sem ele, o item vem com o aviso para incluir (o campo pode vir na mesma proposta), e "Quem executa" fica no modo grupo. A aprovação simples da etapa, se existir, continua como está — as duas convivem na configuração.
- **O que o agente não faz aqui**: criar fluxo, grupo ou campo de pessoa; escolher pessoas; caminho de erro de integração (não existe no produto); editar os modelos globais de e-mail.
- **Provedor de teste**: `#mock:call_flow`, `#mock:notify`, `#mock:return` e `#mock:multi_approval`.

## Layout do formulário, pacotes e consulta externa

Três operações de formulário que antes só o editor fazia:

- **Organizar o formulário**: o agente reúne os campos em seções (painéis), com 1 a 3 colunas por seção, numa tarefa que já existe ou foi criada na mesma proposta. **Nenhum campo muda** — nem chave, tipo, validação ou regra: só a posição. Os campos não citados ficam no fim do formulário, fora das seções, e o item diz quantos são. Se o formulário tiver condição de exibição em um painel, grupo de campos ou colunas, a reorganização é **recusada sem alterar nada** (os campos herdariam outra visibilidade).
- **Pacotes prontos**: incluir um pacote ativo com bloco pronto (hoje o **plano de ação**) em vez de recriar os mesmos campos à mão. O bloco inserido é o mesmo que a paleta do editor coloca; se o pacote já está no formulário, a proposta é recusada. O pacote **AX 2012 não tem bloco**: entra pela consulta (abaixo).
- **Consulta externa**: campo de consulta (por código do item, por matrícula...) ligado a uma fonte **ativa e autorizada** — as fontes AX dos pacotes ativos, consultas internas como a de colaborador pela matrícula, endpoints publicados e mapeamentos. O campo preenche campos de destino que já existem (ou foram criados antes na mesma proposta). Campos da fonte marcados só-no-servidor (os ids internos da consulta de colaborador) nunca entram no preenchimento. A consulta exige o **pacote AX 2012 ativo**, inclusive a interna. O agente nunca cria fonte, conexão nem mapeamento.
- **Provedor de teste**: `#mock:layout`, `#mock:package` e `#mock:lookup`.

## Regras de decisão e visibilidade da etapa

- **Criar regra de decisão**: políticas como "até 5 mil o gestor aprova; de 5 a 20 mil, o diretor; acima, o comitê" viram uma tabela com colunas de entrada, linhas e linha padrão (até 8 colunas e 40 linhas por proposta; cada célula segue a gramática de sempre — comparadores, "e"/"ou", vazio = qualquer valor). A regra **nasce como rascunho** e **nunca é publicada pelo agente**: o item da proposta vem **desmarcado** e avisa que o **Desfazer não desfaz a regra** (ela é um objeto próprio, fora do histórico do fluxo). Publicar continua sendo com você, em Regras de decisão, depois do diff e dos testes.
- **Usar a regra**: na atribuição de uma etapa ("Quem executa" por regra, como já era com as publicadas — agora também com a criada na mesma proposta) ou numa decisão (gateway), ligando cada coluna a um campo. As saídas da decisão continuam sendo rotas com condição sobre o **resultado** da regra. Enquanto a regra não estiver publicada, o item da etapa vem com o aviso "Publique a regra «nome» em Regras de decisão antes de publicar este fluxo" — e o validador do fluxo também barra a publicação até lá.
- **Visibilidade da etapa**: deixar a etapa visível só para **grupos** que existem, ou visível/oculta por **regra sobre campos** de etapas anteriores (incluída a de abertura). Nunca por lista de pessoas e nunca na etapa de abertura. A prévia diz em português ("Visível só para o grupo Financeiro", "Oculta quando o campo Tipo for igual a Confidencial").
- **Apagar regra criada e não publicada**: `DELETE /admin/decision-tables/{id}` apaga só regra que **nunca foi publicada** e **não é usada** em nenhum fluxo (nem em rascunho); publicada ou em uso, recusa com 409. Depois de um Desfazer, a conversa guarda os ids das regras criadas (`applied.createdDecisionTables`) para a tela poder oferecer apagar a que o agente criou.
- **Provedor de teste**: `#mock:decision_table` (regra de alçada ligada à etapa) e `#mock:visibility`.

## O que o agente consulta (ferramentas de leitura)

Com um provedor que aceita ferramentas, o agente **consulta** a definição antes de propor, em vez de receber tudo de uma vez: o resultado da validação, a configuração de uma etapa e o formulário dela, os grupos, as integrações ativas, as regras de decisão **publicadas**, os pacotes de formulário ativos, os fluxos publicados do catálogo e trechos da base de conhecimento (até 5, curtos). É tudo **definição** (nomes, chaves, rótulos, estrutura): nunca solicitações, respostas, anexos, pessoas, e-mails, segredos nem endereços de conexão. As ferramentas só leem; escrever continua sendo "propor, a pessoa revisa, aplica, desfaz".

- **Limite**: no máximo 6 consultas por pedido e o tempo do pedido; passou disso, o pedido termina com o que houver. O pedido continua contando **um** no limite diário, e os tokens e o tempo de todas as voltas entram na medição.
- **Resposta**: a proposta final chega por uma ferramenta de saída estruturada ("propose"), não mais como JSON no meio do texto. O que o agente pode propor não mudou.
- **`BPM_AI_TOOL_MODE`**: `auto` (padrão) usa as ferramentas quando o provedor suporta; `off` desliga sem deploy de código e o agente volta à chamada única de antes.
- **Provedor que recusa ferramentas** (erro 400/422 ou resposta vazia): o pedido é repetido uma vez sem ferramentas, a recusa é lembrada por 1 hora para aquele provedor e modelo, e o pedido nunca falha por isso. A conversa registra que seguiu sem ferramentas.
- **Medição**: em Configurações aparecem o número de consultas e as ferramentas mais chamadas, só por nome; os argumentos e os resultados nunca são guardados nem auditados.
- **Provedor de teste**: `#mock:tools` faz duas consultas (validação e grupos) e propõe pela ferramenta de saída.

## O agente corrige a própria resposta

Quando o validador recusa o que o provedor respondeu (uma etapa, um campo ou um operador que não existe, uma propriedade fora da lista) ou quando a proposta, ao ser aplicada, **deixaria o fluxo com um erro novo de estrutura** (uma etapa sem saída, um fim que não se alcança, uma condição que cita um campo inválido), o agente **tenta de novo uma única vez**, já sabendo o motivo. A pessoa não percebe a segunda tentativa, só vê a proposta; o cartão da conversa indica que foi corrigida, com uma frase curta.

- **Não gasta outro pedido** do limite do dia. O custo (tokens, tempo e consultas) das duas chamadas entra nas métricas, junto da **taxa de sucesso da correção**.
- **Se a segunda resposta também falha**: por recusa, a pessoa vê a mensagem da segunda recusa; por erro novo no fluxo, chega a proposta original **com o erro no item afetado**, para ela decidir.
- **Não corrige** o que o agente deixa pendente de propósito (grupo de contingência, grupo de um resultado, formulário vazio) nem o que é "não suportado".
- **Desligar**: `BPM_AI_SELF_CORRECTION=false`, sem deploy de código. A simulação que descobre o erro novo nunca grava nada, não gera histórico, auditoria do editor nem e-mail.
- **"Corrija os erros do fluxo"**: o agente lê o resultado da validação e propõe só o que cabe nas operações permitidas; o resto ele explica por escrito.
- **Provedor de teste**: `#mock:self_correct` (erra e depois acerta) e `#mock:self_correct_fail` (erra duas vezes).

## Contexto compacto, cache e custo

Um fluxo grande não é enviado inteiro a cada pedido. Acima do orçamento (`BPM_AI_CONTEXT_BUDGET_TOKENS`, padrão 30.000 tokens estimados; o padrão é conservador e deve ser revisto com o tamanho real que a tela de métricas mostra) o rascunho vai **compactado** ao provedor: a etapa em foco, as vizinhas (até 2 saltos) e as etapas citadas pelo nome no pedido seguem completas, as demais viram uma linha (nome, tipo, grupo, número de campos e se têm condição), e as rotas e os grupos vão sempre inteiros. O agente consulta o detalhe de uma etapa resumida pela ferramenta de leitura. A resposta continua sendo validada contra o rascunho completo.

- **Fluxo que não cabe**: se nem o contexto mais compacto cabe, o pedido termina com "O fluxo é grande demais para um único pedido. Aponte uma etapa ou peça por partes.", **sem chamar o provedor e sem gastar o limite do dia**.
- **Cache de prompt** (provedor Anthropic): o texto fixo do agente é marcado como cacheável (`BPM_AI_PROMPT_CACHE`, padrão ligado), o que reduz custo e tempo dos pedidos seguidos. Antes de ligar em produção, confira na documentação do modelo configurado o tamanho mínimo cacheável e o tempo de vida do cache. Nos provedores compatíveis com a OpenAI, só são registrados os tokens em cache que o provedor informar.
- **O que o administrador vê** (Configurações, métricas): tokens lidos e gravados no cache, a **taxa de acerto do cache** (também por dia e por modelo), o tamanho médio e o máximo do contexto enviado e quantos pedidos foram compactados. Os preços de cache (leitura e gravação, por milhão de tokens) são opcionais e, preenchidos, entram no custo estimado; mudar preço não invalida o teste de conexão.

## Criar fluxo novo

O agente também monta um **fluxo inteiro** a partir de uma descrição. O caminho é: a pessoa cria o fluxo em branco (nome e área são dela), abre o editor e faz o primeiro pedido marcado como "fluxo novo" (`origin: new_flow`).

- **Quando vale**: só para o fluxo recém-criado e ainda em branco, isto é, a versão 1 em rascunho com exatamente as etapas Início, Etapa 1 e Fim, o formulário da Etapa 1 vazio, e o pedido feito por quem criou o fluxo. Qualquer outra situação recusa com a mensagem "Esta opção só vale para um fluxo recém-criado e ainda em branco.". Enquanto a proposta não for aplicada (ou depois de descartada ou desfeita), o ajuste e o "gerar de novo" continuam valendo; depois de aplicada, os próximos pedidos são do editor comum.
- **Limites maiores só para fluxo novo**: até 40 mudanças por proposta (25 no editor) e até 8.000 tokens de resposta (`BPM_AI_NEW_FLOW_MAX_OUTPUT_TOKENS`, padrão 8000; 4.000 no editor). O pedido de fluxo novo conta como **um** pedido no limite diário.
- **O que o agente faz**: reaproveita a Etapa 1 como a primeira tarefa (renomeia, descreve e acrescenta os campos), cria as demais etapas, liga a última ao Fim, põe condição em cada saída de uma decisão, indica quem executa cada tarefa **só com grupos que já existem**, cita no texto as premissas que assumiu e pergunta o que faltou. Um pedido vago ("faça tudo") volta como pergunta, sem proposta.
- **Descrição e ícone do fluxo**: o agente só preenche o que estiver **vazio**, nunca sobrescreve o que a pessoa definiu (descrição de até 240 caracteres e um ícone da lista do sistema). O nome e a área nunca mudam. Como descrição e ícone ficam no cadastro do fluxo, o **Desfazer não os reverte** (o item da proposta avisa).
- **Resposta cortada**: se o provedor interrompe a resposta no limite de tokens, o pedido volta como "A resposta veio incompleta. Peça um fluxo menor ou tente de novo." (e não como falha do provedor).
- **Depois de aplicar**: o servidor roda o validador do fluxo e devolve o resultado. O que a pessoa ainda precisa fechar (grupo de contingência, condição, grupo de um resultado etc.) aparece como aviso em cada item.
- **Disponibilidade antes de existir um rascunho**: `GET /ai-agent/availability` responde `forbidden`, `organization_disabled`, `daily_limit_reached` ou `available`, com o uso do dia, o limite, o tamanho máximo do pedido e se a ciência ainda é exigida.
- **Provedor de teste**: `#mock:new_flow` devolve um fluxo de compra completo (etapa reaproveitada, decisão por valor, campos de vários tipos, grupos existentes, descrição e ícone).
- **Fora desta entrega**: criar o fluxo a partir de arquivo, documento ou imagem, escolher nome ou área, criar grupos, publicar.

## Campos do formulário

O agente cria campos novos e ajusta campos que já existem, sempre para você revisar antes de aplicar. Ele nunca escreve o formulário em Form.io: manda só as propriedades abaixo e o servidor monta o componente com o padrão do editor e passa tudo pelo mesmo sanitizador do salvamento do editor.

- **Tipos que cria**: texto, texto longo, número, **moeda**, e-mail, **telefone**, caixa de seleção, data e hora, **hora**, **lista suspensa, opção única e várias opções**, **CPF**, **CNPJ**, **CEP**, **anexo** e **ciência (li e concordo)**. O CPF nasce sensível. Pessoa, consulta, tabela (repetidor) e componentes de layout continuam só no editor: o pedido volta como "não suportado".
- **Listas**: de 2 a 50 opções, com rótulo e (opcional) valor. O valor é derivado do rótulo (minúsculas, sem acento, com `_`) e nem valores nem rótulos se repetem. Ao editar uma lista, o agente reenvia a lista inteira: os itens com o mesmo rótulo mantêm o valor. **Não dá para tirar uma opção usada** em condição de rota, em regra de exibição de outro campo ou em regra de decisão: a proposta é recusada dizendo onde ela é usada.
- **Limites**: tamanho mínimo e máximo em texto (0 a 5000) e valor mínimo e máximo em número e moeda. Anexo: vários arquivos ou um só e tamanho máximo de 1 a 20 MB. **Sem expressão regular, máscara livre nem JavaScript.**
- **Regra de exibição**: "Aparece quando Tipo de despesa é igual a Outro", com uma ou mais condições (até 10, todas ou qualquer uma) sobre outros campos do mesmo formulário. Em campo de lista, vale o rótulo ou o valor de uma opção que existe.
- **Campo calculado**: soma, subtração, multiplicação, divisão, menor, maior, arredondamento e diferença em dias entre duas datas, só em número e moeda, citando campos do mesmo formulário e sem ciclo entre campos calculados. O campo calculado nasce somente leitura e nunca obrigatório. Soma de coluna de tabela fica para o editor.
- **Preview**: cada item mostra, em português, o que vai mudar ("mínimo 3 e máximo 20 caracteres", "Aparece quando…", "= Quantidade × Preço unitário") e, nas edições, o antes e o depois.
- **Listas muito grandes**: acima de 300 opções no formulário inteiro, as listas seguintes vão ao provedor cortadas, e o agente avisa em vez de editá-las.
- **O que não faz**: mudar a chave ou o tipo de um campo, criar repetidor novo, campo de pessoa ou de consulta e tornar um campo sensível pesquisável.
- **Provedor de teste**: `#mock:field_select`, `#mock:field_cpf`, `#mock:field_calculated` e `#mock:field_visible`.

## Remover etapa e campo

O agente propõe remover uma etapa ou um campo (inclusive uma coluna de um repetidor), sempre **mostrando antes o que depende dele**. Nada é removido sem a pessoa marcar: os itens de remoção chegam **desmarcados**, ao contrário dos demais.

- **Etapa**: as rotas são reconectadas pelo mesmo serviço do editor (quem chegava à etapa passa a ir para a seguinte, mantendo as condições); o item mostra as rotas que vão ser criadas. Uma decisão removida deixa as saídas dela sem destino, e isso o impacto acusa. O **início**, a **última tarefa de pessoa** e o **último fim** nunca são removidos.
- **Campo**: sai do formulário pelo mesmo caminho do salvamento do editor. Remover um repetidor leva as colunas dele junto.
- **Impacto**: o servidor simula a proposta no rascunho, numa transação que é sempre desfeita, e compara o resultado do validador de rascunho com e sem a remoção. O item mostra "onde era usado" (condições de rota, regra de exibição de outro campo, fórmula, "Quem executa", regra de decisão, mapeamentos, ação ao vencer o prazo e plano de ação, rota sem saída). O que **vira erro** (o fluxo ficaria quebrado) recusa a proposta inteira, dizendo o que quebraria; o que é **só aviso** entra no item como "vai ficar pendente" e a pessoa decide.
- **Sem conflito na mesma proposta**: remover uma etapa e criar rota para ela, ou remover um campo e usá-lo em outra mudança da mesma proposta, é recusado.
- **Pedidos amplos** ("limpe o formulário"): o agente propõe poucos itens e pergunta o resto.
- **Desfazer**: um único Desfazer devolve a etapa, as rotas e o formulário. Se uma remoção da proposta falhar na hora de aplicar, nada é aplicado.
- **Repetidor**: o agente edita as colunas (rótulo, ajuda, exemplo, obrigatoriedade e os atributos dos campos), acrescenta colunas a um repetidor que já existe e remove colunas. Não cria repetidor novo, nem regra de exibição ou fórmula dentro dele, nem ciência.
- **Fora desta entrega**: mover etapa, remover o formulário inteiro, remover grupo, integração ou regra de decisão.
- **Provedor de teste**: `#mock:remove_stage` e `#mock:remove_field` (o impacto vem do rascunho real).

## Quem executa a tarefa (cinco modos)

O agente escolhe o modo de "Quem executa" de uma tarefa, nova ou existente, sempre com revisão antes de aplicar:

- **Grupo**: um grupo que já existe.
- **Quem abriu a solicitação** e **gestor de quem abriu** (com a opção de excluir quem abriu).
- **Pessoa indicada num campo**: de 1 a 3 referências de usuário que o formulário já obtém por consulta de colaborador e que sejam preenchidas numa etapa anterior à tarefa. Um campo comum, ou do tipo "pessoa" digitado, não serve. O agente recebe só a chave e o rótulo da referência, nunca dados de pessoas.
- **Regra de decisão**: só regra **com versão publicada**. O agente mapeia **todas** as colunas da regra para campos existentes que não sejam sensíveis e pode indicar o grupo de cada resultado.

Regras de segurança:

- O agente **não cria** regra de decisão nem grupo e **não completa lacunas por inferência**. Regra, coluna, resultado, grupo ou referência inexistente recusa a proposta inteira.
- A **contingência** (grupo que recebe a tarefa quando a pessoa não pode executá-la) só entra se o pedido a citar e o grupo existir. Sem ela, o item traz o aviso "Exige um grupo de contingência existente".
- No modo de regra de decisão, cada resultado sem grupo gera um aviso próprio. Os avisos são independentes: informar a contingência não resolve os resultados sem grupo, e completar o mapa não resolve a contingência.
- Uma configuração incompleta pode ser aplicada ao rascunho, mas o validador do fluxo continua barrando a publicação até o editor completá-la.
- **Grupos arquivados** não aparecem nas escolhas do agente (contexto e ferramenta `list_groups` só trazem grupos escolhíveis; os arquivados vêm à parte em `archivedGroups`, chave e nome do arquivamento). Propor atribuição nova — grupo, contingência, mapa de resultados ou aprovadores — a um grupo arquivado recusa com o aviso do arquivamento, e aplicar uma proposta montada antes do arquivamento também é recusado nesse ponto. O que já existia continua legível/valendo: etapa já atribuída a um grupo arquivado não muda por causa disso.
- Trocar o modo troca a regra inteira. No mesmo modo, a exclusão de campos e as condições já configuradas são preservadas. Um único "Desfazer" devolve o rascunho.
- Fora desta fase: criar regra ou grupo, atribuição por pessoa digitada e segregação de funções. A aprovação por várias pessoas está na seção própria acima.
- Provedor de teste: `#mock:assignee_field` e `#mock:assignee_decision`.

## Provedor reserva

Com um só provedor, uma indisponibilidade, um limite de chamadas ou uma lentidão deixam o agente fora do ar. A configuração aceita um **segundo provedor, a reserva**.

- **Atenção ao ligar:** a reserva recebe **os mesmos dados** que o principal (a definição do rascunho: etapas, rotas, nomes de grupos e rótulos de campos; nunca solicitações, respostas, anexos, pessoas ou segredos). Ligar a reserva significa que esses dados podem ir a **um segundo operador**. O administrador deve confirmar isso ao ligar, e o registro da aprovação do DPO continua com a organização.
- **Configuração** (Configurações → Agente de BPMN (IA) → Provedor reserva): provedor, endereço (se compatível com OpenAI), modelo e chave de API **somente escrita**, guardada numa referência própria (a do principal não é reaproveitada). A reserva **nasce desligada** e só liga depois de um **teste de conexão bem-sucedido dos valores salvos dela**. Mudar provedor, endereço, modelo ou chave da reserva invalida o teste dela. O teste da reserva é independente do teste do principal (`POST /admin/settings/ai-agent/test` com `target=fallback`).
- **Quando entra em ação:** só quando o principal falha por problema do **provedor**: erro do provedor, tempo esgotado ou limite de chamadas. **Não** entra para chave inválida (isso esconderia chave errada do principal) nem para destino bloqueado (é configuração do servidor). Há **uma única tentativa** na reserva por pedido; se ela também falhar, vale a última falha.
- **O que aparece:** a conversa mostra qual provedor respondeu (`provider` e `model` são os de quem respondeu, e `usedFallback` é verdadeiro); o pedido conta uma tentativa a mais (`attempts = 2`) e conta para o limite diário como qualquer resposta válida. A auditoria registra `ai.fallback_used` ("O agente usou o provedor reserva") com o provedor do principal, o código da falha e o provedor da reserva, nunca o texto do pedido.
- **Mesmas travas do principal:** política de destinos (`BPM_INTEGRATION_ALLOWED_HOSTS`), `BPM_AI_REAL_PROVIDERS` (reserva real também fica bloqueada até a liberação) e, na instância de demonstração, o agente usa só o mock e não há reserva.
- **Provedor de teste:** os marcadores `#mock:primary_down` (o principal simulado cai e a reserva simulada responde) e `#mock:both_down` (as duas caem) mostram a tela sem provedor real.

## Medição (Configurações → Agente de BPMN (IA))

O agente mede o que já acontece, sem guardar texto. O endpoint `GET /admin/settings/ai-agent/metrics?from=AAAA-MM-DD&to=AAAA-MM-DD` (permissão de configurações) devolve, por padrão, os últimos 30 dias; o máximo é 400 dias.

- **Pedidos**: todos os pedidos feitos. **Respondidos**: o provedor respondeu (é o que conta no limite do dia). **Propostas**: pedidos que chegaram a ter uma proposta, inclusive as aplicadas, descartadas e desatualizadas.
- **Taxa de aplicação** = aplicadas ÷ propostas. **Taxa de desfeito** = desfeitas ÷ aplicadas. **Taxa de inválidas** = propostas recusadas pelo validador ÷ respondidas. Sem divisor, o valor é vazio, não zero.
- **Desfeito**: uma proposta aplicada conta como desfeita quando o evento dela no histórico do rascunho foi desfeito (`undone_by_event_id`). Se a pessoa refizer a mudança, volta a contar como aplicada.
- **Tempo**: a média é exata; **p50 e p95 são estimativas por faixa** (1 s, 2 s, 5 s, 10 s, 30 s, 60 s, 2 min, 5 min, 10 min, 30 min e acima). O valor mostrado é o limite superior da faixa em que o percentil cai.
- **Tokens e modelo**: o uso informado pelo provedor (Anthropic: `usage.input_tokens` e `output_tokens`; compatível com OpenAI: `prompt_tokens` e `completion_tokens`). Sem `usage` na resposta, fica vazio. Tokens contam mesmo quando a proposta foi recusada, porque a chamada custou igual. Em falha do provedor sem resposta, só modelo, versão do prompt e tempo são gravados.
- **Custo**: só aparece se o administrador informar o preço por milhão de tokens (entrada e saída) e a moeda (BRL ou USD) na configuração. Nenhum preço vem embutido. O custo usa o preço configurado **hoje**, não o da época. Mudar o preço não invalida o teste de conexão.
- **Versão do prompt**: cada pedido guarda a versão do prompt (`AiPrompt::VERSION`), para comparar a taxa de aplicação antes e depois de uma mudança.
- **Principais recusas**: os motivos do validador agrupados depois de trocar o que está entre aspas (nomes de etapa e de campo) por "…".
- **Guarda das métricas**: o `bpm:ai-purge` acumula os números do dia (por provedor, modelo e versão do prompt) **antes** de apagar as conversas vencidas, na mesma transação, e guarda esse acúmulo por 400 dias. Nenhum texto de pedido ou de resposta sobrevive; só os números e os motivos de recusa normalizados. Conversa apagada em cascata (rascunho, fluxo ou pessoa excluídos) não passa pelo acúmulo.
- Não há medição por pessoa além do que o uso do dia já mostra.

## Avaliação (`bpm:ai-eval`)

Para saber se uma troca de modelo, de prompt ou uma operação nova piorou o agente, existe um conjunto de casos **sintéticos** (fluxos e pedidos inventados, nunca copiados de fluxos reais) em `apps/api/tests/Fixtures/ai-eval/`, um arquivo JSON por caso.

- **Offline (padrão)**: `php artisan bpm:ai-eval`. Usa a resposta pronta gravada em cada caso (`cannedAnswer`), sem rede. Roda também na suíte (`AiEvalTest`): se um caso quebrar, a suíte falha.
- **Online**: `php artisan bpm:ai-eval --mode=online`. Chama o provedor configurado. **Envia ao provedor os fluxos sintéticos dos casos** (nada de fluxos reais). Só roda com o agente ligado, provedor real e `BPM_AI_REAL_PROVIDERS=true`; caso contrário recusa e não envia nada. Nunca roda na suíte.
- **Opções**: `--case=<id>` (um caso), `--repeat=<n>` (repete cada caso, para medir variação no online), `--min=<0 a 1>` (nota mínima; abaixo dela o comando sai com código diferente de zero) e `--report=<caminho>` (relatório JSON).
- **Como cada caso é avaliado**: monta o contexto, obtém a resposta (gravada ou do provedor), passa pelo mesmo caminho da produção (`AiAgentService::interpret` e o validador de proposta), confere `expect.status` e as condições de `expect.assert`. Se virou proposta, aplica num fluxo criado a partir do caso **dentro de uma transação que é desfeita** (nada fica no banco) e roda o validador de rascunho: o caso só passa se não surgir erro novo (use `expect.allowErrors` só para erros esperados, como "sem grupo de contingência" em "Quem executa" de quem abriu).
- **Relatório**: versão do prompt (`AiPrompt::VERSION`), modelo e provedor (no online), nota geral (execuções aprovadas ÷ execuções), e por caso: aprovado ou não, motivos e avisos do validador. No online traz também tokens, latência média e custo (se o preço estiver informado, ver Medição).
- **`since`**: um caso que depende de um ticket ainda não entregue (por exemplo `B07`) fica marcado "esperado: não suportado" e passa enquanto o agente responder "não suportado". Quando o ticket for entregue, acrescente-o em `AiEvalRunner::DELIVERED` e a expectativa final do caso passa a valer.

### Como acrescentar um caso

1. Crie `NN-id-do-caso.json` na pasta de casos com `id` e `title` em português, `draft` (a definição do rascunho no formato de `AiContextBuilder::build`: etapas com campos, rotas e grupos; use chaves de grupo com prefixo `ev_`), `prompt`, `previous` (opcional, proposta a ajustar), `cannedAnswer` (`text`, `unsupported`, `operations` que um provedor bom devolveria) e `expect`.
2. Em `expect`: `status` (`proposal`, `text_only`, `unsupported` ou `invalid`; aceita uma lista) e `assert`, lista de condições sobre as operações: `{"op":"add_stage","type":"user_task","min":1}`, `{"op":"set_route","hasCondition":true}`, `{"noOp":"remove_route"}`, `{"opCount":{"max":5}}` e `{"textContains":"chave"}` (texto da resposta). Chaves com ponto leem dentro da operação (`"field.required": true`).
3. Cada ticket que cria uma operação nova traz casos novos (e tira a marca `since` dos que ela habilita). Rode `php artisan bpm:ai-eval --case=<id>` e a suíte `AiEvalTest`.

## Estados simulados (provedor mock)

Um pedido que contém `#mock:<estado>` devolve esse estado: `preparing` (fica em andamento até cancelar), `text_only`, `proposal`, `stale` (nasce desatualizada), `unsupported`, `invalid`, `provider_unavailable` e `limit_reached`. `edit` propõe ajustar o rótulo do primeiro campo existente e o nome da primeira tarefa. `design_choice` propõe uma condição saindo de uma tarefa (o BPM só aceita condição numa decisão) e, na tentativa seguinte, devolve a pergunta de como desenhar o fluxo em vez de outra proposta. Sem marca, devolve uma proposta de uma etapa de revisão do gestor com um campo de parecer.

## Aplicação automática de mudanças de texto

Em Configurações do agente, administradores com permissão de configuração podem escolher a aplicação automática de baixo risco. A opção vem desligada. Ela só vale para propostas formadas por mudanças de rótulo, descrição ou texto de exemplo de um campo, nome ou descrição de etapa e observações. Uma proposta com pendências, novos erros de validação ou um rascunho em edição por outra pessoa exige revisão.

Cada pessoa pode manter a confirmação na sua preferência pessoal; o painel de preferências mostra o modo escolhido pela organização mesmo para quem optou por confirmar sempre (`organizationApplyMode` em `GET`/`PUT /me/ai-agent/preferences`). Uma mudança aplicada automaticamente aparece no histórico com essa indicação e pode ser desfeita pelo mesmo controle usado nas mudanças manuais. As métricas mostram a taxa de Desfazer de cada modo separadamente.

## Guias para quem usa

A Base de conhecimento (menu → Base de conhecimento → **Agente de IA**) traz o guia de uso do agente: visão geral, **telas e processos**, o roteiro para **explorar todos os recursos** com os pedidos prontos, a administração e a referência dos **marcadores de teste**. Os arquivos ficam em `apps/api/resources/docs/agente-ia/`. A **Parte 4 do tour guiado** ("Recursos de IA") leva a pessoa pelo ciclo pedido, revisão, aplicação e Desfazer; ver [tour-guiado.md](tour-guiado.md).
