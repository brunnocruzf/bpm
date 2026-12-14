<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { api, errorMessage } from '@/api/http'
import { useNotify } from '@/composables/notify'
import type {
  DecisionTableDetail,
  DecisionColumnType,
  DecisionTableInputColumn,
  DecisionTableOutputColumn,
  DecisionTableRow,
  DecisionTableDefaultRow,
  DecisionTableTestResult,
  DecisionTablePublishDiff,
  DecisionTableUsage,
} from '@/components/decision/types'
import DecisionTablePublishDialog from '@/components/decision/DecisionTablePublishDialog.vue'

const props = defineProps<{ id: string }>()
const router = useRouter()
const notify = useNotify()

const isNew = computed(() => props.id === 'new')
const loading = ref(true)
const busy = ref(false)

const tableId = ref(props.id)
const name = ref('')
const description = ref('')
const publishedVersion = ref<number | null>(null)
const draftVersion = ref<number | null>(null)
const hasDraft = ref(false)
const versions = ref<number[]>([])
const usedIn = ref<DecisionTableUsage[]>([])

// Tabela nova nasce vazia: sem colunas, sem linhas e só a linha padrão (obrigatória) em branco.
const inputs = ref<DecisionTableInputColumn[]>([])
const output = ref<DecisionTableOutputColumn>({ key: 'resultado', label: '', type: 'string' })
const rows = ref<DecisionTableRow[]>([])
const defaultRow = ref<DecisionTableDefaultRow>({ result: '' })

const COLUMN_TYPES: { value: DecisionColumnType; label: string }[] = [
  { value: 'string', label: 'Texto' },
  { value: 'number', label: 'Número' },
  { value: 'currency', label: 'Valor em R$' },
  { value: 'boolean', label: 'Sim ou não' },
  { value: 'date', label: 'Data' },
]

// Testar
const testInputs = reactive<Record<string, string>>({})
const testing = ref(false)
const testResult = ref<DecisionTableTestResult | null>(null)

// Publicar
const showPublish = ref(false)
const publishDiff = ref<DecisionTablePublishDiff | null>(null)
const publishing = ref(false)

function snapshot(): string {
  return JSON.stringify({
    name: name.value,
    description: description.value,
    inputs: inputs.value,
    output: output.value,
    rows: rows.value,
    defaultRow: defaultRow.value,
  })
}
const saved = ref(snapshot())
const dirty = computed(() => snapshot() !== saved.value)

const testHint = computed(() => {
  if (isNew.value) return 'Salve o rascunho para testar.'
  if (!inputs.value.length) return 'Adicione ao menos uma entrada para testar.'
  return ''
})
const canTest = computed(() => !testHint.value && !testing.value && !busy.value)

function slug(text: string): string {
  return text
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
}

function applyDetail(res: DecisionTableDetail) {
  tableId.value = res.id
  name.value = res.name
  description.value = res.description ?? ''
  publishedVersion.value = res.publishedVersion
  draftVersion.value = res.draftVersion
  hasDraft.value = res.hasDraft
  versions.value = res.versions ?? []
  usedIn.value = res.usedIn ?? []

  const source = res.draft ?? res.published ?? res
  inputs.value = JSON.parse(JSON.stringify(source.inputs ?? []))
  output.value = JSON.parse(JSON.stringify(source.output ?? { key: 'resultado', label: '', type: 'string' }))
  rows.value = JSON.parse(JSON.stringify(source.rows ?? []))
  defaultRow.value = JSON.parse(JSON.stringify(source.defaultRow ?? { result: '' }))
  saved.value = snapshot()
}

async function load(id: string = props.id) {
  if (id === 'new') {
    loading.value = false
    return
  }
  loading.value = true
  try {
    applyDetail(await api<DecisionTableDetail>(`/admin/decision-tables/${id}`))
  } catch (e) {
    notify.error(errorMessage(e), 'Não foi possível carregar a tabela')
  } finally {
    loading.value = false
  }
}

