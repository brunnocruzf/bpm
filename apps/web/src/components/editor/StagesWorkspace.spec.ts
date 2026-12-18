import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import type { FieldInfo, Stage, Version } from '@/api/types'

let StagesWorkspace: typeof import('./StagesWorkspace.vue').default

vi.mock('@/stores/session', () => ({
  useSession: () => ({
    me: { id: 'designer' },
    meta: { serviceOperations: [{ key: 'ax:transfer', label: 'Transferência', inputs: ['ordemCompra'], outputs: [], active: true }] },
    groupName: () => 'Compras',
  }),
}))

vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }) }))

beforeAll(async () => {
  vi.stubGlobal('matchMedia', (media: string) => ({ matches: false, media, addEventListener: vi.fn(), removeEventListener: vi.fn(), addListener: vi.fn(), removeListener: vi.fn() }))
  StagesWorkspace = (await import('./StagesWorkspace.vue')).default
})
afterAll(() => vi.unstubAllGlobals())

const task = (key: string, name: string, position: number): Stage => ({
  id: key,
  key,
  elementId: key,
  name,
  type: 'user_task',
  lane: 'COMPRAS',
  position,
  description: null,
  config: {},
  form: null,
  incomingCount: 1,
  outgoing: [],
})

const sourceFields: FieldInfo[] = [
  { key: 'observacaoInicial', label: 'Observação inicial', type: 'textfield', values: [], stages: ['inicio_form'] },
  { key: 'ordemCompra', label: 'Nº da ordem de compra', type: 'textfield', values: [], stages: ['solicitar_adiantamento'] },
  { key: 'valorAdiantamento', label: 'Valor do adiantamento', type: 'number', values: [], stages: ['solicitar_adiantamento'] },
  { key: 'observacaoGestor', label: 'Observação do gestor', type: 'textfield', values: [], stages: ['aprovar_gestor'] },
  { key: 'parecerFinanceiro', label: 'Parecer financeiro', type: 'textfield', values: [], stages: ['aprovar_financeiro'] },
]

function render() {
  const stages = [
    { ...task('inicio_form', 'Informar solicitação', 1) },
    { ...task('solicitar_adiantamento', 'Solicitar adiantamento', 2) },
    { ...task('aprovar_gestor', 'Aprovar adiantamento — Gestor imediato', 3) },
    {
      ...task('integrar', 'Integração', 4),
      type: 'service_task' as const,
      config: { operation: 'ax:transfer', inputMap: {} },
    },
    { ...task('aprovar_financeiro', 'Aprovar adiantamento', 5) },
  ]
  const version = {
    id: 'v1',
    version: 1,
    stages,
    fields: sourceFields,
    virtualFields: [],
    userFields: [],
    openingStageKey: 'inicio_form',
    catalog: { key: 'adiantamento', name: 'Adiantamento', category: 'Compras', description: null, instancePrefix: 'ADI' },
  } as unknown as Version

  return mount(StagesWorkspace, {
    props: {
      mode: 'stages',
      version,
      stage: stages[3]!,
      selectedKey: 'integrar',
      problems: [],
      editable: true,
      base: '/api/v1/definitions/adiantamento/versions/1',
      schemas: {},
      pending: {},
      builderRev: 0,
      preview: false,
    },
    global: {
      stubs: {
        StageList: true,
        StageSettings: true,
        FormBuilderPanel: true,
        FormRenderer: true,
        DecisionTableViewer: true,
        ApprovalResultInfo: true,
        CallFlowMapping: true,
      },
    },
  })
}

