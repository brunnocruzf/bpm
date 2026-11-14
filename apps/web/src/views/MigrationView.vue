<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useConfirm } from 'primevue/useconfirm'
import { api, errorMessage } from '@/api/http'
import type { CatalogItem, Migration } from '@/api/types'
import { useNotify } from '@/composables/notify'
import { fmtDateTime } from '@/composables/format'
import { ACTIVE_STATUSES, ITEM_STATE, migrationState, requesterName } from '@/components/migration/migration'

const props = defineProps<{ flowKey: string; id: string }>()
const notify = useNotify()
const confirm = useConfirm()

const migration = ref<Migration | null>(null)
const flowName = ref('')
const error = ref('')
const busy = ref(false)
let poll: number | undefined

const base = computed(() => `/definitions/${encodeURIComponent(props.flowKey)}/migrations/${props.id}`)
const state = computed(() => (migration.value ? migrationState(migration.value) : null))
const active = computed(() => !!migration.value && ACTIVE_STATUSES.includes(migration.value.status))
const items = computed(() => migration.value?.items ?? [])

async function load() {
  window.clearTimeout(poll)
  try {
    migration.value = await api<Migration>(base.value)
    error.value = ''
  } catch (e) {
    error.value = errorMessage(e)
  }
  // enquanto a rotina trabalha (a cada ~15 s), a tela acompanha
  if (migration.value && ACTIVE_STATUSES.includes(migration.value.status)) poll = window.setTimeout(load, 4000)
}

async function retry() {
  busy.value = true
  try {
    await api(`${base.value}/retry`, { method: 'POST' })
    notify.success('As solicitações não migradas serão tentadas de novo.')
    await load()
  } catch (e) {
    notify.error(e, 'Não foi possível tentar de novo')
  } finally {
    busy.value = false
  }
}

function askUndo() {
  const m = migration.value
  if (!m) return
  confirm.require({
    header: 'Desfazer a migração?',
    message: `As solicitações migradas voltam para a v${m.fromVersion}. As que já avançaram além dela ficam como estão, com o motivo no relatório.`,
    acceptLabel: 'Desfazer a migração', rejectLabel: 'Cancelar', acceptClass: 'p-button-danger',
    accept: undo,
  })
}
async function undo() {
  busy.value = true
  try {
    migration.value = await api<Migration>(`${base.value}/undo`, { method: 'POST' })
    notify.success('Migração desfeita.')
    await load()
  } catch (e) {
    notify.error(e, 'Não foi possível desfazer')
    await load()
  } finally {
    busy.value = false
  }
}

function detail(i: NonNullable<Migration['items']>[number]): string {
  if (i.reason) return i.reason
  if (i.status === 'migrated_draft') return 'Estava sendo preenchida; o rascunho continua.'
  if (i.status === 'migrated' && migration.value) return `Linha do tempo: «Passou para a versão ${migration.value.toVersion}»`
  return ''
}

onMounted(async () => {
  void load()
  try { flowName.value = (await api<CatalogItem>(`/flows/${encodeURIComponent(props.flowKey)}`)).name } catch { flowName.value = props.flowKey }
})
onBeforeUnmount(() => window.clearTimeout(poll))
</script>

