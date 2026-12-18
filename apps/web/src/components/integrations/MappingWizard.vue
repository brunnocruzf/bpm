<script setup lang="ts">
/**
 * Novo mapeamento (ou edição de mapeamento personalizado "map:<chave>"):
 * tela única enxuta com autopreenchimento inteligente a partir do endpoint escolhido.
 * - Tipo: consulta nos formulários (Consulta API e CEP) ou etapa automática do fluxo (Integração).
 * - Ao escolher um endpoint em um mapeamento novo, sugere nome, identificador, entrada obrigatória
 *   e campos de saída não sensíveis automaticamente.
 */
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import { api, ApiError } from '@/api/http'
import { useNotify } from '@/composables/notify'
import { useSession } from '@/stores/session'
import { endpointMatches } from './endpointSearch'
import { METHOD_TONE, type BindingOp, type Endpoint, type EndpointRow } from './types'

const props = defineProps<{ op: BindingOp | null; endpoints: EndpointRow[]; initialEndpointId?: string | null }>()
const emit = defineEmits<{ close: []; saved: [] }>()
const notify = useNotify()
const session = useSession()

type Kind = 'lookup' | 'task'
type Origin = '' | 'value' | 'field' | 'const'
interface OutRow { path: string; key: string; label: string; use: boolean; sensitive: boolean; manual: boolean }

const MAX_OUTPUTS = 30
const saving = ref(false)
const loadingDetail = ref(false)
const errors = ref<Record<string, string[]>>({})
const detail = ref<Endpoint | null>(null)
const endpointFilter = ref('')
const newBodyPath = ref('')
const newOutPath = ref('')

const isNew = computed(() => !props.op)
const initialEndpoint = props.op ? null : props.endpoints.find((e) => e.id === props.initialEndpointId) ?? null
const form = reactive({
  kind: (props.op ? (props.op.kind === 'task' ? 'task' : 'lookup') : (initialEndpoint && initialEndpoint.method !== 'GET' ? 'task' : 'lookup')) as Kind,
  label: props.op?.label ?? '',
  key: props.op ? props.op.operation.replace(/^map:/, '') : '',
  description: props.op?.description ?? '',
  endpointId: props.op?.binding?.endpointId ?? initialEndpoint?.id ?? '',
  enabled: props.op?.binding?.enabled ?? false,
  inputMap: { ...(props.op?.binding?.inputMap ?? {}) } as Record<string, string>,
  outputs: [] as OutRow[],
  extraTargets: [] as string[],
})
const labelTouched = ref(!isNew.value)
const keyTouched = ref(!isNew.value)

/** "Fornecedor por CNPJ" → "fornecedorPorCnpj"; "contato.email" → "contatoEmail" */
function camel(text: string, fallback: string, max: number) {
  const words = text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').split(/[^A-Za-z0-9]+/).filter(Boolean)
  let out = words.map((w, i) => (i === 0 ? w.charAt(0).toLowerCase() + w.slice(1) : w.charAt(0).toUpperCase() + w.slice(1).toLowerCase())).join('')
  if (!/^[A-Za-z]/.test(out)) out = fallback + out
  return out.slice(0, max)
}
watch(() => form.label, (label) => {
  if (!keyTouched.value) form.key = camel(label, 'mapeamento', 41)
})
watch(() => form.kind, () => {
  form.inputMap = {}
  if (form.kind === 'lookup' && detail.value && detail.value.method !== 'GET') {
    pickEndpoint('')
    return
  }
  if (isNew.value && detail.value) autoFillInputs(detail.value)
})

