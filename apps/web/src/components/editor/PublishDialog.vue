<script setup lang="ts">
/** Publicar (M03): resumo da publicação e aba Mudanças, comparando o rascunho com a versão vigente. */
import { computed, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import { api, apiBlob, errorMessage, saveBlob } from '@/api/http'
import { useNotify } from '@/composables/notify'
import type { MigrationCheck } from '@/api/types'

type DiffKind = 'added' | 'removed' | 'changed' | 'route_changed' | 'field_added' | 'field_removed' | 'field_required' | 'text_changed'
interface DiffItem { kind: DiffKind; title: string; detail: string; incompatible: boolean; stageKey?: string | null; formKey?: string | null }
interface Diff {
  version: number
  against: number | null
  summary: { added: number; removed: number; changed: number; incompatible: number }
  sections: { key: 'stages' | 'forms' | 'notifications'; items: DiffItem[] }[]
}

const props = defineProps<{
  visible: boolean
  /** /definitions/{key}/versions/{n} */
  base: string
  flowName: string
  version: number
  /** testes em andamento que a publicação encerra */
  running: number
  busy?: boolean
}>()
const emit = defineEmits<{ 'update:visible': [value: boolean]; confirm: [opts: { migrate: boolean }] }>()
const notify = useNotify()

const tab = ref<'summary' | 'changes' | 'running'>('changes')
const diff = ref<Diff | null>(null)
const loading = ref(false)
const error = ref('')
const pdfBusy = ref(false)

// N14: o que a publicação faria com as solicitações em andamento
const check = ref<MigrationCheck | null>(null)
const checkError = ref('')
const migrate = ref(true)
const hasRunning = computed(() => !!check.value && check.value.fromVersion !== null && check.value.runningCount > 0)
const willMigrate = computed(() => hasRunning.value && check.value!.compatible && migrate.value)
async function loadCheck() {
  check.value = null
  checkError.value = ''
  migrate.value = true
  try { check.value = await api<MigrationCheck>(`${props.base}/migration-check`) } catch (e) { checkError.value = errorMessage(e) }
}
const publishLabel = computed(() => {
  if (willMigrate.value) return `Publicar v${props.version} e migrar ${check.value!.runningCount}`
  if (hasRunning.value && !check.value!.compatible) return `Publicar v${props.version} (só novas)`
  return props.running ? 'Publicar e encerrar testes' : `Publicar v${props.version}`
})
function confirm() {
  emit('confirm', { migrate: willMigrate.value })
}

const KIND_LABEL: Record<DiffKind, string> = {
  added: 'Adicionada', removed: 'Removida', changed: 'Alterada', route_changed: 'Rota alterada',
  field_added: 'Campo novo', field_removed: 'Campo removido', field_required: 'Passou a ser obrigatório', text_changed: 'Texto alterado',
}
const KIND_TONE: Record<DiffKind, 'green' | 'red' | 'amber'> = {
  added: 'green', field_added: 'green', removed: 'red', field_removed: 'red', changed: 'amber', route_changed: 'amber', field_required: 'amber', text_changed: 'amber',
}
const SECTION_TITLE = { stages: 'Etapas', forms: 'Formulários', notifications: 'Notificações' } as const

const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`
const sections = computed(() => (diff.value?.sections ?? []).filter((s) => s.items.length))
const firstVersion = computed(() => !!diff.value && diff.value.against === null)
const noChanges = computed(() => !!diff.value && diff.value.against !== null && !sections.value.length)
const hasRemovedField = (items: DiffItem[]) => items.some((i) => i.kind === 'field_removed')

async function load() {
  loading.value = true
  error.value = ''
  diff.value = null
  try { diff.value = await api<Diff>(`${props.base}/diff`) } catch (e) { error.value = errorMessage(e) } finally { loading.value = false }
}
watch(() => props.visible, (open) => {
  if (!open) return
  tab.value = 'changes'
  void load()
  void loadCheck()
}, { immediate: true })

async function downloadPdf() {
  if (!diff.value) return
  pdfBusy.value = true
  try {
    const { blob, fileName } = await apiBlob(`${props.base}/diff.pdf`, { against: diff.value.against ?? undefined })
    saveBlob(blob, fileName ?? `mudancas-v${props.version}.pdf`)
  } catch (e) { notify.error(e, 'Não foi possível baixar o PDF') } finally { pdfBusy.value = false }
}
</script>

<template>
  <Dialog :visible="visible" modal :header="`Publicar ${flowName} — v${version}`" :style="{ width: 'min(760px, 96vw)' }" @update:visible="(v) => emit('update:visible', v)">
    <div class="pub-tabs" role="tablist">
      <button role="tab" type="button" :aria-selected="tab === 'summary'" :class="{ on: tab === 'summary' }" @click="tab = 'summary'">Resumo</button>
      <button role="tab" type="button" :aria-selected="tab === 'changes'" :class="{ on: tab === 'changes' }" @click="tab = 'changes'">Mudanças</button>
      <button v-if="hasRunning" role="tab" type="button" :aria-selected="tab === 'running'" :class="{ on: tab === 'running' }" @click="tab = 'running'">Solicitações em andamento <span class="tm-tab-count">{{ check!.runningCount }}</span></button>
    </div>

    <div v-if="tab === 'summary'" class="pub-body">
      <p class="pub-text">A publicação congela BPMN, etapas e formulários desta versão. Instâncias novas usarão esta versão; as em andamento continuam na versão original.</p>
      <div v-if="running" class="tm-note warn"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>Publicar encerra {{ plural(running, 'teste em andamento', 'testes em andamento') }}.</span></div>
    </div>

    <div v-else-if="tab === 'running' && check" class="pub-body">
      <div v-if="check.compatible" class="tm-note pub-ok" role="status">
        <i class="pi pi-check-circle" aria-hidden="true" />
        <span><strong>Esta mudança é compatível com {{ check.runningCount === 1 ? 'a solicitação em andamento' : 'as ' + check.runningCount + ' solicitações em andamento' }}.</strong> As etapas e as rotas são as mesmas.</span>
      </div>
      <div v-else class="tm-note warn" role="status">
        <i class="pi pi-exclamation-triangle" aria-hidden="true" />
        <span><strong>Esta mudança não pode ser aplicada {{ check.runningCount === 1 ? 'à solicitação em andamento' : `às ${check.runningCount} solicitações em andamento` }}.</strong> Elas terminam na v{{ check.fromVersion }}; só as solicitações novas usam a v{{ check.toVersion }}.</span>
      </div>

      <section v-if="!check.compatible" class="pub-section">
        <h3>Por que não é compatível</h3>
        <ul>
          <li v-for="(r, i) in check.reasons" :key="i" class="pub-item">
            <div class="pub-item-head"><i class="pi pi-times-circle pub-fail" aria-hidden="true" /><strong>{{ r.text }}</strong></div>
            <div class="tm-hint">{{ plural(r.count, 'solicitação é afetada', 'solicitações são afetadas') }}.</div>
          </li>
        </ul>
        <div class="tm-hint">Para aplicar às em andamento, deixe essas mudanças para uma versão seguinte ou conclua as solicitações antes.</div>
      </section>

      <template v-else>
        <section v-if="check.changes.length" class="pub-section">
          <h3>O que vai mudar para elas</h3>
          <ul>
            <li v-for="(c, i) in check.changes" :key="i" class="pub-item">
              <strong>{{ c.title }}</strong>
              <div v-if="c.detail" class="tm-hint">{{ c.detail }}</div>
            </li>
          </ul>
        </section>
        <fieldset class="pub-opts">
          <legend>Solicitações em andamento</legend>
          <div class="o4-opts">
            <label class="o4-opt" :class="{ sel: migrate }">
              <input v-model="migrate" type="radio" name="pub-migrate" :value="true" />
              <span><b>Aplicar também {{ check.runningCount === 1 ? 'à solicitação em andamento' : `às ${check.runningCount} em andamento` }}</b><small>Cada uma passa para a v{{ check.toVersion }} e a linha do tempo registra «Passou para a versão {{ check.toVersion }}». Quem está preenchendo uma tarefa mantém o rascunho. Dá para desfazer enquanto a v{{ check.fromVersion }} existir no engine.</small></span>
            </label>
            <label class="o4-opt" :class="{ sel: !migrate }">
              <input v-model="migrate" type="radio" name="pub-migrate" :value="false" />
              <span><b>Só para as novas</b><small>{{ check.runningCount === 1 ? 'A solicitação em andamento termina' : `As ${check.runningCount} em andamento terminam` }} na v{{ check.fromVersion }}.</small></span>
            </label>
          </div>
        </fieldset>
      </template>
    </div>

    <div v-else class="pub-body">
      <div v-if="checkError && tab === 'running'" class="tm-note err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><span>{{ checkError }}</span></div>
      <div v-if="loading" class="tm-hint">Carregando as mudanças...</div>
      <div v-else-if="error" class="tm-note err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><span>{{ error }}</span></div>
      <template v-else-if="diff">
        <template v-if="firstVersion">
          <p class="pub-text">Confira o que vai ao ar.</p>
          <div class="tm-note"><i class="pi pi-info-circle" aria-hidden="true" /><span><strong>Sem versão anterior.</strong> Esta é a primeira versão do fluxo, então não há o que comparar. Tudo o que está no rascunho será publicado.</span></div>
        </template>
        <template v-else>
          <p class="pub-text">Comparação do rascunho v{{ diff.version }} com a versão publicada v{{ diff.against }}. Confira antes de publicar.</p>
          <div v-if="noChanges" class="tm-note"><i class="pi pi-check-circle" aria-hidden="true" /><span>Nenhuma mudança em relação à v{{ diff.against }}.</span></div>
          <div v-else class="pub-chips">
            <span v-if="diff.summary.added" class="tm-pill green">{{ plural(diff.summary.added, 'adicionada', 'adicionadas') }}</span>
            <span v-if="diff.summary.removed" class="tm-pill red">{{ plural(diff.summary.removed, 'removida', 'removidas') }}</span>
            <span v-if="diff.summary.changed" class="tm-pill amber">{{ plural(diff.summary.changed, 'alterada', 'alteradas') }}</span>
            <span v-if="diff.summary.incompatible" class="tm-pill red incompat"><i class="pi pi-exclamation-triangle" aria-hidden="true" /> {{ diff.summary.incompatible === 1 ? '1 incompatível com solicitações em andamento' : `${diff.summary.incompatible} incompatíveis com solicitações em andamento` }}</span>
          </div>
          <section v-for="s in sections" :key="s.key" class="pub-section">
            <h3>{{ SECTION_TITLE[s.key] }} <span class="tm-muted">{{ plural(s.items.length, 'mudança', 'mudanças') }}</span></h3>
            <ul>
              <li v-for="(item, i) in s.items" :key="i" class="pub-item">
                <div class="pub-item-head">
                  <span class="tm-pill" :class="KIND_TONE[item.kind]">{{ KIND_LABEL[item.kind] }}</span>
                  <span v-if="item.incompatible" class="tm-pill red incompat">Incompatível</span>
                  <strong>{{ item.title }}</strong>
                </div>
                <div v-if="item.detail" class="tm-hint">{{ item.detail }}</div>
              </li>
            </ul>
            <div v-if="hasRemovedField(s.items)" class="tm-hint">Respostas já registradas continuam guardadas nas solicitações existentes.</div>
          </section>
        </template>
      </template>
    </div>

    <template #footer>
      <button v-if="diff && diff.against !== null" class="tm-btn ghost pdf" type="button" :disabled="pdfBusy" @click="downloadPdf"><i class="pi pi-download" aria-hidden="true" /> Baixar em PDF</button>
      <span style="flex:1" />
      <button class="tm-btn" type="button" @click="emit('update:visible', false)">Voltar</button>
      <button class="tm-btn primary" type="button" :disabled="busy" @click="confirm"><i class="pi pi-send" aria-hidden="true" /> {{ publishLabel }}</button>
    </template>
  </Dialog>
</template>

<style scoped>
.pub-tabs { display: flex; gap: 4px; border-bottom: 1px solid var(--line); margin-bottom: 14px; }
.pub-tabs button { border: 0; background: none; padding: 8px 14px; cursor: pointer; font: inherit; color: var(--muted); border-bottom: 2px solid transparent; }
.pub-tabs button.on { color: var(--ink); border-bottom-color: var(--accent); font-weight: 600; }
.pub-body { min-height: 120px; max-height: 60vh; overflow: auto; }
.pub-text { margin: 0 0 10px; font-size: 13px; }
.pub-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 14px; }
.pub-section { margin-bottom: 16px; }
.pub-section h3 { font-size: 13px; margin: 0 0 6px; }
.pub-section ul { list-style: none; margin: 0; padding: 0; }
.pub-item { padding: 8px 0; border-top: 1px solid var(--line); }
.pub-item-head { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; font-size: 13px; }
.incompat { font-weight: 600; }
.pub-fail { color: var(--red); }
.pub-ok { background: var(--green-soft); color: var(--green); }
.pub-opts { border: 0; padding: 0; margin: 14px 0 0; min-width: 0; }
.pub-opts legend { font-size: 13px; font-weight: 600; padding: 0 0 6px; }
.pdf { margin-right: auto; }
:deep(.p-dialog-footer) { display: flex; align-items: center; gap: 8px; }
</style>
