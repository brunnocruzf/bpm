# Protótipo UI/UX — Fluxos de documentação (`documentation` · N37)

**Data:** 2026-12-18  
**Referências:** [`BRIEFING-DESIGN.md`](../../../BRIEFING-DESIGN.md) e [`ANALISE-DOCUMENTACAO-DE-FLUXOS.md`](../../../ANALISE-DOCUMENTACAO-DE-FLUXOS.md)  
**Fidelidade visual:** tokens vivos da organização TMSA (`--brand: #f77c50`, `--brand-2: #e25f22`, `--accent: #8e2525`, `--on-brand: #172230`, `--brand-text: #ad5738`) e logotipo/favicon reais extraídos de `http://localhost:8080/api/v1/public/branding`, tipografia (`Inter` variável local), ícones (`PrimeIcons` + `Lucide` `FlowIcon` + `PinIcon`) e classes base (`.tm-*`, `.dg-*`, `.ins-*`, `.x-tabs`, `.x-view`, `.x-chip`, `.fc`, `.h-*`) portados diretamente de `apps/web/src/styles/app.scss`, `diagram-view.scss`, `CatalogView.vue`, `FlowEditorView.vue`, `DiagramTab.vue` e `HistoryTab.vue` — **sem alterar nenhum arquivo em `apps/web`**.

---

## Como abrir e navegar

1. **Estúdio com seletor de breakpoints (`1440 px`, `820 px`, `390 px`, `Fluido`), cenas e papéis:**
   - Abra [`index.html`](./index.html) diretamente no navegador (ou sirva a pasta com qualquer servidor HTTP local).
2. **Aplicação em tela cheia (responsiva ao redimensionar a janela):**
   - Abra [`app.html`](./app.html).
3. **Verificação automatizada e regeneração das capturas (Node 24 + Microsoft Edge headless via CDP):**
   ```powershell
   node docs/design/documentacao-de-fluxos/tools/verify-and-capture.mjs
   ```

---

## O que o protótipo cobre

### 1. Catálogo e criação (`#/catalogo?aba=doc`)
- **Terceira aba `Documentação de processo`** (**[D2, D7]**), visível para todos os usuários autenticados:
  - Leitor comum vê `Publicados | Documentação de processo` (apenas vigentes não restritos).
  - Quem edita vê `Publicados | Em construção | Documentação de processo`.
- **Filtros compartilhados** (Área, Busca, `Lista | Cartões`, `Mostrar arquivados` para `admin` e nota da área `Outros` dizendo que reúne *"fluxos e documentos sem área"*) + **pílulas próprias de situação** (`Todos · Vigentes · Em elaboração · Em revisão`).
- **Cartão e linha próprios:** ícone, título, código (`POP-COM-001`), área, resumo (até 240 caracteres), dono do processo, revisão vigente (`Rev. 4 · aprovada em 12/12/2026` ou `Sem revisão vigente`), pílulas de estado (`Vigente`, `Em elaboração`, `Em revisão`, `Devolvida`, `Arquivado`), trava de edição (`Em edição por você · Liberar` / `Em edição por Carlos Lima`), tachinha de fixar e ação **`Abrir` / `Continuar editando` / `Revisar`** (nunca `Iniciar`, sem contagem de solicitações, `Acompanhar` ou `Respostas`).
- **Diálogo de criação (`#/catalogo?aba=doc&dialog=nova&tipo=doc`):** seletor de tipo no topo (`Fluxo executável` vs. `Documentação de processo`), ocultando imediatamente *"Montar o fluxo com o agente de IA"* e *"Etapa 1 + Formulário da Etapa 1"*; campos Nome (`*`), Ícone, Área (pré-selecionada se filtrada), Dono do processo, Resumo curto, Chave técnica e nota de item não executável.

