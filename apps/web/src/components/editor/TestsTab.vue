<script setup lang="ts">
/**
 * Aba "Testes" do editor: os testes deste rascunho (os seus; admin vê todos). Abrir, encerrar, excluir e limpar todos.
 * O servidor apaga os testes antigos sozinho (14 dias) e encerra os em andamento ao publicar ou descartar o rascunho.
 */
import { computed, onMounted, ref } from 'vue'
import Dialog from 'primevue/dialog'
import { api, errorMessage } from '@/api/http'
import type { DraftTestState, DraftTestSummary } from '@/api/types'
import { useNotify } from '@/composables/notify'
import { fmtDateTime } from '@/composables/format'
import TestPill from './TestPill.vue'
import TestScenariosPanel from './TestScenariosPanel.vue'

const props = defineProps<{
  /** `/definitions/{key}/versions/{n}` */
  base: string
  /** há um teste sendo preparado agora */
  busy?: boolean
  flowKey?: string
}>()
const emit = defineEmits<{ open: [id: string]; run: []; count: [n: number] }>()
const notify = useNotify()
const items = ref<DraftTestSummary[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
const working = ref<string | null>(null)
const confirm = ref<{ kind: 'one' | 'all'; test?: DraftTestSummary } | null>(null)

const STATE: Record<DraftTestState, { label: string; tone: string }> = {
  preparing: { label: 'Preparando', tone: 'neutral' },
  ready: { label: 'Pronto para abrir', tone: 'green' },
  processing: { label: 'Processando…', tone: 'neutral' },
  running: { label: 'Em andamento', tone: 'amber' },
  paused_ax: { label: 'Aguardando a API (simulado)', tone: 'violet' },
  waiting_timer: { label: 'Esperando o tempo', tone: 'violet' },
  completed: { label: 'Concluído', tone: 'green' },
  stopped: { label: 'Encerrado', tone: 'neutral' },
  failed: { label: 'Falhou', tone: 'red' },
}
const ended = (t: DraftTestSummary) => ['completed', 'stopped', 'failed'].includes(t.status)
const running = computed(() => items.value.filter((t) => !ended(t)).length)

async function load() {
  loading.value = true
  error.value = null
  try {
    items.value = (await api<{ data: DraftTestSummary[] }>(`${props.base}/tests`)).data
    emit('count', items.value.length)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

async function stop(t: DraftTestSummary) {
  working.value = t.id
  try {
    await api(`/draft-tests/${t.id}/stop`, { method: 'POST' })
    notify.success('Teste encerrado.')
    await load()
  } catch (e) {
    notify.error(e)
  } finally {
    working.value = null
  }
}

async function remove() {
  const c = confirm.value
  if (!c) return
  confirm.value = null
  working.value = c.test?.id ?? 'all'
  try {
    if (c.kind === 'all') await api(`${props.base}/tests`, { method: 'DELETE' })
    else if (c.test) await api(`/draft-tests/${c.test.id}`, { method: 'DELETE' })
    notify.success(c.kind === 'all' ? 'Testes removidos.' : 'Teste excluído.')
    await load()
  } catch (e) {
    notify.error(e)
  } finally {
    working.value = null
  }
}

onMounted(load)
defineExpose({ reload: load })
</script>

<template>
  <section class="tm-panel" aria-label="Testes do rascunho">
    <div class="tm-panel-head">
      <div>
        <div class="tm-panel-title">Testes deste rascunho <span class="tm-tab-count">{{ items.length }}</span></div>
        <div class="tm-panel-caption">{{ running }} em andamento · os testes ficam 14 dias e são encerrados quando o rascunho é publicado ou descartado.</div>
      </div>
      <div class="tm-actions">
        <button v-if="items.length" class="tm-btn small ghost danger" :disabled="!!working" @click="confirm = { kind: 'all' }"><i class="pi pi-trash" aria-hidden="true" /> Limpar todos</button>
        <button class="tm-btn small primary" :disabled="busy" @click="emit('run')"><i class="pi pi-bolt" aria-hidden="true" /> Testar rascunho</button>
      </div>
    </div>

    <div v-if="loading" class="tm-empty" role="status">Carregando os testes...</div>
    <div v-else-if="error" class="tm-note err" role="alert" style="margin:14px"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>{{ error }}</span><span class="tm-actions"><button class="tm-btn small" @click="load">Tentar de novo</button></span></div>
    <div v-else-if="!items.length" class="tm-empty"><div class="tm-empty-icon"><i class="pi pi-bolt" aria-hidden="true" /></div><strong>Nenhum teste ainda</strong>Use "Testar rascunho" para percorrer o fluxo como ele está salvo, sem publicar.</div>

    <div v-else class="tm-table-wrap tests-wrap">
      <table class="tm-table tests-table">
        <thead><tr><th>Teste</th><th>Estado</th><th>Quem</th><th>Quando</th><th>Rascunho</th><th><span class="tm-sr-only">Ações</span></th></tr></thead>
        <tbody>
          <tr v-for="t in items" :key="t.id">
            <td data-label="Teste"><b :title="t.number ?? undefined">{{ t.displayNumber ?? 'Ainda não aberto' }}</b> <TestPill /></td>
            <td data-label="Estado"><span class="tm-pill" :class="STATE[t.status].tone">{{ STATE[t.status].label }}</span></td>
            <td data-label="Quem">{{ t.createdBy.name }}</td>
            <td data-label="Quando">{{ fmtDateTime(t.createdAt) }}</td>
            <td data-label="Rascunho">v{{ t.draftVersion }}<span v-if="t.draftChangedSince" class="tm-pill amber changed"><i class="pi pi-exclamation-circle" aria-hidden="true" /> O rascunho mudou depois deste teste</span></td>
            <td class="acts">
              <button class="tm-btn small" @click="emit('open', t.id)"><i class="pi pi-external-link" aria-hidden="true" /> Abrir</button>
              <button v-if="!ended(t)" class="tm-btn small" :disabled="working === t.id" :aria-label="`Encerrar o teste ${t.displayNumber ?? ''}`" @click="stop(t)"><i class="pi pi-stop-circle" aria-hidden="true" /> Encerrar</button>
              <button class="tm-btn small icon danger" :disabled="working === t.id" :aria-label="`Excluir o teste ${t.displayNumber ?? ''}`" v-tooltip.top="'Excluir'" @click="confirm = { kind: 'one', test: t }"><i class="pi pi-trash" aria-hidden="true" /></button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
  <TestScenariosPanel v-if="flowKey" :flow-key="flowKey" :tests="items" :editable="true" />

  <Dialog :visible="!!confirm" modal :header="confirm?.kind === 'all' ? 'Limpar todos os testes?' : 'Excluir este teste?'" :style="{ width: 'min(440px, 96vw)' }" @update:visible="(v: boolean) => { if (!v) confirm = null }">
    <p style="margin:0">{{ confirm?.kind === 'all' ? 'Os testes em andamento serão encerrados e todos serão apagados.' : 'O teste será apagado (se estiver em andamento, é encerrado antes).' }} O rascunho não muda.</p>
    <template #footer>
      <button class="tm-btn" @click="confirm = null">Cancelar</button>
      <button class="tm-btn danger-solid" @click="remove"><i class="pi pi-trash" aria-hidden="true" /> {{ confirm?.kind === 'all' ? 'Limpar todos' : 'Excluir' }}</button>
    </template>
  </Dialog>
</template>

<style scoped>
.changed { margin-left: 8px; }
.acts { white-space: nowrap; text-align: right; }
.acts .tm-btn + .tm-btn { margin-left: 6px; }
.danger-solid { color: #fff; background: var(--red); border-color: var(--red); }
/* 390 px: cartões no lugar da tabela */
@media (max-width: 560px) {
  .tests-table, .tests-table tbody, .tests-table tr, .tests-table td { display: block; width: 100%; min-width: 0; }
  .tests-table thead { display: none; }
  .tests-table tr { padding: 10px 14px; border-top: 1px solid #edf1f4; }
  .tests-table td { padding: 3px 0; border: 0; }
  .tests-table td[data-label]::before { content: attr(data-label) ': '; color: #667788; font-size: 11px; }
  .acts { text-align: left; padding-top: 8px !important; }
}
</style>
