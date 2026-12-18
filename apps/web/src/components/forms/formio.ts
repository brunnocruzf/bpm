/**
 * Integração Form.io (client-side, sem Form.io API Server).
 *  - Builder e Renderer embutidos em componentes Vue;
 *  - schemas e submissões persistidos pela API Btech;
 *  - upload via provider de storage "tmsa" (API /attachments, URL assinada para download);
 *  - componente customizado "axlookup" (consulta API sob demanda; o servidor reconsulta ao salvar);
 *  - painéis de JavaScript livre ocultos no builder (o servidor também remove essas propriedades);
 *  - interface em pt-BR (formio-pt.ts) e editor de código Ace empacotado, sem CDN.
 */
import { Components, Formio, Providers, Utils } from '@formio/js'
import flatpickr from 'flatpickr'
import { Portuguese } from 'flatpickr/dist/l10n/pt'
import 'flatpickr/dist/flatpickr.min.css'
import timezonesUrl from 'moment-timezone/data/packed/latest.json?url'
import { api, errorMessage } from '@/api/http'
import type { Meta } from '@/api/types'
import { installBuilderWindow } from './builderWindow'
import { CONDITIONS_FIELD, registerConditionsField } from './conditionalField'
import { FILLMAP_FIELD, registerFillMapField } from './fillMapField'
import { addSections } from './sections'
import { ACE_MESSAGES_PT, COMPONENT_TITLES_PT, FORMIO_MESSAGES_PT, translateEditForm } from './formio-pt'
import { lookupQuery } from './lookupContext'
import { API_SYSTEM, systemDataOf, systemIn } from './systemLabel'
import { registerCalculatedField } from './calculatedField'
import { generalEditFields, generalPalette, registerGeneralFields, setGeneralOptions } from './generalFields'

let initialized = false
let uploadContext: { taskId?: string } = {}
let aceLoading: Promise<any> | null = null

export function setUploadContext(ctx: { taskId?: string }) {
  uploadContext = ctx
}

/** Renderer de execução: avaliação de JS desativada (noeval). Builder: habilitada (código interno do Form.io). */
export function setStrictEvaluation(strict: boolean) {
  ;(Utils as any).Evaluator.noeval = strict
}

export function fileService() {
  return new (Formio as any)(window.location.origin)
}

/** Traduções do Form.io (opção `i18n` do builder e do renderer). */
export const PT_BR = { pt: FORMIO_MESSAGES_PT }

/**
 * Editor de código Ace (JSON do componente, HTML do conteúdo e diálogo "JSON do formulário"). O Form.io 5
 * baixaria o Ace de cdn.form.io, bloqueado pela CSP, e guardaria a falha para a sessão inteira; esta é a
 * cópia empacotada, carregada só quando um editor de código abre.
 */
export function loadAce(): Promise<any> {
  aceLoading ??= (async () => {
    const { default: ace } = await import('ace-builds/src-noconflict/ace')
    await Promise.all([
      import('ace-builds/src-noconflict/mode-json'),
      import('ace-builds/src-noconflict/mode-html'),
      import('ace-builds/src-noconflict/theme-xcode'),
    ])
    ace.config.setMessages(ACE_MESSAGES_PT, { placeholders: 'dollarSigns' })
    // sem worker em nenhum editor: o Ace o cria por blob:, que a CSP bloqueia. Precisa ser o padrão da sessão,
    // porque o Form.io aplica o modo antes do useWorker das opções e o worker já nasceria
    ace.config.setDefaultValue('session', 'useWorker', false)
    // o Form.io chama setValue sem posição do cursor, e o Ace seleciona o texto inteiro: com o teclado, a
    // primeira tecla apagaria o JSON do componente. Sem posição, o cursor vai para o início
    const { Editor } = ace.require('ace/editor')
    const setValue = Editor.prototype.setValue
    Editor.prototype.setValue = function (this: unknown, value: string, cursorPos?: number) {
      return setValue.call(this, value, cursorPos ?? -1)
    }
    return ace
  })()
  aceLoading.catch(() => {
    aceLoading = null
  })
  return aceLoading
}