/** endpoints que este tipo aceita (consulta: só leitura) */
const allowed = computed(() => props.endpoints.filter((e) => (form.kind === 'lookup' ? e.method === 'GET' : true)))
const query = computed(() => endpointFilter.value.trim())
const matching = computed(() => allowed.value.filter((e) => endpointMatches(e, query.value)))
/** o endpoint já escolhido continua na lista mesmo que o filtro não o case */
const candidates = computed(() => {
  const picked = form.endpointId ? allowed.value.find((e) => e.id === form.endpointId) : undefined
  return picked && !matching.value.includes(picked) ? [picked, ...matching.value] : matching.value
})
/** a frase de status só acompanha o filtro quando a digitação para (leitor de tela não repete a cada tecla) */
const noteQuery = ref('')
let noteTimer: ReturnType<typeof setTimeout> | undefined
watch(query, (q) => {
  clearTimeout(noteTimer)
  if (!q) { noteQuery.value = ''; return }
  noteTimer = setTimeout(() => { noteQuery.value = q }, 400)
})
onBeforeUnmount(() => clearTimeout(noteTimer))
/** diz quantos aparecem e, quando nenhum aparece, por quê (inclusive endpoints de gravação que corresponderiam) */
const filterNote = computed<{ text: string; empty: boolean }>(() => {
  const q = noteQuery.value
  const lookup = form.kind === 'lookup'
  const kindWord = lookup ? ' de leitura' : ''
  if (!props.endpoints.length) return { empty: true, text: 'Nenhum endpoint cadastrado. Importe o Swagger ou crie um na aba Endpoints.' }
  if (!allowed.value.length) return { empty: true, text: 'Nenhum endpoint de leitura (GET) cadastrado: consultas só aceitam leitura. Cadastre ou importe um na aba Endpoints.' }
  if (!q) return { empty: false, text: `${allowed.value.length} endpoint(s)${kindWord} disponíveis.` }
  const found = allowed.value.filter((e) => endpointMatches(e, q)).length
  if (found) return { empty: false, text: `${found} de ${allowed.value.length} endpoint(s)${kindWord}.` }
  const writes = lookup ? props.endpoints.filter((e) => e.method !== 'GET' && endpointMatches(e, q)).length : 0
  const extra = writes ? ` Há ${writes} endpoint(s) de gravação que correspondem, mas consultas só aceitam leitura (GET): use o tipo Etapa automática para vê-los.` : ''
  return { empty: true, text: `Nenhum endpoint${kindWord} encontrado para “${q}”.${extra}` }
})

function autoFillInputs(d: Endpoint, includeOptional = false) {
  const inputs = d.params.filter((p) => p.mode === 'input')
  if (form.kind === 'lookup') {
    if (inputs.length === 1) {
      form.inputMap[inputs[0].name] = 'input:value'
    } else {
      const req = inputs.filter((p) => p.required)
      if (req.length === 1) form.inputMap[req[0].name] = 'input:value'
    }
    return
  }
  for (const p of inputs) {
    if ((p.required || includeOptional) && !form.inputMap[p.name]) {
      form.inputMap[p.name] = 'input:' + camel(p.name, 'dado', 63)
    }
  }
  for (const f of d.bodyFields) {
    const key = `body:${f.path}`
    if ((f.required || includeOptional) && !form.inputMap[key]) {
      form.inputMap[key] = 'input:' + camel(f.path, 'dado', 63)
    }
  }
}

async function pickEndpoint(id: string, preserveExisting = false) {
  const changed = id !== form.endpointId
  form.endpointId = id
  if (changed && !preserveExisting) {
    form.inputMap = {}
    form.extraTargets = []
  }
  detail.value = null
  if (!id) {
    form.outputs = []
    return
  }
  loadingDetail.value = true
  try {
    const d = await api<Endpoint>(`/admin/integrations/endpoints/${id}`)
    detail.value = d
    if (isNew.value && !labelTouched.value && !form.label.trim()) {
      form.label = d.name
    }
    if (isNew.value && !preserveExisting) {
      autoFillInputs(d)
    }
    buildOutputs(isNew.value && !preserveExisting)
  } catch (err) {
    notify.error(err)
  } finally {
    loadingDetail.value = false
  }
}

