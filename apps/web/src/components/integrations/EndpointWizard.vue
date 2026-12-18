<script setup lang="ts">
/**
 * Cadastro de endpoint (contrato REST) em 3 etapas:
 * 1 Contrato REST · 2 Entrada · 3 Saída e teste.
 * A ligação com formulários e etapas de fluxo fica centralizada em Mapeamentos (publicações diretas
 * legadas "api:<chave>" já existentes continuam editáveis aqui para manter compatibilidade).
 */
import { computed, reactive, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import { api, ApiError } from '@/api/http'
import { useNotify } from '@/composables/notify'
import RetryPolicyFields from './RetryPolicyFields.vue'
import { defaultRetryPolicy, type RetryPolicy } from './retryPolicy'
import { AUTH_LABEL, METHOD_TONE, type Connection, type Endpoint, type Field, type Param } from './types'

const props = defineProps<{ endpointId: string | null; connections: Connection[] }>()
const emit = defineEmits<{ close: []; saved: [payload?: { id?: string; openMapping?: boolean }] }>()
const notify = useNotify()

const STEPS = ['Contrato REST', 'Entrada', 'Saída e teste']
const step = ref(0)
const outTab = ref<'sample' | 'test'>('sample')
const loading = ref(false)
const saving = ref(false)
const errors = ref<Record<string, string[]>>({})
const current = ref<Endpoint | null>(null)
const hasLegacyLookup = ref(false)
const sample = ref('')
const testInputs = reactive<Record<string, string>>({})
const testBody = ref('{}')
const confirmWrite = ref(false)
const testing = ref(false)
const testResult = ref<any>(null)

const form = reactive({
  connectionId: props.connections[0]?.id ?? '', key: '', name: '', enabled: false, method: 'GET', path: '/', tag: '', description: '', timeoutSeconds: null as number | null, idempotencyHeader: '', retry: defaultRetryPolicy() as RetryPolicy,
  params: [] as Param[], responseFields: [] as Field[], responseIsList: false, resultPath: '',
  lookup: { expose: false, label: '', inputParam: '', fields: [] as string[], allowSensitive: false },
  acknowledgeContract: false,
})
const isNew = computed(() => !props.endpointId)
const manual = computed(() => isNew.value || current.value?.source === 'manual')
const connection = computed(() => props.connections.find((c) => c.id === form.connectionId) ?? null)
const isWrite = computed(() => form.method !== 'GET')
const inputParams = computed(() => form.params.filter((p) => p.mode === 'input'))
const pathParams = computed(() => [...form.path.matchAll(/\{([^}]+)\}/g)].map((m) => m[1]))
const sensitiveSelected = computed(() => form.responseFields.filter((f) => f.sensitive && form.lookup.fields.includes(f.path)).map((f) => f.path))
const credentialLike = (n: string) => /^(authorization|cookie|proxy-authorization|x-api-key|api-key|apikey)$|pass|senha|secret|token/i.test(n)

const retryLabel = computed(() => {
  if (isWrite.value && !form.idempotencyHeader.trim()) return 'sem repetição automática (escrita sem cabeçalho de idempotência)'
  if (form.retry.attempts <= 0) return 'sem repetição automática'
  return `${form.retry.attempts} tentativa(s) extra(s) · espera ${form.retry.waitSeconds} s`
})
const hasRetryErrors = computed(() => ['idempotencyHeader', 'retryAttempts', 'retryWaitSeconds', 'retryStatuses'].some((k) => !!errors.value[k]))

async function load() {
  if (!props.endpointId) return
  loading.value = true
  try {
    const e = await api<Endpoint>(`/admin/integrations/endpoints/${props.endpointId}`)
    current.value = e
    hasLegacyLookup.value = !!e.lookup?.expose
    Object.assign(form, {
      connectionId: e.connection.id, key: e.key, name: e.name, enabled: e.enabled, method: e.method, path: e.path, tag: e.tag ?? '', description: e.description ?? '',
      timeoutSeconds: e.timeoutSeconds, idempotencyHeader: e.idempotencyHeader ?? '', retry: e.retry ? { ...e.retry, statuses: [...e.retry.statuses] } : defaultRetryPolicy(), params: e.params.map((p) => ({ ...p })), responseFields: e.responseFields.map((f) => ({ ...f })), responseIsList: e.responseIsList,
      resultPath: e.resultPath ?? '', lookup: { expose: !!e.lookup?.expose, label: e.lookup?.label ?? '', inputParam: e.lookup?.inputParam ?? '', fields: [...(e.lookup?.fields ?? [])], allowSensitive: !!e.lookup?.allowSensitive },
    })
  } catch (err) {
    notify.error(err)
  } finally {
    loading.value = false
  }
}
load()

