<script setup lang="ts">
/**
 * Painel "Quando mostrar este campo" da aba Condicional do construtor de formulários: lista de condições
 * (até 10) com "todas"/"qualquer uma", sem JavaScript. Montado pelo componente `tmsaconditions` (ver
 * conditionalField.ts); a lógica e os textos de validação estão em conditions.ts.
 */
import { computed, nextTick, reactive, ref, useId, watch } from 'vue'
import {
  MAX_CONDITIONS, changeField, fromConditional, isUnary, newRow, operatorsFor, summarize, toConditional, validateConditions,
  type ConditionRow, type ConditionState, type FieldInfo,
} from './conditions'

/**
 * `variant="stage"` (visibilidade da etapa, ADR-0029): sem título e sem o "Mostrar/Ocultar" (que a seção da etapa já
 * tem para os dois modos), com os textos da etapa, e a lista vazia de condições guarda o rascunho em vez de voltar ao
 * padrão do Form.io.
 */
const props = withDefaults(defineProps<{ modelValue: unknown; fields: FieldInfo[]; componentLabel: string; variant?: 'field' | 'stage' }>(), { variant: 'field' })
const emit = defineEmits<{ change: [conditional: Record<string, unknown>, problems: number] }>()

const isStage = computed(() => props.variant === 'stage')
const uid = useId()
const state = reactive<ConditionState>(fromConditional(props.modelValue, { keepEmpty: props.variant === 'stage' }))
const rowsEl = ref<HTMLElement>()

// linhas que a pessoa já mexeu (ou que vieram gravadas): só nelas o erro aparece na própria linha. O aviso
// "pontos a corrigir" cobre todas, porque explica o Salvar desabilitado
const touched = reactive<boolean[]>(state.conditions.map(() => true))
const touch = (i: number) => { touched[i] = true }

const problems = computed(() => validateConditions(state, props.fields))
const count = computed(() => state.conditions.length)
const atLimit = computed(() => count.value >= MAX_CONDITIONS)
const problemOf = (row: number, part?: string) => (touched[row] ? problems.value.find((p) => p.row === row && (!part || p.part === part)) : undefined)
const rowProblems = (row: number) => (touched[row] ? problems.value.filter((p) => p.row === row) : [])
const summary = computed(() => (count.value && !problems.value.length ? summarize(state, props.fields, props.componentLabel) : []))

const fieldOf = (row: ConditionRow) => props.fields.find((f) => f.key === row.component)
const operators = (row: ConditionRow) => operatorsFor(fieldOf(row)?.kind)

// publica o estado em cada mudança, e uma vez ao abrir: o formato antigo (when/eq) sai migrado mesmo sem edição
let lastEmitted = ''
function publish() {
  const conditional = toConditional(state, props.fields, { keepEmpty: isStage.value })
  lastEmitted = JSON.stringify(conditional)
  emit('change', conditional, problems.value.length)
}
watch(() => JSON.stringify(state), publish, { immediate: true })
// campos novos ou removidos em outra aba mudam os erros sem mudar o estado
watch(() => props.fields, publish)
// o Form.io entrega o valor do componente depois de montá-lo (e de novo ao trocar a versão do rascunho): o painel acompanha
watch(() => props.modelValue, (value) => {
  if (JSON.stringify(value) === lastEmitted) return
  Object.assign(state, fromConditional(value, { keepEmpty: isStage.value }))
  touched.splice(0, touched.length, ...state.conditions.map(() => true))
})

function setShow(show: boolean) {
  state.show = show
}

