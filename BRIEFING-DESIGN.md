# Briefing de Design — Fluxos de documentação (`documentation`)

**Data:** 2026-12-18  
**Para:** Agente de Design UI/UX (`8ad0cf4f`)  
**Origem:** Análise de viabilidade em [`ANALISE-DOCUMENTACAO-DE-FLUXOS.md`](ANALISE-DOCUMENTACAO-DE-FLUXOS.md) (veredito: **viável com condições**, opção recomendada **a2**, candidato a roadmap **N37**)  
**Referência visual obrigatória:** sistema em execução em `http://localhost:8080/` e estilos em `apps/web/src/styles/app.scss`, `CatalogView.vue`, `FlowEditorView.vue`, `DiagramTab.vue`, `DiagramStage.vue`, `StageInspector.vue` e `HistoryTab.vue`.

> **Importante:** este briefing parte das propostas da análise de viabilidade. Os pontos marcados com **[D2]**, **[D4]**, **[D5]** e **[D7]** ainda aguardam decisão do usuário — apresente a proposta recomendada com clareza e destaque onde houver alternativa em aberto para validação visual. **Não altere código em `apps/web` nem faça commit.**

---

## 1. Objetivo da tela e do fluxo de uso

Desenhar a experiência completa para **Fluxos de documentação**: um novo tipo de fluxo no BPM Btech voltado exclusivamente a **desenhar, detalhar e aprovar a documentação oficial de um processo de trabalho**, sem nenhuma camada de execução.

### O que NÃO existe neste tipo (nunca exibir na UI)
- Etapas executáveis, formulários (Form.io), solicitações, tarefas, prazos de execução (SLA/calendário), integrações, regras de decisão do engine, "Testar rascunho", "Publicar" no engine, pacote `.bpmpkg`, botão "Iniciar", contagem de solicitações, "Acompanhar", "Respostas" ou gaveta do Agente de IA (fora da v1).
- No rodapé ou cabeçalho do editor, **não exibir `lockVersion` como "revisão N"**, pois no editor de documentação a palavra "Revisões" designa versões fechadas com aprovação (**[D2]**).

### O que É o foco da tela
Diferente do editor executável (onde o diagrama é derivado das etapas), aqui **a documentação do processo como um todo + o diagrama BPMN completo + a documentação de cada elemento** são o centro do trabalho. Um leitor ou revisor precisa entender o processo rapidamente (objetivo, escopo, dono, entradas/saídas, diagrama e detalhamento por elemento) antes ou além de editar caixas.

---

## 2. Breakpoints e fidelidade visual