/** Grava o rascunho no servidor. Devolve false se a API recusou (o erro já foi mostrado). */
async function persistDraft(): Promise<boolean> {
  const body = {
    name: name.value,
    description: description.value || null,
    inputs: inputs.value,
    output: output.value,
    rows: rows.value,
    defaultRow: defaultRow.value,
  }
  try {
    if (isNew.value) {
      const created = await api<{ id: string }>('/admin/decision-tables', { method: 'POST', body })
      await load(created.id)
      await router.replace({ name: 'admin-decision-table-detail', params: { id: created.id } })
    } else {
      await api(`/admin/decision-tables/${tableId.value}/draft`, { method: 'PUT', body })
      await load(tableId.value)
    }
    return true
  } catch (e) {
    notify.error(errorMessage(e), 'Não foi possível salvar')
    return false
  }
}

async function saveDraft() {
  busy.value = true
  try {
    if (await persistDraft()) notify.success('Rascunho salvo.')
  } finally {
    busy.value = false
  }
}

function addInput() {
  inputs.value.push({ key: `entrada_${inputs.value.length + 1}`, label: '', type: 'string' })
}

function removeInput(idx: number) {
  const [gone] = inputs.value.splice(idx, 1)
  if (!gone) return
  for (const r of rows.value) delete r.conditions[gone.key]
  delete testInputs[gone.key]
}

/** A chave da coluna acompanha o rótulo enquanto a tabela ainda não foi salva. */
function syncKey(inp: DecisionTableInputColumn) {
  if (!isNew.value) return
  const wanted = slug(inp.label)
  if (!wanted || wanted === inp.key || inputs.value.some((o) => o !== inp && o.key === wanted)) return
  for (const r of rows.value) {
    if (inp.key in r.conditions) {
      r.conditions[wanted] = r.conditions[inp.key]
      delete r.conditions[inp.key]
    }
  }
  if (inp.key in testInputs) {
    testInputs[wanted] = testInputs[inp.key]
    delete testInputs[inp.key]
  }
  inp.key = wanted
}

function addRow() {
  const emptyConds: Record<string, string | null> = {}
  inputs.value.forEach((i) => { emptyConds[i.key] = null })
  rows.value.push({ conditions: emptyConds, result: '' })
}

function removeRow(idx: number) {
  rows.value.splice(idx, 1)
}

function typedValue(col: DecisionTableInputColumn, raw: string): string | number | boolean {
  const text = raw.trim()
  if (col.type === 'number' || col.type === 'currency') {
    const n = Number(text.replace(/\./g, '').replace(',', '.'))
    return Number.isFinite(n) ? n : text
  }
  if (col.type === 'boolean') return ['sim', 'true', '1'].includes(text.toLowerCase())
  return text
}

async function runTest() {
  if (!canTest.value) return
  testing.value = true
  testResult.value = null
  try {
    // A API testa o rascunho gravado; com edição pendente, grava antes para o teste valer para o que está na tela.
    if (dirty.value) {
      busy.value = true
      const ok = await persistDraft()
      busy.value = false
      if (!ok) return
    }
    const entered: Record<string, string | number | boolean> = {}
    for (const col of inputs.value) {
      const raw = testInputs[col.key]
      if (raw !== undefined && raw.trim() !== '') entered[col.key] = typedValue(col, raw)
    }
    testResult.value = await api<DecisionTableTestResult>(`/admin/decision-tables/${tableId.value}/test`, {
      method: 'POST',
      body: { inputs: entered, useDraft: true },
    })
  } catch (e) {
    notify.error(errorMessage(e), 'Falha ao testar tabela')
  } finally {
    testing.value = false
  }
}