### 2. Tela do documento (`#/documento`) — Cabeçalho e 4 abas
- **Cabeçalho:** breadcrumb `Catálogo (Documentação de processo) › <Área> › <Nome>`, código, pílulas de rascunho/vigente/em revisão, `EditLockPill`, alternância **`Vigente · Rev. 4 | Rascunho`**, botão **`Ficha do processo`**, barra do rascunho (`Desfazer/Refazer`, `Salvar rascunho`, `Validar`, `Exportar`, `AutosaveStatus`, `Descartar rascunho`), botão primário **`Fechar revisão e pedir aprovação`** (**[D5]**) e `EditLockBanner` quando outro usuário edita (`lock=outro`). **Nunca** exibe `lockVersion`, `Publicar`, `Testar rascunho` ou `.bpmpkg`.
- **Aba 1 — `Diagrama BPMN`:**
  - **Documentação do fluxo em foco:** faixa de resumo colapsável no topo + painel direito completo com barra de preparo para revisão e todos os campos obrigatórios (`Nome`, `Área`, `Objetivo`, `Escopo`, `Dono`) e opcionais (resumo, áreas envolvidas, gatilho/entradas, saídas, sistemas, regras/normas, indicadores, riscos → controles, glossário, documentos relacionados, fluxo executável correspondente, situação `as-is`/`to-be`, código, próxima revisão, etiquetas e aviso LGPD), além do diálogo **`Ficha do processo`** (`dialog=ficha`).
  - **Paleta completa do `bpmn-js` 18.31.0 em português (`>= 760 px`, modo Editar):** coluna compacta de categorias + flyout rolável com busca rápida e aviso explícito de limites técnicos (sem prometer Coreografia, Conversação, Evento múltiplo/múltiplo paralelo nem `DataInput`/`DataOutput` isolados). Veja também `#/paleta`.
  - **Painel do elemento selecionado:** muda os campos conforme o tipo BPMN — Atividade (`sel=t5` e `sel=t2`, com herança `Herdado da raia: Compras` + `Sobrescrever` e vínculo `Documento detalhado`), Gateway (`sel=gw`, aviso de critério ausente + saídas), Evento, Fluxo (`sel=f4`), Depósito de dados (`sel=ds`, checkbox LGPD), Pool/Raia e Anotação.
  - **Lista acessível de elementos (`painel=elementos`) e Validação (`painel=validacao`):** árvore por Pool/Raia com busca e filtro (`Todos`, `Sem documentação`, `Com avisos`), separação clara entre **Bloqueios para fechar revisão** e **Avisos**, e bloco de **Documentação de elementos removidos** (`Copiar` / `Descartar`).
- **Aba 2 — `Histórico` (`tab=historico`):** filtros por Área (`Diagrama`, `Documentação do fluxo`, `Elementos`, `Edição`), Pessoa, Período e Busca, lista por dia com `Desfazer`, painel lateral de detalhe antes/depois (ou diálogo modal abaixo de `1100 px`) com `Voltar a este ponto`, e nota diferenciando **Histórico** de **Revisões**. Oculta para `Leitor comum`.
- **Aba 3 — `Revisões` (`tab=revisoes`):** cartão da **Vigente** (`Rev. 4`), cartão do pedido **`Em revisão`** (`Rev. 5`) com ações por papel (`Retirar pedido` para autora; `Abrir retrato para revisar`, `Aprovar` e `Devolver com comentário` para revisor designado ou reserva, sempre `autor ≠ aprovador`), diálogo **`Fechar revisão e pedir aprovação`** (`dialog=fechar`, com simulação de estado bloqueado e estado pronto), linha do tempo de revisões anteriores e tela de **Comparação de revisões** (`comparar=r5` e estado `cmp=semdif` *"Diagrama reorganizado"*).
- **Aba 4 — `Controle de acesso` (`tab=acesso`, **[D4]**):** banner deixando explícito que a Área do catálogo não controla acesso, alternador de prévia **`F1 · informativo | F3 · editável`**, **Opção B recomendada** (Dono, restrição opcional de editores dentro de `designer`/`admin`, Revisores por pessoa/grupo + reserva, Leitura do vigente aberta ou restrita a `bpm_groups`, leitura do rascunho/histórico, matriz resumo e seção **Ciclo de vida** com Arquivar / Excluir apenas se nunca teve revisão aprovada).

---

## Cobertura dos elementos do `bpmn-js` 18.31.0