// saída: campos de resposta do endpoint + caminhos já mapeados (preserva o que foi escolhido; em novo mapeamento, marca os não sensíveis)
function buildOutputs(autoSelectSafe = false) {
  const previous = form.outputs.length
    ? form.outputs.filter((o) => o.use).map(({ key, label, path }) => ({ key, label, path }))
    : Object.entries(props.op?.binding?.outputMap ?? {}).map(([key, path]) => ({ key, path, label: props.op?.outputs[key] ?? key }))
  const byPath = new Map(previous.map((o) => [o.path, o]))
  const usedKeys = new Set<string>()
  const uniqueKey = (base: string) => {
    let k = base
    let n = 2
    while (usedKeys.has(k)) {
      const suffix = String(n++)
      k = base.slice(0, 63 - suffix.length) + suffix
    }
    usedKeys.add(k)
    return k
  }
  let autoCount = 0
  const rows: OutRow[] = (detail.value?.responseFields ?? []).map((f) => {
    const was = byPath.get(f.path)
    const shouldUse = was ? true : (autoSelectSafe && !f.sensitive && autoCount < MAX_OUTPUTS)
    if (!was && shouldUse) autoCount++
    return {
      path: f.path,
      key: uniqueKey(was?.key ?? camel(f.path, 'campo', 63)),
      label: was?.label ?? f.label,
      use: shouldUse,
      sensitive: f.sensitive,
      manual: false,
    }
  })
  for (const was of previous) {
    if (!rows.some((r) => r.path === was.path)) {
      rows.push({ ...was, key: uniqueKey(was.key), use: true, sensitive: false, manual: true })
    }
  }
  form.outputs = rows
}

function selectSafeOutputs() {
  let count = 0
  for (const o of form.outputs) {
    o.use = !o.sensitive && count < MAX_OUTPUTS
    if (o.use) count++
  }
}
function clearOutputs() {
  for (const o of form.outputs) o.use = false
}

if (form.endpointId) {
  const keep = { ...form.inputMap }
  const editingExisting = !isNew.value
  pickEndpoint(form.endpointId, editingExisting).then(() => {
    if (editingExisting) {
      form.inputMap = keep
      form.extraTargets = Object.keys(keep).filter((t) => t.startsWith('body:') && !detail.value?.bodyFields.some((f) => `body:${f.path}` === t))
    }
  })
}

// ------------------------------------------------------------------ entrada
const WHERE: Record<string, string> = { path: 'no endereço', query: 'na consulta', header: 'no cabeçalho' }
const targets = computed(() => {
  const d = detail.value
  if (!d) return [] as { key: string; label: string; hint: string; required: boolean }[]
  return [
    ...d.params.filter((p) => p.mode === 'input').map((p) => ({ key: p.name, label: p.name, hint: `${WHERE[p.in] ?? p.in}${p.required ? ' · obrigatório' : ''}`, required: p.required })),
    ...d.bodyFields.map((f) => ({ key: `body:${f.path}`, label: f.path, hint: `corpo · ${f.type}${f.required ? ' · obrigatório' : ''}`, required: !!f.required })),
    ...form.extraTargets.map((t) => ({ key: t, label: t.slice(5), hint: 'corpo · incluído manualmente', required: false })),
  ]
})
function originOf(target: string): Origin {
  const v = form.inputMap[target]
  if (v === undefined) return ''
  if (v.startsWith('const:')) return 'const'
  return form.kind === 'lookup' && v === 'input:value' ? 'value' : 'field'
}
function setOrigin(target: string, origin: Origin) {
  if (!origin) delete form.inputMap[target]
  else form.inputMap[target] = origin === 'value' ? 'input:value' : origin === 'const' ? 'const:' : 'input:' + camel(target.replace(/^body:/, ''), 'dado', 63)
}
function valueOf(target: string) {
  const v = form.inputMap[target] ?? ''
  return v.startsWith('const:') || v.startsWith('input:') ? v.slice(6) : ''
}
function setValue(target: string, value: string) {
  form.inputMap[target] = (originOf(target) === 'const' ? 'const:' : 'input:') + value
}
function addBodyTarget() {
  const path = newBodyPath.value.trim()
  if (path && /^[A-Za-z0-9_.[\]-]{1,200}$/.test(path) && !form.extraTargets.includes(`body:${path}`)) form.extraTargets.push(`body:${path}`)
  newBodyPath.value = ''
}
const credentialLike = (n: string) => /^(authorization|cookie|proxy-authorization|x-api-key|api-key|apikey)$|pass|senha|secret|token/i.test(n)
const typedValueMapped = computed(() => Object.values(form.inputMap).includes('input:value'))
const mappedInputsCount = computed(() => Object.values(form.inputMap).filter((v) => v !== '').length)

