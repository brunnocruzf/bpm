# Fluxos de documentação (documentação de processo)

A documentação de processo é o desenho e a descrição oficial de um processo de trabalho: objetivo, escopo, dono, diagrama BPMN e o detalhamento de cada elemento. Ela **não gera solicitações nem tarefas e não é executada pelo sistema**. Para executar o processo, use um fluxo executável.

Decisões e API: [ADR-0035](adr/0035-fluxos-de-documentacao.md) e o contrato em `apps/api/openapi.yaml` (`/doc-flows`).

## Onde fica

No **Catálogo de fluxos**, a terceira aba, **Documentação de processo**. A aba padrão do catálogo continua sendo **Publicados**. Quem não edita fluxos vê só **Publicados** e **Documentação de processo**.

- Filtros: área, busca, lista ou cartões e situação (**Todos**, **Vigentes**, **Em elaboração**, **Em revisão**). Um documento vigente com revisão em andamento aparece em Vigentes e em Em revisão.
- Cada linha mostra código, área, resumo, dono, revisão vigente, situação e, se alguém estiver editando, quem. A ação principal é **Abrir**, **Continuar editando** (a edição é sua) ou **Revisar**. Documento nunca mostra Iniciar, Acompanhar nem Respostas.
- **Nova documentação** abre o diálogo de criação. A seta ao lado oferece **Novo fluxo executável**.

## Criar

Nome (obrigatório, até 90 caracteres), ícone, área, dono (busca por nome; pode ficar para depois), resumo (até 240) e chave técnica (sugerida a partir do nome). Criar abre o documento em `/doc-flows/<chave>`.

O dono é obrigatório para fechar a primeira revisão. Depois de criado, só o dono atual ou um administrador o troca, no painel **Documentação do fluxo** ou em **Controle de acesso**; a troca fica na auditoria.

## A tela do documento

- **Cabeçalho**: caminho, nome, código, situação, **Ficha do processo** (leitura focada para ler e conferir) e **Exportar** (`.bpmn`, SVG e PNG).
- **Edição exclusiva**: uma pessoa por vez, numa aba só. O aviso diz quem está editando e desde quando; a edição é liberada após 15 minutos sem atividade. Quem tem permissão pode **Assumir edição**, e quem perde a edição é avisado. Quem não está com a edição lê tudo, mas não altera.
- **Barra do rascunho** (só com a edição e em tela larga): Desfazer e Refazer o diagrama, Salvar, Validar e Descartar (recarrega a última versão salva). O rascunho também salva sozinho.
- **Diagrama BPMN**: faixa de resumo recolhível (objetivo, escopo, dono, código e bloqueios) e, ao lado do desenho, o painel de **Documentação do fluxo**. Nome e área mudam no catálogo na hora, fora do rascunho e do histórico. Os demais campos entram no rascunho.
- **Onde alterar cada informação**: tudo se altera no painel **Documentação do fluxo**, na aba **Fluxo**, à direita do desenho. A faixa de resumo só mostra e leva até lá. **Identificação** guarda Nome, Área, Código do documento, Situação do mapeamento, Próxima revisão e Etiquetas; **Objetivo e escopo** guarda o Objetivo e o Escopo; **Responsáveis** guarda o Dono e as Áreas envolvidas.
- **Da faixa ao campo**: com a edição na sua mão e em tela de 760 px ou mais, a faixa ganha o botão **Editar**, que abre o painel no primeiro campo que falta (Objetivo, Escopo, Dono) ou no Objetivo, quando nada falta. "Falta preencher", "Falta definir" e o lápis ao lado de cada informação abrem o campo dela, já em foco. Se o diagrama estava em Visualizar, passa para Editar. Só o dono atual ou um administrador altera o **Dono**: para os demais a faixa não oferece controle nele e diz "Peça a um administrador para definir." quando não há dono. O **Corrigir** da aba Validação leva ao campo da mesma forma.
- **Ampliar e Tela cheia**: o botão **Ampliar**, na barra do desenho (a partir de 760 px, para quem edita e para quem só lê), faz o cartão do diagrama ocupar a janela do navegador. O resto da página fica de fora (sem Tab nem clique) e volta como estava ao reduzir, na mesma posição. Ampliado, o cabeçalho do cartão mostra o nome do documento e, para quem está com a edição, **Desfazer** e **Refazer**, o estado do salvamento e a situação da edição ("Em edição por você"; se outra pessoa assumir, "Somente leitura" e quem edita). Quem só lê vê o nome, o título e "Somente leitura". Salvar rascunho, Validar, Exportar e Descartar ficam na barra da página: reduza para usá-los. **Reduzir (Esc)** volta ao tamanho normal. O **Esc** só reduz quando nada aberto o usa: se há um diálogo, um menu, a lista da busca, a lista da escolha de pessoa ou um texto do desenho em edição, o Esc é dessa coisa. Já ampliado, **Tela cheia** pede ao navegador a tela cheia da página inteira (os diálogos e avisos continuam por cima) e **Sair da tela cheia (Esc)** volta ao cartão ampliado; o Esc que sai da tela cheia é do navegador, e um segundo Esc reduz. A escolha não é lembrada: ao recarregar a página o diagrama abre no tamanho normal. Trocar de aba, de página ou estreitar a janela abaixo de 760 px reduz sozinho.
- **Painel do elemento**: clique num elemento (ou escolha na lista) para documentá-lo. Os campos variam por tipo: atividade, evento, gateway, ligação, dados, pool e raia, anotação. A atividade herda o responsável da raia (**Sobrescrever** troca). Subprocesso e atividade chamada aceitam um **Documento detalhado**, escolhido entre os documentos existentes. Use **Anterior** e **Próximo** para percorrer na ordem de leitura.
- **Lista de elementos**: árvore por pool e raia, com busca e filtros (**Sem documentação**, **Com avisos**). Permite ler e documentar tudo sem usar o desenho.
- **Validação**: bloqueios e avisos; **Ir** leva ao elemento ou ao campo. Veja abaixo.
- Textos longos: descreva papéis e sistemas, não dados pessoais (nomes, CPF, e-mails). Texto aceita só texto simples, sem trechos entre `<` e `>` como `<b>`.

