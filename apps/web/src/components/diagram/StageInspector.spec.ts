import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import type { Stage, FieldInfo } from '@/api/types'
import type { StageDetails } from './interactions'

// o módulo do diagrama puxa bpmn-js (quebra fora do canvas); o inspector só usa a flag de teclado
vi.mock('./useDiagramView', () => ({ lastInputWasKeyboard: () => false }))

// inputmask (carregado pelo FormBuilderPanel) chama window.matchMedia
vi.stubGlobal('matchMedia', (media: string) => ({ matches: false, media, addEventListener: vi.fn(), removeEventListener: vi.fn() }))

let StageInspector: typeof import('./StageInspector.vue').default

beforeAll(async () => {
  StageInspector = (await import('./StageInspector.vue')).default
})

afterAll(() => {
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

const details: StageDetails = {
  key: 's1', elementId: 's1', title: 'Análise do comprador', type: 'user_task', laneName: 'Compras', number: 2,
  who: [{ label: 'Quem executa', value: 'Gestor de quem abriu' }], extra: null, origins: [], afterTitle: 'Depois', after: [], canOpenForm: true,
}

const stage: Stage = {
  id: 's1', key: 's1', elementId: 's1', name: 'Análise do comprador', type: 'user_task',
  lane: 'COMPRAS', position: 2, description: null, config: {},
  form: { id: 'f_analisar', formKey: 'f_analisar', title: 'Análise documental', status: 'draft', fieldCount: 4 },
  incomingCount: 1, outgoing: [],
}

const stages: Stage[] = [stage]
const fields: FieldInfo[] = []

function render(propsOverride: Record<string, unknown> = {}, attachTo?: HTMLElement) {
  return mount(StageInspector, {
    ...(attachTo ? { attachTo } : {}),
    props: {
      details,
      editable: true,
      stage,
      stages,
      fields,
      ...propsOverride,
    },
    global: {
      stubs: {
        StageSettings: true,
        FormBuilderPanel: true,
        DiagramGlyph: { template: '<span class="diagram-glyph" />' },
      },
    },
  })
}

/** vai a uma aba pelo índice da barra (0 Resumo, 1 Configuração, 2 Formulário) */
async function goTab(w: ReturnType<typeof render>, i: number) {
  await w.findAll('.px-tabbar .tm-tab')[i].trigger('click')
}

/** F05 (board 04a): "Perguntar ao agente sobre isto" reutiliza a seleção que o editor já tem. */
describe('StageInspector: perguntar ao agente sobre a etapa (F05)', () => {
  it('com o agente disponível mostra o botão e emite askAgent', async () => {
    const w = render({ ask: { visible: true, disabled: false, tip: '' } })
    const button = w.findAll('button').find((b) => b.text().includes('Perguntar ao agente sobre isto'))!
    expect(button.attributes('aria-disabled')).toBeUndefined()
    await button.trigger('click')
    expect(w.emitted('askAgent')).toHaveLength(1)
  })

  it('indisponível: aria-disabled com o motivo para leitor de tela, e o clique não emite', async () => {
    const w = render({ ask: { visible: true, disabled: true, tip: 'Você usou os 30 pedidos de hoje. Volte amanhã.' } })
    const button = w.findAll('button').find((b) => b.text().includes('Perguntar ao agente sobre isto'))!
    expect(button.attributes('aria-disabled')).toBe('true')
    expect(w.find('#dg-ins-ask-tip').text()).toBe('Você usou os 30 pedidos de hoje. Volte amanhã.')
    expect(button.classes()).toContain('is-disabled')
    await button.trigger('click')
    expect(w.emitted('askAgent')).toBeUndefined()
  })

  it('na demonstração ou sem permissão (ask ausente) o botão não aparece', () => {
    const w = render()
    expect(w.findAll('button').some((b) => b.text().includes('Perguntar ao agente'))).toBe(false)
    // protótipo B1: o rodapé da Resumo leva às abas do painel
    expect(w.find('.ins-foot').findAll('button').map((b) => b.text()).filter(Boolean)).toEqual(['Configurar etapa', 'Montar formulário'])
  })
})

describe('StageInspector: abas da opção B', () => {
  it('usa botões de tab com roving tabindex, aria-controls e navegação por teclado', async () => {
    const host = document.createElement('div')
    document.body.appendChild(host)
    const w = render({}, host)
    const tabs = w.findAll('.px-tabbar [role="tab"]')
    expect(tabs.map((tab) => tab.attributes('aria-controls'))).toEqual(['dg-panel-resumo', 'dg-panel-configuracao', 'dg-panel-formulario'])
    expect(tabs.map((tab) => tab.attributes('tabindex'))).toEqual(['0', '-1', '-1'])
    for (const tab of tabs) {
      const controls = tab.attributes('aria-controls')
      expect(w.find(`#${controls}`).exists()).toBe(true)
    }

    ;(tabs[0].element as HTMLElement).focus()
    await tabs[0].trigger('keydown', { key: 'ArrowRight' })
    expect(w.find('.px-tabbar [role="tab"][aria-selected="true"]').text()).toBe('Configuração')
    expect(document.activeElement?.getAttribute('aria-controls')).toBe('dg-panel-configuracao')

    await w.find('.px-tabbar [role="tab"][aria-selected="true"]').trigger('keydown', { key: 'End' })
    expect(w.find('.px-tabbar [role="tab"][aria-selected="true"]').text()).toContain('Formulário')
    w.unmount()
    host.remove()
  })

  it('mostra as três abas: Resumo, Configuração, Formulário', () => {
    const w = render()
    expect(w.findAll('.px-tabbar .tm-tab').map((t) => t.text())).toEqual(['Resumo', 'Configuração', 'Formulário4'])
  })

  it('aba Resumo está ativa por padrão', () => {
    const w = render()
    expect(w.find('.px-tabbar .tm-tab.active').text()).toBe('Resumo')
    expect(w.find('.ins-kv').exists()).toBe(true)
    expect(w.find('.dg-inspector.dg-stage-drawer').exists()).toBe(true)
  })

  it('clicar em Configuração ativa a aba e aplica classe px-wide', async () => {
    const w = render()
    await goTab(w, 1)
    expect(w.find('.px-tabbar .tm-tab.active').text()).toBe('Configuração')
    expect(w.find('.dg-inspector').classes()).toContain('px-wide')
  })

  it('clicar em Formulário ativa a aba e aplica classe px-xwide', async () => {
    const w = render()
    await goTab(w, 2)
    expect(w.find('.px-tabbar .tm-tab.active').text()).toBe('Formulário4')
    expect(w.find('.dg-inspector').classes()).toContain('px-xwide')
  })

  it('troca de etapa mantém a aba ativa no drawer', async () => {
    const w = render()
    await goTab(w, 1)
    await w.setProps({ details: { ...details, key: 's2', elementId: 's2', title: 'Outra etapa' } })
    expect(w.find('.px-tabbar .tm-tab.active').text()).toBe('Configuração')
  })

  it('editar uma etapa diferente envia a chave dessa etapa, não da primeira', async () => {
    const w = render({
      details: { ...details, key: 's2', elementId: 's2', title: 'Avaliar urgência', number: 4 },
      stage: { ...stage, key: 's2', elementId: 's2', name: 'Avaliar urgência' },
    })
    await goTab(w, 1)
    w.findComponent({ name: 'StageSettings' }).vm.$emit('update', { name: 'Nome correto' })
    expect(w.emitted('update')).toEqual([['s2', { name: 'Nome correto' }]])
  })

  it('abrir Formulário pede o formulário da etapa clicada', async () => {
    const w = render({
      details: { ...details, key: 's2', elementId: 's2', title: 'Avaliar urgência', number: 4 },
      stage: { ...stage, key: 's2', elementId: 's2', name: 'Avaliar urgência', form: { id: 'f2', formKey: 'f2', title: 'Avaliação', status: 'draft', fieldCount: 8 } },
      formKey: 'f2',
    })
    await goTab(w, 2)
    expect(w.emitted('loadForm')).toEqual([['f2']])
  })
})

describe('StageInspector: cabeça, largura e faixas (protótipos B1-B3, bx-ed1/bx-ro1)', () => {
  it('na aba Resumo a cabeça só tem o fechar e o botão largo do agente fica abaixo do título', () => {
    const w = render({ ask: { visible: true, disabled: false, tip: '' } })
    expect(w.findAll('.px-head-tools button')).toHaveLength(1)
    expect(w.find('.px-head-tools button').attributes('aria-label')).toBe('Fechar detalhes')
    expect(w.find('.ins-ask').exists()).toBe(true)
  })

  it('nas abas largas o agente vira ícone da cabeça e entra o botão de ampliar o painel', async () => {
    const w = render({ ask: { visible: true, disabled: false, tip: '' } })
    await goTab(w, 1)
    const labels = w.findAll('.px-head-tools button').map((b) => b.attributes('aria-label'))
    expect(labels).toEqual(['Perguntar ao agente sobre isto', 'Ampliar o painel', 'Fechar detalhes'])
    expect(w.find('.ins-ask').exists()).toBe(false)
  })

  it('Ampliar troca px-wide por px-xwide, o botão vira Reduzir; ao trocar de aba volta ao padrão', async () => {
    const w = render()
    await goTab(w, 1)
    await w.find('.px-head-tools button[aria-label="Ampliar o painel"]').trigger('click')
    expect(w.find('.dg-inspector').classes()).toContain('px-xwide')
    await w.find('.px-head-tools button[aria-label="Reduzir o painel"]').trigger('click')
    expect(w.find('.dg-inspector').classes()).toContain('px-wide')
    // ao sair e voltar à aba, a largura volta ao padrão da aba
    await goTab(w, 0)
    await goTab(w, 1)
    expect(w.find('.dg-inspector').classes()).toContain('px-wide')
  })

  it('não mostra faixa de banner laranja nas abas de edição', async () => {
    const w = render()
    expect(w.find('.px-strip').exists()).toBe(false)
    await goTab(w, 1)
    expect(w.find('.px-strip.amber').exists()).toBe(false)
    await goTab(w, 2)
    expect(w.find('.px-strip.amber').exists()).toBe(false)
  })

  it('outra pessoa editando: faixa de somente leitura com o nome dela e o botão emite notify', async () => {
    const w = render({
      editable: false,
      lockMode: 'other',
      lockEdit: { holder: { id: 'u1', name: 'Diego Designer' }, since: '2026-12-21T10:52:00Z', lastActivityAt: null, expiresAt: null, mine: false, sameUserOtherSession: false, canTakeOver: false },
    })
    await goTab(w, 1)
    const stripEl = w.find('.px-strip:not(.amber):not(.red)')
    expect(stripEl.text()).toContain('Somente leitura')
    expect(stripEl.text()).toContain('Diego Designer')
    await stripEl.find('button').trigger('click')
    expect(w.emitted('notify')).toHaveLength(1)
  })

  it('edição perdida: faixa vermelha com Copiar JSON do formulário e Ver histórico', async () => {
    const w = render({
      editable: false,
      lockMode: 'lost',
      lockLost: { by: 'Ana', at: new Date('2026-12-21T11:00:00Z') },
      lockUnsavedForm: 'Análise documental',
    })
    await goTab(w, 1)
    expect(w.find('.px-strip.red').attributes('role')).toBe('alert')
    const copy = w.findAll('.px-strip button').find((b) => b.text().includes('Copiar JSON do formulário'))!
    await copy.trigger('click')
    expect(w.emitted('copyJson')).toHaveLength(1)
    const hist = w.findAll('.px-strip button').find((b) => b.text().includes('Ver histórico'))!
    await hist.trigger('click')
    expect(w.emitted('history')).toHaveLength(1)
  })

  it('rodapé da Resumo leva às abas: Configurar etapa → Configuração; Montar formulário → Formulário', async () => {
    const w = render()
    const foot = w.find('.ins-foot')
    const buttons = foot.findAll('button')
    expect(buttons.map((b) => b.text())).toEqual(['Configurar etapa', 'Montar formulário'])
    await buttons[0].trigger('click')
    expect(w.find('.px-tabbar .tm-tab.active').text()).toBe('Configuração')
    await goTab(w, 0)
    await foot.findAll('button')[1].trigger('click')
    expect(w.find('.px-tabbar .tm-tab.active').text()).toBe('Formulário4')
  })
})
