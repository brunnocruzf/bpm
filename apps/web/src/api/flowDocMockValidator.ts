import type { DocElement, DocProfile, DocValidation, Finding, Orphan } from '@/components/flowdoc/types'
import { findingTypeLabel } from '@/components/flowdoc/docFindings'

/** Validador simulado: reproduz as regras do contrato (blockers e warnings com `code` estável) até o servidor existir. */
const ACTIVITY = new Set(['task', 'userTask', 'manualTask', 'serviceTask', 'sendTask', 'receiveTask', 'businessRuleTask', 'scriptTask', 'callActivity', 'subProcess', 'adHocSubProcess', 'transaction'])
const NODE = new Set([...ACTIVITY, 'startEvent', 'endEvent', 'intermediateCatchEvent', 'intermediateThrowEvent', 'boundaryEvent', 'exclusiveGateway', 'parallelGateway', 'inclusiveGateway', 'complexGateway', 'eventBasedGateway'])

export interface ParsedNode { id: string; tag: string; name: string; laneId: string | null; description: string; incoming: number; outgoing: string[] }

const local = (el: Element) => el.localName
const kids = (el: Element, name: string) => Array.from(el.children).filter((c) => local(c) === name)

export function parseNodes(xml: string): { nodes: ParsedNode[]; lanes: Map<string, string>; flows: { id: string; name: string; source: string; target: string }[] } {
  const doc = new DOMParser().parseFromString(xml, 'application/xml')
  const lanes = new Map<string, string>()
  const laneOf = new Map<string, string>()
  doc.querySelectorAll('*').forEach((el) => {
    if (local(el) !== 'lane') return
    lanes.set(el.getAttribute('id') ?? '', el.getAttribute('name') ?? '')
    kids(el, 'flowNodeRef').forEach((r) => laneOf.set(r.textContent?.trim() ?? '', el.getAttribute('id') ?? ''))
  })
  const flows: { id: string; name: string; source: string; target: string }[] = []
  const nodes: ParsedNode[] = []
  doc.querySelectorAll('*').forEach((el) => {
    const tag = local(el)
    const id = el.getAttribute('id') ?? ''
    if (tag === 'sequenceFlow') flows.push({ id, name: el.getAttribute('name') ?? '', source: el.getAttribute('sourceRef') ?? '', target: el.getAttribute('targetRef') ?? '' })
    if (!NODE.has(tag) && !tag.endsWith('Gateway')) return
    nodes.push({ id, tag, name: el.getAttribute('name') ?? '', laneId: laneOf.get(id) ?? null, description: kids(el, 'documentation')[0]?.textContent?.trim() ?? '', incoming: 0, outgoing: [] })
  })
  const byId = new Map(nodes.map((n) => [n.id, n]))
  flows.forEach((f) => { byId.get(f.source)?.outgoing.push(f.id); const t = byId.get(f.target); if (t) t.incoming += 1 })
  return { nodes, lanes, flows }
}

const DECISION = new Set(['exclusiveGateway', 'inclusiveGateway', 'complexGateway', 'eventBasedGateway'])
const NEEDS_CRITERION = new Set(['exclusiveGateway', 'inclusiveGateway', 'complexGateway'])

/**
 * Mesmas regras, códigos e textos de `FlowDocValidator` (API). A mensagem vem SEM o nome do elemento: quem monta
 * `mensagem · “nome”` é a tela (`findingText`). `elementType` vai sem prefixo (`userTask`), como o servidor manda.
 */
export function mockValidate(xml: string, profile: DocProfile, elements: Record<string, DocElement>, hasOwner: boolean, orphans: Orphan[]): DocValidation {
  const blockers: Finding[] = []
  const warnings: Finding[] = []
  const f = (code: string, message: string, el: { id: string; name?: string | null; type?: string | null } | null, field: string | null, name?: string): Finding => {
    const type = el?.type || null
    return {
      code, message, elementId: el?.id ?? null, elementName: name ?? (el?.name ? el.name : null),
      elementType: type, elementTypeLabel: type ? findingTypeLabel({ elementType: type }) : null, field,
    }
  }
  if (!profile.objective.trim()) blockers.push(f('objective_missing', 'Objetivo do processo obrigatório', null, 'objective'))
  if (!profile.scope.trim()) blockers.push(f('scope_missing', 'Escopo obrigatório', null, 'scope'))
  if (!hasOwner) blockers.push(f('owner_missing', 'Dono do processo obrigatório', null, 'owner'))
  let parsed: ReturnType<typeof parseNodes>
  try { parsed = parseNodes(xml) } catch { return { blockers, warnings } }
  const { nodes, flows } = parsed
  const byId = new Map(nodes.map((n) => [n.id, n]))
  const pointName = (id: string) => { const n = byId.get(id); return n?.name || findingTypeLabel({ elementType: n?.tag ?? null }) || id }
  for (const n of nodes) {
    const el = elements[n.id]
    const me = { id: n.id, name: n.name, type: n.tag }
    if (ACTIVITY.has(n.tag)) {
      if (!(el?.description ?? n.description)?.trim()) blockers.push(f('activity_description_missing', 'Descrição obrigatória', me, 'description'))
      if (!el?.responsible?.trim() && !n.laneId) blockers.push(f('activity_responsible_missing', 'Responsável obrigatório', me, 'responsible'))
    }
    if ((ACTIVITY.has(n.tag) || n.tag.endsWith('Gateway') || n.tag === 'startEvent' || n.tag === 'endEvent') && !n.name) warnings.push(f('element_unnamed', 'Elemento sem nome', me, 'name'))
    if (n.tag !== 'boundaryEvent' && n.incoming === 0 && n.outgoing.length === 0 && byId.size > 1) warnings.push(f('node_unlinked', 'Elemento sem ligação', me, null))
    if (DECISION.has(n.tag) && n.outgoing.length >= 2) {
      if (NEEDS_CRITERION.has(n.tag) && !el?.criterion?.trim()) warnings.push(f('gateway_criterion_missing', 'Critério da decisão não informado', me, 'criterion'))
      for (const flow of flows.filter((x) => x.source === n.id && !x.name)) {
        warnings.push(f('gateway_exit_unlabeled', 'Saída da decisão sem rótulo', { id: flow.id, type: 'sequenceFlow' }, 'name', `${pointName(flow.source)} → ${pointName(flow.target)}`))
      }
    }
  }
  orphans.forEach((o) => warnings.push(f('doc_orphan', 'Documentação sem elemento', { id: o.elementId, name: o.name, type: o.type }, null)))
  return { blockers, warnings }
}