/** Opções do Ace nos editores do próprio Form.io; sem worker (a CSP não libera blob:) e com teclado acessível (Esc sai do editor). */
const ACE_SETTINGS = { useWorker: false, enableKeyboardAccessibility: true, textInputAriaLabel: 'Editor de código', showPrintMargin: false }

/**
 * Editores dos formulários de edição: CKEditor e Quill (o Form.io baixaria de CDN) viram o Ace local, para
 * HTML. Descrição e Dica, que o servidor grava como texto puro, viram caixas de texto comuns, e não o Ace.
 */
function useLocalEditors<T>(form: T): T {
  const visit = (node: any) => {
    if (!node || typeof node !== 'object') return
    if (Array.isArray(node)) return node.forEach(visit)
    if (node.type === 'textarea' && (node.key === 'description' || node.key === 'tooltip')) {
      delete node.editor
      delete node.as
      delete node.wysiwyg
      node.rows = 3
    } else if (node.type === 'textarea' && (node.editor === 'ckeditor' || node.editor === 'quill')) {
      node.editor = 'ace'
      node.wysiwyg = undefined
    }
    visit(node.components)
  }
  visit(form)
  return form
}

/**
 * Interface do construtor em pt-BR sem traduzir o que o designer digita: os formulários de edição são
 * traduzidos no próprio JSON, e os nomes dos componentes vêm de COMPONENT_TITLES_PT.
 */
function installPtBr() {
  const registry = (Components as any).components as Record<string, any>
  const translated = new WeakSet<object>()
  const builderInfoGetter = (C: any): (() => any) | undefined => {
    for (let o = C; o; o = Object.getPrototypeOf(o)) {
      const getter = Object.getOwnPropertyDescriptor(o, 'builderInfo')?.get
      if (getter) return getter
    }
  }
  for (const [type, Component] of Object.entries(registry)) {
    const title = COMPONENT_TITLES_PT[type]
    const getter = builderInfoGetter(Component)
    if (title && getter) {
      // o componente recém-arrastado nasce com o rótulo igual ao nome no menu (o padrão do Form.io é em inglês);
      // o schema() da classe não muda, então rótulos já salvos ficam como estão
      Object.defineProperty(Component, 'builderInfo', {
        configurable: true,
        get: () => {
          const info = getter.call(Component)
          const schema = info.schema ? { ...info.schema, label: title } : info.schema
          if (schema && type === 'panel') schema.title = title
          if (schema && type === 'fieldset') schema.legend = title
          return { ...info, title, schema }
        },
      })
    }
    const own = Object.getOwnPropertyDescriptor(Component, 'editForm')
    if (!own || typeof own.value !== 'function') continue
    const editForm = own.value
    // AxLookup chama o editForm do Texto curto: o mesmo objeto não é traduzido duas vezes ("Date" → "Data" → "Dados")
    Object.defineProperty(Component, 'editForm', {
      ...own,
      value(this: unknown, ...args: unknown[]) {
        const form = editForm.apply(this, args)
        if (form && typeof form === 'object' && !translated.has(form)) {
          translated.add(form)
          addSections(translateEditForm(useLocalEditors(form)))
        }
        return form
      },
    })
  }
  installBuilderWindow()
  // listas (Choices.js): o botão de remover o item escolhido tem texto próprio, que o Form.io não traduz
  const Select = registry.select
  const choicesOptions = Select?.prototype?.choicesOptions
  if (typeof choicesOptions === 'function') {
    Select.prototype.choicesOptions = function (this: unknown, ...args: unknown[]) {
      return { ...choicesOptions.apply(this, args), removeItemIconText: () => 'Remover item', removeItemLabelText: (value: unknown, _raw: unknown, item?: { label?: string }) => `Remover item: ${item?.label ?? value}` }
    }
  }
}

let currentMeta: Meta | null = null

