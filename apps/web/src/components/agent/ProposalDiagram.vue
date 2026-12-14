<script setup lang="ts">
/**
 * Pré-visualização da proposta no diagrama (board 21): o desenho do rascunho com as etapas e rotas da proposta por cima.
 * Cor E marca de texto ("Nova", "Alterada", "Removida"); só leitura, nada é gravado no rascunho.
 */
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import type { AiConversation, AiChange, Version } from '@/api/types'
import { CHANGE_TAG } from '@/composables/aiAgent'
import { useSession } from '@/stores/session'
import { calculateDiagramLayout } from '../diagram/layout'
import { buildProposalGraph, distinctPending } from './proposalModel'
import StageProposalDetails from './StageProposalDetails.vue'
import ProposalItemDetails from './ProposalItemDetails.vue'

const props = defineProps<{ version: Version; conversation: AiConversation; selected: string[]; focusId: string | null }>()
const emit = defineEmits<{ exit: [] }>()
const session = useSession()

const scroller = ref<HTMLElement | null>(null)
const graph = computed(() => buildProposalGraph(props.version, props.conversation.proposal?.items ?? [], props.selected, props.focusId, (k) => session.groupName(k) || k))
const result = computed(() => {
  try { return { layout: calculateDiagramLayout(graph.value.input), error: false } } catch { return { layout: null, error: true } }
})
const layout = computed(() => result.value.layout)
const focusItem = computed(() => {
  const items = props.conversation.proposal?.items ?? []
  const i = items.findIndex((it) => it.id === props.focusId)
  return i >= 0 ? { n: i + 1, label: items[i].label } : null
})
const focusStage = computed(() => (props.conversation.proposal?.items ?? []).find(it => it.id === props.focusId && ['stage', 'assignee'].includes(it.type)))

/** "Antes e depois" da decisão em foco (board 23). */
const focusCondition = computed(() => {
  const it = (props.conversation.proposal?.items ?? []).find((i) => i.id === props.focusId && i.type === 'condition')
  if (!it) return null
  const stage = props.version.stages.find((s) => s.key === it.preview.stageKey)
  const legs = (v: unknown) => (Array.isArray(v) ? (v as { label: string; toName: string }[]) : [])
  return { stageName: stage?.name ?? it.preview.stageName ?? '', before: legs(it.preview.before), after: legs(it.preview.after) }
})

/** O item em foco pode estar fora da janela de rolagem do desenho: centraliza a etapa ou o caminho dele. */
function reveal() {
  void nextTick(() => {
    const el = scroller.value
    const l = layout.value
    const key = graph.value.focus
    if (!el || !l || !key) return
    const shape = l.shapes.find((s: { key: string }) => s.key === key)
    const flow = shape ? null : l.flows.find((f: { id: string }) => f.id === key)
    const at = shape ? { x: shape.cx, y: shape.cy } : flow ? { x: (flow.points[0][0] + flow.points[flow.points.length - 1][0]) / 2, y: (flow.points[0][1] + flow.points[flow.points.length - 1][1]) / 2 } : null
    if (at && el.scrollTo) el.scrollTo({ left: Math.max(0, at.x - el.clientWidth / 2), top: Math.max(0, at.y - el.clientHeight / 3) })
  })
}
watch(() => props.focusId, reveal)
onMounted(reveal)

const COLORS: Record<AiChange | 'none', { stroke: string; fill: string; text: string }> = {
  new: { stroke: '#1f8a4c', fill: '#e1f4e8', text: '#17653a' },
  changed: { stroke: '#b9770e', fill: '#fff1d6', text: '#7a5200' },
  removed: { stroke: '#c0392b', fill: '#fde4e4', text: '#9a1f24' },
  none: { stroke: '#6d7f90', fill: '#ffffff', text: '#1d2b3a' },
}
const markOf = (key: string): AiChange | 'none' => graph.value.stageMarks[key] ?? 'none'
const flowMark = (id: string): AiChange | 'none' => graph.value.flowMarks[id] ?? 'none'
const dim = (id: string) => graph.value.dimmed.has(id)

