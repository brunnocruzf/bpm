/**
 * Condições de visibilidade de um componente do Form.io, sem JavaScript (aba Condicional do construtor).
 * Grava `conditional: { show, conjunction, conditions: [{ component, operator, value }] }`, o formato que o
 * servidor (ConditionalEvaluator, FormioSchemaSanitizer) e o renderer já avaliam. O formato antigo
 * (`when`/`eq`) vira uma condição "é igual a" ao abrir e some ao salvar.
 */

export const MAX_CONDITIONS = 10

export type Conjunction = 'all' | 'any'
export type FieldKind = 'text' | 'number' | 'date' | 'time' | 'choice' | 'checkbox'
export type ConditionValue = string | number | boolean | null

export interface FieldInfo {
  key: string
  label: string
  kind: FieldKind
  values: { label: string; value: string }[]
  /** somente leitura no formulário (`disabled`) */
  readOnly: boolean
  table?: boolean
  columns?: FieldInfo[]
}

export interface ConditionRow {
  component: string
  operator: string
  value: ConditionValue
}

export interface ConditionState {
  show: boolean
  conjunction: Conjunction
  conditions: ConditionRow[]
}

export interface ConditionProblem {
  row: number
  part: 'component' | 'operator' | 'value'
  /** o campo escolhido deixou de existir no formulário (aviso, não erro de preenchimento) */
  gone?: boolean
  message: string
}

export interface SummaryPart {
  text: string
  strong?: boolean
}

export const OPERATOR_LABELS: Record<string, string> = {
  isEqual: 'é igual a',
  isNotEqual: 'é diferente de',
  includes: 'contém',
  notIncludes: 'não contém',
  isEmpty: 'está vazio',
  isNotEmpty: 'não está vazio',
  lessThan: 'é menor que',
  lessThanOrEqual: 'é menor ou igual a',
  greaterThan: 'é maior que',
  greaterThanOrEqual: 'é maior ou igual a',
}

/**
 * Só o que o servidor sabe avaliar: números comparam só com números e datas não têm "maior que". Data/hora
 * grava a data com hora e fuso ("2026-11-10T00:00:00-03:00"), e o servidor e o renderer comparam o texto
 * inteiro: "10/11/2026" nunca é igual. Por isso a data só oferece "está vazio" e "não está vazio"; a hora
 * ("14:30") grava só HH:mm e compara igualdade normalmente.
 */
const OPERATORS_BY_KIND: Record<FieldKind, string[]> = {
  text: ['isEqual', 'isNotEqual', 'includes', 'notIncludes', 'isEmpty', 'isNotEmpty'],
  number: ['isEqual', 'isNotEqual', 'lessThan', 'lessThanOrEqual', 'greaterThan', 'greaterThanOrEqual', 'isEmpty', 'isNotEmpty'],
  date: ['isEmpty', 'isNotEmpty'],
  time: ['isEqual', 'isNotEqual', 'isEmpty', 'isNotEmpty'],
  choice: ['isEqual', 'isNotEqual', 'isEmpty', 'isNotEmpty'],
  checkbox: ['isEqual', 'isNotEqual'],
}

export const UNARY_OPERATORS = ['isEmpty', 'isNotEmpty']

const KIND_BY_TYPE: Record<string, FieldKind> = {
  textfield: 'text', textarea: 'text', email: 'text', phoneNumber: 'text', axlookup: 'text',
  number: 'number', currency: 'number',
  datetime: 'date', time: 'time',
  select: 'choice', radio: 'choice',
  checkbox: 'checkbox',
}

/** O tipo de comparação de um tipo de componente do Form.io; undefined para repetidor, arquivo, seleção múltipla e demais. */
export const kindForType = (type: string): FieldKind | undefined => KIND_BY_TYPE[type]

/** Contêineres só de layout: os campos de dentro continuam no mesmo nível dos dados. */
const LAYOUT_TYPES = ['panel', 'fieldset', 'well', 'columns']

export const operatorsFor = (kind: FieldKind | undefined): { key: string; label: string }[] =>
  (OPERATORS_BY_KIND[kind ?? 'text'] ?? []).map((key) => ({ key, label: OPERATOR_LABELS[key] }))

export const isUnary = (operator: string) => UNARY_OPERATORS.includes(operator)

/**
 * Campos do mesmo nível do componente editado (a raiz do formulário, também dentro de painéis e colunas), na
 * mesma lista de RoutingEditor.vue: sem o próprio componente, repetidores (e o que há dentro deles), arquivos,
 * seleção múltipla de opções, layout e botões.
 */