watch(() => form.path, () => {
  for (const name of pathParams.value) {
    if (!form.params.some((p) => p.name === name && p.in === 'path')) form.params.push({ name, in: 'path', type: 'string', required: true, mode: 'input', constant: null, description: null })
  }
})

function addParam() {
  form.params.push({ name: '', in: 'query', type: 'string', required: false, mode: 'input', constant: null, description: null })
}

async function infer() {
  try {
    const res = await api<{ inferred: { isList: boolean; fields: Field[] }; sample: unknown }>('/admin/integrations/endpoints/infer', { method: 'POST', body: { sample: sample.value, resultPath: form.resultPath || undefined } })
    mergeFields(res.inferred.fields, res.inferred.isList)
    notify.success(`${res.inferred.fields.length} campo(s) inferido(s). Revise rótulos e marque o que é sensível.`)
  } catch (err) {
    notify.error(err)
  }
}
function mergeFields(fields: Field[], isList: boolean) {
  const known = new Map(form.responseFields.map((f) => [f.path, f]))
  form.responseFields = fields.map((f) => ({ ...f, label: known.get(f.path)?.label ?? f.label, sensitive: known.get(f.path)?.sensitive ?? f.sensitive }))
  form.responseIsList = isList
}

async function test() {
  if (!props.endpointId) {
    notify.info('Salve o endpoint antes de testar no servidor.')
    return
  }
  testing.value = true
  testResult.value = null
  try {
    testResult.value = await api(`/admin/integrations/endpoints/${props.endpointId}/test`, { method: 'POST', body: { inputs: testInputs, body: isWrite.value ? testBody.value : undefined, confirmWrite: confirmWrite.value } })
  } catch (err) {
    notify.error(err)
  } finally {
    testing.value = false
  }
}

async function save(openMapping = false) {
  saving.value = true
  errors.value = {}
  try {
    const body: Record<string, unknown> = {
      connectionId: form.connectionId, key: form.key, name: form.name, enabled: form.enabled, tag: form.tag, description: form.description, timeoutSeconds: form.timeoutSeconds, ...(isWrite.value ? { idempotencyHeader: form.idempotencyHeader.trim() || null } : {}),
      retryAttempts: form.retry.attempts, retryWaitSeconds: form.retry.waitSeconds, retryStatuses: form.retry.statuses, retryOnNoResponse: form.retry.onNoResponse,
      params: form.params, responseFields: form.responseFields, responseIsList: form.responseIsList, resultPath: form.resultPath,
    }
    if (hasLegacyLookup.value) body.lookup = form.lookup
    if (manual.value) Object.assign(body, { method: form.method, path: form.path })
    if (sample.value.trim()) body.sample = sample.value
    if (form.acknowledgeContract) body.acknowledgeContract = true
    const saved = isNew.value
      ? await api<{ id?: string }>('/admin/integrations/endpoints', { method: 'POST', body })
      : await api<{ id?: string }>(`/admin/integrations/endpoints/${props.endpointId}`, { method: 'PUT', body })
    notify.success('Endpoint salvo.')
    emit('saved', { id: saved?.id ?? props.endpointId ?? undefined, openMapping })
  } catch (err) {
    if (err instanceof ApiError) {
      errors.value = err.errors
      const keys = Object.keys(err.errors)
      step.value = keys.some((k) => k.startsWith('params')) ? 1 : keys.some((k) => ['sample', 'resultPath', 'responseFields'].includes(k) || k.startsWith('lookup')) ? 2 : 0
    }
    notify.error(err)
  } finally {
    saving.value = false
  }
}
const err = (k: string) => errors.value[k]?.[0]
const paramErr = (i: number) => errors.value[`params.${i}`]?.[0]
</script>