// ------------------------------------------------------------------ saída
function addOutput() {
  const path = newOutPath.value.trim()
  if (!path || !/^[A-Za-z0-9_.[\]$-]{1,200}$/.test(path)) return
  if (!form.outputs.some((o) => o.path === path)) form.outputs.push({ path, key: camel(path, 'campo', 63), label: path, use: true, sensitive: false, manual: true })
  newOutPath.value = ''
}
const usedOutputs = computed(() => form.outputs.filter((o) => o.use))
const selectedEndpoint = computed(() => props.endpoints.find((e) => e.id === form.endpointId) ?? null)
const isWriteEndpoint = computed(() => !!detail.value && detail.value.method !== 'GET')

async function save() {
  saving.value = true
  errors.value = {}
  try {
    const body = {
      key: form.key.trim(), kind: form.kind, label: form.label.trim(), description: form.description.trim() || null, endpointId: form.endpointId || null, enabled: form.enabled,
      inputMap: Object.fromEntries(Object.entries(form.inputMap).filter(([, v]) => v !== '')),
      outputs: usedOutputs.value.map(({ key, label, path }) => ({ key: key.trim(), label: label.trim(), path })),
    }
    if (isNew.value) await api('/admin/integrations/bindings', { method: 'POST', body })
    else await api(`/admin/integrations/bindings/${encodeURIComponent(props.op!.operation)}`, { method: 'PUT', body })
    notify.success(form.enabled ? 'Mapeamento salvo e ativo: já pode ser usado.' : 'Mapeamento salvo (inativo): ative-o quando estiver pronto.')
    await session.refreshMeta()
    emit('saved')
  } catch (err) {
    if (err instanceof ApiError) errors.value = err.errors
    notify.error(err)
  } finally {
    saving.value = false
  }
}
const err = (k: string) => errors.value[k]?.[0]
const outErr = (i: number) => {
  const idx = usedOutputs.value.indexOf(form.outputs[i])
  return idx >= 0 ? errors.value[`outputs.${idx}.key`]?.[0] ?? errors.value[`outputs.${idx}.path`]?.[0] : undefined
}
</script>

