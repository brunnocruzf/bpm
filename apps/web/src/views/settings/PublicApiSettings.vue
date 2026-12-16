<script setup lang="ts">
import { onMounted, ref } from 'vue'
import MultiSelect from 'primevue/multiselect'
import Paginator from 'primevue/paginator'
import { useConfirm } from 'primevue/useconfirm'
import { api, errorMessage } from '@/api/http'
import type { CatalogItem, ServiceAccount, WebhookSubscription, WebhookDelivery } from '@/api/types'

const base = '/admin/api-access/'
const tabs = ['Contas', 'Webhooks', 'Entregas']
const confirm = useConfirm()
const permissions: Record<string, string> = {
  'instances.start': 'Iniciar solicitações', 'instances.read': 'Consultar solicitações',
  'tasks.complete': 'Concluir tarefas de sistema', 'attachments.write': 'Anexar arquivos',
}
const events: Record<string, string> = {
  'instance.started': 'Solicitação aberta', 'stage.completed': 'Etapa concluída',
  'instance.completed': 'Solicitação concluída', 'instance.cancelled': 'Solicitação cancelada',
  'task.overdue': 'Tarefa atrasada',
}
const states = { pending: 'Na fila', sending: 'Enviando', dead: 'Tentativas esgotadas', delivered: 'Entregue' }
const accounts = ref<ServiceAccount[]>([])
const hooks = ref<WebhookSubscription[]>([])
const flows = ref<CatalogItem[]>([])
const deliveries = ref<WebhookDelivery[]>([])
const tab = ref(0)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const secret = ref('')
const copied = ref(false)
const page = ref(1)
const last = ref(1)
const total = ref(0)
const subscriptionId = ref('')
const form = ref<ReturnType<typeof draft>>()

/** Data do sistema: dd/mm/aaaa hh:mm, sem segundos. */
function fmt(value: string): string {
  const d = new Date(value)
  return `${d.toLocaleDateString('pt-BR')} ${d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })}`
}

function expired(a: ServiceAccount): boolean {
  return Date.parse(a.expiresAt) <= Date.now()
}

function draft(item?: ServiceAccount | WebhookSubscription) {
  const account = item && 'scopes' in item ? item : undefined
  const hook = item && 'events' in item ? item : undefined
  const expiry = account ? new Date(account.expiresAt) : null
  return {
    id: item?.id, name: item?.name ?? '', flowKeys: [...(item?.flowKeys ?? [])],
    selected: [...(account?.scopes ?? hook?.events ?? [])], url: hook?.url ?? '',
    ips: account?.allowedIps.join(', ') ?? '',
    expiry: expiry ? new Date(expiry.getTime() - expiry.getTimezoneOffset() * 60000).toISOString().slice(0, 16) : '',
  }
}

async function run(action: () => Promise<void>) {
  if (busy.value) return
  busy.value = true
  notice.value = ''
  error.value = ''
  try { await action() } catch (e) { error.value = errorMessage(e) }
  finally { busy.value = false }
}

async function load(n = 1) {
  if (tab.value === 0) accounts.value = (await api<{data: ServiceAccount[]}>(base + 'service-accounts')).data
  else {
    hooks.value = (await api<{data: WebhookSubscription[]}>(base + 'webhook-subscriptions')).data
    if (tab.value === 2) {
      const result = await api<{data: WebhookDelivery[], last_page: number, total: number}>(base + 'webhook-deliveries', {
        query: { page: n, subscriptionId: subscriptionId.value || undefined },
      })
      deliveries.value = result.data
      last.value = result.last_page
      total.value = result.total
      page.value = n
    }
  }
}

function open(i: number) {
  form.value = undefined
  tab.value = i
  run(() => load())
}

/** Atalho do cartão de assinatura ativa: abre Entregas já filtrada por ela. */
function viewDeliveries(h: WebhookSubscription) {
  form.value = undefined
  tab.value = 2
  subscriptionId.value = h.id
  run(() => load(1))
}

function onTabKey(e: KeyboardEvent) {
  const step = { ArrowLeft: -1, ArrowRight: 1 }[e.key]
  if (!step) return
  e.preventDefault()
  const next = (tab.value + step + tabs.length) % tabs.length
  open(next)
  const bar = (e.currentTarget as HTMLElement)
  bar.querySelectorAll<HTMLButtonElement>('.tm-tab')[next]?.focus()
}

function save() {
  const f = form.value
  if (!f) return
  run(async () => {
    const path = tab.value === 0 ? 'service-accounts' : 'webhook-subscriptions'
    const settings = tab.value === 0
      ? { scopes: f.selected, expiresAt: new Date(f.expiry).toISOString(), allowedIps: f.ips.split(/[,\s]+/).filter(Boolean) }
      : { events: f.selected, url: f.url }
    const result = await api<{token?: string, secret?: string}>(base + path + (f.id ? '/' + f.id : ''), {
      method: f.id ? 'PATCH' : 'POST', body: { name: f.name, flowKeys: f.flowKeys, ...settings },
    })
    copied.value = false
    secret.value = result.token ?? result.secret ?? ''
    form.value = undefined
    await load()
  })
}