export function setupFormio(meta: Meta | null) {
  if (meta) {
    currentMeta = meta
    setGeneralOptions({
      cepSources: (meta.lookupSources ?? []).filter((source) => source.key.startsWith('api:') || source.key.startsWith('map:')).map((source) => ({ key: source.key, label: source.label })),
      groups: (meta.groups ?? []).map((group) => ({ key: group.key, label: group.name })),
    })
  }
  if (initialized) return
  initialized = true

  // Ace sob demanda: o requireLibrary do Form.io devolve este "thenable" e não injeta o script do CDN.
  ;(Formio as any).libraries.ace ??= { ready: { then: (ok: (v: any) => any, fail?: (e: any) => any) => loadAce().then(ok, fail) } }

  // Calendário do componente Data/hora: o Form.io 5 baixa o flatpickr (JS, CSS e locale) de cdn.form.io,
  // bloqueado pela CSP (script-src 'self'). O requireLibrary não baixa nada se o global já existir,
  // então expomos a cópia empacotada; o CSS vem do import acima.
  flatpickr.l10ns.pt = Portuguese
  Object.assign(window, { flatpickr, 'flatpickr-pt': Portuguese })
  // Fusos (moment-timezone): o widget busca `${cdn}/data/packed/latest.json` (connect-src também bloqueia);
  // o "#" transforma esse sufixo em fragmento, que não vai ao servidor, e o fetch pega o JSON empacotado.
  ;(Formio as any).cdn.setOverrideUrl('moment-timezone', { cdn: `${timezonesUrl}#` })

  // Provider de storage Btech
  const TmsaStorage: any = function () {
    return {
      title: 'Btech',
      name: 'tmsa',
      async uploadFile(file: File) {
        const fd = new FormData()
        fd.append('file', file, file.name)
        if (uploadContext.taskId) fd.append('taskId', uploadContext.taskId)
        const res = await api<{ file: Record<string, any> }>('/attachments', { method: 'POST', body: fd })
        return { ...res.file, originalName: file.name }
      },
      async downloadFile(file: any) {
        const res = await api<{ url: string }>(`/attachments/${file?.data?.attachmentId}/url`)
        return { ...file, url: res.url }
      },
      async deleteFile() {
        // o binário permanece até a limpeza de órfãos / política de retenção
        return true
      },
    }
  }
  TmsaStorage.title = 'Btech'
  ;(Providers as any).addProvider('storage', 'tmsa', TmsaStorage)

  registerAxLookup(() => currentMeta?.lookupSources ?? [])
  registerConditionsField()
  registerFillMapField(() => currentMeta?.lookupSources ?? [])
  registerCalculatedField()
  registerGeneralFields()
  installPtBr()
}

