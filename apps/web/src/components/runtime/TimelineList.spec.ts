import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import TimelineList from './TimelineList.vue'

describe('linha do tempo', () => {
  it('destaca a devolução e marca a etapa reaberta como pendente (M09)', () => {
    const w = mount(TimelineList, { props: { events: [
      { at: '2026-11-13T13:21:00Z', type: 'task.returned', title: 'Solicitação devolvida', detail: 'Gisele — Gestão de processos · de "11 — Gerar RACF" para "09 — Avaliação de urgência" · Motivo: "Faltou a justificativa."' },
      { at: '2026-11-13T13:21:00Z', type: 'task.reopened', title: 'Etapa "09 — Avaliação de urgência" reaberta', detail: 'Clara — Comitê, que a concluiu antes' },
    ] } })

    const dots = w.findAll('.tm-tl-dot')
    expect(dots[0]!.classes()).toContain('warn')
    expect(dots[1]!.classes()).toContain('pending')
    expect(w.text()).toContain('Solicitação devolvida')
    expect(w.text()).toContain('Motivo: "Faltou a justificativa."')
  })
})