/** Confirmação em diálogo do sistema, com o foco no botão seguro. */
function change(path: string, message: string, body?: {enabled: boolean}) {
  confirm.require({
    header: 'Confirmar',
    message,
    acceptLabel: 'Confirmar',
    rejectLabel: 'Cancelar',
    acceptClass: path.endsWith('/revoke') ? 'p-button-danger' : '',
    defaultFocus: 'reject', // ação irreversível: o foco inicial fica no botão seguro
    accept: () => run(async () => {
      await api(base + path, { method: body ? 'PATCH' : 'POST', body })
      notice.value = path.endsWith('/retry') ? 'Entrega recolocada na fila.' : path.endsWith('/revoke') ? 'Chave revogada.' : 'Assinatura atualizada.'
      await load(tab.value === 2 ? page.value : 1)
    }),
  })
}

async function copy() {
  try { await navigator.clipboard.writeText(secret.value); copied.value = true }
  catch { error.value = 'Selecione e copie o valor manualmente.' }
}
onMounted(() => run(async () => {
  await load()
  flows.value = (await api<{data: CatalogItem[]}>('/catalog/processes')).data
}))
</script>

<template>
  <section class="access" :aria-busy="busy">
    <div class="actions-row">
      <h2>API e webhooks</h2>
      <a href="/swagger.html" target="_blank" rel="noopener noreferrer">Testar no Swagger ↗</a>
    </div>
    <p v-if="error" class="tm-note err" role="alert"><span>{{ error }}</span></p>
    <p v-if="notice" class="tm-note" role="status"><span>{{ notice }}</span></p>
    <article v-if="secret" class="card">
      <h3>Guarde {{ tab ? 'o segredo da assinatura' : 'a chave da conta' }} agora</h3>
      <p>Este valor só aparece uma vez. Salve-o em um local seguro antes de sair.</p>
      <input aria-label="Credencial de uso da integração" readonly :value="secret" @focus="($event.target as HTMLInputElement).select()" />
      <div class="actions-row">
        <button class="tm-btn small" @click="copy">{{ copied ? 'Copiado' : 'Copiar' }}</button>
        <button class="tm-btn small primary" @click="secret = ''">Concluir</button>
      </div>
    </article>
    <form v-else-if="form" class="card" @submit.prevent="save">
      <h3>{{ form.id ? 'Editar' : 'Criar' }} {{ tab ? 'assinatura' : 'conta de serviço' }}</h3>
      <p>{{ tab ? 'Todos os campos são obrigatórios.' : 'Todos os campos são obrigatórios, exceto os IPs.' }} Selecione ao menos um fluxo e {{ tab ? 'um evento' : 'uma permissão' }}.</p>
      <label>Nome<input v-model.trim="form.name" required maxlength="120" /></label>
      <label for="api-flows">Fluxos permitidos</label>
      <MultiSelect v-model="form.flowKeys" input-id="api-flows" :options="flows" option-label="name" option-value="key" filter display="chip" placeholder="Selecione os fluxos" />
      <fieldset>
        <legend>{{ tab ? 'Eventos' : 'Permissões' }}</legend>
        <label v-for="(title, key) in (tab ? events : permissions)" :key="key">
          <input v-model="form.selected" type="checkbox" :value="key" /> {{ title }}
        </label>
      </fieldset>
      <label v-if="tab">Destino HTTPS<input v-model.trim="form.url" type="url" required placeholder="https://exemplo.com/eventos" /></label>
      <template v-else>
        <label>Validade (hora local)<input v-model="form.expiry" type="datetime-local" required /></label>
        <label>IPs permitidos (opcional)<input v-model="form.ips" placeholder="Separe os endereços por vírgula" /></label>
      </template>
      <div class="actions-row">
        <button type="button" class="tm-btn small" :disabled="busy" @click="form = undefined; error = ''">Cancelar</button>
        <button type="submit" class="tm-btn small primary" :disabled="busy || !form.selected.length || !form.flowKeys.length">{{ form.id ? 'Salvar' : tab ? 'Criar assinatura' : 'Gerar chave' }}</button>
      </div>
    </form>
    <template v-else>
      <div class="tm-tabbar" role="tablist" aria-label="Administração da API" @keydown="onTabKey">
        <button v-for="(title, i) in tabs" :key="title" class="tm-tab" role="tab" :class="{ active: i === tab }" :aria-selected="i === tab" :tabindex="i === tab ? 0 : -1" @click="open(i)">{{ title }}</button>
      </div>
      <p v-if="busy" role="status">Atualizando…</p>
      <template v-else-if="tab < 2">
        <div class="actions-row head">
          <button class="tm-btn primary" @click="form = draft()">{{ tab ? 'Criar assinatura' : 'Criar conta' }}</button>
        </div>
        <p v-if="!(tab ? hooks : accounts).length && !error">{{ tab ? 'Nenhuma assinatura cadastrada.' : 'Nenhuma conta cadastrada.' }}</p>
        <article v-for="a in (tab ? [] : accounts)" :key="a.id" class="card">
          <div class="actions-row top">
            <h3>{{ a.name }} · {{ a.revokedAt ? 'Revogada' : expired(a) ? 'Expirada' : 'Ativa' }}</h3>
            <div class="tm-actions">
              <button class="tm-btn small" @click="form = draft(a)">Editar</button>
              <button v-if="!a.revokedAt" class="tm-btn small ghost danger" :disabled="expired(a)" :title="expired(a) ? 'A chave já expirou.' : undefined" @click="change('service-accounts/' + a.id + '/revoke', 'Revogar a chave de ' + a.name + ' imediatamente? Esta ação é irreversível.')">Revogar chave</button>
            </div>
          </div>
          <p>{{ a.flowKeys.join(', ') }} · {{ a.scopes.map(s => permissions[s]).join(', ') }}</p>
          <p>Validade até {{ fmt(a.expiresAt) }}</p>
        </article>
        <article v-for="h in (tab ? hooks : [])" :key="h.id" class="card">
          <h3>{{ h.name }} · {{ h.enabled ? 'Ativa' : 'Pausada' }}</h3>
          <p><code class="hook-url">{{ h.url }}</code></p><p>{{ h.flowKeys.join(', ') }} · {{ h.events.map(e => events[e]).join(', ') }}</p>
          <div class="actions-row">
            <button class="tm-btn small" @click="form = draft(h)">Editar</button>
            <button class="tm-btn small ghost" @click="change('webhook-subscriptions/' + h.id, (h.enabled ? 'Pausar ' : 'Ativar ') + h.name + '?', { enabled: !h.enabled })">{{ h.enabled ? 'Pausar' : 'Ativar' }}</button>
            <button v-if="h.enabled" class="tm-btn small ghost" @click="viewDeliveries(h)">Ver entregas</button>
          </div>
        </article>
      </template>
      <template v-else>
        <div class="tm-toolbar">
          <div class="tm-toolbar-left">
            <select v-model="subscriptionId" class="tm-select" aria-label="Filtrar por assinatura" @change="open(2)">
              <option value="">Todas as assinaturas</option><option v-for="h in hooks" :key="h.id" :value="h.id">{{ h.name }}</option>
            </select>
          </div>
        </div>
        <p v-if="!deliveries.length && !error">Nenhuma entrega encontrada.</p>
        <article v-for="d in deliveries" :key="d.id" class="card">
          <div class="row top">
            <h3>{{ hooks.find(h => h.id === d.subscriptionId)?.name }} · {{ events[d.event] }}</h3>
            <strong class="state" :class="{ failed: d.status === 'dead' }">{{ states[d.status] }}</strong>
          </div>
          <p>
            {{ fmt(d.createdAt) }} · {{ d.attempts }} {{ d.attempts === 1 ? 'tentativa' : 'tentativas' }}
            <template v-if="d.status === 'pending' && !d.attempts"> · aguardando envio</template>
            <span v-if="d.httpStatus"> · HTTP {{ d.httpStatus }}</span>
          </p>
          <div v-if="d.status === 'dead'" class="actions-row">
            <button class="tm-btn small ghost" @click="change('webhook-deliveries/' + d.id + '/retry', 'Reenviar o evento ao destino original?')">Reenviar</button>
          </div>
        </article>
        <Paginator v-if="last > 1" :rows="30" :total-records="total" :first="(page - 1) * 30" @page="p => run(() => load(p.page + 1))" />
      </template>
    </template>
  </section>
