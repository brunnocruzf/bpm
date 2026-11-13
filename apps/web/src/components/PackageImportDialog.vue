<script setup lang="ts">
import { computed, ref } from 'vue'
import Dialog from 'primevue/dialog'
import { api, errorMessage } from '@/api/http'
import type { PackageApplyResult, PackagePreview } from '@/api/types'
import { useNotify } from '@/composables/notify'

const props = defineProps<{ visible: boolean }>()
const emit = defineEmits<{ 'update:visible': [value: boolean]; imported: [result: PackageApplyResult] }>()
const notify = useNotify()
const file = ref<File | null>(null)
const preview = ref<PackagePreview | null>(null)
const loading = ref(false)
const applying = ref(false)
const mode = ref<'new_version' | 'new_flow'>('new_flow')
const newKey = ref('')
const newName = ref('')
const newPrefix = ref('')
const groupActions = ref<Record<string, { action: string; to?: string }>>({})
const operationActions = ref<Record<string, { action: string; to?: string }>>({})

const canApply = computed(() => !!file.value && !!preview.value && !applying.value && (!preview.value.destination.flowExists || mode.value === 'new_version' || !!newKey.value))
function close() {
  if (!loading.value && !applying.value) emit('update:visible', false)
}
function choose(event: Event) {
  const input = event.target as HTMLInputElement
  file.value = input.files?.[0] ?? null
  preview.value = null
}
function setDefaultSelections(p: PackagePreview) {
  mode.value = p.destination.defaultMode
  newKey.value = p.destination.suggestedKey
  newName.value = p.flow.name
  newPrefix.value = p.flow.prefix
  groupActions.value = Object.fromEntries(p.groups.missing.map((g) => [g.key, { action: g.default }]))
  operationActions.value = Object.fromEntries(p.operations.missing.map((o) => [o.operation, { action: o.default }]))
}
async function inspect() {
  if (!file.value) return
  loading.value = true
  try {
    const body = new FormData()
    body.append('file', file.value)
    const result = await api<PackagePreview>('/flows/import/preview', { method: 'POST', body })
    preview.value = result
    setDefaultSelections(result)
  } catch (e) {
    notify.error(e, 'Não foi possível conferir o pacote')
  } finally { loading.value = false }
}
async function apply() {
  if (!file.value || !preview.value) return
  applying.value = true
  try {
    const body = new FormData()
    body.append('file', file.value)
    body.append('target', JSON.stringify({ mode: mode.value, key: mode.value === 'new_version' ? preview.value.flow.key : newKey.value, name: newName.value, prefix: newPrefix.value }))
    body.append('resolutions', JSON.stringify({ groups: groupActions.value, operations: operationActions.value }))
    body.append('expectedHash', preview.value.package.hash)
    const result = await api<PackageApplyResult>('/flows/import/apply', { method: 'POST', body })
    notify.success('Pacote importado como rascunho.')
    emit('imported', result)
    close()
  } catch (e) {
    notify.error(e, errorMessage(e))
  } finally { applying.value = false }
}
</script>

