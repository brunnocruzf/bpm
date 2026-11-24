<script setup lang="ts">
/**
 * Gaveta do Agente de BPMN (F2, boards 08 e 10 a 20). Só reflete o estado que a API devolve: o servidor decide
 * disponibilidade, limite e se uma proposta ainda pode ser aplicada. Nada é aplicado sem a pessoa marcar os itens.
 */
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import type { AiConversation, HistoryResult } from '@/api/types'
import { PROVIDER_LABEL, PROVIDER_SHORT } from '@/composables/aiAgent'
import { fmtTime } from '@/composables/format'
import type { AgentChat } from '@/composables/useAgentChat'
import AgentProposal from './AgentProposal.vue'
import { textBlocks } from './agentText'

const props = defineProps<{
  chat: AgentChat
  flowName: string
  versionNumber: number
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
const blocked = computed(() => limit.value || props.chat.busy.value || !!props.chat.preparing.value)
const empty = computed(() => !props.chat.visible.value.length && !props.chat.loadingThread.value)
const over = computed(() => prompt.value.length > max.value)
const canSend = computed(() => !!prompt.value.trim() && !over.value && !blocked.value)
const adjustLabel = computed(() => {
  const id = props.chat.adjusting.value
  const c = id ? props.chat.thread.value.find((x) => x.id === id) : null
  return c ? `Ajustando a proposta das ${fmtTime(c.createdAt)}` : ''
})

function focusField() { void nextTick(() => field.value?.focus()) }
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
  if (await props.chat.ask(text)) prompt.value = ''
}
async function accept() {
  await props.chat.accept()
  focusField()
}
function useExample(text: string) { prompt.value = text; focusField() }
async function retry(c: AiConversation) { if (c.prompt) await props.chat.ask(c.prompt) }
async function regenerate(c: AiConversation) { if (c.prompt) await props.chat.ask(c.prompt, { regenerateConversationId: c.id }) }
async function correction(c: AiConversation) { await props.chat.ask('Proponha a correção.', { adjustmentToConversationId: c.id }) }
function rewrite(c: AiConversation) { prompt.value = c.prompt ?? ''; focusField() }
function adjust(c: AiConversation) { props.chat.adjusting.value = c.id; focusField() }
async function apply(c: AiConversation) {
  const result = await props.chat.apply(c.id)
  if (result) emit('applied', result)
}
async function undo(c: AiConversation) {
  const result = await props.chat.undo(c.id)
  if (result) emit('undone', result)
}
function onKey(e: KeyboardEvent) { if (e.key === 'Escape' && !(e.target as HTMLElement)?.closest('.p-dialog')) { e.stopPropagation(); emit('close') } }
const problems = (c: AiConversation) => c.applied?.validation.problems ?? []
/** só mudanças contam; a observação é nota e não entra em "N mudanças" nem no "Aplicar selecionadas" */
const itemsOf = (c: AiConversation) => c.proposal?.items.filter((i) => i.type !== 'text').length ?? 0
const appliedOf = (c: AiConversation) => (c.applied?.itemIds ?? []).filter((id) => c.proposal?.items.some((i) => i.id === id && i.type !== 'text')).length
const staleWhen = (c: AiConversation) => (c.staleBy?.changedAt ? ` às ${fmtTime(c.staleBy.changedAt)}` : '')
defineExpose({ focusField })
</script>

