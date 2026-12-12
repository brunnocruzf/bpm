<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import type { FieldInfo } from './conditions'
import type { Calculation } from './calculatedField'

type ArithmeticOp = 'add' | 'subtract' | 'multiply' | 'divide'
type Token = { kind: 'field' | 'number' | 'operator' | 'paren' | 'function'; text: string; value?: Calculation }

const props = defineProps<{ modelValue: Calculation | null; fields: FieldInfo[]; format: string; decimals: number }>()
const emit = defineEmits<{
  change: [value: Calculation | null, problems: string[]]
  'update:format': [value: string]
  'update:decimals': [value: number]
}>()
const tokens = ref<Token[]>([])
const selectedField = ref('')
const numberValue = ref('')
const functionName = ref('')
const functionField = ref('')
const functionColumn = ref('')
const functionFrom = ref('')
const functionTo = ref('')
const functionArgs = ref<string[]>([])
const fieldOptions = computed(() => props.fields.filter((f) => ['number', 'date'].includes(f.kind)))
const dateOptions = computed(() => props.fields.filter((f) => f.kind === 'date'))
const tableOptions = computed(() => props.fields.filter((f) => f.table))
const columnOptions = computed(() => tableOptions.value.find((f) => f.key === functionField.value)?.columns?.filter((f) => f.kind === 'number') ?? [])
const functionLabel: Record<string, string> = { sumColumn: 'Soma da coluna', dateDiffDays: 'Diferença em dias', min: 'Mínimo', max: 'Máximo', round: 'Arredondar' }
const problem = computed(() => {
  if (!tokens.value.length) return 'Escolha um campo, um número ou uma função para começar.'
  const last = tokens.value.at(-1)
  if (last?.kind === 'operator' || (last?.kind === 'paren' && last.text === '(')) {
    const op = last.text === '(' ? '«(»' : `«${last.text}»`
    return `A fórmula está incompleta. Depois de ${op} falta um valor: escolha um campo, um número ou uma função.`
  }
  const opens = tokens.value.filter((t) => t.text === '(').length
  const closes = tokens.value.filter((t) => t.text === ')').length
  return opens > closes ? 'A fórmula está incompleta. Falta fechar um parêntese.' : ''
})
const symbolOp: Record<string, ArithmeticOp> = { '+': 'add', '−': 'subtract', '×': 'multiply', '÷': 'divide' }
const precedence: Record<ArithmeticOp, number> = { add: 1, subtract: 1, multiply: 2, divide: 2 }

function astFromTokens(): Calculation | null {
  if (!tokens.value.length || problem.value) return null
  let index = 0
  const primary = (): Calculation | null => {
    const token = tokens.value[index]
    if (!token) return null
    if (token.kind === 'field' || token.kind === 'number' || token.kind === 'function') { index++; return token.value ?? null }
    if (token.kind === 'paren' && token.text === '(') {
      index++
      const value = expression(0)
      if (tokens.value[index]?.text !== ')') return null
      index++
      return value
    }
    return null
  }
  const expression = (minimum: number): Calculation | null => {
    let left = primary()
    if (!left) return null
    while (index < tokens.value.length) {
      const op = symbolOp[tokens.value[index]?.text ?? '']
      if (!op || precedence[op] < minimum) break
      index++
      const right = expression(precedence[op] + 1)
      if (!right) return null
      left = { op, args: [left, right] }
    }
    return left
  }
  const result = expression(0)
  return result && index === tokens.value.length ? result : null
}

