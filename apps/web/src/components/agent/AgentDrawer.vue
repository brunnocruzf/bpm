<script setup lang="ts">
/**
 * Gaveta do Agente de BPMN (F2, boards 08 e 10 a 20). Só reflete o estado que a API devolve: o servidor decide
 * disponibilidade, limite e se uma proposta ainda pode ser aplicada. Nada é aplicado sem a pessoa marcar os itens.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import type { AiConversation, AiMode, HistoryResult } from '@/api/types'
import { PROVIDER_LABEL, PROVIDER_SHORT, SEVERITY_LABEL, personalDataLabels } from '@/composables/aiAgent'
import { fmtTime } from '@/composables/format'
import type { AgentChat, AgentPrefill, AgentThreadSummary } from '@/composables/useAgentChat'
import { FILL_EXAMPLE, TOUR_AGENT_PROMPT, tourBus } from '@/tour/bus'
import AgentProposal from './AgentProposal.vue'
import AgentText from './AgentText.vue'

const props = defineProps<{
  chat: AgentChat
  flowName: string
  versionNumber: number
  /** F05 (boards 03a e 03b): "rascunho v1" ou "v3 publicada" no cabeçalho */
  versionStatus?: string
  /** F05 (board 03c): quem está com a edição, para o aviso de só perguntar */
  holderName?: string | null
  /** quem administra vê o caminho até Configurações */
  canAdmin?: boolean
}>()
const emit = defineEmits<{ close: []; applied: [conversation: AiConversation]; undone: [result: HistoryResult]; history: [entryId: string]; 'focus-stage': [stageKey: string] }>()

const EXAMPLES = [
  'Adicione uma aprovação do gestor depois da abertura.',
  'Se o valor for maior que 5000, envie ao Financeiro.',
  'Crie o campo CNPJ obrigatório no formulário da etapa 1.',
  'Por que a validação acusa caminho sem fim?',
]
/** F05 (revisão 11/12): exemplos de pergunta para quando o convite fala de perguntar, não de mudar */
const ASK_EXAMPLES = [
  'O que a etapa de aprovação do gestor faz?',
  'Quem aprova uma compra acima de R$ 5.000?',
  'Por que a etapa ‘Conferência’ está sem prazo?',
  'Por que a validação acusa caminho sem fim?',
]
const prompt = ref('')
const field = ref<HTMLTextAreaElement | null>(null)
const root = ref<HTMLElement | null>(null)
const bodyEl = ref<HTMLElement | null>(null)
const av = computed(() => props.chat.availability.value)
const max = computed(() => av.value?.maxPromptCharacters ?? 2000)
const providerName = computed(() => (av.value?.provider ? PROVIDER_LABEL[av.value.provider] : 'o provedor da organização'))
const providerShort = computed(() => (av.value?.provider ? PROVIDER_SHORT[av.value.provider] : 'provedor'))
const sentTo = computed(() => (av.value?.provider ? `${providerName.value}, o provedor da organização` : 'o provedor da organização'))
const limit = computed(() => props.chat.limitReached.value)
/** F05 (boards 03a e 03b): "rascunho v1" ou "v3 publicada" no cabeçalho */
const versionLabel = computed(() => (props.versionStatus === 'published' ? `v${props.versionNumber} publicada` : `rascunho v${props.versionNumber}`))
/** F05: o modo efetivo vem do servidor quando só dá para perguntar (versão publicada, edição de outra pessoa) */
const explainOnly = computed(() => props.chat.explainOnly.value)
const mode = computed(() => props.chat.effectiveMode.value)
/** F05 (revisão 11/12): o convite do fio vazio fala de pergunta quando só existe Perguntar ou o modo escolhido é Perguntar */
const askEmpty = computed(() => explainOnly.value || mode.value === 'explain')
const setMode = (m: AiMode) => { if (!explainOnly.value) props.chat.mode.value = m }
/** O último pedido montava um fluxo novo e nada dele foi aplicado: o fluxo segue em branco (board 14). */
const blankNewFlow = computed(() => {
  const list = props.chat.visible.value
  const last = list[list.length - 1]
  return last?.origin === 'new_flow' && last.status !== 'applied'
})
const blocked = computed(() => limit.value || props.chat.busy.value || !!props.chat.preparing.value)
const empty = computed(() => !props.chat.visible.value.length && !props.chat.loadingThread.value)
const over = computed(() => prompt.value.length > max.value)
const canSend = computed(() => !!prompt.value.trim() && !over.value && !blocked.value)
const adjustLabel = computed(() => {
  const id = props.chat.adjusting.value
  const c = id ? props.chat.thread.value.find((x) => x.id === id) : null
  if (!c) return ''
  return c.status === 'text_only' ? `Continuando a resposta das ${fmtTime(c.createdAt)}` : `Ajustando a proposta das ${fmtTime(c.createdAt)}`
})
// F04 (boards 15 e 16): dados pessoais no pedido. O aviso fica junto do campo e nunca mostra o valor.
const pd = computed(() => props.chat.personalData.value)
const pdLabels = computed(() => personalDataLabels(pd.value?.types))
const pdFirst = ref<HTMLButtonElement | null>(null)
/** F04 (board 17c): o pedido veio do painel de validação; o aviso some ao enviar ou ao apagar o texto */
const prefilled = ref<AgentPrefill | null>(null)
/** F05 (board 01b): painel "Conversas deste rascunho" */
const showThreads = ref(false)
/** F05 (board 01): só o último turno fica aberto; clicar num recolhido abre-o */
const expandedTurn = ref<string | null>(null)
/** F07 (boards 17a a 17c): preferência da pessoa sobre a aplicação automática */
const showPrefs = ref(false)

function focusField() { void nextTick(() => field.value?.focus()) }
// F05 (board 04a): etiqueta de foco do próximo pedido, com a remoção
const focus = computed(() => props.chat.focus.value)
const focusLabel = computed(() => (focus.value ? (focus.value.fieldKey ? `campo “${focus.value.fieldLabel}”` : `etapa “${focus.value.stageLabel}”`) : ''))
const clearFocus = () => { props.chat.focus.value = null; focusField() }
/** F05 (boards 02a e 02b): perguntas do agente no turno */
const questionsOf = (c: AiConversation) => (c.questions?.length ? c.questions : [])
/** B11: a recusa que é escolha de desenho do fluxo vira pergunta, não correção */
const correctionLead = (corr: NonNullable<AiConversation['correction']>) =>
  corr.reason === 'asked' ? 'O agente perguntou em vez de propor.' : 'O agente corrigiu a própria resposta.'
