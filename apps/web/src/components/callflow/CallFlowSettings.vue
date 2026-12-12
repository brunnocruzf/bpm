<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { api } from '@/api/http'
import type { CallFlowConfig } from '@/api/types'
import { usePublishedFlows } from './calledFlow'

const props = defineProps<{ config: CallFlowConfig; selfKey: string; editable: boolean }>()
const emit = defineEmits<{ update: [config: CallFlowConfig] }>()

const { flows, load } = usePublishedFlows()
onMounted(() => { void load() })

// um fluxo não pode chamar a si mesmo; o servidor também confere ciclos indiretos
const options = computed(() => flows.value.filter((f) => f.publishedVersion && f.key !== props.selfKey))
const chosen = computed(() => flows.value.find((f) => f.key === props.config.flowKey) ?? null)
const missing = computed(() => !!props.config.flowKey && !chosen.value && flows.value.length > 0)

interface VersionRow { version: number; status: string }
const versions = ref<VersionRow[]>([])
const versionsFailed = ref(false)
watch(() => props.config.flowKey, async (key) => {
  versions.value = []
  versionsFailed.value = false
  if (!key) return
  try {
    versions.value = (await api<{ data: VersionRow[] }>(`/definitions/${encodeURIComponent(key)}/versions`)).data
      .filter((v) => v.status === 'published' || v.status === 'retired')
      .sort((a, b) => b.version - a.version)
  } catch {
    versionsFailed.value = true
  }
}, { immediate: true })

const fixed = computed(() => props.config.version !== null && props.config.version !== undefined)

function patch(change: Partial<CallFlowConfig>) {
  emit('update', { ...props.config, ...change })
}
function setFlow(key: string) {
  emit('update', { ...props.config, flowKey: key || null, version: null, inputs: [], outputs: [] })
}
function setMode(fix: boolean) {
  if (!fix) return patch({ version: null, inputs: props.config.inputs, outputs: props.config.outputs })
  const current = chosen.value?.publishedVersion?.version ?? versions.value[0]?.version ?? null
  patch({ version: current })
}
function setVersion(raw: string) {
  const n = Number(raw)
  patch({ version: Number.isInteger(n) && n > 0 ? n : null })
}
</script>

<template>
  <div class="cf">
    <div class="tm-field">
      <label for="cf-flow">Fluxo chamado <span class="tm-req">*</span></label>
      <select id="cf-flow" :value="config.flowKey ?? ''" :disabled="!editable" @change="setFlow(($event.target as HTMLSelectElement).value)">
        <option value="">Selecione o fluxo...</option>
        <option v-if="missing" :value="config.flowKey!">{{ config.flowKey }} (sem versão publicada)</option>
        <option v-for="f in options" :key="f.key" :value="f.key">{{ f.name }}</option>
      </select>
      <div class="tm-hint">Só aparecem fluxos publicados. Um fluxo não pode chamar a si mesmo, nem por outro fluxo no meio do caminho.</div>
    </div>

    <div v-if="config.flowKey" class="tm-field">
      <label>Qual versão</label>
      <div class="o5-seg" role="group" aria-label="Qual versão do fluxo chamado">
        <button type="button" :class="{ on: !fixed }" :aria-pressed="!fixed" :disabled="!editable" @click="setMode(false)">A mais recente</button>
        <button type="button" :class="{ on: fixed }" :aria-pressed="fixed" :disabled="!editable" @click="setMode(true)">Fixar versão</button>
      </div>
      <select v-if="fixed" class="cf-top" :value="config.version ?? ''" :disabled="!editable || versionsFailed" aria-label="Versão fixada" @change="setVersion(($event.target as HTMLSelectElement).value)">
        <option v-if="!versions.some((v) => v.version === config.version)" :value="config.version ?? ''">v{{ config.version }}</option>
        <option v-for="v in versions" :key="v.version" :value="v.version">v{{ v.version }}{{ v.status === 'retired' ? ' (aposentada)' : '' }}</option>
      </select>
      <div v-if="fixed" class="tm-hint">Toda chamada usa a v{{ config.version }}, mesmo que saia uma versão mais nova.</div>
      <div v-else class="tm-hint">
        <template v-if="chosen?.publishedVersion">Hoje a mais recente é a v{{ chosen.publishedVersion.version }}. </template>
        Cada chamada usa a que estiver publicada no momento em que ela acontece.
      </div>
    </div>

    <div class="tm-field">
      <label>Depois de chamar</label>
      <div class="o4-opts">
        <label class="o4-opt" :class="{ sel: config.wait !== false }">
          <input type="radio" name="cf-wait" :checked="config.wait !== false" :disabled="!editable" @change="patch({ wait: true })" />
          <span><b>Esperar terminar</b><small>Esta etapa só conclui quando a solicitação filha terminar.</small></span>
        </label>
        <label class="o4-opt" :class="{ sel: config.wait === false }">
          <input type="radio" name="cf-wait" :checked="config.wait === false" :disabled="!editable" @change="patch({ wait: false, outputs: [] })" />
          <span><b>Só iniciar e seguir</b><small>O fluxo continua; a filha anda sozinha. Nada volta dela para esta solicitação.</small></span>
        </label>
      </div>
    </div>
  </div>
</template>

<style scoped>
@import './callFlow.css';
</style>
