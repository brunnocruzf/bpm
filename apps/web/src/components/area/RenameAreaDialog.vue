<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import { ApiError } from '@/api/http'
import { useNotify } from '@/composables/notify'
import { areaApi, classifyAreaError, type AreaRenameResult } from './areaApi'

/** "Renomear a área {nome}": troca o texto da área em todos os fluxos de uma vez (inclusive arquivados). */
const props = defineProps<{ area: string }>()
const visible = defineModel<boolean>('visible', { required: true })
const emit = defineEmits<{ done: [result: AreaRenameResult & { area: string }]; closed: [] }>()
const notify = useNotify()

const name = ref('')
const count = ref<number | null>(null)
const snapshot = ref('')
const loading = ref(false)
const loadFailed = ref(false)
const conflict = ref(false)
const saving = ref(false)
const errors = ref<Record<string, string[]>>({})
const unchanged = computed(() => name.value.trim() === props.area)
const canSave = computed(() => !!snapshot.value && !loading.value && !saving.value && !!name.value.trim() && !unchanged.value)

async function load() {
  loading.value = true; loadFailed.value = false; snapshot.value = ''
  try {
    const result = await areaApi.flows(props.area)
    count.value = result.counts.total
    snapshot.value = result.snapshot
  } catch { loadFailed.value = true } finally { loading.value = false }
  // depois de "Tentar de novo" o botão some: devolve o foco ao campo
  if (!loadFailed.value) { await nextTick(); (document.getElementById('ar-rn') as HTMLInputElement | null)?.focus() }
}

watch(visible, async (v) => {
  if (!v) return
  name.value = props.area; errors.value = {}; saving.value = false; count.value = null; conflict.value = false
  await load()
}, { immediate: true })

async function save() {
  if (!canSave.value) return
  saving.value = true
  errors.value = {}
  conflict.value = false
  try {
    const res = await areaApi.rename(props.area, name.value.trim(), snapshot.value)
    emit('done', { ...res, area: props.area })
  } catch (e) {
    const failure = classifyAreaError(e)
    if (failure.kind === 'conflict') {
      count.value = failure.counts?.total ?? failure.flows.length
      snapshot.value = failure.snapshot
      conflict.value = true
    } else if (e instanceof ApiError && e.status === 422) errors.value = e.errors.name || e.errors.category ? e.errors : { name: [e.message] }
    else notify.error(e)
  } finally { saving.value = false }
}
</script>

<template>
  <Dialog v-model:visible="visible" modal :closable="!saving" :close-on-escape="!saving" :draggable="false" class="ar-dialog" :style="{ width: 'min(460px, 96vw)' }" aria-labelledby="ar-ren-title" @after-hide="emit('closed')">
    <template #header><h2 id="ar-ren-title" class="p-dialog-title">Renomear a área {{ area }}</h2></template>
    <form id="ar-rename-form" class="ar-dbody" @submit.prevent="save">
      <p v-if="loading" class="tm-muted" role="status">Carregando os fluxos da área…</p>
      <div v-if="loadFailed" class="ar-note err" role="alert"><div>Não foi possível ler os fluxos da área. Nada foi alterado. <button type="button" class="tm-link-btn" @click="load">Tentar de novo</button></div></div>
      <div v-if="conflict" class="ar-note warn" role="status">A área mudou enquanto você decidia. Nada foi alterado. Confira a quantidade atual de fluxos e clique em Renomear novamente.</div>
      <div class="tm-field">
        <label for="ar-rn">Novo nome <span class="tm-req">*</span></label>
        <input id="ar-rn" v-model="name" maxlength="40" required autofocus :aria-invalid="!!(errors.name || errors.category)" aria-describedby="ar-rn-hint" />
        <div v-if="errors.name || errors.category" id="ar-rn-hint" class="tm-hint" style="color:var(--red)" role="alert">{{ (errors.name ?? errors.category)![0] }}</div>
        <div v-else id="ar-rn-hint" class="tm-hint">Até 40 caracteres, sem repetir outra área.</div>
      </div>
      <div class="ar-sumbox" style="min-height:44px">
        <p v-if="count" class="ar-sum"><b>{{ count === 1 ? 'O fluxo passa' : `Os ${count} fluxos passam` }} a mostrar o novo nome.</b> Solicitações, versões e histórico não mudam.</p>
        <p v-else-if="count === 0" class="ar-sum">Nenhum fluxo usa esta área ainda. Solicitações, versões e histórico não mudam.</p>
      </div>
    </form>
    <template #footer>
      <button type="button" class="tm-btn" :disabled="saving" @click="visible = false">Cancelar</button>
      <button type="submit" form="ar-rename-form" class="tm-btn primary" :disabled="!canSave">{{ saving ? 'Renomeando…' : 'Renomear' }}</button>
    </template>
  </Dialog>
</template>