const isAskTurn = (c: AiConversation) => c.correction?.reason === 'asked'
/** "Outro": a caixa livre abre dentro da resposta do turno, não no campo do rodapé */
const otherFor = ref<string | null>(null)
const otherText = ref('')
function openOther(c: AiConversation) { otherFor.value = c.id; otherText.value = '' }
async function sendOther() {
  const text = otherText.value.trim()
  if (!text) return
  otherFor.value = null
  otherText.value = ''
  await props.chat.ask(text)
}
/** Os caminhos saem da regra do BPM (uma decisão só condiciona as saídas), não da resposta do provedor: são sempre válidos. */
const DESIGN_CHOICE_OPTIONS = [
  { label: 'Uma decisão só: ela escolhe os caminhos e as outras etapas ficam em sequência depois dela.', prompt: 'Use uma decisão só, com as condições nas saídas dela, e deixe as demais etapas em sequência depois.' },
  { label: 'Uma ramificação: todos os caminhos acontecem ao mesmo tempo, sem condição.', prompt: 'Use uma ramificação em paralelo, sem condição nas saídas: todos os caminhos acontecem.' },
  { label: 'Tudo em sequência, sem decisão nenhuma.', prompt: 'Deixe as etapas em sequência, uma depois da outra, sem decisão.' },
]
const lastTurn = computed(() => props.chat.lastTurn.value)
/** board 02a: só perguntas sem proposta — a gaveta espera a resposta (aria-live) */
const waitingAnswers = computed(() => !!lastTurn.value?.questions?.length && lastTurn.value.status === 'text_only')
const isProposalTurn = (c: AiConversation) => c.status === 'proposal' || c.status === 'stale'
/** F05 (board 01): turnos antigos recolhidos; o último fica sempre aberto, e clicar num recolhido abre-o por cima */
const turnOpen = (c: AiConversation) => c.id === lastTurn.value?.id || expandedTurn.value === c.id
function toggleTurn(c: AiConversation) { if (c.id === lastTurn.value?.id) return; expandedTurn.value = expandedTurn.value === c.id ? null : c.id }
/** resumo do turno recolhido: a resposta e o que foi aplicado ou descartado */
function turnSummary(c: AiConversation): string {
  const n = itemsOf(c)
  const count = n ? `Propôs ${n} ${n === 1 ? 'mudança' : 'mudanças'}` : 'Sem mudanças'
  const q = c.questions?.length ?? 0
  switch (c.status) {
    case 'applied': return `${count} · ${n === 1 ? 'aplicada' : 'aplicadas'}${c.autoApplied ? ' automaticamente' : ''}`
    case 'discarded': return `${count} · descartada`
    case 'stale': return `${count} · desatualizada`
    case 'proposal': return count
    case 'text_only': return q ? `Fez ${q} ${q === 1 ? 'pergunta' : 'perguntas'}` : 'Respondeu, sem propor mudanças'
    case 'unsupported': return 'Não atendeu o pedido'
    case 'invalid': return c.errorCode === 'context_too_large' ? 'Fluxo grande demais para um pedido' : 'Proposta recusada pelo BPM'
    case 'provider_unavailable': return 'Sem resposta do provedor'
    case 'limit_reached': return 'O provedor pediu para esperar'
    case 'cancelled': return 'Cancelado'
    default: return ''
  }
}
/** F05 (board 01b): "3 pedidos · hoje, 14:31 a 14:52" */
function threadWhen(t: AgentThreadSummary): string {
  const count = `${t.count} ${t.count === 1 ? 'pedido' : 'pedidos'}`
  const day = new Date(t.lastAt)
  const now = new Date()
  const sameDay = (a: Date, b: Date) => a.toDateString() === b.toDateString()
  const yesterday = new Date(now); yesterday.setDate(now.getDate() - 1)
  const span = t.count > 1 && fmtTime(t.firstAt) !== fmtTime(t.lastAt) ? `${fmtTime(t.firstAt)} a ${fmtTime(t.lastAt)}` : fmtTime(t.lastAt)
  if (sameDay(day, now)) return `${count} · hoje, ${span}`
  if (sameDay(day, yesterday)) return `${count} · ontem, ${fmtTime(t.lastAt)}`
  return `${count} · ${new Intl.DateTimeFormat('pt-BR', { day: '2-digit', month: '2-digit' }).format(day)}, ${fmtTime(t.lastAt)}`
}
/** F05: o placeholder do campo acompanha o estado (board 01b, 02a, 02b, 03a, 03b, 03c, 04a, 04b) */
const placeholder = computed(() => {
  if (limit.value) return 'Limite de pedidos de hoje atingido'
  if (showThreads.value) return 'Escolha uma conversa para retomar…'
  if (focus.value && (mode.value === 'explain' || explainOnly.value)) return focus.value.fieldKey ? 'Pergunte sobre este campo…' : 'Pergunte sobre esta etapa…'
  if (focus.value) return focus.value.fieldKey ? 'Pergunte ou peça uma mudança neste campo…' : 'Pergunte ou peça uma mudança nesta etapa…'
  if (explainOnly.value) return props.versionStatus === 'published' ? 'Pergunte sobre esta versão…' : 'Pergunte sobre este rascunho…'
  if (mode.value === 'explain') return 'Pergunte sobre este fluxo…'
  if (props.chat.adjusting.value) return 'Descreva o ajuste…'
  const l = lastTurn.value
  if (l?.questions?.length) return isProposalTurn(l) ? 'Responda ou peça um ajuste…' : 'Responda ou peça outra coisa…'
  return props.chat.visible.value.length ? 'Peça um ajuste ou outra mudança…' : 'Escreva o que quer mudar neste fluxo…'
})
/** F07 (board 17): o modo de aplicação hoje, para a linha "Hoje: …" das preferências */
/** modo da organização: o informado pela API de preferências; sem ele, o efetivo da disponibilidade (que só difere com "nunca") */
const orgMode = computed(() => props.chat.prefsOrgMode.value ?? (props.chat.prefsAutoApply.value === 'never' ? null : av.value?.applyMode) ?? null)
const applyModeText = computed(() => (orgMode.value === 'auto_low_risk' ? 'aplicar sozinho o que for só texto' : 'confirmar sempre'))
/** F07 (boards 17a a 17c): a organização só confirma — não há o que escolher */
const prefsFixed = computed(() => orgMode.value === 'confirm')
watch(pd, (now) => { if (now) void nextTick(() => pdFirst.value?.focus()) })
watch(prompt, (now, before) => {
  // o aviso vale para o texto avisado: mudar o texto é voltar e editar
  const notice = props.chat.personalData.value
  if (notice && now !== before && notice.prompt === before.trim()) props.chat.dismissPersonalData()
  if (!now.trim()) prefilled.value = null
})
watch(() => props.chat.prefill.value, (p) => {
  if (!p) return
  prompt.value = p.text
  prefilled.value = p
  props.chat.prefill.value = null
  props.chat.adjusting.value = null
  // revisão do Designer (17c): ao preencher, mostre o início do pedido, não o fim
  void nextTick(() => { const f = field.value; if (f) { f.focus(); f.setSelectionRange(0, 0); f.scrollTop = 0 } })
}, { immediate: true })
onMounted(() => {
  void (async () => {
    await props.chat.loadAvailability()
    await props.chat.loadThread()
    await nextTick()
    if (props.chat.consentRequired.value) root.value?.querySelector<HTMLElement>('[data-first]')?.focus()
    else field.value?.focus()
  })()
})
watch(() => props.chat.visible.value.map((c) => `${c.id}:${c.status}`).join('|'), () => {
  void nextTick(() => { if (bodyEl.value) bodyEl.value.scrollTop = bodyEl.value.scrollHeight })
})

async function send() {
  if (!canSend.value) return
  const text = prompt.value.trim()
  const adjustingConv = props.chat.adjusting.value ? props.chat.thread.value.find((x) => x.id === props.chat.adjusting.value) : null
  const extra = adjustingConv?.origin === 'new_flow' ? { origin: 'new_flow' as const } : {}
  if (await props.chat.ask(text, extra)) prompt.value = ''
}
async function accept() {
  await props.chat.accept()
  focusField()
}
function useExample(text: string) { prompt.value = text; focusField() }
/** Tour (Parte 4): "Preencher com exemplo" escreve um pedido fictício; quem envia é a pessoa. */
const fillForTour = () => { if (!props.chat.consentRequired.value) { prompt.value = TOUR_AGENT_PROMPT; focusField() } }
tourBus.addEventListener(FILL_EXAMPLE, fillForTour)
onBeforeUnmount(() => tourBus.removeEventListener(FILL_EXAMPLE, fillForTour))
/** o pedido de fluxo novo continua fluxo novo ao tentar de novo, gerar de novo ou propor correção */
const originOf = (c: AiConversation) => (c.origin === 'new_flow' ? { origin: 'new_flow' as const } : {})
async function retry(c: AiConversation) { if (c.prompt) await props.chat.ask(c.prompt, originOf(c)) }
async function regenerate(c: AiConversation) { if (c.prompt) await props.chat.ask(c.prompt, { regenerateConversationId: c.id, ...originOf(c) }) }
/** board 18: "Propor a correção" escreve o pedido no campo para a pessoa revisar e enviar; não envia sozinho */
function proposeCorrection(c: AiConversation) { prompt.value = 'Proponha a correção.'; props.chat.adjusting.value = c.id; focusField() }
function askOther() { props.chat.adjusting.value = null; focusField() }
function backToEdit() { props.chat.dismissPersonalData(); focusField() }
async function sendAnyway() {
  const notice = props.chat.personalData.value
  if (!notice) return
  const fromField = notice.prompt === prompt.value.trim()
  if ((await props.chat.confirmPersonalData()) && fromField) prompt.value = ''
  focusField()
}
function rewrite(c: AiConversation) { prompt.value = c.prompt ?? ''; focusField() }
function adjust(c: AiConversation) { props.chat.adjusting.value = c.id; focusField() }
/** F05 (boards 02a e 02b): a pergunta vai para o campo, para a pessoa revisar e enviar */
function answerQuestion(question: string) { prompt.value = question; focusField() }
/** board 02a: "Assuma o que achar melhor" envia a frase no fio, como pedido */
async function assumeBest() { await props.chat.ask('Assuma o que achar melhor') }
/** board 06: "Apontar uma etapa" ativa a escolha no diagrama; a etiqueta entra no campo */
function pickStage() { props.chat.picking.value = true; focusField() }
/** F07 (boards 17a a 17c): preferências da pessoa sobre a aplicação automática */
function openPrefs() { showPrefs.value = true; void props.chat.loadPrefs() }
function togglePrefs() { showPrefs.value = !showPrefs.value; if (showPrefs.value) openPrefs() }
async function chooseAutoApply(autoApply: 'organization' | 'never') { await props.chat.saveAutoApply(autoApply) }
async function apply(c: AiConversation) {
  const result = await props.chat.apply(c.id)
  if (result) emit('applied', result)
}
async function undo(c: AiConversation) {
  const result = await props.chat.undo(c.id)
  if (result) {
    emit('undone', result)
  }
}
function onKey(e: KeyboardEvent) {
  if (e.key === 'Escape' && !(e.target as HTMLElement)?.closest('.p-dialog')) {
    e.stopPropagation()
    // F07: o popover de preferências fecha primeiro; o segundo Esc fecha a gaveta
    if (showPrefs.value) { showPrefs.value = false; return }
    emit('close')
  }
}
const problems = (c: AiConversation) => c.applied?.validation.problems ?? []
/** só mudanças contam; a observação é nota e não entra em "N mudanças" nem no "Aplicar selecionadas" */
const itemsOf = (c: AiConversation) => c.proposal?.items.filter((i) => i.type !== 'text').length ?? 0
const appliedOf = (c: AiConversation) => (c.applied?.itemIds ?? []).filter((id) => c.proposal?.items.some((i) => i.id === id && i.type !== 'text')).length
/** F07 (board 18): "às HH:MM" do Desfazer; sem hora, a frase fica sem ela */
const undoneWhen = (c: AiConversation) => (props.chat.undoneAt[c.id] ? ` às ${fmtTime(props.chat.undoneAt[c.id])}` : '')
const staleWhen =(c: AiConversation) => (c.staleBy?.changedAt ? ` às ${fmtTime(c.staleBy.changedAt)}` : '')
defineExpose({ focusField })
</script>

