<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import Dialog from 'primevue/dialog'
import { api, ApiError, errorMessage, setEditSession } from '@/api/http'
import { holdEdit, releaseDraftEdit, tabSessionId } from '@/composables/useEditLock'
import { useSession } from '@/stores/session'
import { useNotify } from '@/composables/notify'
import IconPicker from '@/components/flowIcon/IconPicker.vue'
import NewDocForm from '@/components/flowdoc/NewDocForm.vue'
import { agentApi, agentButtonState, PROVIDER_LABEL } from '@/composables/aiAgent'
import type { AiAvailability } from '@/api/types'

const visible = defineModel<boolean>('visible', { required: true })
const props = withDefaults(defineProps<{ initialType?: 'flow' | 'doc'; area?: string | null }>(), { initialType: 'flow', area: null })
const emit = defineEmits<{ createdDoc: [key: string] }>()
const router = useRouter()
const session = useSession()
const notify = useNotify()

/** N37: seletor de tipo no topo do diálogo de criação (Fluxo executável | Documentação de processo) */
const kind = ref<'flow' | 'doc'>(props.initialType)
const dialogHeader = computed(() => (kind.value === 'doc' ? 'Nova documentação de processo' : 'Criar novo fluxo BPMN'))

const name = ref('')
/** nenhum até a pessoa escolher: sem escolha, o corpo do POST não leva a chave */
const icon = ref<string | null>(null)
const category = ref('')
/** a área que estava escolhida e foi excluída com a janela aberta */
const goneCategory = ref('')
const categories = computed(() => session.meta?.categories ?? [])
const defaultCategory = () => (props.area && categories.value.includes(props.area) ? props.area : categories.value.includes('Qualidade') ? 'Qualidade' : categories.value.find((c) => c !== 'Outros') ?? 'Outros')
const description = ref('')
const key = ref('')
const keyTouched = ref(false)
const saving = ref(false)
const errors = ref<Record<string, string[]>>({})

// ---------- F03: montar o fluxo novo com o agente (boards 11/11b/14) ----------
const AGENT_EXAMPLES = [
  'Solicitação de acesso a sistema: o gestor aprova e a TI executa.',
  'Reembolso de despesa com anexo do comprovante; acima de R$ 1.000, o Financeiro também aprova.',
  'Pedido de férias: o gestor aprova e o RH registra.',
]
const agentAv = ref<AiAvailability | null>(null)
const agentLoading = ref(false)
/** a consulta falhou: a opção some, e o diálogo segue exatamente como antes */
const agentLoadFailed = ref(false)
const useAgent = ref(false)
const agentPrompt = ref('')
const consentGiven = ref(false)
const consentSaving = ref(false)
/** fluxo já criado nesta abertura quando o primeiro pedido ao agente falhou (board 14, estado 5) */
const createdKey = ref<string | null>(null)
const createdName = ref('')
const agentStartFailed = ref(false)
const agentErrorDetail = ref('')
/** board 14-5: o bloco de falha nasce no pé do diálogo (abaixo da dobra); entra na área visível ao aparecer */
const startFailedEl = ref<HTMLElement | null>(null)
watch(agentStartFailed, (failed) => {
  if (!failed) return
  void nextTick(() => startFailedEl.value?.scrollIntoView({ block: 'nearest' }))
})
const agentState = computed(() => agentButtonState(agentAv.value, { canAdmin: session.can('admin') }))
const agentVisible = computed(() => session.can('design') && !agentLoadFailed.value && (agentLoading.value || agentState.value.visible))
const consentPending = computed(() => !!agentAv.value?.consentRequired && !consentGiven.value)
const maxPrompt = computed(() => agentAv.value?.maxPromptCharacters ?? 2000)
const agentOver = computed(() => agentPrompt.value.length > maxPrompt.value)
const providerName = computed(() => (agentAv.value?.provider ? PROVIDER_LABEL[agentAv.value.provider] : 'o provedor da organização'))
const agentOptionDisabled = computed(() => agentLoading.value || consentPending.value || agentState.value.disabled || agentState.value.limit)
const agentReason = computed(() => {
  if (agentLoading.value) return ''
  if (consentPending.value) return 'Marque “Li e entendi” abaixo para usar.'
  if (agentState.value.disabled) return agentState.value.tip
  if (agentState.value.limit) return `Você usou os ${agentAv.value?.dailyLimit ?? ''} pedidos de hoje. Volte amanhã, a partir da meia-noite. O fluxo ainda pode ser criado sem o agente.`
  return ''
})
async function loadAgentAvailability() {
  if (!session.can('design')) return
  agentLoading.value = true
  agentLoadFailed.value = false
  try {
    agentAv.value = await agentApi.availabilityGlobal()
    if (agentAv.value && !agentAv.value.consentRequired) consentGiven.value = true
  } catch {
    agentLoadFailed.value = true
    agentAv.value = null
  } finally { agentLoading.value = false }
}
async function toggleConsent(e: Event) {
  const on = (e.target as HTMLInputElement).checked
  if (!on) { consentGiven.value = false; return }
  consentSaving.value = true
  try { await agentApi.accept(); consentGiven.value = true }
  catch (err) { notify.error(err) }
  finally { consentSaving.value = false }
}