<template>
  <Dialog :visible="props.visible" modal header="Importar pacote de processo" :style="{ width: 'min(780px, 96vw)' }" @update:visible="(v: boolean) => emit('update:visible', v)">
    <div class="tm-field">
      <label for="package-file">Arquivo .bpmpkg</label>
      <input id="package-file" type="file" accept=".bpmpkg,application/zip" @change="choose" />
    </div>
    <div v-if="file && !preview" class="tm-actions package-actions">
      <button class="tm-btn primary" :disabled="loading" @click="inspect"><i class="pi pi-search" /> {{ loading ? 'Conferindo…' : 'Conferir pacote' }}</button>
    </div>
    <template v-if="preview">
      <div class="tm-note" style="margin-top:12px"><i class="pi pi-check-circle" /><span><b>{{ preview.package.fileName }}</b> · hash <code>{{ preview.package.hash.slice(0, 16) }}…</code> · {{ preview.counts.stages }} etapas, {{ preview.counts.forms }} formulários e {{ preview.counts.notifications }} notificações.</span></div>
      <div class="package-grid">
        <div class="tm-field"><label>Destino</label><select v-model="mode"><option value="new_flow">Novo fluxo</option><option value="new_version" :disabled="!preview.destination.flowExists || !!preview.destination.newVersionBlockedReason">Nova versão de {{ preview.destination.flow?.name ?? preview.flow.name }}</option></select><div v-if="preview.destination.newVersionBlockedReason" class="tm-hint">{{ preview.destination.newVersionBlockedReason }}</div></div>
        <div class="tm-field"><label>Chave do fluxo</label><input v-model="newKey" :disabled="mode === 'new_version'" /></div>
        <div class="tm-field"><label>Nome</label><input v-model="newName" /></div>
        <div class="tm-field"><label>Prefixo</label><input v-model="newPrefix" maxlength="6" /></div>
      </div>
      <section v-if="preview.groups.missing.length" class="package-section">
        <h3>Grupos que não existem no destino</h3>
        <div v-for="group in preview.groups.missing" :key="group.key" class="package-resolution">
          <span><b>{{ group.name }}</b><small>{{ group.usedIn }} referência(s)</small></span>
          <select v-model="groupActions[group.key].action"><option value="create_empty">Criar grupo vazio</option><option value="map">Mapear</option><option value="pending">Deixar pendente</option></select>
          <input v-if="groupActions[group.key]?.action === 'map'" v-model="groupActions[group.key].to" placeholder="Chave do grupo destino" />
        </div>
      </section>
      <section v-if="preview.operations.missing.length" class="package-section">
        <h3>Integrações que não existem no destino</h3>
        <div v-for="operation in preview.operations.missing" :key="operation.operation" class="package-resolution">
          <span><b>{{ operation.label }}</b><small>{{ operation.kind === 'lookup' ? 'Consulta' : 'Tarefa' }} · {{ operation.usedIn }} referência(s)</small></span>
          <select v-model="operationActions[operation.operation].action"><option value="map">Mapear</option><option value="pending">Deixar pendente</option></select>
          <select v-if="operationActions[operation.operation]?.action === 'map'" v-model="operationActions[operation.operation].to"><option value="">Selecione uma operação</option><option v-for="candidate in operation.candidates" :key="candidate.operation" :value="candidate.operation">{{ candidate.label }}</option></select>
        </div>
      </section>
      <div v-if="preview.pendingCount" class="tm-note warn"><i class="pi pi-exclamation-triangle" /><span>{{ preview.pendingCount }} referência(s) ainda ficarão pendentes e aparecerão como erro de validação do rascunho.</span></div>
      <div v-if="preview.notIncluded.length" class="tm-hint">Não incluído no pacote: {{ preview.notIncluded.join(', ') }}.</div>
    </template>
    <template #footer>
      <button class="tm-btn" @click="close">Fechar</button>
      <button v-if="preview" class="tm-btn primary" :disabled="!canApply" @click="apply"><i class="pi pi-upload" /> {{ applying ? 'Importando…' : 'Importar como rascunho' }}</button>
    </template>
  </Dialog>
</template>

<style scoped>
.package-actions { margin-top: 12px; }
.package-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin-top: 12px; }
.package-section { margin-top: 18px; }
.package-section h3 { margin: 0 0 8px; font-size: 13px; color: var(--ink); }
.package-resolution { display: grid; grid-template-columns: minmax(0, 1fr) 170px minmax(150px, 0.8fr); gap: 8px; align-items: center; padding: 8px 0; border-top: 1px solid var(--line); }
.package-resolution span { display: flex; flex-direction: column; min-width: 0; }
.package-resolution small { color: var(--muted); font-size: 11px; }
@media (max-width: 620px) { .package-grid, .package-resolution { grid-template-columns: 1fr; } }
</style>