function label(key: string) { return props.fields.find((f) => f.key === key)?.label ?? key }
function functionText(value: Calculation): string {
  if (!('op' in value)) return 'Função'
  if (value.op === 'sumColumn') return `Soma de ${label(value.column)} (${label(value.field)})`
  if (value.op === 'dateDiffDays') return `Diferença em dias (${label(value.from)} – ${label(value.to)})`
  if (value.op === 'round') return `Arredondar (${value.decimals} casas)`
  const args = 'args' in value ? value.args : []
  return `${functionLabel[value.op] ?? value.op} (${args.map((a) => 'field' in a ? label(a.field) : 'number' in a ? a.number : 'valor').join(', ')})`
}
function tokensFromAst(value: Calculation | null, parentPrecedence = 0): Token[] {
  if (!value) return []
  if ('field' in value && !('op' in value)) return [{ kind: 'field', text: label(value.field), value }]
  if ('number' in value) return [{ kind: 'number', text: String(value.number), value }]
  const op = value.op
  if (!['add', 'subtract', 'multiply', 'divide'].includes(op)) return [{ kind: 'function', text: functionText(value), value }]
  const arithmetic = value as Extract<Calculation, { op: ArithmeticOp }>
  const arithmeticOp = arithmetic.op
  const content = [...tokensFromAst(arithmetic.args[0]!, precedence[arithmeticOp]), { kind: 'operator', text: ({ add: '+', subtract: '−', multiply: '×', divide: '÷' } as Record<string, string>)[arithmeticOp] }, ...tokensFromAst(arithmetic.args[1]!, precedence[arithmeticOp] + 1)] as Token[]
  return precedence[arithmeticOp] < parentPrecedence ? [{ kind: 'paren', text: '(' }, ...content, { kind: 'paren', text: ')' }] : content
}
function publish() { emit('change', astFromTokens(), problem.value ? [problem.value] : []) }
function addField() {
  const field = fieldOptions.value.find((f) => f.key === selectedField.value)
  if (!field) return
  tokens.value.push({ kind: 'field', text: field.label, value: { field: field.key } }); selectedField.value = ''; publish()
}
function addNumber() {
  const number = Number(numberValue.value.replace(',', '.'))
  if (!Number.isFinite(number)) return
  tokens.value.push({ kind: 'number', text: String(number), value: { number } }); numberValue.value = ''; publish()
}
function addOperator(op: string) {
  const last = tokens.value.at(-1)
  const wantsValue = !last || last.kind === 'operator' || (last.kind === 'paren' && last.text === '(')
  if (op === '(' && !wantsValue) return
  if (op === ')' && (wantsValue || tokens.value.filter((t) => t.text === '(').length <= tokens.value.filter((t) => t.text === ')').length)) return
  if (symbolOp[op] && wantsValue) return
  tokens.value.push({ kind: op === '(' || op === ')' ? 'paren' : 'operator', text: op }); publish()
}
function addFunction() {
  let value: Calculation | null = null
  if (functionName.value === 'sumColumn' && functionField.value && functionColumn.value) value = { op: 'sumColumn', field: functionField.value, column: functionColumn.value }
  if (functionName.value === 'dateDiffDays' && functionFrom.value && functionTo.value) value = { op: 'dateDiffDays', from: functionFrom.value, to: functionTo.value }
  if ((functionName.value === 'min' || functionName.value === 'max') && functionArgs.value.filter(Boolean).length >= 2) value = { op: functionName.value, args: functionArgs.value.filter(Boolean).map((field) => ({ field })) }
  if (functionName.value === 'round' && functionArgs.value[0] && Number.isInteger(Number(functionArgs.value[1]))) value = { op: 'round', args: [{ field: functionArgs.value[0] }], decimals: Number(functionArgs.value[1]) }
  if (!value) return
  tokens.value.push({ kind: 'function', text: functionText(value), value }); functionName.value = ''; functionField.value = ''; functionColumn.value = ''; functionFrom.value = ''; functionTo.value = ''; functionArgs.value = []; publish()
}
function clear() { tokens.value = []; publish() }
function removeToken(index: number) { tokens.value.splice(index, 1); publish() }
function removeLastToken() { if (tokens.value.length) removeToken(tokens.value.length - 1) }
const functionComplete = computed(() => {
  if (functionName.value === 'sumColumn') return !!functionField.value && !!functionColumn.value
  if (functionName.value === 'dateDiffDays') return !!functionFrom.value && !!functionTo.value
  if (functionName.value === 'round') return !!functionArgs.value[0] && Number.isInteger(Number(functionArgs.value[1])) && Number(functionArgs.value[1]) >= 0
  return (functionName.value === 'min' || functionName.value === 'max') && functionArgs.value.filter(Boolean).length >= 2
})
function preview(value: Calculation | null): string {
  if (!value) return ''
  const samples = new Map<string, number>()
  const usedFields: string[] = []
  const collect = (node: Calculation) => {
    if ('field' in node && !('op' in node) && !usedFields.includes(node.field)) usedFields.push(node.field)
    if ('args' in node) node.args.forEach(collect)
  }
  collect(value)
  usedFields.forEach((key, index) => samples.set(key, [10, 125, 50, 8, 4, 2][index] ?? (index + 1) * 10))
  const evalValue = (node: Calculation): number | null => {
    if ('number' in node) return node.number
    if ('field' in node && !('op' in node)) return samples.get(node.field) ?? null
    if (node.op === 'round') { const n = evalValue(node.args[0]); return n === null ? null : Number(n.toFixed(node.decimals)) }
    if (node.op === 'min' || node.op === 'max') { const ns = node.args.map(evalValue).filter((n): n is number => n !== null); return ns.length ? (node.op === 'min' ? Math.min(...ns) : Math.max(...ns)) : null }
    if (node.op === 'dateDiffDays' || node.op === 'sumColumn') return null
    const a = evalValue(node.args[0]); const b = evalValue(node.args[1]); if (a === null || b === null) return null
    return node.op === 'add' ? a + b : node.op === 'subtract' ? a - b : node.op === 'multiply' ? a * b : b === 0 ? null : a / b
  }
  const result = evalValue(value)
  if (result === null) return 'A prévia não se aplica a esta função sem dados de tabela ou datas.'
  const options = props.format === 'currency' ? { style: 'currency' as const, currency: 'BRL', minimumFractionDigits: props.decimals, maximumFractionDigits: props.decimals } : { minimumFractionDigits: props.decimals, maximumFractionDigits: props.decimals }
  const examples = usedFields.map((key, index) => `${label(key)} ${new Intl.NumberFormat('pt-BR', { minimumFractionDigits: index > 0 ? 2 : 0, maximumFractionDigits: 2 }).format(samples.get(key)!)}`)
  return `Com ${examples.join(', ')} o resultado é ${new Intl.NumberFormat('pt-BR', options).format(result)}.`
}
watch(() => props.modelValue, (value) => {
  if (JSON.stringify(value) !== JSON.stringify(astFromTokens())) tokens.value = tokensFromAst(value)
}, { immediate: true })
</script>

