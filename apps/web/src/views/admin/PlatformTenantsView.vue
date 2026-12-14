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
interface Meta { multiTenantEnabled: boolean; baseDomain: string | null; reservedSlugs: string[] }
interface DnsCheck { hostname: string; records: string[]; resolves: boolean }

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
async function activateDomain(d: Domain, force = false) {
  busy.value = true
  try {
    await api(`/platform/tenants/${managing.value!.id}/domains/${d.id}`, { method: 'PATCH', body: { action: 'activate', force } })
    notify.success('Endereço ativado.')
    await load()
  } catch (e) {
    if (e instanceof ApiError && e.code === 'dns_not_resolving') {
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

async function checkDns(d: Domain) {
  dns.value = { ...dns.value, [d.id]: 'checking' }
  try {
    const res = await api<{ data: DnsCheck }>(`/platform/tenants/${managing.value!.id}/domains/${d.id}/dns`)
    dns.value = { ...dns.value, [d.id]: res.data }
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
          <button v-if="managing.status === 'suspended' && !managing.isLegacy" class="tm-btn" data-archive :disabled="busy" @click="ask('Arquivar o tenant', 'O tenant fica somente leitura para o operador. Exporte os dados antes: o arquivamento não apaga nada, mas encerra o uso.', () => setStatus('archived', 'Tenant arquivado.'))">Arquivar</button>
        </span>
      </div>

      <div class="tm-field">
        <label for="tn-edit-name">Nome do cliente</label>
        <div style="display:grid; grid-template-columns:minmax(0,1fr) auto; gap:8px">
          <input id="tn-edit-name" v-model="nameDraft" maxlength="200" :disabled="busy">
          <button class="tm-btn" :disabled="busy || nameDraft.trim().length < 2 || nameDraft.trim() === managing.name" @click="saveName">Salvar nome</button>
        </div>
      </div>

      <h3 style="margin:16px 0 8px">Endereços de acesso</h3>
      <div class="tm-table-wrap">
        <table class="tm-table" data-domains-table>
          <thead><tr><th>Endereço</th><th>Estado</th><th>DNS</th><th /></tr></thead>
          <tbody>
            <tr v-for="d in visibleDomains(managing)" :key="d.id" :data-domain="d.hostname">
              <td class="tm-strong"><code>{{ d.hostname }}</code><span v-if="d.isPrimary" class="tm-pill brand" style="margin-left:6px">Principal</span><div v-if="d.verifiedAt" class="tm-flow-sub">Ativado em {{ fmtDateTime(d.verifiedAt) }}</div></td>
              <td><span class="tm-pill" :class="DOMAIN_STATUS[d.status].tone">{{ DOMAIN_STATUS[d.status].label }}</span></td>
              <td>
                <button class="tm-btn" :disabled="busy || dns[d.id] === 'checking'" @click="checkDns(d)">{{ dns[d.id] === 'checking' ? 'Verificando…' : 'Verificar DNS' }}</button>
                <div v-if="dns[d.id] && dns[d.id] !== 'checking'" class="tm-flow-sub" role="status">
                  <template v-if="(dns[d.id] as DnsCheck).resolves">Resolve para: {{ (dns[d.id] as DnsCheck).records.join(', ') }}</template>
                  <template v-else>Não resolve ainda. Crie o registro no DNS.</template>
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
</style>
