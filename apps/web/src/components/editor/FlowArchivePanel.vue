<script setup lang="ts">
import { nextTick, ref } from 'vue'
import Dialog from 'primevue/dialog'
import { api, errorMessage } from '@/api/http'
import type { CatalogItem } from '@/api/types'
import { useSession } from '@/stores/session'
import { useNotify } from '@/composables/notify'

const props = defineProps<{ flow: CatalogItem }>()
const emit = defineEmits<{ changed: [flow: CatalogItem] }>()
const session = useSession()
const notify = useNotify()
const showing = ref(false)
const busy = ref(false)
const error = ref('')
const action = ref<HTMLButtonElement | null>(null)
const back = ref<HTMLButtonElement | null>(null)

function open() {
  error.value = ''
  showing.value = true
}
function close() {
  if (!busy.value) showing.value = false
}
async function restoreFocus() {
  await nextTick()
  action.value?.focus()
}
async function change(archive: boolean) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    const result = await api<{ flow: CatalogItem }>(`/flows/${props.flow.key}/${archive ? 'archive' : 'unarchive'}`, { method: 'POST' })
    emit('changed', result.flow)
    showing.value = false
    notify.success(archive ? 'Fluxo arquivado.' : 'Fluxo desarquivado.')
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
    if (!showing.value) await restoreFocus()
  }
}
</script>

<template>
  <section v-if="session.can('admin')" class="tm-panel flow-archive" aria-labelledby="flow-archive-title">
    <div class="tm-panel-head">
      <div><div id="flow-archive-title" class="tm-panel-title">Arquivamento</div><div class="tm-hint">Só administradores veem este bloco.</div></div>
    </div>
    <div class="tm-panel-body">
      <template v-if="flow.archived">
        <div class="archive-status"><span class="tm-pill neutral"><i class="pi pi-inbox" aria-hidden="true" /> Arquivado</span><span>em {{ new Date(flow.archived.at).toLocaleDateString('pt-BR') }} por {{ flow.archived.by.name }}</span></div>
        <p>Este fluxo não aparece no <strong>Catálogo de fluxos</strong> e não aceita novas solicitações. As solicitações em andamento continuam, e o histórico e as respostas seguem consultáveis.</p>
        <button ref="action" class="tm-btn" type="button" :disabled="busy" @click="change(false)"><i :class="busy ? 'pi pi-spinner pi-spin' : 'pi pi-undo'" aria-hidden="true" /> {{ busy ? 'Desarquivando…' : 'Desarquivar fluxo' }}</button>
      </template>
      <template v-else>
        <p>Um fluxo arquivado sai do <strong>Catálogo de fluxos</strong> e não aceita novas solicitações. As que já estão em andamento seguem até o fim.</p>
        <button ref="action" class="tm-btn" type="button" @click="open"><i class="pi pi-inbox" aria-hidden="true" /> Arquivar fluxo</button>
      </template>
      <div v-if="error && !showing" class="tm-note err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><span>{{ error }}</span></div>
    </div>
    <Dialog :visible="showing" modal header="Arquivar este fluxo?" :style="{ width: 'min(500px, 94vw)' }" :closable="!busy" :close-on-escape="!busy" @update:visible="close" @show="back?.focus()" @after-hide="restoreFocus">
      <p class="archive-intro"><strong>{{ flow.name }}</strong> deixa de aparecer no Catálogo de fluxos e ninguém poderá abrir novas solicitações.</p>
      <div class="tm-note info archive-impact"><i class="pi pi-info-circle" aria-hidden="true" /><span>
        <template v-if="flow.openInstances === 0">Nenhuma solicitação está em andamento. O histórico e as respostas continuam consultáveis.</template>
        <template v-else-if="flow.openInstances === 1">A <strong>1 solicitação em andamento</strong> continua normalmente, e o histórico e as respostas continuam consultáveis.</template>
        <template v-else>As <strong>{{ flow.openInstances }} solicitações em andamento</strong> continuam normalmente, e o histórico e as respostas continuam consultáveis.</template>
        Você pode desarquivar quando quiser.
      </span></div>
      <div v-if="error" class="tm-note err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><span>{{ error }}</span></div>
      <template #footer>
        <button ref="back" class="tm-btn" type="button" autofocus :disabled="busy" @click="close">Voltar</button>
        <button class="tm-btn primary" type="button" :disabled="busy" @click="change(true)"><i :class="busy ? 'pi pi-spinner pi-spin' : 'pi pi-inbox'" aria-hidden="true" /> {{ busy ? 'Arquivando…' : 'Arquivar fluxo' }}</button>
      </template>
    </Dialog>
  </section>
</template>

<style scoped>
.flow-archive p { margin: 0 0 12px; }
.archive-status { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 12px; }
.archive-intro { margin: 0 0 14px; }
.archive-impact { margin: 0; }
</style>