function wrap(text: string, max = 17): string[] {
  const lines: string[] = []
  let cur = ''
  for (const word of text.split(/\s+/)) {
    if (cur && (cur + ' ' + word).length > max) { lines.push(cur); cur = word } else cur = cur ? `${cur} ${word}` : word
  }
  if (cur) lines.push(cur)
  return lines.slice(0, 3)
}
const path = (pts: number[][]) => pts.map((p, i) => `${i ? 'L' : 'M'}${p[0]},${p[1]}`).join(' ')
const integrationText = (label: string) => { const t = `Integração: ${label}`; return t.length > 30 ? `${t.slice(0, 29)}…` : t }
type Box = { key: string; cx: number; cy: number; y: number; h: number }
/** B14: com símbolo no pé da etapa (subprocesso, várias pessoas), o nome sobe um pouco para não encostar nele */
const nameY = (s: Box, i: number, lines: number) => s.cy - (lines - 1) * 7 + i * 14 + 4 - (s.key in graph.value.calls || s.key in graph.value.approvals ? 6 : 0)
/** linha de texto logo abaixo da etapa (depois do "antes:" da etapa renomeada) */
const below = (s: Box) => s.y + s.h + 14 + (graph.value.renamed[s.key] ? 14 : 0)
/** marca de várias instâncias do BPMN, como o editor desenha: três barras em pé (em paralelo) ou deitadas (em sequência) */
const multiPath = (s: Box, mode: 'parallel' | 'sequential') => mode === 'sequential'
  ? [17, 12, 7].map((d) => `M${s.cx - 6},${s.y + s.h - d} H${s.cx + 6}`).join(' ')
  : [-5, 0, 5].map((d) => `M${s.cx + d},${s.y + s.h - 18} V${s.y + s.h - 6}`).join(' ')
const callText = (c: { flowName: string | null; wait: boolean }) => `Chama: ${c.flowName ?? 'fluxo não escolhido'} · ${c.wait ? 'espera terminar' : 'não espera'}`
const callLine = (name: string) => { const t = `Chama: ${name}`; return t.length > 30 ? `${t.slice(0, 29)}…` : t }
/** o que a etapa tem além da marca, para quem não vê o desenho */
function stageDetail(key: string): string {
  const call = graph.value.calls[key]
  if (call) return ` — subprocesso. ${callText(call)}`
  return graph.value.approvals[key]?.proposed ? ' — aprovação por várias pessoas' : ''
}
const badgeW =(t: string) => t.length * 6.2 + 12
/** a marca do caminho fica no trecho final (perto da seta), longe do texto da condição, que costuma ficar no começo */
function badgeAt(pts: number[][], label: string): string {
  const [ax, ay] = pts[pts.length - 2]
  const [bx, by] = pts[pts.length - 1]
  const x = ax + (bx - ax) * 0.7
  const y = ay + (by - ay) * 0.7
  // trecho horizontal: o rótulo da condição fica acima da linha, a marca vai abaixo; trecho vertical: ao lado
  return ay === by ? `translate(${x - badgeW(label) / 2}, ${y + 5})` : `translate(${x + 8}, ${y - 7})`
}

/** Texto para quem não vê as cores: uma frase por marca. */
const summary = computed(() => {
  const out: string[] = []
  for (const s of graph.value.input.stages) {
    const m = graph.value.stageMarks[s.key]
    const was = graph.value.renamed[s.key]
    if (m) out.push(`Etapa ${CHANGE_TAG[m].label.toLowerCase()}: ${s.name}${was ? ` (antes: ${was})` : ''}${stageDetail(s.key)}`)
  }
  for (const f of graph.value.input.flows) {
    const m = graph.value.flowMarks[f.id]
    if (!m) continue
    const from = graph.value.input.stages.find((s) => s.key === f.src)?.name
    const to = graph.value.input.stages.find((s) => s.key === f.tgt)?.name
    out.push(`Rota ${CHANGE_TAG[m].label.toLowerCase()}: ${from} → ${to}`)
  }
  return out
})
</script>