async function openPublish() {
  publishing.value = true
  try {
    if (dirty.value) {
      busy.value = true
      const ok = await persistDraft()
      busy.value = false
      if (!ok) return
    }
    publishDiff.value = await api<DecisionTablePublishDiff>(`/admin/decision-tables/${tableId.value}/publish-diff`)
    showPublish.value = true
  } catch (e) {
    publishDiff.value = null
    showPublish.value = false
    notify.error(errorMessage(e), 'Não foi possível preparar a publicação')
  } finally {
    publishing.value = false
  }
}

async function confirmPublish() {
  busy.value = true
  try {
    await api(`/admin/decision-tables/${tableId.value}/publish`, { method: 'POST' })
    notify.success('Versão publicada.')
    showPublish.value = false
    await load(tableId.value)
  } catch (e) {
    notify.error(errorMessage(e), 'Não foi possível publicar')
  } finally {
    busy.value = false
  }
}

onMounted(() => {
  void load()
})
</script>

<template>
  <div class="tm-page">
    <div class="tm-crumbs">
      <RouterLink :to="{ name: 'admin-decision-tables' }">Regras de decisão</RouterLink>
      <span class="sep">›</span>
      <span>{{ name || 'Nova regra' }}</span>
    </div>

    <div class="tm-heading">
      <div>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
          <h1>{{ name || 'Nova regra de decisão' }}</h1>
          <span v-if="draftVersion" class="tm-pill amber">✎ Rascunho v{{ draftVersion }}</span>
          <span v-if="publishedVersion" class="tm-pill green">Publicada: v{{ publishedVersion }}</span>
          <span v-if="dirty" class="tm-pill neutral">Alterações não salvas</span>
        </div>
        <p class="tm-subtitle">{{ description || 'Defina as entradas, a coluna de resultado e as linhas de decisão.' }}</p>
      </div>
      <div class="tm-actions">
        <button type="button" class="tm-btn" :disabled="busy || !dirty" @click="saveDraft">
          <i class="pi pi-save" aria-hidden="true" /> Salvar rascunho
        </button>
        <button type="button" class="tm-btn" :disabled="!canTest" :title="testHint || undefined" @click="runTest">
          <i class="pi pi-bolt" aria-hidden="true" /> Testar
        </button>
        <button
          type="button"
          class="tm-btn primary"
          :disabled="busy || publishing || isNew || (!hasDraft && !dirty)"
          @click="openPublish"
        >
          <i class="pi pi-send" aria-hidden="true" /> Publicar<template v-if="draftVersion"> v{{ draftVersion }}</template>
        </button>
      </div>
    </div>

    <div class="tm-grid-2">
      <div>
        <!-- IDENTIFICAÇÃO -->
        <section class="tm-panel">
          <div class="tm-panel-head">
            <div class="tm-panel-title">Identificação</div>
          </div>
          <div class="tm-panel-body">
            <div class="tm-field">
              <label for="dt-name">Nome da regra</label>
              <input id="dt-name" v-model="name" placeholder="Ex.: o que ela decide, em poucas palavras" />
            </div>
            <div class="tm-field">
              <label for="dt-desc">Descrição (opcional)</label>
              <input id="dt-desc" v-model="description" />
            </div>
          </div>
        </section>

        <!-- COLUNAS -->
        <section class="tm-panel" style="margin-top:14px">
          <div class="tm-panel-head">
            <div>
              <div class="tm-panel-title">Colunas</div>
              <div class="tm-panel-caption">O que a tabela recebe e o que devolve</div>
            </div>
            <button type="button" class="tm-btn small" @click="addInput">
              <i class="pi pi-plus" aria-hidden="true" /> Adicionar entrada
            </button>
          </div>
          <div class="tm-panel-body">
            <div v-if="!inputs.length" class="tm-muted" style="font-size:12px;margin-bottom:10px">
              Nenhuma entrada ainda. Adicione as informações que a regra recebe (por exemplo, um valor ou uma categoria).
            </div>
            <div class="o5-three">
              <div v-for="(inp, idx) in inputs" :key="inp.key" class="tm-field">
                <label :for="`dt-in-${idx}`">Entrada {{ idx + 1 }}</label>
                <div style="display:flex;gap:6px">
                  <input :id="`dt-in-${idx}`" v-model="inp.label" style="flex:1;min-width:0" @blur="syncKey(inp)" />
                  <button
                    type="button"
                    class="tm-btn icon small ghost danger"
                    title="Remover entrada"
                    aria-label="Remover entrada"
                    @click="removeInput(idx)"
                  >
                    <i class="pi pi-times" aria-hidden="true" />
                  </button>
                </div>
                <select v-model="inp.type" :aria-label="`Tipo da entrada ${idx + 1}`" style="margin-top:6px">
                  <option v-for="t in COLUMN_TYPES" :key="t.value" :value="t.value">{{ t.label }}</option>
                </select>
              </div>
              <div class="tm-field">
                <label for="dt-out">Resultado</label>
                <input id="dt-out" v-model="output.label" placeholder="O que a regra devolve" />
              </div>
            </div>
          </div>
        </section>

        <!-- LINHAS -->
        <section class="tm-panel" style="margin-top:14px">
          <div class="tm-panel-head">
            <div>
              <div class="tm-panel-title">Linhas</div>
              <div class="tm-panel-caption">Vale a primeira linha, de cima para baixo, em que todas as entradas casam</div>
            </div>
            <button type="button" class="tm-btn small" @click="addRow">
              <i class="pi pi-plus" aria-hidden="true" /> Adicionar linha
            </button>
          </div>
          <div class="tm-panel-body">
            <div class="tm-table-wrap">
              <table class="o5-dt">
                <thead>
                  <tr>
                    <th style="width:36px">#</th>
                    <th v-for="inp in inputs" :key="inp.key" class="in">{{ inp.label }}</th>
                    <th class="out">→ {{ output.label }}</th>
                    <th style="width:36px"></th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="(r, idx) in rows"
                    :key="r.id || idx"
                    :class="{
                      hit: testResult?.matchedRowId ? testResult.matchedRowId === r.id : testResult?.matchedRow === idx + 1,
                      'also-hit': testResult?.alsoMatchedRowIds ? testResult.alsoMatchedRowIds.includes(r.id ?? '') : !!testResult?.alsoMatchedRows?.includes(idx + 1),
                    }"
                  >
                    <td class="n">{{ idx + 1 }}</td>
                    <td v-for="inp in inputs" :key="inp.key">
                      <input
                        :value="r.conditions[inp.key] ?? ''"
                        placeholder="qualquer"
                        @input="r.conditions[inp.key] = ($event.target as HTMLInputElement).value || null"
                      />
                    </td>
                    <td>
                      <input v-model="r.result" />
                    </td>
                    <td class="n o5-dtrow-x">
                      <button
                        type="button"
                        class="tm-btn icon small ghost danger"
                        title="Remover linha"
                        aria-label="Remover linha"
                        @click="removeRow(idx)"
                      >
                        <i class="pi pi-times" aria-hidden="true" />
                      </button>
                    </td>
                  </tr>

                  <!-- LINHA PADRÃO ~ -->
                  <tr class="def" :class="{ hit: testResult?.matchedRow === 'default' }">
                    <td class="n">~</td>
                    <td v-for="inp in inputs" :key="inp.key">
                      <span class="o5-any">nenhuma linha casou</span>
                    </td>
                    <td>
                      <input v-model="defaultRow.result" placeholder="Valor padrão" />
                    </td>
                    <td class="n o5-dtrow-x"></td>
                  </tr>
                </tbody>
              </table>
            </div>

            <div class="tm-muted" style="margin-top:8px;font-size:12px">
              A linha ~ é obrigatória: vale quando nenhuma das outras casa. Condições aceitam =, !=, &lt;, &lt;=, &gt;, &gt;=, "e" e "ou".
            </div>
          </div>
        </section>
      </div>

      <aside>
        <!-- TESTAR -->
        <section class="tm-panel">
          <div class="tm-panel-head">
            <div>
              <div class="tm-panel-title">Testar a tabela</div>
              <div class="tm-panel-caption">Informe valores e veja o resultado</div>
            </div>
          </div>
          <div class="tm-panel-body">
            <div v-for="(inp, idx) in inputs" :key="inp.key" class="tm-field">
              <label :for="`dt-test-${idx}`">{{ inp.label || `Entrada ${idx + 1}` }}</label>
              <input :id="`dt-test-${idx}`" v-model="testInputs[inp.key]" />
            </div>
            <div v-if="!inputs.length" class="tm-muted" style="font-size:12px;margin-bottom:8px">
              As entradas do teste aparecem aqui quando a tabela tiver colunas.
            </div>
            <button type="button" class="tm-btn primary" :disabled="!canTest" @click="runTest">
              <i class="pi pi-bolt" aria-hidden="true" /> Testar
            </button>
            <div v-if="testHint" class="tm-hint" style="margin-top:6px">{{ testHint }}</div>

            <div v-if="testResult" class="o5-result" style="margin-top:12px">
              <div class="tm-muted">Resultado</div>
              <b>{{ testResult.result }}</b>
              <div class="tm-muted" style="margin-top:4px">{{ testResult.message }}</div>
            </div>
          </div>
        </section>

        <!-- USADA EM -->
        <section class="tm-panel" style="margin-top:14px">
          <div class="tm-panel-head">
            <div class="tm-panel-title">Usada em</div>
          </div>
          <div class="tm-panel-body">
            <div v-if="usedIn.length" class="o5-where">
              <div v-for="u in usedIn" :key="u.flowKey + u.stageKey" class="o5-wi">
                <i class="pi pi-sitemap" aria-hidden="true" />
                <span>
                  {{ u.flowName }}<br />
                  <small class="tm-muted">{{ u.stageType === 'exclusive_gateway' ? 'decisão' : 'etapa' }} «{{ u.stageName }}»</small>
                </span>
              </div>
            </div>
            <div v-else class="tm-muted" style="font-size:12px">
              Esta regra ainda não é usada em nenhum fluxo.
            </div>
          </div>
        </section>

        <!-- VERSÕES -->
        <section class="tm-panel" style="margin-top:14px">
          <div class="tm-panel-head">
            <div class="tm-panel-title">Versões</div>
          </div>
          <div class="tm-panel-body">
            <div class="o5-ver" style="display:flex;flex-direction:row;flex-wrap:wrap;gap:6px">
              <span v-if="draftVersion" class="tm-pill amber">v{{ draftVersion }} rascunho</span>
              <span v-if="publishedVersion" class="tm-pill green">v{{ publishedVersion }} publicada</span>
              <template v-for="v in versions" :key="v">
                <span v-if="v !== publishedVersion && v !== draftVersion" class="tm-pill neutral">v{{ v }}</span>
              </template>
            </div>
          </div>
        </section>
      </aside>
    </div>

    <!-- DIÁLOGO DE PUBLICAÇÃO -->
    <DecisionTablePublishDialog
      v-if="publishDiff"
      v-model:visible="showPublish"
      :from-version="publishDiff.fromVersion"
      :to-version="publishDiff.toVersion"
      :changes="publishDiff.changes"
      :used-in-flows-count="publishDiff.usedInFlowsCount"
      :used-in-flows-notice="publishDiff.usedInFlowsNotice"
      :is-valid="publishDiff.isValid"
      :validation-message="publishDiff.validationMessage"
      :problems="publishDiff.problems"
      :warnings="publishDiff.warnings"
      :busy="busy"
      @confirm="confirmPublish"
    />
  </div>
</template>

<style scoped>
@import '@/components/decision/decisionTable.css';
</style>
