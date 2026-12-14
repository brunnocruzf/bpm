import { mount, RouterLinkStub } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import TimelineList from './TimelineList.vue'
import type { TimelineEvent } from '@/api/types'

describe('TimelineList (eventos de execução)', () => {
  it('renderiza evento de regra de decisão aplicada com detalhes e entradas/saídas', () => {
    const events: TimelineEvent[] = [
      {
        at: '2026-11-14T09:40:00-03:00',
        type: 'decision_table.evaluated',
        title: 'Regra de decisão aplicada: Diretoria',
        detail: 'Nível de aprovação por valor e categoria · v3, linha 3',
        data: {
          tableId: 'uuid-1',
          tableName: 'Nível de aprovação por valor e categoria',
          version: 3,
          rowNumber: 3,
          summary: 'Entradas: Valor = R$ 25.000,00 · Categoria = Importação → Nível de aprovação = Diretoria',
        },
      },
    ]

    const wrapper = mount(TimelineList, {
      props: { events },
      global: { stubs: { RouterLink: RouterLinkStub } },
    })

    expect(wrapper.text()).toContain('Regra de decisão aplicada: Diretoria')
    expect(wrapper.text()).toContain('Nível de aprovação por valor e categoria · v3, linha 3')
    expect(wrapper.text()).toContain('Entradas: Valor = R$ 25.000,00 · Categoria = Importação → Nível de aprovação = Diretoria')
    expect(wrapper.find('.tm-tl-dot.info').exists()).toBe(true)
  })

  it('N14: renderiza eventos de migração entre versões (instance.migrated e instance.migration_undone)', () => {
    const events: TimelineEvent[] = [
      {
        at: '2026-11-14T10:15:00-03:00',
        type: 'instance.migrated',
        title: 'Passou para a versão 2',
        detail: 'Versão anterior: 1. As tarefas abertas, os rascunhos e os prazos já calculados continuam como estavam.',
        data: { fromVersion: 1, toVersion: 2, migrationId: 'mig-1' },
      },
      {
        at: '2026-11-14T10:30:00-03:00',
        type: 'instance.migration_undone',
        title: 'Voltou para a versão 1',
        detail: 'A migração para a v2 foi desfeita.',
      },
    ]

    const wrapper = mount(TimelineList, {
      props: { events },
      global: { stubs: { RouterLink: RouterLinkStub } },
    })

    expect(wrapper.text()).toContain('Passou para a versão 2')
    expect(wrapper.text()).toContain('Versão anterior: 1. As tarefas abertas, os rascunhos e os prazos já calculados continuam como estavam.')
    expect(wrapper.text()).toContain('Voltou para a versão 1')
    expect(wrapper.text()).toContain('A migração para a v2 foi desfeita.')
    const dots = wrapper.findAll('.tm-tl-dot.info')
    expect(dots.length).toBe(2)
  })
})
