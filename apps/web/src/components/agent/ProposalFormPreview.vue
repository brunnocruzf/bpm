<script setup lang="ts">
/**
 * Pré-visualização da proposta no formulário da etapa (board 22): o campo novo aparece marcado, o formulário real
 * não é tocado. Só leitura.
 */
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import type { AiConversation, AiFieldPreview, FormSchema, Version } from '@/api/types'
import { CHANGE_TAG } from '@/composables/aiAgent'
import { buildFormPreview, validationText } from './proposalModel'

const FIELD_TAG: Record<string, string> = { new: 'NOVO', changed: 'ALTERADO', removed: 'REMOVIDO' }

type Comp = { key?: string; label?: string; type?: string; validate?: AiFieldPreview['validate'] & { required?: boolean }; components?: Comp[]; columns?: { components?: Comp[] }[]; data?: { values?: { label: string; value: string }[] }; values?: { label: string; value: string }[]; parent?: string; parentLabel?: string }

const props = defineProps<{ version: Version; conversation: AiConversation; selected: string[]; focusId: string | null; schemas: Record<string, FormSchema> }>()
const emit = defineEmits<{ exit: [] }>()

const items = computed(() => props.conversation.proposal?.items ?? [])
const formItems = computed(() => items.value.filter((i) => i.type === 'form_field'))
/** Etapas com formulário: as do rascunho (com o nome novo, se a proposta a renomeia) mais as etapas novas que a proposta cria. */
const stages = computed(() => {
  const renames = new Map(items.value.filter((i) => i.type === 'stage' && i.change === 'changed' && i.preview.stageKey && i.preview.name).map((i) => [i.preview.stageKey!, i.preview.name!]))
  const list: { key: string; name: string; was?: string; change: 'new' | 'changed' | null; formKey: string | null }[] = props.version.stages
    .filter((s) => s.type === 'user_task')
    .map((s) => {
      const now = renames.get(s.key)
      return { key: s.key, name: now ?? s.name, ...(now && now !== s.name ? { was: s.name } : {}), change: formItems.value.some((i) => i.preview.stageKey === s.key) || now ? 'changed' as const : null, formKey: s.form?.formKey ?? null }
    })
  for (const i of items.value) {
    if (i.type === 'stage' && i.change === 'new' && i.preview.stageKey && !list.some((s) => s.key === i.preview.stageKey)) list.push({ key: i.preview.stageKey, name: i.preview.name ?? i.label, change: 'new', formKey: null })
  }
  return list
})
const stageKey = ref<string | null>(null)
watch(() => [props.focusId, props.conversation.id], () => {
  const focused = formItems.value.find((i) => i.id === props.focusId)
  stageKey.value = focused?.preview.stageKey ?? stageKey.value ?? formItems.value[0]?.preview.stageKey ?? stages.value[0]?.key ?? null
}, { immediate: true })
const root = ref<HTMLElement | null>(null)
const current = computed(() => stages.value.find((s) => s.key === stageKey.value) ?? null)

function flatten(list: Comp[] | undefined, out: Comp[] = [], parent?: Comp): Comp[] {
  for (const c of list ?? []) {
    if (c.key && c.type && !['panel', 'columns', 'fieldset', 'well', 'button', 'htmlelement', 'content'].includes(c.type)) out.push({ ...c, ...(parent ? { parent: parent.key, parentLabel: parent.label } : {}) })
    flatten(c.components, out, c.type === 'datagrid' ? c : parent)
    for (const col of c.columns ?? []) flatten(col.components, out, parent)
  }
  return out
}
const fields = computed(() => {
  const existing = current.value?.formKey ? flatten(props.schemas[current.value.formKey]?.components).map((c) => ({ key: c.key!, label: c.label || c.key!, type: c.type!, required: !!c.validate?.required, parent: c.parent, parentLabel: c.parentLabel, options: c.data?.values ?? c.values })) : []
  return buildFormPreview(existing, items.value, stageKey.value, props.selected)
})
const newCount = computed(() => fields.value.filter((f) => f.change).length)
const focusItem = computed(() => {
  const i = items.value.findIndex((it) => it.id === props.focusId)
  return i >= 0 ? i + 1 : null
})
const TYPE_LABEL: Record<string, string> = { textfield: 'Texto', textarea: 'Texto longo', number: 'Número', currency: 'Valor em R$', select: 'Lista', radio: 'Opções', selectboxes: 'Múltipla escolha', checkbox: 'Sim ou não', datetime: 'Data e hora', day: 'Data', email: 'E-mail', file: 'Anexo', phoneNumber: 'Telefone', time: 'Hora', cpf: 'CPF', cnpj: 'CNPJ', cep: 'CEP', consent: 'Ciência', datagrid: 'Tabela' }
const example: Record<string, string> = { currency: 'R$ 0,00', phoneNumber: '(00) 00000-0000', time: '--:--', cpf: '000.000.000-00', cnpj: '00.000.000/0000-00', cep: '00000-000', file: 'Selecionar arquivo' }
const typeLabel = (t: string) => TYPE_LABEL[t] ?? 'Campo'
const focusField = computed(() => items.value.find((i) => i.id === props.focusId && i.type === 'form_field')?.preview.field?.key ?? null)
/** o campo do item em foco pode estar abaixo da dobra: traz para a vista, sem animação */
function reveal() { void nextTick(() => root.value?.querySelector('[data-focus="true"]')?.scrollIntoView?.({ block: "center" })) }
watch([stageKey, focusField], reveal)
onMounted(reveal)
</script>

