<script setup lang="ts">
import { computed } from 'vue'
import type { AiAssignee, AiFlowInfo, AiProposalItem } from '@/api/types'
import { propDiffs, validationText } from './proposalModel'
import FlowIcon from '../flowIcon/FlowIcon.vue'
import { flowIconLabel } from '../flowIcon/flowIcons'

const props = defineProps<{ item: AiProposalItem; card?: boolean }>()
const p = computed(() => props.item.preview)
const assignments = computed(() => {
  if (props.card) return []
  // B14: na aprovação por várias pessoas quem aprova vem da regra da aprovação; "Quem executa" só aparece se a proposta escolheu um grupo
  if (props.item.type === 'stage' && p.value.assignee && !(p.value.config?.multiApproval && !p.value.assignee.name)) return [{ label: 'Quem executa', value: p.value.assignee }]
  if (props.item.type !== 'assignee') return []
  return (['before', 'after'] as const).flatMap(key => {
    const value = p.value[key]
    return value && !Array.isArray(value) && 'kind' in value ? [{ label: key === 'before' ? 'Antes' : 'Depois', value: value as AiAssignee }] : []
  })
})
const diffs = computed(() => !props.card && props.item.type === 'form_field' ? propDiffs(props.item) : [])
const field = computed(() => p.value.field)
/** B08: descrição e ícone do fluxo antes/depois (só o que o agente preencheu aparece em "depois") */
const asFlowInfo = (v: unknown): AiFlowInfo | null => (v && !Array.isArray(v) && typeof v === 'object' && ('description' in v || 'icon' in v) ? (v as AiFlowInfo) : null)
const flowInfo = computed(() => {
  if (props.item.type !== 'flow_info') return null
  const before = asFlowInfo(p.value.before)
  const after = asFlowInfo(p.value.after)
  if (!before && !after) return null
  return { before, after }
})
const hasDesc = computed(() => !!flowInfo.value && ('description' in (flowInfo.value.after ?? {}) || 'description' in (flowInfo.value.before ?? {})))
const hasIcon = computed(() => !!flowInfo.value && ('icon' in (flowInfo.value.after ?? {}) || 'icon' in (flowInfo.value.before ?? {})))
const mode: Record<string, string> = { group: 'Grupo', requester: 'Quem abriu', requester_manager: 'Gestor de quem abriu', field: 'Por campo', decision_table: 'Por regra de decisão' }
const normalize = (text: string) => text.trim().replace(/[.\s]+$/, '').toLocaleLowerCase('pt-BR')
const unsaid = (text: string | null | undefined) => !!text && (!props.card || !normalize(props.item.description).includes(normalize(text)))
/**
 * Na lista "O que depende disto" o `where` já é o rótulo em negrito, e o texto do servidor (frase do FlowValidator)
 * costuma começar com o mesmo nome entre aspas. Mostra o nome uma vez só: "Etapa: a condição…" em vez de "Etapa: "Etapa": a condição…".
 * Só na exibição — `pending` e a comparação de pendências continuam com o texto cru do servidor.
 */
const referenceText = (reference: { where?: string; text: string }): string => {
  const where = reference.where
  if (!where || where === 'Fluxo') return reference.text
  for (const [open, close] of [['“', '”'], ['"', '"']] as const) {
    const prefix = `${open}${where}${close}: `
    if (reference.text.startsWith(prefix)) return reference.text.slice(prefix.length)
  }
  return reference.text
}
</script>

