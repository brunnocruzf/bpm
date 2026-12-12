<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import type { Stage, StageAddType, ValidationProblem } from '@/api/types'
import { STAGE_TYPE_LABELS } from '@/composables/format'
import { STAGE_ADD } from './stageAdd'
import { useSession } from '@/stores/session'
import { usePublishedFlows } from '@/components/callflow/calledFlow'

const props = defineProps<{ stages: Stage[]; selectedKey: string | null; problems: ValidationProblem[]; editable: boolean }>()
const emit = defineEmits<{ select: [key: string]; add: [type: StageAddType]; reorder: [keys: string[]] }>()
const session = useSession()

const ICONS: Record<string, string> = {
  start: 'pi-play-circle', user_task: 'pi-user', exclusive_gateway: 'pi-question-circle', parallel_gateway: 'pi-clone',
  service_task: 'pi-cog', timer: 'pi-clock', end: 'pi-stop-circle',
}

const dragKey = ref<string | null>(null)
const overKey = ref<string | null>(null)

function problemsFor(key: string) {
  return props.problems.filter((p) => p.stageKey === key && p.severity === 'error').length
}

function onDrop(target: Stage) {
  if (!dragKey.value || dragKey.value === target.key) return
  const keys = props.stages.map((s) => s.key).filter((k) => k !== dragKey.value)
  keys.splice(keys.indexOf(target.key), 0, dragKey.value)
  emit('reorder', keys)
  dragKey.value = null
  overKey.value = null
}

const numbers = computed(() => {
  let n = 0
  return Object.fromEntries(props.stages.map((s) => [s.key, s.type === 'start' ? '▶' : s.type === 'end' ? '■' : String(++n)]))
})

const ADD = STAGE_ADD

const { flows: publishedFlows, load: loadFlows } = usePublishedFlows()
watch(() => props.stages.some((s) => s.config?.callFlow), (has) => { if (has) void loadFlows() }, { immediate: true })

/** N11: subtítulo de uma aprovação múltipla ("Aprovação múltipla · Comitê"). */
function approvalKind(s: Stage): string | null {
  const call = s.type === 'service_task' ? s.config?.callFlow : null
  if (call) {
    const name = publishedFlows.value.find((f) => f.key === call.flowKey)?.name ?? call.flowKey
    return 'Chamar fluxo' + (name ? ' · ' + name : '')
  }
  const m = s.type === 'user_task' ? s.config?.multiApproval : null
  if (!m) return null
  const who = m.approvers?.source === 'group' && m.approvers.group ? session.groupName(m.approvers.group)
    : m.approvers?.source === 'list' ? `lista fixa (${m.approvers.users?.length ?? 0})`
      : m.approvers?.source === 'field' ? 'pelo campo do formulário' : ''
  return 'Aprovação múltipla' + (who ? ' · ' + who : '')
}

// grupo "Adicionar…" recolhível em duas posições (acima e abaixo da lista): abrir uma recolhe a outra.
// Padrão: só o de baixo aberto; a escolha fica guardada por usuário no navegador.
type Where = 'top' | 'bottom' | 'none'
const ACTIONS_KEY = computed(() => `bpm-editor-actions:${session.me?.id ?? 'anon'}`)
function readOpen(): Where {
  try {
    const v = localStorage.getItem(ACTIONS_KEY.value)
    if (v === 'top' || v === 'bottom' || v === 'none') return v
  } catch { /* sem storage: padrão */ }
  return 'bottom'
}
const openAt = ref<Where>(readOpen())
function toggleActions(where: 'top' | 'bottom') {
  openAt.value = openAt.value === where ? 'none' : where
  try { localStorage.setItem(ACTIONS_KEY.value, openAt.value) } catch { /* sem storage */ }
}
</script>