<template>
  <aside ref="root" class="ag-drawer" role="region" aria-label="Agente de BPMN" @keydown="onKey">
    <header class="ag-dhead">
      <div class="ic" aria-hidden="true"><i class="pi pi-sparkles" /></div>
      <div><h2>Agente de BPMN</h2><small>{{ flowName }} · rascunho v{{ versionNumber }}</small></div>
      <div class="x">
        <button v-if="!chat.consentRequired.value && !empty" class="tm-btn small" type="button" @click="chat.newConversation(); focusField()"><i class="pi pi-plus" aria-hidden="true" /> Nova conversa</button>
        <button class="tm-btn small icon" type="button" aria-label="Fechar o agente" @click="emit('close')"><i class="pi pi-times" aria-hidden="true" /></button>
      </div>
    </header>

    <!-- primeiro uso: uma vez por pessoa -->
    <div v-if="chat.consentRequired.value" class="ag-dbody">
      <div class="ag-first">
        <h3>Antes de usar o agente</h3>
        <p>O agente de BPMN monta etapas, rotas e campos a partir do que você escrever. Ele só propõe: você revisa, escolhe o que aplicar e pode desfazer pelo histórico do rascunho.</p>
        <div class="ag-two">
          <div class="y"><b>O que ele recebe</b>O texto do seu pedido e a definição deste rascunho: etapas, rotas, nomes de grupos e campos dos formulários.</div>
          <div class="n"><b>O que ele nunca recebe</b>Solicitações, respostas de formulário, anexos, dados de pessoas, e-mails ou senhas.</div>
        </div>
        <p>Os pedidos vão para <b>{{ providerName }}</b>, o provedor escolhido pela sua organização em Configurações. Não escreva dados pessoais nos pedidos.</p>
        <button data-first class="tm-btn primary" type="button" @click="accept"><i class="pi pi-check" aria-hidden="true" /> Entendi, continuar</button>
        <small class="tm-muted">Este aviso aparece uma vez por pessoa.</small>
      </div>
    </div>

    <template v-else>
      <div ref="bodyEl" class="ag-dbody" aria-live="polite" aria-relevant="additions text">
        <div v-if="chat.loadingThread.value" class="tm-muted" role="status"><i class="pi pi-spin pi-spinner" aria-hidden="true" /> Carregando as conversas…</div>

        <div v-else-if="empty" class="ag-empty">
          <h3>O que você quer mudar neste fluxo?</h3>
          <p>Descreva em português, do jeito que você explicaria a um colega. O agente propõe as mudanças e você escolhe o que aplicar.</p>
          <div class="ag-ex">
            <strong class="ag-exh">Exemplos:</strong>
            <button v-for="ex in EXAMPLES" :key="ex" class="ag-chip" type="button" :disabled="limit" @click="useExample(ex)">{{ ex }}</button>
          </div>
          <p class="tm-muted">O agente trabalha só neste rascunho (v{{ versionNumber }}). Ele nunca publica.</p>
        </div>

        <template v-for="c in chat.visible.value" :key="c.id">
          <div v-if="c.prompt" class="ag-msg me"><span class="who">Você · {{ fmtTime(c.createdAt) }}</span><p>{{ c.prompt }}</p></div>

          <!-- Preparando -->
          <div v-if="c.status === 'preparing'" class="ag-msg bot" role="status">
            <span class="who">Agente</span>
            <p><b>Preparando a proposta</b><span class="ag-dots" aria-hidden="true"><i /><i /><i /></span></p>
            <p class="tm-muted">Pode levar até 1 minuto. Se o rascunho mudar enquanto isso, a proposta chega marcada como desatualizada.</p>
            <p v-if="chat.pollError.value" class="ag-neterr">Perdi o contato com o servidor. <button class="ag-link" type="button" @click="chat.resumePolling()">Tentar de novo</button></p>
            <button class="tm-btn small" type="button" @click="chat.cancel(c.id)">Cancelar</button>
          </div>

          <!-- Só texto -->
          <div v-else-if="c.status === 'text_only'" class="ag-msg bot">
            <span class="who">Agente</span>
            <template v-for="(b, i) in textBlocks(c.responseText)" :key="i"><p v-if="b.kind === 'p'">{{ b.text }}</p><ul v-else><li v-for="li in b.items" :key="li">{{ li }}</li></ul></template>
            <div class="ag-banner info"><i class="pi pi-info-circle" aria-hidden="true" /><div>Resposta só em texto. Nada para aplicar.</div></div>
            <div class="ag-pbtns"><button class="tm-btn small" type="button" :disabled="limit || chat.busy.value" @click="correction(c)"><i class="pi pi-wrench" aria-hidden="true" /> Propor a correção</button></div>
          </div>

          <!-- Proposta e proposta desatualizada -->
          <div v-else-if="c.status === 'proposal' || c.status === 'stale'" class="ag-msg bot">
            <span class="who">Agente</span>
            <div v-if="c.status === 'stale'" class="ag-banner warn" role="alert">
              <i class="pi pi-exclamation-triangle" aria-hidden="true" />
              <div><b>O rascunho mudou desde esta proposta.</b> <template v-if="c.staleBy?.name">{{ c.staleBy.name }} alterou o rascunho{{ staleWhen(c) }}.</template> Para não desfazer o trabalho dessa pessoa, aplicar fica bloqueado.</div>
            </div>
            <p v-else>Montei uma proposta com <b>{{ itemsOf(c) }} {{ itemsOf(c) === 1 ? 'mudança' : 'mudanças' }}</b>. Nada foi aplicado ainda. Marque o que quer aplicar e veja cada item no diagrama e no formulário.</p>
            <AgentProposal
              :conversation="c" :selected="chat.selection[c.id] ?? []" :locked="c.status === 'stale' || chat.busy.value"
              :focus-id="chat.preview.value?.conversationId === c.id ? chat.preview.value.itemId : null"
              @toggle="(id, on) => chat.toggle(c.id, id, on)" @show="(id) => chat.showItem(c.id, c.proposal!.items.find((i) => i.id === id)!)"
            >
              <div class="ag-pbtns">
                <template v-if="c.status === 'stale'">
                  <button class="tm-btn small primary" type="button" :disabled="chat.busy.value || limit" @click="regenerate(c)"><i class="pi pi-refresh" aria-hidden="true" /> Gerar de novo</button>
                  <button class="tm-btn small" type="button" @click="chat.discard(c.id)">Descartar</button>
                  <button class="tm-btn small" type="button" disabled aria-disabled="true">Aplicar selecionadas</button>
                </template>
                <template v-else>
                  <button class="tm-btn small primary" type="button" :disabled="!chat.selectedCount(c.id) || chat.busy.value" @click="apply(c)"><i :class="chat.busy.value ? 'pi pi-spin pi-spinner' : 'pi pi-check'" aria-hidden="true" /> Aplicar selecionadas ({{ chat.selectedCount(c.id) }})</button>
                  <button class="tm-btn small" type="button" @click="chat.discard(c.id)">Descartar</button>
                  <button class="tm-btn small" type="button" :disabled="limit" @click="adjust(c)">Pedir ajuste</button>
                </template>
              </div>
            </AgentProposal>
          </div>

          <!-- Fora do suportado -->
          <div v-else-if="c.status === 'unsupported'" class="ag-msg bot">
            <span class="who">Agente</span>
            <template v-for="(b, i) in textBlocks(c.responseText)" :key="i"><p v-if="b.kind === 'p'">{{ b.text }}</p><ul v-else><li v-for="li in b.items" :key="li">{{ li }}</li></ul></template>
          </div>

          <!-- Proposta inválida -->
          <div v-else-if="c.status === 'invalid'" class="ag-msg bot">
            <span class="who">Agente</span>
            <div class="ag-banner err" role="alert">
              <i class="pi pi-times-circle" aria-hidden="true" />
              <div><b>O agente sugeriu algo que o BPM não aceita.</b> Nada foi aplicado e o rascunho continua como estava.
                <div v-if="c.responseText" class="ag-detail"><b>O que foi recusado:</b> {{ c.responseText }}</div>
              </div>
            </div>
            <div class="ag-pbtns">
              <button class="tm-btn small primary" type="button" :disabled="limit || chat.busy.value || !c.prompt" @click="retry(c)">Tentar de novo</button>
              <button class="tm-btn small" type="button" :disabled="!c.prompt" @click="rewrite(c)">Reescrever o pedido</button>
            </div>
          </div>

          <!-- Provedor indisponível -->
          <div v-else-if="c.status === 'provider_unavailable'" class="ag-msg bot">
            <span class="who">Agente</span>
            <div class="ag-banner err" role="alert">
              <i class="pi pi-times-circle" aria-hidden="true" />
              <div><b>Não consegui falar com o provedor.</b> O serviço {{ providerShort }} não respondeu<template v-if="c.errorCode"> (<code>{{ c.errorCode }}</code>)</template>. Seu pedido foi mantido e esta tentativa não conta no limite do dia.</div>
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
            <div v-if="chat.undone[c.id]" class="ag-banner info" role="status"><i class="pi pi-undo" aria-hidden="true" /><div><b>Desfeito.</b> O rascunho voltou ao estado de antes das {{ appliedOf(c) }} {{ appliedOf(c) === 1 ? 'mudança' : 'mudanças' }}.</div></div>
            <div v-else class="ag-banner ok" role="status">
              <i class="pi pi-check-circle" aria-hidden="true" />
              <div><b>Aplicado: {{ appliedOf(c) }} de {{ itemsOf(c) }} {{ itemsOf(c) === 1 ? 'mudança' : 'mudanças' }}.</b> Ficou registrado no histórico como um único evento do agente. Um único Desfazer reverte tudo.</div>
            </div>
            <AgentProposal :conversation="c" :selected="[]" applied locked :undone="!!chat.undone[c.id]">
              <div v-if="!chat.undone[c.id]" class="ag-pbtns">
                <button class="tm-btn small" type="button" :disabled="chat.busy.value" @click="undo(c)"><i class="pi pi-undo" aria-hidden="true" /> Desfazer o que o agente aplicou</button>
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
          </div>

          <div v-else-if="c.status === 'discarded'" class="ag-msg bot"><span class="who">Agente</span><p class="tm-muted">Proposta descartada. Nada foi aplicado.</p></div>
          <div v-else-if="c.status === 'cancelled'" class="ag-msg bot"><span class="who">Agente</span><p class="tm-muted">Pedido cancelado. Esta tentativa não conta no limite do dia.</p></div>
        </template>

        <div v-if="limit" class="ag-msg bot" role="status">
          <span class="who">Agente</span>
          <div class="ag-banner warn">
            <i class="pi pi-clock" aria-hidden="true" />
            <div>
              <b>Você usou os {{ av?.dailyLimit }} pedidos de hoje.</b> Volte amanhã, a partir da meia-noite.
              <template v-if="canAdmin"> Se precisar de mais, aumente o limite em Configurações → Agente de BPMN (IA).</template><template v-else> Se precisar de mais, peça a quem administra para aumentar o limite em Configurações → Agente de BPMN (IA).</template>
              <p>As conversas de hoje continuam aqui para consulta, e as propostas já geradas ainda podem ser aplicadas.</p>
            </div>
          </div>
        </div>
      </div>

      <footer class="ag-dfoot">
        <div v-if="chat.error.value" class="ag-banner err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><div>{{ chat.error.value }} <button class="ag-link" type="button" @click="chat.clearError()">Fechar</button></div></div>
        <div v-if="adjustLabel" class="ag-adj"><i class="pi pi-pencil" aria-hidden="true" /> {{ adjustLabel }} <button class="ag-link" type="button" @click="chat.adjusting.value = null">Cancelar ajuste</button></div>
        <label class="tm-sr-only" for="ag-prompt">Pedido ao agente</label>
        <textarea
          id="ag-prompt" ref="field" v-model="prompt" class="ag-ta" rows="3" :disabled="limit" :aria-invalid="over" aria-describedby="ag-count ag-warn"
          :placeholder="limit ? 'Limite de pedidos de hoje atingido' : chat.adjusting.value ? 'Descreva o ajuste…' : 'Escreva o que quer mudar neste fluxo…'" @keydown.ctrl.enter.prevent="send" @keydown.meta.enter.prevent="send"
        />
        <div class="ag-frow">
          <span id="ag-count" :class="{ over }">{{ prompt.length.toLocaleString('pt-BR') }} / {{ max.toLocaleString('pt-BR') }}</span>
          <span v-if="av" class="sp">Pedidos de hoje: {{ av.usedToday }} de {{ av.dailyLimit }}</span><span v-else class="sp" />
          <button class="tm-btn small primary" type="button" :disabled="!canSend" @click="send"><i :class="chat.busy.value ? 'pi pi-spin pi-spinner' : 'pi pi-send'" aria-hidden="true" /> Enviar</button>
        </div>
        <p id="ag-warn" class="ag-warn"><i class="pi pi-info-circle" aria-hidden="true" /><span>Não escreva dados pessoais. O pedido e a definição deste rascunho vão para {{ sentTo }}.</span></p>
      </footer>
    </template>
  </aside>