## Paleta

A coluna **Ferramentas, Pools, Atividades, Eventos, Gateways e Dados** abre um menu rolável, com busca em português, com os 70 tipos de elemento do editor (inclusive eventos de borda e as variantes não interruptivas), as 6 ligações e as operações de raia. Dá para criar elementos sem arrastar: escolha o item e tecle **Enter**; Esc fecha o menu e devolve o foco.

Não existem neste editor e ficam de fora: coreografia, conversação, evento múltiplo e múltiplo paralelo, e entrada e saída de dados soltas.

## Validação

**Bloqueiam** o fechamento da revisão: Objetivo do processo obrigatório, Escopo obrigatório, Dono do processo obrigatório e, em cada atividade, Descrição obrigatória e Responsável obrigatório (a raia conta como responsável). **Avisam**, sem impedir: Elemento sem nome, Elemento sem ligação, Critério da decisão não informado, Saída da decisão sem rótulo e Documentação sem elemento.

Cada achado vem como `mensagem · “nome”`; sem nome, `mensagem · tipo` (por exemplo, "Elemento sem nome · Evento de fim"). Documentação de um elemento removido do desenho fica guardada até fechar a próxima revisão: copie ou descarte em **Documentação de elementos removidos**.

## Histórico

A aba **Histórico** registra cada alteração salva no rascunho (diagrama, documentação do fluxo e elementos) e também quem assumiu e liberou a edição. Filtre por área, pessoa, período e texto. Cada alteração tem **Desfazer só esta**, que cria uma nova entrada e deixa a original registrada (riscada). **Voltar a este ponto** mostra antes quais alterações serão desfeitas, inclusive as de outras pessoas. Só quem está com a edição desfaz ou volta. Leitor comum não vê o Histórico.

## Telas estreitas

Abaixo de 760 px o diagrama é só para consulta, com a lista de elementos e a documentação abertas abaixo do desenho. A edição gráfica volta a partir de 760 px, junto com **Ampliar** e **Tela cheia**, que não existem abaixo disso. A marca d'água do bpmn.io fica sempre visível.

## Limites de tamanho

Objetivo 600 caracteres; escopo, gatilho e saídas 1.000; regras e indicadores 2.000; código 40. Em elemento: descrição 2.000; responsável 200; entradas, saídas, critério, riscos e controles 500; regras e observações 1.000; evidência 300; prazo ou frequência de referência e local de guarda 200. Listas: até 30 sistemas, 10 etiquetas, 10 áreas, 30 riscos, 100 termos e 30 links no fluxo; 20 sistemas e 20 links por elemento. O campo para de aceitar no limite; o servidor recusa o que passar.

