<script setup lang="ts">
/**
 * Bloco "Preencher campos com o resultado" da Consulta API (aba Exibição do construtor): uma linha por dado da
 * consulta, com o campo do formulário que o recebe. Montado pelo componente `tmsafillmap` (fillMapField.ts); as
 * regras e os textos de erro estão em fillmap.ts. O JSON gravado continua `fillMap: [{ from, to }]`.
 */
import { computed, nextTick, reactive, ref, useId, watch } from 'vue'
import type { FieldInfo } from './conditions'
import {
  MAX_FILL, addAll, isServerOnly, isServerTarget, readRows, suggestServerKey, summarizeFill, validateFill, validateKey, writeRows,
  type FillRow, type SourceField,
} from './fillmap'

const props = defineProps<{ modelValue: unknown; sources: SourceField[]; fields: FieldInfo[]; system: string }>()
const emit = defineEmits<{ change: [rows: FillRow[], problems: number] }>()

const SERVER = '__server__'
const uid = useId()
const rows = reactive<FillRow[]>(readRows(props.modelValue))
// linhas que a pessoa já mexeu (ou que vieram gravadas): só nelas o erro aparece na própria linha
const touched = reactive<boolean[]>(rows.map(() => true))
const touch = (i: number) => { touched[i] = true }
const rename = reactive<{ row: number; draft: string; error: string | null }>({ row: -1, draft: '', error: null })
const rowsEl = ref<HTMLElement>()

const problems = computed(() => validateFill(rows, props.sources, props.fields))
const shown = (i: number) => (touched[i] ? problems.value.filter((p) => p.row === i) : [])
const problemOf = (i: number, part: string) => shown(i).find((p) => p.part === part)
const count = computed(() => rows.length)
// "pontos a corrigir" são linhas com erro, não a soma dos erros
const badRows = computed(() => new Set(problems.value.map((p) => p.row)).size)
const atLimit = computed(() => count.value >= MAX_FILL)
const summary = computed(() => (problems.value.length ? [] : summarizeFill(rows, props.sources, props.fields)))
const dadoOf = (r: FillRow) => props.sources.find((s) => s.key === r.from)
const fieldOf = (r: FillRow) => props.fields.find((f) => f.key === r.to)
const serverTarget = (r: FillRow) => isServerTarget(r, props.sources, props.fields)
const goneTarget = (r: FillRow) => !!r.to && !fieldOf(r) && !serverTarget(r)
// a nota de "só no servidor" aparece uma vez por bloco, sob a primeira linha desse tipo
const firstServerRow = computed(() => rows.findIndex((r) => serverTarget(r)))
const destValue = (r: FillRow) => (serverTarget(r) ? SERVER : r.to)
const editable = (r: FillRow) => { const f = fieldOf(r); return !!f && !f.readOnly }
const describedBy = (i: number, part: string) => (problemOf(i, part) ? `${uid}-err-${i}` : undefined)

let lastEmitted = ''
function publish() {
  const out = writeRows(rows)
  lastEmitted = JSON.stringify(out)
  emit('change', out, problems.value.length)
}
watch(() => JSON.stringify(rows), publish, { immediate: true })
// a fonte (ou os campos do formulário) mudou em outra aba: os erros mudam sem mudar as linhas
watch(() => [props.sources, props.fields], publish)
// o Form.io entrega o valor do componente depois de montá-lo: o bloco acompanha, sem refazer o que ele mesmo publicou
watch(() => props.modelValue, (value) => {
  if (JSON.stringify(writeRows(readRows(value))) === lastEmitted) return
  rows.splice(0, rows.length, ...readRows(value))
  touched.splice(0, touched.length, ...rows.map(() => true))
})

async function focusRow(i: number, part: 'from' | 'to') {
  await nextTick()
  rowsEl.value?.querySelectorAll<HTMLElement>('.fm-row')[i]?.querySelector<HTMLElement>(`[data-part="${part}"]`)?.focus()
}

function addRow() {
  if (atLimit.value) return
  rows.push({ from: '', to: '' })
  touched.push(false)
  void focusRow(rows.length - 1, 'from')
}