function registerAxLookup(getSources: () => Meta['lookupSources']) {
  const TextField = (Components as any).components.textfield

  class AxLookupComponent extends TextField {
    static schema(...extend: any[]) {
      const sources = getSources()
      return TextField.schema({ type: 'axlookup', label: 'Consulta API', key: 'consultaAx', lookupSource: sources[0]?.key ?? 'tpr', fillMap: [] }, ...extend)
    }

    static get builderInfo() {
      return { title: 'Consulta API', group: 'tmsa', icon: 'search', weight: 5, schema: AxLookupComponent.schema() }
    }

    // `extend` chega como listas de abas (o builder passa as sobreposições numa lista só); elas precisam
    // ser juntadas às abas daqui, e não aninhadas, para as opções ocultas valerem também na Consulta API
    static editForm(...extend: any[][]) {
      return TextField.editForm(mergeEditTabs([
        {
          key: 'display',
          components: [
            {
              type: 'select', key: 'lookupSource', label: 'Fonte da consulta', weight: 1, input: true, dataSrc: 'values',
              tooltip: 'Sistema consultado quando a pessoa clica em Consultar. Fontes novas são criadas em Integrações.',
              data: { values: getSources().map((s) => ({ label: s.label, value: s.key })) }, validate: { required: true },
            },
            FILLMAP_FIELD,
          ],
        },
      ], ...extend))
    }

    get defaultSchema() {
      return AxLookupComponent.schema()
    }

    attach(element: HTMLElement) {
      const result = super.attach(element)
      const self = this as any
      const input: HTMLInputElement | undefined = self.refs?.input?.[0]
      if (!self.builderMode && !self.options.readOnly && !self.disabled && input?.parentNode && !input.parentNode.querySelector('.tm-axlookup-btn')) {
        const wrap = document.createElement('div')
        wrap.style.display = 'flex'
        wrap.style.alignItems = 'center'
        const btn = document.createElement('button')
        btn.type = 'button'
        btn.className = 'btn btn-outline-secondary btn-sm tm-axlookup-btn'
        btn.innerHTML = '<i class="bi bi-search"></i> Consultar'
        const status = document.createElement('div')
        status.className = 'tm-axlookup-status'
        input.parentNode.insertBefore(wrap, input)
        wrap.appendChild(input)
        wrap.appendChild(btn)
        wrap.after(status)
        self.addEventListener(btn, 'click', () => this.runLookup(status))
        self.addEventListener(input, 'change', () => this.runLookup(status))
      }

      return result
    }

    async runLookup(status: HTMLElement) {
      const self = this as any
      const value = String(self.getValue() ?? '').trim()
      if (!value) return
      const system = getSources().find((s) => s.key === self.component.lookupSource)?.system ?? API_SYSTEM
      status.className = 'tm-axlookup-status'
      status.textContent = `Consultando ${system}...`
      try {
        const res = await api<{ found: boolean; data: Record<string, any>; transport: string }>(`/lookups/${self.component.lookupSource}`, { query: { value, ...lookupQuery(self) } })
        if (!res.found) {
          status.className += ' warn'
          status.textContent = `"${value}" não foi encontrado ${systemIn(system)}.`
          return
        }
        for (const m of self.component.fillMap ?? []) {
          const target = lookupTarget(self, m.to)
          target?.setValue(res.data[m.from] ?? '')
        }
        status.className += ' ok'
        status.textContent = `${systemDataOf(system)} carregados (${res.transport}). O servidor confirma a consulta ao salvar.`
      } catch (e) {
        status.className += ' err'
        status.textContent = errorMessage(e)
      }
    }
  }

  ;(Components as any).addComponent('axlookup', AxLookupComponent)
}

/** Localiza o destino da consulta no mesmo nÃ­vel do campo: raiz do formulÃ¡rio ou linha atual da grade. */
export function lookupTarget(self: any, key: string): any {
  if (self.parent?.type === 'datagrid') {
    return self.parent.rows?.[self.rowIndex]?.[key]
  }

  return self.root?.getComponent?.(key)
}

/**
 * Opções escondidas nos formulários de edição do construtor, por aba (ADR-0003): painéis de JavaScript,
 * opções que dependem do servidor do Form.io, de CDN ou de URL externa (selects só com valores fixos),
 * e opções que o servidor recusa na submissão (SubmissionProcessor). Uma entrada por aba: se a mesma aba
 * se repete, o Form.io desfaz os "ignore" da primeira. Opções aninhadas (as de assistente do Painel) ou
 * com skipMerge ("Value Property") não podem ser ocultadas assim; só aparecem com assistente ou fonte por
 * URL, que o produto não usa, e são traduzidas.
 */
