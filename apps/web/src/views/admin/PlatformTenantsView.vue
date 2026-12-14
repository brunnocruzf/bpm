<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import Dialog from 'primevue/dialog'
import { api, ApiError, errorMessage } from '@/api/http'
import { useNotify } from '@/composables/notify'
import { fmtDateTime } from '@/composables/format'

type TenantStatus = 'provisioning' | 'active' | 'suspended' | 'decommissioning' | 'archived'
type DomainStatus = 'pending' | 'active' | 'suspended' | 'released'
interface Domain { id: string; hostname: string; isPrimary: boolean; status: DomainStatus; verifiedAt: string | null; releasedAt: string | null }
interface Tenant { id: string; slug: string; name: string; status: TenantStatus; strategy: string; isLegacy: boolean; users: number; createdAt: string | null; domains: Domain[] }
interface Readiness { dataFoundation: boolean; dataFoundationProblems: string[]; rlsEnforced: boolean; strategy: string; trustedProxiesRestricted: boolean; baseDomainSet: boolean }
interface Meta { multiTenantEnabled: boolean; baseDomain: string | null; reservedSlugs: string[]; readiness?: Readiness }
interface IdProvider { id: string; kind: string; externalTenantId: string; issuer: string; audience: string | null; clientId: string | null; authorityHost: string; emailDomains: string[]; status: string }
interface Integration { allowedHosts: string[]; axDataAreaId: string | null; ceiling: string[] }
interface Usage { users: number; activeUsers: number; flows: number; instances: number; runningInstances: number; attachments: number; attachmentBytes: number; reportsLast24h: number; lastAuditAt: string | null }
interface SupportItem { id: string; tenantId: string; tenantName: string | null; tenantSlug: string | null; justification: string; minutes: number; status: string; decidedByName: string | null; startsAt: string | null; expiresAt: string | null; uses: number; createdAt: string | null }
interface ExportItem { id: string; profile: string; status: string; bytes: number | null; rows: number | null; blobs: number | null; sha256: string | null; verifiedAt: string | null; error: string | null; requestedByName: string | null; createdAt: string | null; finishedAt: string | null }
interface PurgeItem { id: string; status: string; requestedByName: string | null; approvedByName: string | null; approvedAt: string | null; executedAt: string | null; rowsDeleted: number | null; createdAt: string | null }
interface Ingress { enabled: boolean; state?: 'none' | 'queued' | 'working' | 'ok' | 'error'; message?: string | null; certificate?: { valid: boolean; expiresAt: string | null; error: string | null } }
interface DnsCheck { hostname: string; records: string[]; resolves: boolean; ingress?: Ingress }

const notify = useNotify()
const tenants = ref<Tenant[]>([])
const meta = ref<Meta>({ multiTenantEnabled: false, baseDomain: null, reservedSlugs: [] })
const loading = ref(false)
const error = ref('')

const TENANT_STATUS: Record<TenantStatus, { label: string; tone: string }> = {
  provisioning: { label: 'Em provisionamento', tone: 'amber' },
  active: { label: 'Ativo', tone: 'green' },
  suspended: { label: 'Suspenso', tone: 'red' },
  decommissioning: { label: 'Em encerramento', tone: 'violet' },
  archived: { label: 'Arquivado', tone: 'neutral' },
}
const DOMAIN_STATUS: Record<DomainStatus, { label: string; tone: string }> = {
  pending: { label: 'Aguardando', tone: 'amber' },
  active: { label: 'Ativo', tone: 'green' },
  suspended: { label: 'Suspenso', tone: 'red' },
  released: { label: 'Liberado', tone: 'neutral' },
}

const SLUG_RE = /^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/

async function load() {
  loading.value = true
  error.value = ''
  try {
    const res = await api<{ data: Tenant[]; meta: Meta }>('/platform/tenants')
    tenants.value = res.data
    meta.value = res.meta
    if (managing.value) managing.value = res.data.find((t) => t.id === managing.value?.id) ?? null
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}
onMounted(load)

// ---- criar ----
const createOpen = ref(false)
const creating = ref(false)
const draft = ref({ name: '', slug: '', hostname: '' })
const slugTouched = ref(false)
const hostTouched = ref(false)
const createErrors = ref<Record<string, string[]>>({})

function slugify(text: string): string {
  return text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 63)
}
const suggestedHost = (slug: string) => (slug && meta.value.baseDomain ? `${slug}.${meta.value.baseDomain}` : '')

function openCreate() {
  draft.value = { name: '', slug: '', hostname: '' }
  slugTouched.value = false
  hostTouched.value = false
  createErrors.value = {}
  createOpen.value = true
}
function onNameInput() {
  if (!slugTouched.value) draft.value.slug = slugify(draft.value.name)
  if (!hostTouched.value) draft.value.hostname = suggestedHost(draft.value.slug)
}
function onSlugInput() {
  slugTouched.value = true
  draft.value.slug = draft.value.slug.toLowerCase()
  if (!hostTouched.value) draft.value.hostname = suggestedHost(draft.value.slug)
}
const slugProblem = computed(() => {
  const s = draft.value.slug
  if (!s) return ''
  if (!SLUG_RE.test(s)) return 'Use letras minúsculas, números e hífen (não no início nem no fim).'
  if (meta.value.reservedSlugs.includes(s)) return 'Este nome é reservado e não pode ser usado.'
  if (tenants.value.some((t) => t.slug === s)) return 'Já existe um tenant com este identificador.'
  return ''
})
const canCreate = computed(() => draft.value.name.trim().length >= 2 && draft.value.slug !== '' && !slugProblem.value && !creating.value)

async function create() {
  if (!canCreate.value) return
  creating.value = true
  createErrors.value = {}
  try {
    const body: Record<string, string> = { name: draft.value.name.trim(), slug: draft.value.slug }
    if (draft.value.hostname.trim()) body.hostname = draft.value.hostname.trim()
    const created = await api<{ data: Tenant }>('/platform/tenants', { method: 'POST', body })
    createOpen.value = false
    notify.success(`Tenant "${created.data.name}" criado. Ele fica em provisionamento até ser ativado.`)
    await load()
    managing.value = tenants.value.find((t) => t.id === created.data.id) ?? null
  } catch (e: any) {
    createErrors.value = e?.errors ?? {}
    if (!Object.keys(createErrors.value).length) notify.error(e)
  } finally {
    creating.value = false
  }
}

