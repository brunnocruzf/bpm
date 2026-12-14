import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import StageInspector from './StageInspector.vue'

// o módulo do diagrama puxa bpmn-js (quebra fora do canvas); o inspector só usa a flag de teclado
vi.mock('./useDiagramView', () => ({ lastInputWasKeyboard: () => false }))

const details = {
  key: 's1', title: 'Análise do comprador', type: 'user_task', laneName: 'Compras', number: 2,
  who: [{ label: 'Quem executa', value: 'Gestor de quem abriu' }], origins: [], after: [], canOpenForm: true,
} as never

/** F05 (board 04a): "Perguntar ao agente sobre isto" reutiliza a seleção que o editor já tem. */
describe('StageInspector: perguntar ao agente sobre a etapa (F05)', () => {
  it('com o agente disponível mostra o botão e emite askAgent', async () => {
    const w = mount(StageInspector, { props: { details, ask: { visible: true, disabled: false, tip: '' } } })
    const button = w.findAll('button').find((b) => b.text().includes('Perguntar ao agente sobre isto'))!
    expect(button.attributes('aria-disabled')).toBeUndefined()
    await button.trigger('click')
    expect(w.emitted('askAgent')).toHaveLength(1)
  })

  it('indisponível: aria-disabled com o motivo para leitor de tela, e o clique não emite', async () => {
    const w = mount(StageInspector, { props: { details, ask: { visible: true, disabled: true, tip: 'Você usou os 30 pedidos de hoje. Volte amanhã.' } } })
    const button = w.findAll('button').find((b) => b.text().includes('Perguntar ao agente sobre isto'))!
    expect(button.attributes('aria-disabled')).toBe('true')
    expect(w.find('#dg-ins-ask-tip').text()).toBe('Você usou os 30 pedidos de hoje. Volte amanhã.')
    expect(button.classes()).toContain('is-disabled')
    await button.trigger('click')
    expect(w.emitted('askAgent')).toBeUndefined()
  })

  it('na demonstração ou sem permissão (ask ausente) o botão não aparece', () => {
    const w = mount(StageInspector, { props: { details } })
    expect(w.findAll('button').some((b) => b.text().includes('Perguntar ao agente'))).toBe(false)
    expect(w.findAll('button').map((b) => b.text()).filter(Boolean)).toEqual(['Abrir etapa', 'Abrir formulário'])
  })
})
