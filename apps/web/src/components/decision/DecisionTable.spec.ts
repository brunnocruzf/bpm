import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import DecisionTableViewer from './DecisionTableViewer.vue'
import DecisionTablePublishDialog from './DecisionTablePublishDialog.vue'
import type { DecisionTableDetail } from './types'

describe('N13: Regras de decisão editáveis', () => {
  const sampleTable: DecisionTableDetail = {
    id: 'uuid-tabela-1',
    name: 'Nível de aprovação por valor e categoria',
    description: 'Quem aprova conforme o valor da compra',
    inputs: [
      { key: 'valor', label: 'Valor (R$)', type: 'currency' },
      { key: 'categoria', label: 'Categoria', type: 'string' },
    ],
    output: {
      key: 'nivel_aprovacao',
      label: 'Nível de aprovação',
      type: 'string',
    },
    rows: [
      { id: '1', conditions: { valor: '<= 5.000', categoria: null }, result: 'Gestor da área' },
      { id: '2', conditions: { valor: '> 5.000 e <= 20.000', categoria: null }, result: 'Gerência' },
      { id: '3', conditions: { valor: '> 20.000', categoria: '= Importação' }, result: 'Diretoria' },
    ],
    defaultRow: {
      result: 'Gerência',
    },
    publishedVersion: 3,
    draftVersion: 4,
    hasDraft: true,
    usedInFlowsCount: 2,
    updatedAt: '2026-11-13T16:20:00Z',
  }

  it('DecisionTableViewer exibe as colunas, as linhas e a linha padrão ~ obrigatória', () => {
    const wrapper = mount(DecisionTableViewer, {
      props: { table: sampleTable },
    })

    expect(wrapper.text()).toContain('Nível de aprovação por valor e categoria · v3')
    expect(wrapper.text()).toContain('Valor (R$)')
    expect(wrapper.text()).toContain('Categoria')
    expect(wrapper.text()).toContain('→ Nível de aprovação')
    expect(wrapper.text()).toContain('Gestor da área')
    expect(wrapper.text()).toContain('qualquer')
    expect(wrapper.text()).toContain('nenhuma linha casou')
    expect(wrapper.text()).toContain('Gerência')
    expect(wrapper.text()).toContain('Mudar a tabela não exige publicar este fluxo de novo.')
  })

  it('DecisionTableViewer emite openRule ao clicar no botão Abrir a regra', async () => {
    const wrapper = mount(DecisionTableViewer, {
      props: { table: sampleTable },
    })

    await wrapper.find('button').trigger('click')
    expect(wrapper.emitted('openRule')?.[0]).toEqual(['uuid-tabela-1'])
  })

  it('DecisionTablePublishDialog mostra o diff de publicação, o aviso de fluxos e confirmação', async () => {
    const wrapper = mount(DecisionTablePublishDialog, {
      props: {
        visible: true,
        fromVersion: 3,
        toVersion: 4,
        changes: [
          { type: 'modified', row: 2, description: 'Valor: > 5.000 e <= 15.000 → > 5.000 e <= 20.000' },
          { type: 'added', row: 3, description: '> 20.000 e Importação → Diretoria' },
        ],
        usedInFlowsCount: 2,
        usedInFlowsNotice: '2 fluxos usam esta tabela e não precisam ser publicados de novo.',
        isValid: true,
        validationMessage: 'A tabela passou na conferência: todas as combinações de Valor e Categoria têm resultado.',
      },
    })

    expect(wrapper.text()).toContain('Publicar a versão 4')
    expect(wrapper.text()).toContain('O que mudou em relação à v3')
    expect(wrapper.text()).toContain('Linha 2')
    expect(wrapper.text()).toContain('Linha 3')
    expect(wrapper.text()).toContain('2 fluxos usam esta tabela')
    expect(wrapper.text()).toContain('A tabela passou na conferência')

    const confirmBtn = wrapper.findAll('button').find((b) => b.text().includes('Publicar v4'))
    expect(confirmBtn?.exists()).toBe(true)
    await confirmBtn?.trigger('click')
    expect(wrapper.emitted('confirm')).toBeDefined()
  })
})