// ---- gerenciar ----
const managing = ref<Tenant | null>(null)
const nameDraft = ref('')
const newHost = ref('')
const busy = ref(false)
const dns = ref<Record<string, DnsCheck | 'checking'>>({})
const confirmAction = ref<{ title: string; text: string; run: () => Promise<void> } | null>(null)

function manage(t: Tenant) {
  managing.value = t
  nameDraft.value = t.name
  newHost.value = ''
  dns.value = {}
  tab.value = 'domains'
  panelErrors.value = {}
  adminResult.value = null
}
function closeManage() {
  managing.value = null
}

async function run(label: string, fn: () => Promise<unknown>) {
  busy.value = true
  try {
    await fn()
    notify.success(label)
    await load()
    if (managing.value) nameDraft.value = managing.value.name
  } catch (e) {
    notify.error(e)
  } finally {
    busy.value = false
  }
}

const saveName = () => run('Nome atualizado.', () => api(`/platform/tenants/${managing.value!.id}`, { method: 'PATCH', body: { name: nameDraft.value.trim() } }))
const addDomain = () => run('Domínio cadastrado. Ele fica aguardando até ser ativado.', async () => {
  await api(`/platform/tenants/${managing.value!.id}/domains`, { method: 'POST', body: { hostname: newHost.value.trim() } })
  newHost.value = ''
})
const domainAction = (d: Domain, action: 'suspend' | 'make_primary', label: string) =>
  run(label, () => api(`/platform/tenants/${managing.value!.id}/domains/${d.id}`, { method: 'PATCH', body: { action } }))
async function provisionIngress(d: Domain) {
  busy.value = true
  try {
    const res = await api<{ data: DnsCheck }>(`/platform/tenants/${managing.value!.id}/domains/${d.id}/ingress`, { method: 'POST' })
    dns.value = { ...dns.value, [d.id]: res.data }
    notify.success('Pedido enviado ao servidor. O vhost e o certificado ficam prontos em instantes.')
    setTimeout(() => { if (managing.value) void checkDns(d, 1) }, 5000)
  } catch (e) {
    notify.error(e)
  } finally {
    busy.value = false
  }
}
const INGRESS_LABEL: Record<string, string> = { none: 'HTTPS ainda não verificado', queued: 'Pedido na fila do servidor…', working: 'Criando o vhost e o certificado…', ok: 'HTTPS válido', error: 'Falha ao criar o HTTPS' }
async function activateDomain(d: Domain, force = false) {
  busy.value = true
  try {
    await api(`/platform/tenants/${managing.value!.id}/domains/${d.id}`, { method: 'PATCH', body: { action: 'activate', force } })
    notify.success('Endereço ativado.')
    await load()
  } catch (e) {
    if (e instanceof ApiError && e.code === 'ingress_not_ready') {
      ask('O endereço ainda não tem HTTPS', `O vhost e o certificado de “${d.hostname}” ainda não estão prontos (o pedido já foi enviado ao servidor; costuma levar menos de um minuto). Use “Verificar DNS e HTTPS” e ative quando aparecer pronto. Ativar agora só faz sentido se o HTTPS é resolvido por outro meio.`, () => activateDomain(d, true))
    } else if (e instanceof ApiError && e.code === 'dns_not_resolving') {
      ask('O endereço ainda não resolve no DNS', `“${d.hostname}” não tem registro no DNS. Ativar mesmo assim só faz sentido se o nome é resolvido de outra forma (rede interna, arquivo hosts). Crie o registro e o certificado antes de usar o endereço.`, () => activateDomain(d, true))
    } else {
      notify.error(e)
    }
  } finally {
    busy.value = false
  }
}
const releaseDomain = (d: Domain) => run('Domínio liberado.', () => api(`/platform/tenants/${managing.value!.id}/domains/${d.id}/release`, { method: 'POST' }))
const setStatus = (status: TenantStatus, label: string) => run(label, () => api(`/platform/tenants/${managing.value!.id}/status`, { method: 'POST', body: { status } }))

async function checkDns(d: Domain, polls = 0) {
  dns.value = { ...dns.value, [d.id]: 'checking' }
  try {
    const res = await api<{ data: DnsCheck }>(`/platform/tenants/${managing.value!.id}/domains/${d.id}/dns`)
    dns.value = { ...dns.value, [d.id]: res.data }
    // enquanto o agente do servidor cria o vhost e o certificado, volta a conferir sozinho (até ~2 min)
    const st = res.data.ingress?.state
    if (polls < 24 && (st === 'queued' || st === 'working') && managing.value) setTimeout(() => { if (managing.value) void checkDns(d, polls + 1) }, 5000)
  } catch (e) {
    const { [d.id]: _gone, ...rest } = dns.value
    dns.value = rest
    notify.error(e)
  }
}

function ask(title: string, text: string, run: () => Promise<void>) {
  confirmAction.value = { title, text, run }
}
async function confirmed() {
  const action = confirmAction.value
  confirmAction.value = null
  if (action) await action.run()
}


// ---- abas do gerenciamento (MT-11) ----
type Tab = 'domains' | 'identity' | 'integration' | 'usage' | 'support' | 'lifecycle'
const TABS: { key: Tab; label: string }[] = [
  { key: 'domains', label: 'Endereços' },
  { key: 'identity', label: 'Identidade' },
  { key: 'integration', label: 'Integrações' },
  { key: 'usage', label: 'Uso' },
  { key: 'support', label: 'Suporte' },
  { key: 'lifecycle', label: 'Ciclo de vida' },
]
const tab = ref<Tab>('domains')
const providers = ref<IdProvider[]>([])
const idDraft = ref({ externalTenantId: '', clientId: '', emailDomains: '' })
const integration = ref<Integration | null>(null)
const intHosts = ref('')
const intArea = ref('')
const usage = ref<Usage | null>(null)
const supportList = ref<SupportItem[]>([])
const supportMeta = ref<{ selfApproval: boolean; maxMinutes: number }>({ selfApproval: false, maxMinutes: 0 })
const supportDraft = ref({ justification: '', minutes: 60 })
const exportsList = ref<ExportItem[]>([])
const purges = ref<PurgeItem[]>([])
const adminDraft = ref({ name: '', email: '', username: '' })
const adminResult = ref<{ activationUrl: string; expiresAt: string; user: { name: string; email: string } } | null>(null)
const panelErrors = ref<Record<string, string[]>>({})
const base = () => `/platform/tenants/${managing.value!.id}`

