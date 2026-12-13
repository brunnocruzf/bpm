<script setup lang="ts">
/**
 * Configurações → Autenticação — usuários e grupos, com o Google Workspace (ADR-0040). Conta de serviço com delegação
 * em todo o domínio (somente leitura), importação por enumeração completa (o Google não tem delta), trava de remoção em
 * toda rodada e mapeamento explícito grupo → raia/papéis. A chave JSON da conta de serviço é somente escrita.
 */
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import MultiSelect from 'primevue/multiselect'
import { api, ApiError } from '@/api/http'
import type { SyncRun } from '@/api/types'
import { fmtDateTime } from '@/composables/format'
import { useNotify } from '@/composables/notify'
import { useSetting } from '@/composables/useSetting'
import SettingHeader from '@/components/settings/SettingHeader.vue'

const emit = defineEmits<{ changed: [] }>()
const { setting, saving, err, load, save, action } = useSetting<any>('google/directory')
const notify = useNotify()
const inUse = ref(false)

const form = reactive({
  enabled: false, transport: 'google', customerId: 'my_customer', adminEmail: '',
  scope: 'groups' as 'groups' | 'all', groups: [] as { id: string; name: string }[], includeSuspended: false, scheduleMinutes: 0, staleAfterHours: 48,
  checklist: { apiEnabled: false, serviceAccount: false, delegation: false, readOnlyScopes: false } as Record<string, boolean>,
})
const secret = reactive({ serviceAccountJson: '' })
const newGroup = reactive({ id: '', name: '' })
const confirmAll = ref(false)
const needsAllConfirmation = computed(() => form.scope === 'all' && setting.value?.value?.scope !== 'all')

interface Overview { lastSuccessAt: string | null; nextRunAt: string | null; alerts: { code: string; message: string }[]; counts: { users: number; activeUsers: number; groups: number; memberships: number } }
const runs = ref<SyncRun[]>([])
const overview = ref<Overview | null>(null)
const detail = ref<SyncRun | null>(null)
let poll: number | undefined

interface Mapping { id: string; entraGroupId: string; entraGroupName: string | null; tmsaGroupKey: string | null; tmsaRoles: string[]; privileged: boolean; enabled: boolean; justification: string | null; createdBy: string | null }
const mappings = ref<Mapping[]>([])
const roles = ref<string[]>([])
const privilegedRoles = ref<string[]>([])
const tmsaGroups = ref<{ key: string; name: string }[]>([])
const importedGroups = ref<{ objectId: string; name: string | null; members: number; removed: boolean }[]>([])
const mapForm = reactive({ entraGroupId: '', tmsaGroupKey: '', tmsaRoles: [] as string[], privileged: false, justification: '' })
const mapErrors = ref<Record<string, string[]>>({})

const CHECKLIST = [
  { key: 'apiEnabled', label: 'Admin SDK API ativada no projeto do Google Cloud (APIs e serviços → Biblioteca).' },
  { key: 'serviceAccount', label: 'Conta de serviço criada e chave JSON gerada (somente você guarda o arquivo; aqui ele é somente escrita).' },
  { key: 'delegation', label: 'Delegação em todo o domínio: ID do cliente da conta de serviço autorizado no Admin Console (Segurança → Controles de API).' },
  { key: 'readOnlyScopes', label: 'Somente os três escopos de LEITURA abaixo; nenhum escopo de escrita no diretório.' },
]
const needsPrivilegedFlag = computed(() => mapForm.tmsaRoles.some((r) => privilegedRoles.value.includes(r)))
const activeRun = computed(() => runs.value.find((r) => r.status === 'queued' || r.status === 'running'))
const sa = computed(() => setting.value?.value?.serviceAccount as { clientEmail: string; clientId: string; projectId: string } | null)
const scopes = computed<string[]>(() => setting.value?.value?.scopes ?? [])
const credentialOk = computed(() => !!setting.value?.value?.credential?.configured)

function fill() {
  const v = setting.value?.value
  if (!v) return
  Object.assign(form, {
    enabled: v.enabled, transport: v.transport, customerId: v.customerId, adminEmail: v.adminEmail, scope: v.scope ?? 'groups',
    groups: (v.groups ?? []).map((g: any) => ({ ...g })), includeSuspended: v.includeSuspended, scheduleMinutes: v.scheduleMinutes, staleAfterHours: v.staleAfterHours,
    checklist: { ...form.checklist, ...(v.checklist ?? {}) },
  })
  confirmAll.value = false
}
watch(setting, fill)