<template>
  <aside ref="root" data-tour="agente-painel" class="ag-drawer" role="region" aria-label="Agente de BPMN" @keydown="onKey">
    <header class="ag-dhead">
      <div class="ic" aria-hidden="true"><i class="pi pi-sparkles" /></div>
      <div class="ag-dtitle"><h2>Agente de BPMN</h2><small :title="`${flowName} · ${versionLabel}`">{{ flowName }} · {{ versionLabel }}</small></div>
      <button class="tm-btn small icon" type="button" aria-label="Fechar o agente" @click="emit('close')"><i class="pi pi-times" aria-hidden="true" /></button>
      <div class="ag-dactions">
        <button v-if="!chat.consentRequired.value && !empty" class="tm-btn small ghost" type="button" aria-label="Nova conversa" title="Nova conversa" @click="chat.newConversation(); focusField()"><i class="pi pi-plus" aria-hidden="true" /> Nova</button>
        <button v-if="!chat.consentRequired.value" class="tm-btn small ghost" type="button" :aria-pressed="showThreads ? 'true' : 'false'" :disabled="!chat.threads.value.length" @click="showThreads = !showThreads"><i class="pi pi-history" aria-hidden="true" /> Conversas</button>
        <!-- F07 (boards 17a a 17c): preferência da pessoa sobre a aplicação automática -->
        <button v-if="!chat.consentRequired.value" class="tm-btn small ghost" type="button" aria-haspopup="dialog" :aria-expanded="showPrefs ? 'true' : 'false'" @click="togglePrefs()"><i class="pi pi-cog" aria-hidden="true" /> Preferências</button>
      </div>
    </header>

    <!-- primeiro uso: uma vez por pessoa -->
    <div v-if="chat.consentRequired.value" class="ag-dbody">
      <div class="ag-first" data-tour="agente-consentimento">
        <h3>Antes de usar o agente</h3>
        <p>O agente de BPMN monta etapas, rotas e campos a partir do que você escrever. Ele só propõe: você revisa, escolhe o que aplicar e pode desfazer pelo histórico do rascunho.</p>
        <div class="ag-two">
          <div class="y"><b>O que ele recebe</b>O texto do seu pedido e a definição deste rascunho: etapas, rotas, nomes de grupos e campos dos formulários.</div>
          <div class="n"><b>O que ele nunca recebe</b>Solicitações, respostas de formulário, anexos, dados de pessoas, e-mails ou senhas.</div>
        </div>
        <p>Os pedidos vão para <b>{{ providerName }}</b>, o provedor escolhido pela sua organização em Configurações. Não escreva dados pessoais nos pedidos.</p>
        <button data-first data-tour="agente-aceitar" class="tm-btn primary" type="button" @click="accept"><i class="pi pi-check" aria-hidden="true" /> Entendi, continuar</button>
        <small class="tm-muted">Este aviso aparece uma vez por pessoa.</small>
      </div>
    </div>

    <template v-else>
      <div ref="bodyEl" class="ag-dbody" aria-live="polite" aria-relevant="additions text">
        <div v-if="chat.loadingThread.value" class="tm-muted" role="status"><i class="pi pi-spin pi-spinner" aria-hidden="true" /> Carregando as conversas…</div>

        <!-- F05 (board 01b): fios anteriores desta versão, agrupados por threadId -->
        <div v-else-if="showThreads" class="ag-conv">
          <div class="ag-cap">Conversas deste rascunho</div>
          <div class="ag-convlist">
            <div v-for="t in chat.threads.value" :key="t.id" class="ag-convrow">
              <div class="m"><b>{{ t.title || 'Pedido sem texto' }}</b><small>{{ threadWhen(t) }}</small></div>
              <span v-if="t.id === chat.currentThread.value" class="tm-pill brand">Em andamento</span>
              <button v-else class="tm-btn small" type="button" @click="chat.resumeThread(t.id); showThreads = false; focusField()">Retomar</button>
            </div>
          </div>
          <p class="tm-muted">Só as suas 50 conversas mais recentes neste rascunho. As conversas são apagadas depois do prazo definido em Configurações.</p>
          <button class="tm-btn small" type="button" style="width:max-content" @click="showThreads = false"><i class="pi pi-arrow-right" aria-hidden="true" style="transform:rotate(180deg)" /> Voltar à conversa</button>
        </div>

        <template v-else>
        <!-- F04 (board 17c): sem conversas, o aviso do pedido preenchido vem antes do convite; com conversas, no fim, junto do campo -->
        <div v-if="prefilled && empty" class="ag-banner info" role="status" data-testid="prefilled">
          <i class="pi pi-info-circle" aria-hidden="true" />
          <div><b>Pedido preenchido a partir da validação.</b> Revise o texto e clique em Enviar. Nada foi enviado ainda.
            <div class="ag-tags"><span v-if="prefilled.stageName" class="ag-tag">Etapa: {{ prefilled.stageName }}</span><span v-if="prefilled.severity" class="ag-tag">Problema: {{ SEVERITY_LABEL[prefilled.severity] }}</span></div>
          </div>
        </div>

        <div v-if="empty" class="ag-empty">
          <template v-if="askEmpty">
            <h3>O que você quer saber sobre este fluxo?</h3>
            <p>Descreva em português, do jeito que você explicaria a um colega. O agente responde em texto, com base no que está registrado no fluxo; nada é alterado.</p>
            <div class="ag-ex">
              <strong class="ag-exh">Exemplos:</strong>
              <button v-for="ex in ASK_EXAMPLES" :key="ex" class="ag-chip" type="button" :disabled="limit" @click="useExample(ex)">{{ ex }}</button>
            </div>
            <p class="tm-muted">{{ versionStatus === 'published' ? `O agente responde com base nesta versão publicada (v${versionNumber}), sem alterá-la.` : `O agente responde com base neste rascunho (v${versionNumber}), sem alterá-lo.` }}</p>
          </template>
          <template v-else>
            <h3>O que você quer mudar neste fluxo?</h3>
            <p>Descreva em português, do jeito que você explicaria a um colega. O agente propõe as mudanças e você escolhe o que aplicar.</p>
            <div class="ag-ex">
              <strong class="ag-exh">Exemplos:</strong>
              <button v-for="ex in EXAMPLES" :key="ex" class="ag-chip" type="button" :disabled="limit" @click="useExample(ex)">{{ ex }}</button>
            </div>
            <p class="tm-muted">O agente trabalha só neste rascunho (v{{ versionNumber }}). Ele nunca publica.</p>
          </template>
        </div>

        <template v-for="(c, i) in chat.visible.value" :key="c.id">
          <!-- F05 (board 01): turnos antigos recolhidos mostram o pedido, a resposta e o que foi aplicado ou descartado -->
          <button v-if="!turnOpen(c)" class="ag-turn" type="button" aria-expanded="false" @click="toggleTurn(c)">
            <i class="pi pi-chevron-right" aria-hidden="true" />
            <span class="tt"><b>Pedido {{ i + 1 }}</b><span>{{ c.prompt }}</span><span class="res" :class="{ dis: c.status === 'discarded' }">{{ turnSummary(c) }}</span></span>
          </button>
          <template v-else>
          <div v-if="c.prompt" class="ag-msg me"><span class="who">Você · {{ fmtTime(c.createdAt) }}</span><p>{{ c.prompt }}</p></div>

          <!-- Preparando -->
          <div v-if="c.status === 'preparing'" class="ag-msg bot" role="status">
            <span class="who">Agente</span>
            <p><b>Preparando a proposta</b><span class="ag-dots" aria-hidden="true"><i /><i /><i /></span></p>
            <p v-if="c.origin === 'new_flow'" class="tm-muted">Montar um fluxo completo pode levar vários minutos. Você pode fechar a gaveta e continuar no editor: a proposta aparece aqui quando ficar pronta, e o botão Agente mostra uma bolinha.</p>
            <p v-else class="tm-muted">Pode levar até 1 minuto. Se o rascunho mudar enquanto isso, a proposta chega marcada como desatualizada.</p>
            <p v-if="c.origin === 'new_flow'" class="tm-muted">Ainda não aplicamos nada: o fluxo continua em branco até você revisar a proposta.</p>
            <p v-if="chat.pollError.value" class="ag-neterr">Perdi o contato com o servidor. <button class="ag-link" type="button" @click="chat.resumePolling()">Tentar de novo</button></p>
            <button class="tm-btn small" type="button" @click="chat.cancel(c.id)">Cancelar</button>
          </div>

          <!-- Só texto (board 18 do F04): explicação legível e o caminho para pedir a correção, sem envio automático.
               F05 (boards 02a e 03a): com perguntas, o bloco delas substitui o banner e as ações; no modo Perguntar a resposta é só texto -->
          <div v-else-if="c.status === 'text_only'" class="ag-msg bot">
            <span class="who">Agente</span>
            <AgentText :text="c.responseText" />
            <div v-if="c.corrected && c.correction" class="ag-corr" role="status"><i class="pi pi-info-circle" aria-hidden="true" /><span><b>{{ correctionLead(c.correction) }}</b> {{ c.correction.summary }}</span></div>
            <div v-if="questionsOf(c).length" class="ag-q" aria-live="polite">
              <span class="cap">Perguntas do agente</span>
              <button v-for="q in questionsOf(c)" :key="q" class="ag-chip" type="button" :disabled="limit" @click="answerQuestion(q)">{{ q }}</button>
              <button class="ag-chip dashed" type="button" :disabled="limit" @click="assumeBest"><i class="pi pi-sparkles" aria-hidden="true" /> Assuma o que achar melhor</button>
              <div class="ag-qhint">Toque numa pergunta para responder na caixa abaixo. Você pode ignorar e pedir outra coisa.</div>
            </div>
            <!-- Escolha de desenho do fluxo: os caminhos são fixos (vêm da regra do BPM) e "Outro" abre a caixa livre -->
            <div v-else-if="isAskTurn(c)" class="ag-q" aria-live="polite">
              <span class="cap">Como você quer tratar isso no fluxo?</span>
              <button v-for="o in DESIGN_CHOICE_OPTIONS" :key="o.label" class="ag-chip" type="button" :disabled="limit" @click="chat.ask(o.prompt)">{{ o.label }}</button>
              <button v-if="otherFor !== c.id" class="ag-chip dashed" type="button" :disabled="limit" @click="openOther(c)">Outro — escrever do meu jeito</button>
              <div v-else class="ag-other">
                <label :for="`ag-other-${c.id}`">Escreva como você quer tratar isso no fluxo</label>
                <textarea :id="`ag-other-${c.id}`" v-model="otherText" rows="3" maxlength="2000" :disabled="limit" placeholder="Ex.: o gestor aprova e, se reprovar, volta para quem abriu." @keydown.enter.exact.prevent="sendOther" /><div class="ag-other-act">
                  <button class="tm-btn small" type="button" @click="otherFor = null">Cancelar</button>
                  <button class="tm-btn small primary" type="button" :disabled="limit || !otherText.trim()" @click="sendOther">Enviar</button>
                </div>
              </div>
              <div class="ag-qhint">Escolher um caminho envia o pedido na hora. “Outro” abre a caixa aqui mesmo.</div>
            </div>
            <template v-else>
              <div class="ag-banner info"><i class="pi pi-info-circle" aria-hidden="true" /><div>Resposta só em texto. Nada para aplicar.</div></div>
              <div class="ag-next">
                <button class="ag-chip auto" type="button" :disabled="limit" @click="proposeCorrection(c)"><i class="pi pi-sparkles" aria-hidden="true" /> Propor a correção</button>
                <button class="ag-chip auto" type="button" :disabled="limit" @click="askOther">Perguntar outra coisa</button>
              </div>
              <p class="ag-hint">“Propor a correção” escreve um novo pedido na caixa abaixo, para você revisar e enviar.</p>
            </template>
            <p v-if="c.usedFallback" class="ag-via" data-testid="used-fallback"><i class="pi pi-info-circle" aria-hidden="true" /><span>Respondido pelo provedor reserva, porque o principal falhou nesta tentativa.</span></p>
          </div>

          <!-- Proposta e proposta desatualizada -->
          <div v-else-if="c.status === 'proposal' || c.status === 'stale'" class="ag-msg bot">
            <span class="who">Agente</span>
            <div v-if="c.status === 'stale'" class="ag-banner warn" role="alert">
              <i class="pi pi-exclamation-triangle" aria-hidden="true" />
              <div><b>O rascunho mudou desde esta proposta.</b> <template v-if="c.staleBy?.name">{{ c.staleBy.name }} alterou o rascunho{{ staleWhen(c) }}.</template> Para não desfazer o trabalho dessa pessoa, aplicar fica bloqueado.</div>
            </div>
            <p v-else-if="c.origin === 'new_flow'">Montei um fluxo com <b>{{ itemsOf(c) }} {{ itemsOf(c) === 1 ? 'mudança' : 'mudanças' }}</b>. Nada foi aplicado ainda.</p>
            <p v-else>Montei uma proposta com <b>{{ itemsOf(c) }} {{ itemsOf(c) === 1 ? 'mudança' : 'mudanças' }}</b>. Nada foi aplicado ainda. Marque o que quer aplicar e veja cada item no diagrama e no formulário.</p>
            <!-- F05 (board 05): autocorreção discreta, sem ação -->
            <div v-if="c.corrected && c.correction" class="ag-corr" role="status"><i class="pi pi-info-circle" aria-hidden="true" /><span><b>{{ correctionLead(c.correction) }}</b> {{ c.correction.summary }}</span></div>
            <div v-if="c.origin === 'new_flow' && c.responseText" class="ag-assump" role="note">
              <b>Leia antes de aplicar: o agente assumiu coisas.</b>
              <AgentText :text="c.responseText" />
            </div>
            <AgentProposal
              :conversation="c" :selected="chat.selection[c.id] ?? []" :locked="c.status === 'stale' || chat.busy.value"
              :selection-notice="chat.selectionNotice[c.id]"
              :focus-id="chat.preview.value?.conversationId === c.id ? chat.preview.value.itemId : null"
              @toggle="(id, on) => chat.toggle(c.id, id, on)" @show="(id) => chat.showItem(c.id, c.proposal!.items.find((i) => i.id === id)!)"
            >
              <div class="ag-pbtns" data-tour="agente-proposta-acoes">
                <template v-if="c.status === 'stale'">
                  <button class="tm-btn small primary" type="button" :disabled="chat.busy.value || limit" @click="regenerate(c)"><i class="pi pi-refresh" aria-hidden="true" /> Gerar de novo</button>
                  <button class="tm-btn small" type="button" @click="chat.discard(c.id)">Descartar</button>
                  <button class="tm-btn small" type="button" disabled aria-disabled="true">Aplicar selecionadas</button>
                </template>
                <template v-else>
                  <button class="tm-btn small primary" type="button" data-tour="agente-aplicar" :disabled="!chat.selectedCount(c.id) || chat.busy.value" @click="apply(c)"><i :class="chat.busy.value ? 'pi pi-spin pi-spinner' : 'pi pi-check'" aria-hidden="true" /> Aplicar selecionadas ({{ chat.selectedCount(c.id) }})</button>
                  <button class="tm-btn small" type="button" @click="chat.discard(c.id)">Descartar</button>
                  <button class="tm-link-btn ag-nowrap" type="button" :disabled="limit" @click="adjust(c)">Pedir ajuste</button>
                </template>
              </div>
            </AgentProposal>
            <!-- F05 (board 02b): proposta e perguntas no mesmo turno; as perguntas não são obrigatórias -->
            <div v-if="questionsOf(c).length" class="ag-q" aria-live="polite">
              <span class="cap">Perguntas em aberto</span>
              <button v-for="q in questionsOf(c)" :key="q" class="ag-chip" type="button" :disabled="limit" @click="answerQuestion(q)">{{ q }}</button>
              <div class="ag-qhint">Responder gera uma nova proposta; esta continua valendo até você decidir.</div>
            </div>
            <p v-if="c.usedFallback" class="ag-via" data-testid="used-fallback"><i class="pi pi-info-circle" aria-hidden="true" /><span>Respondido pelo provedor reserva, porque o principal falhou nesta tentativa.</span></p>
          </div>

          <!-- Fora do suportado -->
          <div v-else-if="c.status === 'unsupported'" class="ag-msg bot">
            <span class="who">Agente</span>
            <AgentText :text="c.responseText" />
            <div v-if="c.corrected && c.correction" class="ag-corr" role="status"><i class="pi pi-info-circle" aria-hidden="true" /><span><b>{{ correctionLead(c.correction) }}</b> {{ c.correction.summary }}</span></div>
            <p v-if="c.usedFallback" class="ag-via" data-testid="used-fallback"><i class="pi pi-info-circle" aria-hidden="true" /><span>Respondido pelo provedor reserva, porque o principal falhou nesta tentativa.</span></p>
          </div>

          <!-- Proposta inválida -->
          <!-- F05 (board 06): o fluxo não cabe num único pedido; o foco vem da etapa que a pessoa apontar no diagrama -->
          <div v-else-if="c.status === 'invalid' && c.errorCode === 'context_too_large'" class="ag-msg bot">
            <span class="who">Agente</span>
            <div class="ag-banner warn" role="alert">
              <i class="pi pi-exclamation-triangle" aria-hidden="true" />
              <div><b>O fluxo é grande demais para um único pedido.</b> Aponte uma etapa ou peça por partes. Nada foi aplicado e este pedido não conta no limite do dia.</div>
            </div>
            <div class="ag-pbtns">
              <button class="tm-btn small primary" type="button" @click="pickStage"><i class="pi pi-eye" aria-hidden="true" /> Apontar uma etapa</button>
              <button class="tm-btn small" type="button" @click="focusField()">Pedir por partes</button>
            </div>
          </div>
          <div v-else-if="c.status === 'invalid'" class="ag-msg bot">
            <span class="who">Agente</span>
            <div class="ag-banner err" role="alert">
              <i class="pi pi-times-circle" aria-hidden="true" />
              <div><b>O agente sugeriu algo que o BPM não aceita.</b> <template v-if="c.corrected">Ele tentou corrigir a resposta uma vez e não conseguiu. </template>Nada foi aplicado e {{ c.origin === 'new_flow' ? 'o fluxo continua em branco' : 'o rascunho continua como estava' }}.
                <div v-if="c.responseText" class="ag-detail"><b>O que foi recusado:</b> {{ c.responseText }}</div>
              </div>
            </div>
            <div class="ag-pbtns">
              <button class="tm-btn small primary" type="button" :disabled="limit || chat.busy.value || !c.prompt" @click="retry(c)">Tentar de novo</button>
              <button class="tm-btn small" type="button" :disabled="!c.prompt" @click="rewrite(c)">Reescrever o pedido</button>
            </div>
            <p v-if="c.usedFallback" class="ag-via" data-testid="used-fallback"><i class="pi pi-info-circle" aria-hidden="true" /><span>Respondido pelo provedor reserva, porque o principal falhou nesta tentativa.</span></p>
          </div>

          <!-- Provedor indisponível -->
          <div v-else-if="c.status === 'provider_unavailable'" class="ag-msg bot">
            <span class="who">Agente</span>
            <div class="ag-banner err" role="alert">
              <i class="pi pi-times-circle" aria-hidden="true" />
              <div><b>Não consegui falar com o provedor.</b> O serviço {{ providerShort }} não respondeu<template v-if="c.errorCode"> (<code>{{ c.errorCode }}</code>)</template>. <template v-if="c.origin === 'new_flow'">O fluxo continua em branco, e esta tentativa não conta no limite do dia.</template><template v-else>Seu pedido foi mantido e esta tentativa não conta no limite do dia.</template></div>
            </div>
            <div class="ag-pbtns"><button class="tm-btn small primary" type="button" :disabled="chat.busy.value || !c.prompt" @click="retry(c)">Tentar de novo</button></div>
          </div>

          <!-- O provedor pediu para esperar (throttled). O limite do dia é outro caso: vem da disponibilidade e do 429 no envio -->
          <div v-else-if="c.status === 'limit_reached'" class="ag-msg bot">
            <span class="who">Agente</span>
            <div class="ag-banner warn" role="alert"><i class="pi pi-clock" aria-hidden="true" /><div><b>O provedor pediu para esperar.</b> O limite de chamadas dele foi atingido. Seu pedido foi mantido, tente de novo em alguns minutos. Esta tentativa não conta no limite do dia.</div></div>
            <div class="ag-pbtns"><button class="tm-btn small primary" type="button" :disabled="chat.busy.value || limit || !c.prompt" @click="retry(c)">Tentar de novo</button></div>
          </div>

          <!-- Aplicada -->
          <div v-else-if="c.status === 'applied' && c.applied" class="ag-msg bot">
            <span class="who">Agente</span>
            <!-- F07 (board 18): aplicada sozinha pelo modo de baixo risco; Desfazer continua funcionando -->
            <template v-if="c.autoApplied">
              <div v-if="chat.undone[c.id]" class="ag-banner info" role="status"><i class="pi pi-undo" aria-hidden="true" /><div><b>Aplicação automática desfeita</b>{{ undoneWhen(c) }}. O rascunho voltou ao que era antes.</div></div>
              <div v-else class="ag-banner ok" role="status">
                <i class="pi pi-check-circle" aria-hidden="true" />
                <div><b>Aplicado automaticamente.</b> {{ c.responseText ?? 'Só o que é texto foi mudado.' }}
                  <div v-if="c.applied.historyEntryId" class="ag-minibtns">
                    <button class="tm-btn small" type="button" :disabled="chat.busy.value" @click="undo(c)"><i class="pi pi-undo" aria-hidden="true" /> Desfazer</button>
                    <button class="ag-link" type="button" @click="emit('history', c.applied.historyEntryId)">Ver no histórico</button>
                  </div>
                </div>
              </div>
              <p class="ag-via">Só texto é aplicado sozinho. Para mudar isso, use Preferências.</p>
            </template>
            <template v-else>
            <div v-if="chat.undone[c.id]" class="ag-banner info" role="status"><i class="pi pi-undo" aria-hidden="true" /><div><b>Desfeito.</b> O rascunho voltou ao estado de antes das {{ appliedOf(c) }} {{ appliedOf(c) === 1 ? 'mudança' : 'mudanças' }}.</div></div>
            <div v-else class="ag-banner ok" role="status">
              <i class="pi pi-check-circle" aria-hidden="true" />
              <div><b>Aplicado: {{ appliedOf(c) }} de {{ itemsOf(c) }} {{ itemsOf(c) === 1 ? 'mudança' : 'mudanças' }}.</b> <template v-if="c.applied.historyEntryId">Ficou registrado no histórico como um único evento do agente. Um único Desfazer reverte tudo.</template><template v-else>A descrição e o ícone ficam no cadastro do fluxo: o Desfazer não os reverte.</template></div>
            </div>
            <AgentProposal :conversation="c" :selected="[]" applied locked :undone="!!chat.undone[c.id]">
              <div v-if="!chat.undone[c.id] && c.applied.historyEntryId" class="ag-pbtns">
                <button class="tm-btn small" type="button" data-tour="agente-desfazer" :disabled="chat.busy.value" @click="undo(c)"><i class="pi pi-undo" aria-hidden="true" /> Desfazer o que o agente aplicou</button>
                <button class="tm-btn small" type="button" @click="emit('history', c.applied.historyEntryId)"><i class="pi pi-history" aria-hidden="true" /> Ver no histórico</button>
              </div>
            </AgentProposal>
            <div v-if="!chat.undone[c.id]" class="ag-banner" :class="c.applied.validation.valid && !problems(c).length ? 'ok' : 'warn'">
              <i class="pi" :class="c.applied.validation.valid && !problems(c).length ? 'pi-check' : 'pi-exclamation-triangle'" aria-hidden="true" />
              <div v-if="!problems(c).length"><b>Validador:</b> sem problemas.</div>
              <div v-else>
                <b>Validador: {{ problems(c).length }} {{ problems(c).length === 1 ? 'aviso' : 'avisos' }}.</b>
                <ul class="ag-problems"><li v-for="(p, i) in problems(c)" :key="i">{{ p.message }} <button v-if="p.stageKey" class="ag-link" type="button" @click="emit('focus-stage', String(p.stageKey))">Ver</button></li></ul>
              </div>
            </div>
            </template>
            <p v-if="c.usedFallback" class="ag-via" data-testid="used-fallback"><i class="pi pi-info-circle" aria-hidden="true" /><span>Respondido pelo provedor reserva, porque o principal falhou nesta tentativa.</span></p>
          </div>

          <div v-else-if="c.status === 'discarded'" class="ag-msg bot"><span class="who">Agente</span><p class="tm-muted">Proposta descartada. Nada foi aplicado.</p></div>
          <!-- Cancelado: no fluxo novo (board 14, estado 6) o fluxo segue em branco e dá para pedir de novo -->
          <div v-else-if="c.status === 'cancelled'" class="ag-msg bot">
            <span class="who">Agente</span>
            <template v-if="c.origin === 'new_flow'">
              <div class="ag-banner info" role="status"><i class="pi pi-info-circle" aria-hidden="true" /><div><b>Você cancelou.</b> Nada foi aplicado e o fluxo continua em branco.</div></div>
              <div class="ag-pbtns"><button class="tm-btn small" type="button" :disabled="limit || chat.busy.value || !c.prompt" @click="retry(c)">Pedir de novo</button></div>
            </template>
            <p v-else class="tm-muted">Pedido cancelado. Esta tentativa não conta no limite do dia.</p>
          </div>
          </template>
        </template>

        <!-- F05 (board 01): a memória do fio é do servidor (B12, últimos 6 pedidos) -->
        <p v-if="chat.visible.value.length" class="tm-muted ag-turnnote">O agente lembra dos últimos 6 pedidos desta conversa. Outra conversa começa do zero.</p>

        <div v-if="prefilled && !empty && !chat.loadingThread.value" class="ag-banner info" role="status" data-testid="prefilled">
          <i class="pi pi-info-circle" aria-hidden="true" />
          <div><b>Pedido preenchido a partir da validação.</b> Revise o texto e clique em Enviar. Nada foi enviado ainda.
            <div class="ag-tags"><span v-if="prefilled.stageName" class="ag-tag">Etapa: {{ prefilled.stageName }}</span><span v-if="prefilled.severity" class="ag-tag">Problema: {{ SEVERITY_LABEL[prefilled.severity] }}</span></div>
          </div>
        </div>

        <div v-if="limit" class="ag-msg bot" role="status">
          <span class="who">Agente</span>
          <!-- Fluxo novo que ainda não recebeu a proposta aplicada (board 14, estado 1) -->
          <div v-if="blankNewFlow" class="ag-banner warn" data-testid="limit-new-flow">
            <i class="pi pi-exclamation-triangle" aria-hidden="true" />
            <div><b>Você usou os {{ av?.dailyLimit }} pedidos de hoje.</b> O fluxo foi criado em branco. Volte amanhã para pedir ao agente, ou monte o fluxo à mão agora.</div>
          </div>
          <div v-else class="ag-banner warn">
            <i class="pi pi-clock" aria-hidden="true" />
            <div>
              <b>Você usou os {{ av?.dailyLimit }} pedidos de hoje.</b> Volte amanhã, a partir da meia-noite.
              <template v-if="canAdmin"> Se precisar de mais, aumente o limite em Configurações → Agente de BPMN (IA).</template><template v-else> Se precisar de mais, peça a quem administra para aumentar o limite em Configurações → Agente de BPMN (IA).</template>
              <p>As conversas de hoje continuam aqui para consulta, e as propostas já geradas ainda podem ser aplicadas.</p>
            </div>
          </div>
        </div>
        </template>
      </div>

      <footer class="ag-dfoot">
        <!-- F07 (boards 17a a 17c): preferência da pessoa sobre a aplicação automática -->
        <div v-if="showPrefs" class="ag-prefs" role="dialog" aria-label="Preferências do agente">
          <div class="ag-prefshead"><b>Preferências do agente</b><button class="ag-link" type="button" @click="showPrefs = false">Fechar</button></div>
          <template v-if="prefsFixed">
            <div class="ag-banner info" role="status"><i class="pi pi-info-circle" aria-hidden="true" /><div>A organização exige confirmação em toda proposta. Aqui não há o que escolher.</div></div>
          </template>
          <template v-else>
            <label class="ag-radio"><input type="radio" name="ag-autoapply" value="organization" :checked="chat.prefsAutoApply.value !== 'never'" :disabled="chat.prefsBusy.value" @change="chooseAutoApply('organization')"><span><b>Usar o modo da organização</b><p>Hoje: {{ applyModeText }}.</p></span></label>
            <label class="ag-radio"><input type="radio" name="ag-autoapply" value="never" :checked="chat.prefsAutoApply.value === 'never'" :disabled="chat.prefsBusy.value" @change="chooseAutoApply('never')"><span><b>Nunca aplicar sozinho</b><p>Toda proposta espera a sua confirmação, mesmo a que só muda texto.</p></span></label>
          </template>
          <div v-if="av" class="tm-muted" role="status">Para você, o agente {{ av.applyMode === 'auto_low_risk' ? 'aplica sozinho o que for só texto' : 'nunca aplica sozinho' }}.</div>
        </div>
        <div v-if="chat.error.value" class="ag-banner err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><div>{{ chat.error.value }} <button class="ag-link" type="button" @click="chat.clearError()">Fechar</button></div></div>
        <!-- F05 (boards 03b e 03c): só perguntar numa versão publicada ou no rascunho de outra pessoa -->
        <div v-if="explainOnly" class="ag-banner info" role="note">
          <i class="pi pi-lock" aria-hidden="true" />
          <div v-if="versionStatus === 'published'">Esta versão está <b>publicada</b> e não pode ser alterada. Você pode perguntar sobre ela; para mudar, crie um rascunho.</div>
          <div v-else><b>{{ holderName || 'Outra pessoa' }}</b> está com a edição deste rascunho. Você pode perguntar; só ele pode pedir mudanças.</div>
        </div>
        <!-- F05 (boards 01, 03a e 04a): modo do pedido e etiqueta de foco -->
        <div v-if="!chat.consentRequired.value" class="ag-footcfg">
          <div class="ag-seg" role="group" aria-label="Modo do pedido">
            <button type="button" :aria-pressed="mode === 'ask' ? 'true' : 'false'" :disabled="explainOnly" @click="setMode('ask')">Pedir mudança</button>
            <button type="button" :aria-pressed="mode === 'explain' ? 'true' : 'false'" @click="setMode('explain')">Perguntar</button>
          </div>
          <span v-if="focus" class="ag-focus"><i class="pi pi-eye" aria-hidden="true" style="font-size:11px" /> Foco: {{ focusLabel }} <button type="button" aria-label="Remover o foco" @click="clearFocus">×</button></span>
        </div>
        <div v-if="waitingAnswers" aria-live="polite" class="tm-muted ag-wait">Aguardando a sua resposta.</div>
        <div v-if="adjustLabel" class="ag-adj"><i class="pi pi-pencil" aria-hidden="true" /> {{ adjustLabel }} <button class="ag-link" type="button" @click="chat.adjusting.value = null">Cancelar ajuste</button></div>
        <!-- F04 (boards 15 e 16): dados pessoais no pedido; só tipos e contagens, o texto do campo fica como está -->
        <div v-if="pd" class="ag-banner" :class="pd.blocked ? 'err' : 'warn'" role="alert" data-testid="personal-data">
          <i class="pi" :class="pd.blocked ? 'pi-times-circle' : 'pi-exclamation-triangle'" aria-hidden="true" />
          <div>
            <b>{{ pd.blocked ? 'A organização não permite dados pessoais no pedido.' : 'Este pedido parece ter dados pessoais.' }}</b><br>
            Encontrei: <template v-for="(label, i) in pdLabels" :key="label">{{ i === 0 ? '' : i === pdLabels.length - 1 ? ' e ' : ', ' }}<b>{{ label }}</b></template>.
            <template v-if="pd.blocked">Tire esses dados do texto e envie de novo. O agente só precisa dos nomes das etapas e dos campos.</template>
            <template v-else>Os valores não aparecem neste aviso nem ficam guardados nele. Para montar fluxos, o agente só precisa dos nomes das etapas e dos campos.</template>
            <div class="ag-pdbtns">
              <button ref="pdFirst" class="tm-btn primary small" type="button" @click="backToEdit"><i class="pi pi-pencil" aria-hidden="true" /> Voltar e editar</button>
              <button v-if="!pd.blocked" class="tm-btn small" type="button" :disabled="chat.busy.value" @click="sendAnyway">Enviar mesmo assim</button>
            </div>
            <p v-if="pd.blocked" class="ag-pdnote">Esta regra é definida por quem administra o servidor. Nada foi enviado e o pedido não gastou o limite do dia.</p>
            <p v-else class="ag-pdnote">Se enviar, o pedido vai como está escrito para {{ providerName }}. A confirmação fica na auditoria, só com os tipos e as quantidades.</p>
          </div>
        </div>
        <label class="tm-sr-only" for="ag-prompt">Pedido ao agente</label>
        <textarea
          id="ag-prompt" ref="field" v-model="prompt" data-tour="agente-pedido" class="ag-ta" rows="3" :disabled="limit || showThreads" :aria-invalid="over" aria-describedby="ag-count ag-warn"
          :placeholder="placeholder" @keydown.ctrl.enter.prevent="send" @keydown.meta.enter.prevent="send"
        />
        <div class="ag-frow">
          <span id="ag-count" :class="{ over }">{{ prompt.length.toLocaleString('pt-BR') }} / {{ max.toLocaleString('pt-BR') }}</span>
          <span v-if="av" class="sp">Pedidos de hoje: {{ av.usedToday }} de {{ av.dailyLimit }}</span><span v-else class="sp" />
          <button class="tm-btn small primary" type="button" data-tour="agente-enviar" :disabled="!canSend" @click="send"><i :class="chat.busy.value ? 'pi pi-spin pi-spinner' : 'pi pi-send'" aria-hidden="true" /> Enviar</button>
        </div>
        <p id="ag-warn" class="ag-warn"><i class="pi pi-info-circle" aria-hidden="true" /><span>Não escreva dados pessoais. O pedido e a definição deste rascunho vão para {{ sentTo }}.</span></p>
      </footer>
    </template>
  </aside>