function addEvery() {
  const next = addAll(rows, props.sources, props.fields)
  for (let i = rows.length; i < next.length; i++) {
    rows.push(next[i])
    touched.push(false)
  }
}

function removeRow(i: number) {
  rows.splice(i, 1)
  touched.splice(i, 1)
  if (rename.row === i) rename.row = -1
  else if (rename.row > i) rename.row -= 1
}

function onFrom(i: number, key: string) {
  const row = rows[i]
  const wasServer = serverTarget(row)
  row.from = key
  touch(i)
  const dado = props.sources.find((s) => s.key === key)
  // um nome interno só vale para dado interno: de outro dado, o destino volta a ser escolhido
  if (wasServer && !isServerOnly(dado)) row.to = ''
}

function onTo(i: number, value: string) {
  const row = rows[i]
  touch(i)
  row.to = value === SERVER ? suggestServerKey(row.from, props.fields, rows.filter((_, k) => k !== i)) : value
}

function startRename(i: number) {
  Object.assign(rename, { row: i, draft: rows[i].to, error: null })
  void nextTick(() => rowsEl.value?.querySelector<HTMLInputElement>('.fm-rename input')?.focus())
}

function confirmRename() {
  if (rename.row < 0) return
  const error = validateKey(rename.draft, props.fields, rows, rename.row)
  if (error) { rename.error = error; return }
  rows[rename.row].to = rename.draft
  rename.row = -1
}

function cancelRename() {
  rename.row = -1
}

const addAllDisabled = computed(() => atLimit.value || !props.sources.some((s) => !rows.some((r) => r.from === s.key)))
</script>