<template>
  <div class="calc-panel" role="group" aria-label="Editor de fórmula">
    <div class="calc-toolbar">
      <select v-model="selectedField" aria-label="Campo" @change="selectedField && addField()"><option value="">Campo</option><option v-for="field in fieldOptions" :key="field.key" :value="field.key">{{ field.label }}</option></select>
      <input v-model="numberValue" inputmode="decimal" aria-label="Número" placeholder="Número" @keyup.enter="addNumber" @keyup.backspace="!numberValue && removeLastToken()">
      <button v-for="op in ['+', '−', '×', '÷', '(', ')']" :key="op" type="button" class="tm-btn small operator" @click="addOperator(op)">{{ op }}</button>
      <select v-model="functionName" aria-label="Função"><option value="">Função</option><option v-for="(labelText, key) in functionLabel" :key="key" :value="key">{{ labelText }}</option></select><button type="button" class="tm-btn small ghost" @click="clear">Limpar</button>
    </div>
    <div v-if="functionName" class="function-args">
      <template v-if="functionName === 'sumColumn'"><select v-model="functionField" aria-label="Tabela"><option value="">Tabela</option><option v-for="field in tableOptions" :key="field.key" :value="field.key">{{ field.label }}</option></select><select v-model="functionColumn" aria-label="Coluna"><option value="">Coluna</option><option v-for="field in columnOptions" :key="field.key" :value="field.key">{{ field.label }}</option></select></template>
      <template v-else-if="functionName === 'dateDiffDays'"><select v-model="functionFrom" aria-label="Data inicial"><option value="">De</option><option v-for="field in dateOptions" :key="field.key" :value="field.key">{{ field.label }}</option></select><select v-model="functionTo" aria-label="Data final"><option value="">Até</option><option v-for="field in dateOptions" :key="field.key" :value="field.key">{{ field.label }}</option></select></template>
      <template v-else-if="functionName === 'round'"><select v-model="functionArgs[0]" aria-label="Valor para arredondar"><option value="">Valor</option><option v-for="field in fieldOptions" :key="field.key" :value="field.key">{{ field.label }}</option></select><input v-model="functionArgs[1]" type="number" min="0" max="6" aria-label="Casas para arredondar" placeholder="Casas"></template>
      <template v-else><select v-for="index in 2" :key="index" v-model="functionArgs[index - 1]" :aria-label="`Valor ${index}`"><option value="">Valor {{ index }}</option><option v-for="field in fieldOptions" :key="field.key" :value="field.key">{{ field.label }}</option></select></template>
      <button type="button" class="tm-btn small" :disabled="!functionComplete" @click="addFunction">Inserir função</button>
    </div>
    <div class="calc-tokens" role="textbox" aria-label="Fórmula"><template v-for="(token, i) in tokens" :key="i"><span class="calc-token" :class="token.kind">{{ token.text }}<button type="button" class="remove-token" :aria-label="`Remover ${token.text}`" @click="removeToken(i)">✕</button></span></template><span v-if="!tokens.length" class="tm-muted">Monte a fórmula pelos botões acima.</span></div>
    <div v-if="problem" class="tm-note err" role="alert"><i class="pi pi-exclamation-triangle" />{{ problem }}</div>
    <div v-else-if="tokens.length" class="calc-preview"><i class="pi pi-eye" /> {{ preview(astFromTokens()) }}</div>
    <div class="calc-format"><label>Mostrar o resultado como <select :value="format" @change="emit('update:format', ($event.target as HTMLSelectElement).value)"><option value="currency">Moeda (R$)</option><option value="number">Número</option><option value="integer">Número inteiro</option></select></label><label>Casas decimais <input type="number" min="0" max="6" :value="decimals" @change="emit('update:decimals', Number(($event.target as HTMLInputElement).value))"></label></div>
  </div>