<template>
  <section ref="root" class="pf" aria-label="Pré-visualização da proposta no formulário">
    <div class="ag-pv" role="status">
      <i class="pi pi-eye" aria-hidden="true" />
      <div><b>Pré-visualização da proposta. Nada foi aplicado ao rascunho.</b><span v-if="focusItem"> Item {{ focusItem }} em foco.</span></div>
      <span class="sp" />
      <button class="tm-btn small" type="button" @click="emit('exit')"><i class="pi pi-times" aria-hidden="true" /> Sair da pré-visualização</button>
    </div>
    <div class="pf-grid">
      <nav class="pf-list" aria-label="Formulários por etapa">
        <b class="pf-h">Formulários por etapa</b>
        <button v-for="(s, i) in stages" :key="s.key" type="button" class="pf-st" :class="{ act: s.key === stageKey }" :aria-current="s.key === stageKey ? 'true' : undefined" @click="stageKey = s.key">
          <span class="ag-n" aria-hidden="true">{{ i + 1 }}</span><span class="pf-name">{{ s.name }}<small v-if="s.was" class="pf-was">antes: {{ s.was }}</small></span>
          <span v-if="s.change" class="ag-tag" :class="CHANGE_TAG[s.change].cls">{{ CHANGE_TAG[s.change].label }}</span>
        </button>
      </nav>
      <div class="pf-form">
        <h3>{{ current?.name }}<small v-if="current?.was" class="pf-was"> (antes: {{ current.was }})</small></h3>
        <p class="tm-muted">Formulário da etapa · {{ newCount }} {{ newCount === 1 ? 'campo' : 'campos' }} na proposta</p>
        <p v-if="!fields.length" class="tm-muted">Este formulário ainda não tem campos.</p>
        <div v-for="f in fields" :key="f.key" class="ag-fld" :data-focus="f.key === focusField" :class="[f.change ? CHANGE_TAG[f.change].cls : '', { dim: f.dimmed }]">
          <span v-if="f.change" class="ag-tag tagpos" :class="CHANGE_TAG[f.change].cls">{{ FIELD_TAG[f.change] }}</span>
          <span class="pf-label" :class="{ del: f.change === 'removed' }">{{ f.label }}<abbr v-if="f.required" title="obrigatório"> *</abbr></span>
          <small v-if="f.parent" class="tm-muted">Tabela: {{ f.parentLabel ?? f.parent }}</small>
          <div v-if="['radio', 'selectboxes'].includes(f.type)" class="pf-options" aria-label="Opções"><span v-for="option in f.options" :key="option.value"><span aria-hidden="true">{{ f.type === 'radio' ? '○' : '□' }}</span> {{ option.label }}</span></div>
          <div v-else-if="f.type === 'select'" class="pf-box pf-control" aria-label="Opções">{{ f.options?.map(o => o.label).join(' · ') }} <i class="pi pi-chevron-down" aria-hidden="true" /></div>
          <div v-else-if="['checkbox', 'consent'].includes(f.type)" class="pf-box pf-control" aria-hidden="true">□ {{ f.type === 'consent' ? 'Li e estou ciente' : 'Sim ou não' }}</div>
          <div v-else class="pf-box pf-control">{{ f.calculation ?? example[f.type] ?? f.placeholder }}</div>
          <small class="tm-muted">{{ typeLabel(f.type) }}<template v-if="f.required">, obrigatório</template>.</small>
          <small v-if="f.description" class="tm-muted">{{ f.description }}</small>
          <small v-if="f.visible" class="pf-rule">{{ f.visible }}</small>
          <small v-if="f.validateText || f.validate" class="pf-rule">{{ f.validateText ?? validationText(f.validate) }}</small>
          <ul v-if="f.diffs?.length" class="pf-diff" aria-label="O que muda neste campo">
            <li v-for="d in f.diffs" :key="d.prop"><b>{{ d.title }}:</b> <span class="pf-old">{{ d.before }}</span><span class="tm-sr-only"> mudaria para </span><i class="pi pi-arrow-right" aria-hidden="true" /> <span class="pf-new">{{ d.after }}</span></li>
          </ul>
        </div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.pf { background: #fff; border: 1px solid var(--line); border-radius: 12px; padding-bottom: 14px; }
.ag-pv { position: sticky; top: 72px; z-index: 5; display: flex; align-items: center; gap: 12px; padding: 10px 14px; border: 1px solid #c7dbee; background: #eef5fb; border-radius: 10px; color: #27465f; font-size: 12.5px; margin: 12px; flex-wrap: wrap; }
.ag-pv b { color: #1d3a52; }
.ag-pv .sp { flex: 1; }
.pf-grid { display: grid; grid-template-columns: 260px minmax(0, 1fr); gap: 14px; padding: 0 12px; align-items: start; }
@media (max-width: 760px) { .pf-grid { grid-template-columns: 1fr; } }
.pf-list { display: grid; gap: 2px; padding: 6px; border: 1px solid var(--line); border-radius: 10px; }
.pf-h { font-size: 11px; color: #43566a; padding: 6px 8px; text-transform: uppercase; letter-spacing: 0.03em; }
.pf-st { display: flex; gap: 8px; align-items: center; padding: 9px 10px; border-radius: 8px; font: inherit; font-size: 12.5px; color: #344455; background: none; border: 0; text-align: left; cursor: pointer; }
.pf-st:hover { background: var(--brand-softer); }
.pf-st:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 1px; }
.pf-st.act { background: var(--brand-soft); font-weight: 700; color: var(--brand-text); }
.pf-name { flex: 1; min-width: 0; }
.pf-form h3 { margin: 0 0 2px; font-size: 14px; }
.pf-form > p { margin: 0 0 10px; font-size: 12px; }
.ag-fld { position: relative; padding: 12px 14px; border-radius: 10px; border: 2px solid transparent; margin-bottom: 10px; display: grid; gap: 6px; }
.ag-fld.new { border-color: #1f8a4c; background: #f1fbf5; }
.ag-fld.chg { border-color: #b9770e; background: #fffaf0; }
.ag-fld.del { border-color: #c0392b; background: #fff5f5; border-style: dashed; }
.ag-fld.dim { opacity: 0.55; }
.ag-fld .tagpos { position: absolute; top: -10px; right: 10px; margin: 0; }
.pf-label { font-size: 12px; font-weight: 700; color: #43566a; }
.pf-label.del { text-decoration: line-through; }
.pf-box { display: block; height: 34px; border: 1px solid var(--line-strong); border-radius: 8px; background: #fff; }
.pf-control { min-height: 34px; height: auto; padding: 8px 10px; box-sizing: border-box; font-size: 12px; color: #5f6f80; overflow-wrap: anywhere; }
.pf-options { display: grid; gap: 6px; font-size: 12px; color: #43566a; }
.pf-rule { color: #43566a; }
.ag-n { display: inline-grid; place-items: center; width: 18px; height: 18px; border-radius: 50%; background: #e6ecf1; color: #43566a; font-size: 10.5px; font-weight: 700; flex: none; }
.ag-tag { display: inline-block; padding: 1px 7px; border-radius: 99px; font-size: 10.5px; font-weight: 700; letter-spacing: 0.02em; }
.pf-was { display: block; font-weight: 400; font-size: 11px; color: #5f6f80; }
h3 .pf-was { display: inline; }
.pf-diff { list-style: none; margin: 4px 0 0; padding: 6px 8px; border-radius: 8px; background: #f4f7f9; border: 1px solid var(--line); display: grid; gap: 3px; font-size: 12px; color: #43566a; }
.pf-diff i { font-size: 10px; margin: 0 4px; }
.pf-old { text-decoration: line-through; color: #7a5200; }
.pf-new { font-weight: 700; }
.ag-tag.new { background: #e1f4e8; color: #17653a; }
.ag-tag.chg { background: #fff1d6; color: #7a5200; }
.ag-tag.del { background: #fde4e4; color: #9a1f24; }
</style>