async function loadRuns() {
  const res = await api<{ data: SyncRun[]; overview: Overview }>('/admin/google/sync/runs')
  runs.value = res.data
  overview.value = res.overview
  window.clearTimeout(poll)
  if (activeRun.value) poll = window.setTimeout(loadRuns, 2500)
}
async function loadMappings() {
  const res = await api<{ data: Mapping[]; roles: string[]; privilegedRoles: string[]; groups: { key: string; name: string }[] }>('/admin/google/mappings')
  mappings.value = res.data
  roles.value = res.roles
  privilegedRoles.value = res.privilegedRoles
  tmsaGroups.value = res.groups
  importedGroups.value = (await api<{ data: any[] }>('/admin/google/groups')).data
}
onMounted(async () => {
  await load()
  try {
    const p = await api<{ value: { effective: string } }>('/admin/settings/identity/provider')
    inUse.value = p.value.effective === 'google'
  } catch { inUse.value = false }
  // importação, histórico e mapeamentos só existem com o Google como provedor (o servidor responde 404 antes disso)
  if (inUse.value) await Promise.all([loadRuns(), loadMappings()])
})
onBeforeUnmount(() => window.clearTimeout(poll))

function addGroup() {
  const id = newGroup.id.trim().toLowerCase()
  if (!id || form.groups.some((g) => g.id === id)) return
  form.groups.push({ id, name: newGroup.name.trim() })
  newGroup.id = ''
  newGroup.name = ''
}
function useMockGroups() {
  form.transport = 'mock'
  form.scope = 'all'
  confirmAll.value = true
}

function readKeyFile(e: Event) {
  const file = (e.target as HTMLInputElement).files?.[0]
  if (!file) return
  void file.text().then((t) => { secret.serviceAccountJson = t })
}

async function submit() {
  const body: Record<string, unknown> = { ...form }
  if (secret.serviceAccountJson.trim()) body.serviceAccountJson = secret.serviceAccountJson
  if (needsAllConfirmation.value) body.confirmAllDirectory = confirmAll.value
  if (await save(body)) {
    secret.serviceAccountJson = ''
    emit('changed')
  }
}
async function removeKey() {
  if (await save({ removeCredential: true }, 'Chave da conta de serviço removida.')) emit('changed')
}
async function test() {
  if (await action('google/directory/test')) emit('changed')
}
async function run(kind: 'preview' | 'full') {
  try {
    const r = await api<SyncRun>(kind === 'preview' ? '/admin/google/sync/preview' : '/admin/google/sync/run', { method: 'POST' })
    notify.info(kind === 'preview' ? 'Prévia em execução no servidor (nenhuma alteração será gravada).' : 'Importação solicitada; executa no worker.')
    await loadRuns()
    if (r.status !== 'queued' && r.status !== 'running') await openRun(r.id)
  } catch (e) {
    notify.error(e)
  }
}
async function openRun(id: string) {
  detail.value = await api<SyncRun>(`/admin/google/sync/runs/${id}`)
}

async function addMapping() {
  mapErrors.value = {}
  try {
    const name = importedGroups.value.find((g) => g.objectId === mapForm.entraGroupId)?.name ?? null
    await api('/admin/google/mappings', { method: 'POST', body: { ...mapForm, entraGroupName: name, tmsaGroupKey: mapForm.tmsaGroupKey || null } })
    Object.assign(mapForm, { entraGroupId: '', tmsaGroupKey: '', tmsaRoles: [], privileged: false, justification: '' })
    notify.success('Mapeamento criado; papéis recalculados.')
    await loadMappings()
  } catch (e) {
    if (e instanceof ApiError) mapErrors.value = e.errors
    notify.error(e)
  }
}
async function toggleMapping(m: Mapping) {
  try {
    await api(`/admin/google/mappings/${m.id}`, { method: 'PATCH', body: { enabled: !m.enabled } })
    await loadMappings()
  } catch (e) { notify.error(e) }
}
async function removeMapping(m: Mapping) {
  try {
    await api(`/admin/google/mappings/${m.id}`, { method: 'DELETE' })
    await loadMappings()
  } catch (e) { notify.error(e) }
}

