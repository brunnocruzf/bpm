import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import CalculatedPanel from './CalculatedPanel.vue'

describe('editor de campo calculado', () => {
  const fields = [
    { key: 'quantidade', label: 'Quantidade', kind: 'number' as const, values: [], readOnly: false },
    { key: 'valor', label: 'Valor unitário', kind: 'number' as const, values: [], readOnly: false },
    { key: 'inicio', label: 'Início', kind: 'date' as const, values: [], readOnly: false },
    { key: 'fim', label: 'Fim', kind: 'date' as const, values: [], readOnly: false },
  ]

  it('monta uma soma sem aceitar código', async () => {
    const wrapper = mount(CalculatedPanel, { props: { modelValue: null, fields, format: 'currency', decimals: 2 } })
    await wrapper.get('select[aria-label="Campo"]').setValue('quantidade')
    await wrapper.findAll('button').find((b) => b.text() === '+')!.trigger('click')
    await wrapper.get('select[aria-label="Campo"]').setValue('valor')
    const changes = wrapper.emitted('change') ?? []
    expect(changes.at(-1)?.[0]).toEqual({ op: 'add', args: [{ field: 'quantidade' }, { field: 'valor' }] })
  })

  it('expõe erro acessível quando termina após operador', async () => {
    const wrapper = mount(CalculatedPanel, { props: { modelValue: null, fields, format: 'number', decimals: 2 } })
    await wrapper.get('select[aria-label="Campo"]').setValue('quantidade')
    await wrapper.findAll('button').find((b) => b.text() === '+')!.trigger('click')
    expect(wrapper.get('[role="alert"]').text()).toContain('Depois de «+» falta um valor')
  })

  it('respeita precedência e parênteses', async () => {
    const wrapper = mount(CalculatedPanel, { props: { modelValue: null, fields, format: 'number', decimals: 2 } })
    await wrapper.get('select[aria-label="Campo"]').setValue('quantidade')
    await wrapper.findAll('button.operator').find((b) => b.text() === '+')!.trigger('click')
    await wrapper.get('select[aria-label="Campo"]').setValue('valor')
    await wrapper.findAll('button.operator').find((b) => b.text() === '×')!.trigger('click')
    await wrapper.get('input[aria-label="Número"]').setValue('2')
    await wrapper.get('input[aria-label="Número"]').trigger('keyup.enter')
    expect(wrapper.emitted('change')?.at(-1)?.[0]).toEqual({ op: 'add', args: [{ field: 'quantidade' }, { op: 'multiply', args: [{ field: 'valor' }, { number: 2 }] }] })
  })

  it('monta diferença entre duas datas', async () => {
    const wrapper = mount(CalculatedPanel, { props: { modelValue: null, fields, format: 'number', decimals: 0 } })
    await wrapper.get('select[aria-label="Função"]').setValue('dateDiffDays')
    await wrapper.get('select[aria-label="Data inicial"]').setValue('inicio')
    await wrapper.get('select[aria-label="Data final"]').setValue('fim')
    await wrapper.findAll('button').find((b) => b.text() === 'Inserir função')!.trigger('click')
    expect(wrapper.emitted('change')?.at(-1)?.[0]).toEqual({ op: 'dateDiffDays', from: 'inicio', to: 'fim' })
  })
})