export const HIDDEN_EDIT_OPTIONS: Record<string, string[]> = {
  display: [
    'widget.type', 'widget', 'shortcutButtons', 'tableView', 'conditionalAddButton', 'attrs', 'autoSync',
    // Repetidor: o botão de incluir fica sempre no rodapé (o modelo do repetidor não tem a posição "acima")
    'addAnotherPosition',
    // Texto longo: editores ricos e envio de imagem
    'editor', 'quillInfo', 'wysiwyg', 'as', 'isUploadEnabled', 'uploadStorage', 'uploadUrl', 'uploadOptions', 'uploadDir', 'fileKey',
    // Caixa de seleção como rádio e Hora como texto com máscara: o servidor espera booleano e HH:mm
    'inputType', 'name', 'value',
  ],
  data: [
    'customDefaultValuePanel', 'calculateValuePanel', 'calculateServer', 'allowCalculateOverride', 'persistent', 'protected', 'dbIndex',
    'encrypted', 'redrawOn', 'dataSrc', 'data.url', 'data.custom', 'template', 'serverOverride', 'inputFormat', 'defaultDate', 'customOptions',
    'dataType', 'refreshOn', 'refreshOnBlur', 'clearOnRefresh', 'data.json', 'data.resource', 'data.headers', 'authenticate',
    'ignoreCache', 'lazyLoad', 'selectValues', 'idPath', 'selectFields', 'disableLimit', 'searchField', 'searchDebounce', 'minSearch',
    'filter', 'sort', 'limit', 'noRefreshOnScroll', 'addResource', 'addResourceLabel', 'reference',
  ],
  validation: [
    'custom-validation-js', 'json-validation-json', 'validate.customMessage', 'unique', 'validateOn', 'validateWhenHidden', 'errors', 'kickbox',
    'enableMinDateInput', 'enableMaxDateInput', 'validate.select',
  ],
  // a opção Simples (uma condição) e a Avançada (JavaScript) dão lugar ao painel de condições (CONDITIONS_FIELD)
  conditional: ['simple-conditional', 'customConditionalPanel', 'nextPagePanel'],
  api: ['tags'],
}

/**
 * Só a Lista e o Arquivo aceitam vários valores; nos outros tipos, "Valores múltiplos" fica oculto. O servidor
 * remove a opção desses tipos ao salvar, então um formulário antigo com ela ligada não fica sem saída.
 */
const MULTIPLE_VALUE_TYPES = ['select', 'file']

/** Junta listas de sobreposições do formulário de edição numa entrada por aba (ver HIDDEN_EDIT_OPTIONS). */
function mergeEditTabs(...lists: any[][]): any[] {
  const tabs = new Map<string, any>()
  for (const tab of lists.flat()) {
    if (!tab?.key) continue
    const current = tabs.get(tab.key)
    if (!current) {
      tabs.set(tab.key, { ...tab, components: [...(tab.components ?? [])] })
    } else {
      current.components.push(...(tab.components ?? []))
      if (tab.ignore) current.ignore = true
    }
  }
  return [...tabs.values()]
}

const FILE_HIDDEN = ['storage', 'url', 'dir', 'fileKey', 'options', 'webcam', 'webcamSize', 'privateDownload', 'uploadOnly', 'fileNameTemplate', 'useMultipartUpload', 'multipart', 'urlRequestOptions']

// marcação de dado sensível: mascarado em relatórios para quem não tem a permissão data.sensitive
const SENSITIVE_FIELD = {
  type: 'checkbox', input: true, key: 'properties.tmsaSensitive', weight: 1, label: 'Campo sensível (mascarar em relatórios para quem não tem permissão)', tooltip: 'CPF, telefone e campos com dados pessoais já são tratados como sensíveis pelo nome/tipo.',
  // M11: campo pesquisável não pode ser sensível; desmarque a busca para marcar este
  logic: [{
    name: 'pesquisavel', trigger: { type: 'javascript', javascript: 'result = ["true","1","sim","yes"].indexOf(String((data.properties || {}).tmsaSearchable || "").toLowerCase()) >= 0' },
    actions: [
      { name: 'bloquear', type: 'property', property: { label: 'Disabled', value: 'disabled', type: 'boolean' }, state: true },
      { name: 'ajuda', type: 'property', property: { label: 'Description', value: 'description', type: 'string' }, text: 'Campos sensíveis não podem ser pesquisáveis. Para marcar este campo como sensível, desmarque “Pesquisável na busca global”.' },
    ],
  }],
}

/**
 * Mesma regra de App\Support\SensitiveData: marcado como sensível, tipo telefone ou uma parte da chave (separada por
 * "_" ou maiúscula) entre cpf, cnpj, rg, telefone, celular, phone, senha e password.
 */