<template>
  <section class="pv" aria-label="Pré-visualização da proposta no diagrama">
    <div class="ag-pv" role="status">
      <i class="pi pi-eye" aria-hidden="true" />
      <div>
        <b>Pré-visualização da proposta. Nada foi aplicado ao rascunho.</b>
        <span v-if="focusItem"> Item {{ focusItem.n }} selecionado na conversa.</span>
      </div>
      <span class="sp" />
      <button class="tm-btn small" type="button" @click="emit('exit')"><i class="pi pi-times" aria-hidden="true" /> Sair da pré-visualização</button>
    </div>
    <p class="tm-muted pv-note">Com a proposta do agente por cima. O rascunho em si não mudou.</p>

    <div v-if="result.error || !layout" class="tm-note warn" role="alert"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>Não foi possível desenhar a proposta. As mudanças continuam listadas na conversa.</span></div>
    <div v-else ref="scroller" class="pv-wrap" role="region" tabindex="0" aria-label="Desenho da proposta (role para ver o fluxo inteiro)">
      <svg :viewBox="`0 0 ${layout.width} ${layout.height}`" :width="layout.width" :height="layout.height" role="img" aria-label="Diagrama do fluxo com a proposta do agente" class="pv-svg">
        <defs>
          <marker v-for="(c, k) in COLORS" :id="`pv-arrow-${k}`" :key="k" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="8" markerHeight="8" orient="auto-start-reverse"><path d="M0,0 L10,5 L0,10 z" :fill="c.stroke" /></marker>
        </defs>
        <rect x="0" y="0" :width="layout.width" :height="layout.height" fill="#fff" stroke="#c9d4de" />
        <text :x="15" :y="layout.height / 2" text-anchor="middle" font-size="12" font-weight="700" fill="#43566a" :transform="`rotate(-90 15 ${layout.height / 2})`">{{ layout.pool }}</text>
        <g v-for="lane in layout.lanes" :key="lane.key">
          <rect x="30" :y="lane.y" :width="layout.width - 30" :height="lane.height" fill="none" stroke="#c9d4de" />
          <text :x="45" :y="lane.y + 16" font-size="11" font-weight="700" fill="#43566a">{{ lane.name }}</text>
        </g>

        <g v-for="f in layout.flows" :key="f.id" :opacity="dim(f.id) ? 0.4 : 1">
          <path :d="path(f.points)" fill="none" :stroke="COLORS[flowMark(f.id)].stroke" :stroke-width="flowMark(f.id) === 'none' ? 1.5 : 2.5" :stroke-dasharray="flowMark(f.id) === 'removed' ? '6 4' : undefined" :marker-end="`url(#pv-arrow-${flowMark(f.id)})`" />
          <g v-if="f.labelBox">
            <text v-for="(line, i) in f.labelBox.lines" :key="i" :x="f.labelBox.x + 3" :y="f.labelBox.y + 11 + i * 14" font-size="11" font-weight="600" :fill="COLORS[flowMark(f.id)].text">{{ line }}</text>
          </g>
          <g v-if="flowMark(f.id) !== 'none'" :transform="badgeAt(f.points, CHANGE_TAG[flowMark(f.id) as AiChange].label)">
            <rect :width="badgeW(CHANGE_TAG[flowMark(f.id) as AiChange].label)" height="14" rx="7" :fill="COLORS[flowMark(f.id)].fill" :stroke="COLORS[flowMark(f.id)].stroke" />
            <text :x="badgeW(CHANGE_TAG[flowMark(f.id) as AiChange].label) / 2" y="10.5" text-anchor="middle" font-size="9" font-weight="700" :fill="COLORS[flowMark(f.id)].text">{{ CHANGE_TAG[flowMark(f.id) as AiChange].label.toUpperCase() }}</text>
          </g>
        </g>

        <g v-for="s in layout.shapes" :key="s.key" :opacity="dim(s.key) ? 0.4 : 1">
          <circle v-if="s.type === 'start' || s.type === 'end' || s.type === 'timer'" :cx="s.cx" :cy="s.cy" :r="s.w / 2" :fill="COLORS[markOf(s.key)].fill" :stroke="COLORS[markOf(s.key)].stroke" :stroke-width="s.type === 'end' ? 3.5 : 2" />
          <polygon v-else-if="s.type.endsWith('gateway')" :points="`${s.cx},${s.y} ${s.x + s.w},${s.cy} ${s.cx},${s.y + s.h} ${s.x},${s.cy}`" :fill="COLORS[markOf(s.key)].fill" :stroke="COLORS[markOf(s.key)].stroke" stroke-width="2" />
          <rect v-else :x="s.x" :y="s.y" :width="s.w" :height="s.h" rx="8" :fill="COLORS[markOf(s.key)].fill" :stroke="COLORS[markOf(s.key)].stroke" :stroke-width="markOf(s.key) === 'none' ? 1.5 : 3" :stroke-dasharray="markOf(s.key) === 'removed' ? '6 4' : undefined" />
          <text v-if="s.type === 'service_task' && !(s.key in graph.calls)" :x="s.x + 5" :y="s.y + 15" font-size="14" :fill="COLORS[markOf(s.key)].text" aria-label="Etapa de integração">⚙</text>
          <!-- B14: símbolo de "chamar fluxo" (caixa com sinal de mais, no pé da etapa) e marca de várias instâncias da aprovação por várias pessoas -->
          <g v-if="s.key in graph.calls" class="pv-call" aria-label="Etapa de subprocesso" fill="none" :stroke="COLORS[markOf(s.key)].text" stroke-width="1.3">
            <rect :x="s.cx - 7" :y="s.y + s.h - 18" width="14" height="14" rx="2" fill="#fff" />
            <path :d="`M${s.cx - 4},${s.y + s.h - 11} H${s.cx + 4} M${s.cx},${s.y + s.h - 15} V${s.y + s.h - 7}`" />
          </g>
          <path v-if="s.key in graph.approvals" class="pv-multi" :d="multiPath(s, graph.approvals[s.key].mode)" :aria-label="`Aprovação por várias pessoas, ${graph.approvals[s.key].mode === 'sequential' ? 'em sequência' : 'em paralelo'}`" :stroke="COLORS[markOf(s.key)].text" stroke-width="2" stroke-linecap="round" fill="none" />
          <g v-if="s.type === 'timer'" aria-label="Etapa de espera" :stroke="COLORS[markOf(s.key)].stroke" fill="none">
            <circle :cx="s.cx" :cy="s.cy" :r="s.w / 2 - 4" />
            <path :d="`M${s.cx},${s.cy - 7} V${s.cy} L${s.cx + 5},${s.cy + 3}`" stroke-width="1.5" />
          </g>
          <g v-if="s.type === 'user_task' || s.type === 'service_task'">
            <text v-for="(line, i) in wrap(s.name)" :key="i" :x="s.cx" :y="nameY(s, i, wrap(s.name).length)" text-anchor="middle" font-size="12" font-weight="600" :fill="COLORS[markOf(s.key)].text" :text-decoration="markOf(s.key) === 'removed' ? 'line-through' : undefined">{{ line }}</text>
            <text v-if="graph.renamed[s.key]" :x="s.cx" :y="s.y + s.h + 14" text-anchor="middle" font-size="11" font-style="italic" fill="#43566a">antes: {{ graph.renamed[s.key].length > 22 ? graph.renamed[s.key].slice(0, 21) + '…' : graph.renamed[s.key] }}</text>
            <template v-if="s.type === 'service_task' && s.key in graph.integrations">
              <text v-if="graph.integrations[s.key] === null" class="pv-int-none" :x="s.cx" :y="s.y + s.h + 14 + (graph.renamed[s.key] ? 14 : 0)" text-anchor="middle" font-size="11" font-weight="700" fill="#7a5200">Integração não escolhida</text>
              <text v-else class="pv-int" :x="s.cx" :y="s.y + s.h + 14 + (graph.renamed[s.key] ? 14 : 0)" text-anchor="middle" font-size="10.5" fill="#43566a"><title>Integração: {{ graph.integrations[s.key] }}</title>{{ integrationText(graph.integrations[s.key] as string) }}</text>
            </template>
            <template v-if="graph.calls[s.key]">
              <text v-if="graph.calls[s.key]!.flowName === null" class="pv-call-none" :x="s.cx" :y="below(s)" text-anchor="middle" font-size="11" font-weight="700" fill="#7a5200">Fluxo não escolhido</text>
              <text v-else class="pv-call-text" :x="s.cx" :y="below(s)" text-anchor="middle" font-size="10.5" fill="#43566a"><title>{{ callText(graph.calls[s.key]!) }}</title>{{ callLine(graph.calls[s.key]!.flowName as string) }}</text>
              <text class="pv-call-wait" :x="s.cx" :y="below(s) + 13" text-anchor="middle" font-size="10.5" fill="#43566a">{{ graph.calls[s.key]!.wait ? 'espera terminar' : 'não espera' }}</text>
            </template>
            <text v-if="graph.approvals[s.key]?.proposed" class="pv-multi-text" :x="s.cx" :y="below(s)" text-anchor="middle" font-size="10.5" fill="#43566a">Aprovação por várias pessoas</text>
          </g>
          <g v-else-if="s.label">
            <text v-for="(line, i) in s.label.lines" :key="i" :x="s.label.x + s.label.width / 2" :y="s.label.y + 11 + i * 14" text-anchor="middle" font-size="11" font-weight="600" fill="#1d2b3a">{{ line }}</text>
          </g>
          <g v-if="markOf(s.key) !== 'none'" :transform="`translate(${s.cx - badgeW(CHANGE_TAG[markOf(s.key) as AiChange].label) / 2}, ${s.type === 'timer' ? s.y - 14 : s.y - 9})`">
            <rect :width="badgeW(CHANGE_TAG[markOf(s.key) as AiChange].label)" height="16" rx="8" :fill="COLORS[markOf(s.key)].fill" :stroke="COLORS[markOf(s.key)].stroke" />
            <text :x="badgeW(CHANGE_TAG[markOf(s.key) as AiChange].label) / 2" y="11.5" text-anchor="middle" font-size="10" font-weight="700" :fill="COLORS[markOf(s.key)].text">{{ CHANGE_TAG[markOf(s.key) as AiChange].label.toUpperCase() }}</text>
          </g>
        </g>
      </svg>
    </div>

    <div v-if="focusStage" class="pv-stage-detail" aria-live="polite">
      <b>{{ focusStage.label }}</b>
      <StageProposalDetails :item="focusStage" />
      <ProposalItemDetails :item="focusStage" />
      <p v-if="distinctPending(focusStage).length" class="tm-note warn">Falta decidir: {{ distinctPending(focusStage).join(' ') }}</p>
    </div>
    <div class="ag-leg" role="group" aria-label="Legenda">
      <b>Legenda</b>
      <span><i class="ag-sw new" aria-hidden="true" /> Nova</span>
      <span><i class="ag-sw chg" aria-hidden="true" /> Alterada</span>
      <span><i class="ag-sw del" aria-hidden="true" /> Removida</span>
      <span class="tm-muted">Cada marca também vem escrita no desenho. Itens desmarcados na conversa aparecem esmaecidos.</span>
    </div>
    <div v-if="focusCondition" class="ag-ba" aria-label="Antes e depois da decisão">
      <div class="ag-card before">
        <h3>Antes</h3>
        <p class="tm-muted">Saída de “{{ focusCondition.stageName }}”</p>
        <ul v-if="focusCondition.before.length" class="ag-rule"><li v-for="l in focusCondition.before" :key="l.label + l.toName">{{ l.label || 'Sempre' }} → {{ l.toName }}</li></ul>
        <p v-else class="ag-rule">Sem condição: toda solicitação segue pelo caminho atual.</p>
      </div>
      <div class="ag-card after">
        <h3>Depois (proposta)</h3>
        <p class="tm-muted">Saída de “{{ focusCondition.stageName }}”</p>
        <ul class="ag-rule"><li v-for="l in focusCondition.after" :key="l.label + l.toName">{{ l.label || 'Sempre' }} → {{ l.toName }}</li></ul>
      </div>
    </div>
    <ul class="tm-sr-only" aria-label="Mudanças da proposta no diagrama"><li v-for="line in summary" :key="line">{{ line }}</li></ul>
  </section>
