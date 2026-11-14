import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/http'
import type { CallChild, CallFlowConfig, FieldInfo } from '@/api/types'
import { requiredOpeningKeys, missingRequired } from './calledFlow'
import CallFlowSettings from './CallFlowSettings.vue'
import CallFlowMapping from './CallFlowMapping.vue'
import ChildCard from './ChildCard.vue'
import TimelineList from '@/components/runtime/TimelineList.vue'
import { decisionFieldOf } from '@/components/approval/decisionField'

vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const catalog = [
  { id: '1', key: 'este', name: 'Este fluxo', publishedVersion: { version: 1 } },
  { id: '2', key: 'hom', name: 'Homologação de fornecedor', publishedVersion: { version: 4 } },
  { id: '3', key: 'rascunho', name: 'Só rascunho', publishedVersion: null },
]
const empty: CallFlowConfig = { flowKey: null, version: null, wait: true, inputs: [], outputs: [] }
const f = (key: string, label: string, stages: string[] = ['abrir']): FieldInfo => ({ key, label, type: 'textfield', values: [], stages })

function route(path: string) {
  if (path === '/catalog/processes') return { data: catalog }
  if (path === '/definitions/hom/versions') return { data: [{ version: 4, status: 'published' }, { version: 3, status: 'retired' }, { version: 5, status: 'draft' }] }
  if (path === '/definitions/hom/versions/4') {
    return { openingStageKey: 'abrir', stages: [{ key: 'abrir', form: { formKey: 'abertura' } }], fields: [f('razao', 'Razão social'), f('motivo', 'Motivo da reabertura'), f('resultado', 'Resultado', ['final'])] }
  }
  if (path === '/definitions/hom/versions/4/forms/abertura') {
    return { schema: { components: [{ key: 'razao', input: true }, { key: 'motivo', input: true, validate: { required: true } }, { key: 'auto', input: true, validate: { required: true }, calculateValue: 'x' }] } }
  }
  throw new Error('rota inesperada ' + path)
}

beforeEach(() => {
  vi.clearAllMocks()
  vi.mocked(api).mockImplementation(((path: string) => Promise.resolve(route(path))) as never)
})

// o cache de fluxos é do módulo; recarrega por teste com import dinâmico isolado
describe('N12: chamar fluxo no editor', () => {
  it('lista só fluxos publicados, sem o próprio fluxo, e trocar o fluxo limpa as ligações', async () => {
    const w = mount(CallFlowSettings, { props: { config: { ...empty, flowKey: 'hom', inputs: [{ from: 'a', to: 'razao' }] }, selfKey: 'este', editable: true } })
    await flushPromises()
    expect(w.find('#cf-flow').findAll('option').map((o) => o.text())).toEqual(['Selecione o fluxo...', 'Homologação de fornecedor'])
    await w.find('#cf-flow').setValue('')
    expect(w.emitted('update')!.at(-1)![0]).toEqual({ ...empty, flowKey: null })
  })

  it('versão: "a mais recente" informa a publicada de hoje; fixar oferece só publicadas e aposentadas', async () => {
    const w = mount(CallFlowSettings, { props: { config: { ...empty, flowKey: 'hom' }, selfKey: 'este', editable: true } })
    await flushPromises()
    expect(w.text()).toContain('Hoje a mais recente é a v4.')
    await w.findAll('.o5-seg button')[1].trigger('click')
    expect((w.emitted('update')!.at(-1)![0] as CallFlowConfig).version).toBe(4)

    const w2 = mount(CallFlowSettings, { props: { config: { ...empty, flowKey: 'hom', version: 4 }, selfKey: 'este', editable: true } })
    await flushPromises()
    expect(w2.find('select[aria-label="Versão fixada"]').findAll('option').map((o) => o.text())).toEqual(['v4', 'v3 (aposentada)'])
  })

  it('"só iniciar e seguir" desliga a espera e descarta as saídas', async () => {
    const w = mount(CallFlowSettings, { props: { config: { ...empty, flowKey: 'hom', outputs: [{ from: 'resultado', to: 'x' }] }, selfKey: 'este', editable: true } })
    await flushPromises()
    await w.findAll('input[type="radio"]')[1].setValue(true)
    expect(w.emitted('update')!.at(-1)![0]).toMatchObject({ wait: false, outputs: [] })
  })

  it('a abertura da filha: obrigatório sem origem aparece como erro, e calculado não conta', async () => {
    const w = mount(CallFlowMapping, { props: { config: { ...empty, flowKey: 'hom', inputs: [{ from: 'nome', to: 'razao' }] }, fields: [f('nome', 'Nome do fornecedor')], editable: true } })
    await flushPromises()
    expect(w.text()).toContain('«Motivo da reabertura» é obrigatório no fluxo chamado e ainda não tem origem.')
    expect(w.text()).not.toContain('auto')
    await w.findAll('button').find((b) => b.text().includes('Ligar «Motivo da reabertura»'))!.trigger('click')
    expect((w.emitted('update')!.at(-1)![0] as CallFlowConfig).inputs).toEqual([{ from: 'nome', to: 'razao' }, { from: '', to: 'motivo' }])
  })

  it('ligado o obrigatório, o erro some; sem espera não há seção de saída', async () => {
    const cfg = { ...empty, flowKey: 'hom', inputs: [{ from: 'nome', to: 'razao' }, { from: 'nome', to: 'motivo' }] }
    const w = mount(CallFlowMapping, { props: { config: cfg, fields: [f('nome', 'Nome')], editable: true } })
    await flushPromises()
    expect(w.text()).not.toContain('ainda não tem origem')
    expect(w.text()).toContain('Saída: o que volta quando a filha termina')
    await w.setProps({ config: { ...cfg, wait: false } })
    expect(w.text()).not.toContain('Saída: o que volta')
  })

  it('regras puras: obrigatório ignora calculado e condicional', () => {
    const keys = requiredOpeningKeys({ components: [{ key: 'a', input: true, validate: { required: true } }, { key: 'b', input: true, validate: { required: true }, conditional: { show: true } }, { key: 'c', input: true, validate: { required: true }, disabled: true }] })
    expect([...keys]).toEqual(['a'])
    expect(missingRequired(null, [])).toEqual([])
  })
})

