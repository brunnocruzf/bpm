<script setup lang="ts">
/**
 * Devolver a solicitação a uma etapa já concluída (M09, protótipo onda-4 board 02). A lista e o motivo de cada etapa
 * indisponível vêm do servidor, que também decide a devolução; a etapa reabre com as respostas anteriores.
 */
import { computed, nextTick, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import { api, ApiError, newId } from '@/api/http'
import type { ReturnTarget, TaskSummary } from '@/api/types'
import { useNotify } from '@/composables/notify'
import { fmtDateTime } from '@/composables/format'

const props = defineProps<{ task: Pick<TaskSummary, 'id' | 'instance'> }>()
const visible = defineModel<boolean>('visible', { required: true })
/** stageName vazio: a devolução foi recusada e a tarefa precisa ser recarregada */
const emit = defineEmits<{ done: [stageName: string] }>()
const notify = useNotify()

const MIN = 10
const MAX = 500
const targets = ref<ReturnTarget[] | null>(null)
const stageKey = ref('')
const reason = ref('')
const sending = ref(false)
const errors = ref<Record<string, string>>({})
const optsEl = ref<HTMLElement>()
// mesma chave enquanto o diálogo estiver aberto: repetir o envio não devolve duas vezes
let idempotencyKey = newId()

const length = computed(() => reason.value.trim().length)
const selected = computed(() => targets.value?.find((t) => t.stageKey === stageKey.value && t.available) ?? null)
const canSend = computed(() => !!selected.value && length.value >= MIN && length.value <= MAX && !sending.value)

function caption(t: ReturnTarget) {
  if (!t.available) return t.unavailableText ?? ''
  const done = `Concluída${t.completedByName ? ` por ${t.completedByName}` : ''}${t.completedAt ? ` em ${fmtDateTime(t.completedAt)}` : ''}`
  return `${done} · ${t.reopensTo ? `reabre para ${t.reopensTo.name}` : `reabre para o grupo ${t.groupName}`}`
}

async function loadTargets() {
  targets.value = (await api<{ data: ReturnTarget[] }>(`/tasks/${props.task.id}/return-targets`)).data
  if (!selected.value) stageKey.value = targets.value.find((t) => t.available)?.stageKey ?? ''
}

watch(visible, async (open) => {
  if (!open) return
  stageKey.value = ''
  reason.value = ''
  errors.value = {}
  targets.value = null
  idempotencyKey = newId()
  try {
    await loadTargets()
    // foco na etapa já escolhida: o Dialog usa o [autofocus] ao terminar de abrir; se a lista chegar depois, foca aqui
    await nextTick()
    optsEl.value?.querySelector<HTMLInputElement>('input:checked')?.focus()
  } catch (e) {
    visible.value = false
    notify.error(e, 'Não foi possível devolver')
  }
}, { immediate: true })

async function submit() {
  if (!canSend.value) return
  const target = selected.value!
  sending.value = true
  errors.value = {}
  try {
    await api(`/tasks/${props.task.id}/return`, { method: 'POST', idempotencyKey, body: { targetStageKey: target.stageKey, reason: reason.value.trim() } })
    visible.value = false
    emit('done', target.stageName)
  } catch (e) {
    idempotencyKey = newId()
    if (e instanceof ApiError && e.status === 422) {
      errors.value = Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0] ?? '']))
    } else if (e instanceof ApiError && e.code === 'task_return_unavailable') {
      // a etapa ficou indisponível depois que a lista foi aberta: mostra o porquê e atualiza as opções
      errors.value = { targetStageKey: e.message }
      await loadTargets().catch(() => undefined)
    } else {
      visible.value = false
      notify.error(e, 'Não foi possível devolver')
      emit('done', '')
    }
  } finally {
    sending.value = false
  }
}
</script>

<template>
  <Dialog v-model:visible="visible" modal :header="`Devolver a solicitação ${task.instance?.number ?? ''}?`" :style="{ width: 'min(640px, 96vw)' }">
    <p class="o4-p">A solicitação volta para uma etapa já concluída, que é reaberta com as respostas anteriores preenchidas. Nada do que foi registrado é apagado.</p>
    <div class="tm-field">
      <label id="return-stage-label">Para qual etapa? *</label>
      <div v-if="!targets" class="tm-hint">Carregando…</div>
      <div v-else-if="!targets.length" class="tm-note" style="margin:0"><i class="pi pi-info-circle" aria-hidden="true" /><span>Ainda não há etapa concluída para onde devolver.</span></div>
      <div v-else ref="optsEl" class="o4-opts" role="radiogroup" aria-labelledby="return-stage-label">
        <label v-for="t in targets" :key="t.stageKey" class="o4-opt" :class="{ sel: t.available && stageKey === t.stageKey, off: !t.available }">
          <input v-model="stageKey" type="radio" name="return-stage" :value="t.stageKey" :disabled="!t.available" :autofocus="t.stageKey === stageKey" />
          <div><b>{{ t.stageName }}</b><small>{{ caption(t) }}</small></div>
        </label>
      </div>
      <div v-if="errors.targetStageKey" class="tm-hint err" role="alert">{{ errors.targetStageKey }}</div>
    </div>
    <div class="tm-field">
      <label for="return-why">Motivo da devolução *</label>
      <textarea id="return-why" v-model="reason" rows="3" :maxlength="MAX" aria-describedby="return-why-hint" />
      <div id="return-why-hint" class="tm-hint counter"><span>De {{ MIN }} a {{ MAX }} caracteres. Aparece na linha do tempo e vai a quem receber a tarefa.</span><span>{{ length }}/{{ MAX }}</span></div>
      <div v-if="errors.reason" class="tm-hint err" role="alert">{{ errors.reason }}</div>
    </div>
    <div v-if="selected?.reopensTo && selected.groupName" class="o4-note"><i class="pi pi-info-circle" aria-hidden="true" /><div>Se a conta de {{ selected.reopensTo.name }} for desativada ou retirada do grupo {{ selected.groupName }}, a tarefa vai para o grupo {{ selected.groupName }}.</div></div>
    <template #footer>
      <button class="tm-btn" @click="visible = false">Voltar</button>
      <button class="tm-btn primary" :disabled="!canSend" @click="submit"><span v-if="sending" class="tm-spinner small" aria-hidden="true" /><i v-else class="pi pi-reply" aria-hidden="true" /> Devolver</button>
    </template>
  </Dialog>
</template>

<style scoped>
.err { color: var(--red); }
</style>