export function fieldsFromSchema(components: unknown, selfKey: string, opts: { tables?: boolean } = {}): FieldInfo[] {
  const out: FieldInfo[] = []
  const seen = new Set<string>()
  const visit = (list: unknown) => {
    if (!Array.isArray(list)) return
    for (const c of list) {
      if (!c || typeof c !== 'object') continue
      const type = String(c.type ?? '')
      const key = typeof c.key === 'string' ? c.key : ''
      if (opts.tables && type === 'datagrid' && key && key !== selfKey) {
        const columns = fieldsFromSchema(c.components, '')
        out.push({ key, label: String(c.label ?? '').trim() || key, kind: 'text', values: [], readOnly: !!c.disabled, table: true, columns })
        continue
      }
      if (LAYOUT_TYPES.includes(type)) {
        visit(c.components)
        if (Array.isArray(c.columns)) c.columns.forEach((col: any) => visit(col?.components))
        continue
      }
      const kind = KIND_BY_TYPE[type]
      if (!kind || !key || key === selfKey || seen.has(key)) continue
      seen.add(key)
      const options = kind === 'choice' ? (type === 'select' ? c.data?.values : c.values) : []
      out.push({
        key,
        label: String(c.label ?? '').trim() || key,
        kind,
        readOnly: !!c.disabled,
        values: Array.isArray(options) ? options.filter((o: any) => o && o.value !== undefined && o.value !== '').map((o: any) => ({ label: String(o.label ?? o.value), value: String(o.value) })) : [],
      })
    }
  }
  visit(components)
  return out
}

/**
 * Campos de todo o fluxo (`version.fields` da API) na forma que o construtor de condições entende, para a visibilidade
 * da etapa. Só entram os tipos que o servidor sabe comparar: repetidor, arquivo, seleção múltipla e pessoa ficam de fora.
 */
export function fieldsFromFlow(fields: { key: string; label: string; type: string; values?: { value: string; label: string }[] }[]): FieldInfo[] {
  const out: FieldInfo[] = []
  const seen = new Set<string>()
  for (const f of fields ?? []) {
    const kind = kindForType(f.type)
    if (!kind || !f.key || seen.has(f.key)) continue
    seen.add(f.key)
    out.push({
      key: f.key,
      label: (f.label ?? '').trim() || f.key,
      kind,
      readOnly: false,
      values: kind === 'choice' ? (f.values ?? []).filter((o) => o && o.value !== undefined && o.value !== '').map((o) => ({ label: String(o.label ?? o.value), value: String(o.value) })) : [],
    })
  }
  return out
}

const parseShow = (show: unknown): boolean => !(show === false || show === 'false')

/**
 * Lê o `conditional` do componente (formato novo ou antigo) para o estado da tela. Com `keepEmpty` (visibilidade da
 * etapa) uma lista vazia de condições também mantém o "Mostrar/Ocultar" e o conector, em vez de voltar ao padrão.
 */
export function fromConditional(raw: unknown, opts: { keepEmpty?: boolean } = {}): ConditionState {
  const cond = raw && typeof raw === 'object' ? (raw as Record<string, any>) : {}
  if (Array.isArray(cond.conditions) && (cond.conditions.length || (opts.keepEmpty && typeof cond.show === 'boolean'))) {
    return {
      show: parseShow(cond.show),
      conjunction: cond.conjunction === 'any' ? 'any' : 'all',
      conditions: cond.conditions.map((r: any) => ({
        component: String(r?.component ?? ''),
        operator: String(r?.operator ?? ''),
        value: r?.value === undefined ? null : (r.value as ConditionValue),
      })),
    }
  }
  if (typeof cond.when === 'string' && cond.when) {
    return { show: parseShow(cond.show), conjunction: 'all', conditions: [{ component: cond.when, operator: 'isEqual', value: cond.eq ?? '' }] }
  }
  return { show: true, conjunction: 'all', conditions: [] }
}

const isBlank = (v: ConditionValue | undefined) => v === null || v === undefined || (typeof v === 'string' && v.trim() === '')

/** Valor no tipo do campo: número como número, caixa de seleção como booleano, o resto como texto. */
export function coerceValue(kind: FieldKind | undefined, value: ConditionValue | undefined): ConditionValue {
  if (isBlank(value)) return kind === 'checkbox' ? true : null
  if (kind === 'number') {
    const n = typeof value === 'number' ? value : Number(String(value).replace(',', '.'))
    return Number.isFinite(n) ? n : null
  }
  if (kind === 'checkbox') return value === true || value === 'true'
  return String(value)
}

/**
 * O `conditional` gravado no componente. Sem condições volta ao padrão do Form.io (campo sempre visível), a menos que
 * `keepEmpty` (visibilidade da etapa, que guarda o rascunho incompleto com o "Mostrar/Ocultar" escolhido).
 */