describe('Mapeamento da etapa de integração', () => {
  it('limita os campos de origem aos formulários das etapas humanas anteriores', () => {
    const wrapper = render()

    expect(wrapper.find('.integration-map-panel').text()).toContain('Solicitar adiantamento')
    expect(wrapper.find('.integration-map-panel').text()).toContain('Aprovar adiantamento — Gestor imediato')
    expect(wrapper.findAll('.integration-source').map((field) => field.text())).toEqual([
      expect.stringContaining('Observação inicial'),
      expect.stringContaining('Nº da ordem de compra'),
      expect.stringContaining('Valor do adiantamento'),
      expect.stringContaining('Observação do gestor'),
    ])

    const select = wrapper.find('select[aria-label="Campo dos formulários anteriores para ordemCompra"]')
    expect(select.findAll('optgroup').map((group) => group.attributes('label'))).toEqual([
      'Informar solicitação',
      'Solicitar adiantamento',
      'Aprovar adiantamento — Gestor imediato',
    ])
    expect(select.findAll('option').map((option) => option.text())).toEqual([
      'Sem campo mapeado',
      'Observação inicial (observacaoInicial)',
      'Nº da ordem de compra (ordemCompra)',
      'Valor do adiantamento (valorAdiantamento)',
      'Observação do gestor (observacaoGestor)',
    ])
    expect(wrapper.text()).not.toContain('Parecer financeiro')
  })

  it('permite mapear pela seleção manual e envia o alias para a chave do formulário', async () => {
    const wrapper = render()
    const target = wrapper.find('select[aria-label="Campo dos formulários anteriores para ordemCompra"]')

    await target.setValue('valorAdiantamento')

    const update = wrapper.emitted('update')?.at(-1)?.[0] as { config: Record<string, unknown> }
    expect(update.config).toMatchObject({
      operation: 'ax:transfer',
      inputMap: { ordemCompra: 'valorAdiantamento' },
    })
  })

  it('permite recolher e expandir cada formulário sem ocultar os parâmetros da API', async () => {
    const wrapper = render()
    const group = wrapper.find('.integration-group-title')

    await group.trigger('click')
    expect(group.attributes('aria-expanded')).toBe('false')
    expect(wrapper.findAll('.integration-source').map((field) => field.text())).not.toContainEqual(expect.stringContaining('Observação inicial'))
    expect(wrapper.find('.integration-targets h3').text()).toContain('Parâmetros da API')
    expect(wrapper.find('.integration-targets .integration-col-body').exists()).toBe(true)

    await group.trigger('click')
    expect(group.attributes('aria-expanded')).toBe('true')
    expect(wrapper.findAll('.integration-source').map((field) => field.text())).toContainEqual(expect.stringContaining('Observação inicial'))
  })

  it('recolhe e expande todos os formulários sem esconder os parâmetros da API', async () => {
    const wrapper = render()

    await wrapper.findAll('button').find((button) => button.text() === 'Recolher todos')!.trigger('click')

    expect(wrapper.findAll('.integration-source')).toHaveLength(0)
    expect(wrapper.find('.integration-targets .integration-col-body').text()).toContain('ordemCompra')
    expect(wrapper.find('.integration-map-hint').text()).toContain('Arraste um campo para um parâmetro')

    await wrapper.findAll('button').find((button) => button.text() === 'Expandir todos')!.trigger('click')

    expect(wrapper.findAll('.integration-source').length).toBeGreaterThan(0)
  })

  it('posiciona a busca em linha dedicada abaixo do cabeçalho e filtra todos os formulários', async () => {
    const wrapper = render()

    expect(wrapper.find('.integration-sources .integration-col-head .integration-search-input').exists()).toBe(false)
    const search = wrapper.find('.integration-sources .integration-search-bar .integration-search-input')
    expect(search.exists()).toBe(true)

    await wrapper.findAll('button').find((button) => button.text() === 'Recolher todos')!.trigger('click')
    await search.setValue('ordem')

    expect(wrapper.findAll('.integration-group-title')).toHaveLength(1)
    expect(wrapper.find('.integration-group-title').text()).toContain('Solicitar adiantamento')
    expect(wrapper.findAll('.integration-source').map((field) => field.text())).toEqual([
      expect.stringContaining('Nº da ordem de compra'),
    ])
  })
})