<template>
  <Dialog :visible="true" modal :header="isNew ? 'Novo mapeamento (ligação com o BPM)' : `Mapeamento — ${op?.label}`" :style="{ width: 'min(960px, 96vw)' }" @update:visible="(v) => !v && emit('close')">
    <div class="stack">
      <!-- 1 · Uso no BPM e Endpoint -->
      <section class="block">
        <h2>1. Uso no BPM e endpoint</h2>
        <div class="kinds" role="radiogroup" aria-label="Tipo do mapeamento">
          <label class="kind" :class="{ on: form.kind === 'lookup', locked: !isNew }">
            <input v-model="form.kind" type="radio" value="lookup" :disabled="!isNew" />
            <i class="pi pi-search" aria-hidden="true" />
            <span><strong>Consulta no formulário</strong><small>Preenche campos via <em>Consulta API</em> ou <em>CEP</em>. Somente endpoints GET.</small></span>
          </label>
          <label class="kind" :class="{ on: form.kind === 'task', locked: !isNew }">
            <input v-model="form.kind" type="radio" value="task" :disabled="!isNew" />
            <i class="pi pi-cog" aria-hidden="true" />
            <span><strong>Etapa automática do fluxo</strong><small>Executada na etapa <em>Integração</em> (leitura ou escrita).</small></span>
          </label>
        </div>
        <div v-if="err('kind')" class="tm-hint err">{{ err('kind') }}</div>

        <div class="g-ep">
          <div class="tm-field"><label for="m-ep-q">Filtrar endpoint</label><input id="m-ep-q" v-model="endpointFilter" placeholder="Nome, caminho, conexão ou grupo" aria-describedby="m-ep-note" autocomplete="off" /></div>
          <div class="tm-field"><label for="m-ep">Endpoint (contrato da API) *</label>
            <select id="m-ep" :value="form.endpointId" @change="pickEndpoint(($event.target as HTMLSelectElement).value)">
              <option value="">Selecione…</option>
              <option v-for="e in candidates" :key="e.id" :value="e.id">{{ e.method }} {{ e.path }} — {{ e.name }} ({{ e.connection.name }}){{ e.enabled ? '' : ' · desabilitado' }}</option>
            </select>
            <div v-if="err('endpointId')" class="tm-hint err">{{ err('endpointId') }}</div></div>
          <div id="m-ep-note" class="ep-note" aria-live="polite" aria-atomic="true">
            <div v-if="filterNote.empty" class="tm-note warn"><i class="pi pi-info-circle" aria-hidden="true" /><span>{{ filterNote.text }}</span></div>
            <div v-else class="tm-hint">{{ filterNote.text }}</div>
          </div>
        </div>
        <p v-if="loadingDetail" class="tm-hint" role="status">Carregando contrato do endpoint…</p>

        <template v-if="detail && selectedEndpoint">
          <div v-if="!detail.enabled || !selectedEndpoint.connection.enabled" class="tm-note warn"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>Endpoint ou conexão desligado: com o mapeamento ativo, a {{ form.kind === 'lookup' ? 'consulta' : 'etapa' }} vai falhar até ligá-los.</span></div>
          <div v-if="isWriteEndpoint && !selectedEndpoint.connection.allowWrites" class="tm-note warn"><i class="pi pi-shield" aria-hidden="true" /><span>Este endpoint <strong>grava</strong> no sistema externo e a conexão ainda está bloqueada para escritas (libere na aba <em>Conexões</em>).</span></div>
          <div v-if="!detail.responseFields.length" class="tm-note warn"><i class="pi pi-info-circle" aria-hidden="true" /><span>Este endpoint ainda não tem campos de saída cadastrados. Defina-os em <em>Endpoints → Saída e teste</em> ou adicione os caminhos manualmente abaixo.</span></div>
        </template>

        <div class="g2" style="margin-top:8px">
          <div class="tm-field"><label for="m-label">Nome da operação no BPM *</label><input id="m-label" v-model="form.label" maxlength="120" placeholder="Ex.: Fornecedor por CNPJ" @input="labelTouched = true" /><div v-if="err('label')" class="tm-hint err">{{ err('label') }}</div></div>
          <div class="tm-field"><label for="m-key">Identificador no BPM *</label><input id="m-key" v-model="form.key" :disabled="!isNew" maxlength="41" placeholder="fornecedorPorCnpj" @input="keyTouched = true" />
            <div class="tm-hint">Chave: <code>map:{{ form.key || '…' }}</code>{{ isNew ? ' (fixa após criar)' : '' }}</div>
            <div v-if="err('key')" class="tm-hint err">{{ err('key') }}</div></div>
        </div>
        <div class="tm-field" style="margin-bottom:0"><label for="m-desc">Descrição (opcional)</label><input id="m-desc" v-model="form.description" maxlength="400" placeholder="Para que serve esta operação no BPM" /></div>
      </section>

      <!-- 2 · De/para com o BPM -->
      <template v-if="detail">
        <section class="block">
          <div class="block-head">
            <div>
              <h2>2. Entrada — BPM → Endpoint <span class="tm-pill" :class="METHOD_TONE[detail.method]" style="margin-left:6px">{{ detail.method }}</span></h2>
              <p class="tm-hint" style="margin:2px 0 0">
                <template v-if="form.kind === 'lookup'">Indique qual parâmetro recebe o valor digitado no formulário.</template>
                <template v-else>Ligue cada parâmetro a um dado do processo ou a um valor fixo.</template>
              </p>
            </div>
            <button v-if="form.kind === 'task' && targets.length" type="button" class="tm-btn small" @click="detail && autoFillInputs(detail, true)">
              <i class="pi pi-sparkles" aria-hidden="true" /> Preencher chaves
            </button>
          </div>

          <table class="tm-table" style="min-width:0">
            <thead><tr><th>Parâmetro no endpoint</th><th>Origem no BPM</th><th>{{ form.kind === 'lookup' ? 'Valor fixo' : 'Chave do dado / valor fixo' }}</th></tr></thead>
            <tbody>
              <tr v-for="t in targets" :key="t.key">
                <td><code>{{ t.label }}</code><div class="tm-hint">{{ t.hint }}</div></td>
                <td>
                  <select class="tm-select" :value="originOf(t.key)" :aria-label="`Origem de ${t.label}`" @change="setOrigin(t.key, ($event.target as HTMLSelectElement).value as Origin)">
                    <option value="">— não enviar —</option>
                    <option v-if="form.kind === 'lookup'" value="value">Valor digitado no formulário</option>
                    <option v-else value="field">Dado do processo</option>
                    <option value="const" :disabled="credentialLike(t.label)">Valor fixo</option>
                  </select>
                </td>
                <td>
                  <input v-if="originOf(t.key) === 'const' || originOf(t.key) === 'field'" class="tm-input" :value="valueOf(t.key)" :aria-label="`Valor de ${t.label}`"
                    :placeholder="originOf(t.key) === 'field' ? 'ex.: numeroPedido' : 'valor fixo'" @input="setValue(t.key, ($event.target as HTMLInputElement).value)" />
                  <span v-else-if="t.required && !originOf(t.key)" class="tm-hint err">obrigatório</span>
                </td>
              </tr>
              <tr v-if="!targets.length"><td colspan="3" class="tm-empty">Este endpoint não recebe parâmetros.</td></tr>
            </tbody>
          </table>
          <div v-if="isWriteEndpoint" class="addbody">
            <input v-model="newBodyPath" class="tm-input" placeholder="campo do corpo não documentado (ex.: lines[].itemId)" aria-label="Novo campo do corpo" @keyup.enter="addBodyTarget" />
            <button type="button" class="tm-btn small" @click="addBodyTarget"><i class="pi pi-plus" aria-hidden="true" /> Adicionar</button>
          </div>
          <div v-if="form.kind === 'lookup' && !typedValueMapped" class="tm-note warn"><i class="pi pi-info-circle" aria-hidden="true" /><span>Escolha qual parâmetro recebe o valor digitado para que a consulta funcione.</span></div>
          <div v-if="errors.inputMap" class="tm-hint err">{{ errors.inputMap.join(' ') }}</div>
        </section>

        <section class="block">
          <div class="block-head">
            <div>
              <h2>3. Saída — Endpoint → BPM</h2>
              <p class="tm-hint" style="margin:2px 0 0">
                <template v-if="form.kind === 'lookup'">Marque os campos que poderão preencher o formulário ({{ usedOutputs.length }} selecionado(s)).</template>
                <template v-else>Marque os dados gravados no contexto do processo ({{ usedOutputs.length }} selecionado(s)).</template>
              </p>
            </div>
            <div v-if="form.outputs.length" class="quick-actions">
              <button type="button" class="tm-link-btn" @click="selectSafeOutputs">Marcar não sensíveis</button>
              <span class="tm-muted">·</span>
              <button type="button" class="tm-link-btn" @click="clearOutputs">Limpar</button>
            </div>
          </div>

          <table class="tm-table" style="min-width:0">
            <thead><tr><th style="width:52px">Usar</th><th>Caminho na resposta</th><th>Chave no BPM</th><th>Rótulo</th></tr></thead>
            <tbody>
              <tr v-for="(o, i) in form.outputs" :key="o.path">
                <td style="text-align:center"><input v-model="o.use" type="checkbox" :aria-label="`Usar ${o.path}`" /></td>
                <td><code>{{ o.path }}</code><span v-if="o.sensitive" class="tm-pill red" style="margin-left:4px">sensível</span><span v-if="o.manual" class="tm-hint"> · manual</span></td>
                <td><input v-model="o.key" class="tm-input" :disabled="!o.use" :aria-label="`Chave de ${o.path}`" /><div v-if="o.use && outErr(i)" class="tm-hint err">{{ outErr(i) }}</div></td>
                <td><input v-model="o.label" class="tm-input" :disabled="!o.use" :aria-label="`Rótulo de ${o.path}`" /></td>
              </tr>
              <tr v-if="!form.outputs.length"><td colspan="4" class="tm-empty">Sem campos de saída cadastrados no endpoint. Digite abaixo os caminhos desejados.</td></tr>
            </tbody>
          </table>
          <div class="addbody">
            <input v-model="newOutPath" class="tm-input" placeholder="caminho na resposta (ex.: nome ou contato.email)" aria-label="Novo caminho de saída" @keyup.enter="addOutput" />
            <button type="button" class="tm-btn small" @click="addOutput"><i class="pi pi-plus" aria-hidden="true" /> Adicionar campo</button>
          </div>
          <div v-if="err('outputs')" class="tm-hint err">{{ err('outputs') }}</div>
        </section>
      </template>

      <!-- Ativação (sem etapa Resumo redundante) -->
      <div class="activate">
        <label class="check">
          <input v-model="form.enabled" type="checkbox" />
          <span>
            <strong>Usar este endpoint na operação do BPM (ativar)</strong>
            <span class="tm-hint" style="display:block;margin-top:2px">
              {{ mappedInputsCount }} entrada(s) · {{ usedOutputs.length }} saída(s) ·
              {{ form.kind === 'lookup' ? 'disponível em Consulta API e CEP' : 'disponível na etapa Integração' }}.
              Inativo, não executa chamadas (não há dados simulados).
            </span>
          </span>
        </label>
      </div>

      <div v-if="Object.keys(errors).length" class="tm-note err">
        <i class="pi pi-times-circle" aria-hidden="true" />
        <span><span v-for="(m, k) in errors" :key="k" style="display:block">{{ m[0] }}</span></span>
      </div>
    </div>

    <template #footer>
      <button class="tm-btn" @click="emit('close')"><i class="pi pi-times" aria-hidden="true" /> Fechar</button>
      <span style="flex:1" />
      <button class="tm-btn primary" :disabled="saving" @click="save"><i class="pi pi-check" aria-hidden="true" /> {{ saving ? 'Salvando...' : 'Salvar' }}</button>
    </template>
  </Dialog>