Conferida contra o próprio pacote do projeto (`apps/web/node_modules/bpmn-js/lib/features/replace/ReplaceOptions.js` e `popup-menu/PopupEntries.js`):

| Grupo | No bpmn-js | No protótipo |
|---|---|---|
| Atividades (9 tarefas + 6 subprocessos) | 15 | 15 |
| Gateways | 5 | 5 |
| Eventos de início (8 + 5 não interruptivos) | 13 | 13 (os 5 não interruptivos agrupados em 1 item) |
| Eventos intermediários (5 de captura + 6 de disparo) | 11 | 11 |
| Eventos de borda (simples + 8 + 5 não interruptivos) | 14 | 14 (os 5 não interruptivos agrupados em 1 item) |
| Eventos de fim | 8 | 8 |
| Dados (objeto e depósito) | 2 | 2 |
| Pools (expandido e recolhido) | 2 | 2 |
| **Total de tipos do menu de troca** | **70** | **70** |
| Ligações (sequência, condicional, padrão, mensagem, associação, associação de dados) | 6 | 6 |
| Ferramentas e operações de raia | 4 + raias | 4 + raia, inserir acima e abaixo |
| Marcadores (laço, multi-instância paralela e sequencial, compensação) | 4 | no menu do elemento, desenhados pelo canvas |

Fora da paleta por limite do bpmn-js (não prometer): coreografia, conversação, evento múltiplo e múltiplo paralelo, `DataInput`/`DataOutput` isolados.

O **canvas** desenha todo esse vocabulário no estilo do diagrama do BPM (`drawShape` e `drawFlow` em `assets/doc.js`). Em `app.html#/paleta`, cada item mostra o ícone da paleta e a amostra de como aparece no desenho.

---

## Ajustes de 18/12/2026 (Designer UI/UX, a pedido do usuário)

Reúne o melhor deste protótipo com o canvas `design-ui-ux/fluxos-de-documentacao`, mantendo o visual deste:

- **Desenhador do canvas completo:** antes só desenhava 8 formas (tarefa de usuário e de serviço, gateway exclusivo, 3 eventos, depósito e anotação). Agora desenha os 70 tipos, as 6 ligações e os marcadores.
- **Exemplo mais rico:** pool externo recolhido **Fornecedor** com 2 fluxos de mensagem, evento de borda temporizador não interruptivo, fim por escalonamento e objeto de dados **Nota fiscal**. Os IDs anteriores foram mantidos (validação, histórico e comparação seguem iguais).
- **Marca d'água real do bpmn.io:** o mesmo logotipo, cor e posição do editor (`DiagramStage`), no lugar do selo desenhado. O verificador agora aceita o tamanho real (53 × 21 px).
- **Minimapa real:** o próprio desenho em miniatura, com o retângulo da área visível, no lugar de blocos cinza.
- **Cabeçalhos do pool e das raias visíveis com a paleta aberta:** o desenho começa depois da coluna de categorias.
- **Painel do elemento com Anterior / Próximo,** na ordem de leitura do processo, para quem revisa a documentação elemento a elemento.
- **Lista de elementos** inclui o participante externo e os fluxos de mensagem.

---

## Regra da licença `bpmn-js` e comportamento nos 3 breakpoints

| Breakpoint | Comportamento do layout e proteção da marca d'água `bpmn.io` |
|---|---|
| **1440 px** | Sidebar fixa (`236 px`), painel direito (`384 px`) **ao lado** do canvas (nunca sobreposto), minimapa acima da marca d'água (`bottom: 52px`) e flyout da paleta limitado em largura e altura (`max-height: calc(100% - 66px)`). |
| **820 px** | Sidebar recolhível no botão de menu, barra do rascunho compacta sem quebrar, painel lateral (`308 px`) recolhível que empurra o canvas sem cobrir `bpmn.io`. |
| **390 px** | Edição gráfica e paleta **desativadas** (`< 760 px`), diagrama em modo somente leitura com marca d'água visível no canto inferior direito do canvas, nota informativa e **Lista acessível de elementos / Documentação aberta abaixo do canvas** (nunca por cima dele). |