</template>

<style scoped>
.pv { background: #fff; border: 1px solid var(--line); border-radius: 12px; overflow: hidden; }
.pv-stage-detail { padding: 10px 14px; border-top: 1px solid var(--line); font-size: 12px; }
.ag-pv { display: flex; align-items: center; gap: 12px; padding: 10px 14px; border: 1px solid #c7dbee; background: #eef5fb; border-radius: 10px; color: #27465f; font-size: 12.5px; margin: 12px 12px 0; flex-wrap: wrap; }
.ag-pv b { color: #1d3a52; }
.ag-pv .sp { flex: 1; }
.pv-note { margin: 8px 14px 0; font-size: 12px; }
.pv-wrap { padding: 6px 10px 0; overflow: auto; max-height: max(320px, calc(100vh - 380px)); }
.pv-wrap:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: -2px; }
.pv-svg { display: block; max-width: 100%; height: auto; font-family: Inter, Arial, sans-serif; }
.ag-leg { display: flex; gap: 16px; flex-wrap: wrap; padding: 10px 14px; font-size: 11.5px; color: #43566a; border-top: 1px solid var(--line); background: #fafcfd; align-items: center; }
.ag-leg span { display: inline-flex; gap: 6px; align-items: center; }
.ag-ba { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; padding: 14px; background: #fff; border-top: 1px solid var(--line); }
@media (max-width: 760px) { .ag-ba { grid-template-columns: 1fr; } }
.ag-card { border: 1px solid var(--line); border-radius: 12px; padding: 14px; display: grid; gap: 8px; background: #fff; align-content: start; }
.ag-card h3 { margin: 0; font-size: 12px; color: #43566a; letter-spacing: 0.03em; text-transform: uppercase; }
.ag-card p { margin: 0; font-size: 12px; }
.ag-card.after { border-color: #1f8a4c; background: #f6fcf8; }
.ag-card.before { background: #fafbfc; }
.ag-rule { margin: 0; padding-left: 18px; font-size: 13px; line-height: 1.6; color: #1d2b3a; }
.ag-sw { display: inline-block; width: 22px; height: 12px; border-radius: 3px; border: 2px solid; }
.ag-sw.new { border-color: #1f8a4c; background: #e1f4e8; }
.ag-sw.chg { border-color: #b9770e; background: #fff1d6; }
.ag-sw.del { border-color: #c0392b; background: #fde4e4; border-style: dashed; }
</style>
