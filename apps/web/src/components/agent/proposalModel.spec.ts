import { describe, expect, it } from 'vitest'
import type { AiProposalItem, Stage, Version } from '@/api/types'
import { buildFormPreview, buildProposalGraph, distinctPending, propDiffs } from './proposalModel'

const stage = (key: string, name: string, type: Stage['type'], lane: string | null, position: number, to: { target: string; label?: string }[] = []): Stage => ({
  id: key, key, elementId: key, name, type, lane, position, description: null, config: {}, form: null, incomingCount: 0,
  outgoing: to.map((t, i) => ({ id: `${key}-${i}`, elementId: `${key}-${i}`, target: t.target, targetName: t.target, condition: null, conditionText: '', isDefault: false, label: t.label ?? null })),
})
const version = {
  catalog: { name: 'Fluxo' },
  stages: [stage('ini', 'Início', 'start', null, 0, [{ target: 's1' }]), stage('s1', 'Análise prévia', 'user_task', 'PPCPM', 1, [{ target: 'fim' }]), stage('fim', 'Fim', 'end', null, 2)],
} as unknown as Version
const item = (over: Partial<AiProposalItem> & Pick<AiProposalItem, 'id' | 'type' | 'change'>): AiProposalItem => ({ label: over.id, description: '', selected: true, preview: {}, ...over })

describe('pré-visualização: grafo do rascunho com a proposta por cima', () => {
  it.each(['service_task', 'timer'])('etapa %s preserva o símbolo e as marcas no grafo', (kind) => {
    const next = item({ id: 'b04', type: 'stage', change: 'new', preview: { stageKey: 'new:1', kind, afterStageKey: 's1' } })
    const g = buildProposalGraph(version, [next], ['b04'], 'b04')
    expect(g.input.stages.find(s => s.key === 'new:1')?.type).toBe(kind)
    expect(g.stageMarks['new:1']).toBe('new')
    expect(g.focus).toBe('new:1')
    expect(g.input.flows.some(f => f.src === 's1' && f.tgt === 'new:1')).toBe(true)
  })
  it('sem itens, o grafo é o do rascunho e não tem marcas', () => {
    const g = buildProposalGraph(version, [], [], null)
    expect(g.input.stages.map((s) => s.key)).toEqual(['ini', 's1', 'fim'])
    expect(g.input.flows).toHaveLength(2)
    expect(g.stageMarks).toEqual({})
    expect(g.flowMarks).toEqual({})
  })

  it('etapa nova entra marcada como nova, na raia da etapa anterior, ligada a ela', () => {
    const g = buildProposalGraph(version, [item({ id: 'a', type: 'stage', change: 'new', preview: { stageKey: 'new:1', name: 'Aprovação do gestor', kind: 'human_task', afterStageKey: 's1' } })], ['a'], 'a')
    const added = g.input.stages.find((s) => s.key === 'new:1')
    expect(added).toMatchObject({ name: 'Aprovação do gestor', type: 'user_task', lane: 'PPCPM' })
    expect(g.stageMarks['new:1']).toBe('new')
    expect(g.input.flows.some((f) => f.src === 's1' && f.tgt === 'new:1')).toBe(true)
    expect(g.focus).toBe('new:1')
  })

  it('rota removida marca o caminho existente e não o apaga do desenho', () => {
    const g = buildProposalGraph(version, [item({ id: 'r', type: 'route', change: 'removed', preview: { fromKey: 's1', toKey: 'fim' } })], ['r'], null)
    const flow = g.input.flows.find((f) => f.src === 's1' && f.tgt === 'fim')!
    expect(g.flowMarks[flow.id]).toBe('removed')
    expect(g.input.flows).toHaveLength(2)
  })

  it('decisão nova: as saídas da etapa viram caminhos novos com o texto da condição; o que saiu fica removido', () => {
    const items = [
      item({ id: 'a', type: 'stage', change: 'new', preview: { stageKey: 'new:1', name: 'Aprovação do Financeiro', afterStageKey: undefined } }),
      item({ id: 'c', type: 'condition', change: 'changed', preview: { stageKey: 's1', before: [{ label: 'Sempre', toName: 'Fim' }], after: [{ label: 'Valor > 5000', toName: 'Aprovação do Financeiro' }, { label: 'Caso contrário', toName: 'Fim' }] } }),
    ]
    const g = buildProposalGraph(version, items, ['a', 'c'], 'c')
    const labels = g.input.flows.filter((f) => f.src === 's1').map((f) => f.label)
    expect(labels).toContain('Valor > 5000')
    const marked = Object.entries(g.flowMarks)
    expect(marked.some(([, m]) => m === 'changed')).toBe(true)
    expect(g.stageMarks.s1).toBe('changed')
  })

  it('itens desmarcados na conversa aparecem esmaecidos', () => {
    const g = buildProposalGraph(version, [item({ id: 'a', type: 'stage', change: 'new', preview: { stageKey: 'new:1', name: 'X', afterStageKey: 's1' } })], [], null)
    expect(g.dimmed.has('new:1')).toBe(true)
  })

  it('campo de formulário e responsável marcam a etapa como alterada; texto não mexe no desenho', () => {
    const g = buildProposalGraph(version, [
      item({ id: 'f', type: 'form_field', change: 'new', preview: { stageKey: 's1', field: { key: 'valor', label: 'Valor', type: 'number', required: true } } }),
      item({ id: 't', type: 'text', change: 'new' }),
    ], ['f', 't'], null)
    expect(g.stageMarks).toEqual({ s1: 'changed' })
  })

  it('sem etapas em raia, usa uma raia única "Processo"', () => {
    const plain = { catalog: { name: 'F' }, stages: [stage('a', 'A', 'start', null, 0, [{ target: 'b' }]), stage('b', 'B', 'end', null, 1)] } as unknown as Version
    expect(buildProposalGraph(plain, [], [], null).input.lanes).toEqual([{ key: '__processo', name: 'Processo' }])
  })
})