async function loadTab(which: Tab = tab.value) {
  if (!managing.value) return
  try {
    if (which === 'identity') providers.value = (await api<{ data: IdProvider[] }>(`${base()}/identity-providers`)).data
    if (which === 'integration') {
      integration.value = (await api<{ data: Integration }>(`${base()}/integration`)).data
      intHosts.value = integration.value.allowedHosts.join('\n')
      intArea.value = integration.value.axDataAreaId ?? ''
    }
    if (which === 'usage') usage.value = (await api<{ data: Usage }>(`${base()}/usage`)).data
    if (which === 'support') {
      const res = await api<{ data: SupportItem[]; meta: { selfApproval: boolean; maxMinutes: number } }>('/platform/support-access')
      supportList.value = res.data.filter((a) => a.tenantId === managing.value!.id)
      supportMeta.value = res.meta
    }
    if (which === 'lifecycle') {
      exportsList.value = (await api<{ data: ExportItem[] }>(`${base()}/exports`)).data
      purges.value = (await api<{ data: PurgeItem[] }>(`${base()}/purge`)).data
    }
  } catch (e) {
    notify.error(e)
  }
}
function selectTab(t: Tab) {
  tab.value = t
  panelErrors.value = {}
  void loadTab(t)
}
async function submitPanel(label: string, fn: () => Promise<unknown>, reload: Tab) {
  busy.value = true
  panelErrors.value = {}
  try {
    await fn()
    notify.success(label)
    await loadTab(reload)
  } catch (e: any) {
    panelErrors.value = e?.errors ?? {}
    if (!Object.keys(panelErrors.value).length) notify.error(e)
  } finally {
    busy.value = false
  }
}
const addProvider = () => submitPanel('Provedor de identidade cadastrado.', async () => {
  const body: Record<string, unknown> = { externalTenantId: idDraft.value.externalTenantId.trim() }
  if (idDraft.value.clientId.trim()) body.clientId = idDraft.value.clientId.trim()
  const domains = idDraft.value.emailDomains.split(/[\s,;]+/).filter(Boolean)
  if (domains.length) body.emailDomains = domains
  await api(`${base()}/identity-providers`, { method: 'POST', body })
  idDraft.value = { externalTenantId: '', clientId: '', emailDomains: '' }
}, 'identity')
const removeProvider = (p: IdProvider) => submitPanel('Provedor removido.', () => api(`${base()}/identity-providers/${p.id}`, { method: 'DELETE' }), 'identity')
const saveIntegration = () => submitPanel('Política de integrações salva.', () => api(`${base()}/integration`, {
  method: 'PUT',
  body: { allowedHosts: intHosts.value.split(/[\s,;]+/).filter(Boolean), axDataAreaId: intArea.value.trim() || null },
}), 'integration')
const requestSupport = () => submitPanel('Pedido de acesso de suporte registrado. Outro operador precisa aprová-lo.', async () => {
  await api(`${base()}/support-access`, { method: 'POST', body: { justification: supportDraft.value.justification.trim(), minutes: supportDraft.value.minutes } })
  supportDraft.value = { justification: '', minutes: 60 }
}, 'support')
const supportAction = (a: SupportItem, action: 'approve' | 'reject' | 'revoke', label: string) => submitPanel(label, () => api(`/platform/support-access/${a.id}/${action}`, { method: 'POST' }), 'support')
async function createAdmin() {
  busy.value = true
  panelErrors.value = {}
  adminResult.value = null
  try {
    const res = await api<{ data: { activationUrl: string; expiresAt: string; user: { name: string; email: string } } }>(`${base()}/first-admin`, { method: 'POST', body: { name: adminDraft.value.name.trim(), email: adminDraft.value.email.trim(), username: adminDraft.value.username.trim() } })
    adminResult.value = res.data
    adminDraft.value = { name: '', email: '', username: '' }
    notify.success('Administrador criado. Copie o link de ativação agora: ele não é mostrado de novo.')
    await load()
  } catch (e: any) {
    panelErrors.value = e?.errors ?? {}
    if (!Object.keys(panelErrors.value).length) notify.error(e)
  } finally {
    busy.value = false
  }
}
const requestExport = (profile: 'delivery' | 'restore') => submitPanel('Exportação solicitada. O pacote fica pronto em instantes.', () => api(`${base()}/exports`, { method: 'POST', body: { profile } }), 'lifecycle')
const requestPurge = () => submitPanel('Pedido de exclusão registrado. Outro operador precisa aprová-lo.', () => api(`${base()}/purge`, { method: 'POST' }), 'lifecycle')
const purgeAction = (p: PurgeItem, action: 'approve' | 'execute', label: string) => submitPanel(label, () => api(`/platform/purge/${p.id}/${action}`, { method: 'POST' }), 'lifecycle')
const fmtBytes = (n: number | null) => (n == null ? '—' : n < 1024 ? `${n} B` : n < 1048576 ? `${(n / 1024).toFixed(1)} KB` : `${(n / 1048576).toFixed(1)} MB`)
const openPurge = computed(() => purges.value.find((p) => p.status === 'pending' || p.status === 'approved') ?? null)
const EXPORT_STATUS: Record<string, string> = { queued: 'Na fila', pending: 'Na fila', running: 'Gerando', completed: 'Pronto', failed: 'Falhou' }
const SUPPORT_STATUS: Record<string, string> = { pending: 'Aguardando aprovação', approved: 'Aprovado', rejected: 'Rejeitado', revoked: 'Revogado', expired: 'Expirado' }

const primary = (t: Tenant) => t.domains.find((d) => d.isPrimary && d.status !== 'released') ?? null
const visibleDomains = (t: Tenant) => t.domains.filter((d) => d.status !== 'released')
const releasedDomains = (t: Tenant) => t.domains.filter((d) => d.status === 'released')
const hasActiveDomain = (t: Tenant) => t.domains.some((d) => d.status === 'active')
</script>