Entregar protótipos (HTML/CSS ou canvas do Design no padrão do projeto) nos três tamanhos:
1. **1440 px** (desktop padrão — shell com sidebar de 236 px, topbar de 64 px e área principal `.tm-main`).
2. **820 px** (tablet / viewport médio — sidebar recolhível pelo botão menu, barra de ações compactada sem quebra feia, inspetor lateral recolhível ou em gaveta/painel ajustado sem esmagar o canvas).
3. **390 px** (mobile — **regra já existente em `DiagramTab.vue`**: edição gráfica do BPMN não é oferecida abaixo de 760 px; em 390 px o diagrama aparece em modo visualização/leitura, e a navegação pelos elementos se apoia numa **lista/árvore textual de elementos** com abertura da documentação em gaveta/folha que **não cubra** a marca d'água do `bpmn.io`).

### Regras visuais do sistema (`http://localhost:8080/` e `app.scss`)
- **Tokens e tipografia:** fonte `Inter`, `--ink: #172230`, `--muted: #667587`, `--line: #e4eaf0`, `--surface: #ffffff`, fundo `#f4f7f9`, `--brand` (cor primária configurável pela organização, padrão `#086b77`), `--accent: #2b6cb0`, semânticas `--green: #23885b`, `--amber: #a86513`, `--red: #b54545`.
- **Componentes base:** `.tm-topbar`, `.tm-sidebar`, `.tm-crumbs`, `.tm-heading`, `.tm-tabbar`, `.tm-panel`, `.tm-toolbar`, `.tm-pill`, `.tm-btn`, `.tm-note`, `.tm-empty`.
- **Licença `bpmn-js` (obrigatório):** a marca d'água do **bpmn.io** no canto inferior direito do canvas deve ficar **sempre visível e nunca coberta** por painéis flutuantes, botões ou gavetas (manter o padrão do `DiagramStage.vue`: painel lateral fora da área do canvas, ou reduzindo o canvas quando aberto).
- **Acessibilidade:** contraste mínimo WCAG 2.1 AA, foco visível (`--focus-ring`), alternativa textual/lista de elementos para quem não usa mouse ou leitor de tela no canvas.

---

## 3. Caminho a partir do Catálogo (organização por área e criação)

Base: `CatalogView.vue`, `CatalogTabs.vue`, `FlowCard.vue`, `AppShell.vue`, `NewFlowDialog.vue`.

### 3.1 Abas e navegação no Catálogo **[D2, D7, D8]**
- **Abas do catálogo (`CatalogTabs`):**
  - `Publicados` (continua sendo a aba padrão por causa do tour guiado N30).
  - `Em construção` (visível apenas para quem edita fluxos executáveis: `designer` ou `publisher`).
  - **`Documentação`** *(ou **"Documentação de processo"** — **[D2]**)*: **visível para todos os usuários autenticados**, porque a leitura de documentos vigentes é aberta por padrão (**[D4]**). Quem não edita fluxos passa a ver duas abas: `Publicados | Documentação`. Quem edita vê as três: `Publicados | Em construção | Documentação`.
- **Organização por área (reaproveita `process_catalog.category`, N31, um nível só — [D8]):**
  - Os filtros compartilhados do catálogo (**Área**, **Busca**, **Lista | Cartões**, **Mostrar arquivados** para admin) continuam valendo ao trocar para a aba `Documentação`.
  - Clicar em uma área no menu lateral (`AppShell.vue`, ex.: *Compras*, *Financeiro*, *RH*) mantém a aba ativa filtrada por aquela área.
  - A nota de `"Outros"` (quando selecionada) passa a dizer que reúne *"fluxos e documentos sem área"*.
- **Filtro próprio dentro da aba Documentação:** pílulas/filtro rápido de situação: **Todos · Vigentes · Em elaboração · Em revisão** (um documento com revisão vigente e nova alteração/pedido em andamento aparece tanto em *Vigentes* quanto em *Em revisão*, espelhando a lógica atual de fluxos publicados com rascunho).

### 3.2 Cartão e linha na aba Documentação
- **Exibir:** ícone (`FlowIcon`), título, código do documento (se preenchido, ex.: `POP-COM-001`), área, resumo curto (até 240 caracteres), **dono do processo**, **revisão vigente** (ex.: `Rev. 3 · aprovada em 12/12/2026`) ou `Sem revisão vigente`, pílula de situação (`Vigente` verde, `Em elaboração` âmbar, `Em revisão` azul/violeta, `Devolvida` vermelho/âmbar, `Arquivado` neutro), indicador de edição em curso (`Em edição por <Nome>` com avatar e botão `Liberar` se for do usuário atual).
- **Ação principal:** **`Abrir`** (ou `Editar` / `Continuar editando` quando pertinente), **nunca** `Iniciar`. Sem contagem de instâncias, sem `Acompanhar`, sem `Respostas`.
- **Fixar no topo (`PinIcon`):** opcional/desejável para documentos vigentes, seguindo o mesmo padrão discreto do `FlowCard`.

### 3.3 Caminho para criar um fluxo do tipo Documentação
Mostrar o fluxo a partir do catálogo (`can('design')` ou papel equivalente):
- **Entrada no catálogo:**
  - Opção recomendada para prototipar: manter o botão primário do catálogo (`Novo fluxo` / SplitButton) permitindo escolher o **tipo** logo no diálogo (`Fluxo executável` vs. `Documentação de processo`), **e/ou** quando estiver na aba `Documentação`, o botão primário oferecer diretamente **`Nova documentação`** (já pré-selecionando o tipo Documentação).
- **Diálogo "Novo fluxo de documentação" (adaptação do `NewFlowDialog.vue`):**
  - Se o diálogo tiver seletor de tipo no topo, alternar para **Documentação de processo** oculta imediatamente a seção *"Montar o fluxo com o agente de IA"* e a nota *"Etapa 1 + Formulário da Etapa 1"*.
  - Campos do diálogo:
    1. **Nome** (`*`, obrigatório, até 90 caracteres).
    2. **Ícone** (`IconPicker`).
    3. **Área** (`select` com as áreas do catálogo; se o usuário veio com uma área filtrada no catálogo, pré-selecionar essa área).
    4. **Dono do processo** (seletor de pessoas — opcional na criação rápida ou pré-sugerido, lembrando que será obrigatório para fechar revisão).
    5. **Resumo curto** (até 240 caracteres, opcional).
    6. **Chave técnica** (gerada automaticamente a partir do nome, editável na criação).
  - Nota informativa no rodapé do diálogo: *"Este item é apenas para desenho e documentação do processo. Ele não gera solicitações, tarefas ou implantação no engine."*
  - Ao confirmar, navega para a tela do editor/visualizador do documento (`/doc-flows/:flowKey`).

---

## 4. Estrutura da tela do editor/visualizador (`doc-flows/:flowKey`)

### 4.1 Cabeçalho da tela (comum às 4 abas)
Baseado no topo de `FlowEditorView.vue`, simplificado para documentação:
- **Breadcrumb (`.tm-crumbs`):** `Início › Catálogo (Documentação) › <Área> › <Nome do documento>`
- **Linha de título e estado:** ícone do fluxo + nome do documento + código (se houver, ex. `POP-COM-001`) + área + pílula de estado atual:
  - Estado do trabalho atual: `Em elaboração` (rascunho sem revisão vigente) ou `Rascunho sobre Rev. N` + pílula da vigente (ex.: `Vigente: Rev. 2`) + pílula `Em revisão (Rev. 3)` quando houver pedido aguardando aprovação.
  - Indicador de edição exclusiva (`EditLockPill`: `Editando neste navegador` / `Em edição por <Nome>`).
  - **Nota:** **não** exibir `lockVersion` nem botões `Publicar` ou `Testar rascunho`.
- **Alternância de modo para quem pode editar quando já há vigente (importante):** permitir alternar claramente entre ver a **Revisão vigente (somente leitura)** e o **Rascunho em edição** (ou abrir direto no rascunho quando tiver permissão de edição, com link rápido para ver a vigente).
- **Barra de ações do rascunho (quando editando):**
  - `Desfazer` / `Refazer` (`UndoRedoBar`)
  - `Salvar rascunho` + `AutosaveStatus`
  - `Validar` (mostra erros bloqueantes para revisão e avisos de completude)
  - `Exportar` (menu: `.bpmn`, `SVG`, `PNG`, `PDF (texto)` — sinalizar que saídas avançadas pertencem à fatia F3)
  - Botão primário: **`Fechar revisão e pedir aprovação`**
- **Banner de bloqueio exclusivo (`EditLockBanner`):** quando outro usuário estiver editando, mostrar quem está editando, desde quando, botão `Avisar quando liberar` e `Assumir edição` (se tiver `processes.manage`).

### 4.2 As quatro abas (exatamente estas quatro)
1. **Diagrama BPMN**
2. **Histórico**
3. **Revisões**
4. **Controle de acesso**

---

## 5. Detalhamento de cada aba

### Aba 1 — Diagrama BPMN (foco: documentação do fluxo + diagrama + elemento)
Esta aba precisa equilibrar **três áreas** sem perder espaço para desenhar nem esconder a documentação geral do processo:

1. **Documentação do fluxo (o foco da tela):**
   - Deve ser acessível e visível sem o usuário precisar "caçar" em Configurações (não existe aba Configurações aqui).
   - **Proposta para prototipar:**
     - Um **painel/cartão de Documentação do fluxo** sempre acessível no topo ou em modo dividido/inspetor raiz:
       - Quando **nenhum elemento está selecionado**, o painel direito (mais largo ou expansível, ou uma visão de ficha do processo) exibe a **Documentação do fluxo** completa, organizada em seções claras, com barra de progresso dos campos obrigatórios para revisão.
       - Também prever uma **faixa de resumo no topo da aba** (colapsável: Objetivo, Dono, Escopo, Código/As-Is ou To-Be, indicador de campos obrigatórios preenchidos) e um botão destacado **"Ficha do processo"** / **"Visão completa do documento"** (modal/gaveta ou modo leitura focado no texto + miniatura do diagrama, útil especialmente para leitores e revisores).
   - **Campos da Documentação do fluxo (Seção 6.1 da análise — propor para validação):**
     - **Obrigatórios para fechar revisão (`*`):**
       - Nome *(já vem do cadastro, editável no perfil)*
       - Área *(select das áreas do catálogo)*
       - Objetivo do processo *(1–3 frases, até ~600 caracteres)*
       - Escopo *(onde começa, onde termina, o que fica de fora, até ~1.000 caracteres)*
       - Dono do processo *(seletor de pessoas)*
     - **Opcionais:**
       - Resumo do cartão *(240 caracteres)*
       - Áreas envolvidas *(seleção múltipla de áreas)*
       - Gatilho e entradas *(texto)*
       - Saídas e resultados *(texto)*
       - Sistemas utilizados *(lista de chips/itens)*
       - Glossário *(lista de pares `Termo` → `Definição`)*
       - Regras de negócio e normas *(políticas, POPs, leis)*
       - Indicadores e metas
       - Riscos e controles gerais *(lista `Risco` → `Controle`)*
       - Documentos relacionados *(links, páginas da Base de conhecimento, outros documentos, e vínculo com **Fluxo executável correspondente** do catálogo)*
       - Situação do mapeamento *(`Como é hoje (as-is)` / `Como deve ser (to-be)`)*
       - Código do documento *(ex.: `POP-COM-001`)*
       - Próxima revisão em *(data; sem lembrete automático na v1)*
       - Etiquetas *(tags/palavras-chave)*
   - Aviso discreto de LGPD nos campos de texto longo: *"Descreva papéis e sistemas, não dados pessoais (nomes, CPF, e-mails)."*

2. **Paleta completa do `bpmn-js` (somente modo edição >= 760 px):**
   - Não usar a paleta nativa crua do bpmn-js (que é pequena e esconde tipos em submenus). Desenhar uma **paleta própria agrupada em português** (`DiagramPalette` evoluída), com busca rápida opcional de elemento e submenus/grupos recolhíveis ou flyout para não gerar rolagem infinita:
     - **Ferramentas:** Selecionar/mover (`hand`/`lasso`/`space`/`global-connect`).
     - **Participantes e artefatos:** Pool expandido, Pool recolhido (caixa-preta), Raia (dividir / inserir acima / abaixo), Grupo, Anotação de texto.
     - **Atividades:** Tarefa simples, Tarefa de usuário, Tarefa manual, Tarefa de serviço, Tarefa de envio, Tarefa de recebimento, Tarefa de regra de negócio, Tarefa de script, Atividade chamada (Call Activity), Subprocesso recolhido (com drilldown para abrir plano interno), Subprocesso expandido, Subprocesso ad hoc (recolhido e expandido), Transação, Subprocesso de evento. *Marcadores no menu de contexto do elemento:* laço, multi-instância paralela, multi-instância sequencial, compensação.
     - **Eventos de início:** Simples, Mensagem, Temporizador, Condicional, Sinal (+ Erro, Escalonamento, Compensação para subprocesso de evento; + variantes não interruptivas).
     - **Eventos intermediários:**
       - *Captura:* Mensagem, Temporizador, Condicional, Link, Sinal.
       - *Disparo:* Simples, Mensagem, Escalonamento, Link, Compensação, Sinal.
     - **Eventos de borda:** Mensagem, Temporizador, Escalonamento, Condicional, Erro, Cancelamento, Sinal, Compensação (+ variantes não interruptivas).
     - **Eventos de fim:** Simples, Mensagem, Escalonamento, Erro, Cancelamento, Compensação, Sinal, Término.
     - **Gateways:** Exclusivo, Paralelo, Inclusivo, Complexo, Baseado em eventos.
     - **Dados e ligações:** Objeto de dados, Depósito de dados, Associação de dados; Fluxo de sequência (padrão e condicional), Fluxo de mensagem, Associação.
   - **Nota visível/discreta de limite técnico (para não prometer):** Coreografia, Conversação, Evento múltiplo/múltiplo paralelo e `DataInput`/`DataOutput` isolados **não** existem nesta paleta (não suportados pelo `bpmn-js` 18.31.0).

3. **Canvas + Barra de validação + Lista acessível de elementos:**
   - Controles do canvas (topo/canto sem cobrir a marca d'água): zoom (`-`, `100%`, `+`, ajustar à tela), minimapa recolhível, alternar painel **Lista de elementos** (árvore acessível com busca por nome/tipo, mostrando quais elementos já têm documentação e quais têm avisos pendentes — essencial para acessibilidade e para o breakpoint **390 px**).
   - Barra/gaveta discreta de **Validação** (`FlowDocValidator`): separa **Bloqueios para fechar revisão** (ex.: atividade sem descrição ou responsável, falta de objetivo/escopo/dono) de **Avisos** (ex.: elemento sem nome, nó solto, saída de gateway sem rótulo, documentação órfã de elemento removido).

4. **Painel de documentação do elemento selecionado (à direita do canvas, nunca sobre ele):**
   - Cabeçalho com chip do tipo BPMN, pool/raia onde está, nome editável, botão voltar para *Documentação do fluxo* e botão fechar.
   - **Campos exibidos conforme o tipo selecionado (Seção 6.2):**
     - **Atividades e subprocessos:** Nome (aviso se vazio), **Descrição (`*` obrigatória)**, **Responsável (`*` obrigatório em atividades — se estiver dentro de uma raia, mostrar *"Herdado da raia: <nome>"* com opção de sobrescrever)**, Entradas, Saídas, Sistemas, Regras de negócio, Riscos, Controles (com evidência), Prazo/frequência de referência (texto), Documentos e links (incluindo **"Documento detalhado"** em Subprocesso e Atividade chamada para vincular outro documento), Observações.
     - **Eventos:** Nome, Descrição (o que dispara / o que significa), Regras de negócio, Documentos e links, Observações.
     - **Gateways:** Nome, Descrição, **Critério da decisão** (aviso se faltar), lista dos rótulos das saídas, Regras de negócio, Observações.
     - **Fluxos de sequência / mensagem:** Rótulo, Descrição (em fluxo de mensagem: o que é enviado), Regras/condição descritiva, Observações.
     - **Objetos e depósitos de dados:** Nome, Descrição, Sistema/local de guarda, checkbox **"Contém dado pessoal (LGPD)"**, Observações.
     - **Pools e raias:** Nome, Descrição (organização/sistema no pool; papel/área na raia), Observações.
     - **Grupos e anotações:** Finalidade (grupo) ou Texto (anotação).
   - **Documentação órfã (elementos apagados):** se um elemento com documentação preenchida for removido do diagrama, exibir um bloco discreto *"Documentação de elementos removidos"* na lista de elementos / validação, permitindo copiar ou descartar (apagada em definitivo apenas ao fechar revisão).

---

### Aba 2 — Histórico
Seguir fielmente o layout de `HistoryTab.vue`:
- Barra de filtros: **Área** (`Todas`, `Diagrama`, `Documentação do fluxo`, `Elementos`, `Edição`), **Pessoa**, **Período** (`Desde a criação do rascunho`, `Hoje`, `7 dias`), **Busca textual** + contador de alterações.
- Lista agrupada por dia (`Hoje`, `Ontem`, datas) com avatar, nome, hora, resumo em português (ex.: *"Alterou o objetivo do processo"*, *"Desenhou no diagrama"*, *"Documentou a atividade 'Conferir nota fiscal'"*), pílulas de área e estado (`Desfeita`, `Voltou ao ponto`), e botão `Desfazer` quando editável.
- Painel lateral direito (ou diálogo modal abaixo de 1100 px) com o **Detalhe da alteração** (antes e depois dos campos de texto; para o diagrama, resumo de mudança no XML e opção `Voltar a este ponto`).
- **Nota clara na interface:** *"O histórico registra cada alteração salva no rascunho. Para versões fechadas e aprovadas, acesse a aba Revisões."*

---

### Aba 3 — Revisões
Esta aba **não existe** hoje no sistema; deve seguir os componentes `.tm-panel`, `.tm-pill`, `.tm-timeline`/tabela e `.tm-note` do sistema:
- **Cartão de destaque no topo (Vigente atual):**
  - Se houver revisão aprovada: selo verde `Vigente`, `Rev. <N>`, título curto ("o que mudou"), autor, aprovador, data de aprovação, área registrada na época, e botões: `Ver revisão` (abre em modo leitura), `Comparar com rascunho` e `Exportar`.
  - Se não houver vigente ainda: cartão informativo *"Nenhuma revisão aprovada ainda — este documento está em elaboração."*
- **Cartão de revisão pendente (quando existir pedido `Em revisão`):**
  - Selo `Em revisão` (azul/âmbar), `Rev. <N+1>`, título curto, quem pediu e quando, **Revisor designado**, nota de que o rascunho continua editável enquanto a revisão aguarda decisão (pois a revisão é um retrato fechado).
  - **Ações por papel no cartão pendente:**
    - Para o **autor do pedido**: `Retirar pedido`.
    - Para o **revisor designado** (ou `publisher`/`admin` reserva, **sempre diferente do autor**): `Abrir retrato para revisar`, **`Aprovar`** (verde/primário) e **`Devolver com comentário`** (abre diálogo com campo de comentário obrigatório).
- **Ação principal no topo da aba (para quem edita, quando não há pedido aberto ou para fechar nova revisão):**
  - Botão **`Fechar revisão e pedir aprovação`** -> diálogo pedindo:
    1. Título curto obrigatório (*"O que mudou nesta revisão?"*).
    2. Seleção do **Revisor** (pessoa ou grupo habilitado; bloqueia escolher a si mesmo se for o autor).
    3. Resumo automático da validação (`FlowDocValidator`): se houver bloqueios (ex.: falta Objetivo, Escopo, Dono ou Descrição/Responsável de atividade), lista com link direto para corrigir; se houver só avisos, permite prosseguir.
- **Lista / Linha do tempo das revisões anteriores:**
  - Mostra `Rev. N`, pílula de status (`Vigente`, `Substituída`, `Devolvida`, `Retirada`), título, autor, revisor, data e comentário da devolução/aprovação (expansível ou visível no card).
  - Ações por linha: `Visualizar`, `Comparar com…` (seleciona outra revisão ou rascunho e abre tela/painel de comparação mostrando: elementos adicionados, removidos, renomeados, com tipo trocado, ligações novas, campos de documentação alterados com antes/depois, e *"Diagrama reorganizado"* quando apenas posições mudaram), e `Criar rascunho a partir desta revisão`.

---

### Aba 4 — Controle de acesso **[D4]**
Basear o visual nas telas de configuração e `FlowArchivePanel.vue`. Como **D4** tem três opções em aberto (A: só papéis globais; B recomendada: papéis globais + dono, revisores e leitura por grupos; C: ACL completa por documento), prototipar a **Opção B (recomendada)** com indicação clara de bloco para F1 (informativo) vs. F3 (editável):
- **Banner / regra clara no topo:** *"A área do catálogo (ex.: Compras) serve apenas para organizar e filtrar; ela não concede nem restringe acesso."*
- **Seção 1 — Responsável e edição:**
  - **Dono do processo:** seletor de pessoa (editável por dono atual ou `admin`).
  - **Quem pode editar:** regra visível (*"Designers e administradores do sistema"*), com campo opcional *"Restringir edição a editores específicos"* (seletor de pessoas que já possuem papel `designer`/`admin` — estreita, não amplia).
  - **Quem pode assumir edição travada:** administradores / usuários com `processes.manage` (ADR-0024).
- **Seção 2 — Revisão e aprovação:**
  - **Revisores designados:** seletor de pessoas e/ou grupos (`bpm_groups`), mais nota de reserva (*"Publicadores e administradores também podem aprovar, exceto o próprio autor da revisão"*).
- **Seção 3 — Quem pode ler:**
  - **Documento vigente:** seletor de rádio com duas opções:
    - `Todos os usuários autenticados` *(padrão)*
    - `Apenas grupos selecionados` -> abre seletor múltiplo de `bpm_groups`.
  - **Rascunho, histórico e revisões não aprovadas:** bloco informativo mostrando quem acessa (`designer`, `publisher`, `admin`, `auditor`, mais dono, editores e revisores deste documento).
- **Seção 4 — Ciclo de vida (somente `admin` / dono conforme regra):**
  - Cartão `Arquivar documento` (ou `Desarquivar`) no padrão de `FlowArchivePanel.vue`.
  - Cartão `Excluir documento` visível **apenas** se nunca teve revisão aprovada; caso contrário, explicar que documentos com revisão aprovada só podem ser arquivados.

---

## 6. Estados vazios obrigatórios no protótipo

1. **Catálogo -> Aba Documentação sem itens** (variação sem filtros: *"Nenhuma documentação de processo ainda"* + botão `Nova documentação` para quem cria; variação com filtro/busca: *"Nenhum documento encontrado"* + `Limpar filtros`).
2. **Documento recém-criado** (canvas vazio com orientação leve *"Arraste elementos da paleta ou comece pela Documentação do processo ao lado"* + formulário do processo destacando os 3 campos que faltam para revisão: Objetivo, Escopo, Dono).
3. **Nenhum elemento selecionado no diagrama** (o painel direito mostra a **Documentação do fluxo** como foco + atalho para a lista de elementos, nunca um painel em branco).
4. **Elemento selecionado sem documentação** (exibe o tipo do elemento, herança de raia se houver, marcação do que é obrigatório para fechar revisão e campos prontos para preencher).
5. **Aba Histórico vazia** (*"Nenhuma alteração registrada ainda neste rascunho"* e estado sem resultados nos filtros).
6. **Aba Revisões vazia** (*"Este documento ainda não possui revisões fechadas"* + explicação curta de como fechar a Rev. 1 e estado dos pré-requisitos).
7. **Comparação sem diferenças de texto** (ex.: só moveu caixas -> mensagem clara *"Diagrama reorganizado (sem alterações nos elementos ou textos)"*).

---

## 7. Matriz resumida de permissões na UI (o servidor decide; a tela reflete)

| Perfil / Papel | Catálogo (aba Documentação) | Aba Diagrama BPMN | Aba Histórico | Aba Revisões | Aba Controle de acesso |
|---|---|---|---|---|---|
| **Leitor comum** (autenticado, sem papel de definição) | Vê apenas documentos **vigentes** (e não restritos a outros grupos) | Abre a **revisão vigente** em modo somente leitura; vê ficha do processo e documentação dos elementos ao clicar; sem paleta de edição | Oculta (ou bloqueada: histórico do rascunho é só para quem lê definições) | Vê a revisão vigente e histórico de aprovações (ou oculta rascunhos não aprovados) | Somente leitura do resumo (Dono e nível de acesso) ou oculta |
| **Auditor** (`auditor`) | Vê vigentes, em elaboração e em revisão | Vê rascunho e vigente em modo somente leitura | Somente leitura completa | Somente leitura completa | Somente leitura |
| **Designer / Editor** (`designer`, dono ou editor listado) | Vê todos + botão criar | Edição completa (com trava exclusiva por aba); vê paleta e barra de rascunho | Vê tudo + `Desfazer` / `Voltar a este ponto` quando com a trava | Fecha revisão e pede aprovação; retira próprio pedido; cria rascunho de revisão anterior; **não** aprova revisão própria | Edita se for **Dono** (ou `admin`); caso contrário somente leitura |
| **Revisor / Publicador** (`revisor` designado, `publisher`) | Vê todos | Leitura do rascunho e do vigente | Somente leitura | **Aprova** ou **Devolve com comentário** pedidos abertos em que não seja o autor | Somente leitura |
| **Admin** (`admin`) | Vê todos + `Mostrar arquivados` | Tudo do Designer + assumir edição (`processes.manage`) | Tudo do Designer | Tudo + reserva de aprovação (se não for o autor) | Edição completa + Arquivar / Excluir (se nunca aprovado) |

---

## 8. Entregáveis esperados do agente de Design

1. **Protótipo navegável / telas em `1440 px`, `820 px` e `390 px`** cobrindo:
   - Catálogo com a aba **Documentação**, filtros por área e situação, cartão/linha e diálogo de criação de fluxo de documentação.
   - Tela do documento com as **4 abas** (`Diagrama BPMN`, `Histórico`, `Revisões`, `Controle de acesso`), incluindo:
     - **Documentação do fluxo** como foco da tela + estado com **elemento selecionado** (ex.: atividade dentro de raia e gateway) + **paleta completa** organizada/ergonômica sem poluir o canvas nem cobrir a marca d'água do `bpmn.io`.
     - **Revisões** (vigente, pedido aberto com ações do revisor e comparação de revisões).
     - **Controle de acesso** (opção B recomendada).
     - **Estados vazios** listados na seção 6 e **visão por papel** (ao menos Editor vs. Leitor comum vs. Revisor).
   - Em **390 px**: canvas em modo visualização + lista acessível de elementos + leitura/edição de documentação em gaveta sem cobrir a marca d'água.
2. Indicar claramente no protótipo quaisquer pontos que aguardam as decisões **D2, D4, D5 e D7** do usuário.