> Dica: ative o botão **`Zona bpmn.io`** no topo do [`index.html`](./index.html) (ou `?zona=1` na URL) para visualizar o retângulo tracejado da zona reservada em qualquer cena.

---

## Pontos sinalizados que aguardam decisão do usuário

Todos os pontos abertos aparecem marcados na interface com a pílula **`D2`**, **`D4`**, **`D5`** ou **`D7`** (com tooltip explicativo e página consolidada em [`app.html#/decisoes`](./app.html#/decisoes)):

- **D2 — Nome e vocabulário:** prototipado com *"Documentação de processo"* na aba/diálogo (com prévia ao vivo das alternativas *"Documentação"* e *"Mapa de processo"* em `#/decisoes`), *"Revisões"* exclusivo para versões fechadas com aprovação e ausência total de `lockVersion`.
- **D4 — Controle de acesso:** prototipada a **Opção B** (papéis globais + dono, revisores e leitura por grupos, com alternador F1 informativo vs. F3 editável), destacando as alternativas A e C em `#/decisoes`.
- **D5 — Revisões e rigidez de fechamento:** prototipado 1 revisor com aprovação (`autor ≠ aprovador`) e bloqueio restrito a Objetivo, Escopo, Dono e Descrição/Responsável das atividades (demais itens como aviso).
- **D7 — Navegação no Catálogo:** prototipada a 3ª aba visível para todos os autenticados, com comparativo visual das alternativas (item de menu próprio vs. filtro "Tipo") em `#/decisoes`.

---

## Capturas verificadas (`screenshots/`)

Geradas e auditadas automaticamente por [`tools/verify-and-capture.mjs`](./tools/verify-and-capture.mjs) (`0` erros de console/runtime, `0` overflow horizontal e hit-test `elementFromPoint` aprovado sobre `.bjs-powered-by` em 100% das cenas de diagrama nos 3 breakpoints):

- `00-estudio-visualizador.png` — Estúdio interativo com seletores de cena, papel e breakpoint
- `01-catalogo-doc-1440.png` — Catálogo · Aba Documentação (Cartões, Editor, 1440 px)
- `02-catalogo-lista-leitor-1440.png` — Catálogo · Aba Documentação (Lista, Leitor comum, 1440 px)
- `03-dialogo-nova-doc-1440.png` — Diálogo · Novo documento de processo (1440 px)
- `04-doc-diagrama-foco-1440.png` — Aba Diagrama BPMN + Documentação do fluxo em foco (1440 px)
- `05-doc-paleta-atividades-1440.png` — Paleta completa aberta + zona protegida `bpmn.io` (1440 px)
- `06-doc-elemento-atividade-1440.png` — Painel do elemento: Atividade em raia (1440 px)
- `07-doc-elemento-gateway-1440.png` — Painel do elemento: Gateway com aviso de critério (1440 px)
- `08-doc-novo-vazio-1440.png` — Estado vazio: Documento recém-criado (1440 px)
- `09-doc-historico-1440.png` — Aba Histórico com detalhe antes/depois (1440 px)
- `10-doc-revisoes-revisor-1440.png` — Aba Revisões na visão do Revisor designado (1440 px)
- `11-doc-comparacao-1440.png` — Comparação visual e textual entre revisões (1440 px)
- `12-doc-acesso-1440.png` — Aba Controle de acesso · Opção B F3 + Ciclo de vida Admin (1440 px)
- `13-doc-ficha-1440.png` — Diálogo Ficha do processo · Leitor comum (1440 px)
- `14-decisoes-1440.png` — Prancha de decisões D2, D4, D5 e D7 (1440 px)
- `15-catalogo-doc-820.png` — Catálogo em 820 px
- `16-doc-diagrama-820.png` — Diagrama + Paleta de Eventos + Elemento + zona `bpmn.io` em 820 px
- `17-doc-revisoes-820.png` — Aba Revisões em 820 px
- `18-catalogo-doc-390.png` — Catálogo em 390 px
- `19-doc-diagrama-lista-390.png` — Diagrama somente leitura + Lista acessível de elementos + zona `bpmn.io` em 390 px
- `20-doc-elemento-390.png` — Diagrama somente leitura + Documentação do elemento abaixo do canvas em 390 px
