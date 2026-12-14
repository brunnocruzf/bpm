<script setup lang="ts">
/**
 * "Provedor reserva" (F01, boards 02a e 02b, B03): um segundo provedor para quando o principal falha (fora do ar, limite ou lentidão).
 * Nasce desligado e só liga depois de um teste bem-sucedido dos valores salvos dele; ligar exige a ciência de que um segundo provedor
 * pode receber os dados do rascunho. A chave é só de escrita e nunca volta da API.
 */
import { computed, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import { errorMessage } from '@/api/http'
import type { AiAgentConfig, AiProvider } from '@/api/types'
import { agentApi, PROVIDER_LABEL, TEST_FAILURE, MODEL_SUGGESTIONS, seconds } from '@/composables/aiAgent'

/** nome curto nas frases da confirmação ("Anthropic", "Compatível com OpenAI") e com artigo ("só para a Anthropic") */
const NAME: Record<AiProvider, string> = { anthropic: 'Anthropic', openai_compatible: 'Compatível com OpenAI', mock: 'Simulado (MOCK)' }
const WITH_ARTICLE: Record<AiProvider, string> = { anthropic: 'a Anthropic', openai_compatible: 'o provedor compatível com OpenAI', mock: 'o provedor simulado' }

const props = defineProps<{
  config: AiAgentConfig
  /** erros 422 do servidor, com chaves pontuadas ("fallback.model") */
  errors: Record<string, string[]>
  /** a tela guarda o PUT inteiro (valores salvos do principal + o que muda na reserva) e devolve se deu certo */
  save: (fallback: Record<string, unknown>, message: string) => Promise<boolean>
  /** relê a configuração depois do teste */
  reload: () => Promise<void>
  locked?: boolean
  allowMock?: boolean
}>()

const fb = computed(() => props.config.fallback ?? null)
const provider = ref<AiProvider>('openai_compatible')
const model = ref('')
const baseUrl = ref('')
const apiKey = ref('')
const replaceKey = ref(false)
const editing = ref(false)
const saving = ref(false)
const testing = ref(false)
const testError = ref('')
const switching = ref(false)
const confirmOpen = ref(false)
const ack = ref(false)

/** a API devolve valores padrão (anthropic, modelo sugerido) mesmo sem reserva: só conta como configurada com chave, provedor simulado ou algum teste */
const hasSaved = computed(() => !!fb.value && (fb.value.secretConfigured || fb.value.provider === 'mock' || !!fb.value.lastConnectionTest || fb.value.enabled))
const hasSecret = computed(() => !!fb.value?.secretConfigured)
const askKey = computed(() => provider.value !== 'mock' && (!hasSecret.value || replaceKey.value))
const on = computed(() => !!fb.value?.enabled)
const never = computed(() => !hasSaved.value && !editing.value)
const showFields = computed(() => !never.value && (editing.value || !on.value))
const test = computed(() => fb.value?.lastConnectionTest ?? null)
const testCurrent = computed(() => !!test.value && test.value.current !== false)
const ready = computed(() => !on.value && testCurrent.value && !!test.value?.ok)
const stale = computed(() => !!test.value && !testCurrent.value)
const failure = computed(() => (test.value && !test.value.ok && test.value.code ? TEST_FAILURE[test.value.code] : null))
const dirty = computed(() => {
  const f = fb.value
  if (!f) return !!model.value.trim() || !!apiKey.value
  return provider.value !== f.provider || model.value.trim() !== f.model || (provider.value === 'openai_compatible' && baseUrl.value.trim() !== (f.baseUrl ?? '')) || !!apiKey.value
})
const canSave = computed(() => !props.locked && !saving.value && dirty.value && !!model.value.trim() && (provider.value !== 'openai_compatible' || !!baseUrl.value.trim()))
const canTest = computed(() => !props.locked && !testing.value && hasSaved.value && !dirty.value && (hasSecret.value || fb.value?.provider === 'mock'))
const canToggle = computed(() => !props.locked && !switching.value && !dirty.value && (on.value || ready.value))
const suggestions = computed(() => MODEL_SUGGESTIONS[provider.value])
const err = (field: string) => props.errors[`fallback.${field}`]?.[0]
const reserveLabel = computed(() => `${NAME[(fb.value?.provider ?? provider.value) as AiProvider]} · ${fb.value?.model ?? model.value}`)
const whenText = (iso: string | null | undefined) => (iso ? new Date(iso).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' }) : '')
const testedAtText = computed(() => whenText(test.value?.testedAt))

function fill() {
  const f = fb.value
  provider.value = (f?.provider as AiProvider | undefined) ?? 'openai_compatible'
  model.value = f?.model ?? ''
  baseUrl.value = f?.baseUrl ?? ''
  apiKey.value = ''
  replaceKey.value = false
}
watch(fb, () => { if (!saving.value) fill() }, { immediate: true })

function startConfigure() { editing.value = true; fill() }
function cancelEdit() { editing.value = false; fill() }

async function saveReserve() {
  if (!canSave.value) return
  saving.value = true
  // a chave só existe aqui enquanto a pessoa digita: é apagada logo depois de enviada
  const key = apiKey.value
  apiKey.value = ''
  try {
    const ok = await props.save({
      provider: provider.value, model: model.value.trim(),
      baseUrl: provider.value === 'openai_compatible' ? baseUrl.value.trim() || null : null,
      ...(key ? { apiKey: key } : {}),
    }, 'Provedor reserva salvo.')
    if (ok) { editing.value = false; testError.value = '' }
  } finally { saving.value = false }
}
async function runTest() {
  if (!canTest.value) return
  testing.value = true
  testError.value = ''
  try {
    await agentApi.test('fallback')
    await props.reload()
  } catch (e) {
    // 409 (provedor real ainda não aprovado, demonstração…): o texto do servidor fica no bloco
    testError.value = errorMessage(e)
  } finally { testing.value = false }
}
async function toggle(event: Event) {
  const input = event.target as HTMLInputElement
  const next = input.checked
  if (!canToggle.value) { input.checked = !next; return }
  if (next) { input.checked = false; ack.value = false; confirmOpen.value = true; return }
  switching.value = true
  const ok = await props.save({ enabled: false }, 'Provedor reserva desligado.')
  if (!ok) input.checked = true
  switching.value = false
}
async function confirmOn() {
  if (!ack.value || switching.value) return
  switching.value = true
  try {
    const ok = await props.save({ enabled: true }, 'Provedor reserva ligado.')
    if (ok) confirmOpen.value = false
  } finally { switching.value = false }
}
</script>

<template>
  <section class="tm-panel" aria-labelledby="fb-title">
    <div class="tm-panel-head"><div><div id="fb-title" class="tm-panel-title">Provedor reserva</div><div class="tm-panel-caption">Um segundo provedor para quando o principal falhar. Nasce desligado.</div></div></div>
    <div class="tm-panel-body fb-body">
      <div class="fb-row">
        <div>
          <b>Provedor reserva <span class="tm-pill" :class="on ? 'green' : 'neutral'"><i v-if="on" class="pi pi-check-circle" aria-hidden="true" /> {{ on ? 'Ligado' : 'Desligado' }}</span></b>
        </div>
        <label class="sw" :class="{ off: !canToggle }">
          <input type="checkbox" role="switch" aria-label="Provedor reserva" :checked="on" :disabled="!canToggle" @change="toggle" /><i />
        </label>
      </div>

      <template v-if="never">
        <p class="fb-muted">Nunca configurado. Enquanto estiver assim, o agente usa só o provedor principal e, se ele falhar, a pessoa tenta de novo mais tarde.</p>
        <p class="fb-muted">Só entra em ação quando o provedor principal falha (fora do ar, limite de chamadas ou lentidão). Não entra quando a chave do principal é inválida: isso precisa ser corrigido.</p>
        <div class="fb-actions"><button class="tm-btn" type="button" :disabled="locked" @click="startConfigure"><i class="pi pi-plus" aria-hidden="true" /> Configurar provedor reserva</button></div>
      </template>

      <template v-else>
        <template v-if="showFields">
          <div class="fb-cols">
            <div class="tm-field">
              <label for="fb-prov">Provedor</label>
              <select id="fb-prov" v-model="provider" :disabled="locked">
                <option value="anthropic">{{ PROVIDER_LABEL.anthropic }}</option>
                <option value="openai_compatible">{{ PROVIDER_LABEL.openai_compatible }}</option>
                <option v-if="allowMock || fb?.provider === 'mock'" value="mock">{{ PROVIDER_LABEL.mock }}</option>
              </select>
              <div v-if="err('provider')" class="tm-hint err" role="alert">{{ err('provider') }}</div>
            </div>
            <div class="tm-field">
              <label for="fb-model">Modelo</label>
              <input id="fb-model" v-model="model" type="text" maxlength="120" list="fb-models" autocomplete="off" :disabled="locked" :aria-invalid="!!err('model')" />
              <datalist id="fb-models"><option v-for="m in suggestions" :key="m" :value="m" /></datalist>
              <div v-if="err('model')" class="tm-hint err" role="alert">{{ err('model') }}</div>
            </div>
          </div>
          <div v-if="provider === 'openai_compatible'" class="tm-field">
            <label for="fb-url">Endereço da API</label>
            <input id="fb-url" v-model="baseUrl" type="url" placeholder="https://" autocomplete="off" :disabled="locked" :aria-invalid="!!err('baseUrl')" />
            <div v-if="err('baseUrl')" class="tm-hint err" role="alert">{{ err('baseUrl') }}</div>
            <div v-else class="tm-hint">O endereço precisa estar liberado na política de destinos (BPM_INTEGRATION_ALLOWED_HOSTS).</div>
          </div>
          <div v-if="provider !== 'mock'" class="tm-field">
            <label :for="askKey ? 'fb-key' : undefined" id="fb-key-label">Chave de API</label>
            <input v-if="askKey" id="fb-key" v-model="apiKey" type="password" autocomplete="new-password" spellcheck="false" :disabled="locked" :aria-invalid="!!err('apiKey')" :placeholder="hasSecret ? 'Digite a nova chave' : 'Cole a chave de API da reserva'" />
            <div v-else class="fb-secret" aria-labelledby="fb-key-label">
              <i class="pi pi-key" aria-hidden="true" />
              <span>Chave cadastrada em {{ whenText(fb?.secret?.updatedAt) }}</span>
              <button class="tm-link-btn" type="button" :disabled="locked" @click="replaceKey = true">Trocar chave</button>
            </div>
            <div v-if="err('apiKey')" class="tm-hint err" role="alert">{{ err('apiKey') }}</div>
            <div v-else class="tm-hint">A chave fica no cofre e nunca volta para a tela.</div>
          </div>
          <div class="fb-actions">
            <button class="tm-btn primary" type="button" :disabled="!canSave" @click="saveReserve"><i class="pi pi-save" aria-hidden="true" /> Salvar reserva</button>
            <button class="tm-btn" type="button" :disabled="!canTest" @click="runTest"><i :class="testing ? 'pi pi-spin pi-spinner' : 'pi pi-bolt'" aria-hidden="true" /> {{ testing ? 'Testando…' : 'Testar conexão' }}</button>
            <button v-if="replaceKey" class="tm-link-btn" type="button" @click="replaceKey = false; apiKey = ''">Manter a chave cadastrada</button>
            <button v-if="editing && hasSaved" class="tm-link-btn" type="button" @click="cancelEdit">Cancelar</button>
          </div>
          <div v-if="dirty" class="tm-hint">Salve primeiro: o teste usa os valores salvos.</div>
          <div v-else-if="!hasSaved" class="tm-hint">Salve primeiro: o teste usa os valores salvos.</div>
        </template>
        <template v-else>
          <dl class="fb-kv">
            <dt>Provedor</dt><dd>{{ PROVIDER_LABEL[fb!.provider as AiProvider] }}</dd>
            <dt>Modelo</dt><dd>{{ fb!.model }}</dd>
            <dt>Teste de conexão</dt><dd>ok em {{ testedAtText }}</dd>
          </dl>
          <div class="fb-actions"><button class="tm-link-btn" type="button" :disabled="locked" @click="editing = true">Alterar configuração</button></div>
        </template>

        <div aria-live="polite">
          <div v-if="testing" class="fb-res run" role="status"><i class="pi pi-spin pi-spinner" aria-hidden="true" /><div><b>Testando a conexão da reserva…</b> Pode levar até 15 segundos. A chamada não leva dados de nenhum fluxo.</div></div>
          <div v-else-if="testError" class="fb-res err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><div><b>Não foi possível testar a conexão da reserva.</b> {{ testError }}</div></div>
          <div v-else-if="test && test.ok && testCurrent && !on" class="fb-res ok" role="status">
            <i class="pi pi-check-circle" aria-hidden="true" />
            <div><b>Conexão ok.</b> A reserva respondeu em {{ seconds(test.responseTimeMs) }} com o modelo <code>{{ test.model }}</code>.</div>
          </div>
          <div v-else-if="test && !test.ok && testCurrent" class="fb-res err" role="alert">
            <i class="pi pi-times-circle" aria-hidden="true" />
            <div v-if="failure"><b>{{ failure.title }}</b> <code>{{ test.code }}</code><span class="do">O que fazer: {{ failure.todo }}</span></div>
            <div v-else><b>O teste de conexão falhou.</b><span v-if="test.code" class="do"> <code>{{ test.code }}</code></span></div>
          </div>
          <div v-else-if="stale" class="fb-res warn"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><div>Provedor, endereço, modelo ou chave da reserva mudaram desde o último teste. Teste de novo para poder ligar a reserva.</div></div>
        </div>

        <p v-if="ready || on" class="fb-muted">Só entra em ação quando o provedor principal falha (fora do ar, limite de chamadas ou lentidão). Não entra quando a chave do principal é inválida: isso precisa ser corrigido.</p>
        <div v-if="on" class="fb-res warn" role="note"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><div>Mudar provedor, endereço, modelo ou chave da reserva exige novo teste e desliga a reserva até ele passar.</div></div>
        <div v-if="err('enabled')" class="tm-hint err" role="alert">{{ err('enabled') }}</div>
      </template>
    </div>

    <Dialog v-model:visible="confirmOpen" modal :draggable="false" :closable="!switching" :close-on-escape="!switching" :style="{ width: 'min(560px, 96vw)' }" aria-labelledby="fb-confirm-title" @after-hide="ack = false">
      <template #header><h2 id="fb-confirm-title" class="p-dialog-title"><i class="pi pi-exclamation-triangle fb-warn-ic" aria-hidden="true" /> Ligar o provedor reserva?</h2></template>
      <div class="fb-dlg">
        <p>Quando o provedor principal (<b>{{ NAME[config.provider] }}</b>) estiver fora do ar, atingir o limite de chamadas ou demorar demais, o pedido será enviado <b>uma vez</b> ao provedor reserva (<b>{{ reserveLabel }}</b>).</p>
        <div class="fb-res warn" role="note">
          <i class="pi pi-exclamation-triangle" aria-hidden="true" />
          <div><b>Isto muda quem pode receber os dados.</b> Os mesmos dados que hoje vão só para {{ WITH_ARTICLE[config.provider] }} podem ir também ao segundo provedor: o texto do pedido, os nomes das etapas, campos e grupos e os rótulos do rascunho. Nenhuma solicitação, resposta, anexo, pessoa, e-mail ou segredo é enviado.</div>
        </div>
        <p class="fb-muted">A reserva não entra quando a chave do principal é inválida, e a resposta de cada pedido mostra qual provedor respondeu. Você pode desligar a reserva a qualquer momento.</p>
        <label class="fb-ck"><input v-model="ack" type="checkbox" /> <span>Entendo que um segundo provedor pode receber os dados do rascunho e que a organização aprovou esse uso.</span></label>
      </div>
      <template #footer>
        <span class="fb-foot-note">A aprovação da organização não fica registrada aqui.</span>
        <button type="button" class="tm-btn" :disabled="switching" @click="confirmOpen = false">Cancelar</button>
        <button type="button" class="tm-btn primary" :disabled="!ack || switching" @click="confirmOn">{{ switching ? 'Ligando…' : 'Ligar provedor reserva' }}</button>
      </template>
    </Dialog>
  </section>
</template>

<style scoped>
.fb-body { display: grid; gap: 12px; }
.fb-row { display: flex; align-items: center; justify-content: space-between; gap: 16px; }
.fb-row b { display: block; font-size: 14px; color: #1d2b3a; }
.fb-muted { margin: 0; color: #5f6f80; font-size: 12px; line-height: 1.5; }
.fb-cols { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
.fb-cols .tm-field { margin: 0; }
@media (max-width: 640px) { .fb-cols { grid-template-columns: 1fr; } }
.fb-actions { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
.fb-secret { display: flex; align-items: center; gap: 10px; padding: 9px 12px; border: 1px solid var(--line); border-radius: 8px; background: #f4f7f9; font-size: 12px; color: #344455; }
.fb-secret i { color: #5f6f80; }
.fb-actions .tm-link-btn, .fb-secret .tm-link-btn { font-size: 12px; }
.fb-secret .tm-link-btn { margin-left: auto; }
.fb-kv { display: grid; grid-template-columns: 120px 1fr; gap: 6px 12px; font-size: 12px; color: #344455; margin: 0; }
.fb-kv dt { color: #5f6f80; }
.fb-kv dd { margin: 0; }
.fb-res { display: flex; gap: 10px; align-items: flex-start; padding: 11px 13px; border-radius: 10px; font-size: 12.5px; line-height: 1.5; border: 1px solid; }
.fb-res i { margin-top: 2px; flex: none; }
.fb-res.run { background: #eef5fb; border-color: #c7dbee; color: #27465f; }
.fb-res.ok { background: #eaf7ef; border-color: #b6dfc5; color: #1d5a34; }
.fb-res.err { background: #fdecec; border-color: #f1b9b9; color: #7a1f1f; }
.fb-res.warn { background: #fff6e6; border-color: #f0d49a; color: #5b4310; }
.fb-res code { font-size: 11.5px; background: rgba(255, 255, 255, 0.7); padding: 1px 6px; border-radius: 5px; }
.fb-res .do { display: block; margin-top: 3px; }
.tm-hint.err { color: var(--red); }
.fb-dlg { display: grid; gap: 14px; }
.fb-dlg p { margin: 0; line-height: 1.55; }
.fb-ck { display: flex; gap: 10px; align-items: flex-start; font-size: 13px; line-height: 1.5; }
.fb-ck input { margin-top: 3px; width: 16px; height: 16px; accent-color: var(--brand); flex: none; }
.fb-warn-ic { color: #b9770e; margin-right: 6px; }
.fb-foot-note { margin-right: auto; font-size: 11.5px; color: #5f6f80; align-self: center; }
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
