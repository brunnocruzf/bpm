# ADR-0026 — Onda 3: pacotes de formulário, AX opcional, comparar versões, pacote de processo e cenários de teste

- **Status:** aceito (2026-11-13)
- **Relaciona:** ADR-0003 (formulários e saneador), ADR-0016 (catálogo REST de integrações), ADR-0019 (organização nova começa vazia), ADR-0024 (histórico do rascunho), ADR-0025 (testar rascunho)
- **Fora do escopo por ordem do usuário:** M20 (papéis por fluxo) e M23 (retenção e anonimização). Nada deles foi implementado.

## M05 — pacotes de formulário ativáveis

Dois pacotes, `ax2012` e `action-plan`, que a organização liga ou desliga em Configurações → Pacotes de formulário
(`app_setting` `forms.packages`, rota `admin/settings/form-packages`, PUT `{active: string[]}`). O valor guarda um mapa
chave → ativo; a API devolve cada pacote com `usage {forms, flows}`, que alimenta "Usado em 14 formulários de 3 fluxos".

- Padrão sem gravação: TMSA e demonstração começam com todos ativos, as demais organizações com nenhum (ADR-0019).
- Desativar só tira os componentes da paleta (`formPackages` no `/meta`) e as fontes e operações dos catálogos do editor.
  Formulários que já usam o pacote seguem abrindo, validando e sendo editados.
- **O `FormioSchemaSanitizer` não mudou**: a saída dele (e portanto o hash dos formulários publicados e o FOR-784 que a
  semente republica) é a mesma com o pacote ligado ou desligado. Há teste.
- Uso do pacote: `axlookup` → `ax2012`; `datagrid` de chave `acoes` → `action-plan`.

## M17 — AX como pacote de integração

O que é do AX mora em `app/Packages/Ax2012`: as quatro fontes de consulta (`tpr`, `item`, `purchaseOrder`, `supplier`), a
operação `ax.transferAndBlock` do PO 159 e os transportes (MOCK, REST_FACADE, AIF_WCF, SQL_READONLY_VIEW). O núcleo só
conhece a interface `IntegrationPackage`; o antigo `AxGateway` virou o genérico `Integrations\OperationGateway`.

- Instalação nova (pacote desligado) não lista fontes de AX no `/meta`, nem a operação do PO 159 em `serviceOperations`,
  nem as operações fixas em Integrações → Mapeamentos.
- **As chaves continuam resolvendo** (`FieldCatalog::lookupSources()`, `StageCatalog::serviceOperations()`,
  `BpmOperations::find()`), para não quebrar formulários e fluxos já publicados. Só as listas do editor filtram.
- Um teste impede que o código fora de `app/Packages/Ax2012` volte a depender de classes do AX.
- Restos de AX fora do pacote, de propósito: a chave `bpm.ax` do `config/bpm.php`, o campo `ax` da resposta de
  `GET admin/integrations`, o tipo de componente `axlookup` (está salvo nos formulários) e o `system` que o catálogo
  mostra por padrão. Mudá-los quebraria contrato com a tela e dados já gravados.

## M03 — comparar versões

`GET definitions/{key}/versions/{v}/diff?against={n}` e `diff.pdf`. Compara dois retratos (`DraftSnapshot`) por chave
estável (etapa, formulário, campo): renomear é alteração, não remover e adicionar. O texto sai em linguagem de negócio.

- Os dois lados passam pelo saneador atual antes de comparar. Sem isso, uma mudança só do saneador (o endurecimento de
  2026-11-10 acrescentou `inputFormat: plain` e tirou o `widget` do calendário) aparecia como "campo alterado" em
  formulários que ninguém editou.
- Selo `incompatible`: etapa removida, tipo da etapa trocado, caminho que passou a levar a outro destino ou foi
  removido. É o critério para a migração de solicitações entre versões (N14); novas versões nunca afetam solicitações em
  andamento, que seguem na versão em que abriram.
- O PDF usa o renderizador nativo e a marca da organização.

## N06 — pacote de processo (.bpmpkg)

ZIP com `manifest.json` (formato 1, versão do produto, autor, hash de cada arquivo e do conjunto), `flow.json`,
`forms/<chave>.json`, `notifications.json`, `groups.json` (chave e nome, **sem membros**), `integrations.json` (operação e
contrato esperado, **sem endereço nem credencial**) e `scenarios.json`.

- O hash garante **integridade**, não autoria: quem recria o ZIP recalcula o hash. Por isso o conteúdo é entrada não
  confiável: lista fechada de nomes de arquivo, limites de tamanho, de quantidade e de tamanho já descompactado, leitura
  só do tamanho declarado, formulários pelo `FormioSchemaSanitizer` e configuração de etapa pelo mesmo saneamento do editor.
- Conferência (`POST flows/import/preview`) não grava nada. Aplicação (`POST flows/import/apply`) cria sempre um
  **rascunho** (fluxo novo ou nova versão de fluxo existente sem rascunho) e nunca publica.
- O que falta no destino vira escolha: grupo (criar vazio, mapear, deixar pendente) e operação de integração (mapear,
  deixar pendente). Pendência vira erro de validação do rascunho (`lane_unknown`, `service_operation`, e o novo
  `lookup_source` para consulta de formulário sem fonte) até ser resolvida.
- Importar exige designer ou admin; exportar, quem lê definições. Auditoria `flow.package_exported` e
  `flow.package_imported`, ambas com o hash.
- A importação trocou `StageService::sanitizeConfig` de privado para público.

## M04 — cenários de teste

Um cenário é uma execução de "Testar rascunho" guardada no fluxo (tabela `draft_test_scenario`): a abertura, as respostas de
cada etapa, as respostas e falhas simuladas das integrações, os tempos avançados e o caminho e resultado esperados. Para
isso o `draft_test.simulations` passou a registrar também `started` e `task_completed` (com os dados) e as respostas
simuladas guardam os valores. Anexos não viajam no cenário.

- **Reexecução sem interação** (`POST definitions/{key}/test-scenarios/run`): cada cenário roda como um teste de rascunho
  isolado, conduzido passo a passo (abre, conclui etapas, responde ou falha integrações, avança o tempo) e apagado ao
  terminar. Nenhuma solicitação real, nenhum e-mail para terceiros, o AX nunca é chamado. O motor responde de forma
  assíncrona, então o avanço acontece a cada consulta da lista e pelo job `AdvanceScenarioRuns`.
- **Situação:** `passed`, `failed`, `outdated` (etapa do cenário que deixou de existir ou mudou de tipo: não é falha),
  `error` (o teste não terminou) e `running`. A diferença vem como caminho esperado × obtido e uma frase.
- O caminho só registra etapas humanas, integrações, esperas e o fim; **decisões não entram**, porque o produto não
  guarda registro delas. Uma rota que muda aparece como outro destino depois da última etapa em comum.
- Opção por fluxo `block_publish_on_failing_scenarios`: publicar com cenário cuja última reexecução contra o rascunho
  falhou dá 409 `scenarios_failing`. Desatualizado só avisa; cenário nunca reexecutado não bloqueia.
- Os cenários viajam no pacote (N06). Limite por fluxo `BPM_DRAFT_SCENARIO_MAX` (30).
- Dados de cenário são digitados pelo designer: devem ser fictícios.