export function isSensitiveComponent(c: { key?: string; type?: string; properties?: Record<string, unknown> }) {
  const flag = String(c.properties?.tmsaSensitive ?? '').toLowerCase()
  const tokens = String(c.key ?? '').split(/_|(?<=[a-z0-9])(?=[A-Z])/).map((t) => t.toLowerCase())
  // CPF e CNPJ seguem só a marca (CPF começa sensível, CNPJ não), como em AppSupportSensitiveData
  if (c.type === 'cpf' || c.type === 'cnpj') return flag === '' ? c.type === 'cpf' : ['true', '1', 'sim', 'yes'].includes(flag)
  return ['true', '1', 'sim', 'yes'].includes(flag) || c.type === 'phoneNumber' || tokens.some((t) => SENSITIVE_TOKENS.includes(t))
}
const SENSITIVE_TOKENS = ['cpf', 'cnpj', 'rg', 'telefone', 'celular', 'phone', 'senha', 'password']
export const SENSITIVE_TRIGGER = [
  'var flag = String((data.properties || {}).tmsaSensitive || "").toLowerCase();',
  'var tokens = String(data.key || "").split(/_|(?<=[a-z0-9])(?=[A-Z])/).map(function (t) { return t.toLowerCase(); });',
  'if (data.type === "cpf" || data.type === "cnpj") { result = flag === "" ? data.type === "cpf" : ["true", "1", "sim", "yes"].indexOf(flag) >= 0; } else {',
  `result = ["true", "1", "sim", "yes"].indexOf(flag) >= 0 || data.type === "phoneNumber" || tokens.some(function (t) { return ${JSON.stringify(SENSITIVE_TOKENS)}.indexOf(t) >= 0; }); }`,
].join(' ')

// M11: o valor do campo acha a solicitação na busca do topo; o editor de formulário roda a lógica com `data` = o campo
const SEARCHABLE_FIELD = {
  type: 'checkbox', input: true, key: 'properties.tmsaSearchable', weight: 2, label: 'Pesquisável na busca global',
  description: 'O valor deste campo passa a achar a solicitação na busca do topo, para quem pode ver a solicitação.',
  logic: [{
    name: 'sensivel',
    // texto fixo (o Form.io avalia a string): a mesma regra de isSensitiveComponent
    trigger: { type: 'javascript', javascript: SENSITIVE_TRIGGER },
    actions: [
      { name: 'bloquear', type: 'property', property: { label: 'Disabled', value: 'disabled', type: 'boolean' }, state: true },
      { name: 'desmarcar', type: 'value', value: 'value = false' },
      { name: 'ajuda', type: 'property', property: { label: 'Description', value: 'description', type: 'string' }, text: 'Este campo é sensível (marcado como sensível ou pelo nome ou tipo, como CPF e telefone) e por isso não pode ser pesquisável.' },
    ],
  }],
}

export const EDITABLE_TYPES = ['textfield', 'textarea', 'number', 'checkbox', 'selectboxes', 'select', 'radio', 'email', 'phoneNumber', 'datetime', 'time', 'currency', 'datagrid', 'panel', 'columns', 'fieldset', 'well', 'content', 'htmlelement', 'axlookup', 'tmsacalculated', 'file', 'cpf', 'cnpj', 'cep', 'person', 'consent']

/** Sobreposições do formulário de edição de um tipo (opção `editForm` do builder). */
export function editFormOverrides(type: string) {
  const tabs: Record<string, string[]> = { ...HIDDEN_EDIT_OPTIONS }
  if (!MULTIPLE_VALUE_TYPES.includes(type)) tabs.data = [...tabs.data, 'multiple']
  if (type === 'datetime') tabs.date = ['panel-disable-function']
  if (type === 'file') tabs.file = FILE_HIDDEN
  if (type === 'tmsacalculated') tabs.data = [...tabs.data, 'calculation']
  return [
    { key: 'logic', ignore: true },
    { key: 'layout', ignore: true },
    ...Object.entries(tabs).map(([key, hidden]) => ({
      key,
      components: [
        ...hidden.map((k) => ({ key: k, ignore: true, ...(type === 'tmsacalculated' && k === 'calculation' ? { label: 'Fórmula' } : {}) })),
        ...(key === 'display' ? generalEditFields(type, FILLMAP_FIELD) : []),
        ...(key === 'api' ? [SENSITIVE_FIELD, SEARCHABLE_FIELD] : []),
        ...(key === 'api' && ['textfield', 'textarea', 'number', 'currency', 'checkbox', 'radio', 'select', 'datetime', 'day', 'time'].includes(type) ? [{
          type: 'checkbox', input: true, key: 'properties.apiExposed', weight: 3,
          label: 'Expor na API e nos webhooks',
          description: 'Somente valores simples. Campos sensíveis ou de etapas com visibilidade restrita ficam ocultos.',
          logic: SEARCHABLE_FIELD.logic.map(rule => ({
            ...rule,
            actions: rule.actions.map(action => action.name === 'ajuda'
              ? { ...action, text: 'Campos sensíveis não podem ser expostos na API nem nos webhooks.' }
              : action),
          })),
        }] : []),
        ...(key === 'conditional' ? [CONDITIONS_FIELD] : []),
      ],
    })),
  ]
}