const child = (over: Partial<CallChild> = {}): CallChild => ({
  number: 'HOM-000012/26', flowKey: 'hom', flowName: 'Homologação de fornecedor', version: 4, status: 'running', resultLabel: null, currentStages: ['03 — Análise documental'],
  startedAt: '2026-11-14T11:05:00Z', endedAt: null, canOpen: true, id: 'c1', sentData: [{ key: 'razao', label: 'Razão social', value: 'X' }], ...over,
})

describe('N12: filha e mãe na solicitação', () => {
  it('filha com acesso: link para a solicitação, etapa atual e dados enviados', () => {
    const w = mount(ChildCard, { props: { child: child() }, global: { stubs: { RouterLink: RouterLinkStub } } })
    expect(w.findComponent(RouterLinkStub).props('to')).toEqual({ name: 'instance', params: { id: 'c1' } })
    expect(w.text()).toContain('HOM-000012/26 · Homologação de fornecedor')
    expect(w.text()).toContain('Etapa atual: 03 — Análise documental')
    expect(w.text()).toContain('Dados enviados: Razão social')
  })

  it('sem acesso: só a situação, com cadeado e o texto do servidor, sem link nem dados', () => {
    const w = mount(ChildCard, { props: { child: child({ canOpen: false, id: null, sentData: null }), lockedText: 'Você vê só a situação.' }, global: { stubs: { RouterLink: RouterLinkStub } } })
    expect(w.findComponent(RouterLinkStub).exists()).toBe(false)
    expect(w.find('.pi-lock').exists()).toBe(true)
    expect(w.text()).toContain('Você vê só a situação.')
    expect(w.text()).not.toContain('Dados enviados')
  })

  it('a linha do tempo mostra a filha no evento da mãe e a origem no evento da filha', () => {
    const w = mount(TimelineList, {
      props: {
        events: [
          { at: '2026-11-14T11:05:00Z', type: 'call_flow.started', title: 'Chamou o fluxo «Homologação de fornecedor»', detail: 'Solicitação filha HOM-000012/26', child: child() },
          { at: '2026-11-14T11:05:00Z', type: 'call_flow.parent', title: 'Solicitação aberta por chamada de fluxo', detail: 'IRR-000004/26', parent: { number: 'IRR-000004/26', flowKey: 'irr', flowName: 'Item Reprovado', stageName: '14', canOpen: false, id: null, text: 'Aberta por outro fluxo' } },
        ],
      },
      global: { stubs: { RouterLink: RouterLinkStub } },
    })
    expect(w.text()).toContain('Chamou o fluxo «Homologação de fornecedor»')
    expect(w.text()).toContain('Etapa atual: 03 — Análise documental')
    expect(w.text()).toContain('Origem: IRR-000004/26 · Item Reprovado')
  })
})

describe('N11: campo de decisão lido do formulário', () => {
  const schema = { components: [
    { key: 'obs', type: 'textarea', label: 'Observação', validate: { required: true } },
    { key: 'voto', type: 'radio', label: 'Decisão', validate: { required: true }, values: [{ label: 'Aprovar', value: 'aprovar' }, { label: 'Reprovar', value: 'reprovar' }] },
  ] }
  it('acha o primeiro campo de escolha obrigatório com Aprovar e Reprovar', () => {
    expect(decisionFieldOf(schema)).toEqual({ key: 'voto', label: 'Decisão' })
  })
  it('respeita o campo configurado e devolve null quando não há campo que sirva', () => {
    expect(decisionFieldOf(schema, 'voto')).toEqual({ key: 'voto', label: 'Decisão' })
    expect(decisionFieldOf({ components: [{ key: 'obs', type: 'textarea' }] })).toBeNull()
    expect(decisionFieldOf(undefined)).toBeNull()
  })
})
