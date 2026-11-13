<script setup lang="ts">
/**
 * Passar a tarefa a um colega (M13, protótipo onda-4 board 02): quem assumiu escolhe um colega ativo do grupo
 * candidato e escreve a justificativa. A lista vem do servidor, que também decide se a passagem é permitida.
 */
import { computed, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import { api, ApiError } from '@/api/http'
import type { TaskColleague, TaskSummary } from '@/api/types'
import { useNotify } from '@/composables/notify'

const props = defineProps<{ task: Pick<TaskSummary, 'id' | 'name' | 'candidateGroupName'> }>()
const visible = defineModel<boolean>('visible', { required: true })
const emit = defineEmits<{ done: [toName: string] }>()
const notify = useNotify()

const MIN = 10
const MAX = 500
const colleagues = ref<TaskColleague[] | null>(null)
const userId = ref('')
const justification = ref('')
const sending = ref(false)
const errors = ref<Record<string, string>>({})

const length = computed(() => justification.value.trim().length)
const canSend = computed(() => !!userId.value && length.value >= MIN && length.value <= MAX && !sending.value)
const openTasks = (n: number) => (n === 0 ? 'nenhuma tarefa aberta' : n === 1 ? '1 tarefa aberta' : `${n} tarefas abertas`)

watch(visible, async (open) => {
  if (!open) return
  userId.value = ''
  justification.value = ''
  errors.value = {}
  colleagues.value = null
  try {
    colleagues.value = (await api<{ data: TaskColleague[] }>(`/tasks/${props.task.id}/colleagues`)).data
  } catch (e) {
    visible.value = false
    notify.error(e, 'Não foi possível passar a tarefa')
  }
}, { immediate: true })

async function submit() {
  if (!canSend.value) return
  sending.value = true
  errors.value = {}
  try {
    await api<TaskSummary>(`/tasks/${props.task.id}/pass`, { method: 'POST', body: { userId: userId.value, justification: justification.value.trim() } })
    const name = colleagues.value?.find((c) => c.id === userId.value)?.name ?? ''
    visible.value = false
    emit('done', name)
  } catch (e) {
    if (e instanceof ApiError && e.status === 422) {
      errors.value = Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0] ?? '']))
    } else {
      // 409: a etapa deixou de permitir a passagem ou a tarefa não está mais com quem pediu
      visible.value = false
      notify.error(e, 'Não foi possível passar a tarefa')
      emit('done', '')
    }
  } finally {
    sending.value = false
  }
}
</script>

<template>
  <Dialog v-model:visible="visible" modal :header="`Passar a tarefa “${task.name}” a um colega?`" :style="{ width: 'min(620px, 96vw)' }">
    <p class="o4-p">A tarefa passa a ser de quem você escolher. Você continua vendo a solicitação, mas não pode mais executar esta etapa.</p>
    <div class="tm-field">
      <label id="pass-user-label">Colega do grupo {{ task.candidateGroupName }} *</label>
      <div v-if="!colleagues" class="tm-hint">Carregando…</div>
      <div v-else-if="!colleagues.length" class="tm-note" style="margin:0"><i class="pi pi-info-circle" aria-hidden="true" /><span>Não há outra pessoa ativa neste grupo para receber a tarefa.</span></div>
      <div v-else class="o4-opts" role="radiogroup" aria-labelledby="pass-user-label">
        <label v-for="c in colleagues" :key="c.id" class="o4-opt" :class="{ sel: userId === c.id }">
          <input v-model="userId" type="radio" name="pass-user" :value="c.id" />
          <div><b>{{ c.name }}</b><small>{{ task.candidateGroupName }} · {{ openTasks(c.openTasks) }}</small></div>
        </label>
      </div>
      <div class="tm-hint">Só aparecem pessoas ativas do mesmo grupo responsável.</div>
      <div v-if="errors.userId" class="tm-hint err" role="alert">{{ errors.userId }}</div>
    </div>
    <div class="tm-field">
      <label for="pass-why">Justificativa *</label>
      <textarea id="pass-why" v-model="justification" rows="3" :maxlength="MAX" aria-describedby="pass-why-hint" />
      <div id="pass-why-hint" class="tm-hint counter"><span>De {{ MIN }} a {{ MAX }} caracteres. Aparece na linha do tempo da solicitação.</span><span>{{ length }}/{{ MAX }}</span></div>
      <div v-if="errors.justification" class="tm-hint err" role="alert">{{ errors.justification }}</div>
    </div>
    <template #footer>
      <button class="tm-btn" @click="visible = false">Voltar</button>
      <button class="tm-btn primary" :disabled="!canSend" @click="submit"><span v-if="sending" class="tm-spinner small" aria-hidden="true" /><i v-else class="pi pi-arrow-right-arrow-left" aria-hidden="true" /> Passar tarefa</button>
    </template>
  </Dialog>
</template>

<style scoped>
.err { color: var(--red); }
</style>
