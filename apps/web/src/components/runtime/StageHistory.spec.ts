import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import type { HistoryEntry } from '@/api/types'
import StageHistory from './StageHistory.vue'

vi.mock('@/components/forms/FormRenderer.vue', () => ({ default: { props: ['schema'], template: '<div class="history-form" :data-schema="JSON.stringify(schema)" />' } }))

const form = (id: string, stageName: string, createdAt: string, authorName: string, revision: number): HistoryEntry => ({
  id, kind: 'form', stageKey: id, stageName, authorName, createdAt, revision,
  form: { title: stageName, hash: null, schema: { components: [] } }, payload: {},
})

const system: HistoryEntry = {
  id: 's1', kind: 'system', stageKey: 'auto', stageName: 'Validação automática', authorName: 'Sistema',
  createdAt: '2026-11-12T10:30:00Z', revision: null,
}

function render(entries: HistoryEntry[]) {
  return mount(StageHistory, {
    props: { entries },
    global: {
      stubs: {
        AttachmentList: true,
      },
    },
  })
}

describe('StageHistory', () => {
  it('ordena cronologicamente e abre somente a entrada mais recente', () => {
    const wrapper = render([
      form('new', 'Etapa nova', '2026-11-12T11:00:00Z', 'Bia', 2),
      form('old', 'Etapa antiga', '2026-11-12T09:00:00Z', 'Ana', 1),
    ])

    expect(wrapper.findAll('.stage-history-entry strong').map((node) => node.text())).toEqual(['Etapa antiga', 'Etapa nova'])
    expect(wrapper.findAll('.history-form')).toHaveLength(1)
    expect(wrapper.findAll('.stage-history-toggle')[1]!.attributes('aria-expanded')).toBe('true')
  })

  it('mantém duas submissões da mesma etapa com autores, revisões e datas próprios', () => {
    const wrapper = render([
      form('r1', 'Aprovação', '2026-11-12T09:00:00Z', 'Ana', 1),
      form('r2', 'Aprovação', '2026-11-12T10:00:00Z', 'Bia', 2),
    ])

    expect(wrapper.text()).toContain('Preenchido por Ana')
    expect(wrapper.text()).toContain('Preenchido por Bia')
    expect(wrapper.text()).toContain('revisão 1')
    expect(wrapper.text()).toContain('revisão 2')
  })

  it('renderiza entrada system sem formulário e sem expansão', () => {
    const wrapper = render([system])

    expect(wrapper.text()).toContain('Validação automática')
    expect(wrapper.text()).toContain('Sistema')
    expect(wrapper.find('button').exists()).toBe(false)
    expect(wrapper.find('.history-form').exists()).toBe(false)
  })

  it('abre o preenchimento mais recente mesmo quando o último evento é do sistema, e fecha ao clicar', async () => {
    const wrapper = render([
      form('f1', 'Abertura', '2026-11-12T09:00:00Z', 'Ana', 1),
      { ...system, createdAt: '2026-11-12T12:00:00Z' },
    ])

    const toggle = wrapper.find('.stage-history-toggle')
    expect(toggle.attributes('aria-expanded')).toBe('true')
    await toggle.trigger('click')
    expect(toggle.attributes('aria-expanded')).toBe('false')
    expect(wrapper.find('.history-form').exists()).toBe(false)
  })

  it('oferece imprimir a etapa só quando permitido', async () => {
    expect(render([form('f1', 'Abertura', '2026-11-12T09:00:00Z', 'Ana', 1)]).text()).not.toContain('Imprimir etapa')

    const wrapper = mount(StageHistory, {
      props: { entries: [form('f1', 'Abertura', '2026-11-12T09:00:00Z', 'Ana', 1)], printable: true },
      global: { stubs: { AttachmentList: true } },
    })
    await wrapper.findAll('button').find((b) => b.text().includes('Imprimir etapa'))!.trigger('click')
    expect(wrapper.emitted('print')).toEqual([['f1']])
  })

  it('não marca campos como obrigatórios no preenchimento já enviado', () => {
    const entry = form('f1', 'Avaliação', '2026-11-12T09:00:00Z', 'Clara', 1)
    entry.form!.schema = { components: [{ type: 'select', key: 'avaliacao', label: 'Avaliação do Comitê', validate: { required: true } }] }

    const schema = render([entry]).find('.history-form').attributes('data-schema')

    expect(schema).toContain('"key":"avaliacao"')
    expect(schema).not.toContain('"required":true')
  })

  it('usa nome e data na legenda, nunca o identificador técnico', () => {
    const wrapper = render([form('technical-id', 'Conferência', '2026-11-12T12:00:00Z', 'Nome real', 1)])

    expect(wrapper.text()).toContain('Nome real')
    expect(wrapper.text()).not.toContain('technical-id')
  })
})