// ESPELHO de FormPackages::blocks() na API (o agente de IA insere o mesmo bloco, B16): mudou um, mude o outro.
const actionPlanGrid = {
  type: 'datagrid', key: 'acoes', label: 'Plano de ação', input: true, addAnother: 'Adicionar ação', validate: { required: true },
  components: [
    { type: 'textfield', key: 'acao', label: 'Ação', input: true, validate: { required: true } },
    { type: 'textfield', key: 'responsavel', label: 'Responsável', input: true, validate: { required: true } },
    { type: 'datetime', key: 'prazo', label: 'Data-prazo', input: true, enableTime: false, format: 'dd/MM/yyyy', validate: { required: true } },
    { type: 'textfield', key: 'local', label: 'Local', input: true },
    { type: 'textfield', key: 'observacoes', label: 'Observações', input: true },
  ],
}

/**
 * M05: pacotes de componentes que a organização pode ativar. Desativar só tira os componentes da paleta; formulários que já
 * os usam continuam abrindo, validando e sendo editados (o FormioSchemaSanitizer segue aceitando os tipos).
 */
export const FORM_PACKAGES = [
  { key: 'ax2012', title: 'Integração', group: 'pkgAx', components: ['axlookup'] },
  { key: 'action-plan', title: 'Plano de ação', group: 'pkgActionPlan', components: ['actionPlan'] },
] as const
export type FormPackageKey = (typeof FORM_PACKAGES)[number]['key']

/** Informações de paleta de um componente nativo, só com o título trocado (o esquema continua o do Form.io). */
function nativeInfo(type: string, title: string) {
  const info = (Components as any).components?.[type]?.builderInfo
  return info ? { ...info, title } : true
}

/**
 * Opções do Builder: apenas componentes certificados. A paleta tem Básicos, Dados automáticos e um grupo por pacote ativo;
 * sem `packages` entram todos os pacotes (organização que ainda não configurou nada continua como antes).
 */
