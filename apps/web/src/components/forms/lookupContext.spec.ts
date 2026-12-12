import { describe, expect, it } from 'vitest'
import { lookupQuery } from './lookupContext'

// componente do Form.io: as opções do createForm ficam na raiz; um campo dentro de grade enxerga a mesma raiz
const inForm = (bpmContext: object) => ({ root: { options: { bpmContext } }, options: {} })

describe('contexto das consultas (M19)', () => {
  it('na tarefa vai só o taskId, mesmo com o fluxo conhecido', () => {
    expect(lookupQuery(inForm({ taskId: 't1', flowKey: 'irr' }))).toEqual({ taskId: 't1' })
  })

  it('na abertura publicada vai o flowKey; no editor e no teste de rascunho, flowKey e version', () => {
    expect(lookupQuery(inForm({ flowKey: 'irr' }))).toEqual({ flowKey: 'irr' })
    expect(lookupQuery(inForm({ flowKey: 'irr', version: 4 }))).toEqual({ flowKey: 'irr', version: 4 })
  })

  it('campo de grade usa o contexto do formulário; sem contexto não inventa nada', () => {
    const row = { root: inForm({ taskId: 't9' }).root, options: { bpmContext: undefined } }
    expect(lookupQuery(row)).toEqual({ taskId: 't9' })
    expect(lookupQuery({ options: {} })).toEqual({})
  })
})
