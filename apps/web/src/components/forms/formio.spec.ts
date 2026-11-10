import { beforeAll, describe, expect, it, vi } from 'vitest'
import { EDIT_FORM_UNTRANSLATED, FORMIO_MESSAGES_PT } from './formio-pt'

/** Construtor do Form.io em pt-BR: tradução dos formulários de edição, opções ocultas e textos do usuário. */
type FormioModule = typeof import('./formio')
type Formio = typeof import('@formio/js')

let formio: FormioModule
let lib: Formio
const raw: Record<string, any> = {}

const TEXT_KEYS = ['label', 'title', 'tooltip', 'description', 'placeholder', 'legend', 'prefix', 'suffix', 'addAnother', 'content', 'html']
const sources = [{ key: 'tpr', label: 'TPR', system: 'AX', fields: [{ key: 'nome', label: 'Nome' }] }]

/** Textos que já são nossos (em português), acrescentados pelas sobreposições do construtor. */
let own = new Set<string>()

/** Percorre o formulário original e o traduzido lado a lado e lista os textos visíveis que ficaram iguais. */
function untranslated(type: string, before: any, after: any, out: string[]) {
  if (!before || typeof before !== 'object') return
  if (Array.isArray(before)) return before.forEach((b, i) => untranslated(type, b, after?.[i], out))
  if (before.ignore) return
  const same = (a: unknown, b: unknown) => typeof a === 'string' && a.trim() !== '' && a === b && !EDIT_FORM_UNTRANSLATED.has(a.trim()) && !own.has(a)
  for (const k of TEXT_KEYS) if (same(before[k], after?.[k])) out.push(`${type}: ${before[k].trim()}`)
  // moedas: o nome vem do Intl, que repete o original quando não conhece a moeda (ex.: XUA) ou quando o nome é igual (Euro)
  const currency = before.type === 'select' && before.key === 'currency'
  for (const list of ['values', 'data.values']) {
    const b = list === 'values' ? before.values : before.data?.values
    const a = list === 'values' ? after?.values : after?.data?.values
    if (Array.isArray(b) && !currency) b.forEach((o: any, i: number) => same(o?.label, a?.[i]?.label) && out.push(`${type}: ${o.label}`))
  }
  untranslated(type, before.valueComponent, after?.valueComponent, out)
  untranslated(type, before.components, after?.components, out)
  if (Array.isArray(before.columns)) before.columns.forEach((c: any, i: number) => untranslated(type, c?.components, after?.columns?.[i]?.components, out))
}

/** Textos visíveis de um formulário de edição (componentes com ignore ficam de fora). */
function texts(form: any): string[] {
  const out: string[] = []
  const visit = (node: any) => {
    if (!node || typeof node !== 'object') return
    if (Array.isArray(node)) return node.forEach(visit)
    if (node.ignore) return
    for (const k of TEXT_KEYS) if (typeof node[k] === 'string' && node[k].trim()) out.push(node[k].trim())
    for (const o of [...(node.values ?? []), ...(node.data?.values ?? [])]) if (typeof o?.label === 'string') out.push(o.label.trim())
    visit(node.valueComponent)
    visit(node.components)
    if (Array.isArray(node.columns)) node.columns.forEach((c: any) => visit(c?.components))
  }
  visit(form.components)
  return out
}

function keys(form: any): string[] {
  const out: string[] = []
  const visit = (node: any) => {
    if (!node || typeof node !== 'object') return
    if (Array.isArray(node)) return node.forEach(visit)
    if (node.ignore) return
    if (node.key) out.push(node.key)
    visit(node.components)
  }
  visit(form.components)
  return out
}

const editForm = (type: string) => (lib.Components as any).components[type].editForm(structuredClone(formio.editFormOverrides(type)))

beforeAll(async () => {
  // o inputmask (dependência do Form.io) consulta matchMedia ao ser importado
  vi.stubGlobal('matchMedia', (q: string) => ({ matches: false, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn(), addListener: vi.fn(), removeListener: vi.fn() }))
  lib = await import('@formio/js')
  formio = await import('./formio')
  for (const type of formio.EDITABLE_TYPES) if (type !== 'axlookup') raw[type] = editForm(type)
  own = new Set(formio.EDITABLE_TYPES.flatMap((t) => formio.editFormOverrides(t).flatMap((tab: any) => (tab.components ?? []).flatMap((c: any) => [c.label, c.tooltip]))).filter(Boolean))
  formio.setupFormio({ lookupSources: sources } as any)
}, 60_000)