<template>
  <div class="tm-page">
    <div class="tm-crumbs">
      <RouterLink :to="{ name: 'catalog' }">Catálogo de fluxos</RouterLink><span class="sep">›</span>
      <RouterLink :to="{ name: 'flow-editor', params: { flowKey } }">{{ flowName || flowKey }}</RouterLink><span class="sep">›</span>
      <RouterLink :to="{ name: 'flow-migrations', params: { flowKey } }">Migrações</RouterLink><span class="sep">›</span>
      <span>{{ migration ? `Migração para a v${migration.toVersion}` : 'Migração' }}</span>
    </div>

    <div v-if="error && !migration" class="tm-note err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><span>{{ error }}</span></div>

    <template v-if="migration && state">
      <div class="tm-heading">
        <div>
          <div class="mg-title">
            <h1>Migração para a v{{ migration.toVersion }}</h1>
            <span class="tm-pill" :class="state.tone">● {{ state.label }}</span>
            <span v-if="active" class="tm-spinner small" aria-hidden="true" />
          </div>
          <p class="tm-subtitle">{{ flowName || flowKey }} · da v{{ migration.fromVersion }} · iniciada por {{ requesterName(migration) }} em {{ fmtDateTime(migration.createdAt) }}</p>
        </div>
        <div class="tm-actions">
          <button v-if="migration.counts.failed > 0 && migration.status === 'done'" class="tm-btn" :disabled="busy" @click="retry"><i class="pi pi-refresh" aria-hidden="true" /> Tentar de novo as não migradas</button>
          <button v-if="migration.status === 'done'" class="tm-btn ghost danger" :disabled="busy || !migration.canUndo" @click="askUndo"><i class="pi pi-undo" aria-hidden="true" /> Desfazer a migração</button>
        </div>
      </div>

      <div v-if="migration.status === 'done' && !migration.canUndo && migration.undoBlockedReason" class="tm-note" role="status"><i class="pi pi-info-circle" aria-hidden="true" /><span>{{ migration.undoBlockedReason }}</span></div>

      <div class="mg-sum" role="group" aria-label="Resumo da migração">
        <div class="mg-sumi ok"><b>{{ migration.counts.migrated }}</b><span>migradas</span></div>
        <div class="mg-sumi"><b>{{ migration.counts.migratedDraftKept }}</b><span>migrada, com rascunho mantido</span></div>
        <div class="mg-sumi" :class="{ fail: migration.counts.failed > 0 }"><b>{{ migration.counts.failed }}</b><span>não migrada</span></div>
        <div v-if="migration.counts.pending" class="mg-sumi"><b>{{ migration.counts.pending }}</b><span>aguardando</span></div>
        <div v-if="migration.counts.undone" class="mg-sumi"><b>{{ migration.counts.undone }}</b><span>desfeitas</span></div>
      </div>

      <section class="tm-panel">
        <div class="tm-table-wrap">
          <table class="tm-table" style="min-width:0">
            <thead><tr><th>Solicitação</th><th>Situação</th><th>Detalhe</th></tr></thead>
            <tbody>
              <tr v-for="i in items" :key="i.instanceId">
                <td><RouterLink :to="{ name: 'instance', params: { id: i.instanceId } }"><b>{{ i.number }}</b></RouterLink></td>
                <td><span class="tm-pill" :class="ITEM_STATE[i.status].tone">{{ ITEM_STATE[i.status].label }}</span></td>
                <td class="mg-detail">{{ detail(i) }}</td>
              </tr>
              <tr v-if="!items.length"><td colspan="3" class="tm-muted">Nenhuma solicitação nesta migração.</td></tr>
            </tbody>
          </table>
        </div>
      </section>

      <div class="tm-note mg-foot"><i class="pi pi-info-circle" aria-hidden="true" /><span>Cada solicitação é migrada sozinha: a falha de uma não para as outras. Os prazos já calculados não mudam e as tarefas abertas continuam as mesmas. Dá para desfazer enquanto a v{{ migration.fromVersion }} existir no engine.</span></div>
    </template>
    <div v-else-if="!error" class="tm-panel tm-empty">Carregando a migração...</div>
  </div>
</template>

<style scoped>
.mg-title { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.mg-sum { display: flex; gap: 10px; flex-wrap: wrap; margin: 12px 0 14px; }
.mg-sumi { border: 1px solid var(--line); border-radius: 12px; padding: 10px 16px; background: var(--surface); min-width: 140px; display: grid; gap: 2px; }
.mg-sumi b { font-size: 22px; }
.mg-sumi span { color: var(--muted); font-size: 12px; }
.mg-sumi.ok b { color: var(--green); }
.mg-sumi.fail { background: var(--red-soft); }
.mg-sumi.fail b { color: var(--red); }
.mg-detail { color: var(--muted); font-size: 12px; }
.mg-foot { margin-top: 12px; }
</style>