</template>

<style scoped>
.calc-panel { display: grid; gap: 10px; padding: 8px 0; }
.calc-toolbar, .function-args { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
.calc-toolbar select, .calc-toolbar input, .function-args select, .function-args input, .calc-format select, .calc-format input { min-height: 32px; border: 1px solid var(--line); border-radius: 6px; padding: 4px 8px; background: var(--surface); }
.calc-tokens { min-height: 42px; display: flex; flex-wrap: wrap; align-items: center; gap: 6px; border: 1px solid var(--line); border-radius: 7px; padding: 8px; background: var(--surface-soft); }
.calc-token { border-radius: 5px; padding: 4px 8px; font-size: 12px; }
.calc-token.field { color: #155e9b; background: #e6f2ff; }
.calc-token.function { color: #98500b; background: #fff0d9; }
.calc-token.number { color: #43505c; background: #eef1f4; }
.calc-token.operator { background: transparent; font-size: 18px; padding: 2px 3px; }
.remove-token { width: 24px; height: 24px; border: 0; border-radius: 50%; background: transparent; color: inherit; cursor: pointer; margin-left: 2px; padding: 0; font-size: 11px; line-height: 24px; }
.calc-preview { color: var(--muted); font-size: 12px; }
.calc-format { display: flex; flex-wrap: wrap; gap: 14px; font-size: 12px; }
.calc-format label { display: flex; gap: 6px; align-items: center; }
</style>