describe('construtor do Form.io em pt-BR', () => {
  it('traduz todos os textos visíveis dos formulários de edição', () => {
    const missing: string[] = []
    for (const type of Object.keys(raw)) untranslated(type, raw[type].components, editForm(type).components, missing)
    expect([...new Set(missing)]).toEqual([])
  })

  it('traduz os nomes das moedas pelo Intl do navegador', () => {
    const select = (function find(node: any): any {
      if (Array.isArray(node)) return node.map(find).find(Boolean)
      if (node?.key === 'currency' && node.type === 'select') return node
      return node?.components ? find(node.components) : null
    })(editForm('currency').components)
    const label = (code: string) => select.data.values.find((v: any) => v.value === code)?.label
    expect(label('BRL')).toBe('Real brasileiro (BRL)')
    expect(label('USD')).toBe('Dólar americano (USD)')
  })

  it('não traduz duas vezes ("Date" → "Data" continua "Data") e mantém os campos da Consulta AX', () => {
    expect(texts(editForm('datetime'))).toContain('Data')
    const ax = keys(editForm('axlookup'))
    expect(ax).toEqual(expect.arrayContaining(['lookupSource', 'fillMap', 'label', 'key']))
  })

  it('mantém ocultos os painéis de JavaScript, de CDN e do servidor do Form.io', () => {
    const forbidden = ['logic', 'layout', 'simple-conditional', 'customConditionalPanel','calculateValuePanel', 'customDefaultValuePanel', 'custom-validation-js', 'json-validation-json',
      'panel-disable-function', 'shortcutButtons', 'conditionalAddButton', 'nextPagePanel', 'editor', 'wysiwyg', 'serverOverride', 'kickbox', 'customOptions',
      'dataSrc', 'data.url', 'data.custom', 'defaultDate', 'widget', 'attrs', 'inputFormat', 'storage', 'url', 'webcam']
    for (const type of formio.EDITABLE_TYPES) {
      const visible = keys(editForm(type))
      expect(visible.filter((k) => forbidden.includes(k)), type).toEqual([])
    }
  })

  it('a aba Condicional traz o painel de condições no lugar da opção Simples e da Avançada', () => {
    const legacy = ['conditional.show', 'conditional.when', 'conditional.eq', 'conditional.json', 'customConditional']
    for (const type of formio.EDITABLE_TYPES) {
      const visible = keys(editForm(type))
      expect(visible, type).toContain('conditional')
      expect(visible.filter((k) => legacy.includes(k)), type).toEqual([])
    }
    const find = (node: any): any => (Array.isArray(node) ? node.map(find).find(Boolean) : node?.type === 'tmsaconditions' ? node : node?.components ? find(node.components) : null)
    expect(find(editForm('textfield').components)).toMatchObject({ type: 'tmsaconditions', key: 'conditional', input: true })
  })

  it('"Valores múltiplos" só aparece na Lista e no Arquivo (o servidor remove a opção dos outros tipos)', () => {
    for (const type of formio.EDITABLE_TYPES) {
      expect(keys(editForm(type)).includes('multiple'), type).toBe(['select', 'file'].includes(type))
    }
  })

  it('usa o Ace local no HTML do Conteúdo e caixa de texto comum na Descrição e na Dica', () => {
    const find = (node: any, key: string): any => {
      if (Array.isArray(node)) return node.map((n) => find(n, key)).find(Boolean)
      if (node?.key === key) return node
      return node?.components ? find(node.components, key) : null
    }
    expect(find(editForm('content').components, 'html').editor).toBe('ace')
    for (const key of ['description', 'tooltip']) {
      const field = find(editForm('textfield').components, key)
      expect(field.type, key).toBe('textarea')
      expect(field.editor, key).toBeUndefined()
      expect(field.as, key).toBeUndefined()
    }
  })

  it('componente recém-arrastado nasce com o rótulo do menu; o padrão da classe (rótulos salvos) não muda', () => {
    const info = (type: string) => (lib.Components as any).components[type].builderInfo
    expect(info('textfield').schema.label).toBe('Texto curto')
    expect(info('datetime').schema.label).toBe('Data / hora')
    expect(info('columns').schema.label).toBe('Colunas')
    expect(info('panel').schema).toMatchObject({ label: 'Painel', title: 'Painel' })
    expect(info('fieldset').schema).toMatchObject({ label: 'Grupo de campos', legend: 'Grupo de campos' })
    expect((lib.Components as any).components.textfield.schema().label).toBe('Text Field')
  })

  it('usa nomes de componentes em pt-BR e o título "Componente: Texto curto" na janela de edição', () => {
    expect((lib.Components as any).components.textfield.builderInfo.title).toBe('Texto curto')
    expect((lib.Components as any).components.datagrid.builderInfo.title).toBe('Repetidor')
    const template = (lib.Templates as any).current.builderEditForm.form
    const t = (s: string) => FORMIO_MESSAGES_PT[s] ?? s
    const html = template({ t, iconClass: () => '', componentInfo: { title: 'Texto curto' }, editForm: '', preview: '<div></div>', showPreview: true, helplinks: '' })
    expect(html).toContain('Componente: Texto curto')
    expect(html).toContain('Ocultar pré-visualização')
    expect(html).not.toContain('hidePreview')
  })

  it('não traduz o que o designer digitou: um rótulo "Data" continua "Data"', async () => {
    const el = document.createElement('div')
    document.body.appendChild(el)
    const form = await (lib.Formio as any).createForm(el, { components: [{ type: 'textfield', key: 'dataOcorrencia', label: 'Data', input: true }] }, { language: 'pt', i18n: formio.PT_BR })
    expect(el.querySelector('label')?.textContent?.trim()).toBe('Data')
    form.destroy()
  })
})
