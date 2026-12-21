<script setup lang="ts">
/** Painel de validação do rascunho: bloqueios clicáveis, avisos e documentação de elementos removidos (órfãs). */
import { computed } from 'vue'
import { useNotify } from '@/composables/notify'
import { fmtDayNum } from '@/composables/format'
import { findingText } from './docFindings'
import type { DocValidation, Finding, Orphan } from './types'

const props = defineProps<{
  validation: DocValidation | null
  orphans: Orphan[]
  editable: boolean
  embedded?: boolean
}>()

const emit = defineEmits<{
  back: []
  jump: [finding: Finding]
  discardOrphan: [elementId: string]
}>()

const notify = useNotify()
const blockers = computed(() => props.validation?.blockers ?? [])
const warnings = computed(() => props.validation?.warnings ?? [])

async function copyOrphan(o: Orphan) {
  const parts = [o.name, o.element.description, o.element.rules, o.element.notes].filter(Boolean).join('\n\n')
  try {
    await navigator.clipboard.writeText(parts || o.name)
    notify.success('Texto copiado para a área de transferência.')
  } catch {
    notify.warn('Não foi possível copiar automaticamente.')
  }
}
</script>

<template>
  <component
    :is="embedded ? 'div' : 'aside'"
    :class="embedded ? 'dx-panel-slot' : 'dg-inspector dx-side'"
    :aria-label="embedded ? undefined : 'Validação do documento'"
  >
    <div class="dx-sidehead">
      <div class="ins-kind">
        <span class="ins-chip doc"><i class="pi pi-check-square" aria-hidden="true" /> Validação</span>
        <button v-if="!embedded" type="button" class="tm-link-btn" @click="emit('back')">
          <i class="pi pi-arrow-left" aria-hidden="true" /> Documentação do fluxo
        </button>
      </div>
      <p class="tm-hint" style="margin:8px 0 0">
        Você pode salvar e continuar editando. Só <b>fechar a revisão</b> é bloqueado pelos itens abaixo.
      </p>
    </div>

    <div class="ins-body dx-vbody">
      <section>
        <h4 class="dx-vh bad">
          <i class="pi pi-ban" aria-hidden="true" />
          Bloqueios para fechar revisão
          <span class="tm-tab-count red">{{ blockers.length }}</span>
        </h4>
        <p v-if="!blockers.length" class="dx-vok">
          <i class="pi pi-check-circle" aria-hidden="true" /> Nenhum bloqueio.
        </p>
        <ul v-else class="dx-vlist">
          <li v-for="(b, idx) in blockers" :key="`${b.code}-${idx}`" class="dx-vitem bad">
            <span class="dx-vi bad"><i class="pi pi-times-circle" aria-hidden="true" /></span>
            <span>{{ findingText(b) }}</span>
            <button type="button" class="tm-link-btn" @click="emit('jump', b)">Corrigir</button>
          </li>
        </ul>
      </section>

      <section>
        <h4 class="dx-vh warn">
          <i class="pi pi-exclamation-triangle" aria-hidden="true" />
          Avisos
          <span class="tm-tab-count">{{ warnings.length }}</span>
        </h4>
        <p v-if="!warnings.length" class="dx-vok">Nenhum aviso.</p>
        <ul v-else class="dx-vlist">
          <li v-for="(w, idx) in warnings" :key="`${w.code}-${idx}`" class="dx-vitem warn">
            <span class="dx-vi warn"><i class="pi pi-exclamation-triangle" aria-hidden="true" /></span>
            <span>{{ findingText(w) }}</span>
            <button v-if="w.elementId && w.code !== 'doc_orphan'" type="button" class="tm-link-btn" @click="emit('jump', w)">Corrigir</button>
          </li>
        </ul>
        <p class="tm-hint" style="margin:6px 0 0">Avisos ajudam a revisar a qualidade, mas não impedem fechar a revisão.</p>
      </section>

      <section v-if="orphans.length">
        <h4 class="dx-vh">
          <i class="pi pi-trash" aria-hidden="true" /> Documentação de elementos removidos ({{ orphans.length }})
        </h4>
        <div class="dx-orph-list">
          <div v-for="o in orphans" :key="o.elementId" class="dx-orph">
            <div class="dx-orph-main">
              <b>{{ o.name || o.elementId }}</b>
              <small>Removido em {{ fmtDayNum(o.removedAt) }}</small>
              <p v-if="o.element.description">{{ o.element.description }}</p>
            </div>
            <div class="acts">
              <button type="button" class="tm-btn small" @click="copyOrphan(o)">
                <i class="pi pi-copy" aria-hidden="true" /> Copiar
              </button>
              <button v-if="editable" type="button" class="tm-btn small danger-outline" @click="emit('discardOrphan', o.elementId)">
                <i class="pi pi-trash" aria-hidden="true" /> Descartar
              </button>
            </div>
          </div>
        </div>
        <p class="tm-hint">Apagada em definitivo só ao fechar a revisão.</p>
      </section>
    </div>
  </component>
</template>

<style scoped>
.dx-panel-slot { display: flex; flex-direction: column; flex: 1 1 auto; min-height: 0; }
.dx-sidehead { padding: 12px 14px; border-bottom: 1px solid #edf1f4; flex: none; }
.ins-chip.doc { background: var(--brand-soft); color: var(--brand-ink); }
.dx-vbody { gap: 14px; grid-auto-rows: max-content; }
.dx-vh { display: flex; align-items: center; gap: 6px; font-size: 11.5px; font-weight: 750; color: #36495c; margin: 0 0 8px; }
.dx-vh.bad { color: var(--red); }
.dx-vh.warn { color: var(--amber); }
.tm-tab-count.red { background: var(--red-soft); color: var(--red); }
.dx-vlist { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; }
.dx-vlist li { display: flex; gap: 8px; align-items: flex-start; padding: 8px 9px; border: 1px solid var(--line); border-radius: 8px; background: #fff; font-size: 11.5px; line-height: 1.4; color: #26384a; }
.dx-vlist li > span:nth-child(2) { flex: 1; min-width: 0; }
.dx-vlist .tm-link-btn { flex: 0 0 auto; font-size: 11.5px; }
.dx-vi.bad { color: var(--red); }
.dx-vi.warn { color: var(--amber); }
.dx-vok { margin: 0; font-size: 12px; color: var(--green); font-weight: 600; display: flex; align-items: center; gap: 6px; }
.dx-orph-list { display: grid; gap: 6px; }
.dx-orph { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 8px; padding: 8px 10px; border: 1px solid var(--line); border-radius: 8px; background: #fff; font-size: 11.5px; }
.dx-orph-main { flex: 1 1 180px; min-width: 0; }
.dx-orph-main b { display: block; color: #22313f; }
.dx-orph-main small { display: block; color: var(--muted); font-size: 10.5px; }
.dx-orph-main p { margin: 4px 0 0; color: #344659; line-height: 1.4; }
.acts { display: flex; gap: 6px; }
</style>