const RUN_TONE: Record<string, string> = { queued: 'neutral', running: 'blue', completed: 'green', partial: 'amber', failed: 'red', blocked: 'red' }
const RUN_LABEL: Record<string, string> = { queued: 'Na fila', running: 'Em andamento', completed: 'Concluída', partial: 'Parcial', failed: 'Falha', blocked: 'Bloqueada (trava)' }
const MODE_LABEL: Record<string, string> = { preview: 'Prévia', full: 'Completa' }
const TOTAL_LABEL: Record<string, string> = {
  created: 'Usuários criados', updated: 'Usuários atualizados', disabled: 'Usuários desativados', reenabled: 'Usuários reativados', unchanged: 'Usuários inalterados',
  skipped: 'Ignorados', excluded: 'Ignorados por política (suspenso/fora do domínio)', groups: 'Grupos lidos', groups_removed: 'Grupos removidos',
  memberships_added: 'Vínculos adicionados', memberships_removed: 'Vínculos removidos', roles_changed: 'Acessos efetivos alterados', pages: 'Páginas lidas do Google',
  fetched: 'Usuários lidos do domínio', errors: 'Erros por registro',
}
const allGroupOptions = computed(() => importedGroups.value.filter((g) => !g.removed).map((g) => ({ id: g.objectId, name: g.name || g.objectId })))
</script>