<template>
  <div class="tm-crumbs"><span>Administração</span><span class="sep">›</span><span>Clientes (tenants)</span></div>
  <div class="tm-heading">
    <div>
      <h1>Clientes (tenants)</h1>
      <p class="tm-subtitle">Cadastre cada cliente e o endereço (domínio) pelo qual ele acessa o BPM. Tudo é feito aqui, sem comandos no servidor.</p>
    </div>
    <div class="tm-actions">
      <button class="tm-btn" :disabled="loading" @click="load"><i class="pi pi-refresh" /> Atualizar</button>
      <button class="tm-btn primary" data-new-tenant @click="openCreate"><i class="pi pi-plus" /> Novo tenant</button>
    </div>
  </div>

  <div v-if="!meta.multiTenantEnabled" class="tm-note warn" role="note" data-multitenant-off>
    <i class="pi pi-info-circle" />
    <div>
      <strong>A multiempresa está desligada neste ambiente.</strong>
      Os tenants e domínios cadastrados aqui ficam registrados e prontos, mas ainda não atendem acessos: cada instância continua atendendo só a própria organização.
      A ativação da multiempresa é uma decisão de operação separada.
    </div>
  </div>
  <details v-if="meta.readiness && !meta.multiTenantEnabled" class="tm-note" data-readiness>
    <summary><strong>Pré-requisitos para ligar a multiempresa</strong> — {{ [meta.readiness.dataFoundation, meta.readiness.baseDomainSet, meta.readiness.rlsEnforced, meta.readiness.trustedProxiesRestricted].filter(Boolean).length }} de 4 atendidos</summary>
    <ul>
      <li>{{ meta.readiness.dataFoundation ? 'OK' : 'Falta' }} — todas as tabelas com <code>tenant_id</code> obrigatório (G4)<template v-if="!meta.readiness.dataFoundation">: {{ meta.readiness.dataFoundationProblems.join('; ') }}</template></li>
      <li>{{ meta.readiness.baseDomainSet ? 'OK' : 'Falta' }} — domínio base definido (<code>BPM_TENANT_BASE_DOMAIN</code>, G5)</li>
      <li>{{ meta.readiness.rlsEnforced ? 'OK' : 'Falta' }} — RLS valendo para o papel do banco: sem BYPASSRLS e com a política forçada (G6)<template v-if="!meta.readiness.rlsEnforced">. Hoje não vale (estratégia {{ meta.readiness.strategy }}); para ligar é preciso <code>BPM_TENANCY_STRATEGY=shared+rls</code> e o papel de runtime do banco</template></li>
      <li>{{ meta.readiness.trustedProxiesRestricted ? 'OK' : 'Falta' }} — proxies confiáveis restritos à faixa do ingress (G7)</li>
    </ul>
    <div class="tm-hint">Ligar é um processo formal (runbook de ativação), não uma chave solta: o boot recusa a ativação enquanto algum item faltar.</div>
  </details>
  <div v-if="error" class="tm-note err" role="alert"><i class="pi pi-exclamation-triangle" /><div>{{ error }}</div></div>

  <div class="tm-table-wrap">
    <table class="tm-table" data-tenants-table>
      <thead><tr><th>Cliente</th><th>Estado</th><th>Endereço principal</th><th>Usuários</th><th>Criado em</th><th /></tr></thead>
      <tbody>
        <tr v-for="t in tenants" :key="t.id" :data-tenant="t.slug">
          <td class="tm-strong">{{ t.name }}<div class="tm-flow-sub"><code>{{ t.slug }}</code><span v-if="t.isLegacy"> · tenant original desta instância</span></div></td>
          <td><span class="tm-pill" :class="TENANT_STATUS[t.status].tone">{{ TENANT_STATUS[t.status].label }}</span></td>
          <td>
            <template v-if="primary(t)"><code>{{ primary(t)!.hostname }}</code> <span class="tm-pill" :class="DOMAIN_STATUS[primary(t)!.status].tone">{{ DOMAIN_STATUS[primary(t)!.status].label }}</span></template>
            <span v-else class="tm-flow-sub">Nenhum endereço cadastrado</span>
          </td>
          <td>{{ t.users }}</td>
          <td>{{ t.createdAt ? fmtDateTime(t.createdAt) : '—' }}</td>
          <td><button class="tm-btn" :data-manage="t.slug" @click="manage(t)">Gerenciar</button></td>
        </tr>
        <tr v-if="!loading && !tenants.length"><td colspan="6"><div class="tm-empty"><strong>Nenhum tenant cadastrado</strong>Use “Novo tenant” para cadastrar o primeiro cliente.</div></td></tr>
      </tbody>
    </table>
  </div>

  <!-- novo tenant -->
  <Dialog :visible="createOpen" modal header="Novo tenant" :style="{ width: 'min(560px, 96vw)' }" @update:visible="(v) => { createOpen = v }">
    <form v-if="createOpen" class="tm-form" @submit.prevent="create">
      <p class="tm-flow-sub">O tenant nasce em provisionamento. Depois de cadastrar, ative o endereço e o tenant na tela de gerenciamento.</p>
      <div class="tm-field">
        <label for="tn-name">Nome do cliente</label>
        <input id="tn-name" v-model="draft.name" required maxlength="200" autocomplete="off" @input="onNameInput">
        <small v-if="createErrors.name" class="tm-err">{{ createErrors.name[0] }}</small>
      </div>
      <div class="tm-field">
        <label for="tn-slug">Identificador</label>
        <input id="tn-slug" v-model="draft.slug" required maxlength="63" autocomplete="off" @input="onSlugInput">
        <div class="tm-hint">Usado no endereço e em leitura humana. Minúsculas, números e hífen.</div>
        <small v-if="slugProblem" class="tm-err" role="alert">{{ slugProblem }}</small>
        <small v-else-if="createErrors.slug" class="tm-err">{{ createErrors.slug[0] }}</small>
      </div>
      <div class="tm-field">
        <label for="tn-host">Endereço de acesso (opcional agora)</label>
        <input id="tn-host" v-model="draft.hostname" maxlength="253" autocomplete="off" :placeholder="meta.baseDomain ? `ex.: cliente.${meta.baseDomain}` : 'ex.: bpm.cliente.com.br'" @input="hostTouched = true">
        <div class="tm-hint"><template v-if="meta.baseDomain">Deve ficar sob <code>{{ meta.baseDomain }}</code>.</template><template v-else>Informe o nome completo do endereço.</template> O DNS e o certificado desse nome precisam existir antes de ativá-lo.</div>
        <small v-if="createErrors.hostname" class="tm-err" role="alert">{{ createErrors.hostname[0] }}</small>
      </div>
      <div class="tm-actions" style="justify-content:flex-end">
        <button type="button" class="tm-btn" @click="createOpen = false">Cancelar</button>
        <button type="submit" class="tm-btn primary" :disabled="!canCreate">{{ creating ? 'Criando…' : 'Criar tenant' }}</button>
      </div>
    </form>
  </Dialog>

  <!-- gerenciar -->
  <Dialog :visible="!!managing" modal :header="managing ? managing.name : ''" :style="{ width: 'min(900px, 96vw)' }" @update:visible="(v) => { if (!v) closeManage() }">
    <template v-if="managing">
      <div class="tm-actions" style="justify-content:space-between; align-items:center; margin-bottom:12px">
        <span><span class="tm-pill" :class="TENANT_STATUS[managing.status].tone">{{ TENANT_STATUS[managing.status].label }}</span> <code>{{ managing.slug }}</code></span>
        <span class="tm-actions">
          <button v-if="managing.status === 'provisioning' || managing.status === 'suspended'" class="tm-btn primary" data-activate :disabled="busy || !hasActiveDomain(managing)" :title="hasActiveDomain(managing) ? '' : 'Ative um endereço antes de ativar o tenant'" @click="ask('Ativar o tenant', `O tenant “${managing.name}” passa a ficar disponível (quando a multiempresa estiver ligada).`, () => setStatus('active', 'Tenant ativado.'))">Ativar tenant</button>
          <button v-if="managing.status === 'active' && !managing.isLegacy" class="tm-btn" data-suspend :disabled="busy" @click="ask('Suspender o tenant', 'O login é bloqueado, as instâncias ficam congeladas e os timers param. O histórico é preservado.', () => setStatus('suspended', 'Tenant suspenso.'))">Suspender</button>
          <button v-if="managing.status === 'suspended' && !managing.isLegacy" class="tm-btn" data-decommission :disabled="busy" @click="ask('Iniciar o encerramento', 'O tenant fica bloqueado para uso e entra em encerramento: dá para exportar os dados e depois arquivar. Dá para voltar a suspenso.', () => setStatus('decommissioning', 'Tenant em encerramento.'))">Iniciar encerramento</button>
          <button v-if="managing.status === 'decommissioning' && !managing.isLegacy" class="tm-btn" :disabled="busy" @click="ask('Voltar para suspenso', 'O encerramento é cancelado e o tenant volta ao estado suspenso.', () => setStatus('suspended', 'Tenant suspenso.'))">Cancelar encerramento</button>
          <button v-if="managing.status === 'decommissioning' && !managing.isLegacy" class="tm-btn" data-archive :disabled="busy" @click="ask('Arquivar o tenant', 'O arquivamento exige uma exportação concluída e verificada. Ele não apaga nada, mas encerra o uso. A exclusão definitiva é uma etapa separada, com dupla aprovação.', () => setStatus('archived', 'Tenant arquivado.'))">Arquivar</button>
        </span>
      </div>

      <div class="tm-field">
        <label for="tn-edit-name">Nome do cliente</label>
        <div style="display:grid; grid-template-columns:minmax(0,1fr) auto; gap:8px">
          <input id="tn-edit-name" v-model="nameDraft" maxlength="200" :disabled="busy">
          <button class="tm-btn" :disabled="busy || nameDraft.trim().length < 2 || nameDraft.trim() === managing.name" @click="saveName">Salvar nome</button>
        </div>
      </div>

      <div class="tm-tabs" role="tablist" data-manage-tabs>
        <button v-for="t in TABS" :key="t.key" type="button" role="tab" class="tm-tab" :class="{ active: tab === t.key }" :aria-selected="tab === t.key" :data-tab="t.key" @click="selectTab(t.key)">{{ t.label }}</button>
      </div>

      <div v-show="tab === 'domains'">
      <h3 style="margin:16px 0 8px">Endereços de acesso</h3>
      <div class="tm-table-wrap">
        <table class="tm-table" data-domains-table>
          <thead><tr><th>Endereço</th><th>Estado</th><th>DNS</th><th /></tr></thead>
          <tbody>
            <tr v-for="d in visibleDomains(managing)" :key="d.id" :data-domain="d.hostname">
              <td class="tm-strong"><code>{{ d.hostname }}</code><span v-if="d.isPrimary" class="tm-pill brand" style="margin-left:6px">Principal</span><div v-if="d.verifiedAt" class="tm-flow-sub">Ativado em {{ fmtDateTime(d.verifiedAt) }}</div></td>
              <td><span class="tm-pill" :class="DOMAIN_STATUS[d.status].tone">{{ DOMAIN_STATUS[d.status].label }}</span></td>
              <td>
                <button class="tm-btn" :disabled="busy || dns[d.id] === 'checking'" @click="checkDns(d)">{{ dns[d.id] === 'checking' ? 'Verificando…' : 'Verificar DNS e HTTPS' }}</button>
                <div v-if="dns[d.id] && dns[d.id] !== 'checking'" class="tm-flow-sub" role="status">
                  <template v-if="(dns[d.id] as DnsCheck).resolves">Resolve para: {{ (dns[d.id] as DnsCheck).records.join(', ') }}</template>
                  <template v-else>Não resolve ainda. Crie o registro no DNS.</template>
                </div>
                <div v-if="dns[d.id] && dns[d.id] !== 'checking' && (dns[d.id] as DnsCheck).ingress?.enabled" class="tm-flow-sub" role="status" data-ingress>
                  {{ INGRESS_LABEL[(dns[d.id] as DnsCheck).ingress!.state ?? 'none'] }}<template v-if="(dns[d.id] as DnsCheck).ingress!.certificate?.expiresAt"> · vence em {{ fmtDateTime((dns[d.id] as DnsCheck).ingress!.certificate!.expiresAt!) }}</template><template v-if="(dns[d.id] as DnsCheck).ingress!.state === 'error' && (dns[d.id] as DnsCheck).ingress!.message"> — {{ (dns[d.id] as DnsCheck).ingress!.message }}</template>
                  <button v-if="(dns[d.id] as DnsCheck).ingress!.state !== 'ok' && (dns[d.id] as DnsCheck).ingress!.state !== 'queued' && (dns[d.id] as DnsCheck).ingress!.state !== 'working'" class="tm-btn" data-provision-ingress :disabled="busy" @click="provisionIngress(d)">Criar vhost e certificado</button>
                </div>
              </td>
              <td class="tm-actions" style="justify-content:flex-end">
                <button v-if="d.status === 'pending' || d.status === 'suspended'" class="tm-btn primary" :disabled="busy" data-activate-domain @click="activateDomain(d)">Ativar</button>
                <button v-if="d.status === 'active'" class="tm-btn" :disabled="busy" @click="domainAction(d, 'suspend', 'Endereço suspenso.')">Suspender</button>
                <button v-if="!d.isPrimary && d.status === 'active'" class="tm-btn" :disabled="busy" @click="domainAction(d, 'make_primary', 'Endereço principal atualizado.')">Tornar principal</button>
                <button class="tm-btn" :disabled="busy" @click="ask('Liberar o endereço', `“${d.hostname}” deixa de ser deste tenant. Ele não poderá ser reutilizado por outro cliente durante 30 dias.`, () => releaseDomain(d))">Liberar</button>
              </td>
            </tr>
            <tr v-if="!visibleDomains(managing).length"><td colspan="4"><div class="tm-empty"><strong>Nenhum endereço</strong>Cadastre abaixo o endereço pelo qual este cliente vai acessar.</div></td></tr>
          </tbody>
        </table>
      </div>
      <form class="tm-field" style="margin-top:12px" @submit.prevent="addDomain">
        <label for="tn-new-host">Novo endereço</label>
        <div style="display:grid; grid-template-columns:minmax(0,1fr) auto; gap:8px">
          <input id="tn-new-host" v-model="newHost" maxlength="253" autocomplete="off" :disabled="busy" :placeholder="meta.baseDomain ? `ex.: ${managing.slug}.${meta.baseDomain}` : 'ex.: bpm.cliente.com.br'">
          <button type="submit" class="tm-btn primary" :disabled="busy || !newHost.trim()">Cadastrar endereço</button>
        </div>
        <div class="tm-hint">O endereço fica aguardando. Crie o DNS e o certificado, use “Verificar DNS” e então “Ativar”.</div>
      </form>
      <details v-if="releasedDomains(managing).length" style="margin-top:8px">
        <summary>Endereços liberados ({{ releasedDomains(managing).length }})</summary>
        <ul><li v-for="d in releasedDomains(managing)" :key="d.id"><code>{{ d.hostname }}</code> — liberado em {{ d.releasedAt ? fmtDateTime(d.releasedAt) : '—' }}</li></ul>
      </details>
      </div>

      <!-- identidade -->
      <div v-if="tab === 'identity'" data-panel="identity">
        <h3 style="margin:16px 0 8px">Provedores de identidade (Microsoft Entra)</h3>
        <p class="tm-flow-sub">Só tokens emitidos por um provedor cadastrado aqui entram neste cliente. Sem provedor próprio o tenant não herda o da plataforma.</p>
        <div class="tm-table-wrap">
          <table class="tm-table">
            <thead><tr><th>Tenant Entra</th><th>Aplicativo</th><th>Domínios de e-mail</th><th /></tr></thead>
            <tbody>
              <tr v-for="p in providers" :key="p.id">
                <td class="tm-strong"><code>{{ p.externalTenantId }}</code><div class="tm-flow-sub">{{ p.authorityHost }}</div></td>
                <td>{{ p.clientId ?? '—' }}</td>
                <td>{{ p.emailDomains.length ? p.emailDomains.join(', ') : '—' }}</td>
                <td class="tm-actions" style="justify-content:flex-end"><button class="tm-btn" :disabled="busy" @click="ask('Remover o provedor', 'Os usuários deste cliente que entram por ele deixam de conseguir entrar.', () => removeProvider(p))">Remover</button></td>
              </tr>
              <tr v-if="!providers.length"><td colspan="4"><div class="tm-empty"><strong>Nenhum provedor cadastrado</strong>Cadastre o tenant Microsoft Entra do cliente.</div></td></tr>
            </tbody>
          </table>
        </div>
        <form class="tm-form" style="margin-top:12px" @submit.prevent="addProvider">
          <div class="tm-field"><label for="idp-tid">ID do tenant Entra (GUID)</label><input id="idp-tid" v-model="idDraft.externalTenantId" required maxlength="64" autocomplete="off" :disabled="busy"><small v-if="panelErrors.externalTenantId" class="tm-err" role="alert">{{ panelErrors.externalTenantId[0] }}</small></div>
          <div class="tm-field"><label for="idp-cid">ID do aplicativo (opcional)</label><input id="idp-cid" v-model="idDraft.clientId" maxlength="64" autocomplete="off" :disabled="busy"><small v-if="panelErrors.clientId" class="tm-err" role="alert">{{ panelErrors.clientId[0] }}</small></div>
          <div class="tm-field"><label for="idp-dom">Domínios de e-mail (separados por vírgula)</label><input id="idp-dom" v-model="idDraft.emailDomains" autocomplete="off" :disabled="busy"></div>
          <div class="tm-actions" style="justify-content:flex-end"><button type="submit" class="tm-btn primary" :disabled="busy || !idDraft.externalTenantId.trim()">Cadastrar provedor</button></div>
        </form>

        <h3 style="margin:20px 0 8px">Primeiro administrador</h3>
        <p class="tm-flow-sub">Cria o usuário administrador do cliente e gera um link de ativação de uso único. O link aparece uma única vez; envie-o ao cliente por um canal seguro.</p>
        <form class="tm-form" @submit.prevent="createAdmin">
          <div class="tm-field"><label for="adm-name">Nome</label><input id="adm-name" v-model="adminDraft.name" required maxlength="200" autocomplete="off" :disabled="busy"><small v-if="panelErrors.name" class="tm-err" role="alert">{{ panelErrors.name[0] }}</small></div>
          <div class="tm-field"><label for="adm-email">E-mail</label><input id="adm-email" v-model="adminDraft.email" type="email" required maxlength="200" autocomplete="off" :disabled="busy"><small v-if="panelErrors.email" class="tm-err" role="alert">{{ panelErrors.email[0] }}</small></div>
          <div class="tm-field"><label for="adm-user">Nome de usuário</label><input id="adm-user" v-model="adminDraft.username" required maxlength="41" autocomplete="off" :disabled="busy"><small v-if="panelErrors.username" class="tm-err" role="alert">{{ panelErrors.username[0] }}</small></div>
          <div class="tm-actions" style="justify-content:flex-end"><button type="submit" class="tm-btn primary" data-create-admin :disabled="busy || !adminDraft.name.trim() || !adminDraft.email.trim() || !adminDraft.username.trim()">Criar administrador</button></div>
        </form>
        <div v-if="adminResult" class="tm-note warn" role="status" data-admin-link>
          <i class="pi pi-key" />
          <div>
            <strong>Link de ativação de {{ adminResult.user.name }}</strong> (válido até {{ fmtDateTime(adminResult.expiresAt) }}). Não será mostrado novamente.
            <div><code style="word-break:break-all">{{ adminResult.activationUrl }}</code></div>
          </div>
        </div>
      </div>

      <!-- integrações -->
      <div v-if="tab === 'integration'" data-panel="integration">
        <h3 style="margin:16px 0 8px">Política de integrações</h3>
        <p class="tm-flow-sub">Lista de endereços que as integrações REST deste cliente podem chamar. Precisa ficar dentro do teto declarado pela plataforma.</p>
        <form v-if="integration" class="tm-form" @submit.prevent="saveIntegration">
          <div class="tm-field">
            <label for="int-hosts">Endereços permitidos (um por linha)</label>
            <textarea id="int-hosts" v-model="intHosts" rows="4" :disabled="busy" />
            <div class="tm-hint">Teto da plataforma: <template v-if="integration.ceiling.length"><code v-for="h in integration.ceiling" :key="h" style="margin-right:6px">{{ h }}</code></template><template v-else>nenhum declarado.</template></div>
            <small v-if="panelErrors.allowedHosts" class="tm-err" role="alert">{{ panelErrors.allowedHosts[0] }}</small>
          </div>
          <div class="tm-field">
            <label for="int-area">Legal entity da API (DataAreaId)</label>
            <input id="int-area" v-model="intArea" maxlength="4" autocomplete="off" :disabled="busy">
            <small v-if="panelErrors.axDataAreaId" class="tm-err" role="alert">{{ panelErrors.axDataAreaId[0] }}</small>
          </div>
          <div class="tm-actions" style="justify-content:flex-end"><button type="submit" class="tm-btn primary" :disabled="busy">Salvar política</button></div>
        </form>
      </div>

      <!-- uso -->
      <div v-if="tab === 'usage'" data-panel="usage">
        <h3 style="margin:16px 0 8px">Uso do cliente</h3>
        <dl v-if="usage" class="tm-usage">
          <div><dt>Usuários</dt><dd>{{ usage.users }} ({{ usage.activeUsers }} ativos)</dd></div>
          <div><dt>Fluxos</dt><dd>{{ usage.flows }}</dd></div>
          <div><dt>Solicitações</dt><dd>{{ usage.instances }} ({{ usage.runningInstances }} em andamento)</dd></div>
          <div><dt>Anexos</dt><dd>{{ usage.attachments }} · {{ fmtBytes(usage.attachmentBytes) }}</dd></div>
          <div><dt>Relatórios nas últimas 24 h</dt><dd>{{ usage.reportsLast24h }}</dd></div>
          <div><dt>Última atividade auditada</dt><dd>{{ usage.lastAuditAt ? fmtDateTime(usage.lastAuditAt) : '—' }}</dd></div>
        </dl>
      </div>

      <!-- suporte -->
      <div v-if="tab === 'support'" data-panel="support">
        <h3 style="margin:16px 0 8px">Acesso de suporte (break-glass)</h3>
        <p class="tm-flow-sub">Operadores da plataforma só entram nos dados do cliente com um pedido justificado, aprovado por <em>outro</em> operador{{ supportMeta.selfApproval ? ' (neste ambiente a autoaprovação está habilitada)' : '' }}, com prazo e trilha de auditoria.</p>
        <div class="tm-table-wrap">
          <table class="tm-table">
            <thead><tr><th>Justificativa</th><th>Estado</th><th>Validade</th><th /></tr></thead>
            <tbody>
              <tr v-for="a in supportList" :key="a.id">
                <td class="tm-strong">{{ a.justification }}<div class="tm-flow-sub">{{ a.minutes }} min · {{ a.uses }} uso(s)<template v-if="a.decidedByName"> · decidido por {{ a.decidedByName }}</template></div></td>
                <td>{{ SUPPORT_STATUS[a.status] ?? a.status }}</td>
                <td>{{ a.expiresAt ? fmtDateTime(a.expiresAt) : '—' }}</td>
                <td class="tm-actions" style="justify-content:flex-end">
                  <button v-if="a.status === 'pending'" class="tm-btn primary" :disabled="busy" @click="supportAction(a, 'approve', 'Acesso aprovado.')">Aprovar</button>
                  <button v-if="a.status === 'pending'" class="tm-btn" :disabled="busy" @click="supportAction(a, 'reject', 'Pedido rejeitado.')">Rejeitar</button>
                  <button v-if="a.status === 'approved'" class="tm-btn" :disabled="busy" @click="supportAction(a, 'revoke', 'Acesso revogado.')">Revogar</button>
                </td>
              </tr>
              <tr v-if="!supportList.length"><td colspan="4"><div class="tm-empty"><strong>Nenhum pedido</strong>Nenhum acesso de suporte foi pedido para este cliente.</div></td></tr>
            </tbody>
          </table>
        </div>
        <form class="tm-form" style="margin-top:12px" @submit.prevent="requestSupport">
          <div class="tm-field"><label for="sup-just">Justificativa</label><textarea id="sup-just" v-model="supportDraft.justification" rows="3" maxlength="2000" required :disabled="busy" /><small v-if="panelErrors.justification" class="tm-err" role="alert">{{ panelErrors.justification[0] }}</small></div>
          <div class="tm-field"><label for="sup-min">Duração (minutos)</label><input id="sup-min" v-model.number="supportDraft.minutes" type="number" min="1" :max="supportMeta.maxMinutes || undefined" :disabled="busy"></div>
          <div class="tm-actions" style="justify-content:flex-end"><button type="submit" class="tm-btn primary" :disabled="busy || supportDraft.justification.trim().length < 10">Pedir acesso</button></div>
        </form>
      </div>

      <!-- ciclo de vida -->
      <div v-if="tab === 'lifecycle'" data-panel="lifecycle">
        <h3 style="margin:16px 0 8px">Exportação dos dados</h3>
        <p class="tm-flow-sub">O pacote de <strong>entrega</strong> vai ao cliente (sem segredos). O de <strong>restauração</strong> é o backup completo do tenant e só serve para recuperar. O arquivamento exige uma exportação concluída e verificada.</p>
        <div class="tm-actions" style="margin-bottom:8px">
          <button class="tm-btn primary" data-export-delivery :disabled="busy" @click="requestExport('delivery')">Exportar para entrega</button>
          <button class="tm-btn" data-export-restore :disabled="busy" @click="requestExport('restore')">Exportar para restauração</button>
          <button class="tm-btn" :disabled="busy" @click="loadTab('lifecycle')"><i class="pi pi-refresh" /> Atualizar</button>
        </div>
        <div class="tm-table-wrap">
          <table class="tm-table">
            <thead><tr><th>Perfil</th><th>Estado</th><th>Conteúdo</th><th>Solicitado</th><th /></tr></thead>
            <tbody>
              <tr v-for="x in exportsList" :key="x.id">
                <td class="tm-strong">{{ x.profile === 'restore' ? 'Restauração' : 'Entrega' }}</td>
                <td>{{ EXPORT_STATUS[x.status] ?? x.status }}<div v-if="x.error" class="tm-flow-sub">{{ x.error }}</div><div v-if="x.verifiedAt" class="tm-flow-sub">Verificado</div></td>
                <td>{{ x.rows ?? '—' }} linhas · {{ x.blobs ?? 0 }} arquivos · {{ fmtBytes(x.bytes) }}</td>
                <td>{{ x.requestedByName ?? '—' }}<div class="tm-flow-sub">{{ x.createdAt ? fmtDateTime(x.createdAt) : '' }}</div></td>
                <td class="tm-actions" style="justify-content:flex-end"><a v-if="x.status === 'completed'" class="tm-btn" :href="`/api/v1/platform/exports/${x.id}/download`">Baixar</a></td>
              </tr>
              <tr v-if="!exportsList.length"><td colspan="5"><div class="tm-empty"><strong>Nenhuma exportação</strong>Gere uma exportação antes de arquivar o tenant.</div></td></tr>
            </tbody>
          </table>
        </div>

        <h3 style="margin:20px 0 8px">Exclusão definitiva</h3>
        <p class="tm-flow-sub">Apaga os dados do cliente (menos a trilha de auditoria) e os arquivos dele. Só vale para tenant arquivado, com exportação verificada, e exige a aprovação de <strong>outro operador</strong>. Não há como desfazer.</p>
        <div v-for="p in purges" :key="p.id" class="tm-note" :class="p.status === 'executed' ? '' : 'warn'" role="status">
          <i class="pi pi-trash" />
          <div>
            <strong>{{ p.status === 'pending' ? 'Aguardando aprovação' : p.status === 'approved' ? 'Aprovado, aguardando execução' : p.status === 'executed' ? 'Executado' : p.status }}</strong>
            · pedido por {{ p.requestedByName ?? '—' }}<template v-if="p.approvedByName"> · aprovado por {{ p.approvedByName }}</template><template v-if="p.executedAt"> · {{ p.rowsDeleted ?? 0 }} linhas apagadas em {{ fmtDateTime(p.executedAt) }}</template>
            <div class="tm-actions" style="margin-top:6px">
              <button v-if="p.status === 'pending'" class="tm-btn primary" :disabled="busy" @click="ask('Aprovar a exclusão', 'Você confirma que os dados deste cliente podem ser apagados definitivamente?', () => purgeAction(p, 'approve', 'Exclusão aprovada.'))">Aprovar</button>
              <button v-if="p.status === 'approved'" class="tm-btn" data-purge-execute :disabled="busy" @click="ask('Executar a exclusão', 'Os dados e os arquivos do cliente serão apagados agora, sem volta.', () => purgeAction(p, 'execute', 'Dados do cliente excluídos.'))">Executar exclusão</button>
            </div>
          </div>
        </div>
        <div class="tm-actions" style="margin-top:8px">
          <button v-if="managing.status === 'archived' && !managing.isLegacy && !openPurge" class="tm-btn" data-purge-request :disabled="busy" @click="ask('Pedir exclusão definitiva', 'Outro operador da plataforma precisará aprovar antes de qualquer dado ser apagado.', () => requestPurge())">Pedir exclusão definitiva</button>
          <span v-else-if="managing.status !== 'archived'" class="tm-flow-sub">Disponível quando o tenant estiver arquivado.</span>
        </div>
      </div>
    </template>
  </Dialog>

  <!-- confirmação -->
  <Dialog :visible="!!confirmAction" modal :header="confirmAction?.title ?? ''" :style="{ width: 'min(480px, 96vw)' }" @update:visible="(v) => { if (!v) confirmAction = null }">
    <template v-if="confirmAction">
      <p>{{ confirmAction.text }}</p>
      <div class="tm-actions" style="justify-content:flex-end">
        <button class="tm-btn" @click="confirmAction = null">Cancelar</button>
        <button class="tm-btn primary" data-confirm @click="confirmed">Confirmar</button>
      </div>
    </template>
  </Dialog>
</template>

<style scoped>
.tm-err { display: block; margin-top: 4px; color: var(--red); font-size: 11px; }
.tm-tabs { display: flex; flex-wrap: wrap; gap: 4px; border-bottom: 1px solid var(--border, #d9dde3); margin-bottom: 4px; }
.tm-tab { padding: 8px 12px; background: none; border: 0; border-bottom: 2px solid transparent; cursor: pointer; font: inherit; color: inherit; }
.tm-tab.active { border-bottom-color: var(--brand, #0b5cab); font-weight: 600; }
.tm-usage { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; margin: 0; }
.tm-usage dt { font-size: 12px; opacity: .75; }
.tm-usage dd { margin: 2px 0 0; font-weight: 600; }
</style>
