import { describe, expect, it } from 'vitest'
import type { Stage, Transition } from '@/api/types'
import { assigneeText, buildStageDetails, deadlineText, durationText, findFreeSpot, formText, isStructure, relatedIds, revealViewbox } from './interactions'

// ---------- destaque de caminhos ----------

type El = Record<string, any>
const gateway = (id: string, outgoing: El[] = []): El => ({ id, businessObject: { $type: 'bpmn:ExclusiveGateway' }, outgoing, incoming: [] })
const task = (id: string): El => ({ id, businessObject: { $type: 'bpmn:UserTask' }, outgoing: [], incoming: [], label: undefined })
const flow = (id: string, source: El, target: El): El => { const c = { id, source, target, label: { id: `${id}_label` } }; source.outgoing.push(c); target.incoming.push(c); return c }

describe('destaque de caminhos', () => {
  it('destaca o elemento, os caminhos que chegam e saem e as etapas ligadas a ele', () => {
    const a = task('a'); const b = task('b'); const c = task('c'); const far = task('far')
    flow('a_b', a, b); flow('b_c', b, c); flow('c_far', c, far)
    expect([...relatedIds(b)].sort()).toEqual(['a', 'a_b', 'a_b_label', 'b', 'b_c', 'b_c_label', 'c'])
  })

  it('se o destino é uma decisão, inclui os caminhos de saída dela e os destinos', () => {
    const a = task('a'); const g = gateway('g'); const ok = task('ok'); const bad = task('bad')
    flow('a_g', a, g); flow('g_ok', g, ok); flow('g_bad', g, bad)
    const ids = relatedIds(a)
    for (const id of ['a', 'a_g', 'g', 'g_ok', 'ok', 'g_bad', 'bad']) expect(ids.has(id)).toBe(true)
  })

  it('inclui o rótulo externo do elemento destacado', () => {
    const a: El = { ...task('a'), label: { id: 'a_label' } }
    expect(relatedIds(a).has('a_label')).toBe(true)
  })

  it('raias, pool e processo ficam fora do destaque', () => {
    for (const $type of ['bpmn:Lane', 'bpmn:Participant', 'bpmn:Collaboration', 'bpmn:Process']) expect(isStructure({ businessObject: { $type } })).toBe(true)
    expect(isStructure(task('a'))).toBe(false)
  })
})

// ---------- "Quem executa" e demais textos do painel ----------

const groupName = (key: string | null | undefined) => ({ GESTOR: 'Gestor — Ponto', RH: 'RH' }[key ?? ''] ?? key ?? '—')
const userFields = [{ key: 'gestor_substituto', label: 'Gestor substituto' }, { key: 'gestor_imediato', label: 'Gestor imediato' }]
const stage = (config: Record<string, any>, lane = 'GESTOR') => ({ lane, config }) as Pick<Stage, 'lane' | 'config'>

describe('texto de "Quem executa" (termos do StageSettings)', () => {
  it('grupo é o padrão e usa o nome da raia', () => {
    expect(assigneeText(stage({}), userFields, groupName)).toBe('Grupo Gestor — Ponto')
    expect(assigneeText(stage({ assignment: { mode: 'group' } }), userFields, groupName)).toBe('Grupo Gestor — Ponto')
  })
  it('campo do formulário lista o primeiro e o de reserva', () => {
    expect(assigneeText(stage({ assignment: { mode: 'field', fields: ['gestor_substituto', 'gestor_imediato'] } }), userFields, groupName))
      .toBe('Campo do formulário: Gestor substituto; se vazio, Gestor imediato')
    expect(assigneeText(stage({ assignment: { mode: 'field', fields: ['gestor_substituto'] } }), userFields, groupName)).toBe('Campo do formulário: Gestor substituto')
  })
  it('solicitante e gestor do solicitante', () => {
    expect(assigneeText(stage({ assignment: { mode: 'requester' } }), userFields, groupName)).toBe('Solicitante')
    expect(assigneeText(stage({ assignment: { mode: 'requester_manager' } }), userFields, groupName)).toBe('Gestor do solicitante')
  })
  it('prazo e formulário', () => {
    expect(deadlineText({ config: { slaDays: 1, notifyAssignee: { enabled: true } } })).toBe('1 dia · aviso por e-mail ligado')
    expect(deadlineText({ config: { slaDays: 2 } })).toBe('2 dias')
    expect(deadlineText({ config: {} })).toBeNull()
    expect(formText({ form: { id: '1', formKey: 'f', title: 'Aprovar Registro de Ponto — Gestor', status: 'draft', fieldCount: 12 } })).toBe('Aprovar Registro de Ponto — Gestor · 12 campos')
  })
  it('duração do timer em português', () => {
    expect(durationText('P2D')).toBe('2 dias')
    expect(durationText('PT4H')).toBe('4 horas')
    expect(durationText('P1W')).toBe('1 semana')
    expect(durationText('P1DT12H')).toBe('1 dia e 12 horas')
    expect(durationText('amanhã')).toBe('amanhã')
  })
})

// ---------- modelo do painel ----------

const tr = (id: string, target: string, extra: Partial<Transition> = {}): Transition => ({ id, elementId: id, target, targetName: target, condition: null, conditionText: '', isDefault: false, label: null, ...extra })
const st = (key: string, type: Stage['type'], outgoing: Transition[] = [], extra: Partial<Stage> = {}): Stage => ({
  id: key, key, elementId: key, name: key, type, lane: 'GESTOR', position: 0, description: null, config: {}, form: null, incomingCount: 0, outgoing, ...extra,
})

