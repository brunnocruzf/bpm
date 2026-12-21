<script setup lang="ts">
/**
 * Visão de comparação de revisões (ou rascunho):
 * - Seletores Base e Comparar com
 * - Resumo com contagens por tipo de mudança
 * - Dois diagramas lado a lado (NavigatedViewer) com destaque por tipo
 * - Lista textual equivalente por elemento + tabela antes/depois de textos
 * - Mensagem "Diagrama reorganizado (sem alterações nos elementos ou textos)" quando layoutOnly = true
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { diagramTextRenderer, diagramThemeModule } from '../diagram/theme'
import { docTranslateModule } from './docBpmnModule'
import { flowDocApi } from '@/api/flowDoc'
import { errorMessage } from '@/api/http'
import type { DocDiff, DocDiffElementChange, DocRevision } from './types'

const props = defineProps<{
  flowKey: string
  revisions: DocRevision[]
  canSeeDraft: boolean
  initialFrom: string
  initialTo: string
}>()

const emit = defineEmits<{ back: [] }>()

const fromToken = ref(props.initialFrom)
const toToken = ref(props.initialTo)
const loading = ref(false)
const error = ref<string | null>(null)
const diff = ref<DocDiff | null>(null)

const leftEl = ref<HTMLElement>()
const rightEl = ref<HTMLElement>()
let leftViewer: any = null
let rightViewer: any = null

const sideOptions = computed(() => {
  const opts: { value: string; label: string }[] = []
  if (props.canSeeDraft) opts.push({ value: 'draft', label: 'Rascunho atual' })
  for (const r of props.revisions) {
    const tag = r.status === 'current' ? 'vigente' : r.status === 'pending' ? 'em revisão' : r.status === 'returned' ? 'devolvida' : r.status === 'withdrawn' ? 'retirada' : 'substituída'
    opts.push({ value: String(r.number), label: `Rev. ${r.number} · ${tag}` })
  }
  return opts
})

const CHANGE_META: Record<DocDiffElementChange, { label: string; tone: string }> = {
  added: { label: 'Adicionado', tone: 'green' },
  removed: { label: 'Removido', tone: 'red' },
  renamed: { label: 'Renomeado', tone: 'amber' },
  retyped: { label: 'Tipo trocado', tone: 'violet' },
  linked: { label: 'Ligação nova', tone: 'blue' },
}

const counts = computed(() => {
  const els = diff.value?.elements ?? []
  const by = (k: DocDiffElementChange) => els.filter((e) => e.change === k).length
  return {
    added: by('added'),
    removed: by('removed'),
    renamed: by('renamed'),
    retyped: by('retyped'),
    linked: by('linked'),
    docs: diff.value?.docs.length ?? 0,
  }
})

function destroyViewers() {
  leftViewer?.destroy()
  rightViewer?.destroy()
  leftViewer = rightViewer = null
}

/** Só a última consulta vale: trocar Base ou Comparar com rápido não pode deixar um resultado velho na tela. */
let loadSeq = 0

async function renderSideDiagrams(token: number) {
  destroyViewers()
  if (!diff.value || diff.value.layoutOnly) return
  await nextTick()
  if (token !== loadSeq || !leftEl.value || !rightEl.value) return

  try {
    const Viewer = (await import('bpmn-js/lib/NavigatedViewer')).default

    const mount = async (container: HTMLElement, xml: string | undefined, side: 'left' | 'right') => {
      if (!xml) return null
      const v = new Viewer({
        container,
        additionalModules: [diagramThemeModule, docTranslateModule],
        textRenderer: diagramTextRenderer,
      })
      await v.importXML(xml)
      if (token !== loadSeq) { v.destroy(); return null }
      const canvas = v.get('canvas')
      const reg = v.get('elementRegistry')
      try { canvas.zoom('fit-viewport', 'auto') } catch { /* ignore */ }
      for (const el of diff.value?.elements ?? []) {
        if (!reg.get(el.elementId)) continue
        if (side === 'left' && el.change === 'removed') canvas.addMarker(el.elementId, 'cmp-removed')
        if (side === 'right' && el.change !== 'removed') canvas.addMarker(el.elementId, `cmp-${el.change}`)
      }
      return v
    }

    leftViewer = await mount(leftEl.value, diff.value.from.xml, 'left')
    rightViewer = await mount(rightEl.value, diff.value.to.xml, 'right')
  } catch { /* fallback silencioso: lista textual continua acessível */ }
}