</template>

<style scoped>
.access { display: grid; gap: 12px; min-width: 0; grid-template-columns: minmax(0, 1fr); overflow-wrap: anywhere }
.actions-row { display: flex; align-items: center; flex-wrap: wrap; gap: 8px }
.actions-row.top { justify-content: space-between }
.actions-row.head { margin-bottom: 4px }
.access :deep(.p-multiselect) { border: 1px solid var(--line-strong); border-radius: 8px; min-width: 0 }
.access :deep(.p-paginator) { background: none; border: 0; justify-content: flex-end; padding: 4px 0 }
.state { width: fit-content; padding: 4px 10px; border-radius: 12px; background: var(--surface-soft); font-size: .8rem }
.failed { color: var(--red); background: var(--red-soft) }
h2, h3, p { margin: 0 }
h2 { margin-right: auto }
h3 { font-size: 1rem }
.card { display: grid; gap: 10px; min-width: 0; background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius); padding: 16px; margin: 0 }
form.card, fieldset { display: grid; gap: 12px; min-width: 0; grid-template-columns: minmax(0, 1fr); background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius); padding: 16px; margin: 0 }
input:not([type=checkbox]) { display: block; width: 100%; margin-top: 4px; border: 1px solid var(--line-strong); border-radius: 8px; padding: 10px; font: inherit; background: var(--surface); color: var(--ink) }
a { color: var(--brand-text) }
.hook-url { font-family: ui-monospace, 'Cascadia Mono', 'Segoe UI Mono', Menlo, Consolas, monospace; font-size: .82rem; color: var(--ink); overflow-wrap: anywhere }
[role=alert] { color: var(--red) }
</style>