const suggestedKey = computed(() =>
  name.value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 48),
)
watch(suggestedKey, (v) => { if (!keyTouched.value) key.value = v })
watch(visible, (v) => {
  if (!v) {
    // fechou sem abrir o editor (board 14-5 abandonado): o lock tomado pelo diálogo é liberado na hora
    if (agentStartFailed.value && createdKey.value) {
      const base = `/definitions/${createdKey.value}/versions/1`
      void releaseDraftEdit(base).catch(() => { /* expira sozinha */ }).finally(() => setEditSession(null))
    }
    return
  }
  kind.value = props.initialType
  name.value = ''; icon.value = null; description.value = ''; key.value = ''; keyTouched.value = false; errors.value = {}; goneCategory.value = ''
  useAgent.value = false; agentPrompt.value = ''; consentGiven.value = false; consentSaving.value = false
  createdKey.value = null; createdName.value = ''; agentStartFailed.value = false; agentErrorDetail.value = ''
  agentAv.value = null; agentLoadFailed.value = false
  category.value = defaultCategory()
  if (kind.value === 'flow') void loadAgentAvailability()
}, { immediate: true })
watch(kind, (k) => {
  if (visible.value && k === 'flow' && !agentAv.value && !agentLoading.value && !agentLoadFailed.value) void loadAgentAvailability()
})
// excluir a área escolhida enquanto a janela está aberta: volta ao padrão e avisa, sem criar o fluxo numa área que não existe
watch(categories, (list) => {
  if (visible.value && category.value && !list.includes(category.value)) { goneCategory.value = category.value; category.value = defaultCategory() }
})

/** Primeiro pedido ao agente para o fluxo recém-criado (origin new_flow). Falha síncrona não apaga o fluxo: fica o estado do board 14-5. */
async function askNewFlow(): Promise<boolean> {
  const base = `/definitions/${createdKey.value}/versions/1`
  const sessionId = tabSessionId()
  try {
    // o servidor só aceita o pedido com a edição desta aba tomada (o editor toma ao abrir; aqui o diálogo toma pelo fluxo recém-criado)
    await api(`${base}/edit-lock`, { method: 'POST', body: { sessionId } })
  } catch (e) {
    agentErrorDetail.value = errorMessage(e)
    return false
  }
  // o lock é da aba: entra no registro que o fechamento da página libera (com a graça do F5), e a sessão segue válida para o ask
  holdEdit(base)
  setEditSession(sessionId)
  try {
    await agentApi.ask(base, { prompt: agentPrompt.value.trim(), origin: 'new_flow' })
    return true
  } catch (e) {
    agentErrorDetail.value = errorMessage(e)
    if (e instanceof ApiError && e.status === 429) void loadAgentAvailability()
    return false
  }
}
function openCreated(withAgent: boolean) {
  agentStartFailed.value = false // navegar não é abandonar: o editor assume o lock que o diálogo tomou
  visible.value = false
  router.push({ name: 'flow-editor', params: { flowKey: createdKey.value as string }, ...(withAgent ? { query: { agente: 'novo' } } : {}) })
}
async function retryAgent() {
  saving.value = true
  try {
    if (await askNewFlow()) {
      notify.success('Fluxo criado. O agente está preparando a proposta no editor.')
      openCreated(true)
    }
  } finally { saving.value = false }
}
function openAnyway() { openCreated(false) }

