# ADR-0003 — Formulários com Form.io client-side, persistidos pela API TMSA

- **Status:** aceito

## Decisão

- Builder e Renderer do `@formio/js` (MIT) embutidos em componentes Vue (`FormBuilderPanel.vue`, `FormRenderer.vue`). **Não** há Form.io API Server (core server OSL 3.0) no MVP.
- Schema JSON é salvo por `PUT /definitions/{key}/versions/{v}/forms/{formKey}` somente em rascunho e passa pelo `FormioSchemaSanitizer`:
  - remove `customConditional`, `calculateValue`, `customDefaultValue`, `logic`, `validate.custom/json` e afins (sem JavaScript livre);
  - selects apenas com valores fixos (sem URL/recursos externos); upload sempre via storage `tmsa`;
  - HTML de conteúdo sanitizado por lista branca; rótulos como texto puro;
  - keys válidas, únicas e não reservadas; limites de tamanho/profundidade/quantidade.
- No builder, as abas/painéis de código (Lógica, JS de validação/condicional/cálculo) ficam ocultos; o renderer de execução roda com `Evaluator.noeval`.
- Submissões são validadas **no servidor** (`SubmissionProcessor`): visibilidade condicional, obrigatoriedade, tipos, opções, tamanhos, anexos autorizados; campos somente leitura vêm do contexto da instância; campos `tmsaAuto` são calculados no servidor; consultas AX são reexecutadas e registradas (origem/horário).
- Formulário pertence a **uma** etapa de **uma** versão (`form_schema_version.stage_version_id` único). "Usar como modelo" copia o schema (cópia independente).
- Mesma `key` em formulários diferentes = mesmo dado de negócio (cópia automática; tipos devem ser compatíveis — validado na publicação).

## Extensões TMSA

- `properties.tmsaAuto`: `user.name|user.area|user.email|now.date|now.datetime|instance.*|sequence:<CHAVE>|counter:<CHAVE>`.
- Componente `axlookup`: `lookupSource` (tpr, item, purchaseOrder, supplier) + `fillMap` (campo AX → key destino).

## Consequências

Componentes Form.io fora do subset (assinatura, endereço, editgrid, etc.) são recusados com mensagem explicativa. Schemas históricos continuam renderizáveis (submissão guarda o hash e aponta o schema da versão).

## CSP e `unsafe-eval`

O Form.io compila templates (lodash `template`) em runtime; com `script-src 'self'` o builder falha (`EvalError`). A CSP do SPA permite `'unsafe-eval'`, mas **não** `'unsafe-inline'` nem origens externas para scripts. Mitigações: propriedades de código do designer são removidas no servidor antes de persistir; o renderer de execução usa `Evaluator.noeval`; schemas só vêm da API TMSA. Reavaliar se o Form.io oferecer templates pré-compilados para o builder.

## Atualização (2026-11-10): edição de JSON no construtor

O construtor passou a ter "Editar JSON" em cada componente e importação/exportação do formulário inteiro. Ele roda com eval ligado, e várias propriedades do Form.io viram JavaScript ali, mesmo sem aparecer nos painéis. A CSP não impede isso: `'unsafe-eval'` libera o template, e o código roda na origem do SPA, com a sessão de quem abriu o construtor. O `FormioSchemaSanitizer` passou a tratar também:

- **Removidas:** `shortcutButtons` e `datePicker.disableFunction` (calendário); `widget`, que põe o calendário num campo de texto (o select continua com `choicesjs`); `addons`; `attributes`; no texto longo, `editor`, `wysiwyg`, `as`, `isUploadEnabled`, `uploadUrl`, `uploadDir` e `uploadStorage`; e `serverOverride`, `kickbox`, `errors` e `fileNameTemplate`.
- **Datas:** `datePicker.minDate`, `datePicker.maxDate` e `defaultDate` só como data literal (`AAAA-MM-DD`, hora opcional). Uma expressão como `moment()` é descartada, porque o Form.io executa como JavaScript o que não for data. No renderer de execução (`noeval`) ela já não funcionava.
- **Templates:** `{{ }}` e `{% %}` saem dos textos (rótulo, descrição, dica, placeholder, título, legenda, prefixo, sufixo, rótulo de erro, botão do repetidor e rótulos das opções) e do HTML de `content` e `htmlelement`, inclusive quando vêm como entidade (`&#123;`). A dica (`tooltip`) é interpolada em toda renderização, inclusive no construtor.
- **Forçadas:**
  - `inputFormat: 'plain'` no texto curto e no longo. Com outro formato, a tela de leitura mostra como HTML o que a pessoa digitou; o padrão do texto longo é `html`.
  - `dataSrc: 'values'`, sem `data`, no rádio e na múltipla escolha. Com fonte por URL, o Form.io interpola a URL como template.
  - `fileMaxSize` e `fileMinSize` só como tamanho (ex.: `20MB`), porque também são interpolados.
- **Vários valores:** `multiple` sai do campo simples (texto, número, moeda, e-mail, telefone, data, hora, consulta AX, caixa de seleção e rádio). O `SubmissionProcessor` não aceita lista nesses tipos: o formulário salvava e a etapa não concluía. A remoção é silenciosa, e não um 422, porque o construtor deixa de mostrar a opção nesses tipos: um rascunho antigo com ela ligada não teria onde desligá-la. Para repetir um campo, usa-se o Repetidor. Lista e anexo continuam aceitando vários valores.

Schemas já gravados só passam pelas regras novas quando são salvos de novo. Uma versão nova copia o schema publicado como está.

**No construtor (front):**

- **Editor Ace local.** O editor de código Ace (`ace-builds` 1.45.2, BSD-3-Clause, ver [ADR-0008](0008-licencas-de-dependencias.md)) vai empacotado no SPA e só é carregado quando um editor de código abre. Antes, o Form.io o baixava de `cdn.form.io`, a CSP bloqueava, e "Editar JSON" e o HTML do conteúdo ficavam vazios. O Ace roda sem worker, porque a CSP não libera `blob:` para scripts. Descrição e Dica viraram caixas de texto comuns, já que o servidor grava as duas como texto puro.
- **Diálogo "JSON do formulário".** Fica na aba Formulários e no rodapé do construtor. "Importar arquivo" só troca o conteúdo do editor, e "Exportar JSON" gera `{chave}-v{n}.json`. "Salvar formulário" usa o mesmo PUT e lista no próprio diálogo os erros do 422, por campo.
- **Mesmas regras no front.** Como os schemas antigos só passam pelo servidor quando são salvos de novo, o front aplica as regras desta seção (`formJson.ts`) antes de o schema entrar no construtor, na pré-visualização ou na importação. O renderer de execução força `inputFormat: 'plain'` no texto curto e no longo, o que cobre as versões publicadas.
- **Opções ocultas e tradução.** As opções correspondentes ficam ocultas nos formulários de edição (lista em `formio.ts`). A interface do Form.io está em pt-BR, sem traduzir o que o designer digita (`formio-pt.ts`).

## Atualização (2026-11-10): condições de exibição