## Revisões

Uma **revisão** é um retrato fechado do rascunho (diagrama e textos) enviado a um revisor. Quando aprovada, vira a revisão **Vigente**, a que todos leem. As situações são **Vigente**, **Em revisão**, **Devolvida**, **Retirada** e **Substituída** (a vigente anterior, quando outra é aprovada).

- **Fechar revisão e pedir aprovação** (cabeçalho ou aba **Revisões**): informe o que mudou (3 a 120 caracteres) e o revisor, uma pessoa ou um grupo. Os revisores designados vêm primeiro; quem não está na lista se acha pela busca por nome. Você nunca é o revisor da sua própria revisão. Bloqueios da validação impedem o pedido, avisos não. Só um pedido fica aberto por vez, e o rascunho continua editável enquanto ele espera.
- **Edição exclusiva**: fechar a revisão exige a edição livre ou sua. Se outra pessoa (ou outra aba sua) está editando, o botão fica desabilitado e a tela diz por quê. O mesmo vale para **Criar rascunho a partir desta**, que exige a edição na sua mão e substitui o rascunho pelo conteúdo da revisão.
- **Quem decide**: o revisor do pedido, um revisor designado do documento ou, de reserva, um publicador ou administrador, nunca quem fechou a revisão. **Aprovar** aceita um comentário opcional (até 500 caracteres); **Devolver com comentário** exige o comentário (de 3 a 1.000 caracteres) e o autor recebe a devolução na faixa do documento; **Retirar pedido** é de quem fechou a revisão, e a lista mostra "Retirada por" quem retirou.
- **Ver revisão** abre o retrato somente leitura (faixa "Visualizando retrato…" e **Voltar ao rascunho**). O alternador **Rascunho | Vigente** mostra a revisão vigente. Leitor comum vê só a vigente e as anteriores já aprovadas.
- O revisor recebe um aviso no sino ("Revisão aguardando aprovação") e o autor recebe a decisão ("Revisão aprovada" ou "Revisão devolvida"); o clique leva à aba **Revisões**. Os demais canais seguem as configurações de notificação.

## Comparar

Em **Revisões**, **Comparar com o rascunho** e **Comparar com…** abrem a comparação: escolha a **Base** e o **Comparar com** (Rascunho atual, vigente ou qualquer revisão). A tela mostra as contagens (adicionados, removidos, renomeados, tipo trocado, ligações novas e textos alterados), os dois diagramas lado a lado com contorno colorido no que mudou, a lista de elementos e o antes e depois de cada texto. Ligação removida aparece como "Origem → Destino". Quando só a posição dos elementos mudou, a tela avisa "Diagrama reorganizado". Só quem vê o rascunho compara.

## Controle de acesso

- **Dono**: busca por nome; só o dono atual ou um administrador troca. Quem troca o dono para outra pessoa pode perder a permissão de gerir o acesso na hora.
- **Editores**: por padrão, qualquer designer ou administrador edita. **Restringir edição a editores específicos** estreita a lista (só entram quem já tem papel de designer ou administrador).
- **Revisores designados**: pessoas e grupos, por busca. Publicadores e administradores aprovam de reserva, nunca a própria revisão.
- **Quem pode ler** o documento vigente: **todos os usuários autenticados** (padrão) ou **apenas grupos selecionados**; com a lista de grupos vazia, só quem vê o rascunho enxerga o documento. Rascunho, histórico e revisões não aprovadas nunca são de leitor comum.
- **Ciclo de vida**: arquivar e excluir são de administrador; excluir não vale com revisão aprovada.
- Leitor comum vê só o resumo. Quem vê o rascunho vê as listas em leitura; só o dono e o administrador alteram. O **Resumo: quem faz o quê** mostra, por perfil, quem lê, edita e aprova.

## Exportar em PDF

**Ficha em PDF (texto)**, no menu **Exportar**, gera a ficha da visão aberta (rascunho, vigente ou retrato). **Exportar** no cartão da revisão vigente gera a da vigente, qualquer que seja a visão. O PDF traz só texto (identificação, revisão, objetivo, escopo, indicadores e a documentação de cada elemento), sem o desenho: exporte o diagrama à parte em SVG ou PNG. Leitor comum exporta só a vigente.

## Ainda não disponível

Importar `.bpmn` e a IA ficam fora da primeira fase.