export function builderOptions(opts: { packages?: readonly string[] } = {}) {
  const active = new Set(opts.packages ?? FORM_PACKAGES.map((p) => p.key))
  const yesNo = { title: 'Sim / Não', key: 'yesNo', icon: 'toggle-on', schema: { type: 'radio', label: 'Pergunta?', key: 'pergunta', input: true, inline: true, values: [{ label: 'Sim', value: 'sim' }, { label: 'Não', value: 'nao' }] } }
  const packageGroups = Object.fromEntries(FORM_PACKAGES.filter((p) => active.has(p.key)).map((p, i) => [p.group, {
    title: p.title,
    weight: 20 + i,
    default: false,
    components: p.key === 'ax2012'
      ? { axlookup: true }
      : { actionPlan: { title: 'Plano de ação (repetidor)', key: 'actionPlan', icon: 'list-check', schema: actionPlanGrid } },
  }]))
  return {
    language: 'pt',
    i18n: PT_BR,
    noDefaultSubmitButton: true,
    noNewEdit: false,
    // paleta e campos pelo teclado: Tab chega aos itens da paleta, e Enter acrescenta o componente ao formulário
    keyboardBuilder: true,
    editors: { ace: { settings: ACE_SETTINGS } },
    builder: {
      premium: false,
      // o grupo "Existing Resource Fields" é de recursos do servidor do Form.io, que o produto não usa
      resource: false,
      basic: {
        title: 'Básicos',
        weight: 0,
        default: true,
        components: {
          password: false, button: false,
          textfield: nativeInfo('textfield', 'Texto'),
          textarea: nativeInfo('textarea', 'Área de texto'),
          number: nativeInfo('number', 'Número'),
          datetime: nativeInfo('datetime', 'Data e hora'),
          select: nativeInfo('select', 'Lista'),
          yesNo,
          file: { title: 'Anexo', key: 'file', icon: 'file-earmark-arrow-up', schema: { type: 'file', label: 'Anexo', key: 'anexo', input: true, storage: 'tmsa', multiple: true, fileMaxSize: '20MB' } },
          datagrid: nativeInfo('datagrid', 'Tabela'),
          dynamicList: { title: 'Lista dinâmica (Repetidor)', key: 'dynamicList', icon: 'list-check', schema: { type: 'datagrid', label: 'Lista dinâmica', key: 'listaDinamica', input: true, addAnother: 'Adicionar linha', components: [ { type: 'textfield', key: 'coluna1', label: 'Coluna 1', input: true }, { type: 'textfield', key: 'coluna2', label: 'Coluna 2', input: true } ] } },
          tmsacalculated: { title: 'Campo calculado', key: 'tmsacalculated', icon: 'calculator', schema: { type: 'tmsacalculated', label: 'Campo calculado', key: 'campoCalculado', input: true, properties: { tmsaCalculated: 'true', tmsaCalculatedFormat: 'number', tmsaCalculatedDecimals: 2 }, calculation: null } },
        },
      },
      auto: {
        title: 'Dados automáticos',
        weight: 10,
        default: false,
        components: {
          autoUser: { title: 'Usuário logado', key: 'autoUser', icon: 'person-badge', schema: { type: 'textfield', label: 'Emissor', key: 'emissor', input: true, disabled: true, description: 'Preenchido automaticamente pelo sistema.', properties: { tmsaAuto: 'user.name' } } },
          autoArea: { title: 'Área do usuário', key: 'autoArea', icon: 'building', schema: { type: 'textfield', label: 'Área', key: 'areaUsuario', input: true, disabled: true, description: 'Preenchido automaticamente pelo sistema.', properties: { tmsaAuto: 'user.area' } } },
          autoDate: { title: 'Data atual', key: 'autoDate', icon: 'calendar-check', schema: { type: 'datetime', label: 'Data', key: 'dataRegistro', input: true, disabled: true, enableTime: false, format: 'dd/MM/yyyy', properties: { tmsaAuto: 'now.date' } } },
          autoSequence: { title: 'Número sequencial anual', key: 'autoSequence', icon: 'hash', schema: { type: 'textfield', label: 'Número', key: 'numeroDocumento', input: true, disabled: true, description: 'Gerado ao concluir (ex.: DOC-000001/26). Ajuste a chave em Propriedades: tmsaAuto = sequence:DOC.', properties: { tmsaAuto: 'sequence:DOC' } } },
        },
      },
      general: {
        title: 'Uso geral <span class="tm-pill brand">novo</span>',
        weight: 15,
        default: false,
        components: generalPalette(),
      },
      ...packageGroups,
      advanced: {
        title: 'Avançados',
        weight: 100,
        components: {
          checkbox: true, selectboxes: true, radio: true,
          currency: true, url: false, tags: false, address: false, day: false,
          time: { title: 'Hora', key: 'time', icon: 'clock', schema: { type: 'time', label: 'Hora', key: 'hora', input: true, inputType: 'time', format: 'HH:mm', dataFormat: 'HH:mm' } },
          survey: false, signature: false,
        },
      },
      layout: { title: 'Layout', weight: 200, components: { panel: true, columns: true, fieldset: true, well: true, htmlelement: true, content: true, table: false, tabs: false } },
      data: false,
    },
    editForm: Object.fromEntries(EDITABLE_TYPES.map((t) => [t, editFormOverrides(t)])),
  }
}

export { Formio }
