<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { usePublishedFlows, loadCalledFlow, missingRequired, type CalledFlow } from './calledFlow'
import type { CallFlowConfig, FieldInfo } from '@/api/types'

const props = defineProps<{ config: CallFlowConfig; fields: FieldInfo[]; editable: boolean }>()
const emit = defineEmits<{ update: [config: CallFlowConfig] }>()

const { flows } = usePublishedFlows()
const called = ref<CalledFlow | null>(null)
const loadError = ref(false)

// versão lida: a fixada ou a publicada mais recente do catálogo
const version = computed(() => props.config.version ?? flows.value.find((f) => f.key === props.config.flowKey)?.publishedVersion?.version ?? null)

watch(() => [props.config.flowKey, version.value] as const, async ([key, v]) => {
  called.value = null
  loadError.value = false
  if (!key || !v) return
  try {
    const res = await loadCalledFlow(key, v)
    if (key === props.config.flowKey) called.value = res
  } catch {
    loadError.value = true
  }
}, { immediate: true })

const missing = computed(() => missingRequired(called.value, props.config.inputs))
const wait = computed(() => props.config.wait !== false)

type Pair = { from: string; to: string }
function setPairs(kind: 'inputs' | 'outputs', pairs: Pair[]) {
  emit('update', { ...props.config, [kind]: pairs })
}
function setPair(kind: 'inputs' | 'outputs', i: number, change: Partial<Pair>) {
  setPairs(kind, props.config[kind].map((p, idx) => (idx === i ? { ...p, ...change } : p)))
}
function addPair(kind: 'inputs' | 'outputs', to = '') {
  setPairs(kind, [...props.config[kind], { from: '', to }])
}
function removePair(kind: 'inputs' | 'outputs', i: number) {
  setPairs(kind, props.config[kind].filter((_, idx) => idx !== i))
}
const isMissing = (p: Pair) => !p.from && missing.value.some((m) => m.key === p.to)
</script>

<template>
  <div class="cf-map">
    <div v-if="!config.flowKey" class="o5-muted">Escolha o fluxo chamado para ligar os campos.</div>
    <template v-else>
      <div v-if="loadError" class="o5-note cf-gap"><i class="pi pi-exclamation-circle" aria-hidden="true" /><div>Não foi possível ler o fluxo chamado. Confira se a versão está publicada.</div></div>

      <div class="o5-sec">
        <h2>Entrada: o que a filha recebe</h2>
        <div v-if="config.inputs.length" class="o5-maphead"><span>Campo desta solicitação</span><span /><span>Campo da filha</span><span /></div>
        <div v-for="(p, i) in config.inputs" :key="i" class="o5-map" :class="{ err: isMissing(p) }">
          <select :value="p.from" :disabled="!editable" :aria-label="`Campo desta solicitação, ligação ${i + 1}`" @change="setPair('inputs', i, { from: ($event.target as HTMLSelectElement).value })">
            <option value="">Escolha um campo</option>
            <option v-for="f in fields" :key="f.key" :value="f.key">{{ f.label }}</option>
          </select>
          <span class="o5-arrow"><i class="pi pi-arrow-right" aria-hidden="true" /></span>
          <select class="t" :value="p.to" :disabled="!editable" :aria-label="`Campo da filha, ligação ${i + 1}`" @change="setPair('inputs', i, { to: ($event.target as HTMLSelectElement).value })">
            <option value="">Escolha um campo</option>
            <option v-if="p.to && !called?.openingFields.some((f) => f.key === p.to)" :value="p.to">{{ p.to }}</option>
            <option v-for="f in called?.openingFields ?? []" :key="f.key" :value="f.key">{{ f.label }}{{ f.required ? ' *' : '' }}</option>
          </select>
          <button v-if="editable" type="button" class="tm-btn ghost small icon" aria-label="Remover ligação" @click="removePair('inputs', i)"><i class="pi pi-times" aria-hidden="true" /></button>
        </div>
        <div v-for="m in missing" :key="m.key" class="o5-bad">«{{ m.label }}» é obrigatório no fluxo chamado e ainda não tem origem.</div>
        <div v-if="!config.inputs.length && !missing.length" class="o5-muted">Nenhum dado vai para a filha.</div>
        <div v-if="editable" class="tm-actions cf-top">
          <button type="button" class="tm-btn small" :disabled="!called" @click="addPair('inputs')"><i class="pi pi-plus" aria-hidden="true" /> Ligar um campo</button>
          <button v-for="m in missing" :key="m.key" type="button" class="tm-btn small ghost" @click="addPair('inputs', m.key)">Ligar «{{ m.label }}»</button>
        </div>
      </div>

      <div v-if="wait" class="o5-sec">
        <h2>Saída: o que volta quando a filha termina</h2>
        <div v-if="config.outputs.length" class="o5-maphead"><span>Campo da filha</span><span /><span>Campo desta solicitação</span><span /></div>
        <div v-for="(p, i) in config.outputs" :key="i" class="o5-map">
          <select :value="p.from" :disabled="!editable" :aria-label="`Campo da filha, retorno ${i + 1}`" @change="setPair('outputs', i, { from: ($event.target as HTMLSelectElement).value })">
            <option value="">Escolha um campo</option>
            <option v-if="p.from && !called?.allFields.some((f) => f.key === p.from)" :value="p.from">{{ p.from }}</option>
            <option v-for="f in called?.allFields ?? []" :key="f.key" :value="f.key">{{ f.label }}</option>
          </select>
          <span class="o5-arrow"><i class="pi pi-arrow-right" aria-hidden="true" /></span>
          <select class="t" :value="p.to" :disabled="!editable" :aria-label="`Campo desta solicitação, retorno ${i + 1}`" @change="setPair('outputs', i, { to: ($event.target as HTMLSelectElement).value })">
            <option value="">Escolha um campo</option>
            <option v-for="f in fields" :key="f.key" :value="f.key">{{ f.label }}</option>
          </select>
          <button v-if="editable" type="button" class="tm-btn ghost small icon" aria-label="Remover retorno" @click="removePair('outputs', i)"><i class="pi pi-times" aria-hidden="true" /></button>
        </div>
        <div v-if="!config.outputs.length" class="o5-muted">Nada volta da filha para esta solicitação.</div>
        <div v-if="editable" class="tm-actions cf-top">
          <button type="button" class="tm-btn small" :disabled="!called" @click="addPair('outputs')"><i class="pi pi-plus" aria-hidden="true" /> Trazer um campo</button>
        </div>
      </div>

      <div class="o5-note">
        <i class="pi pi-info-circle" aria-hidden="true" />
        <div>Cancelar esta solicitação cancela a filha que ainda estiver em andamento. Quem vê a mãe vê a <b>situação</b> da filha, mas não o conteúdo, a menos que também possa ver a filha.</div>
      </div>
    </template>
  </div>
</template>

<style scoped>
@import './callFlow.css';
</style>