<template>
  <div class="item-details">
    <div v-if="assignments.length" class="assignments" aria-label="Antes e depois de quem executa">
      <section v-for="a in assignments" :key="a.label" class="assignment">
        <h4>{{ a.label }}</h4><small>Modo</small><strong class="mode">{{ mode[a.value.kind] ?? a.value.name }}</strong>
        <p v-if="a.value.kind === 'group'">{{ a.value.name }}</p>
        <p v-if="a.value.fields?.length">Campo: {{ a.value.fields.map(f => f.label).join(', ') }}</p>
        <p v-if="a.value.decisionTable">Regra: {{ a.value.decisionTable.name }}</p>
        <table v-if="a.value.inputs?.length" aria-label="Mapeamento das colunas"><thead><tr><th>Coluna da regra</th><th>Vem do campo</th></tr></thead><tbody><tr v-for="input in a.value.inputs" :key="input.columnKey"><td>{{ input.columnLabel }}</td><td>{{ input.fieldLabel }}</td></tr></tbody></table>
        <ul v-if="a.value.resultGroupMap?.length" aria-label="Grupos por resultado"><li v-for="result in a.value.resultGroupMap" :key="result.result">{{ result.result }} → <b :class="{ missing: !result.group }">{{ result.group?.name ?? 'Sem grupo' }}</b></li></ul>
        <p v-if="a.value.kind !== 'group'" :class="{ missing: !a.value.fallbackGroup }">Contingência: {{ a.value.fallbackGroup?.name ?? 'não escolhida' }}</p>
        <p v-if="a.value.excludeRequester">Exclui quem abriu</p>
      </section>
    </div>
    <template v-if="field">
      <p v-if="field.parent && unsaid(field.parentLabel ?? field.parent)">Tabela: {{ field.parentLabel ?? field.parent }}</p>
      <template v-if="item.change === 'new'">
        <p v-if="unsaid(field.description)">{{ field.description }}</p>
        <p v-if="field.options?.length && unsaid(field.options.map(o => o.label).join(', '))">Opções: {{ field.options.map(o => o.label).join(', ') }}</p>
        <p v-if="unsaid(field.visible)">{{ field.visible }}</p>
        <p v-if="unsaid(field.calculation)">{{ field.calculation }}</p>
        <p v-if="(field.validateText || field.validate) && unsaid(field.validateText ?? validationText(field.validate))">{{ field.validateText ?? validationText(field.validate) }}</p>
      </template>
    </template>
    <ul v-if="diffs.length" class="diffs" aria-label="O que muda neste campo"><li v-for="d in diffs" :key="d.prop"><b>{{ d.title }}:</b> <del>{{ d.before }}</del> → <strong>{{ d.after }}</strong></li></ul>
    <section v-if="flowInfo" class="flow-info" aria-label="Dados do fluxo antes e depois">
      <p class="fi-title"><b>Descrição e ícone do fluxo</b></p>
      <p class="fi-hint">Só preenche o que está vazio.</p>
      <div class="fi-side">
        <h4>Antes</h4>
        <p v-if="hasDesc"><b>Descrição:</b> {{ flowInfo.before?.description ? flowInfo.before.description : 'vazia' }}</p>
        <p v-if="hasIcon" class="fi-icon"><b>Ícone:</b> <FlowIcon v-if="flowInfo.before?.icon" :icon="flowInfo.before.icon" :size="16" /> {{ flowInfo.before?.icon ? flowIconLabel(flowInfo.before.icon) : 'padrão' }}</p>
      </div>
      <div class="fi-side after">
        <h4>Depois</h4>
        <p v-if="hasDesc"><b>Descrição:</b> {{ flowInfo.after?.description ? flowInfo.after.description : 'vazia' }}</p>
        <p v-if="hasIcon" class="fi-icon"><b>Ícone:</b> <FlowIcon v-if="flowInfo.after?.icon" :icon="flowInfo.after.icon" :size="16" /> {{ flowInfo.after?.icon ? flowIconLabel(flowInfo.after.icon) : 'padrão' }}</p>
      </div>
      <p v-if="p.note" class="fi-note"><i class="pi pi-info-circle" aria-hidden="true" /> {{ p.note }}</p>
    </section>
    <div v-if="p.reconnect?.length" class="reconnect"><b>Rotas novas:</b><span v-for="(r, i) in p.reconnect" :key="i"><code>{{ r.fromName }}</code> → <code>{{ r.toName }}</code></span></div>
    <section v-if="item.change === 'removed' && p.references?.length" aria-label="O que depende disto" class="impact">
      <h4>O que depende disto</h4>
      <ul><li v-for="(reference, i) in p.references" :key="i" :class="{ error: reference.severity === 'error' }"><span class="severity"><i :class="reference.severity === 'error' ? 'pi pi-times-circle' : 'pi pi-exclamation-triangle'" aria-hidden="true" /> {{ reference.severity === 'error' ? 'Erro' : 'Aviso' }}</span> <b>{{ reference.where }}:</b> {{ referenceText(reference) }}</li></ul>
    </section>
  </div>
</template>

<style scoped>
.item-details { font-size: 12px; line-height: 1.45; color: #43566a; overflow-wrap: anywhere; }
p { margin: 4px 0; } ul { padding-left: 18px; margin: 4px 0; }
h4 { margin: 0 0 4px; text-transform: uppercase; font-size: 10px; letter-spacing: .04em; }
.assignments { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr)); gap: 10px; }
.assignment { margin-top: 6px; padding: 10px; background: #f4f7f9; border-radius: 8px; min-width: 0; }
.assignment small { display: block; font-size: 10px; text-transform: uppercase; }.mode { display: block; }
table { width: 100%; border-collapse: collapse; margin: 6px 0; table-layout: fixed; } th, td { padding: 5px; text-align: left; border-bottom: 1px solid var(--line); overflow-wrap: anywhere; }
.missing { color: #7a5200; font-weight: 700; }
.diffs { margin-top: 8px; padding: 8px; background: #f4f7f9; border: 1px solid var(--line); border-radius: 8px; list-style: none; }
.impact { margin-top: 8px; }.impact ul { display: grid; gap: 6px; padding: 0; list-style: none; }
.impact li { padding: 8px; background: #fff6e6; border: 1px solid #f0d49a; border-radius: 8px; color: #5b4310; }
.impact li.error { background: #fff5f5; border-color: #e5b4b4; color: #9a1f24; }
.severity { display: inline-flex; align-items: center; gap: 4px; border-radius: 99px; padding: 1px 6px; background: #fff1d6; color: #7a5200; font-size: 10px; font-weight: 700; }.error .severity { background: #fde4e4; color: #9a1f24; }
.reconnect { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-top: 8px; }.reconnect code { background: #e1f4e8; color: #17653a; padding: 2px 5px; border-radius: 4px; overflow-wrap: anywhere; }
.flow-info { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 210px), 1fr)); gap: 8px; margin-top: 8px; }
.fi-side { padding: 8px 10px; background: #f4f7f9; border-radius: 8px; min-width: 0; }.fi-side.after { background: #eef7f0; }
.fi-icon { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.fi-title, .fi-hint { grid-column: 1 / -1; margin: 0; }.fi-hint { color: #5f6f80; font-size: 11px; }
.fi-note { grid-column: 1 / -1; display: flex; gap: 6px; align-items: flex-start; margin: 0; padding: 8px 10px; background: #fff6e6; border: 1px solid #f0d49a; border-radius: 8px; color: #5b4310; }
.fi-note i { margin-top: 1px; flex: none; }
</style>