function onShowKey(e: KeyboardEvent) {
  if (!['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(e.key)) return
  e.preventDefault()
  const next = !state.show
  setShow(next)
  nextTick(() => (e.currentTarget as HTMLElement | null)?.parentElement?.querySelector<HTMLElement>('[aria-checked="true"]')?.focus())
}

async function addCondition() {
  if (atLimit.value) return
  state.conditions.push(newRow(props.fields))
  touched.push(false)
  await nextTick()
  // o foco vai ao valor da linha nova (ao campo, se o operador não pede valor)
  const row = rowsEl.value?.querySelectorAll<HTMLElement>('.cx-rule')[count.value - 1]
  ;(row?.querySelector<HTMLElement>('[data-part="value"]') ?? row?.querySelector<HTMLElement>('[data-part="component"]'))?.focus()
}

function removeCondition(i: number) {
  state.conditions.splice(i, 1)
  touched.splice(i, 1)
}

function onFieldChange(row: ConditionRow, key: string, i: number) {
  touch(i)
  changeField(row, props.fields.find((f) => f.key === key), fieldOf(row))
}

const describedBy = (i: number, part: string) => (problemOf(i, part) ? `${uid}-err-${i}` : undefined)
const sentence = computed(() => summary.value.map((p) => p.text).join(''))
</script>

<template>
  <div class="tm-cond">
    <h2 v-if="!isStage" class="cx-h">Quando mostrar este campo</h2>
    <p v-if="!isStage" class="cx-lead">Escolha as condições sem escrever código. O campo aparece ou some conforme o resultado.</p>

    <div v-if="!isStage" class="cx-seg-group" role="radiogroup" aria-label="Ação">
      <button type="button" class="cx-seg" :class="{ on: state.show }" role="radio" :aria-checked="state.show" :tabindex="state.show ? 0 : -1" @click="setShow(true)" @keydown="onShowKey">Mostrar quando</button>
      <button type="button" class="cx-seg" :class="{ on: !state.show }" role="radio" :aria-checked="!state.show" :tabindex="!state.show ? 0 : -1" @click="setShow(false)" @keydown="onShowKey">Ocultar quando</button>
    </div>

    <div v-if="count" class="cx-panel">
      <div class="cx-head">
        <label :for="`${uid}-conj`">Se</label>
        <select :id="`${uid}-conj`" v-model="state.conjunction" class="cx-pick" aria-label="Conector das condições">
          <option value="all">todas</option>
          <option value="any">qualquer uma</option>
        </select>
        destas condições forem verdadeiras:
      </div>

      <div ref="rowsEl">
        <template v-for="(row, i) in state.conditions" :key="i">
          <div class="cx-rule">
            <select
              class="cx-sel" :class="{ err: problemOf(i, 'component') && !problemOf(i, 'component')?.gone, gone: problemOf(i, 'component')?.gone }" data-part="component"
              :aria-label="`Campo da condição ${i + 1}`" :aria-invalid="problemOf(i, 'component') ? 'true' : undefined" :aria-describedby="describedBy(i, 'component')"
              :value="row.component" @change="onFieldChange(row, ($event.target as HTMLSelectElement).value, i)"
            >
              <option v-if="!row.component" value="" disabled>Escolha um campo</option>
              <option v-else-if="!fieldOf(row)" :value="row.component">{{ row.component }} (removido)</option>
              <option v-for="f in fields" :key="f.key" :value="f.key">{{ f.label }}</option>
            </select>

            <select
              v-model="row.operator" class="cx-sel op" :class="{ off: !fieldOf(row), err: problemOf(i, 'operator') }" :disabled="!fieldOf(row)" data-part="operator"
              @change="touch(i)" :aria-label="`Operador da condição ${i + 1}`" :aria-invalid="problemOf(i, 'operator') ? 'true' : undefined" :aria-describedby="describedBy(i, 'operator')"
            >
              <option v-if="!fieldOf(row)" value="">—</option>
              <option v-else-if="!operators(row).some((o) => o.key === row.operator)" value="" disabled>Escolha um operador</option>
              <option v-for="o in operators(row)" :key="o.key" :value="o.key">{{ o.label }}</option>
            </select>

            <div class="val">
              <input v-if="!fieldOf(row) || isUnary(row.operator)" class="cx-sel off" disabled placeholder="—" :aria-label="`Valor da condição ${i + 1}`" />
              <select
                v-else-if="fieldOf(row)?.kind === 'checkbox'" v-model="row.value" class="cx-sel" data-part="value" @change="touch(i)"
                :aria-label="`Valor da condição ${i + 1}`"
              >
                <option :value="true">Marcado</option>
                <option :value="false">Desmarcado</option>
              </select>
              <select
                v-else-if="fieldOf(row)?.kind === 'choice'" v-model="row.value" class="cx-sel" :class="{ err: problemOf(i, 'value') }" data-part="value" @change="touch(i)" @blur="touch(i)"
                :aria-label="`Valor da condição ${i + 1}`" :aria-invalid="problemOf(i, 'value') ? 'true' : undefined" :aria-describedby="describedBy(i, 'value')"
              >
                <option v-if="!fieldOf(row)?.values.some((v) => v.value === row.value)" value="" disabled>Escolha uma opção</option>
                <option v-for="v in fieldOf(row)?.values" :key="v.value" :value="v.value">{{ v.label }}</option>
              </select>
              <input
                v-else v-model="row.value" class="cx-sel" :class="{ err: problemOf(i, 'value') }" data-part="value" @blur="touch(i)"
                :type="fieldOf(row)?.kind === 'number' ? 'number' : fieldOf(row)?.kind === 'time' ? 'time' : 'text'" :step="fieldOf(row)?.kind === 'number' ? 'any' : undefined" placeholder="Digite um valor"
                :aria-label="`Valor da condição ${i + 1}`" :aria-invalid="problemOf(i, 'value') ? 'true' : undefined" :aria-describedby="describedBy(i, 'value')"
              />
            </div>

            <button type="button" class="cx-rule-x" :aria-label="`Remover condição ${i + 1}`" @click="removeCondition(i)"><i class="bi bi-x-lg" aria-hidden="true" /></button>
          </div>
          <div v-if="rowProblems(i).length" :id="`${uid}-err-${i}`" class="cx-msgs">
            <p v-for="p in rowProblems(i)" :key="p.part" class="cx-msg" :class="{ warn: p.gone }">{{ p.message }}</p>
          </div>
          <div v-else class="cx-rule-gap" />
        </template>
      </div>

      <div v-if="problems.some((p) => p.row < 0)" class="cx-msgs"><p class="cx-msg">{{ problems.find((p) => p.row < 0)?.message }}</p></div>
    </div>

    <div class="cx-add">
      <button type="button" class="cx-link" :disabled="atLimit" :aria-describedby="atLimit ? `${uid}-count` : undefined" @click="addCondition">+ condição</button>
      <span :id="`${uid}-count`" class="cx-count" aria-live="polite">{{ atLimit ? `${MAX_CONDITIONS} de ${MAX_CONDITIONS} condições. Para outra regra, remova uma antes.` : `${count} de ${MAX_CONDITIONS} condições` }}</span>
    </div>

    <div v-if="problems.length" class="cx-sum warn" role="status">
      <div>Há {{ problems.length }} {{ problems.length === 1 ? 'ponto' : 'pontos' }} a corrigir. Enquanto houver erro, {{ isStage ? 'a visibilidade não é salva e a etapa continua como estava.' : 'a condição não é salva e o campo continua como estava.' }}</div>
    </div>
    <div v-else-if="summary.length" class="cx-sum" aria-live="polite" :aria-label="sentence">
      <div><template v-for="(p, i) in summary" :key="i"><b v-if="p.strong">{{ p.text }}</b><template v-else>{{ p.text }}</template></template></div>
    </div>
    <p v-if="!count" class="cx-hint" aria-live="polite">{{ isStage ? 'Sem condições, a regra não restringe nada: a etapa fica visível para todos.' : 'Sem condições, o campo fica sempre visível.' }} Campos de repetidor e de arquivo não aparecem na lista.</p>
    <p v-else class="cx-hint">Campos de repetidor e de arquivo não aparecem na lista.</p>
  </div>
</template>

<style scoped>
.tm-cond { padding: 4px 2px 8px; color: #283b4d; font-size: 12px; text-align: left; container-type: inline-size; }
.cx-h { font-size: 13px; font-weight: 750; color: #2c3e50; margin: 0 0 4px; }
.cx-lead { font-size: 12px; color: #5f6f80; margin: 0 0 14px; line-height: 1.5; }

.cx-seg-group { display: inline-flex; border: 1px solid var(--line-strong); border-radius: 8px; overflow: hidden; margin-bottom: 16px; }
.cx-seg { height: 32px; padding: 0 14px; display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 650; color: #43566a; background: #fff; border: 0; cursor: pointer; }
.cx-seg + .cx-seg { border-left: 1px solid var(--line-strong); }
.cx-seg.on { background: var(--brand-soft); color: var(--brand-ink); }

.cx-panel { border-left: 2px solid #cfe6e4; padding-left: 12px; }
.cx-head { font-size: 12px; color: #43566a; margin-bottom: 10px; display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
.cx-head label { margin: 0; font-weight: inherit; }
.cx-pick { height: 30px; border: 1px solid var(--line-strong); border-radius: 6px; padding: 0 8px; font-size: 12px; font-weight: 650; background: #fff; color: #283b4d; }

.cx-rule { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1.2fr) minmax(0, 1.1fr) 30px; gap: 6px; align-items: center; margin-bottom: 4px; }
.val { min-width: 0; display: flex; }
.val > * { width: 100%; }
.cx-sel { height: 32px; border: 1px solid var(--line-strong); border-radius: 6px; padding: 0 8px; font-size: 12px; font-family: inherit; background: #fff; color: #283b4d; min-width: 0; width: 100%; }
.cx-sel.off, .cx-sel:disabled { background: #f6f8fa; color: #66778a; }
.cx-sel.err { border-color: var(--red); box-shadow: inset 0 0 0 1px var(--red); }
.cx-sel.gone { border-style: dashed; border-color: var(--amber); background: var(--amber-soft); color: #7d5418; }
.cx-rule-x { width: 30px; height: 30px; border: 0; border-radius: 6px; background: transparent; color: #33465a; display: grid; place-items: center; cursor: pointer; }
.cx-rule-x:hover { background: #eef2f5; }
.cx-msgs { margin: 0 0 8px 2px; }
.cx-msg { font-size: 11px; color: var(--red); margin: 0; line-height: 1.4; }
.cx-msg.warn { color: #7d5418; }
.cx-rule-gap { height: 8px; }

.cx-add { display: flex; align-items: center; gap: 12px; margin-top: 10px; flex-wrap: wrap; }
.cx-link { font-size: 12px; font-weight: 650; color: var(--brand-text); background: none; border: 0; padding: 4px 0; cursor: pointer; }
.cx-link:disabled { color: #6f7d8a; cursor: not-allowed; }
.cx-count { font-size: 11px; color: #5f6f80; }
.cx-hint { font-size: 11px; color: #5f6f80; line-height: 1.4; margin: 10px 0 0; }

.cx-sum { margin-top: 16px; padding: 12px 14px; border-radius: 9px; background: var(--brand-softer); color: #2f4050; font-size: 12px; line-height: 1.55; }
.cx-sum b { color: #1d2b3a; }
.cx-sum.warn { background: var(--amber-soft); color: #5a3a0f; }

.cx-seg:focus-visible, .cx-rule-x:focus-visible, .cx-link:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 2px; }
.cx-pick:focus, .cx-pick:focus-visible, .cx-sel:focus, .cx-sel:focus-visible { outline: none; border-color: var(--focus-ring); box-shadow: 0 0 0 3px var(--brand-line); }

/* pela largura do painel, e não da tela: ao lado da pré-visualização ele fica estreito também em 820 px */
@container (max-width: 460px) {
  /* campo e remover na primeira linha; operador e valor na segunda */
  .cx-rule { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) 30px; }
  .cx-rule > [data-part='component'] { grid-column: 1 / 3; grid-row: 1; }
  .cx-rule > .cx-rule-x { grid-column: 3; grid-row: 1; }
  .cx-rule > .op { grid-column: 1; grid-row: 2; }
  .cx-rule > .val { grid-column: 2 / 4; grid-row: 2; margin-bottom: 2px; }
}
</style>