</template>

<style scoped>
.ag-nowrap { white-space: nowrap; }
.ag-drawer { position: fixed; top: 64px; right: 0; bottom: 0; z-index: 1000; display: flex; flex-direction: column; width: 440px; max-width: 100vw; background: #fff; border-left: 1px solid var(--line); box-shadow: -10px 0 30px rgba(25, 46, 68, 0.12); font-size: 13px; color: #1d2b3a; }
@media (max-width: 960px) { .ag-drawer { width: 100%; max-width: 100%; border-left: 0; } }
.ag-dhead { display: grid; grid-template-columns: auto 1fr auto; align-items: center; gap: 10px; padding: 12px 14px; border-bottom: 1px solid var(--line); }
.ag-dhead .ic { width: 32px; height: 32px; border-radius: 10px; display: grid; place-items: center; background: var(--brand-soft); color: var(--brand-text); flex: none; font-size: 15px; }
.ag-dhead .ag-dtitle { min-width: 0; }
.ag-dhead h2 { margin: 0; font-size: 15px; line-height: 1.25; letter-spacing: -0.01em; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ag-dhead small { display: block; font-size: 11.5px; color: #53677a; margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ag-dhead > .tm-btn.icon.small { flex: none; }
.ag-dactions { grid-column: 1 / -1; display: flex; gap: 6px; justify-content: flex-end; align-items: center; flex-wrap: wrap; row-gap: 6px; }
.ag-dactions .tm-btn.small { white-space: nowrap; min-height: 30px; border-radius: 999px; }
.ag-dbody { flex: 1; min-height: 0; overflow-y: auto; padding: 14px 16px; display: flex; flex-direction: column; gap: 12px; background: #fafcfd; }
.ag-msg { max-width: 92%; padding: 10px 12px; border-radius: 12px; line-height: 1.5; font-size: 13px; display: grid; gap: 8px; }
.ag-msg.me { align-self: flex-end; background: var(--brand-soft); border: 1px solid var(--brand-line); border-bottom-right-radius: 4px; }
.ag-msg.bot { align-self: stretch; max-width: 100%; background: #fff; border: 1px solid var(--line); border-bottom-left-radius: 4px; }
.ag-msg .who { display: block; font-size: 11px; font-weight: 700; color: #53677a; margin-bottom: -4px; }
.ag-msg p { margin: 0; }
.ag-msg ul { margin: 0; padding-left: 18px; }
.ag-msg li { margin: 2px 0; }
.ag-dfoot { padding: 12px 16px 14px; border-top: 1px solid var(--line); display: grid; gap: 8px; background: #fff; }
.ag-ta { width: 100%; min-height: 64px; resize: none; border: 1px solid var(--line-strong); border-radius: 10px; padding: 9px 11px; font: inherit; font-size: 13px; color: #1d2b3a; background: #fff; box-sizing: border-box; }
.ag-ta:disabled { background: #f4f7f9; color: #6b7a8a; }
.ag-ta:focus { outline: none; border-color: color-mix(in srgb, var(--brand) 60%, #fff); box-shadow: 0 0 0 3px var(--brand-shadow); }
.ag-frow { display: flex; align-items: center; gap: 8px; font-size: 11px; color: #53677a; }
.ag-frow .sp { flex: 1; }
.ag-frow .over { color: var(--red); font-weight: 700; }
.ag-warn { margin: 0; font-size: 11px; color: #53677a; display: flex; gap: 6px; align-items: flex-start; line-height: 1.45; }
.ag-warn i { margin-top: 1px; }
.ag-adj { font-size: 12px; color: var(--brand-text); display: flex; gap: 6px; align-items: center; }
.ag-ex { display: grid; gap: 8px; }
.ag-exh { font-size: 12px; color: #43566a; }
.ag-chip { display: block; width: 100%; text-align: left; padding: 9px 12px; border: 1px solid var(--line); border-radius: 10px; background: #fff; font: inherit; font-size: 12.5px; color: #344455; cursor: pointer; line-height: 1.4; }
.ag-chip:hover:not(:disabled) { background: var(--brand-softer); border-color: var(--brand-line); }
.ag-chip:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 1px; }
.ag-chip:disabled { opacity: 0.55; cursor: not-allowed; }
.ag-empty { display: grid; gap: 10px; text-align: left; }
.ag-empty h3 { margin: 0; font-size: 14px; }
.ag-empty p { margin: 0; font-size: 12.5px; color: #43566a; line-height: 1.5; }
.ag-first { display: grid; gap: 12px; }
.ag-first h3 { margin: 0; font-size: 15px; }
.ag-first p { margin: 0; font-size: 12.5px; line-height: 1.55; color: #344455; }
.ag-two { display: grid; gap: 8px; }
.ag-two div { padding: 10px 12px; border-radius: 10px; font-size: 12px; line-height: 1.5; border: 1px solid; }
.ag-two .y { background: #eef5fb; border-color: #c7dbee; color: #27465f; }
.ag-two .n { background: #f4f7f9; border-color: #dde5ec; color: #344455; }
.ag-two b { display: block; margin-bottom: 2px; }
.ag-dots { display: inline-flex; gap: 4px; vertical-align: middle; margin-left: 4px; }
.ag-dots i { width: 6px; height: 6px; border-radius: 50%; background: #8aa0b2; animation: ag-pulse 1.2s infinite; }
.ag-dots i:nth-child(2) { animation-delay: 0.2s; }
.ag-dots i:nth-child(3) { animation-delay: 0.4s; }
@keyframes ag-pulse { 50% { opacity: 0.25; } }
@media (prefers-reduced-motion: reduce) { .ag-dots i { animation: none; } }
.ag-banner { display: flex; gap: 10px; align-items: flex-start; padding: 10px 12px; border-radius: 10px; font-size: 12.5px; line-height: 1.5; border: 1px solid; }
.ag-banner.warn { background: #fff6e6; border-color: #f0d49a; color: #5b4310; }
.ag-banner.err { background: #fdecec; border-color: #f1b9b9; color: #7a1f1f; }
.ag-banner.ok { background: #eaf7ef; border-color: #b6dfc5; color: #1d5a34; }
.ag-banner.info { background: #eef5fb; border-color: #c7dbee; color: #27465f; }
.ag-banner i { margin-top: 2px; flex: none; }
.ag-banner p { margin: 6px 0 0; }
.ag-banner code { font-size: 11px; background: rgba(255, 255, 255, 0.7); padding: 1px 5px; border-radius: 4px; }
.ag-detail { margin: 6px 0 0; padding: 8px 10px; border-radius: 8px; background: rgba(255, 255, 255, 0.7); font-size: 11.5px; }
.ag-problems { margin: 4px 0 0; padding-left: 18px; }
.ag-link { background: none; border: 0; padding: 0; font: inherit; color: var(--brand-text); text-decoration: underline; cursor: pointer; }
.ag-neterr { color: #7a1f1f; font-size: 12px; }
.ag-via { display: flex; gap: 6px; align-items: center; margin: 8px 0 0; font-size: 11px; color: #5f6f80; }
.ag-assump { display: grid; gap: 6px; padding: 10px 12px; border-radius: 10px; background: #eef5fb; border: 1px solid #c7dbee; color: #27465f; font-size: 12.5px; line-height: 1.5; margin-bottom: 10px; }
.ag-assump p { margin: 0; } .ag-assump ul { margin: 0; padding-left: 18px; }
.ag-pbtns { display: flex; gap: 8px; flex-wrap: wrap; padding: 10px 12px; background: #fafcfd; border-top: 1px solid var(--line); }
.ag-msg > .ag-pbtns { padding: 0; background: none; border-top: 0; }
/* F04: resposta explicativa (board 18), pedido preenchido (17c) e dados pessoais (15 e 16) */
.ag-next { display: flex; gap: 8px; flex-wrap: wrap; }
.ag-chip.auto { display: inline-flex; align-items: center; gap: 6px; width: auto; }
.ag-msg .ag-hint { color: #5f6f80; font-size: 12px; line-height: 1.5; }
.ag-tags { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 6px; }
.ag-tag { padding: 3px 9px; border-radius: 99px; background: #eef2f5; color: #344455; font-size: 11px; font-weight: 700; }
.ag-pdbtns { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 10px; }
.ag-banner .ag-pdnote { margin: 8px 0 0; font-size: 12px; color: #5f6f80; }
/* F05 (board 01): turnos antigos recolhidos */
.ag-turn { display: flex; gap: 8px; align-items: flex-start; width: 100%; text-align: left; padding: 9px 12px; border: 1px solid var(--line); border-radius: 10px; background: #fff; font: inherit; cursor: pointer; }
.ag-turn:hover { background: var(--brand-softer); border-color: var(--brand-line); }
.ag-turn:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 1px; }
.ag-turn > i { color: #8aa0b2; margin-top: 2px; font-size: 11px; }
.ag-turn .tt { display: grid; gap: 2px; min-width: 0; }
.ag-turn .tt b { font-size: 11px; font-weight: 700; color: #53677a; }
.ag-turn .tt > span:nth-child(2) { font-size: 12.5px; color: #1d2b3a; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.ag-turn .res { font-size: 11px; color: #5f6f80; font-weight: 600; }
.ag-turn .res.dis { color: #8a97a3; }
.ag-turnnote { margin: 0; font-size: 11px; }
/* F05 (boards 02a e 02b): perguntas do agente */
.ag-q { display: grid; gap: 8px; padding: 10px 12px; border: 1px solid #c7dbee; background: #eef5fb; border-radius: 10px; }
.ag-q .cap { font-size: 11px; font-weight: 700; color: #27465f; }
.ag-q .ag-chip { border-color: #c7dbee; }
.ag-chip.dashed { border-style: dashed; }
.ag-qhint { font-size: 11px; color: #5f6f80; line-height: 1.45; }
.ag-other { display: flex; flex-direction: column; gap: 6px; }
.ag-other label { font-size: 11.5px; color: #44586c; }
.ag-other textarea { width: 100%; box-sizing: border-box; padding: 9px 12px; border: 1px solid var(--brand-line); border-radius: 10px; font: inherit; font-size: 12.5px; line-height: 1.4; color: #243445; resize: vertical; }
.ag-other textarea:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 1px; }
.ag-other-act { display: flex; justify-content: flex-end; gap: 8px; }
/* F05 (board 05): autocorreção discreta, sem ação */
.ag-corr { display: flex; gap: 6px; align-items: flex-start; padding: 8px 10px; border-radius: 8px; background: #f4f7f9; border: 1px solid #dde5ec; color: #34455; font-size: 12px; line-height: 1.5; }
.ag-corr i { margin-top: 1px; color: #5f6f80; flex: none; }
/* F05 (board 04a e 04b): etiqueta de foco */
.ag-footcfg { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.ag-seg { display: inline-flex; border: 1px solid var(--line-strong); border-radius: 999px; padding: 2px; gap: 2px; }
.ag-seg button { border: 0; background: none; font: inherit; font-size: 12px; font-weight: 600; color: #53677a; padding: 5px 12px; border-radius: 999px; cursor: pointer; }
.ag-seg button[aria-pressed="true"] { background: var(--brand-soft); color: var(--brand-text); }
.ag-seg button:disabled { opacity: 0.55; cursor: not-allowed; }
.ag-seg button:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 1px; }
.ag-focus { display: inline-flex; gap: 6px; align-items: center; padding: 4px 10px; border-radius: 99px; background: var(--brand-softer); border: 1px solid var(--brand-line); color: var(--brand-text); font-size: 11.5px; font-weight: 600; }
.ag-focus button { border: 0; background: none; font: inherit; font-size: 14px; line-height: 1; cursor: pointer; color: inherit; padding: 0 2px; }
.ag-wait { margin: 0; font-size: 11px; }
/* F05 (board 01b): conversas anteriores do rascunho */
.ag-conv { display: grid; gap: 10px; }
.ag-cap { font-size: 12px; font-weight: 700; color: #43566a; }
.ag-convlist { display: grid; gap: 8px; }
.ag-convrow { display: flex; gap: 10px; align-items: center; justify-content: space-between; padding: 10px 12px; border: 1px solid var(--line); border-radius: 10px; background: #fff; }
.ag-convrow .m { display: grid; gap: 2px; min-width: 0; }
.ag-convrow .m b { font-size: 12.5px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ag-convrow .m small { font-size: 11px; color: #5f6f80; }
/* F07 (boards 17a a 17c e 18): preferências da pessoa e aplicação automática */
.ag-prefs { position: absolute; right: 16px; top: 62px; width: 340px; max-width: calc(100% - 32px); padding: 14px; display: grid; gap: 10px; background: #fff; border: 1px solid var(--line-strong); border-radius: 12px; box-shadow: 0 10px 30px rgba(25, 46, 68, 0.18); z-index: 5; }
.ag-prefshead { display: flex; gap: 8px; align-items: center; justify-content: space-between; }
.ag-prefshead b { font-size: 13px; }
.ag-radio { display: flex; gap: 10px; align-items: flex-start; padding: 10px 12px; border: 1px solid var(--line); border-radius: 10px; cursor: pointer; }
.ag-radio:has(input:checked) { border-color: var(--brand-line); background: var(--brand-softer); }
.ag-radio input { margin-top: 3px; }
.ag-radio b { font-size: 12.5px; }
.ag-radio p { margin: 2px 0 0; font-size: 12px; color: #53677a; line-height: 1.45; }
.ag-minibtns { display: flex; gap: 8px; align-items: center; margin-top: 8px; }
</style>
