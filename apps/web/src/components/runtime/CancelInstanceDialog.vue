<script setup lang="ts">
/**
 * Cancelar a solicitação (N01, protótipo onda-1 telas 02 e 03): motivo obrigatório de 10 a 500 caracteres e, quando
 * a solicitação já gravou dados em sistema externo (API), confirmação explícita de que nada é desfeito lá.
 */
import { computed, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import { api, ApiError, newId } from '@/api/http'
import type { CancelInfo, CancelResult, InstanceDetail } from '@/api/types'
import { useNotify } from '@/composables/notify'

const props = defineProps<{ instance: InstanceDetail }>()
const visible = defineModel<boolean>('visible', { required: true })
const emit = defineEmits<{ done: [result: CancelResult] }>()
const notify = useNotify()

const MIN = 10
const MAX = 500
const reason = ref('')
const understood = ref(false)
const sending = ref(false)
const error = ref<string | null>(null)
/** a API pode descobrir integrações que o detalhe ainda não mostrava (409 integrations_confirmation_required) */
const integrations = ref<CancelInfo['completedIntegrations']>([])
// mesma chave enquanto o diálogo estiver aberto: repetir o envio não cancela duas vezes
let idempotencyKey = newId()

watch(visible, (open) => {
  if (!open) return
  reason.value = ''
  understood.value = false
  error.value = null
  integrations.value = props.instance.cancel?.completedIntegrations ?? []
  idempotencyKey = newId()
})

const open = computed(() => props.instance.tasks.filter((t) => ['open', 'claimed', 'completing'].includes(t.status)))
const length = computed(() => reason.value.trim().length)
const needsConfirm = computed(() => integrations.value.length > 0)
const canSend = computed(() => length.value >= MIN && length.value <= MAX && (!needsConfirm.value || understood.value) && !sending.value)
const quote = (names: string[]) => names.map((n) => `"${n}"`).join(', ')
// quem recebe o aviso: o grupo da etapa ou, sem grupo, o responsável direto
const notice = computed(() => {
  const groups = [...new Set(open.value.map((t) => t.candidateGroupName).filter(Boolean))]
  const people = [...new Set(open.value.filter((t) => !t.candidateGroupName).map((t) => t.assignee?.name).filter(Boolean))]
  if (groups.length && !people.length) return groups.length === 1 ? ` e o grupo ${groups[0]} será avisado por e-mail` : ` e os grupos ${groups.join(', ')} serão avisados por e-mail`
  const who = [...groups.map((g) => `o grupo ${g}`), ...people].join(', ')
  return who ? ` e o aviso vai por e-mail para ${who}` : ''
})

async function submit() {
  if (!canSend.value) return
  sending.value = true
  error.value = null
  try {
    const res = await api<CancelResult>(`/process-instances/${props.instance.id}/cancel`, {
      method: 'POST', idempotencyKey,
      body: { reason: reason.value.trim(), ...(needsConfirm.value ? { confirmIntegrations: true } : {}) },
    })
    visible.value = false
    emit('done', res)
  } catch (e) {
    if (e instanceof ApiError && e.code === 'integrations_confirmation_required') {
      integrations.value = e.problem.completedIntegrations ?? []
      understood.value = false
      idempotencyKey = newId()
    } else if (e instanceof ApiError && e.status === 422) {
      error.value = Object.values(e.errors).flat()[0] ?? e.message
    } else {
      notify.error(e, 'Não foi possível cancelar')
    }
  } finally {
    sending.value = false
  }
}
</script>

<template>
  <Dialog v-model:visible="visible" modal :header="`Cancelar a solicitação ${instance.number}?`" :style="{ width: 'min(580px, 96vw)' }">
    <p class="cancel-intro">
      <template v-if="open.length === 1">A etapa em aberto, {{ quote(open.map((t) => t.name)) }}, será encerrada{{ notice }}.</template>
      <template v-else-if="open.length">As etapas em aberto, {{ quote(open.map((t) => t.name)) }}, serão encerradas{{ notice }}.</template>
      <template v-else>A solicitação será encerrada.</template>
      Anexos e respostas continuam guardados. <b>Não dá para desfazer.</b>
    </p>
    <div class="tm-field">
      <label for="cancel-reason">Motivo do cancelamento *</label>
      <textarea id="cancel-reason" v-model="reason" rows="3" :maxlength="MAX" aria-describedby="cancel-reason-hint" />
      <div id="cancel-reason-hint" class="cancel-hint"><span>De {{ MIN }} a {{ MAX }} caracteres. Aparece na linha do tempo e no e-mail.</span><span>{{ length }}/{{ MAX }}</span></div>
      <div v-if="error" class="tm-hint err" role="alert">{{ error }}</div>
    </div>
    <div v-if="needsConfirm" class="tm-note warn cancel-ax" role="alert">
      <i class="pi pi-exclamation-triangle" aria-hidden="true" />
      <div>
        <b>Esta solicitação já gravou dados na API.</b>
        {{ integrations.length === 1 ? `A etapa "${integrations[0]!.stageName}" foi executada.` : `As etapas ${quote(integrations.map((i) => i.stageName))} foram executadas.` }}
        O cancelamento não desfaz nada na API; quem precisar deve estornar lá.
        <label class="cancel-check"><input v-model="understood" type="checkbox" /> <b>Entendi que o que foi gravado na API continua lá.</b></label>
      </div>
    </div>
    <template #footer>
      <button class="tm-btn" @click="visible = false">Voltar</button>
      <button class="tm-btn danger-solid" :disabled="!canSend" @click="submit"><span v-if="sending" class="tm-spinner small" aria-hidden="true" /><i v-else class="pi pi-times-circle" aria-hidden="true" /> Cancelar solicitação</button>
    </template>
  </Dialog>
</template>

<style scoped>
.cancel-intro { margin: 0 0 14px; line-height: 1.55; }
.cancel-hint { display: flex; justify-content: space-between; gap: 12px; margin-top: 4px; color: #8794a1; font-size: 11px; }
.cancel-ax { margin: 12px 0 0; align-items: flex-start; }
.cancel-check { display: flex; align-items: center; gap: 8px; margin-top: 8px; }
.err { color: var(--red); }
</style>