describe('edição de campo e de etapa existentes', () => {
  const rename = item({ id: 'r', type: 'stage', change: 'changed', preview: { stageKey: 's1', name: 'Análise prévia (revisada)', kind: 'human_task', afterStageKey: null, assignee: null, changes: ['name'], before: { name: 'Análise prévia' }, after: { name: 'Análise prévia (revisada)' } } })
  const edit = item({ id: 'e', type: 'form_field', change: 'changed', preview: { stageKey: 's1', stageName: 'Análise prévia', field: { key: 'codigo', label: 'id do fornecedor', type: 'textfield', required: true }, changes: ['label', 'required'], before: { label: 'Código do fornecedor', required: false }, after: { label: 'id do fornecedor', required: true } } })

  it('etapa renomeada continua a mesma etapa: nome novo no desenho, sem nó novo, e o de antes guardado', () => {
    const g = buildProposalGraph(version, [rename], ['r'], 'r')
    expect(g.input.stages.map((s) => s.key)).toEqual(['ini', 's1', 'fim'])
    expect(g.input.stages.find((s) => s.key === 's1')?.name).toBe('Análise prévia (revisada)')
    expect(g.renamed).toEqual({ s1: 'Análise prévia' })
    expect(g.stageMarks.s1).toBe('changed')
    expect(g.focus).toBe('s1')
    expect(g.input.flows).toHaveLength(2)
  })

  it('antes e depois em texto: só o que mudou, com "(vazio)" e sim/não', () => {
    expect(propDiffs(edit)).toEqual([
      { prop: 'label', title: 'Rótulo', before: 'Código do fornecedor', after: 'id do fornecedor' },
      { prop: 'required', title: 'Obrigatório', before: 'não', after: 'sim' },
    ])
    const cleared = item({ id: 'c', type: 'form_field', change: 'changed', preview: { changes: ['placeholder'], before: { placeholder: 'Ex.: 123' }, after: { placeholder: '' } } })
    expect(propDiffs(cleared)[0]).toMatchObject({ title: 'Dica do campo', before: 'Ex.: 123', after: '(vazio)' })
  })

  it('campo editado troca o rótulo na prévia, mantém a key e leva o antes e depois', () => {
    const out = buildFormPreview([{ key: 'codigo', label: 'Código do fornecedor', type: 'textfield' }], [edit], 's1', ['e'])
    expect(out).toHaveLength(1)
    expect(out[0]).toMatchObject({ key: 'codigo', label: 'id do fornecedor', required: true, change: 'changed', dimmed: false })
    expect(out[0].diffs?.map((d) => d.title)).toEqual(['Rótulo', 'Obrigatório'])
  })

  it('campo novo continua sem antes e depois', () => {
    const novo = item({ id: 'n', type: 'form_field', change: 'new', preview: { stageKey: 's1', field: { key: 'valor', label: 'Valor', type: 'number', required: false } } })
    expect(buildFormPreview([], [novo], 's1', ['n'])[0].diffs).toBeUndefined()
  })
})