async function loadCompare() {
  if (!fromToken.value || !toToken.value) return
  const mine = ++loadSeq
  loading.value = true
  error.value = null
  try {
    const res = await flowDocApi.compare(props.flowKey, fromToken.value, toToken.value)
    if (mine !== loadSeq) return
    diff.value = res
  } catch (e) {
    if (mine !== loadSeq) return
    diff.value = null
    error.value = errorMessage(e)
    return
  } finally {
    if (mine === loadSeq) loading.value = false
  }
  // Os painéis dos diagramas só existem depois que `loading` volta a falso: desenhar antes deixava os dois lados em branco.
  await renderSideDiagrams(mine)
}

watch([fromToken, toToken], () => void loadCompare())
onMounted(() => void loadCompare())
onBeforeUnmount(() => { loadSeq++; destroyViewers() })
</script>

<template>
  <div class="dx-cmp">
    <div class="dx-cmp-head">
      <button type="button" class="tm-btn" @click="emit('back')">
        <i class="pi pi-arrow-left" aria-hidden="true" /> Voltar às revisões
      </button>
      <div>
        <h2>Comparar revisões</h2>
        <div class="tm-hint">Elementos adicionados, removidos, renomeados, tipo trocado e ligações, com antes e depois dos textos.</div>
      </div>
    </div>

    <div class="dx-cmp-pick tm-panel">
      <div class="tm-field">
        <label for="cmp-from">Base</label>
        <select id="cmp-from" v-model="fromToken">
          <option v-for="o in sideOptions" :key="o.value" :value="o.value">{{ o.label }}</option>
        </select>
      </div>
      <span class="dx-cmp-arrow" aria-hidden="true"><i class="pi pi-arrow-right" /></span>
      <div class="tm-field">
        <label for="cmp-to">Comparar com</label>
        <select id="cmp-to" v-model="toToken">
          <option v-for="o in sideOptions" :key="o.value" :value="o.value">{{ o.label }}</option>
        </select>
      </div>
    </div>

    <div v-if="loading" class="tm-panel" style="padding:24px;text-align:center" role="status">Comparando versões…</div>
    <div v-else-if="error" class="tm-note err" role="alert">{{ error }}</div>

    <template v-else-if="diff">
      <div v-if="diff.layoutOnly" class="tm-panel">
        <div class="tm-empty" role="status">
          <div class="tm-empty-icon"><i class="pi pi-arrows-alt" aria-hidden="true" /></div>
          <strong>Diagrama reorganizado (sem alterações nos elementos ou textos)</strong>
          <span>Apenas posições ou roteamento visual mudaram entre estas duas versões.</span>
        </div>
      </div>

      <template v-else>
        <div class="dx-cmp-sum" role="status">
          <span class="tm-pill green"><b>{{ counts.added }}</b> adicionado(s)</span>
          <span class="tm-pill red"><b>{{ counts.removed }}</b> removido(s)</span>
          <span class="tm-pill amber"><b>{{ counts.renamed }}</b> renomeado(s)</span>
          <span class="tm-pill violet"><b>{{ counts.retyped }}</b> tipo trocado</span>
          <span class="tm-pill blue"><b>{{ counts.linked }}</b> ligação(ões) nova(s)</span>
          <span class="tm-pill neutral"><b>{{ counts.docs }}</b> campo(s) de texto alterado(s)</span>
        </div>

        <section class="tm-panel">
          <div class="tm-panel-head">
            <div>
              <div class="tm-panel-title">Diagramas lado a lado</div>
              <div class="tm-panel-caption">Contorno colorido destaca o que mudou; a lista abaixo traz o equivalente em texto.</div>
            </div>
          </div>
          <div class="dx-cmp-pair">
            <div class="dx-cmp-pane">
              <div class="dx-cmp-pane-h">Base ({{ sideOptions.find((o) => o.value === fromToken)?.label ?? fromToken }})</div>
              <div ref="leftEl" class="dx-cmp-canvas" aria-label="Diagrama da versão base" />
            </div>
            <div class="dx-cmp-pane">
              <div class="dx-cmp-pane-h">Comparado ({{ sideOptions.find((o) => o.value === toToken)?.label ?? toToken }})</div>
              <div ref="rightEl" class="dx-cmp-canvas" aria-label="Diagrama da versão comparada" />
            </div>
          </div>
        </section>

        <section class="tm-panel">
          <div class="tm-panel-head">
            <div class="tm-panel-title">Alterações nos elementos ({{ diff.elements.length }})</div>
          </div>
          <div v-if="!diff.elements.length" class="tm-panel-body tm-muted">Nenhuma mudança estrutural nos elementos.</div>
          <div v-else class="tm-table-wrap" style="border:0;border-radius:0">
            <table class="tm-table">
              <thead><tr><th>Mudança</th><th>Elemento</th><th>Tipo</th></tr></thead>
              <tbody>
                <tr v-for="(el, i) in diff.elements" :key="`${el.elementId}-${i}`">
                  <td><span class="tm-pill" :class="CHANGE_META[el.change].tone">{{ CHANGE_META[el.change].label }}</span></td>
                  <td>
                    <b>{{ el.name }}</b>
                    <div v-if="el.was" class="tm-muted" style="font-size:11px">antes: {{ el.was }}</div>
                  </td>
                  <td>{{ el.type }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <section class="tm-panel">
          <div class="tm-panel-head">
            <div class="tm-panel-title">Textos da documentação ({{ diff.docs.length }})</div>
          </div>
          <div v-if="!diff.docs.length" class="tm-panel-body tm-muted">Nenhuma alteração nos textos da documentação.</div>
          <div v-else class="tm-panel-body dx-difftext">
            <div v-for="(d, i) in diff.docs" :key="`${d.field}-${i}`" class="dx-dt">
              <div class="dx-dt-where">
                {{ d.scope === 'element' ? `${d.elementName || d.elementId} · ${d.label}` : `Documentação do fluxo · ${d.label}` }}
              </div>
              <div class="dx-dt-grid">
                <div class="bef"><span>Antes</span><p>{{ d.before || '—' }}</p></div>
                <div class="aft"><span>Depois</span><p>{{ d.after || '—' }}</p></div>
              </div>
            </div>
          </div>
        </section>
      </template>
    </template>
  </div>
</template>

<style scoped>
.dx-cmp { display: grid; gap: 14px; }
.dx-cmp-head { display: flex; align-items: flex-start; gap: 12px; flex-wrap: wrap; }
.dx-cmp-head h2 { margin: 0 0 2px; font-size: 18px; color: #1f2d3b; }
.dx-cmp-pick { display: flex; align-items: flex-end; gap: 12px; padding: 12px 14px; flex-wrap: wrap; }
.dx-cmp-pick .tm-field { flex: 1 1 220px; margin: 0; }
.dx-cmp-pick label { display: block; font-size: 11.5px; font-weight: 650; color: #526677; margin-bottom: 4px; }
.dx-cmp-pick select { width: 100%; font: inherit; font-size: 13px; padding: 7px 10px; border: 1px solid #c4d1dc; border-radius: 7px; }
.dx-cmp-arrow { padding-bottom: 9px; color: #6b7a8a; }
.dx-cmp-sum { display: flex; flex-wrap: wrap; gap: 8px; }
.dx-cmp-pair { display: grid; grid-template-columns: 1fr 1fr; gap: 1px; background: #e4eaf0; }
@media (max-width: 899px) { .dx-cmp-pair { grid-template-columns: 1fr; } }
.dx-cmp-pane { background: #fbfcfd; display: flex; flex-direction: column; }
.dx-cmp-pane-h { padding: 8px 12px; font-size: 11.5px; font-weight: 700; color: #44566a; background: #f6f8fa; border-bottom: 1px solid #edf1f4; }
.dx-cmp-canvas { height: 320px; position: relative; }
.dx-difftext { display: grid; gap: 12px; }
.dx-dt-where { font-size: 12px; font-weight: 700; color: #344659; margin-bottom: 5px; }
.dx-dt-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
@media (max-width: 640px) { .dx-dt-grid { grid-template-columns: 1fr; } }
.dx-dt-grid > div { padding: 8px 10px; border-radius: 7px; border: 1px solid #e4eaf0; font-size: 12.5px; }
.dx-dt-grid .bef { background: #fff7f7; border-color: #f3d5d5; }
.dx-dt-grid .aft { background: #f2fbf6; border-color: #cdebd9; }
.dx-dt-grid span { display: block; font-size: 10px; font-weight: 700; text-transform: uppercase; color: #5d6d7e; margin-bottom: 3px; }
.dx-dt-grid p { margin: 0; white-space: pre-line; line-height: 1.45; }

:deep(.cmp-added .djs-visual > :nth-child(1)) { stroke: #1b6b47 !important; stroke-width: 2.8px !important; }
:deep(.cmp-removed .djs-visual > :nth-child(1)) { stroke: #b54545 !important; stroke-dasharray: 5 4 !important; stroke-width: 2.5px !important; }
:deep(.cmp-renamed .djs-visual > :nth-child(1)) { stroke: #a86513 !important; stroke-width: 2.8px !important; }
:deep(.cmp-retyped .djs-visual > :nth-child(1)) { stroke: #6b4bc4 !important; stroke-width: 2.8px !important; }
:deep(.cmp-linked .djs-visual > :nth-child(1)) { stroke: #2b6cb0 !important; stroke-width: 2.8px !important; }
</style>