<template>
  <section class="fm">
    <h3 class="fm-h">Preencher campos com o resultado</h3>
    <p class="fm-lead">Depois de consultar, o BPM copia cada dado abaixo para o campo escolhido. Quem preenche o formulário não precisa digitar de novo.</p>

    <div class="fm-box">
      <div v-if="count" class="fm-cols" aria-hidden="true"><span>Dado da consulta</span><span /><span>Preencher o campo</span><span /></div>
      <p v-else class="fm-empty">Nenhum dado será copiado. Adicione um dado para preencher outro campo quando a consulta encontrar o resultado.</p>

      <div ref="rowsEl">
        <div v-for="(row, i) in rows" :key="i" class="fm-wrap">
          <div class="fm-row">
            <select
              class="fm-in" :class="{ err: problemOf(i, 'from') }" data-part="from" :value="row.from" :aria-label="`Dado da consulta, linha ${i + 1}`"
              :aria-invalid="problemOf(i, 'from') ? 'true' : undefined" :aria-describedby="describedBy(i, 'from')" @change="onFrom(i, ($event.target as HTMLSelectElement).value)"
            >
              <option v-if="!dadoOf(row)" value="" disabled>Escolha o dado</option>
              <option v-for="s in sources" :key="s.key" :value="s.key">{{ s.label }}</option>
            </select>
            <span class="fm-arrow" aria-hidden="true">→</span>
            <select
              class="fm-in" :class="{ err: problemOf(i, 'to') && !problemOf(i, 'to')?.gone, gone: problemOf(i, 'to')?.gone }" data-part="to" :value="destValue(row)" :aria-label="`Campo a preencher, linha ${i + 1}`"
              :aria-invalid="problemOf(i, 'to') ? 'true' : undefined" :aria-describedby="describedBy(i, 'to')" @change="onTo(i, ($event.target as HTMLSelectElement).value)"
            >
              <option v-if="!row.to" value="" disabled>Escolha o campo</option>
              <option v-else-if="goneTarget(row)" :value="row.to">{{ row.to }} (removido)</option>
              <optgroup label="Campos deste formulário">
                <option v-for="f in fields" :key="f.key" :value="f.key">{{ f.label }} · {{ f.key }}</option>
              </optgroup>
              <optgroup v-if="isServerOnly(dadoOf(row))" label="Sem campo">
                <option :value="SERVER">Guardar só no servidor</option>
              </optgroup>
            </select>
            <button type="button" class="fm-rm" :aria-label="`Remover linha ${i + 1}: ${dadoOf(row)?.label ?? 'sem dado'}`" @click="removeRow(i)"><i class="pi pi-trash" aria-hidden="true" /></button>
          </div>

          <div v-if="serverTarget(row)" class="fm-srv">
            <template v-if="rename.row === i">
              <div class="fm-rename">
                <label :for="`${uid}-name-${i}`">Nome interno</label>
                <input
                  :id="`${uid}-name-${i}`" v-model="rename.draft" class="fm-in" :aria-invalid="rename.error ? 'true' : undefined" :aria-describedby="rename.error ? `${uid}-rn-${i}` : undefined"
                  @keydown.enter.prevent="confirmRename" @keydown.esc.stop.prevent="cancelRename" @blur="confirmRename"
                />
              </div>
              <p v-if="rename.error" :id="`${uid}-rn-${i}`" class="fm-note err"><i class="pi pi-exclamation-circle" aria-hidden="true" /><span>{{ rename.error }}</span></p>
            </template>
            <p v-else class="fm-note">
              <span class="fm-tag"><i class="pi pi-lock" aria-hidden="true" /> Só no servidor</span>
              <code>{{ row.to }}</code>
              <button type="button" class="fm-link" @click="startRename(i)">Mudar o nome interno</button>
            </p>
            <p v-if="i === firstServerRow" class="fm-note"><i class="pi pi-info-circle" aria-hidden="true" /><span>Não aparece no formulário. Serve para definir quem executa uma etapa: em Etapas, escolha "Campo do formulário" e este nome.</span></p>
          </div>

          <p v-else-if="editable(row) && !problemOf(i, 'to')" class="fm-note warn"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>Esse campo não é somente leitura: a pessoa pode alterar o que a consulta preencheu. Para impedir, marque “Somente leitura” nas opções desse campo, na seção Comportamento da aba Exibição.</span></p>

          <div v-if="shown(i).length" :id="`${uid}-err-${i}`">
            <p v-for="p in shown(i)" :key="p.part" class="fm-note" :class="p.gone ? 'warn' : 'err'"><i class="pi" :class="p.gone ? 'pi-exclamation-triangle' : 'pi-exclamation-circle'" aria-hidden="true" /><span>{{ p.message }}</span></p>
          </div>
        </div>
      </div>

      <div class="fm-foot">
        <button type="button" class="fm-link" :disabled="atLimit" @click="addRow"><i class="pi pi-plus" aria-hidden="true" /> Adicionar dado</button>
        <button type="button" class="fm-link" :disabled="addAllDisabled" @click="addEvery"><i class="pi pi-list" aria-hidden="true" /> Adicionar todos os dados da consulta</button>
        <span class="fm-count" aria-live="polite">{{ atLimit ? `${MAX_FILL} de ${MAX_FILL} dados. Para outro, remova um antes.` : `${count} de ${MAX_FILL} dados` }}</span>
      </div>
    </div>

    <p v-if="problems.length" class="fm-sum warn" role="status"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>Há {{ badRows }} {{ badRows === 1 ? 'ponto' : 'pontos' }} a corrigir. Enquanto houver erro, o preenchimento não é salvo e o campo continua como estava.</span></p>
    <p v-else-if="summary.length" class="fm-sum"><i class="pi pi-info-circle" aria-hidden="true" /><span><template v-for="(p, i) in summary" :key="i"><b v-if="p.strong">{{ p.text }}</b><template v-else>{{ p.text }}</template></template></span></p>
  </section>
</template>

