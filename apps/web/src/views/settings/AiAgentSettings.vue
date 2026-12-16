<script setup lang="ts">
/**
 * Agente de BPMN (IA), F1 (ADR-0030): ligar, provedor, chave de escrita, teste de conexão, limites e uso do dia.
 * F07 (B13, B17): modo de aplicação da organização, preços de cache e a medição ampliada.
 */
import { computed, nextTick, onMounted, ref } from 'vue'
import { ApiError, errorMessage } from '@/api/http'
import type { AiAgentConfig, AiAgentUsage, AiApplyMode, AiProvider } from '@/api/types'
import { agentApi, MODEL_SUGGESTIONS, PROVIDER_LABEL, PROVIDER_SHORT, STATE_PILL, TEST_FAILURE, seconds, settingsState } from '@/composables/aiAgent'
import { fmtTime } from '@/composables/format'
import { CURRENCY_LABEL, fmtPrice, parsePrice } from '@/composables/aiMetrics'
import AgentMetricsPanel from '@/components/agent/AgentMetricsPanel.vue'
import AgentFallbackPanel from '@/components/agent/AgentFallbackPanel.vue'
import { useNotify } from '@/composables/notify'

const emit = defineEmits<{ changed: [] }>()
const notify = useNotify()
/** o provedor simulado (MOCK) é de desenvolvimento e teste: só aparece se já estiver salvo ou com ?provider=mock no endereço */
const showMock = new URLSearchParams(window.location.search).get('provider') === 'mock'
const testError = ref('')
const config = ref<AiAgentConfig | null>(null)
const usage = ref<AiAgentUsage | null>(null)
const loading = ref(true)
const loadError = ref('')
const saving = ref(false)
const savingLimits = ref(false)
const testing = ref(false)
const toggling = ref(false)
const errors = ref<Record<string, string[]>>({})

// A chave só entra aqui enquanto a pessoa digita: é apagada logo depois de enviada e nunca vem da API.
const provider = ref<AiProvider>('anthropic')
const model = ref('')
const baseUrl = ref('')
const replaceKey = ref(false)
const apiKey = ref('')
const perDay = ref(30)
const maxChars = ref(2000)
const keepDays = ref(30)
/** preço por milhão de tokens, digitado em pt-BR ("15,00"); vazio = não informado */
const priceIn = ref('')
const priceOut = ref('')
/** B13: preços de cache, opcionais; sem eles o custo estimado não conta os tokens de cache */
const priceCacheRead = ref('')
const priceCacheWrite = ref('')
const currency = ref<'BRL' | 'USD'>('BRL')
/** muda a cada salvamento: a medição recalcula o custo com o preço novo */
const metricsKey = ref(0)
/** B17: modo de aplicação da organização; "Confirmar sempre" é o padrão */
const applyMode = ref<AiApplyMode>('confirm')
const savingMode = ref(false)