export function toConditional(state: ConditionState, fields: FieldInfo[], opts: { keepEmpty?: boolean } = {}): Record<string, unknown> {
  if (!state.conditions.length) return opts.keepEmpty ? { show: state.show, conjunction: state.conjunction, conditions: [] } : { show: null, when: null, eq: '' }
  return {
    show: state.show,
    conjunction: state.conjunction,
    conditions: state.conditions.map((r) => {
      const kind = fields.find((f) => f.key === r.component)?.kind
      return isUnary(r.operator) ? { component: r.component, operator: r.operator } : { component: r.component, operator: r.operator, value: coerceValue(kind, r.value) }
    }),
  }
}

/** Uma linha nova: o primeiro campo da lista e o primeiro operador dele. */
export function newRow(fields: FieldInfo[]): ConditionRow {
  const field = fields[0]
  return { component: field?.key ?? '', operator: operatorsFor(field?.kind)[0]?.key ?? '', value: defaultValue(field) }
}

/** Valor inicial ao trocar de campo: a primeira opção da lista, "Marcado" na caixa de seleção, vazio no resto. */
export function defaultValue(field: FieldInfo | undefined): ConditionValue {
  if (field?.kind === 'checkbox') return true
  if (field?.kind === 'choice') return field.values[0]?.value ?? ''
  return ''
}

/** Trocar o campo redefine operador e valor para os do novo tipo (o operador só se mantém se o tipo também o oferece). */
export function changeField(row: ConditionRow, field: FieldInfo | undefined, previous: FieldInfo | undefined) {
  row.component = field?.key ?? ''
  const allowed = operatorsFor(field?.kind).map((o) => o.key)
  if (!allowed.includes(row.operator) || field?.kind !== previous?.kind) row.operator = allowed[0] ?? ''
  row.value = defaultValue(field)
}

export function validateConditions(state: ConditionState, fields: FieldInfo[]): ConditionProblem[] {
  const out: ConditionProblem[] = []
  state.conditions.forEach((r, i) => {
    const n = i + 1
    const field = fields.find((f) => f.key === r.component)
    if (!r.component) {
      out.push({ row: i, part: 'component', message: `Condição ${n}: escolha o campo que será comparado.` })
      return
    }
    if (!field) {
      out.push({ row: i, part: 'component', gone: true, message: `Condição ${n}: o campo "${r.component}" não existe mais neste formulário. Escolha outro campo.` })
      return
    }
    if (!operatorsFor(field.kind).some((o) => o.key === r.operator)) {
      out.push({ row: i, part: 'operator', message: `Condição ${n}: escolha o operador.` })
      return
    }
    if (isUnary(r.operator)) return
    const value = coerceValue(field.kind, r.value)
    if (isBlank(value) || (field.kind === 'choice' && !field.values.some((v) => v.value === value))) {
      out.push({ row: i, part: 'value', message: `Condição ${n}: digite um valor.` })
    }
  })
  if (state.conditions.length > MAX_CONDITIONS) {
    const extra = state.conditions.length - MAX_CONDITIONS
    out.push({ row: -1, part: 'component', message: `Há ${state.conditions.length} condições; o máximo é ${MAX_CONDITIONS}. Remova ${extra} para salvar.` })
  }
  return out
}

const valueText = (field: FieldInfo, value: ConditionValue): string => {
  if (field.kind === 'checkbox') return value === false || value === 'false' ? 'Desmarcado' : 'Marcado'
  if (field.kind === 'choice') return field.values.find((v) => v.value === String(value))?.label ?? String(value ?? '')
  return String(value ?? '')
}

/** "Mostrar X quando A é igual a B e C é maior que 10." em partes, para o painel destacar os nomes e valores. */
export function summarize(state: ConditionState, fields: FieldInfo[], componentLabel: string): SummaryPart[] {
  const parts: SummaryPart[] = [{ text: state.show ? 'Mostrar ' : 'Ocultar ' }, { text: componentLabel, strong: true }, { text: ' quando ' }]
  state.conditions.forEach((r, i) => {
    const field = fields.find((f) => f.key === r.component)
    if (!field) return
    if (i > 0) parts.push({ text: state.conjunction === 'any' ? ', ou ' : ' e ' })
    parts.push({ text: field.label, strong: true }, { text: ` ${OPERATOR_LABELS[r.operator] ?? r.operator}` })
    if (!isUnary(r.operator)) parts.push({ text: ' ' }, { text: valueText(field, r.value), strong: true })
  })
  parts.push({ text: '.' })
  return parts
}
