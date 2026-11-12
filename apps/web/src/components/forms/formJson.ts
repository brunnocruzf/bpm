/**
 * JSON do formulário (diálogo "JSON do formulário" do editor de fluxos): leitura do texto colado ou
 * importado, exportação e contagem de campos.
 *
 * Quem sanitiza e valida o schema é o servidor (FormioSchemaSanitizer). Aqui só se normaliza o
 * formato e se remove o que executaria código no construtor: o construtor roda com o Evaluator do
 * Form.io ligado, então um arquivo importado não pode entrar nele com scripts.
 */
import type { FormSchema } from '@/api/types'

/** Mesma regra do "N campo(s) salvos" (FormioSchema::dataComponents na API): desce em painéis e colunas, não desce no repetidor. */
const LAYOUT = ['panel', 'fieldset', 'well', 'columns']
const INPUTS = ['textfield', 'textarea', 'number', 'currency', 'checkbox', 'selectboxes', 'select', 'radio', 'email', 'phoneNumber', 'datetime', 'time', 'file', 'datagrid', 'axlookup']

const children = (c: any): unknown[] =>
  c?.type === 'columns' ? (Array.isArray(c.columns) ? c.columns.flatMap((col: any) => (Array.isArray(col?.components) ? col.components : [])) : []) : Array.isArray(c?.components) ? c.components : []

export function countFields(components: unknown): number {
  if (!Array.isArray(components)) return 0
  let n = 0
  for (const c of components as any[]) {
    if (LAYOUT.includes(c?.type)) n += countFields(children(c))
    else if (INPUTS.includes(c?.type)) n++
  }
  return n
}

/**
 * Propriedades que executam JavaScript no construtor ou carregam recursos de fora (CDN, URL livre). Mesmas
 * regras do FormioSchemaSanitizer, que só as aplica quando o schema é salvo de novo: uma versão nova copia
 * o schema publicado como está, então o construtor depende desta limpeza.
 */
const CODE_KEYS = [
  'customConditional', 'calculateValue', 'customDefaultValue', 'logic', 'custom', 'onChange', 'redrawOn', 'refreshOn', 'template',
  'attributes', 'shortcutButtons', 'editor', 'wysiwyg', 'as', 'isUploadEnabled', 'uploadUrl', 'uploadOptions', 'uploadDir',
  'uploadStorage', 'serverOverride', 'kickbox', 'customOptions', 'addons', 'fileNameTemplate', 'errors',
]
const NESTED_CODE_KEYS: [string, string][] = [['validate', 'custom'], ['validate', 'customPrivate'], ['validate', 'json'], ['conditional', 'json'], ['datePicker', 'disableFunction']]
/** O Form.io avalia como JavaScript qualquer data que não seja literal (ex.: "moment().add(1, 'day')"). */
const DATE_KEYS: [string | null, string][] = [[null, 'defaultDate'], ['datePicker', 'minDate'], ['datePicker', 'maxDate']]
const LITERAL_DATE = /^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/
/** O componente Arquivo interpola o tamanho: fica só o literal (ex.: 20MB). */
const FILE_SIZE = /^\d+(?:\.\d+)?\s*(?:B|KB|MB|GB)$/i
const TEXT_KEYS = ['label', 'title', 'legend', 'description', 'tooltip', 'placeholder', 'prefix', 'suffix', 'errorLabel', 'addAnother', 'html', 'content']
/** Só a Lista e o Arquivo aceitam vários valores (o servidor remove a opção dos outros tipos). */
const MULTIPLE_VALUE_TYPES = ['select', 'file']

/**
 * Remove {{ }}, {{{ }}} e {% %}, inclusive escritos como entidade (&#123;): no construtor, o Form.io os
 * compila com lodash, e um caminho "simples" como {{ localStorage.x }} já lê a sessão.
 */