function onDocCreated(docKey: string) {
  visible.value = false
  emit('createdDoc', docKey)
}

async function create() {
  saving.value = true
  errors.value = {}
  try {
    const res = await api<{ flow: { key: string } }>('/flows', {
      method: 'POST',
      body: { name: name.value.trim(), category: category.value, description: description.value.trim() || null, key: keyTouched.value ? key.value : null, ...(icon.value ? { icon: icon.value } : {}) },
    })
    if (!useAgent.value) {
      visible.value = false
      notify.success('Fluxo criado. Etapa 1 e Formulário da Etapa 1 já estão associados.')
      router.push({ name: 'flow-editor', params: { flowKey: res.flow.key } })
      return
    }
    createdKey.value = res.flow.key
    createdName.value = name.value.trim()
    if (await askNewFlow()) {
      notify.success('Fluxo criado. O agente está preparando a proposta no editor.')
      openCreated(true)
    } else {
      agentStartFailed.value = true
    }
  } catch (e) {
    if (e instanceof ApiError && e.status === 422) errors.value = e.errors
    else notify.error(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <Dialog v-model:visible="visible" modal :header="dialogHeader" :style="{ width: 'min(540px, 96vw)' }" :content-style="{ maxHeight: 'calc(100vh - 170px)', overflowY: 'auto' }">
    <div v-if="!createdKey" class="nf-kind" role="radiogroup" aria-label="Tipo de item">
      <button type="button" role="radio" :aria-checked="kind === 'flow'" :class="{ active: kind === 'flow' }" data-create-kind="flow" @click="kind = 'flow'">
        <i class="pi pi-sitemap" aria-hidden="true" />
        <span><b>Fluxo executável</b><small>Gera solicitações, tarefas e formulários</small></span>
      </button>
      <button type="button" role="radio" :aria-checked="kind === 'doc'" :class="{ active: kind === 'doc' }" data-create-kind="doc" @click="kind = 'doc'">
        <i class="pi pi-book" aria-hidden="true" />
        <span><b>Documentação de processo</b><small>Só desenho BPMN e documentação oficial</small></span>
      </button>
    </div>

    <NewDocForm v-if="kind === 'doc'" :area="area" @cancel="visible = false" @created="onDocCreated" />

    <template v-else>
      <p class="tm-muted" style="margin:0 0 16px;font-size:12px">Defina o processo. O sistema criará a primeira etapa e o formulário já associados para você começar a configurar.</p>
      <form @submit.prevent="create">
        <div class="tm-field">
          <label for="nf-name">Nome do fluxo <span class="tm-req">*</span></label>
          <input id="nf-name" v-model="name" required maxlength="90" placeholder="Ex.: Solicitação de compra" autofocus />
          <div v-if="errors.name" class="tm-hint" style="color:var(--red)">{{ errors.name[0] }}</div>
        </div>
        <IconPicker v-model="icon" variant="create" />
        <div v-if="errors.icon" data-testid="icon-error" class="tm-hint" style="color:var(--red);margin:-8px 0 12px" role="alert">{{ errors.icon[0] }}</div>
        <div class="tm-field">
          <label for="nf-cat">Área / categoria</label>
          <select id="nf-cat" v-model="category">
            <option v-for="c in categories" :key="c">{{ c }}</option>
          </select>
          <div v-if="goneCategory" class="tm-hint" role="status">{{ goneCategory }} não aparece mais: foi excluída.</div>
          <div v-else-if="category === 'Outros'" class="tm-hint"><b>Outros</b> reúne fluxos sem área.</div>
        </div>
        <div class="tm-field">
          <label for="nf-desc">Descrição</label>
          <textarea id="nf-desc" v-model="description" maxlength="240" placeholder="Para que serve este processo? (opcional)" />
        </div>
        <div class="tm-field">
          <label for="nf-key">Chave técnica</label>
          <input id="nf-key" v-model="key" maxlength="64" pattern="[a-z][a-z0-9_]{2,63}" @input="keyTouched = true" />
          <div class="tm-hint">Identificador do processo no BPMN. Sugerida a partir do nome; não muda depois de publicada.</div>
          <div v-if="errors.key" class="tm-hint" style="color:var(--red)">{{ errors.key[0] }}</div>
        </div>
        <div v-if="agentVisible" class="tm-field nf-agent">
          <label class="nf-agent-check" :class="{ disabled: agentOptionDisabled }">
            <input id="nf-agent" type="checkbox" v-model="useAgent" :disabled="agentOptionDisabled" />
            <span><b>Montar o fluxo com o agente de IA</b></span>
          </label>
          <div v-if="agentReason" class="tm-hint" role="status">{{ agentReason }}</div>
          <div v-else-if="!useAgent" class="tm-hint">Descreva o processo em texto e revise uma proposta de etapas, rotas e formulários.</div>
          <div v-if="consentPending" class="nf-consent" data-testid="agent-consent">
            <h3>Antes de usar o agente</h3>
            <p>O agente monta etapas, rotas e campos a partir do que você escrever. Ele só propõe: você revisa e escolhe o que aplicar.</p>
            <p><b>O que ele recebe</b><br />O texto do pedido, o nome, a área e a descrição do fluxo e a definição do rascunho.</p>
            <p><b>O que ele nunca recebe</b><br />Solicitações, respostas, anexos, dados de pessoas, e-mails ou senhas.</p>
            <label class="nf-consent-check">
              <input type="checkbox" :checked="consentGiven" :disabled="consentSaving" @change="toggleConsent" />
              <span>Li e entendi que os pedidos vão para {{ providerName }} e que não devo escrever dados pessoais.</span>
            </label>
          </div>
          <template v-else-if="useAgent">
            <div class="tm-hint">O agente cria um primeiro rascunho (etapas, rotas e formulários) a partir da sua descrição. Nada é aplicado sem a sua revisão, e você pode desfazer pelo histórico.</div>
            <div class="tm-field nf-prompt">
              <label for="nf-agent-prompt">Descreva o processo</label>
              <textarea id="nf-agent-prompt" v-model="agentPrompt" rows="5" placeholder="Quem participa, o que cada etapa decide e quais dados são pedidos." :aria-invalid="agentOver" aria-describedby="nf-agent-count nf-agent-warn" />
              <div class="nf-agent-row"><span id="nf-agent-count" :class="{ over: agentOver }">{{ agentPrompt.length.toLocaleString('pt-BR') }} / {{ maxPrompt.toLocaleString('pt-BR') }}</span></div>
              <div class="nf-examples">
                <span>Exemplos de pedido (toque para usar)</span>
                <button v-for="ex in AGENT_EXAMPLES" :key="ex" type="button" class="tm-btn small nf-ex" @click="agentPrompt = ex">{{ ex }}</button>
              </div>
            </div>
            <p id="nf-agent-warn" class="tm-note nf-warn"><i class="pi pi-info-circle" aria-hidden="true" /><span>Não escreva dados pessoais. O nome, a área e a descrição do fluxo e o texto acima vão para {{ providerName }}, o provedor da organização. Nenhuma solicitação ou resposta é enviada.</span></p>
            <p class="tm-hint">A proposta pode levar vários minutos. Você poderá cancelar e revisar tudo antes de aplicar. Depois de criar, o editor abre com a gaveta do agente.</p>
          </template>
        </div>
        <div class="tm-note" style="margin-top:4px"><i class="pi pi-check" /><span>Ao criar, o rascunho já terá <b>Etapa 1</b> + <b>Formulário da Etapa 1</b> vinculados e um caminho inicial Início → Etapa 1 → Fim.</span></div>
        <div v-if="agentStartFailed && createdKey" ref="startFailedEl" class="nf-start-failed" role="alert">
          <b>O fluxo “{{ createdName }}” foi criado, mas o agente não conseguiu começar.</b>
          <p>O fluxo existe em branco e aparece no catálogo, em “Em construção”. Nenhum pedido foi gasto.</p>
          <p v-if="agentErrorDetail" class="nf-start-detail">{{ agentErrorDetail }}</p>
          <div class="tm-actions" style="justify-content:flex-end;margin-top:12px">
            <button type="button" class="tm-btn" :disabled="saving" @click="openAnyway">Abrir assim mesmo</button>
            <button type="button" class="tm-btn primary" :disabled="saving" @click="retryAgent"><i v-if="saving" class="pi pi-spin pi-spinner" aria-hidden="true" /><i v-else class="pi pi-sparkles" aria-hidden="true" /> Tentar de novo</button>
          </div>
        </div>
        <div v-else class="tm-actions" style="justify-content:flex-end;margin-top:18px">
          <button type="button" class="tm-btn" @click="visible = false">Cancelar</button>
          <button type="submit" class="tm-btn primary" :disabled="saving || name.trim().length < 3 || (useAgent && (!agentPrompt.trim() || agentOver))"><i class="pi pi-plus" /> {{ useAgent ? 'Criar e montar com o agente' : 'Criar fluxo' }}</button>
        </div>
      </form>
    </template>
  </Dialog>
</template>

<style scoped>
.nf-kind { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-bottom: 16px; }
@media (max-width: 480px) { .nf-kind { grid-template-columns: 1fr; } }
.nf-kind button { display: flex; align-items: flex-start; gap: 10px; padding: 10px 12px; border: 1.5px solid var(--line-strong); border-radius: 10px; background: var(--surface); color: var(--ink); font: inherit; text-align: left; cursor: pointer; }
.nf-kind button:hover { border-color: var(--brand); }
.nf-kind button.active { border-color: var(--brand); background: var(--brand-softer); }
.nf-kind button:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 2px; }
.nf-kind button i { font-size: 16px; color: var(--brand-text); margin-top: 2px; flex: none; }
.nf-kind button span { display: grid; gap: 2px; min-width: 0; }
.nf-kind button b { font-size: 12.5px; color: var(--ink); }
.nf-kind button small { font-size: 11px; color: var(--muted); line-height: 1.35; }
.nf-agent-check { display: flex; gap: 8px; align-items: flex-start; cursor: pointer; font-weight: 400; }
.nf-agent-check input { margin-top: 3px; width: 16px; height: 16px; accent-color: var(--brand); flex: none; }
.nf-agent-check.disabled { cursor: not-allowed; opacity: 0.75; }
.nf-consent { margin-top: 10px; padding: 12px; border: 1px solid var(--line); border-radius: 10px; background: #fafcfd; display: grid; gap: 8px; }
.nf-consent h3 { margin: 0; font-size: 14px; }
.nf-consent p { margin: 0; font-size: 12.5px; line-height: 1.5; color: #43566a; }
.nf-consent-check { display: flex; gap: 8px; align-items: flex-start; font-weight: 400; font-size: 12.5px; line-height: 1.45; }
.nf-consent-check input { margin-top: 2px; width: 16px; height: 16px; accent-color: var(--brand); flex: none; }
.nf-prompt { margin-top: 10px; }
.nf-agent-row { text-align: right; font-size: 11px; color: #53677a; margin-top: 4px; }
.nf-agent-row .over { color: var(--red); font-weight: 700; }
.nf-examples { display: grid; gap: 6px; margin-top: 8px; font-size: 12px; color: #43566a; }
.nf-ex { text-align: left; white-space: normal; }
.nf-warn { margin-top: 10px; }
.nf-start-failed { margin-top: 18px; padding: 12px; border: 1px solid #f0d49a; background: #fff6e6; border-radius: 10px; color: #5b4310; font-size: 12.5px; line-height: 1.5; }
.nf-start-failed p { margin: 6px 0 0; }
.nf-start-detail { overflow-wrap: anywhere; }
</style>