- **Até 10 condições por componente.** Acima disso, o sanitizador recusa (422) em vez de cortar. Cortar mudaria a regra em silêncio: com "qualquer uma", sumiria uma saída; com "todas", uma exigência. O construtor também para em 10.
- **Chave fora do formulário.** A validação do fluxo avisa (`form_condition_field`), sem bloquear a publicação, quando uma condição de exibição usa uma chave que não está no próprio formulário. No navegador e no servidor esse valor é lido como vazio, e a condição dá sempre o mesmo resultado. Para usar o dado de uma etapa anterior, o campo entra neste formulário como somente leitura.
- **Construtor sem JavaScript.** A aba Condicional do componente troca a opção Simples (uma condição) e a Avançada (JavaScript) por uma lista de condições, com "todas" ou "qualquer uma" e "Mostrar quando" ou "Ocultar quando" (`conditionalField.ts`, `ConditionalPanel.vue`, regras em `conditions.ts`). Grava `conditional.show`, `conjunction` e `conditions` (`component`, `operator`, `value`), o formato que o servidor e o renderer já avaliam. Os operadores dependem do tipo do campo de referência (número compara com número; hora compara igualdade e vazio; data só oferece vazio, porque o valor gravado traz hora e fuso, como `2026-11-10T00:00:00-03:00`, e o servidor e o renderer comparam o texto inteiro, então "10/11/2026" nunca seria igual), para o servidor nunca receber um que recusa. Um componente com `when`/`eq` abre como uma condição "é igual a" e, ao salvar, sai só com `conditions`. Sem condições volta ao padrão do Form.io (`show: null`, campo sempre visível). Enquanto houver condição incompleta ou com campo que não existe mais, o Salvar do diálogo fica desabilitado. Os campos oferecidos são os do mesmo nível, os mesmos de `RoutingEditor.vue`: sem o próprio componente, repetidor, arquivo, seleção múltipla de opções, layout e botão.

## Atualização (2026-11-10): janelas do construtor

- **Janela no padrão do BPM** (`builderWindow.ts`, estilos `tm-cmp-*` em `formio.scss`): cabeçalho com o ícone do tipo, abas na cor da marca, rodapé fixo (Remover campo, Cancelar, Salvar), pré-visualização que se oculta e, no celular, tela cheia com a pré-visualização recolhida. O link "Ajuda" para a documentação externa do Form.io saiu, e um teste garante que nenhuma janela leva a link externo. Títulos de seção dentro das abas entram por uma tabela única (`sections.ts`), ancorada nos campos que cada aba tem, sem código por tipo.
- **Remover campo pede confirmação do sistema** (PrimeVue), tanto no rodapé da janela quanto na lixeira do componente no construtor, que antes removia direto (só grupos com filhos usavam o `window.confirm` do navegador). Cancelar a confirmação do rodapé mantém a janela aberta.
- **Consulta AX: Preencher campos com o resultado** (`FillMapPanel.vue`, `fillmap.ts`) no lugar da tabela. O JSON do `fillMap` (`[{ from, to }]`, até 10) não muda. O dado marcado `serverOnly` na API (hoje `userId` e `managerUserId` da consulta de colaborador; `fillmap.ts` tem a lista fixa como reserva para a API antiga) pode ficar "só no servidor": o `to` é um nome interno que não é de campo do formulário.

- **Repetidor e paleta no padrão do BPM** (`gridTemplates.ts`, `builderComponentTemplate` em `builderWindow.ts`, estilos `tm-grid-*` e a paleta em `formio.scss`). O repetidor usa modelo próprio no formulário, no somente leitura, na pré-visualização e no construtor (os refs do Form.io não mudam, então mínimo, máximo, valores e validações seguem os do Form.io): moldura única, cabeçalho com `scope="col"`, remover só com ícone (desabilitado na única linha de um repetidor obrigatório), rodapé com o botão e a contagem, e cartões por linha em contêineres estreitos, com o nome da coluna vindo de `data-label`. A paleta troca "TMSA" por "Atalhos prontos" (o nome da organização não fica fixo), desliga o grupo `resource` do Form.io e liga `keyboardBuilder` (Tab nos itens e Enter para acrescentar). A barra de ações do campo (mover, editar, duplicar, remover) é um modelo próprio; "Duplicar" usa copiar e colar abaixo do Form.io, e "Editar JSON" do componente continua na barra.

## Campos sensíveis (relatórios)

`properties.tmsaSensitive` (checkbox "Campo sensível" na aba API do builder) marca o campo como sensível: em relatórios e exportações ele aparece como "•••• restrito" para quem não tem a permissão `data.sensitive` (o autor da submissão vê o próprio dado). Chaves/tipos típicos de PII (CPF, CNPJ, RG, telefone, senha) são tratados como sensíveis automaticamente. Ver [ADR-0011](0011-relatorios-e-carbone.md).