<template>
  <SettingHeader :setting="setting" title="Google Workspace — usuários e grupos" subtitle="Conta de serviço com delegação em todo o domínio (somente leitura) lê usuários, grupos e membros no Admin SDK. O Google não tem delta: cada rodada lê o domínio inteiro e só grava depois de ler tudo." />

  <p v-if="!inUse" class="tm-note" role="note" style="margin-top:0">
    <i class="pi pi-info-circle" aria-hidden="true" /><span>Você pode preparar e testar a conexão agora. A importação, o histórico e os mapeamentos só ficam disponíveis quando o <strong>Google Workspace for o provedor em uso</strong> (escolha no topo da página).</span>
  </p>

  <section v-if="inUse && overview" class="ov" aria-label="Resumo da importação">
    <div class="tm-panel"><div class="tm-panel-body"><div class="tm-hint">Última importação concluída</div><strong>{{ overview.lastSuccessAt ? fmtDateTime(overview.lastSuccessAt) : '—' }}</strong></div></div>
    <div class="tm-panel"><div class="tm-panel-body"><div class="tm-hint">Próxima agendada</div><strong>{{ overview.nextRunAt ? fmtDateTime(overview.nextRunAt) : 'manual' }}</strong></div></div>
    <div class="tm-panel"><div class="tm-panel-body"><div class="tm-hint">Usuários importados</div><strong>{{ overview.counts.activeUsers }} ativos de {{ overview.counts.users }}</strong></div></div>
    <div class="tm-panel"><div class="tm-panel-body"><div class="tm-hint">Grupos / vínculos</div><strong>{{ overview.counts.groups }} / {{ overview.counts.memberships }}</strong></div></div>
  </section>
  <p v-for="a in overview?.alerts ?? []" :key="a.code" class="tm-note err" role="alert"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span><code>{{ a.code }}</code> — {{ a.message }}</span></p>

  <div class="grid">
    <section class="tm-panel">
      <div class="tm-panel-head"><div class="tm-panel-title">Configuração da importação</div></div>
      <div class="tm-panel-body">
        <label class="check"><input v-model="form.enabled" type="checkbox" /> <span>Importação habilitada (a prévia funciona mesmo desabilitada).</span></label>
        <div class="two">
          <div class="tm-field"><label for="gd-admin">Administrador a impersonar <span class="tm-req">*</span></label><input id="gd-admin" v-model="form.adminEmail" placeholder="admin@suaempresa.com.br" /><div v-if="err('adminEmail')" class="tm-hint err">{{ err('adminEmail') }}</div><div class="tm-hint">Super administrador (ou com leitura de usuários e grupos), ativo.</div></div>
          <div class="tm-field"><label for="gd-cust">ID do cliente do Workspace</label><input id="gd-cust" v-model="form.customerId" /><div v-if="err('customerId')" class="tm-hint err">{{ err('customerId') }}</div><div class="tm-hint"><code>my_customer</code> serve na maioria dos casos.</div></div>
        </div>

        <div class="tm-field">
          <label for="gd-key">Chave JSON da conta de serviço <span class="tm-req">*</span></label>
          <div v-if="credentialOk && sa" class="tm-note" style="margin:0 0 6px"><i class="pi pi-key" aria-hidden="true" /><span>Chave gravada para <code>{{ sa.clientEmail }}</code> (projeto <code>{{ sa.projectId || '—' }}</code>). Nunca é exibida de novo.
            <button class="tm-link-btn" type="button" :disabled="saving" @click="removeKey">Remover a chave</button></span></div>
          <textarea id="gd-key" v-model="secret.serviceAccountJson" rows="3" spellcheck="false" autocomplete="off" placeholder='Cole o conteúdo do arquivo .json (somente escrita) ou escolha o arquivo abaixo' />
          <input type="file" accept=".json,application/json" aria-label="Arquivo JSON da conta de serviço" @change="readKeyFile" />
          <div v-if="err('serviceAccountJson')" class="tm-hint err">{{ err('serviceAccountJson') }}</div>
        </div>

        <div class="tm-field"><label>Quem importar</label>
          <div class="two">
            <label class="check"><input v-model="form.scope" type="radio" value="groups" /> <span>Só membros de grupos escolhidos</span></label>
            <label class="check"><input v-model="form.scope" type="radio" value="all" /> <span>Todo o domínio (todos os grupos e usuários)</span></label>
          </div>
          <div v-if="needsAllConfirmation" class="check"><input id="gd-all" v-model="confirmAll" type="checkbox" /> <label for="gd-all">Confirmo importar nome, e-mail e departamento de todo o domínio.</label></div>
          <div v-if="err('scope')" class="tm-hint err">{{ err('scope') }}</div>
        </div>
        <template v-if="form.scope === 'groups'">
          <table v-if="form.groups.length" class="tbl"><tbody>
            <tr v-for="g in form.groups" :key="g.id"><td>{{ g.name || '—' }}</td><td><code>{{ g.id }}</code></td><td><button class="tm-link-btn" type="button" @click="form.groups = form.groups.filter((x) => x.id !== g.id)">Remover</button></td></tr>
          </tbody></table>
          <div class="add"><input v-model="newGroup.id" aria-label="E-mail ou ID do grupo" placeholder="e-mail do grupo (compras@suaempresa.com.br) ou ID" @keyup.enter="addGroup" /><input v-model="newGroup.name" aria-label="Nome do grupo (opcional)" placeholder="Nome (opcional)" /><button class="tm-btn small" type="button" @click="addGroup">Adicionar</button></div>
          <div v-if="err('groups')" class="tm-hint err">{{ err('groups') }}</div>
        </template>

        <div class="two">
          <div class="tm-field"><label for="gd-sched">Periodicidade</label>
            <select id="gd-sched" v-model.number="form.scheduleMinutes"><option :value="0">Somente manual</option><option :value="60">A cada hora</option><option :value="240">A cada 4 horas</option><option :value="720">A cada 12 horas</option><option :value="1440">Diária</option></select>
            <div class="tm-hint">Cada rodada lê o domínio inteiro; domínios grandes preferem periodicidade maior.</div></div>
          <div class="tm-field"><label for="gd-stale">Alertar sem importar por (horas)</label><input id="gd-stale" v-model.number="form.staleAfterHours" type="number" min="1" max="720" /></div>
        </div>
        <label class="check"><input v-model="form.includeSuspended" type="checkbox" /> <span>Importar também contas suspensas (entram desativadas).</span></label>
        <div class="tm-actions">
          <button class="tm-btn primary" :disabled="saving" @click="submit">Salvar</button>
          <button v-if="!credentialOk" class="tm-btn small ghost" type="button" @click="useMockGroups">Usar diretório fictício (somente fora de produção)</button>
        </div>
        <div v-if="form.transport === 'mock'" class="tm-hint">Transporte: <strong>diretório fictício</strong> (domínio mock.example). O servidor recusa em produção.</div>
        <div v-if="err('transport')" class="tm-hint err">{{ err('transport') }}</div>
      </div>
    </section>

    <section class="tm-panel">
      <div class="tm-panel-head"><div class="tm-panel-title">Passo a passo no Google</div></div>
      <div class="tm-panel-body">
        <label v-for="c in CHECKLIST" :key="c.key" class="check"><input v-model="form.checklist[c.key]" type="checkbox" /> <span>{{ c.label }}</span></label>
        <div v-if="sa" class="deleg">
          <strong>Delegação em todo o domínio (Admin Console)</strong>
          <p class="tm-hint">Segurança → Controles de API → Delegação em todo o domínio → Adicionar novo.</p>
          <div class="tm-hint">ID do cliente</div><code class="block">{{ sa.clientId }}</code>
          <div class="tm-hint">Escopos OAuth (somente leitura)</div>
          <code v-for="s in scopes" :key="s" class="block">{{ s }}</code>
        </div>
        <p v-else class="tm-hint">Envie a chave JSON e salve: a tela mostra o ID do cliente e os escopos a autorizar.</p>
      </div>
      <div class="tm-panel-head" style="border-top:1px solid #edf1f4"><div class="tm-panel-title">Ações</div></div>
      <div class="tm-panel-body steps">
        <div class="step"><strong>1. Testar conexão</strong><span class="tm-muted">Troca a credencial, confirma a delegação e faz uma leitura por escopo.</span><button class="tm-btn small" :disabled="saving" @click="test">Testar conexão e permissões</button></div>
        <div class="step"><strong>2. Prévia</strong><span class="tm-muted">Lê o domínio e mostra o que mudaria, sem gravar nada.</span><button class="tm-btn small" :disabled="!inUse || !!activeRun" @click="run('preview')">Executar prévia</button></div>
        <div class="step"><strong>3. Importar agora</strong><span class="tm-muted">Grava usuários, grupos e vínculos (a trava bloqueia remoções em massa).</span><button class="tm-btn small primary" :disabled="!inUse || !!activeRun || !form.enabled" @click="run('full')">Importar agora</button></div>
        <p v-if="!inUse" class="tm-hint">Prévia e importação ficam disponíveis com o Google em uso.</p>
      </div>
    </section>
  </div>

  <template v-if="inUse">
    <section class="tm-panel" style="margin-top:16px">
      <div class="tm-panel-head"><div class="tm-panel-title">Execuções</div><button class="tm-btn small ghost" @click="loadRuns"><i class="pi pi-refresh" aria-hidden="true" /> Atualizar</button></div>
      <div style="overflow-x:auto"><table class="tm-table">
        <thead><tr><th>Início</th><th>Tipo</th><th>Estado</th><th>Duração</th><th>Criados</th><th>Atualizados</th><th>Desativados</th><th>Inalterados</th><th>Erros</th><th /></tr></thead>
        <tbody>
          <tr v-if="!runs.length"><td colspan="10" class="tm-empty">Nenhuma execução.</td></tr>
          <tr v-for="r in runs" :key="r.id">
            <td>{{ fmtDateTime(r.startedAt ?? r.createdAt) }}<div class="tm-hint">{{ r.requestedBy }} · {{ r.trigger }}</div></td>
            <td>{{ MODE_LABEL[r.mode] ?? r.mode }}<span v-if="r.transport === 'gmock'" class="tm-pill neutral" style="margin-left:4px">fictício</span></td>
            <td><span class="tm-pill" :class="RUN_TONE[r.status]">{{ RUN_LABEL[r.status] }}</span><div v-if="r.errorCode" class="tm-hint"><code>{{ r.errorCode }}</code></div><div v-if="r.errorMessage" class="tm-hint err-msg">{{ r.errorMessage }}</div></td>
            <td>{{ r.durationMs != null ? `${(r.durationMs / 1000).toFixed(1)} s` : '—' }}</td>
            <td>{{ r.totals.created ?? 0 }}</td><td>{{ r.totals.updated ?? 0 }}</td><td>{{ r.totals.disabled ?? 0 }}</td><td>{{ r.totals.unchanged ?? 0 }}</td><td>{{ r.errorsCount }}</td>
            <td><button class="tm-link-btn" @click="openRun(r.id)">Detalhes</button></td>
          </tr>
        </tbody>
      </table></div>
    </section>

    <section class="tm-panel" style="margin-top:16px">
      <div class="tm-panel-head"><div><div class="tm-panel-title">Mapeamentos grupo Google → BPM</div><div class="tm-panel-caption">Negar por padrão: grupo importado sem regra não concede papel nem raia. Papéis privilegiados exigem confirmação e justificativa.</div></div></div>
      <div style="overflow-x:auto"><table class="tm-table">
        <thead><tr><th>Grupo Google</th><th>Raia</th><th>Papéis</th><th>Privilegiado</th><th>Situação</th><th>Criado por</th><th /></tr></thead>
        <tbody>
          <tr v-if="!mappings.length"><td colspan="7" class="tm-empty">Nenhum mapeamento: usuários importados só recebem os papéis padrão.</td></tr>
          <tr v-for="m in mappings" :key="m.id">
            <td>{{ m.entraGroupName || '—' }}<div class="tm-hint"><code>{{ m.entraGroupId }}</code></div></td>
            <td>{{ tmsaGroups.find((g) => g.key === m.tmsaGroupKey)?.name ?? '—' }}</td>
            <td><span v-for="r in m.tmsaRoles" :key="r" class="tm-pill" :class="privilegedRoles.includes(r) ? 'red' : 'neutral'" style="margin:1px">{{ r }}</span></td>
            <td>{{ m.privileged ? 'Sim' : 'Não' }}<div v-if="m.justification" class="tm-hint">{{ m.justification }}</div></td>
            <td>{{ m.enabled ? 'Ativo' : 'Inativo' }}</td><td>{{ m.createdBy }}</td>
            <td class="tm-actions"><button class="tm-link-btn" @click="toggleMapping(m)">{{ m.enabled ? 'Desativar' : 'Ativar' }}</button><button class="tm-link-btn" style="color:var(--red)" @click="removeMapping(m)">Remover</button></td>
          </tr>
        </tbody>
      </table></div>
      <div class="tm-panel-body map-form">
        <div class="tm-field"><label for="gm-g">Grupo Google (já importado)</label><select id="gm-g" v-model="mapForm.entraGroupId"><option value="">Selecione...</option><option v-for="g in allGroupOptions" :key="g.id" :value="g.id">{{ g.name }}</option></select></div>
        <div class="tm-field"><label for="gm-t">Raia/grupo</label><select id="gm-t" v-model="mapForm.tmsaGroupKey"><option value="">Nenhuma</option><option v-for="g in tmsaGroups" :key="g.key" :value="g.key">{{ g.name }}</option></select></div>
        <div class="tm-field"><label>Papéis</label><MultiSelect v-model="mapForm.tmsaRoles" :options="roles" placeholder="Nenhum" display="chip" style="width:100%" aria-label="Papéis" /></div>
        <label v-if="needsPrivilegedFlag" class="check"><input v-model="mapForm.privileged" type="checkbox" /> <span>Confirmo que este grupo deve receber papel privilegiado</span></label>
        <div v-if="needsPrivilegedFlag" class="tm-field"><label for="gm-j">Justificativa (aprovação)</label><input id="gm-j" v-model="mapForm.justification" /></div>
        <div v-if="Object.keys(mapErrors).length" class="tm-hint err">{{ Object.values(mapErrors)[0]?.[0] }}</div>
        <button class="tm-btn primary small" :disabled="!mapForm.entraGroupId" @click="addMapping">Adicionar mapeamento</button>
      </div>
      <p v-if="!allGroupOptions.length" class="tm-hint" style="padding:0 16px 12px">Os grupos aparecem aqui depois da primeira prévia ou importação.</p>
    </section>
  </template>

  <Dialog :visible="!!detail" modal :header="detail ? `Execução — ${MODE_LABEL[detail.mode] ?? detail.mode} (${RUN_LABEL[detail.status]})` : ''" :style="{ width: 'min(820px, 95vw)' }" @update:visible="(v) => { if (!v) detail = null }">
    <template v-if="detail">
      <p v-if="detail.errorMessage" class="tm-note err"><i class="pi pi-times-circle" aria-hidden="true" /><span><strong v-if="detail.errorCode"><code>{{ detail.errorCode }}</code> — </strong>{{ detail.errorMessage }}</span></p>
      <div v-if="detail.explain" class="tm-note warn"><i class="pi pi-question-circle" aria-hidden="true" /><span><strong>{{ detail.explain.title }}.</strong> {{ detail.explain.cause }}<br /><strong>O que fazer:</strong> {{ detail.explain.action }}</span></div>
      <template v-if="detail.log?.length">
        <h2 style="margin:14px 0 6px">Log da execução ({{ detail.log.length }} etapa(s))</h2>
        <ol class="runlog">
          <li v-for="(l, i) in detail.log" :key="i" :class="l.level">
            <span class="t">+{{ (l.ms / 1000).toFixed(1) }} s</span>
            <i class="pi" :class="l.level === 'success' ? 'pi-check' : l.level === 'error' ? 'pi-times' : l.level === 'warning' ? 'pi-exclamation-triangle' : 'pi-angle-right'" aria-hidden="true" />
            <span>{{ l.message }}<code v-if="l.data?.code" style="margin-left:6px">{{ l.data.code }}</code></span>
          </li>
        </ol>
      </template>
      <h2 style="margin:14px 0 6px">Totais</h2>
      <dl class="tm-kv"><template v-for="(v, k) in detail.totals" :key="k"><dt>{{ TOTAL_LABEL[k] ?? k }}</dt><dd>{{ v }}</dd></template><dt>Correlation ID</dt><dd><code>{{ detail.correlationId }}</code></dd></dl>
      <template v-if="detail.plan?.changes?.length">
        <h2 style="margin:14px 0 6px">Mudanças planejadas (prévia)</h2>
        <p class="tm-hint">{{ detail.plan.note }}</p>
        <table class="tbl"><tbody><tr v-for="(c, i) in detail.plan.changes" :key="i"><td>{{ c.action }}</td><td>{{ c.type }}</td><td>{{ c.label }}</td><td class="tm-muted">{{ c.hint }}</td><td>{{ c.access ? [...c.access.roles, ...c.access.groups].join(', ') : '' }}</td></tr></tbody></table>
      </template>
      <template v-if="detail.errors?.length">
        <h2 style="margin:14px 0 6px">Erros por registro</h2>
        <table class="tbl"><tbody><tr v-for="(e, i) in detail.errors" :key="i"><td>{{ e.type }}</td><td><code>{{ e.id }}</code></td><td>{{ e.code }}</td><td>{{ e.message }}</td></tr></tbody></table>
      </template>
    </template>
  </Dialog>