</template>

<style scoped>
.ag-drawer { position: fixed; top: 64px; right: 0; bottom: 0; z-index: 40; display: flex; flex-direction: column; width: 440px; max-width: 100vw; background: #fff; border-left: 1px solid var(--line); box-shadow: -10px 0 30px rgba(25, 46, 68, 0.12); font-size: 13px; color: #1d2b3a; }
@media (max-width: 960px) { .ag-drawer { width: 100vw; border-left: 0; } }
.ag-dhead { display: flex; align-items: flex-start; gap: 10px; padding: 14px 16px; border-bottom: 1px solid var(--line); }
.ag-dhead .ic { width: 30px; height: 30px; border-radius: 8px; display: grid; place-items: center; background: var(--brand-soft); color: var(--brand-text); flex: none; }
.ag-dhead h2 { margin: 0; font-size: 14px; line-height: 1.3; }
.ag-dhead small { display: block; font-size: 11px; color: #53677a; margin-top: 2px; }
.ag-dhead .x { margin-left: auto; display: flex; gap: 6px; align-items: center; }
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
.ag-pbtns { display: flex; gap: 8px; flex-wrap: wrap; padding: 10px 12px; background: #fafcfd; border-top: 1px solid var(--line); }
.ag-msg > .ag-pbtns { padding: 0; background: none; border-top: 0; }
</style>