<template>
  <Dialog :visible="true" modal :header="isNew ? 'Cadastro de endpoint (contrato REST)' : `Endpoint — ${form.key}`" :style="{ width: 'min(1060px, 97vw)' }" @update:visible="(v) => !v && emit('close')">
    <div class="wiz">
      <nav class="steps" aria-label="Etapas">
        <button v-for="(s, i) in STEPS" :key="s" type="button" class="step" :class="{ on: step === i, done: i < step }" :aria-current="step === i ? 'step' : undefined" @click="step = i">
          <span class="n">{{ i + 1 }}</span> {{ s }}
        </button>
      </nav>

      <div class="body" :aria-busy="loading">
        <!-- 1 · Contrato REST -->
        <template v-if="step === 0">
          <div class="head-line">
            <h2>Contrato REST</h2>
            <span class="tm-pill" :class="METHOD_TONE[form.method]">{{ form.method }} · {{ isWrite ? 'Escrita' : 'Leitura' }}</span>
          </div>

          <div v-if="current?.contractStatus && current.contractStatus !== 'ok'" class="tm-note warn"><i class="pi pi-exclamation-triangle" aria-hidden="true" />
            <span><strong>Contrato {{ current.contractStatus === 'changed' ? 'alterado' : 'removido' }} no Swagger.</strong> Reimporte pela conexão para atualizar parâmetros/corpo, ou marque como revisado.
              <label class="check" style="margin:6px 0 0"><input v-model="form.acknowledgeContract" type="checkbox" /> <span>Revisei: manter como está</span></label></span></div>

          <div v-if="connection && !connection.enabled" class="tm-note warn"><i class="pi pi-exclamation-triangle" aria-hidden="true" />
            <span>A conexão <strong>{{ connection.name }}</strong> está desligada — chamadas reais falham até habilitá-la em Conexões.</span></div>
          <div v-if="connection && !connection.policy.ok" class="tm-note err"><i class="pi pi-shield" aria-hidden="true" />
            <span>Política de rede da conexão bloqueada: {{ connection.policy.message }}</span></div>
          <div v-if="isWrite && connection && !connection.allowWrites" class="tm-note warn"><i class="pi pi-shield" aria-hidden="true" />
            <span>Este método realiza <strong>escrita ({{ form.method }})</strong>, mas a conexão está em modo somente leitura. Libere escritas em Conexões antes de ativar no BPM.</span></div>

          <div class="g3">
            <div class="tm-field"><label for="w-key">Identificador *</label><input id="w-key" v-model="form.key" :disabled="!isNew" placeholder="Fornecedores.PorCnpj" /><div v-if="err('key')" class="tm-hint err">{{ err('key') }}</div></div>
            <div class="tm-field" style="grid-column: span 2"><label for="w-name">Nome *</label><input id="w-name" v-model="form.name" /><div v-if="err('name')" class="tm-hint err">{{ err('name') }}</div></div>
          </div>
          <div class="g3">
            <div class="tm-field"><label for="w-conn">Conexão</label><select id="w-conn" v-model="form.connectionId" :disabled="!isNew"><option v-for="c in connections" :key="c.id" :value="c.id">{{ c.name }}</option></select></div>
            <div class="tm-field"><label for="w-tag">Grupo (tag)</label><input id="w-tag" v-model="form.tag" placeholder="Fornecedores" /></div>
            <label class="check toggle"><input v-model="form.enabled" type="checkbox" /> <span>Endpoint disponível para uso</span></label>
          </div>
          <div class="g-url">
            <div class="tm-field"><label for="w-m">Método</label><select id="w-m" v-model="form.method" :disabled="!manual"><option v-for="m in ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']" :key="m">{{ m }}</option></select></div>
            <div class="tm-field"><label for="w-p">Caminho *</label><input id="w-p" v-model="form.path" :disabled="!manual" placeholder="/v1/Fornecedores/{CPF_CNPJ}" /><div v-if="err('path')" class="tm-hint err">{{ err('path') }}</div></div>
          </div>
          <p class="tm-hint" style="margin:-4px 0 10px">
            Base da conexão: <code>{{ connection?.baseUrl || '—' }}</code> · Parâmetros entre <code>{chaves}</code> viram entrada de caminho automaticamente.
            <template v-if="!manual"> · Contrato importado do Swagger (<code>{{ current?.operationId ?? '—' }}</code>).</template>
          </p>
          <div class="g3">
            <div class="tm-field"><label for="w-to">Tempo limite (s) — vazio = {{ connection?.timeoutSeconds ?? 15 }} s</label><input id="w-to" v-model.number="form.timeoutSeconds" type="number" min="2" max="120" /></div>
            <div class="tm-field" style="grid-column: span 2"><label for="w-d">Descrição</label><input id="w-d" v-model="form.description" /></div>
          </div>

          <details class="retry-box" :open="isWrite || hasRetryErrors">
            <summary><strong>Idempotência e repetição</strong> <span class="tm-muted">— {{ retryLabel }}</span></summary>
            <RetryPolicyFields v-model:header="form.idempotencyHeader" v-model:policy="form.retry" :method="form.method" :errors="errors" />
          </details>

          <div v-if="current?.warnings?.length" class="tm-note warn" style="margin-top:10px"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span><span v-for="w in current.warnings" :key="w" style="display:block">{{ w }}</span></span></div>
        </template>

        <!-- 2 · Entrada -->
        <template v-else-if="step === 1">
          <div class="head-line">
            <h2>Parâmetros de entrada</h2>
            <span class="tm-pill" :class="METHOD_TONE[form.method]">{{ form.method }}</span>
          </div>
          <table class="tm-table" style="min-width:0">
            <thead><tr><th>Identificador</th><th>Local</th><th>Tipo</th><th>Obrig.</th><th>Origem do valor</th><th>Valor constante</th><th /></tr></thead>
            <tbody>
              <tr v-for="(p, i) in form.params" :key="i">
                <td><input v-model="p.name" class="tm-input" :aria-label="`Identificador do parâmetro ${i + 1}`" /><div v-if="paramErr(i)" class="tm-hint err">{{ paramErr(i) }}</div></td>
                <td><select v-model="p.in" class="tm-select" :aria-label="`Local do parâmetro ${i + 1}`"><option value="path">PATH</option><option value="query">QUERY</option><option value="header">HEADER</option></select></td>
                <td><select v-model="p.type" class="tm-select" :aria-label="`Tipo do parâmetro ${i + 1}`"><option v-for="t in ['string', 'integer', 'number', 'boolean', 'date']" :key="t" :value="t">{{ t.toUpperCase() }}</option></select></td>
                <td style="text-align:center"><input v-model="p.required" type="checkbox" :disabled="p.in === 'path'" :aria-label="`Obrigatório ${i + 1}`" /></td>
                <td><select v-model="p.mode" class="tm-select" :aria-label="`Origem do valor ${i + 1}`"><option value="input">Entrada (BPM)</option><option value="constant" :disabled="credentialLike(p.name)">Constante</option></select></td>
                <td><input v-model="p.constant" class="tm-input" :disabled="p.mode !== 'constant'" :placeholder="credentialLike(p.name) ? 'credencial: use a conexão' : ''" :aria-label="`Valor constante ${i + 1}`" /></td>
                <td><button class="tm-link-btn" style="color:var(--red)" @click="form.params.splice(i, 1)">remover</button></td>
              </tr>
              <tr v-if="!form.params.length"><td colspan="7" class="tm-empty">Sem parâmetros de entrada.</td></tr>
            </tbody>
          </table>
          <div v-if="err('params')" class="tm-hint err">{{ err('params') }}</div>
          <button class="tm-btn small" style="margin-top:8px" @click="addParam"><i class="pi pi-plus" aria-hidden="true" /> Adicionar parâmetro</button>
          <p class="tm-hint" style="margin-top:10px">
            <i class="pi pi-shield" aria-hidden="true" /> Autenticação gerenciada pela conexão ({{ AUTH_LABEL[connection?.authType ?? 'none'] }}) — credenciais e tokens nunca entram como parâmetro constante.
          </p>
          <template v-if="current?.bodyFields?.length">
            <h2 style="margin-top:14px">Corpo da requisição (do Swagger)</h2>
            <p class="tm-hint" style="margin-top:0">O de/para dos campos do corpo é definido na aba <strong>Mapeamentos</strong>.</p>
            <div class="fields-ro"><span v-for="f in current.bodyFields" :key="f.path"><code>{{ f.path }}</code> {{ f.type }}{{ f.required ? '*' : '' }}</span></div>
          </template>
        </template>

        <!-- 3 · Saída e teste -->
        <template v-else>
          <h2>Parâmetros de saída</h2>
          <p class="tm-hint" style="margin-top:0">Defina a estrutura da resposta colando um exemplo JSON ou executando um teste no servidor (guarda apenas tipos/formatos, sem valores reais).</p>
          <div class="g3">
            <div class="tm-field"><label for="w-rp">Caminho do resultado (vazio = raiz)</label><input id="w-rp" v-model="form.resultPath" placeholder="data ou result.items" /><div v-if="err('resultPath')" class="tm-hint err">{{ err('resultPath') }}</div></div>
            <label class="check toggle" style="grid-column: span 2"><input v-model="form.responseIsList" type="checkbox" /> <span>A resposta é uma lista (usa o primeiro item nas consultas)</span></label>
          </div>
          <div class="out">
            <div>
              <div class="subtabs" role="tablist" aria-label="Como descobrir os campos de saída">
                <button type="button" role="tab" :aria-selected="outTab === 'sample'" :class="{ active: outTab === 'sample' }" @click="outTab = 'sample'">Exemplo JSON</button>
                <button type="button" role="tab" :aria-selected="outTab === 'test'" :class="{ active: outTab === 'test' }" @click="outTab = 'test'">Testar para preencher saída</button>
              </div>
              <div v-if="outTab === 'sample'" class="subpanel">
                <div class="tm-field"><label for="w-sample">Exemplo de resposta (JSON)</label><textarea id="w-sample" v-model="sample" spellcheck="false" placeholder='[{ "codigo": "F-1001", "nome": "...", "contato": { "email": "..." } }]' style="min-height:170px;font-family:ui-monospace,monospace;font-size:11px" /></div>
                <button class="tm-btn small" :disabled="!sample.trim()" @click="infer"><i class="pi pi-sparkles" aria-hidden="true" /> Inferir campos do exemplo</button>
              </div>
              <div v-else class="subpanel">
                <p class="tm-hint" style="margin:0 0 8px">Executa chamada real pelo servidor ({{ connection?.environment ?? '—' }}). A resposta volta mascarada.</p>
                <div v-for="p in inputParams" :key="p.in + p.name" class="tm-field" style="margin-bottom:6px"><label :for="`t-${p.name}`">{{ p.name }} <span class="tm-muted">({{ p.in }})</span></label><input :id="`t-${p.name}`" v-model="testInputs[p.name]" /></div>
                <template v-if="isWrite">
                  <div class="tm-field"><label for="t-body">Corpo (JSON)</label><textarea id="t-body" v-model="testBody" spellcheck="false" style="font-family:ui-monospace,monospace;font-size:11px" /></div>
                  <label class="check"><input v-model="confirmWrite" type="checkbox" /> <span>Entendo que este teste <strong>grava</strong> no sistema externo (bloqueado em produção).</span></label>
                </template>
                <button class="tm-btn small" :disabled="testing || isNew" @click="test"><i class="pi pi-play" aria-hidden="true" /> {{ testing ? 'Chamando...' : 'Testar endpoint' }}</button>
                <p v-if="isNew" class="tm-hint" style="margin:6px 0 0">Salve o endpoint antes de executar o teste no servidor.</p>
                <div v-if="testResult" class="tm-note" :class="testResult.ok ? '' : 'err'" style="margin-top:8px">
                  <span><strong>{{ testResult.ok ? `HTTP ${testResult.status}` : testResult.code }}</strong> · {{ testResult.durationMs }} ms<template v-if="testResult.message"> · {{ testResult.message }}</template>
                    <template v-if="testResult.explain"><br /><strong>O que fazer:</strong> {{ testResult.explain.action }}</template>
                    <template v-if="testResult.ok && testResult.inferred?.fields?.length"><br /><button class="tm-link-btn" @click="mergeFields(testResult.inferred.fields, testResult.inferred.isList)">Usar os {{ testResult.inferred.fields.length }} campo(s) desta resposta</button></template>
                  </span>
                </div>
                <pre v-if="testResult?.sample" class="sample">{{ JSON.stringify(testResult.sample, null, 2) }}</pre>
              </div>
            </div>
            <div>
              <table class="tm-table" style="min-width:0">
                <thead><tr><th>Caminho</th><th>Rótulo</th><th>Tipo</th><th>Sensível</th><th /></tr></thead>
                <tbody>
                  <tr v-for="(f, i) in form.responseFields" :key="f.path">
                    <td><code>{{ f.path }}</code><div v-if="f.hint" class="tm-hint">{{ f.hint }}</div></td>
                    <td><input v-model="f.label" class="tm-input" :aria-label="`Rótulo de ${f.path}`" /></td>
                    <td>{{ f.type }}</td>
                    <td style="text-align:center"><input v-model="f.sensitive" type="checkbox" :aria-label="`Sensível ${f.path}`" /></td>
                    <td><button class="tm-link-btn" style="color:var(--red)" @click="form.responseFields.splice(i, 1)">remover</button></td>
                  </tr>
                  <tr v-if="!form.responseFields.length"><td colspan="5" class="tm-empty">Sem campos de saída. Cole um exemplo ou teste o endpoint.</td></tr>
                </tbody>
              </table>
              <pre v-if="current?.responseSample" class="sample" title="Estrutura guardada (sem valores reais)">{{ JSON.stringify(current.responseSample, null, 2) }}</pre>
            </div>
          </div>

          <!-- Compatibilidade: mantém editável apenas publicações diretas (api:*) já existentes -->
          <div v-if="hasLegacyLookup && !isWrite" class="legacy-box">
            <div class="legacy-head">
              <strong>Publicação direta ativa (legado: <code>{{ current?.lookupSourceKey ?? `api:${form.key}` }}</code>)</strong>
              <span class="tm-hint">Usada em {{ current?.usedInForms ?? 0 }} formulário(s). Novas consultas devem ser criadas em <strong>Mapeamentos</strong>.</span>
            </div>
            <label class="check"><input v-model="form.lookup.expose" type="checkbox" /> <span>Manter publicação direta <code>{{ current?.lookupSourceKey ?? `api:${form.key}` }}</code> ativa</span></label>
            <template v-if="form.lookup.expose">
              <div class="g3">
                <div class="tm-field"><label for="l-label">Rótulo no editor</label><input id="l-label" v-model="form.lookup.label" :placeholder="form.name" /></div>
                <div class="tm-field"><label for="l-in">Parâmetro de entrada</label>
                  <select id="l-in" v-model="form.lookup.inputParam"><option value="">Selecione...</option><option v-for="p in inputParams" :key="p.name" :value="p.name">{{ p.name }} ({{ p.in }})</option></select>
                  <div v-if="err('lookup.inputParam')" class="tm-hint err">{{ err('lookup.inputParam') }}</div></div>
              </div>
              <div v-if="form.responseFields.length" class="fieldpick">
                <label v-for="f in form.responseFields" :key="f.path" class="check"><input v-model="form.lookup.fields" type="checkbox" :value="f.path" /> <span>{{ f.label }} <code>{{ f.path }}</code><span v-if="f.sensitive" class="tm-pill red" style="margin-left:4px">sensível</span></span></label>
              </div>
              <div v-if="err('lookup.fields')" class="tm-hint err">{{ err('lookup.fields') }}</div>
              <label v-if="sensitiveSelected.length" class="check" style="margin-top:6px"><input v-model="form.lookup.allowSensitive" type="checkbox" /> <span>Confirmo exibição de dados sensíveis ({{ sensitiveSelected.join(', ') }}).</span></label>
            </template>
          </div>

          <div v-else class="tm-note" style="margin-top:12px">
            <i class="pi pi-sitemap" aria-hidden="true" />
            <span>
              Para usar este endpoint em formulários (Consulta API ou CEP) ou em etapas automáticas do fluxo, use <strong>Salvar e mapear no BPM</strong> ou a aba <strong>Mapeamentos</strong>.
              <template v-if="current?.bindings?.length"> Vínculos atuais: {{ current.bindings.map((b) => `${b.operation}${b.enabled ? '' : ' (inativo)'}`).join(', ') }}.</template>
            </span>
          </div>
        </template>

        <div v-if="Object.keys(errors).length" class="tm-note err" style="margin-top:12px">
          <i class="pi pi-times-circle" aria-hidden="true" />
          <span><span v-for="(m, k) in errors" :key="k" style="display:block">{{ m[0] }}</span></span>
        </div>
      </div>
    </div>

    <template #footer>
      <button class="tm-btn" @click="emit('close')"><i class="pi pi-times" aria-hidden="true" /> Fechar</button>
      <span style="flex:1" />
      <button class="tm-btn" :disabled="step === 0" @click="step--"><i class="pi pi-angle-left" aria-hidden="true" /> Anterior</button>
      <button v-if="step < STEPS.length - 1" class="tm-btn" @click="step++">Próximo <i class="pi pi-angle-right" aria-hidden="true" /></button>
      <button class="tm-btn" :disabled="saving" @click="save(true)"><i class="pi pi-sitemap" aria-hidden="true" /> Salvar e mapear no BPM</button>
      <button class="tm-btn primary" :disabled="saving" @click="save(false)"><i class="pi pi-check" aria-hidden="true" /> {{ saving ? 'Salvando...' : 'Salvar' }}</button>
    </template>
  </Dialog>
