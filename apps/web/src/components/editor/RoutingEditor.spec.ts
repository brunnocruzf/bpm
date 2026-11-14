import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import type { FieldInfo, Stage, VirtualField } from '@/api/types'
import RoutingEditor from './RoutingEditor.vue'

vi.mock('@/stores/session', () => ({
  useSession: () => ({
    groupName: (k: string) => k,
    meta: { conditionOperators: [{ key: 'eq', label: 'é igual a' }, { key: 'neq', label: 'é diferente de' }, { key: 'gt', label: 'maior que' }] },
  }),
}))

const fields: FieldInfo[] = [{ key: 'valor', label: 'Valor', type: 'number', values: [], stages: ['abrir'] }]
const virtualFields: VirtualField[] = [
  { key: 'decisao_exige_diretoria', label: 'Resultado da regra «Nível de aprovação»', type: 'textfield', kind: 'decision', stageKey: 'exige-diretoria', forStage: 'exige-diretoria', values: [{ value: 'Gerência', label: 'Gerência' }, { value: 'Diretoria', label: 'Diretoria' }] },
  { key: 'decisao_outro', label: 'Resultado da regra de outro gateway', type: 'textfield', kind: 'decision', stageKey: 'outro', forStage: 'outro', values: [] },
  { key: 'aprovacao_urgencia_aprovacoes', label: 'Aprovações', type: 'number', kind: 'approval', stageKey: 'urgencia', forStage: null, values: [] },
]
const gateway = (): Stage => ({
  id: 'g', key: 'exige-diretoria', elementId: 'g', name: 'Exige diretoria?', type: 'exclusive_gateway', lane: null, position: 2, description: null, config: {},
  form: null, incomingCount: 1,
  outgoing: [{ target: 'fim', isDefault: false, label: null, condition: { match: 'all', rules: [{ field: 'decisao_exige_diretoria', operator: 'eq', value: 'Diretoria' }] }, conditionText: '' } as never],
})
const stages = [{ key: 'fim', name: 'Fim', type: 'end', lane: null, outgoing: [] } as unknown as Stage]

describe('RoutingEditor: campos virtuais do motor', () => {
  it('oferece o resultado da regra deste gateway (só = e ≠) e o das aprovações, sem o de outro gateway', () => {
    const w = mount(RoutingEditor, { props: { stage: gateway(), stages, fields, virtualFields, editable: true } })
    const selects = w.findAll('.rule select')
    expect(selects[0].findAll('option').map((o) => o.text())).toEqual(['Resultado da regra «Nível de aprovação»', 'Aprovações', 'Valor'])
    expect(selects[1].findAll('option').map((o) => o.text())).toEqual(['é igual a', 'é diferente de'])
    expect(selects[2].findAll('option').map((o) => o.text())).toEqual(['Gerência', 'Diretoria'])
  })

  it('sem campos virtuais, só os campos do formulário', () => {
    const w = mount(RoutingEditor, { props: { stage: gateway(), stages, fields, editable: true } })
    expect(w.find('.rule select').findAll('option').map((o) => o.text())).toEqual(['Valor'])
  })
})