</template>

<style scoped>
.stack { display: flex; flex-direction: column; gap: 14px; }
.block { padding: 12px 14px; border: 1px solid var(--line); border-radius: 10px; background: #fff; }
.block h2 { margin: 0 0 8px; font-size: 13.5px; color: #26384a; }
.block-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; margin-bottom: 8px; }
.block-head h2 { margin: 0; }
.quick-actions { display: flex; align-items: center; gap: 6px; font-size: 12px; white-space: nowrap; }
.kinds { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-bottom: 12px; }
.kind { display: grid; grid-template-columns: auto auto minmax(0, 1fr); gap: 8px; align-items: start; padding: 10px 12px; border: 1px solid var(--line-strong, #d5dde6); border-radius: 8px; cursor: pointer; font-size: 12px; color: #43586a; }
.kind > i { font-size: 16px; color: #6c7f91; margin-top: 2px; }
.kind strong { display: block; color: #26384a; font-size: 12.5px; margin-bottom: 2px; }
.kind small { display: block; line-height: 1.4; }
.kind.on { border-color: var(--brand); background: var(--brand-softer); }
.kind.on > i { color: var(--brand-text); }
.kind.locked { cursor: default; }
.kind.locked:not(.on) { opacity: .55; }
.g2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
.ep-note { grid-column: 1 / -1; }
.ep-note .tm-note { margin-top: 0; }
.g-ep { display: grid; grid-template-columns: minmax(180px, .6fr) minmax(0, 1.4fr); gap: 10px; }
.addbody { display: flex; gap: 6px; margin-top: 8px; }
.addbody .tm-input { flex: 1; }
.check { display: flex; gap: 8px; align-items: flex-start; font-size: 12px; color: #43586a; }
.activate { padding: 10px 14px; border: 1px solid var(--line); border-radius: 10px; background: #fbfcfd; }
.err { color: var(--red); }
code { font-size: 11px; background: #eef2f5; padding: 1px 4px; border-radius: 4px; overflow-wrap: anywhere; }
@media (max-width: 720px) { .kinds, .g2, .g-ep { grid-template-columns: 1fr; } }
</style>
