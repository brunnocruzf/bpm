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

const rawEditForm = (type: string) => (lib.Components as any).components[type].editForm(structuredClone(formio.editFormOverrides(type)))

/** Os títulos das seções (tm-sec-*) não existem no formulário original: saem daqui para comparar com ele. */
function withoutSections(node: any): any {
  if (Array.isArray(node)) return node.filter((n) => !String(n?.key ?? '').startsWith('tm-sec-')).map(withoutSections)
  if (node && typeof node === 'object') return Object.fromEntries(Object.entries(node).map(([k, v]) => [k, withoutSections(v)]))
  return node
}
const editForm = (type: string) => withoutSections(rawEditForm(type))

beforeAll(async () => {
  // o inputmask (dependência do Form.io) consulta matchMedia ao ser importado
  vi.stubGlobal('matchMedia', (q: string) => ({ matches: false, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn(), addListener: vi.fn(), removeListener: vi.fn() }))
  lib = await import('@formio/js')
  formio = await import('./formio')
  for (const type of formio.EDITABLE_TYPES) if (type !== 'axlookup') raw[type] = editForm(type)
  // textos próprios do produto (já em português): rótulo, dica, descrição, opções de listas e campos de dentro de repetidores
  const ownTexts = (c: any): string[] => [c.label, c.tooltip, c.description, c.addAnother, ...(c.data?.values ?? []).map((v: any) => v.label), ...(c.components ?? []).flatMap(ownTexts)]
  own = new Set(formio.EDITABLE_TYPES.flatMap((t) => formio.editFormOverrides(t).flatMap((tab: any) => (tab.components ?? []).flatMap(ownTexts))).filter(Boolean))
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

  it('não traduz duas vezes ("Date" → "Data" continua "Data") e mantém os campos da Consulta API', () => {
    expect(texts(editForm('datetime'))).toContain('Data')
    const ax = keys(editForm('axlookup'))
    expect(ax).toEqual(expect.arrayContaining(['lookupSource', 'fillMap', 'label', 'key']))
  })

  it('mantém ocultos os painéis de JavaScript, de CDN e do servidor do Form.io', () => {
    const forbidden = ['logic', 'layout', 'simple-conditional', 'customConditionalPanel','calculateValuePanel', 'customDefaultValuePanel', 'custom-validation-js', 'json-validation-json',
      'panel-disable-function', 'addAnotherPosition', 'shortcutButtons', 'conditionalAddButton', 'nextPagePanel', 'editor', 'wysiwyg', 'serverOverride', 'kickbox', 'customOptions',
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

  it('as janelas de edição não levam a nenhum link externo do Form.io', () => {
    for (const type of formio.EDITABLE_TYPES) {
      expect(texts(editForm(type)).filter((t) => /https?:\/\/|href=/i.test(t)), type).toEqual([])
    }
  })

  it('as abas têm títulos de seção, só quando a aba do tipo tem o campo que os ancora, e antes dele', () => {
    const tab = (type: string, key: string) => {
      const find = (n: any): any => (Array.isArray(n) ? n.map(find).find(Boolean) : n?.key === key && Array.isArray(n.components) ? n : n?.components ? find(n.components) : null)
      return find(rawEditForm(type).components).components.filter((c: any) => !c.ignore)
    }
    const titles = (type: string, key: string) => tab(type, key).filter((c: any) => c.key.startsWith('tm-sec-')).map((c: any) => c.content)
    expect(titles('textfield', 'display')).toEqual(['Identificação', 'Como o campo aparece', 'Formato', 'Comportamento'])
    expect(titles('checkbox', 'display')).toEqual(['Identificação', 'Como o campo aparece', 'Comportamento']) // sem prefixo nem máscara
    expect(titles('textfield', 'validation')).toEqual(['Obrigatoriedade', 'Tamanho do texto', 'Formato do texto', 'Mensagem de erro'])
    expect(titles('number', 'validation')).toEqual(['Obrigatoriedade', 'Valores', 'Mensagem de erro'])
    expect(titles('textfield', 'api')).toEqual(['Identificação', 'Dados sensíveis', 'Busca global', 'Propriedades'])
    // cada título vem logo antes do primeiro campo âncora
    const display = tab('textfield', 'display').map((c: any) => c.key)
    expect(display.indexOf('tm-sec-display-0')).toBe(display.indexOf('label') - 1)
    expect(display.indexOf('tm-sec-display-1')).toBe(display.indexOf('labelPosition') - 1)
  })

  it('a paleta: Básicos (aberto), Dados automáticos e um grupo por pacote, sem o grupo de recursos do Form.io e sem título em inglês', () => {
    const b = formio.builderOptions().builder as any
    expect(b.basic).toMatchObject({ title: 'Básicos', default: true })
    expect(Object.keys(b.basic.components).filter((k) => b.basic.components[k])).toEqual(['textfield', 'textarea', 'number', 'datagrid', 'datetime', 'checkbox', 'selectboxes', 'select', 'yesNo', 'file'])
    expect(b.basic.components.textfield.title).toBe('Texto')
    expect(b.basic.components.textarea.title).toBe('Área de texto')
    expect(b.basic.components.number.title).toBe('Número')
    expect(b.basic.components.datagrid.title).toBe('Tabela')
    expect(b.basic.components.datetime.title).toBe('Data e hora')
    expect(b.basic.components.checkbox.title).toBe('Caixa de seleção')
    expect(b.basic.components.selectboxes.title).toBe('Múltipla escolha')
    expect(b.basic.components.select.title).toBe('Lista')
    expect(b.basic.components.yesNo.title).toBe('Sim / Não')
    expect(b.basic.components.file.title).toBe('Anexo')
    expect(Object.keys(b.auto.components)).toEqual(['autoUser', 'autoArea', 'autoDate', 'autoSequence'])
    expect(b.pkgAx.title).toBe('Integração')
    expect(Object.keys(b.pkgAx.components)).toEqual(['axlookup'])
    expect(Object.keys(b.pkgActionPlan.components)).toEqual(['actionPlan'])
    expect(b.tmsa).toBeUndefined()
    expect(b.resource).toBe(false)
    expect(b.premium).toBe(false)
    expect(JSON.stringify(b)).not.toMatch(/TMSA|Existing Resource/)
    expect(['basic', 'auto', 'advanced', 'layout'].map((g) => b[g].title)).toEqual(['Básicos', 'Dados automáticos', 'Avançados', 'Layout'])
  })

  it('M05: organização sem pacotes ativos não vê nenhum componente do AX nem o plano de ação', () => {
    const none = formio.builderOptions({ packages: [] }).builder as any
    expect(none.pkgAx).toBeUndefined()
    expect(none.pkgActionPlan).toBeUndefined()
    expect(JSON.stringify(none)).not.toMatch(/axlookup|actionPlan/)

    const onlyAx = formio.builderOptions({ packages: ['ax2012'] }).builder as any
    expect(onlyAx.pkgAx).toBeDefined()
    expect(onlyAx.pkgActionPlan).toBeUndefined()
  })

  it('o repetidor, a barra de ações do campo e a janela são modelos nossos, em português', () => {
    const current = (lib.Templates as any).current
    expect(current.datagrid.form({ component: {}, columns: [], rows: [], datagridKey: 'k', hasHeader: false, t: (x: string) => x, iconClass: () => '', hasAddButton: true, tabIndex: 0 })).toContain('tm-grid')
    const bar = current.builderComponent.form({ html: '<p>x</p>', editComponent: true, design: false })
    for (const label of ['Mover campo', 'Editar campo', 'Editar JSON do componente', 'Duplicar campo', 'Remover campo']) expect(bar).toContain('aria-label="' + label + '"')
    expect(bar).not.toMatch(/Edit button|Copy button|Remove button/)
    // barra de ferramentas: só o primeiro botão entra na ordem do Tab (as setas percorrem os outros), com a dica do JSON
    expect(bar.match(/tabindex="0"/g)).toHaveLength(1)
    expect(bar).toContain('title="JSON do componente"')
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

  it('expõe os componentes de uso geral na paleta com máscaras e metadados', () => {
    const general = (formio.builderOptions().builder as any).general
    expect(general.title).toContain('Uso geral')
    expect(general.title).toContain('<span class="tm-pill brand">novo</span>')
    expect(Object.keys(general.components)).toEqual(['generalNumber', 'generalCpf', 'generalCnpj', 'email', 'phoneNumber', 'generalCep', 'generalPerson', 'generalConsent', 'generalTotals'])
    expect(general.components.generalCpf.schema).toMatchObject({ type: 'cpf', inputMask: '999.999.999-99', properties: { tmsaSensitive: 'true' } })
    expect(general.components.generalCnpj.schema).toMatchObject({ type: 'cnpj', inputMask: '99.999.999/9999-99' })
    expect(general.components.generalCnpj.schema.properties).toBeUndefined()
    expect(general.components.generalCep.schema).toMatchObject({ type: 'cep', inputMask: '99999-999', lookupSource: '' })
    expect(general.components.generalNumber.schema).toMatchObject({ type: 'number', decimalLimit: 2 })
    // o servidor só conhece o tipo datagrid; os totais vão em `totals`
    expect(general.components.generalTotals.schema).toMatchObject({ type: 'datagrid', totals: [{ column: 'valor', label: 'Total' }] })
  })

  it('usa nomes de componentes em pt-BR e o título "Componente: Texto curto" na janela de edição', () => {
    expect((lib.Components as any).components.textfield.builderInfo.title).toBe('Texto curto')
    expect((lib.Components as any).components.datagrid.builderInfo.title).toBe('Repetidor')
    const template = (lib.Templates as any).current.builderEditForm.form
    const t = (s: string) => FORMIO_MESSAGES_PT[s] ?? s
    const html = template({ t, iconClass: () => '', componentInfo: { title: 'Texto curto' }, editForm: '', preview: '<div></div>', showPreview: true, helplinks: '' })
    expect(html).toContain('Componente: Texto curto')
    expect(html).toContain('Pré-visualização')
    expect(html).toContain('Ocultar')
    expect(html).not.toContain('hidePreview')
    expect(html).not.toMatch(/href=|Ajuda/)
    for (const label of ['Remover campo', 'Cancelar', 'Salvar']) expect(html).toContain(label)
  })

  it('não traduz o que o designer digitou: um rótulo "Data" continua "Data"', async () => {
    const el = document.createElement('div')
    document.body.appendChild(el)
    const form = await (lib.Formio as any).createForm(el, { components: [{ type: 'textfield', key: 'dataOcorrencia', label: 'Data', input: true }] }, { language: 'pt', i18n: formio.PT_BR })
    expect(el.querySelector('label')?.textContent?.trim()).toBe('Data')
    form.destroy()
  })

  it('setupFormio atualiza fontes de Consulta AX e CEP (api: e map:) em chamadas subsequentes', () => {
    formio.setupFormio({
      lookupSources: [
        { key: 'tpr', label: 'TPR', system: 'AX', fields: [{ key: 'nome', label: 'Nome' }] },
        { key: 'api:ViaCep', label: 'ViaCEP legado', system: 'CEP', fields: [{ key: 'rua', label: 'Rua' }] },
        { key: 'map:consultaCep', label: 'CEP mapeado', system: 'CEP', fields: [{ key: 'rua', label: 'Rua' }] },
      ],
      groups: [],
    } as any)

    const findSelect = (node: any, key: string): any => {
      if (Array.isArray(node)) return node.map((n) => findSelect(n, key)).find(Boolean)
      if (node?.key === key && node.type === 'select') return node
      return node?.components ? findSelect(node.components, key) : null
    }
    const axSelect = findSelect(editForm('axlookup').components, 'lookupSource')
    expect(axSelect.data.values.map((v: any) => v.value)).toEqual(['tpr', 'api:ViaCep', 'map:consultaCep'])

    const cepSelect = findSelect(editForm('cep').components, 'lookupSource')
    expect(cepSelect.data.values.map((v: any) => v.value)).toEqual(['api:ViaCep', 'map:consultaCep'])

    // restaura metadados iniciais para outros testes
    formio.setupFormio({ lookupSources: sources, groups: [] } as any)
  })
})

describe('destino da Consulta API', () => {
  it('preenche o campo da mesma linha do repetidor', () => {
    const first = { setValue: vi.fn() }
    const second = { setValue: vi.fn() }
    const self = { parent: { type: 'datagrid', rows: [{ nome: first }, { nome: second }] }, rowIndex: 1, root: { getComponent: vi.fn() } }

    expect(formio.lookupTarget(self, 'nome')).toBe(second)
    expect(self.root.getComponent).not.toHaveBeenCalled()
  })

  it('mantÃ©m o destino do formulÃ¡rio fora da grade', () => {
    const target = { setValue: vi.fn() }
    const root = { getComponent: vi.fn(() => target) }

    expect(formio.lookupTarget({ root }, 'nome')).toBe(target)
    expect(root.getComponent).toHaveBeenCalledWith('nome')
  })
})

describe('busca global: campo pesquisável x sensível (M11)', () => {
  const cases: [Record<string, any>, boolean][] = [
    [{ key: 'codigoItem', type: 'textfield' }, false],
    [{ key: 'cargo', type: 'textfield' }, false],
    [{ key: 'urgencia', type: 'textfield' }, false],
    [{ key: 'cpfColaborador', type: 'textfield' }, true],
    [{ key: 'numero_rg', type: 'textfield' }, true],
    [{ key: 'contatoCelular', type: 'textfield' }, true],
    [{ key: 'contato', type: 'phoneNumber' }, true],
    [{ key: 'observacao', type: 'textarea', properties: { tmsaSensitive: true } }, true],
    [{ key: 'observacao', type: 'textarea', properties: { tmsaSensitive: 'false' } }, false],
  ]

  it('segue a regra do servidor (partes da chave, tipo telefone ou marcação)', () => {
    for (const [c, sensitive] of cases) expect(formio.isSensitiveComponent(c), c.key).toBe(sensitive)
  })

  it('o gatilho que o Form.io avalia dá o mesmo resultado da função', () => {
    // eslint-disable-next-line no-new-func
    const trigger = new Function('data', `var result; ${formio.SENSITIVE_TRIGGER}; return result`)
    for (const [c, sensitive] of cases) expect(trigger(c), c.key).toBe(sensitive)
  })

  it('a aba API tem "Pesquisável na busca global", bloqueado e desmarcado quando o campo é sensível', () => {
    const api = formio.editFormOverrides('textfield').find((t: any) => t.key === 'api') as any
    const searchable = api.components.find((c: any) => c.key === 'properties.tmsaSearchable')
    const exposed = api.components.find((c: any) => c.key === 'properties.apiExposed')
    expect(exposed.logic[0].trigger.javascript).toBe(formio.SENSITIVE_TRIGGER)
    expect(exposed.logic[0].actions.map((a: any) => a.name)).toEqual(['bloquear', 'desmarcar', 'ajuda'])
    expect(JSON.stringify(formio.editFormOverrides('file'))).not.toContain('properties.apiExposed')
    const sensitive = api.components.find((c: any) => c.key === 'properties.tmsaSensitive')
    expect(searchable.label).toBe('Pesquisável na busca global')
    expect(searchable.logic[0].trigger.javascript).toBe(formio.SENSITIVE_TRIGGER)
    expect(searchable.logic[0].actions.map((a: any) => a.name)).toEqual(['bloquear', 'desmarcar', 'ajuda'])
    expect(sensitive.logic[0].actions[0].property.value).toBe('disabled')
  })
})
