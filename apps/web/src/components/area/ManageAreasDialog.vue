<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import { ApiError } from '@/api/http'
import { useNotify } from '@/composables/notify'
import { useSession } from '@/stores/session'
import { areaApi, flowsLabel, OTHER_AREA, type AreaSummary } from './areaApi'
import { useAreaAdmin } from './useAreaAdmin'

/** "Gerenciar áreas" (engrenagem ao lado do +): a lista com o número de fluxos, Renomear e Excluir por área, Outros fixa e "Nova área". */
const visible = defineModel<boolean>('visible', { required: true })
const emit = defineEmits<{ closed: [] }>()
const areaAdmin = useAreaAdmin()
const session = useSession()
const notify = useNotify()

const rows = ref<AreaSummary[]>([])
const loading = ref(false)
const loadFailed = ref(false)
const newName = ref('')
const creating = ref(false)
const createError = ref('')
const newInput = ref<HTMLInputElement | null>(null)

const names = computed(() => (session.meta?.categories ?? []).filter((c) => c !== OTHER_AREA))
// a ordem e os nomes vêm do menu (sempre atual); a contagem vem do resumo da API
const list = computed(() => names.value.map((name) => ({ name, counts: rows.value.find((r) => r.name === name)?.counts ?? null })))
const onlyOne = computed(() => names.value.length <= 1)

async function load() {
  loading.value = true
  loadFailed.value = false
  try { rows.value = (await areaApi.list()).data } catch { loadFailed.value = true } finally { loading.value = false }
}
watch(visible, (v) => { if (v) { newName.value = ''; createError.value = ''; void load() } }, { immediate: true })
// uma exclusão ou renomeação concluída muda o menu: a contagem é lida de novo
watch(() => areaAdmin.change.seq, () => { if (visible.value) void load() })

async function create() {
  const name = newName.value.trim()
  if (!name || creating.value) return
  creating.value = true
  createError.value = ''
  try {
    await areaApi.create(names.value, name)
    await areaAdmin.applied({ kind: 'created', from: '', to: name, moved: 0 })
    newName.value = ''
    notify.success('Área criada.')
  } catch (e) {
    if (e instanceof ApiError && e.status === 422) createError.value = e.errors.items?.[0] ?? e.message
    else notify.error(e)
  } finally { creating.value = false }
}
async function focusNew() { await nextTick(); newInput.value?.focus() }
defineExpose({ focusNew })
</script>

<template>
  <Dialog v-model:visible="visible" modal :draggable="false" class="ar-dialog" :style="{ width: 'min(640px, 96vw)' }" aria-labelledby="ar-man-title" @after-hide="emit('closed')">
    <template #header><h2 id="ar-man-title" class="p-dialog-title">Gerenciar áreas</h2></template>
    <div class="ar-dbody">
      <p style="color:#566779;margin-bottom:6px">A área é só um rótulo do catálogo: não controla quem vê ou executa um fluxo.</p>
      <div v-if="loadFailed" class="ar-note err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><div><b>Não foi possível ler o número de fluxos.</b> <button type="button" class="tm-link-btn" @click="load">Tentar de novo</button></div></div>
      <div class="ar-rows" role="list">
        <div v-for="a in list" :key="a.name" class="ar-row" role="listitem" :data-area-row="a.name">
          <i class="pi pi-folder" style="color:#667587" aria-hidden="true" />
          <span class="nm">{{ a.name }}</span>
          <span class="ct">{{ loading || !a.counts ? '…' : flowsLabel(a.counts.total) }}</span>
          <button type="button" class="tm-btn small ghost" :aria-label="`Renomear a área ${a.name}`" @click="areaAdmin.openRename(a.name, $event.currentTarget as HTMLElement)"><i class="pi pi-pencil" aria-hidden="true" /> Renomear</button>
          <button type="button" class="tm-btn small ghost danger" :aria-label="`Excluir a área ${a.name}`" :aria-disabled="onlyOne" :aria-describedby="onlyOne ? 'ar-why-last-m' : undefined" @click="onlyOne || areaAdmin.openDelete(a.name, $event.currentTarget as HTMLElement)"><i class="pi pi-trash" aria-hidden="true" /> Excluir…</button>
          <div v-if="onlyOne" id="ar-why-last-m" class="why">Mantenha ao menos uma área. Crie outra para poder excluir esta.</div>
        </div>
        <div class="ar-row fixed" role="listitem">
          <i class="pi pi-folder" style="color:#8b98a7" aria-hidden="true" />
          <span class="nm">Outros</span>
          <span class="ct">reúne fluxos sem área · não aparece no menu · não se exclui</span>
        </div>
      </div>
      <form class="tm-field" style="margin:0" @submit.prevent="create">
        <label for="ar-new">Nova área</label>
        <div style="display:flex;gap:8px">
          <input id="ar-new" ref="newInput" v-model="newName" placeholder="Ex.: Logística" maxlength="40" style="flex:1" autocomplete="off" />
          <button type="submit" class="tm-btn primary" :disabled="creating || !newName.trim()">Criar</button>
        </div>
        <div v-if="createError" class="tm-hint" style="color:var(--red)" role="alert">{{ createError }}</div>
      </form>
    </div>
    <template #footer><button type="button" class="tm-btn" @click="visible = false">Fechar</button></template>
  </Dialog>
</template>
