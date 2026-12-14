<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import { useSession } from '@/stores/session'
import { areaApi, classifyAreaError, flowStates, OTHER_AREA, OTHER_OPTION_LABEL, type AreaDeleteResult, type AreaFlow } from './areaApi'

/** "Excluir a área {nome}?": sem fluxos, com fluxos e destino obrigatório, conflito (409) e falha. Nada é apagado: só muda o rótulo. */
const props = defineProps<{ area: string }>()
const visible = defineModel<boolean>('visible', { required: true })
const emit = defineEmits<{ done: [result: AreaDeleteResult & { area: string }]; closed: [] }>()
const session = useSession()

const flows = ref<AreaFlow[]>([])
const snapshot = ref('')
const loading = ref(false)
const loadFailed = ref(false)
const destination = ref('')
const submitting = ref(false)
type Notice = { kind: 'conflict'; text: string; names: string[]; count: number } | { kind: 'failed'; message: string; correlationId?: string } | { kind: 'rejected'; message: string }
const notice = ref<Notice | null>(null)

const others = computed(() => (session.meta?.categories ?? []).filter((c) => c !== OTHER_AREA && c !== props.area))
const count = computed(() => flows.value.length)
const needsDestination = computed(() => count.value > 0)
const destinationLabel = computed(() => (destination.value === OTHER_AREA ? 'Outros' : destination.value))
const canSubmit = computed(() => !!snapshot.value && !submitting.value && !loading.value && !loadFailed.value && (!needsDestination.value || !!destination.value))
const failed = computed(() => notice.value?.kind === 'failed')
const submitLabel = computed(() => (submitting.value ? 'Excluindo…' : failed.value ? 'Tentar de novo' : needsDestination.value ? 'Excluir área e mover fluxos' : 'Excluir área'))

async function load() {
  loading.value = true
  loadFailed.value = false
  snapshot.value = ''
  try {
    const result = await areaApi.flows(props.area)
    flows.value = result.data
    snapshot.value = result.snapshot
  } catch {
    loadFailed.value = true
  } finally { loading.value = false }
}
watch(visible, (v) => {
  if (!v) return
  flows.value = []; destination.value = ''; notice.value = null; submitting.value = false
  void load()
}, { immediate: true })

async function submit() {
  if (!canSubmit.value) return
  submitting.value = true
  notice.value = null
  try {
    const res = await areaApi.remove(props.area, needsDestination.value ? destination.value : null, snapshot.value)
    emit('done', { ...res, area: props.area, destination: res.destination ?? (needsDestination.value ? destination.value : null) })
  } catch (e) {
    const f = classifyAreaError(e)
    if (f.kind === 'conflict') {
      // a área ganhou fluxo enquanto a janela estava aberta: nada foi excluído, o destino é limpo e o botão volta a ficar desabilitado
      const known = new Set(flows.value.map((x) => x.key))
      const next = f.flows.map((x) => ({ ...x, isNew: !known.has(x.key) }))
      const added = next.filter((x) => x.isNew).map((x) => x.name)
      flows.value = next
      snapshot.value = f.snapshot
      destination.value = ''
      const n = f.counts?.total ?? next.length
      notice.value = { kind: 'conflict', text: '', names: added, count: n }
      // o fluxo novo pode ficar no fim da lista rolável: leva-o à vista
      void nextTick(() => document.querySelector<HTMLElement>('.ar-flow.new')?.scrollIntoView?.({ block: 'nearest' }))
    } else if (f.kind === 'rejected') notice.value = { kind: 'rejected', message: f.message }
    else notice.value = { kind: 'failed', message: f.message, correlationId: f.correlationId }
  } finally { submitting.value = false }
}

const sumText = computed(() => {
  if (!destination.value) return ''
  const n = count.value
  const base = `Os ${n} fluxos passam a aparecer em ${destinationLabel.value}. Solicitações, versões e histórico não mudam. Quem está editando um rascunho não perde nada.`
  return destination.value === OTHER_AREA ? `${base} Outros reúne os fluxos sem área e não aparece no menu.` : base
})
const addedText = (names: string[]) => (names.length ? `Alguém acrescentou ${names.map((n) => `“${n}”`).join(', ')} enquanto você decidia.` : 'A lista mudou enquanto você decidia.')
</script>