const state = computed(() => settingsState(config.value, testing.value))
const pill = computed(() => STATE_PILL[state.value])
const demo = computed(() => !!config.value?.demo)
const locked = computed(() => demo.value)
const hasSecret = computed(() => !!config.value?.secret.configured)
const askKey = computed(() => provider.value !== 'mock' && (!hasSecret.value || replaceKey.value))
const test = computed(() => config.value?.lastConnectionTest ?? null)
const testStale = computed(() => !!test.value && test.value.current === false)
const dirty = computed(() => {
  const c = config.value
  if (!c) return false
  return provider.value !== c.provider || model.value.trim() !== c.model || (provider.value === 'openai_compatible' && baseUrl.value.trim() !== (c.baseUrl ?? '')) || !!apiKey.value
})
const parsedIn = computed(() => parsePrice(priceIn.value))
const parsedOut = computed(() => parsePrice(priceOut.value))
const parsedCacheRead = computed(() => parsePrice(priceCacheRead.value))
const parsedCacheWrite = computed(() => parsePrice(priceCacheWrite.value))
const priceInvalid = computed(() => [parsedIn.value, parsedOut.value, parsedCacheRead.value, parsedCacheWrite.value].some((p) => Number.isNaN(p)))
const limitsDirty = computed(() => {
  const c = config.value
  if (!c) return false
  const priceChanged = !priceInvalid.value && (
    parsedIn.value !== (c.inputPricePerMillion ?? null) || parsedOut.value !== (c.outputPricePerMillion ?? null)
    || parsedCacheRead.value !== (c.cacheReadPricePerMillion ?? null) || parsedCacheWrite.value !== (c.cacheWritePricePerMillion ?? null)
    || currency.value !== (c.currency ?? 'BRL'))
  return perDay.value !== c.requestsPerUserPerDay || maxChars.value !== c.maxPromptCharacters || keepDays.value !== c.retentionDays || priceChanged
})
const modeDirty = computed(() => !!config.value && applyMode.value !== (config.value.applyMode ?? 'confirm'))
const suggestions = computed(() => MODEL_SUGGESTIONS[provider.value])
const canTest = computed(() => !!config.value && !locked.value && !dirty.value && !testing.value && (hasSecret.value || provider.value === 'mock') && (provider.value !== 'openai_compatible' || !!config.value.baseUrl))
const testTip = computed(() => (dirty.value ? 'Salve a configuração para testar' : !hasSecret.value && provider.value !== 'mock' ? 'Cadastre a chave para testar' : undefined))
const failure = computed(() => (test.value && !test.value.ok && test.value.code ? TEST_FAILURE[test.value.code] : null))
const usedPct = computed(() => (usage.value && config.value ? Math.min(100, Math.round((usage.value.maxPerPerson / Math.max(1, config.value.requestsPerUserPerDay)) * 100)) : 0))
const err = (field: string) => errors.value[field]?.[0]
/** "17/11/2026": a data do uso vem sem hora e não pode virar o dia anterior por fuso */
const dayText = (iso: string) => iso.slice(0, 10).split('-').reverse().join('/')
const whenText = (iso: string | null) => (iso ? new Date(iso).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' }) : '')

function fill(c: AiAgentConfig) {
  config.value = c
  provider.value = c.provider
  model.value = c.model
  baseUrl.value = c.baseUrl ?? ''
  perDay.value = c.requestsPerUserPerDay
  maxChars.value = c.maxPromptCharacters
  keepDays.value = c.retentionDays
  priceIn.value = fmtPrice(c.inputPricePerMillion)
  priceOut.value = fmtPrice(c.outputPricePerMillion)
  priceCacheRead.value = fmtPrice(c.cacheReadPricePerMillion)
  priceCacheWrite.value = fmtPrice(c.cacheWritePricePerMillion)
  currency.value = c.currency ?? 'BRL'
  applyMode.value = c.applyMode ?? 'confirm'
  apiKey.value = ''
  replaceKey.value = false
}
async function loadUsage() {
  if (!config.value?.enabled) { usage.value = null; return }
  try { usage.value = await agentApi.usage() } catch { usage.value = null }
}
async function load() {
  loading.value = true
  loadError.value = ''
  try {
    fill(await agentApi.config())
    await loadUsage()
  } catch (e) {
    loadError.value = errorMessage(e)
  } finally { loading.value = false }
}
onMounted(load)

/** Valores salvos (não os do formulário) mais o que muda nesta ação. */
const saved = (extra: Record<string, unknown> = {}) => {
  const c = config.value!
  return {
    enabled: c.enabled, provider: c.provider, baseUrl: c.baseUrl, model: c.model, requestsPerUserPerDay: c.requestsPerUserPerDay, maxPromptCharacters: c.maxPromptCharacters, retentionDays: c.retentionDays,
    inputPricePerMillion: c.inputPricePerMillion ?? null, outputPricePerMillion: c.outputPricePerMillion ?? null,
    cacheReadPricePerMillion: c.cacheReadPricePerMillion ?? null, cacheWritePricePerMillion: c.cacheWritePricePerMillion ?? null, currency: c.currency ?? 'BRL',
    applyMode: c.applyMode ?? 'confirm', ...extra,
  }
}
async function put(body: Record<string, unknown>, message: string): Promise<boolean> {
  errors.value = {}
  try {
    fill(await agentApi.saveConfig(body as never))
    await loadUsage()
    notify.success(message)
    emit('changed')
    return true
  } catch (e) {
    if (e instanceof ApiError && e.status === 422) errors.value = e.errors
    notify.error(e)
    return false
  }
}
async function saveConfig() {
  if (!config.value || saving.value) return
  saving.value = true
  const key = apiKey.value
  apiKey.value = ''
  try {
    await put({
      enabled: config.value.enabled, provider: provider.value, model: model.value.trim(),
      baseUrl: provider.value === 'openai_compatible' ? baseUrl.value.trim() || null : null,
      requestsPerUserPerDay: config.value.requestsPerUserPerDay, maxPromptCharacters: config.value.maxPromptCharacters, retentionDays: config.value.retentionDays,
      inputPricePerMillion: config.value.inputPricePerMillion ?? null, outputPricePerMillion: config.value.outputPricePerMillion ?? null,
      cacheReadPricePerMillion: config.value.cacheReadPricePerMillion ?? null, cacheWritePricePerMillion: config.value.cacheWritePricePerMillion ?? null, currency: config.value.currency ?? 'BRL',
      applyMode: config.value.applyMode ?? 'confirm',
      ...(key ? { apiKey: key } : {}),
    }, 'Configuração do agente salva.')
  } finally { saving.value = false }
}
async function saveLimits() {
  if (!config.value || savingLimits.value || priceInvalid.value) return
  savingLimits.value = true
  try {
    const ok = await put(saved({
      requestsPerUserPerDay: perDay.value, maxPromptCharacters: maxChars.value, retentionDays: keepDays.value, inputPricePerMillion: parsedIn.value, outputPricePerMillion: parsedOut.value,
      cacheReadPricePerMillion: parsedCacheRead.value, cacheWritePricePerMillion: parsedCacheWrite.value, currency: currency.value,
    }), 'Limites e preços do agente salvos.')
    if (ok) metricsKey.value++
  } finally { savingLimits.value = false }
}
/**
 * B17: grava só o modo (o resto do PUT são os valores salvos). Não passa por fill(): o que estiver sendo digitado
 * nas outras seções continua no formulário. O modo fica fora da impressão digital do teste, então a conexão continua testada.
 */
async function saveMode() {
  if (!config.value || savingMode.value || !modeDirty.value) return
  savingMode.value = true
  errors.value = {}
  try {
    const next = await agentApi.saveConfig(saved({ applyMode: applyMode.value }) as never)
    config.value = next
    applyMode.value = next.applyMode ?? 'confirm'
    notify.success('Modo de aplicação salvo.')
    emit('changed')
  } catch (e) {
    if (e instanceof ApiError && e.status === 422) errors.value = e.errors
    notify.error(e)
  } finally { savingMode.value = false }
}
/** a reserva (B03) grava só o que muda nela; o resto do PUT são os valores salvos do principal */
const saveFallback = (fallback: Record<string, unknown>, message: string) => put(saved({ fallback }), message)
async function reloadConfig() {
  fill(await agentApi.config())
  emit('changed')
}
/** "Informar preço" na medição leva ao campo de preço de entrada; "Informar preço de cache", ao de leitura de cache */
async function goPrice(id = 'ag-pin') {
  await nextTick()
  const el = document.getElementById(id) as HTMLInputElement | null
  el?.scrollIntoView?.({ block: 'center' })
  el?.focus()
}
async function toggle(event: Event) {
  const input = event.target as HTMLInputElement
  const next = input.checked
  if (!config.value || toggling.value) { input.checked = !next; return }
  toggling.value = true
  const ok = await put(saved({ enabled: next }), next ? 'Agente ligado.' : 'Agente desligado.')
  if (!ok) input.checked = !next
  toggling.value = false
}
async function runTest() {
  if (!canTest.value) return
  testing.value = true
  testError.value = ''
  try {
    await agentApi.test()
    fill(await agentApi.config())
    emit('changed')
  } catch (e) {
    // 409 (provedor real ainda não aprovado, demonstração…): o texto do servidor fica no bloco, não só no aviso que some
    testError.value = errorMessage(e)
  } finally { testing.value = false }
}
const canToggle = computed(() => !locked.value && !toggling.value && !dirty.value && (state.value === 'on' || state.value === 'ready'))
</script>

<template>
  <div class="tm-heading" style="margin-top:0">
    <div>
      <h1>Agente de BPMN (IA)</h1>
      <p class="tm-subtitle">Ajuda quem desenha fluxos a montar etapas, rotas e formulários a partir de um pedido em texto. O agente só propõe: nada entra no rascunho sem a revisão de uma pessoa, e tudo pode ser desfeito pelo histórico.</p>
    </div>
  </div>

  <div v-if="loading" class="tm-note" role="status"><i class="pi pi-spin pi-spinner" aria-hidden="true" /><span>Carregando a configuração do agente…</span></div>
  <div v-else-if="loadError || !config" class="tm-note err" role="alert">
    <i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>{{ loadError || 'Não foi possível carregar a configuração.' }}</span>
    <span class="tm-actions"><button class="tm-btn small" type="button" @click="load">Tentar de novo</button></span>
  </div>

  <div v-else class="ag-stack">
    <section class="tm-panel">
      <div class="tm-panel-body">
        <div class="ag-row">
          <div>
            <b>Agente de BPMN <span class="tm-pill" :class="pill.tone"><i v-if="demo" class="pi pi-lock" aria-hidden="true" /> {{ pill.label }}</span></b>
            <p v-if="demo">Nesta instância o agente fica ligado com o provedor de teste, que responde sem rede e sem chave.</p>
            <p v-else-if="state === 'on'">O botão Agente aparece no editor para designers e administradores. Desligar é imediato e não apaga as conversas.</p>
            <p v-else-if="state === 'ready'">A conexão foi testada com sucesso. Ligue para liberar o botão Agente a designers e administradores.</p>
            <p v-else>Desligado por padrão. Para ligar, salve o provedor e a chave e faça um teste de conexão com sucesso.</p>
          </div>
          <label class="sw" :class="{ off: !canToggle }">
            <input type="checkbox" role="switch" aria-label="Agente ligado" :checked="config.enabled" :disabled="!canToggle" @change="toggle" /><i />
          </label>
        </div>
      </div>
    </section>

    <div v-if="demo" class="ag-lock">
      <i class="pi pi-lock" aria-hidden="true" />
      <div><b>Na instância de demonstração o agente usa só o provedor de teste.</b><br />Nela o visitante entra como administrador, e uma chave de API real ficaria exposta a qualquer visitante. Por isso a configuração é fixa e as respostas são simuladas: para ver cada tipo de proposta, escreva um marcador como <code>#mock:new_flow</code> no pedido (a lista está na documentação do agente).</div>
    </div>

    <section class="tm-panel" aria-labelledby="ag-mode-title" :class="{ 'ag-dim': locked }" :aria-hidden="locked ? 'true' : undefined" :inert="locked || undefined">
      <div class="tm-panel-head"><div><div id="ag-mode-title" class="tm-panel-title">Aplicação das propostas</div><div class="tm-panel-caption">Escolha se o agente espera a revisão de uma pessoa ou aplica sozinho o que for só texto.</div></div></div>
      <div class="tm-panel-body ag-mode">
        <fieldset class="ag-mode-set" :aria-invalid="!!err('applyMode') || undefined" :aria-describedby="err('applyMode') ? 'ag-mode-err' : undefined">
          <legend class="tm-sr-only">Modo de aplicação das propostas</legend>
          <div class="ag-opt" :class="{ on: applyMode === 'confirm' }">
            <label class="ag-opt-main">
              <input v-model="applyMode" type="radio" name="ag-apply-mode" value="confirm" aria-describedby="ag-mode-confirm-help" />
              <span><b>Confirmar sempre</b><span id="ag-mode-confirm-help" class="ag-opt-help">Toda proposta espera a revisão de uma pessoa antes de entrar no rascunho. É o padrão e o modo mais seguro.</span></span>
            </label>
          </div>
          <div class="ag-opt" :class="{ on: applyMode === 'auto_low_risk' }">
            <label class="ag-opt-main">
              <input v-model="applyMode" type="radio" name="ag-apply-mode" value="auto_low_risk" aria-describedby="ag-mode-auto-help" />
              <span><b>Aplicar sozinho o que for só texto</b><span id="ag-mode-auto-help" class="ag-opt-help">Quando a proposta muda apenas texto, o agente aplica sem pedir confirmação. Qualquer outra mudança continua esperando a revisão.</span></span>
            </label>
            <div class="ag-cols ag-risk">
              <div class="ag-risk-card">
                <h3>Conta como só texto</h3>
                <ul>
                  <li>Rótulo de um campo</li>
                  <li>Texto de ajuda e texto de exemplo (placeholder)</li>
                  <li>Nome e descrição de uma etapa</li>
                  <li>Nota do agente</li>
                </ul>
              </div>
              <div class="ag-risk-card">
                <h3>Nunca é aplicado sozinho</h3>
                <ul>
                  <li>Campo obrigatório, opções, fórmulas e validações</li>
                  <li>Criar, remover ou mover etapas e rotas</li>
                  <li>Quem executa, prazos, e-mail, visibilidade e regras de decisão</li>
                  <li>Qualquer proposta com pendência ou conflito</li>
                </ul>
              </div>
            </div>
          </div>
        </fieldset>
        <div v-if="err('applyMode')" id="ag-mode-err" class="tm-hint err" role="alert">{{ err('applyMode') }}</div>
        <div class="tm-note info">
          <i class="pi pi-info-circle" aria-hidden="true" />
          <div><b>O Desfazer continua funcionando.</b> Toda aplicação automática entra no histórico do rascunho como “Agente aplicou automaticamente” e pode ser desfeita. Cada pessoa pode recusar a aplicação automática na gaveta do agente.</div>
        </div>
        <div class="ag-actions">
          <button class="tm-btn primary" type="button" :disabled="savingMode || !modeDirty" @click="saveMode"><i :class="savingMode ? 'pi pi-spin pi-spinner' : 'pi pi-save'" aria-hidden="true" /> Salvar modo</button>
          <span class="ag-muted">Salvar não exige novo teste de conexão.</span>
        </div>
      </div>
    </section>

    <section v-if="usage && config.enabled" class="tm-panel" aria-label="Uso de hoje">
      <div class="tm-panel-head"><div><div class="tm-panel-title">Uso de hoje</div><div class="tm-panel-caption">{{ dayText(usage.date) }} · zera à meia-noite</div></div></div>
      <div class="tm-panel-body">
        <div class="ag-metrics">
          <div class="ag-metric"><b>{{ usage.requests }}</b><span>pedidos ao agente</span></div>
          <div class="ag-metric"><b>{{ usage.people }}</b><span>{{ usage.people === 1 ? 'pessoa usou' : 'pessoas usaram' }}</span></div>
          <div class="ag-metric"><b>{{ usage.maxPerPerson }} de {{ config.requestsPerUserPerDay }}</b><span>maior uso por pessoa<div class="ag-bar" aria-hidden="true"><i :style="{ width: `${usedPct}%` }" /></div></span></div>
        </div>
      </div>
    </section>

    <AgentMetricsPanel
      :refresh-key="metricsKey" :apply-mode="config.applyMode ?? 'confirm'"
      :cache-read-price="config.cacheReadPricePerMillion ?? null" :cache-write-price="config.cacheWritePricePerMillion ?? null"
      @price="goPrice()" @cache-price="goPrice('ag-pcr')"
    />

    <div :class="{ 'ag-dim': locked }" :aria-hidden="locked ? 'true' : undefined" :inert="locked || undefined">
      <section class="tm-panel">
        <div class="tm-panel-head"><div><div class="tm-panel-title">Provedor e modelo</div><div class="tm-panel-caption">Quem recebe os pedidos do agente e qual modelo responde.</div></div></div>
        <div class="tm-panel-body">
          <div class="ag-cols">
            <div class="tm-field">
              <label for="ag-prov">Provedor</label>
              <select id="ag-prov" v-model="provider">
                <option value="anthropic">{{ PROVIDER_LABEL.anthropic }}</option>
                <option value="openai_compatible">{{ PROVIDER_LABEL.openai_compatible }}</option>
                <option v-if="config.provider === 'mock' || showMock" value="mock">{{ PROVIDER_LABEL.mock }}</option>
              </select>
              <div v-if="err('provider')" class="tm-hint err" role="alert">{{ err('provider') }}</div>
              <div v-else-if="provider === 'anthropic'" class="tm-hint">O endereço da Anthropic também precisa estar liberado em BPM_INTEGRATION_ALLOWED_HOSTS pela equipe que administra o servidor.</div>
            </div>
            <div class="tm-field">
              <label for="ag-model">Modelo</label>
              <input id="ag-model" v-model="model" type="text" maxlength="120" list="ag-models" autocomplete="off" :aria-invalid="!!err('model')" />
              <datalist id="ag-models"><option v-for="m in suggestions" :key="m" :value="m" /></datalist>
              <div v-if="err('model')" class="tm-hint err" role="alert">{{ err('model') }}</div>
              <div v-else class="tm-hint">Sugestões aparecem conforme o provedor. Você pode digitar outro nome.</div>
            </div>
          </div>
          <template v-if="provider === 'openai_compatible'">
            <div style="height:12px" />
            <div class="tm-field">
              <label for="ag-url">Endereço do serviço</label>
              <input id="ag-url" v-model="baseUrl" type="url" placeholder="https://" autocomplete="off" :aria-invalid="!!err('baseUrl')" />
              <div v-if="err('baseUrl')" class="tm-hint err" role="alert">{{ err('baseUrl') }}</div>
              <div v-else class="tm-hint">O endereço precisa estar liberado na política de destinos (BPM_INTEGRATION_ALLOWED_HOSTS).</div>
            </div>
          </template>
          <template v-if="provider !== 'mock'">
            <div style="height:12px" />
            <div class="tm-field">
              <label :for="askKey ? 'ag-key' : undefined" id="ag-key-label">Chave de API</label>
              <input v-if="askKey" id="ag-key" v-model="apiKey" type="password" autocomplete="new-password" spellcheck="false" :aria-invalid="!!err('apiKey')" :placeholder="hasSecret ? 'Digite a nova chave' : 'Cole a chave do provedor'" />
              <div v-else class="ag-secret" aria-labelledby="ag-key-label">
                <i class="pi pi-key" aria-hidden="true" />
                <span>Chave cadastrada em {{ whenText(config.secret.updatedAt) }}<template v-if="config.secret.updatedByName">, por {{ config.secret.updatedByName }}</template></span>
                <button class="tm-link-btn" type="button" @click="replaceKey = true">Trocar chave</button>
              </div>
              <div v-if="err('apiKey')" class="tm-hint err" role="alert">{{ err('apiKey') }}</div>
              <div class="tm-hint">A chave fica no cofre da organização. Ela nunca volta para esta tela, para os logs nem para a auditoria.</div>
            </div>
          </template>
          <div class="ag-actions">
            <button class="tm-btn primary" type="button" :disabled="saving || !dirty" @click="saveConfig"><i class="pi pi-save" aria-hidden="true" /> Salvar configuração</button>
            <button class="tm-btn" type="button" :disabled="!canTest" :title="testTip" @click="runTest">
              <i :class="testing ? 'pi pi-spin pi-spinner' : 'pi pi-bolt'" aria-hidden="true" /> {{ testing ? 'Testando…' : 'Testar conexão' }}
            </button>
            <button v-if="replaceKey" class="tm-link-btn" type="button" @click="replaceKey = false; apiKey = ''">Manter a chave cadastrada</button>
          </div>
          <div aria-live="polite">
            <div v-if="testing" class="tm-note info" role="status"><i class="pi pi-spin pi-spinner" aria-hidden="true" /><span><b>Testando a conexão com {{ PROVIDER_LABEL[config.provider] }}…</b> É uma chamada mínima, sem dados de fluxo. Pode levar até 15 segundos.</span></div>
            <div v-else-if="test && test.ok && !testStale" class="tm-note ok">
              <i class="pi pi-check-circle" aria-hidden="true" />
              <span><b>Conexão ok.</b> {{ PROVIDER_SHORT[config.provider] }} respondeu em {{ seconds(test.responseTimeMs) }} com o modelo <code>{{ test.model }}</code>. <template v-if="test.testedAt">Teste feito às {{ fmtTime(test.testedAt) }} com os valores salvos.</template></span>
            </div>
            <div v-else-if="testError" class="tm-note err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><span><b>Não foi possível testar a conexão.</b> {{ testError }}</span></div>
            <div v-else-if="test && !test.ok && !testStale" class="tm-note err" role="alert">
              <i class="pi pi-times-circle" aria-hidden="true" />
              <div v-if="failure"><b>{{ failure.title }}</b> <code>{{ test.code }}</code><span class="do">O que fazer: {{ failure.todo }}</span></div>
              <div v-else><b>O teste de conexão falhou.</b><span v-if="test.code" class="do"> <code>{{ test.code }}</code></span></div>
            </div>
            <div v-else-if="test && testStale" class="tm-note warn"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>Provedor, endereço, modelo ou chave mudaram desde o último teste. Teste de novo para poder ligar o agente.</span></div>
          </div>
        </div>
      </section>

      <AgentFallbackPanel :config="config" :errors="errors" :save="saveFallback" :reload="reloadConfig" :locked="locked" :allow-mock="showMock" style="margin-top:14px" />

      <section class="tm-panel" style="margin-top:14px">
        <div class="tm-panel-head"><div><div class="tm-panel-title">Limites, guarda das conversas e preços</div><div class="tm-panel-caption">Controlam o uso, por quanto tempo as conversas ficam guardadas e como o custo é estimado.</div></div></div>
        <div class="tm-panel-body">
          <div class="ag-cols">
            <div class="tm-field">
              <label for="ag-lim">Pedidos por pessoa, por dia</label>
              <input id="ag-lim" v-model.number="perDay" type="number" min="1" max="500" :aria-invalid="!!err('requestsPerUserPerDay')" />
              <div v-if="err('requestsPerUserPerDay')" class="tm-hint err" role="alert">{{ err('requestsPerUserPerDay') }}</div>
              <div v-else class="tm-hint">Passou do limite, a pessoa volta a pedir no dia seguinte.</div>
            </div>
            <div class="tm-field">
              <label for="ag-size">Tamanho máximo do pedido (caracteres)</label>
              <input id="ag-size" v-model.number="maxChars" type="number" min="1" max="20000" :aria-invalid="!!err('maxPromptCharacters')" />
              <div v-if="err('maxPromptCharacters')" class="tm-hint err" role="alert">{{ err('maxPromptCharacters') }}</div>
            </div>
          </div>
          <div style="height:12px" />
          <div class="ag-cols">
            <div class="tm-field">
              <label for="ag-keep">Guardar as conversas por (dias)</label>
              <input id="ag-keep" v-model.number="keepDays" type="number" min="1" max="365" :aria-invalid="!!err('retentionDays')" />
              <div v-if="err('retentionDays')" class="tm-hint err" role="alert">{{ err('retentionDays') }}</div>
              <div v-else class="tm-hint">Depois desse prazo a conversa é apagada. A medição, o histórico do rascunho e a auditoria continuam.</div>
            </div>
          </div>
          <div class="ag-sep" />
          <div class="ag-cap">Preço para estimar o custo</div>
          <div class="ag-cols ag-price">
            <div class="tm-field">
              <label for="ag-pin">Entrada, por milhão de tokens</label>
              <input id="ag-pin" v-model="priceIn" type="text" inputmode="decimal" autocomplete="off" :aria-invalid="Number.isNaN(parsedIn) || !!err('inputPricePerMillion')" aria-describedby="ag-price-hint" />
              <div v-if="Number.isNaN(parsedIn)" class="tm-hint err" role="alert">Informe um número entre 0 e 1.000.000.</div>
              <div v-else-if="err('inputPricePerMillion')" class="tm-hint err" role="alert">{{ err('inputPricePerMillion') }}</div>
            </div>
            <div class="tm-field">
              <label for="ag-pout">Saída, por milhão de tokens</label>
              <input id="ag-pout" v-model="priceOut" type="text" inputmode="decimal" autocomplete="off" :aria-invalid="Number.isNaN(parsedOut) || !!err('outputPricePerMillion')" aria-describedby="ag-price-hint" />
              <div v-if="Number.isNaN(parsedOut)" class="tm-hint err" role="alert">Informe um número entre 0 e 1.000.000.</div>
              <div v-else-if="err('outputPricePerMillion')" class="tm-hint err" role="alert">{{ err('outputPricePerMillion') }}</div>
            </div>
            <div class="tm-field">
              <label for="ag-cur">Moeda</label>
              <select id="ag-cur" v-model="currency"><option v-for="(label, code) in CURRENCY_LABEL" :key="code" :value="code">{{ label }}</option></select>
            </div>
          </div>
          <div class="ag-cols ag-price" style="margin-top:12px">
            <div class="tm-field">
              <label for="ag-pcr">Leitura de cache, por milhão de tokens</label>
              <input id="ag-pcr" v-model="priceCacheRead" type="text" inputmode="decimal" autocomplete="off" :aria-invalid="Number.isNaN(parsedCacheRead) || !!err('cacheReadPricePerMillion')" aria-describedby="ag-price-hint" />
              <div v-if="Number.isNaN(parsedCacheRead)" class="tm-hint err" role="alert">Informe um número entre 0 e 1.000.000.</div>
              <div v-else-if="err('cacheReadPricePerMillion')" class="tm-hint err" role="alert">{{ err('cacheReadPricePerMillion') }}</div>
            </div>
            <div class="tm-field">
              <label for="ag-pcw">Escrita de cache, por milhão de tokens</label>
              <input id="ag-pcw" v-model="priceCacheWrite" type="text" inputmode="decimal" autocomplete="off" :aria-invalid="Number.isNaN(parsedCacheWrite) || !!err('cacheWritePricePerMillion')" aria-describedby="ag-price-hint" />
              <div v-if="Number.isNaN(parsedCacheWrite)" class="tm-hint err" role="alert">Informe um número entre 0 e 1.000.000.</div>
              <div v-else-if="err('cacheWritePricePerMillion')" class="tm-hint err" role="alert">{{ err('cacheWritePricePerMillion') }}</div>
            </div>
          </div>
          <div id="ag-price-hint" class="tm-hint" style="margin-top:6px">Sem preço informado, a medição mostra “—” no custo. Os preços de cache são opcionais: sem eles, o custo estimado não conta os tokens de cache, e a medição avisa. O sistema não traz preço embutido, e mudar o preço não exige novo teste de conexão. O custo é uma estimativa a partir dos tokens que o provedor informa.</div>
          <div class="ag-actions">
            <button class="tm-btn primary" type="button" :disabled="savingLimits || !limitsDirty || priceInvalid" @click="saveLimits"><i class="pi pi-save" aria-hidden="true" /> Salvar limites e preços</button>
          </div>
        </div>
      </section>
    </div>

    <section class="tm-panel">
      <div class="tm-panel-head"><div><div class="tm-panel-title">O que o agente envia ao provedor</div><div class="tm-panel-caption">Mostrado também a cada pessoa, no primeiro uso do agente.</div></div></div>
      <div class="tm-panel-body">
        <div class="ag-two">
          <div class="y"><b>Envia</b>O texto do pedido e a definição do rascunho: etapas, rotas, nomes de grupos e campos dos formulários.</div>
          <div class="n"><b>Nunca envia</b>Solicitações, respostas de formulário, anexos, dados de pessoas, e-mails ou senhas.</div>
        </div>
      </div>
    </section>
  </div>
</template>

<style scoped>
.ag-stack { display: grid; gap: 14px; align-content: start; max-width: 860px; }
.ag-row { display: flex; align-items: center; justify-content: space-between; gap: 16px; }
.ag-row b { display: block; font-size: 14px; color: #1d2b3a; }
.ag-row p { margin: 3px 0 0; font-size: 12px; color: #53677a; line-height: 1.5; }
.ag-cols { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
.ag-cols .tm-field { margin: 0; }
.ag-price { grid-template-columns: 1fr 1fr 160px; }
@media (max-width: 640px) { .ag-price { grid-template-columns: 1fr; } }
.ag-sep { height: 16px; border-bottom: 1px solid #edf1f4; margin-bottom: 14px; }
.ag-cap { font-size: 11px; letter-spacing: 0.04em; text-transform: uppercase; color: #43566a; font-weight: 700; margin-bottom: 8px; }
@media (max-width: 640px) { .ag-cols { grid-template-columns: 1fr; } }
.ag-actions { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-top: 14px; }
.ag-secret { display: flex; align-items: center; gap: 10px; padding: 9px 12px; border: 1px solid var(--line); border-radius: 8px; background: #f4f7f9; font-size: 12px; color: #344455; }
.ag-secret i { color: #5f6f80; }
.ag-secret .tm-link-btn { margin-left: auto; }
.ag-metrics { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; }
@media (max-width: 640px) { .ag-metrics { grid-template-columns: 1fr; } }
.ag-metric { padding: 12px 14px; border: 1px solid var(--line); border-radius: 10px; background: #fff; }
.ag-metric b { display: block; font-size: 22px; color: #1d2b3a; line-height: 1.2; }
.ag-metric span { font-size: 11px; color: #53677a; }
.ag-bar { height: 6px; border-radius: 99px; background: #e6ecf1; overflow: hidden; margin-top: 6px; }
.ag-bar i { display: block; height: 100%; background: var(--brand); }
.ag-two { display: grid; gap: 8px; }
.ag-two div { padding: 10px 12px; border-radius: 10px; font-size: 12px; line-height: 1.5; border: 1px solid; }
.ag-two .y { background: #eef5fb; border-color: #c7dbee; color: #27465f; }
.ag-two .n { background: #f4f7f9; border-color: #dde5ec; color: #344455; }
.ag-two b { display: block; margin-bottom: 2px; }
.ag-lock { display: flex; gap: 12px; padding: 14px 16px; border: 1px solid #f0d49a; background: #fff6e6; border-radius: 10px; color: #5b4310; font-size: 13px; line-height: 1.55; }
.ag-lock i { margin-top: 3px; }
.ag-dim { opacity: 0.55; pointer-events: none; }
.ag-mode { display: grid; gap: 12px; }
.ag-mode .tm-note, .ag-mode .ag-actions { margin: 0; }
.ag-mode-set { margin: 0; padding: 0; border: 0; min-width: 0; display: grid; gap: 12px; }
.ag-opt { padding: 12px 14px; border: 1px solid var(--line); border-radius: 10px; background: #fff; display: grid; gap: 10px; min-width: 0; }
.ag-opt.on { border-color: var(--brand); background: var(--brand-softer); }
.ag-opt-main { display: flex; gap: 12px; align-items: flex-start; cursor: pointer; }
.ag-opt-main input { margin: 3px 0 0; width: 16px; height: 16px; flex: none; accent-color: var(--brand-2, var(--brand)); }
.ag-opt-main b { display: block; font-size: 13.5px; color: #1d2b3a; }
.ag-opt-help { display: block; margin-top: 3px; font-size: 12px; color: #43566a; line-height: 1.5; }
.ag-risk { gap: 10px; margin-left: 28px; }
.ag-risk-card { padding: 10px 12px; border: 1px solid var(--line); border-radius: 12px; background: #fff; display: grid; gap: 8px; align-content: start; min-width: 0; }
.ag-risk-card h3 { margin: 0; font-size: 12px; color: #43566a; letter-spacing: 0.03em; text-transform: uppercase; }
.ag-risk-card ul { margin: 0; padding-left: 18px; display: grid; gap: 4px; font-size: 12.5px; line-height: 1.45; color: #344455; }
@media (max-width: 640px) { .ag-risk { margin-left: 0; } }
.ag-muted { color: #5f6f80; font-size: 12px; line-height: 1.5; }
.tm-note { margin-top: 12px; }
.tm-note.ok { background: #eaf7ef; color: #1d5a34; }
.tm-note.info { background: #eef5fb; color: #27465f; }
.tm-note code { font-size: 11px; background: rgba(0, 0, 0, 0.06); padding: 1px 5px; border-radius: 4px; }
.tm-note .do { display: block; margin-top: 3px; }
.tm-hint.err { color: var(--red); }
.sw { position: relative; display: inline-block; width: 42px; height: 24px; flex: none; }
.sw.off { opacity: 0.55; }
.sw input { position: absolute; opacity: 0; inset: 0; margin: 0; cursor: pointer; width: 100%; height: 100%; }
.sw input:disabled { cursor: not-allowed; }
.sw i { position: absolute; inset: 0; border-radius: 999px; background: #c5d0da; pointer-events: none; transition: 0.15s; }
.sw i::after { content: ''; position: absolute; left: 3px; top: 3px; width: 18px; height: 18px; border-radius: 50%; background: #fff; transition: 0.15s; }
.sw input:checked + i { background: var(--brand); }
.sw input:checked + i::after { left: 21px; }
.sw input:focus-visible + i { outline: 2px solid var(--brand); outline-offset: 2px; }
@media (prefers-reduced-motion: reduce) { .sw i, .sw i::after { transition: none; } }
</style>