<style scoped>
.fm { margin: 4px 0 22px; color: #283b4d; font-size: 12px; text-align: left; container-type: inline-size; }
.fm-h { margin: 0 0 4px; font-size: 13px; font-weight: 750; color: #1d2b3a; }
.fm-lead { margin: 0 0 12px; font-size: 12px; color: #526477; line-height: 1.5; max-width: 62ch; }
.fm-box { border: 1px solid var(--line); border-radius: 10px; background: #fff; }
.fm-cols, .fm-row { display: grid; grid-template-columns: minmax(0, 1.2fr) 22px minmax(0, 1fr) 34px; gap: 8px; align-items: center; }
.fm-cols { padding: 9px 12px; background: #fafcfd; border-bottom: 1px solid var(--line); border-radius: 10px 10px 0 0; font-size: 11px; font-weight: 700; color: #43566a; }
.fm-empty { margin: 0; padding: 14px 12px; color: #526477; line-height: 1.5; }
.fm-wrap { padding: 10px 12px; border-bottom: 1px solid #eef2f5; }
.fm-arrow { color: #6b7a8a; text-align: center; font-size: 13px; }
.fm-in { width: 100%; min-width: 0; height: 32px; border: 1px solid var(--line-strong); border-radius: 8px; padding: 0 10px; font: inherit; font-size: 13px; color: #1d2b3a; background: #fff; }
.fm-in.err { border-color: var(--red); box-shadow: inset 0 0 0 1px var(--red); }
.fm-in.gone { border-style: dashed; border-color: var(--amber); background: var(--amber-soft); color: #7d5418; }
.fm-in:focus, .fm-in:focus-visible { outline: none; border-color: var(--focus-ring); box-shadow: 0 0 0 3px var(--brand-line); }
.fm-rm:focus-visible, .fm-link:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 2px; }
.fm-rm { width: 32px; height: 32px; border: 0; border-radius: 8px; background: transparent; color: #4d5f71; display: grid; place-items: center; cursor: pointer; font-size: 13px; }
.fm-rm:hover { background: var(--red-soft); color: var(--red); }
.fm-note { margin: 7px 0 0; font-size: 11px; line-height: 1.45; color: #526477; display: flex; gap: 6px; align-items: flex-start; flex-wrap: wrap; }
.fm-note.warn { color: #7d5418; }
.fm-note.warn, .fm-note.err { flex-wrap: nowrap; }
.fm-note.warn > span, .fm-note.err > span { flex: 1 1 0; min-width: 0; }
.fm-note.err { color: #9b3636; }
.fm-note code { font-size: 11px; color: #1d2b3a; }
.fm-tag { display: inline-flex; align-items: center; gap: 5px; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 700; background: var(--blue-soft, #e8f1fb); color: #2a5e9a; white-space: nowrap; }
.fm-rename { display: flex; align-items: center; gap: 8px; margin-top: 7px; }
.fm-rename label { font-size: 11px; font-weight: 700; color: #43566a; white-space: nowrap; }
.fm-rename .fm-in { max-width: 260px; }
.fm-foot { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; padding: 10px 12px; border-top: 1px solid var(--line); background: #fafcfd; border-radius: 0 0 10px 10px; }
.fm-box > .fm-wrap:last-of-type { border-bottom: 0; }
.fm-link { font: inherit; font-size: 12px; font-weight: 650; color: var(--brand-text); background: none; border: 0; padding: 4px 0; cursor: pointer; display: inline-flex; gap: 6px; align-items: center; }
.fm-link:disabled { color: #6f7d8a; cursor: not-allowed; }
.fm-count { font-size: 11px; color: #5f6f80; margin-left: auto; }
.fm-sum { margin: 12px 0 0; display: flex; gap: 10px; padding: 11px 13px; border-radius: 9px; background: var(--brand-softer); color: #2f4050; font-size: 12px; line-height: 1.55; }
.fm-sum b { color: #1d2b3a; }
.fm-sum.warn { background: var(--amber-soft); color: #5a3a0f; }

@container (max-width: 480px) {
  .fm-cols { display: none; }
  .fm-row { grid-template-columns: minmax(0, 1fr) 34px; }
  .fm-arrow { display: none; }
  .fm-row > [data-part='to'] { grid-column: 1 / -1; grid-row: 2; }
  .fm-row > .fm-rm { grid-column: 2; grid-row: 1; }
  .fm-count { margin-left: 0; }
}
</style>