</template>

<style scoped>
.wiz { display: grid; grid-template-columns: 185px minmax(0, 1fr); gap: 18px; min-height: 440px; }
.steps { display: flex; flex-direction: column; gap: 4px; border-right: 1px solid var(--line); padding-right: 12px; }
.step { display: flex; align-items: center; gap: 8px; padding: 8px; border: 0; border-radius: 8px; background: none; color: #7a8a99; font: inherit; font-size: 12px; font-weight: 650; text-align: left; cursor: pointer; }
.step .n { display: grid; place-items: center; width: 22px; height: 22px; border-radius: 50%; border: 1px solid #c9d3dc; font-size: 11px; }
.step.on { color: var(--brand-text); background: var(--brand-softer); }
.step.on .n { background: var(--brand); border-color: var(--brand); color: var(--on-brand); }
.step.done .n { border-color: var(--green); color: var(--green); }
.head-line { display: flex; align-items: center; gap: 8px; margin-bottom: 10px; }
.head-line h2 { margin: 0; }
.body h2 { margin: 0 0 10px; font-size: 14px; }
.g3 { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; align-items: end; }
.g-url { display: grid; grid-template-columns: 120px minmax(0, 1fr); gap: 10px; }
.check { display: flex; gap: 8px; align-items: flex-start; font-size: 12px; color: #43586a; margin-bottom: 8px; }
.check.toggle { align-self: center; }
.retry-box { margin-top: 8px; padding: 8px 12px; border: 1px solid var(--line); border-radius: 8px; background: #fbfcfd; font-size: 12px; }
.retry-box summary { cursor: pointer; color: #26384a; }
.out { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.2fr); gap: 14px; }
.subtabs { display: flex; gap: 4px; margin-bottom: 8px; border-bottom: 1px solid var(--line); padding-bottom: 6px; }
.subtabs button { border: 1px solid transparent; background: none; padding: 5px 10px; border-radius: 6px; font: inherit; font-size: 12px; font-weight: 600; color: #647687; cursor: pointer; }
.subtabs button.active { background: var(--brand-softer); color: var(--brand-text); border-color: color-mix(in srgb, var(--brand) 30%, #fff); }
.subpanel { padding-top: 2px; }
.sample { max-height: 200px; overflow: auto; margin: 8px 0 0; padding: 8px; background: #f6f8fa; border-radius: 6px; font-size: 10.5px; }
.fields-ro { display: flex; flex-wrap: wrap; gap: 6px 12px; font-size: 11px; color: #5d6f80; }
.legacy-box { margin-top: 12px; padding: 10px 12px; border: 1px solid #f0d9a0; border-radius: 8px; background: #fffbf0; }
.legacy-head { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 6px; align-items: baseline; margin-bottom: 8px; font-size: 12px; }
.fieldpick { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 2px 12px; max-height: 180px; overflow: auto; border: 1px solid var(--line); border-radius: 8px; padding: 8px; background: #fff; }
.err { color: var(--red); }
code { font-size: 11px; background: #eef2f5; padding: 1px 4px; border-radius: 4px; overflow-wrap: anywhere; }
@media (max-width: 760px) { .wiz { grid-template-columns: 1fr; } .steps { flex-direction: row; overflow-x: auto; border-right: 0; padding-right: 0; } .g3, .g-url, .out { grid-template-columns: 1fr; } }
</style>