function stripTemplates(text: string): string {
  // o navegador também decodifica referência numérica sem ";" (&#123&#123); o lookahead não pega &#1234
  return text
    .replace(/&#0*123(?![0-9]);?|&#x0*7b(?![0-9a-f]);?|&(?:lbrace|lcub);/gi, '{')
    .replace(/&#0*125(?![0-9]);?|&#x0*7d(?![0-9a-f]);?|&(?:rbrace|rcub);/gi, '}')
    .replace(/&#0*37(?![0-9]);?|&#x0*25(?![0-9a-f]);?|&percnt;/gi, '%')
    .replace(/\{\{[\s\S]*?\}\}\}?|\{%[\s\S]*?%\}/g, '')
    .replace(/\{\{|\{%|%\}/g, '')
}

export interface CleanSchema {
  components: any[]
  /** propriedades removidas por executarem código ou carregarem recursos externos */
  removed: string[]
  /** campos em que "Valores múltiplos" foi desligado */
  multipleOff: number
}

/**
 * Cópia do schema sem o que executa código no construtor e com o texto dos campos sempre como texto
 * (inputFormat "plain"). Devolve também o que foi removido, para avisar quem importou.
 */
export function sanitizeForBuilder(components: unknown[]): CleanSchema {
  const removed = new Set<string>()
  let multipleOff = 0
  const drop = (holder: any, key: string, name = key) => {
    delete holder[key]
    removed.add(name)
  }
  const visit = (node: any): any => {
    if (Array.isArray(node)) return node.map(visit)
    if (!node || typeof node !== 'object') return node
    const c: any = { ...node }
    for (const key of CODE_KEYS) if (key in c) drop(c, key)
    // widget: a Lista usa sempre o Choices.js (o servidor grava "choicesjs"); nos outros tipos o widget sai,
    // e só o que não for o padrão do Form.io ({ type: 'input' }) entra no aviso (o calendário leva opções em JSON)
    if (c.widget !== undefined) {
      const isDefault = c.widget === null || typeof c.widget === 'string' || (c.widget?.type === 'input' && Object.keys(c.widget).length === 1)
      if (!isDefault) removed.add('widget')
      if (c.type === 'select') c.widget = 'choicesjs'
      else delete c.widget
    }
    for (const [parent, key] of NESTED_CODE_KEYS) {
      if (c[parent] && typeof c[parent] === 'object' && key in c[parent]) {
        c[parent] = { ...c[parent] }
        drop(c[parent], key, `${parent}.${key}`)
      }
    }
    for (const [parent, key] of DATE_KEYS) {
      const value = parent ? c[parent]?.[key] : c[key]
      if (typeof value === 'string' && value.trim() && !LITERAL_DATE.test(value.trim())) {
        if (parent) c[parent] = { ...c[parent] }
        drop(parent ? c[parent] : c, key, parent ? `${parent}.${key}` : key)
      }
    }
    for (const key of ['fileMaxSize', 'fileMinSize']) if (typeof c[key] === 'string' && !FILE_SIZE.test(c[key].trim())) drop(c, key)
    // listas só com valores fixos: fonte por URL, JSON ou código é interpolada ou executada no construtor
    if (['select', 'radio', 'selectboxes'].includes(c.type)) {
      if (c.dataSrc !== undefined && c.dataSrc !== 'values') removed.add('dataSrc')
      c.dataSrc = 'values'
      if (c.type === 'select') {
        const values = Array.isArray(c.data?.values) ? c.data.values : []
        if (c.data && Object.keys(c.data).some((k) => k !== 'values')) removed.add('data')
        c.data = { values }
      } else if ('data' in c) {
        drop(c, 'data')
      }
    }
    if (c.multiple && !MULTIPLE_VALUE_TYPES.includes(c.type)) {
      delete c.multiple
      multipleOff++
    }
    if (c.type === 'textfield' || c.type === 'textarea') c.inputFormat = 'plain'
    for (const key of TEXT_KEYS) {
      if (typeof c[key] !== 'string') continue
      const clean = stripTemplates(c[key])
      if (clean !== c[key]) {
        c[key] = clean.trim()
        removed.add('{{ }} e {% %} em textos')
      }
    }
    for (const list of ['values', 'data']) {
      const options = list === 'values' ? c.values : c.data?.values
      if (!Array.isArray(options)) continue
      const clean = options.map((o: any) => (o && typeof o.label === 'string' && stripTemplates(o.label) !== o.label ? { ...o, label: stripTemplates(o.label).trim() } : o))
      if (clean.some((o: any, i: number) => o?.label !== options[i]?.label)) removed.add('{{ }} e {% %} em textos')
      if (list === 'values') c.values = clean
      else c.data = { ...c.data, values: clean }
    }
    if (Array.isArray(c.components)) c.components = visit(c.components)
    if (Array.isArray(c.columns)) c.columns = c.columns.map((col: any) => (col && typeof col === 'object' ? { ...col, components: visit(col.components ?? []) } : col))
    return c
  }
  return { components: visit(Array.isArray(components) ? components : []), removed: [...removed], multipleOff }
}

/**
 * Renderer de execução (avaliação desligada): só garante que o texto digitado nos campos de texto apareça
 * como texto. O padrão do Texto longo é "html", e versões já publicadas não passam de novo pelo servidor.
 */
export function plainTextInputs(components: unknown[]): any[] {
  const visit = (node: any): any => {
    if (Array.isArray(node)) return node.map(visit)
    if (!node || typeof node !== 'object') return node
    const c: any = { ...node }
    if (c.type === 'textfield' || c.type === 'textarea') c.inputFormat = 'plain'
    if (Array.isArray(c.components)) c.components = visit(c.components)
    if (Array.isArray(c.columns)) c.columns = c.columns.map((col: any) => (col && typeof col === 'object' ? { ...col, components: visit(col.components ?? []) } : col))
    return c
  }
  return visit(Array.isArray(components) ? components : [])
}

/**
 * Resposta já enviada (histórico de etapas, detalhe da submissão): nada é preenchido, então o "*" de
 * obrigatório só confunde. Percorre colunas, tabelas e grades, pois `validate` pode estar em qualquer nível.
 */
export function withoutRequired<T>(schema: T): T {
  const visit = (node: any): any => {
    if (Array.isArray(node)) return node.map(visit)
    if (!node || typeof node !== 'object') return node
    const c: any = Object.fromEntries(Object.entries(node).map(([k, v]) => [k, visit(v)]))
    if (c.validate && typeof c.validate === 'object' && c.validate.required) c.validate = { ...c.validate, required: false }
    return c
  }
  return visit(schema)
}

export class FormJsonError extends Error {
  readonly line?: number
  readonly column?: number
  constructor(message: string, line?: number, column?: number) {
    super(message)
    this.line = line
    this.column = column
  }
}

/** Linha e coluna do erro de JSON.parse (Chrome, Edge e Firefox informam linha/coluna ou a posição). */
function syntaxPosition(error: unknown, text: string): { line: number; column: number } | null {
  const message = error instanceof Error ? error.message : ''
  const lc = /line (\d+) column (\d+)/i.exec(message)
  if (lc) return { line: Number(lc[1]), column: Number(lc[2]) }
  const pos = /position (\d+)/i.exec(message)
  const at = pos ? Number(pos[1]) : /end of (JSON|data)/i.test(message) ? text.length : -1
  if (at < 0) return null
  const lines = text.slice(0, at).split('\n')
  return { line: lines.length, column: lines[lines.length - 1].length + 1 }
}

export interface ParsedForm {
  schema: FormSchema
  /** Avisos de normalização (propriedades removidas, assistente convertido, botões descartados). */
  notes: string[]
}

/**
 * Lê o JSON de um formulário. Aceita o formato exportado por aqui ({ display, components }), o JSON de
 * um formulário do Form.io (com title, name, path...) e uma lista de componentes.
 */
export function parseFormJson(text: string): ParsedForm {
  let value: unknown
  try {
    value = JSON.parse(text)
  } catch (e) {
    const at = syntaxPosition(e, text) ?? (text.trim() ? null : { line: 1, column: 1 })
    throw at
      ? new FormJsonError(`JSON inválido na linha ${at.line}, coluna ${at.column}. Corrija para salvar.`, at.line, at.column)
      : new FormJsonError('JSON inválido. Corrija para salvar.')
  }

  const notes: string[] = []
  let components: unknown
  if (Array.isArray(value)) {
    components = value
  } else if (value && typeof value === 'object') {
    const form = value as Record<string, any>
    if (form.forms || form.resources) {
      throw new FormJsonError('Este arquivo é a exportação de um projeto do Form.io. Exporte só um formulário, com a lista "components".')
    }
    if (!('components' in form) && typeof form.type === 'string' && typeof form.key === 'string') {
      throw new FormJsonError('Este JSON é de um componente só. Aqui vai o JSON do formulário inteiro, com a lista "components"; para mudar um componente, use "Editar JSON" no próprio componente.')
    }
    components = form.components
    if (form.display === 'wizard') notes.push('O formulário era um assistente de várias páginas: as páginas viram painéis, um abaixo do outro.')
  }
  if (!Array.isArray(components)) {
    throw new FormJsonError('O JSON precisa ter a lista "components" de um formulário do Form.io.')
  }

  const withoutButtons = components.filter((c: any) => c?.type !== 'button')
  if (withoutButtons.length < components.length) notes.push('Botões removidos: o envio do formulário é feito pelo próprio sistema.')
  const clean = sanitizeForBuilder(withoutButtons)
  if (clean.removed.length) notes.push(`Removido o que executaria código ou carregaria recursos externos: ${clean.removed.join(', ')}.`)
  if (clean.multipleOff) {
    notes.push(`"Valores múltiplos" desligado em ${clean.multipleOff} ${clean.multipleOff === 1 ? 'campo' : 'campos'}: só a Lista e o Arquivo aceitam vários valores. Para várias respostas, use um Repetidor.`)
  }

  return { schema: { display: 'form', components: clean.components }, notes }
}

/** Texto do arquivo exportado: o JSON de formulário do Form.io, com título e nome. */
export function formJsonText(schema: FormSchema, title: string, formKey: string): string {
  return `${JSON.stringify({ title, name: formKey, display: 'form', components: schema.components ?? [] }, null, 2)}\n`
}

/** Nome do arquivo exportado, no padrão do BPMN ({fluxo}-v{n}.bpmn). */
export const formJsonFileName = (formKey: string, version: number) => `${formKey}-v${version}.json`