<template>
  <Dialog v-model:visible="visible" modal :closable="!submitting" :close-on-escape="!submitting" :draggable="false" class="ar-dialog" :style="{ width: 'min(560px, 96vw)' }" :aria-labelledby="'ar-del-title'" @after-hide="emit('closed')">
    <template #header><h2 id="ar-del-title" class="p-dialog-title">Excluir a área {{ area }}?</h2></template>
    <div class="ar-dbody" data-testid="delete-area-body">
      <p v-if="loading" class="tm-muted" role="status">Carregando os fluxos da área…</p>
      <div v-else-if="loadFailed" class="ar-note err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><div><b>Não foi possível ler os fluxos da área.</b> Nada foi alterado. <button type="button" class="tm-link-btn" @click="load">Tentar de novo</button></div></div>
      <template v-else>
        <div v-if="notice?.kind === 'conflict'" class="ar-note warn" role="status" data-testid="area-conflict"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><div><b>Agora há {{ notice.count }} fluxos nesta área.</b> {{ addedText(notice.names) }} Nada foi excluído. Escolha o destino de novo.</div></div>
        <div v-else-if="notice?.kind === 'failed'" class="ar-note err" role="alert" data-testid="area-failed"><i class="pi pi-times-circle" aria-hidden="true" /><div><b>Não foi possível excluir a área.</b> Nada foi alterado: a área continua no menu e {{ count ? `os ${count} fluxos seguem onde estavam` : 'nenhum fluxo mudou' }}. Tente de novo; se persistir, informe o código de correlação ao suporte.<template v-if="notice.correlationId"> <code>{{ notice.correlationId }}</code></template></div></div>
        <div v-else-if="notice?.kind === 'rejected'" class="ar-note err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><div><b>Não foi possível excluir.</b> {{ notice.message }}</div></div>

        <template v-if="!count">
          <p>Não há fluxos nesta área.</p>
          <p class="ar-sum">A área é só um rótulo do catálogo. Excluir não muda quem vê ou executa nada.</p>
        </template>
        <template v-else>
          <p v-if="!notice || notice.kind !== 'conflict'">Esta área tem <b>{{ count === 1 ? '1 fluxo' : `${count} fluxos` }}</b>. Escolha para onde {{ count === 1 ? 'ele vai' : 'eles vão' }}: só muda o rótulo de área, nada é apagado.</p>
          <div class="ar-flows" role="list" :aria-label="`Fluxos da área ${area}`">
            <div v-for="f in flows" :key="f.key" class="ar-flow" :class="{ new: f.isNew }" role="listitem">
              <span class="ico"><i class="pi pi-sitemap" /></span>
              <b>{{ f.name }}</b>
              <template v-for="s in flowStates(f)" :key="s.label"><span class="tm-pill" :class="s.tone">{{ s.label }}</span><span v-if="s.note" class="tm-muted" style="font-size:11px">{{ s.note }}</span></template>
              <span v-if="f.isNew" class="ar-new">Novo</span>
            </div>
          </div>
          <div class="tm-field">
            <label for="ar-dest">Mover {{ count === 1 ? 'o fluxo' : `os ${count} fluxos` }} para… <span class="tm-req">*</span></label>
            <select id="ar-dest" v-model="destination" class="ar-dest" :disabled="submitting" autofocus>
              <option value="" disabled>Escolha o destino</option>
              <option v-for="c in others" :key="c" :value="c">{{ c }}</option>
              <option disabled>──────────</option>
              <option :value="OTHER_AREA">{{ OTHER_OPTION_LABEL }}</option>
            </select>
          </div>
          <p v-if="sumText" class="ar-sum" data-testid="area-summary">{{ sumText.replace('Os 1 fluxos passam', 'O fluxo passa') }}</p>
          <p v-else class="tm-muted" style="font-size:12px;margin:0">Tudo acontece de uma vez: se algo falhar, nada muda.</p>
        </template>
      </template>
    </div>
    <template #footer>
      <button type="button" class="tm-btn" :disabled="submitting" @click="visible = false">Cancelar</button>
      <button type="button" class="tm-btn primary ar-danger" :disabled="!canSubmit" :aria-disabled="!canSubmit" data-testid="area-confirm" @click="submit"><i class="pi pi-trash" aria-hidden="true" /> {{ submitLabel }}</button>
    </template>
  </Dialog>
</template>