describe('modelo do painel de detalhes', () => {
  const stages = [
    st('aprovar', 'user_task', [tr('f1', 'decisao')]),
    st('decisao', 'exclusive_gateway', [
      tr('f2', 'rh', { label: 'Aprovado', conditionText: 'Se Decisão é igual a "Aprovar"' }),
      tr('f3', 'volta', { label: 'Correção' }),
      tr('f4', 'fim_reprovado', { label: 'Reprovado', isDefault: true, conditionText: 'Caso contrário', targetName: 'Reprovado' }),
    ], { name: 'Decisão do gestor' }),
    st('rh', 'user_task'),
    st('volta', 'user_task'),
    st('fim_reprovado', 'end', [], { name: 'Reprovado', config: { result: 'reprovado' } }),
    st('paralelo', 'parallel_gateway', [tr('p1', 'aprovar'), tr('p2', 'prazo', { targetName: 'Prazo do gestor (2 dias)' })]),
    st('prazo', 'timer', [], { name: 'Prazo do gestor (2 dias)' }),
  ]
  const layout = {
    shapes: [{ key: 'aprovar', type: 'user_task', number: 4 }, { key: 'fim_reprovado', type: 'end', result: 'reprovado', terminate: true }],
    flows: [{ id: 'f3', ret: true }],
  }
  const ctx = { stages, userFields: [], layout, groupName }

  it('"Depois": se a próxima é uma decisão, lista os caminhos dela com rótulo, destino e condição', () => {
    const details = buildStageDetails(stages[0], ctx)
    expect(details.afterTitle).toBe('Depois: Decisão do gestor')
    expect(details.after.map((p) => [p.label, p.destination, p.condition, p.tone])).toEqual([
      ['Aprovado', 'rh', 'Se Decisão é igual a "Aprovar"', ''],
      ['Correção', 'volta', '', 'ret'],
      ['Reprovado', 'fim Reprovado', 'Caminho padrão: caso contrário', 'neg'],
    ])
    expect(details.number).toBe(4)
  })

  it('"Chega de": caminhos paralelos dizem com quem começam; retorno mostra o rótulo', () => {
    const origins = buildStageDetails(stages[0], ctx).origins
    expect(origins).toEqual([{ name: 'paralelo', glyph: 'parallel', support: 'Começa junto com Prazo do gestor (2 dias)' }])
    const back = buildStageDetails(stages[3], ctx).origins
    expect(back[0]).toMatchObject({ name: 'Decisão do gestor', glyph: 'decision', support: 'Retorno “Correção”' })
  })

  it('"Quem e quando" só existe em tarefa humana; fim mostra resultado e encerramento', () => {
    expect(buildStageDetails(stages[1], ctx).who).toEqual([])
    const end = buildStageDetails(stages[4], { ...ctx, endResults: [{ key: 'reprovado', label: 'Reprovado' }] })
    expect(end.extra?.rows).toEqual([{ label: 'Resultado', value: 'Reprovado' }, { label: 'Encerramento', value: 'Encerra a solicitação' }])
  })

  it('"Abrir formulário" só em tarefa humana com formulário', () => {
    const withForm = st('t', 'user_task', [], { form: { id: '1', formKey: 'f', title: 'F', status: 'draft', fieldCount: 1 } })
    expect(buildStageDetails(withForm, { ...ctx, stages: [withForm] }).canOpenForm).toBe(true)
    expect(buildStageDetails(stages[2], ctx).canOpenForm).toBe(false)
  })
})

// ---------- posição no canvas ----------

describe('rolagem até a etapa', () => {
  const vb = { x: 0, y: 0, width: 1000, height: 600, scale: 1 }
  it('não rola se a etapa já aparece inteira', () => {
    expect(revealViewbox(vb, { x: 300, y: 200, width: 140, height: 72 })).toBeNull()
  })
  it('rola, sem mudar o tamanho da área, até a etapa que ficou sob o painel', () => {
    const next = revealViewbox(vb, { x: 950, y: 200, width: 140, height: 72 })
    expect(next).not.toBeNull()
    expect(next!.x).toBeLessThan(950)
    expect(next!.x + vb.width).toBeGreaterThan(950 + 140)
  })
  it('respeita a margem da paleta à esquerda', () => {
    expect(revealViewbox(vb, { x: 120, y: 200, width: 140, height: 72 }, { leftInset: 200 })).not.toBeNull()
  })
})

describe('espaço livre para um elemento novo', () => {
  const pool = { x: 0, y: 0, width: 2000, height: 400 }
  const lanes = [{ x: 30, y: 0, width: 1970, height: 200 }, { x: 30, y: 200, width: 1970, height: 200 }]
  const base = { viewbox: { x: 0, y: 0, width: 1000, height: 400, scale: 1 }, leftInset: 200, pool, lanes, width: 100, height: 80 }
  it('fica dentro de uma só raia e longe das formas', () => {
    const blocker = { x: 500, y: 60, width: 140, height: 72 }
    const spot = findFreeSpot({ ...base, blockers: [blocker], connections: [] })
    const box = { y1: spot.y - 40, y2: spot.y + 40 }
    expect(lanes.some((l) => box.y1 >= l.y && box.y2 <= l.y + l.height)).toBe(true)
    const overlaps = spot.x + 50 > blocker.x && spot.x - 50 < blocker.x + blocker.width && spot.y + 40 > blocker.y && spot.y - 40 < blocker.y + blocker.height
    expect(overlaps).toBe(false)
  })
  it('não cai sobre um caminho', () => {
    const line = [{ x: 200, y: 100 }, { x: 900, y: 100 }]
    const spot = findFreeSpot({ ...base, blockers: [], connections: [line] })
    expect(Math.abs(spot.y - 100)).toBeGreaterThan(40)
  })
})