</template>

<style scoped>
.ov { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; margin-bottom: 10px; }
@media (max-width: 900px) { .ov { grid-template-columns: repeat(2, 1fr); } }
.grid { display: grid; grid-template-columns: minmax(0, 1fr) 380px; gap: 16px; align-items: start; margin-top: 12px; }
@media (max-width: 1300px) { .grid { grid-template-columns: 1fr; } }
.two { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
@media (max-width: 700px) { .two { grid-template-columns: 1fr; } }
.check { display: flex; gap: 8px; align-items: flex-start; font-size: 12px; margin-bottom: 9px; color: #43586a; }
.check input { margin-top: 2px; }
.steps { display: flex; flex-direction: column; gap: 12px; }
.step { display: flex; flex-direction: column; gap: 5px; font-size: 12px; }
.step .tm-btn { align-self: flex-start; }
.tbl { width: 100%; border-collapse: collapse; font-size: 12px; margin-bottom: 8px; }
.tbl td { border-top: 1px solid #edf1f4; padding: 5px; vertical-align: top; }
.add { display: flex; flex-wrap: wrap; gap: 6px; }
.add input { flex: 1; min-width: 160px; height: 32px; border: 1px solid var(--line-strong); border-radius: 7px; padding: 0 8px; font-size: 12px; }
.map-form { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; align-items: end; border-top: 1px solid #edf1f4; }
@media (max-width: 900px) { .map-form { grid-template-columns: 1fr; } }
.deleg { border: 1px solid #edf1f4; border-radius: 8px; padding: 10px; background: #fbfcfd; display: flex; flex-direction: column; gap: 4px; font-size: 12px; }
.deleg p { margin: 0; }
.block { display: block; overflow-wrap: anywhere; user-select: all; }
.err { color: var(--red); }
.err-msg { color: #87413a; max-width: 260px; }
.runlog { margin: 0; list-style: none; display: flex; flex-direction: column; gap: 4px; font-size: 12px; max-height: 360px; overflow: auto; border: 1px solid #edf1f4; border-radius: 8px; padding: 8px; background: #fbfcfd; }
.runlog li { display: grid; grid-template-columns: 56px 14px 1fr; gap: 6px; align-items: start; }
.runlog .t { color: #8a98a6; font-variant-numeric: tabular-nums; }
.runlog .pi { margin-top: 2px; font-size: 11px; color: #8a98a6; }
.runlog li.success .pi { color: var(--green); }
.runlog li.warning .pi { color: var(--amber); }
.runlog li.error .pi { color: var(--red); }
code { font-size: 10px; background: #eef2f5; padding: 1px 4px; border-radius: 4px; }
</style>