<template>
  <section class="tm-panel stage-panel">
    <div class="tm-panel-head">
      <div><div class="tm-panel-title">Etapas do processo</div><div class="tm-panel-caption">Selecione para configurar{{ editable ? ' · arraste para reordenar' : '' }}</div></div>
      <span class="tm-pill neutral">{{ stages.length }}</span>
    </div>
    <div v-if="editable" class="add-zone top">
      <button class="add-toggle" :aria-expanded="openAt === 'top'" aria-controls="stage-add-group-top" @click="toggleActions('top')"><i class="pi" :class="openAt === 'top' ? 'pi-angle-double-up' : 'pi-angle-double-down'" aria-hidden="true" /> {{ openAt === 'top' ? 'Recolher ações' : 'Expandir ações' }}</button>
      <div v-show="openAt === 'top'" id="stage-add-group-top" class="add-group">
        <button v-for="a in ADD" :key="a.type" class="add-btn" @click="emit('add', a.type)"><i class="pi" :class="a.icon" aria-hidden="true" /> <span>{{ a.label }}</span></button>
      </div>
    </div>
    <div class="stage-list" data-tour="etapas-lista">
      <button
        v-for="s in stages"
        :key="s.key"
        class="step-card" :data-tour="s.key === 'avaliar' ? 'etapa-avaliar' : undefined"
        :class="{ selected: s.key === selectedKey, over: overKey === s.key }"
        :draggable="editable && s.type !== 'start'"
        @click="emit('select', s.key)"
        @dragstart="dragKey = s.key"
        @dragover.prevent="overKey = s.key"
        @dragleave="overKey = null"
        @drop.prevent="onDrop(s)"
      >
        <span class="step-num" :class="s.type">{{ numbers[s.key] }}</span>
        <span class="step-meta">
          <span class="step-name">{{ s.name }}</span>
          <span class="step-kind"><i class="pi" :class="s.config?.callFlow ? 'pi-sitemap' : approvalKind(s) ? 'pi-users' : ICONS[s.type]" /> {{ approvalKind(s) ?? STAGE_TYPE_LABELS[s.type] }}<template v-if="s.lane && !approvalKind(s)"> · {{ session.groupName(s.lane) }}</template></span>
          <span v-if="s.type === 'user_task'" class="step-form" :class="{ missing: !s.form || s.form.fieldCount === 0 }">
            <i class="pi" :class="s.form && s.form.fieldCount ? 'pi-file' : 'pi-exclamation-circle'" />
            {{ s.form ? (s.form.fieldCount ? `${s.form.title} · ${s.form.fieldCount} campo(s)` : 'Configurar formulário') : 'Sem formulário' }}
          </span>
        </span>
        <span v-if="problemsFor(s.key)" class="step-err" v-tooltip="'Há problemas de validação nesta etapa'">{{ problemsFor(s.key) }}</span>
      </button>
    </div>
    <div v-if="editable" class="add-zone">
      <div v-show="openAt === 'bottom'" id="stage-add-group" class="add-group">
        <button v-for="a in ADD" :key="a.type" class="add-btn" @click="emit('add', a.type)"><i class="pi" :class="a.icon" aria-hidden="true" /> <span>{{ a.label }}</span></button>
      </div>
      <button class="add-toggle" :aria-expanded="openAt === 'bottom'" aria-controls="stage-add-group" @click="toggleActions('bottom')"><i class="pi" :class="openAt === 'bottom' ? 'pi-angle-double-up' : 'pi-angle-double-down'" aria-hidden="true" /> {{ openAt === 'bottom' ? 'Recolher ações' : 'Expandir ações' }}</button>
    </div>
  </section>
</template>

<style scoped>
.stage-panel { padding-bottom: 0; align-self: stretch; display: flex; flex-direction: column; min-height: 0; }
.stage-list { flex: 1 1 auto; min-height: 0; padding: 10px 8px 6px; max-height: 62vh; overflow: auto; }
.step-card {
  position: relative; width: 100%; display: flex; align-items: flex-start; gap: 10px; text-align: left; padding: 10px 9px;
  border: 1px solid transparent; border-radius: 8px; color: #47586a; background: transparent; cursor: pointer; font-family: inherit;
}
.step-card:hover { background: #f7fafb; }
.step-card.selected { border-color: #b6dadd; background: #eef8f8; }
.step-card.over { border-top: 2px solid var(--brand); }
.step-num { width: 24px; height: 24px; display: grid; place-items: center; border-radius: 7px; color: #627385; background: #edf1f4; font-size: 10px; font-weight: 750; flex: 0 0 auto; }
.step-num.exclusive_gateway, .step-num.parallel_gateway { transform: rotate(45deg) scale(0.85); }
.step-card.selected .step-num { color: var(--on-brand); background: var(--brand); }
.step-meta { min-width: 0; flex: 1; display: flex; flex-direction: column; }
.step-name { color: #344659; font-size: 12px; font-weight: 700; line-height: 1.35; }
.step-kind { color: #8794a0; font-size: 10px; margin-top: 3px; }
.step-kind .pi { font-size: 10px; }
.step-form { display: flex; align-items: center; gap: 4px; margin-top: 6px; color: var(--brand-text); font-size: 10px; font-weight: 650; }
.step-form .pi { font-size: 10px; }
.step-form.missing { color: #a77831; }
.step-err { min-width: 18px; height: 18px; border-radius: 9px; background: var(--red-soft); color: var(--red); font-size: 10px; font-weight: 800; display: grid; place-items: center; }
/* sempre visível: no editor em colunas fica fixo no pé da coluna, fora da rolagem da lista */
.add-zone { flex: none; display: flex; flex-direction: column; border-top: 1px solid #d6dee6; background: inherit; box-shadow: 0 -6px 10px rgba(25, 46, 68, 0.04); }
.add-group { display: flex; flex-direction: column; gap: 6px; padding: 8px 8px 4px; max-height: 45%; max-height: min(45vh, 300px); overflow-y: auto; }
/* a barra de cima fica entre o cabeçalho e a lista, com a linha na base */
.add-zone.top { border-top: 0; border-bottom: 1px solid #d6dee6; box-shadow: none; }
.add-toggle { height: 34px; display: flex; align-items: center; justify-content: center; gap: 8px; border: 0; background: transparent; color: #4d6074; font: inherit; font-size: 12px; font-weight: 650; cursor: pointer; }
.add-toggle:hover { background: #fff; color: var(--brand-text); }
.add-btn {
  flex: none; width: 100%; display: flex; align-items: center; gap: 8px; height: 32px; border: 1px dashed #cbd5dd; border-radius: 7px; color: #607282;
  background: #fff; padding: 0 10px; font-size: 12px; font-weight: 650; cursor: pointer; font-family: inherit;
}
.add-btn span { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.add-btn .pi { flex: none; }
.add-btn:hover { border-color: var(--brand-line); color: var(--brand-text); background: var(--brand-softer); }
</style>