describe('pré-visualização no formulário', () => {
  const existing = [{ key: 'codigo', label: 'Código do item', type: 'textfield' }]
  const field = item({ id: 'f', type: 'form_field', change: 'new', preview: { stageKey: 's1', field: { key: 'valor', label: 'Valor estimado (R$)', type: 'number', required: true } } })

  it('o campo novo vem marcado e os existentes não mudam', () => {
    const out = buildFormPreview(existing, [field], 's1', ['f'])
    expect(out.map((f) => [f.key, f.change])).toEqual([['codigo', null], ['valor', 'new']])
    expect(out[1]).toMatchObject({ required: true, dimmed: false })
  })
  it('só entram campos da etapa aberta e o desmarcado fica esmaecido', () => {
    expect(buildFormPreview(existing, [field], 's2', ['f'])).toHaveLength(1)
    expect(buildFormPreview(existing, [field], 's1', [])[1].dimmed).toBe(true)
  })
})

describe('pré-visualização: nome da integração sob a etapa', () => {
  it('guarda a operação escolhida, ou null quando a proposta não escolheu', () => {
    const withOp = item({ id: 'a', type: 'stage', change: 'new', preview: { stageKey: 'new:1', kind: 'service_task', afterStageKey: 's1', config: { operation: { key: 'k', label: 'Consulta de fornecedor (AX)' } } } })
    const none = item({ id: 'b', type: 'stage', change: 'new', preview: { stageKey: 'new:2', kind: 'service_task', afterStageKey: 's1', config: { operation: null } } })
    const wait = item({ id: 'c', type: 'stage', change: 'new', preview: { stageKey: 'new:3', kind: 'timer', afterStageKey: 's1' } })
    const g = buildProposalGraph(version, [withOp, none, wait], ['a', 'b', 'c'], null)
    expect(g.integrations).toEqual({ 'new:1': 'Consulta de fornecedor (AX)', 'new:2': null })
  })
})

describe('pendências distintas (B07: o aviso da referência não se repete em "Falta decidir")', () => {
  it('suprime a pendência cujo texto é idêntico ao da referência e mantém as demais', () => {
    const text = 'A regra "Alçada de aprovação por valor" aponta para a etapa removida.'
    const removed = item({ id: 'r', type: 'stage', change: 'removed', preview: { stageKey: 's1', name: 'Análise prévia', kind: 'user_task', reconnect: [], references: [{ kind: 'decision_input', severity: 'warning', where: 'FOR-023', text }] }, pending: [text, 'Escolha um grupo de contingência em "Quem executa".'] })
    expect(distinctPending(removed)).toEqual(['Escolha um grupo de contingência em "Quem executa".'])
  })
  it('sem referências, as pendências vêm inteiras; sem pendências, vem vazio', () => {
    const plain = item({ id: 'p', type: 'stage', change: 'new', preview: { stageKey: 'new:1', kind: 'human_task' }, pending: ['Defina o grupo responsável pela etapa.'] })
    expect(distinctPending(plain)).toEqual(['Defina o grupo responsável pela etapa.'])
    expect(distinctPending(item({ id: 'q', type: 'stage', change: 'new', preview: { stageKey: 'new:2', kind: 'human_task' } }))).toEqual([])
  })
})
