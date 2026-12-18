<script setup lang="ts">
/**
 * Abas Etapas e Formulários do editor de fluxos (opção E suave): um painel com as áreas separadas por linhas finas.
 * Etapas: lista · configuração (abas Etapa | Campo) · construtor. Formulários: lista · construtor.
 * A lista recolhe para um trilho de 56 px. Só apresenta: os estados vivem no FlowEditorView, que trata os eventos.
 */
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import type { Condition, FormSchema, Stage, StageAddType, ValidationProblem, Version, FieldInfo } from '@/api/types'
import { useSession } from '@/stores/session'
import StageList from './StageList.vue'
import { STAGE_ADD } from './stageAdd'
import StageSettings from './StageSettings.vue'
import FormBuilderPanel from '@/components/forms/FormBuilderPanel.vue'
import FormRenderer from '@/components/forms/FormRenderer.vue'
import DecisionTableViewer from '@/components/decision/DecisionTableViewer.vue'
import type { DecisionTableDetail } from '@/components/decision/types'
import { loadPublishedDecisionTable } from '@/components/decision/published'
import ApprovalResultInfo from '@/components/approval/ApprovalResultInfo.vue'
import CallFlowMapping from '@/components/callflow/CallFlowMapping.vue'
import { useRouter } from 'vue-router'

const props = defineProps<{
  mode: 'stages' | 'forms'
  version: Version
  stage: Stage | null
  selectedKey: string | null
  problems: ValidationProblem[]
  editable: boolean
  /** `/definitions/{key}/versions/{n}` */
  base: string
  schemas: Record<string, FormSchema>
  pending: Record<string, FormSchema>
  /** recria o construtor quando o schema muda por fora dele */
  builderRev: number
  /** pré-visualização "como usuário" (aba Formulários) */
  preview: boolean
}>()
const emit = defineEmits<{
  select: [key: string]
  add: [type: StageAddType]
  reorder: [keys: string[]]
  update: [attrs: Record<string, unknown>]
  delete: []
  transitions: [t: { target: string; condition: Condition | null; isDefault: boolean; label: string | null }[]]
  builderChange: [formKey: string, schema: FormSchema]
  saveForm: [formKey: string]
  openJson: [formKey: string]
  openLibrary: []
  togglePreview: []
  openForm: []
}>()
const session = useSession()

const humanStages = computed(() => props.version.stages.filter((s) => s.type === 'user_task'))
const form = computed(() => (props.stage?.type === 'user_task' ? props.stage.form ?? null : null))
const formKey = computed(() => form.value?.formKey ?? '')
// a chave do construtor é a mesma de antes em cada aba: o layout não recria o Form.io
const builderKey = computed(() => `${props.version.version}:${formKey.value}${props.mode === 'forms' ? ':full' : ''}:${props.builderRev}`)

// ---------- lista recolhível (por usuário e por aba, no navegador) ----------
const navKey = computed(() => `bpm-editor-nav:${session.me?.id ?? 'anon'}:${props.mode}`)
function readCollapsed(): boolean {
  try { return localStorage.getItem(navKey.value) === '1' } catch { return false }
}

const router = useRouter()
const activeDecisionTable = ref<DecisionTableDetail | null>(null)
const decisionTableId = computed(() => {
  return props.stage?.config?.assignment?.decisionTableId || props.stage?.config?.decision?.decisionTableId || null
})

watch(decisionTableId, async (id) => {
  if (!id) { activeDecisionTable.value = null; return }
  try {
    activeDecisionTable.value = await loadPublishedDecisionTable(id)
  } catch {
    activeDecisionTable.value = null
  }
}, { immediate: true })

function openRule(id: string) {
  router.push({ name: 'admin-decision-table-detail', params: { id } })
}

const collapsed = ref(readCollapsed())
watch(navKey, () => (collapsed.value = readCollapsed()))
function toggleList() {
  collapsed.value = !collapsed.value
  try { localStorage.setItem(navKey.value, collapsed.value ? '1' : '0') } catch { /* sem storage */ }
}
const railAddOpen = ref(false)
const railPop = ref({ left: 0, top: 0 })
function toggleRailAdd(e: MouseEvent) {
  if (!railAddOpen.value) {
    const r = (e.currentTarget as HTMLElement).getBoundingClientRect()
    // o popover é fixo (a lista rola e cortaria): abre ao lado do botão, sem passar da janela
    railPop.value = { left: r.right + 8, top: Math.max(8, Math.min(r.top, window.innerHeight - 260)) }
  }
  railAddOpen.value = !railAddOpen.value
}
const railItems = computed(() => (props.mode === 'stages' ? props.version.stages : humanStages.value))
const railNumbers = computed(() => {
  let n = 0
  return Object.fromEntries(props.version.stages.map((s) => [s.key, s.type === 'start' ? '▶' : s.type === 'end' ? '■' : String(++n)]))
})

// ---------- mapeamento visual da integração (De/para) ----------
const integrationDrag = ref('');
const collapsedIntegrationGroups = ref<Record<string, boolean>>({});
const searchQuery = ref('');
const priorIntegrationGroups = computed(() => {
  const stagePos = props.stage?.position
  if (stagePos == null) return []
  return props.version.stages.filter((s) => s.type === 'user_task' && s.position < stagePos)
  .sort((a, b) => a.position - b.position)
  .map((stage) => ({
    stage,
    fields: props.version.fields.filter((field) => field.stages.includes(stage.key)),
  }))
  .filter((group) => group.fields.length > 0)
})
const integrationMap = computed<Record<string, string>>(() => props.stage?.config?.inputMap ?? {});
const integrationOperation = computed(() => props.stage?.type === 'service_task'
  ? session.meta?.serviceOperations.find((op) => op.key === props.stage?.config?.operation) ?? null
  : null);
const priorIntegrationFields = computed(() => priorIntegrationGroups.value.flatMap((group) => group.fields));
const allIntegrationGroupsCollapsed = computed(() => priorIntegrationGroups.value.length > 0
  && priorIntegrationGroups.value.every((group) => collapsedIntegrationGroups.value[group.stage.key]));
const searchActive = computed(() => searchQuery.value.trim().length > 0)
const visibleIntegrationGroups = computed(() => {
  const q = searchQuery.value.toLowerCase().trim()
  if (!q) return priorIntegrationGroups.value
  return priorIntegrationGroups.value
    .map((group) => ({
      stage: group.stage,
      fields: group.fields.filter((f: FieldInfo) => f.label.toLowerCase().includes(q) || f.key.toLowerCase().includes(q)),
    }))
    .filter((group) => group.fields.length > 0)
})
function mapIntegration(target: string, field: string) {
  if (!props.stage || !props.editable) return
  const next = { ...integrationMap.value }
  if (field) next[target] = field
  else delete next[target]
  emit('update', { config: { ...props.stage.config, inputMap: next } })
}
function toggleIntegrationGroup(stageKey: string) {
  collapsedIntegrationGroups.value = {
    ...collapsedIntegrationGroups.value,
    [stageKey]: !collapsedIntegrationGroups.value[stageKey],
  }
}
function setAllIntegrationGroups(collapsed: boolean) {
  collapsedIntegrationGroups.value = Object.fromEntries(priorIntegrationGroups.value.map((group) => [group.stage.key, collapsed]))
}

// ---------- propriedades do campo: drawer à direita (montado sempre; o construtor põe a janela do Form.io nele) ----------
const fieldHost = ref<HTMLElement | null>(null)
const drawerEl = ref<HTMLElement | null>(null)
const fieldOpen = ref(false)
const fieldTitle = ref('')
const fieldType = ref('')
let stopLabel: (() => void) | null = null
const PV_KEY = 'bpm-editor-field-preview'
const previewOn = ref((() => { try { return localStorage.getItem(PV_KEY) !== '0' } catch { return true } })())
function togglePreview() {
  previewOn.value = !previewOn.value
  try { localStorage.setItem(PV_KEY, previewOn.value ? '1' : '0') } catch { /* sem storage */ }
}
let opener: HTMLElement | null = null
function onEditing(open: boolean) {
  if (open) {
    opener = document.activeElement as HTMLElement | null
    fieldOpen.value = true
    // o título do campo vem do cabeçalho da janela do Form.io
    const attachLabel = (tries = 0) => {
      const label = fieldHost.value?.querySelector<HTMLInputElement>('input[name="data[label]"]')
      if (!label) { if (tries < 30 && fieldOpen.value) setTimeout(() => attachLabel(tries + 1), 50); return }
      const sync = () => { fieldTitle.value = label.value.trim() }
      if (!label.value && tries < 30 && fieldOpen.value) { setTimeout(() => attachLabel(tries + 1), 50); return } // o Form.io preenche o valor um instante depois
      sync()
      label.addEventListener('input', sync)
      stopLabel = () => label.removeEventListener('input', sync)
    }
    attachLabel()
    void nextTick(() => {
      fieldType.value = fieldHost.value?.querySelector('.tm-cmp-title h2')?.textContent?.replace(/^[^:]*:\s*/, '') ?? ''
      drawerEl.value?.querySelector<HTMLElement>('input[name="data[label]"], input, button')?.focus()
    })
  } else {
    fieldOpen.value = false
    stopLabel?.()
    stopLabel = null
    fieldTitle.value = ''
    fieldType.value = ''
    if (opener?.isConnected) opener.focus?.()
    opener = null
  }
}
watch(fieldOpen, (open) => { document.documentElement.style.overflow = open ? 'hidden' : '' })
onBeforeUnmount(() => { document.documentElement.style.overflow = '' })
/** Esc, o X e Cancelar cancelam a edição (o fundo escurecido é só visual: um clique acidental perderia o que foi digitado) (o botão Cancelar do Form.io descarta o que não foi aplicado) */
function closeDrawer() {
  fieldHost.value?.querySelector<HTMLElement>('[ref="cancelButton"]')?.click()
}
/** foco preso no drawer */
function onDrawerKey(e: KeyboardEvent) {
  if (e.key === 'Escape') { e.stopPropagation(); closeDrawer(); return }
  if (e.key !== 'Tab' || !drawerEl.value) return
  const items = [...drawerEl.value.querySelectorAll<HTMLElement>('a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])')].filter((el) => el.offsetParent !== null)
  if (!items.length) return
  const first = items[0]
  const last = items[items.length - 1]
  if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus() }
  else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus() }
}
</script>

<template>
  <div class="ed" data-tour="formularios-visao" :class="[mode, { collapsed }]">
    <!-- 1: lista -->
    <section class="tm-panel ed-list" data-tour="etapas-lista" :aria-label="mode === 'stages' ? 'Etapas do processo' : 'Formulários do fluxo'">
      <div class="tm-panel-head">
        <div v-if="!collapsed" class="head-text">
          <div class="tm-panel-title"><span class="tm-col-step" aria-hidden="true">1</span>{{ mode === 'stages' ? 'Etapas do processo' : 'Formulários do fluxo' }}</div>
          <div class="tm-panel-caption">{{ mode === 'stages' ? `Selecione para configurar${editable ? ' · arraste para reordenar' : ''}` : 'Cada formulário pertence a uma etapa' }}</div>
        </div>
        <button class="tm-btn icon small ghost" :aria-label="collapsed ? 'Mostrar a lista' : 'Recolher a lista'" :aria-expanded="!collapsed" v-tooltip.right="collapsed ? 'Mostrar a lista' : 'Recolher a lista'" @click="toggleList"><i class="pi" :class="collapsed ? 'pi-angle-double-right' : 'pi-angle-double-left'" aria-hidden="true" /></button>
      </div>
      <div class="scroll" :class="{ 'scroll-fill': mode === 'stages' && !collapsed }">
        <div v-if="collapsed" class="rail">
          <div v-if="mode === 'stages' && editable" class="rail-add" @keydown.esc.stop="railAddOpen = false" @focusout="(e) => { if (!(e.currentTarget as HTMLElement).contains(e.relatedTarget as Node)) railAddOpen = false }">
            <button class="rail-item" aria-label="Adicionar etapa" aria-haspopup="true" :aria-expanded="railAddOpen" v-tooltip.right="'Adicionar etapa'" @click="toggleRailAdd"><i class="pi pi-plus" aria-hidden="true" /></button>
            <div v-if="railAddOpen" class="rail-pop" role="menu" :style="{ left: railPop.left + 'px', top: railPop.top + 'px' }" @keydown.esc.stop="railAddOpen = false">
              <button v-for="a in STAGE_ADD" :key="a.type" class="add-btn" role="menuitem" @click="emit('add', a.type); railAddOpen = false"><i class="pi" :class="a.icon" aria-hidden="true" /> <span>{{ a.label }}</span></button>
            </div>
          </div>
          <button v-for="s in railItems" :key="s.key" class="rail-item" :data-tour="s.key === 'avaliar' ? 'etapa-avaliar' : s.key === version.openingStageKey ? 'formulario-cadastro' : undefined" :class="{ selected: s.key === selectedKey }" :title="s.name" :aria-label="s.name" :aria-current="s.key === selectedKey ? 'true' : undefined" @click="emit('select', s.key)">{{ railNumbers[s.key] }}</button>
        </div>
        <StageList v-else-if="mode === 'stages'" class="list-bare" :stages="version.stages" :selected-key="selectedKey" :problems="problems" :editable="editable" @select="(k) => emit('select', k)" @add="(t) => emit('add', t)" @reorder="(k) => emit('reorder', k)" />
        <div v-else class="forms-list">
          <button v-for="s in humanStages" :key="s.key" class="form-item" :data-tour="s.key === version.openingStageKey ? 'formulario-cadastro' : undefined" :class="{ selected: s.key === selectedKey }" :aria-current="s.key === selectedKey ? 'true' : undefined" @click="emit('select', s.key)">
            <strong><i class="pi pi-file" aria-hidden="true" /> {{ s.form?.title }}</strong>
            <span>Etapa: {{ s.name }} · {{ s.form?.fieldCount ?? 0 }} campo(s){{ pending[s.form?.formKey ?? ''] ? ' · não salvo' : '' }}</span>
          </button>
        </div>
      </div>
    </section>

    <!-- 2: configuração da etapa, com a aba Campo (só na aba Etapas) -->
    <section v-if="mode === 'stages' && stage" class="tm-panel ed-config" aria-label="Configuração">
      <div class="tm-panel-head">
        <div class="head-text">
          <div class="tm-panel-title"><span class="tm-col-step" aria-hidden="true">2</span>Configuração</div>
        </div>
        <button v-if="editable && stage.type !== 'start'" class="tm-btn ghost small danger" @click="emit('delete')"><i class="pi pi-trash" aria-hidden="true" /> Excluir</button>
      </div>
      <div class="scroll">
        <StageSettings
          class="settings-bare"
          :stage="stage"
          :stages="version.stages"
          :fields="version.fields"
          :virtual-fields="version.virtualFields"
          :flow-key="version.catalog.key"
          :user-fields="version.userFields"
          :editable="editable"
          :is-opening="version.openingStageKey === stage.key"
          :api-base="base"
          @update="(a) => emit('update', a)"
          @delete="emit('delete')"
          @transitions="(t) => emit('transitions', t)"
          @open-form="emit('openForm')"
        />
      </div>
    </section>

    
    <!-- 3: construtor ou regra de decisão publicada -->
    <section v-if="stage && activeDecisionTable" class="tm-panel ed-builder" aria-label="A regra, como está publicada">
      <div class="tm-panel-head">
        <div class="head-text">
          <div class="tm-panel-title"><span class="tm-col-step" aria-hidden="true">{{ mode === 'stages' ? 3 : 2 }}</span><span class="ell">A regra, como está publicada</span></div>
          <div class="tm-panel-caption">Só leitura aqui · edite em Regras de decisão</div>
        </div>
        <div class="tm-actions">
          <button type="button" class="tm-btn small" @click="openRule(activeDecisionTable.id)">Abrir a regra</button>
        </div>
      </div>
      <div class="scroll builder-body">
        <DecisionTableViewer :table="activeDecisionTable" @open-rule="openRule" />
      </div>
    </section>

    <!-- 3: dados que vão e voltam (Chamar fluxo) -->
    <section v-else-if="stage && stage.type === 'service_task' && stage.config?.callFlow" class="tm-panel ed-builder" aria-label="Dados que vão e voltam">
      <div class="tm-panel-head">
        <div class="head-text">
          <div class="tm-panel-title"><span class="tm-col-step" aria-hidden="true">{{ mode === 'stages' ? 3 : 2 }}</span><span class="ell">Dados que vão e voltam</span></div>
          <div class="tm-panel-caption">Ligue campos desta solicitação aos do fluxo chamado</div>
        </div>
      </div>
      <div class="scroll builder-body" style="padding:14px">
        <CallFlowMapping :config="stage.config.callFlow" :fields="version.fields" :editable="editable" @update="(c) => emit('update', { config: { ...stage!.config, callFlow: c } })" />
      </div>
    </section>

    <section v-else-if="stage?.type === 'service_task' && !stage.config?.callFlow" class="tm-panel ed-builder" aria-label="Mapeamento da integração">
      <div class="tm-panel-head"><div class="head-text"><div class="tm-panel-title"><span class="tm-col-step">{{ mode === 'stages' ? 3 : 2 }}</span><span class="ell">De/para da integração</span></div><div class="tm-panel-caption">Campos dos formulários anteriores → entradas da integração</div></div></div>
      <div class="integration-map-panel">
        <p class="tm-hint integration-map-hint">Arraste um campo para um parâmetro ou selecione-o no menu. Só aparecem campos de formulários preenchidos antes desta etapa.</p>
        <template v-if="integrationOperation">
          <div class="integration-columns">
            <section class="integration-sources" aria-label="Campos de formulários anteriores">
              <div class="integration-col-head">
                <h3>Campos dos formulários</h3>
                <button type="button" class="tm-btn small ghost" :disabled="!priorIntegrationGroups.length" @click="setAllIntegrationGroups(!allIntegrationGroupsCollapsed)">{{ allIntegrationGroupsCollapsed ? 'Expandir todos' : 'Recolher todos' }}</button>
              </div>
              <div class="integration-search-bar">
                <i class="pi pi-search integration-search-icon" aria-hidden="true" />
                <input
                  v-model="searchQuery"
                  type="search"
                  class="integration-search-input"
                  placeholder="Buscar campos..."
                  aria-label="Buscar campos dos formulários"
                />
              </div>
              <div class="integration-col-body">
                <template v-for="group in visibleIntegrationGroups" :key="group.stage.key">
                  <button type="button" class="integration-group-title" :aria-expanded="!searchActive && collapsedIntegrationGroups[group.stage.key] ? 'false' : 'true'" :aria-controls="`integration-fields-${group.stage.key}`" @click="toggleIntegrationGroup(group.stage.key)"><i class="pi" :class="!searchActive && collapsedIntegrationGroups[group.stage.key] ? 'pi-chevron-right' : 'pi-chevron-down'" aria-hidden="true" /> <span>{{ group.stage.name }}</span><small>{{ group.fields.length }}</small></button>
                  <div v-if="searchActive || !collapsedIntegrationGroups[group.stage.key]" :id="`integration-fields-${group.stage.key}`" class="integration-group-fields">
                    <div v-for="field in group.fields" :key="field.key" class="integration-source" :draggable="editable" @dragstart="integrationDrag = field.key" @dragend="integrationDrag = ''">
                      <span class="integration-field-icon"><i class="pi pi-file" aria-hidden="true" /></span><span class="integration-field-copy"><strong>{{ field.label }}</strong><code>{{ field.key }}</code></span><span class="integration-field-type">{{ field.type }}</span>
                    </div>
                  </div>
                </template>
                <p v-if="!priorIntegrationFields.length" class="tm-empty">Nenhum campo de etapa anterior disponível.</p>
                <p v-else-if="!visibleIntegrationGroups.length" class="tm-empty">Nenhum campo encontrado para "{{ searchQuery.trim() }}".</p>
              </div>
            </section>
            <section class="integration-targets" aria-label="Parâmetros de entrada da integração">
              <div class="integration-col-head">
                <h3>Parâmetros da API</h3>
                <span class="integration-count">{{ integrationOperation.inputs.length }}</span>
              </div>
              <div class="integration-col-body">
                <div v-for="target in integrationOperation.inputs" :key="target" class="integration-target" :class="{ mapped: !!integrationMap[target] }" @dragover.prevent @drop.prevent="editable && mapIntegration(target, integrationDrag)">
                  <div class="integration-target-head"><strong>{{ target }}</strong><span :class="integrationMap[target] ? 'mapped-state' : 'pending-state'">{{ integrationMap[target] ? 'Mapeado' : 'Pendente' }}</span></div>
                  <div class="integration-pick">
                    <select :value="integrationMap[target] ?? ''" :disabled="!editable" :name="`integration-input-${target}`" :aria-label="`Campo dos formulários anteriores para ${target}`" @change="mapIntegration(target, ($event.target as HTMLSelectElement).value)">
                      <option value="">Sem campo mapeado</option>
                      <optgroup v-for="group in priorIntegrationGroups" :key="group.stage.key" :label="group.stage.name">
                        <option v-for="field in group.fields" :key="field.key" :value="field.key">{{ field.label }} ({{ field.key }})</option>
                      </optgroup>
                    </select>
                    <button v-if="integrationMap[target]" type="button" class="tm-btn small ghost" :disabled="!editable" @click="mapIntegration(target, '')">Limpar</button>
                  </div>
                  <small v-if="integrationMap[target]" class="integration-source-label"><i class="pi pi-arrow-left" aria-hidden="true" /> {{ priorIntegrationFields.find((field) => field.key === integrationMap[target])?.label ?? integrationMap[target] }}</small>
                </div>
              </div>
            </section>
          </div>
          <footer class="integration-map-foot">
            <p v-if="integrationOperation.active === false" class="tm-note warn"><i class="pi pi-exclamation-triangle" aria-hidden="true" /> Esta integração está inativa. Ative-a em Integrações → Mapeamentos.</p>
            <p v-else-if="!priorIntegrationFields.length" class="tm-note"><i class="pi pi-info-circle" aria-hidden="true" /> Não há campos nos formulários das etapas humanas anteriores.</p>
            <p v-else class="integration-stats"><i class="pi pi-check-circle" aria-hidden="true" /> {{ Object.keys(integrationMap).filter(k => integrationMap[k]).length }} de {{ integrationOperation.inputs.length }} mapeado(s)</p>
          </footer>
        </template>
        <p v-else class="tm-empty">Selecione uma integração no painel de configuração ao lado para mapear as entradas.</p>
      </div>
    </section>

    <!-- 3: construtor -->
    <section v-else-if="stage" class="tm-panel ed-builder" data-tour="formulario-construtor" aria-label="Formulário">
      <template v-if="form">
        <div class="tm-panel-head">
          <div class="head-text">
            <div class="tm-panel-title"><span class="tm-col-step" aria-hidden="true">{{ mode === 'stages' ? 3 : 2 }}</span><span class="ell">{{ form.title }}</span></div>
            <div class="tm-panel-caption">{{ mode === 'stages' ? 'Arraste componentes do menu para o formulário' : `Etapa "${stage.name}" · ${session.groupName(stage.lane)}` }}</div>
          </div>
          <div class="tm-actions">
            <button v-if="mode === 'forms'" class="tm-btn small" @click="emit('togglePreview')"><i class="pi" :class="preview ? 'pi-pencil' : 'pi-eye'" aria-hidden="true" /> {{ preview ? 'Voltar ao editor' : 'Pré-visualizar como usuário' }}</button>
            <button class="tm-btn small icon" aria-label="JSON do formulário" :disabled="!schemas[formKey]" v-tooltip.bottom="'JSON do formulário'" @click="emit('openJson', formKey)"><i class="pi pi-code" aria-hidden="true" /></button>
            <button v-if="editable && mode === 'forms'" class="tm-btn small" @click="emit('openLibrary')"><i class="pi pi-clone" aria-hidden="true" /> Usar como modelo</button>
            <button v-if="editable" class="tm-btn small primary" :disabled="!pending[formKey]" @click="emit('saveForm', formKey)">Salvar formulário</button>
          </div>
        </div>
        <div class="scroll builder-body">
          <ApprovalResultInfo v-if="mode === 'stages' && stage.type === 'user_task' && stage.config?.multiApproval" :stage-key="stage.key" :virtual-fields="version.virtualFields ?? []" :schema="pending[formKey] ?? schemas[formKey]" :decision-field="stage.config?.multiApproval?.decisionField" />
          <template v-if="schemas[formKey]">
            <div v-if="mode === 'forms' && preview" class="preview-sheet">
              <div class="tm-note" style="margin-top:0"><i class="pi pi-eye" /><span>Pré-visualização: campos automáticos e consultas API são preenchidos pelo servidor na execução real.</span></div>
              <FormRenderer :schema="pending[formKey] ?? schemas[formKey]" :flow-key="version.catalog.key" :version="version.version" preview />
            </div>
            <FormBuilderPanel
              :flow-key="version.catalog.key"
              :tour-opening="stage.key === version.openingStageKey"
              v-else
              :schema="pending[formKey] ?? schemas[formKey]"
              :form-key="builderKey"
              :read-only="!editable"
              :edit-host="fieldHost"
              @change="(s) => emit('builderChange', formKey, s)"
              @editing="onEditing"
            />
          </template>
          <div v-else class="tm-empty">Carregando formulário...</div>
        </div>
        <div v-if="mode === 'stages'" class="builder-foot">{{ form.fieldCount }} campo(s) salvos · Schema Form.io · chave <code>{{ form.formKey }}</code></div>
      </template>
      <div v-else class="tm-empty">
        <div class="tm-empty-icon"><i class="pi" :class="stage.type === 'exclusive_gateway' ? 'pi-question-circle' : stage.type === 'service_task' ? 'pi-cog' : stage.type === 'timer' ? 'pi-clock' : 'pi-flag'" aria-hidden="true" /></div>
        <strong>Esta etapa não precisa de formulário</strong>
        {{ stage.type === 'exclusive_gateway' ? 'Decisões usam dados de etapas anteriores. Configure os caminhos em "O que ocorre depois?".' : 'Configure o comportamento no painel ao lado.' }}
      </div>
    </section>
    <section v-else class="tm-panel tm-empty"><strong>{{ mode === 'stages' ? 'Selecione uma etapa' : 'Selecione um formulário' }}</strong>{{ mode === 'forms' ? 'Formulários existem apenas em tarefas humanas.' : '' }}</section>

    <!-- drawer do campo: montado sempre, só escondido -->
    <div v-show="fieldOpen" class="scrim" aria-hidden="true" />
    <aside ref="drawerEl" class="drawer" data-tour="campo-propriedades" :class="{ open: fieldOpen }" role="dialog" aria-modal="true" aria-labelledby="drawer-title" :aria-hidden="!fieldOpen" :inert="!fieldOpen" @keydown="onDrawerKey">
      <header class="drawer-head">
        <h2 id="drawer-title">Editar campo<template v-if="fieldTitle">: {{ fieldTitle }}</template><template v-if="fieldType"> · {{ fieldType }}</template></h2>
        <span class="drawer-actions">
          <button class="tm-btn small" :aria-pressed="previewOn" @click="togglePreview"><i class="pi" :class="previewOn ? 'pi-eye-slash' : 'pi-eye'" aria-hidden="true" /> {{ previewOn ? 'Ocultar' : 'Mostrar' }} pré-visualização</button>
          <button class="tm-btn icon small ghost" aria-label="Fechar sem aplicar" @click="closeDrawer"><i class="pi pi-times" aria-hidden="true" /></button>
        </span>
      </header>
      <div ref="fieldHost" class="field-host" :class="{ 'pv-off': !previewOn }" />
    </aside>
  </div>
</template>

<style scoped>
/* um painel, áreas separadas por linhas finas e tons quase brancos (ticket editor-opcao-e-suave) */
.ed {
  display: grid; gap: 0; align-items: stretch; height: max(880px, calc(100vh - 96px));
  background: #fff; border: 1px solid #e9eef2; border-radius: 12px; overflow: hidden; box-shadow: 0 2px 8px rgba(25, 46, 68, 0.03);
}
.ed.stages { grid-template-columns: 264px minmax(280px, 0.85fr) minmax(440px, 1.65fr); }
.ed.stages.collapsed { grid-template-columns: 56px minmax(300px, 0.9fr) minmax(480px, 2fr); }
.ed.forms { grid-template-columns: 270px minmax(0, 1fr); }
.ed.forms.collapsed { grid-template-columns: 56px minmax(0, 1fr); }
.ed > .tm-panel { display: flex; flex-direction: column; min-width: 0; min-height: 0; border: 0; border-radius: 0; box-shadow: none; background: transparent; border-right: 1px solid #d6dee6; }
.ed > .tm-panel:last-child { border-right: 0; }
.ed-list { background: #f8fafb !important; }
.ed-config { background: #fff !important; }
.ed-builder { background: #fbfcfd !important; }
.ed :deep(.tm-panel-head) { flex: none; background: transparent; border-bottom: 1px solid #d6dee6; }
.ed :deep(.tm-panel-caption) { color: #617081; }
.ed .tm-panel-title { display: flex; align-items: center; min-width: 0; }
.head-text { min-width: 0; flex: 1 1 auto; }
.ell { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tm-col-step { flex: none; display: inline-grid; place-items: center; width: 20px; height: 20px; margin-right: 8px; border-radius: 6px; background: #eff3f6; color: #667788; font-size: 11px; font-weight: 750; }
/* cada área rola sozinha */
.scroll { flex: 1; min-height: 0; overflow-y: auto; }

/* 1: lista (StageList entra sem moldura nem cabeçalho próprios) */
.list-bare { border: 0; border-radius: 0; box-shadow: none; background: transparent; }
.list-bare:deep(.tm-panel-head) { display: none; }
.scroll-fill { overflow: hidden; display: flex; flex-direction: column; }
.list-bare { flex: 1; min-height: 0; }
.list-bare :deep(.stage-list) { max-height: none; -webkit-mask-image: linear-gradient(to bottom, transparent 0, #000 10px); mask-image: linear-gradient(to bottom, transparent 0, #000 10px); }
.list-bare :deep(.step-card.selected) { background: #fff; border-color: var(--brand-line); }
.ed.collapsed .ed-list .tm-panel-head { justify-content: center; padding: 12px 0; }
.rail { display: flex; flex-direction: column; align-items: center; gap: 4px; padding: 8px 0 12px; }
.rail-item { width: 32px; height: 32px; display: grid; place-items: center; border: 1px solid transparent; border-radius: 8px; background: transparent; color: #4d6074; font: inherit; font-size: 11px; font-weight: 750; cursor: pointer; }
.rail-add { position: relative; display: flex; justify-content: center; width: 100%; }
.rail-pop { position: fixed; z-index: 1200; width: 230px; display: flex; flex-direction: column; gap: 6px; padding: 8px; background: #fff; border: 1px solid #d6dee6; border-radius: 10px; box-shadow: 0 12px 30px rgba(25, 46, 68, 0.14); }
.rail-pop .add-btn { flex: none; width: 100%; display: flex; align-items: center; gap: 8px; height: 32px; border: 1px dashed #cbd5dd; border-radius: 7px; color: #607282; background: #fff; padding: 0 10px; font: inherit; font-size: 12px; font-weight: 650; cursor: pointer; }
.rail-pop .add-btn span { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.rail-item:hover { background: #fff; border-color: #e9eef2; }
.rail-item.selected { background: #fff; border-color: var(--brand-line); color: var(--brand-text); }
.forms-list { padding: 8px; display: flex; flex-direction: column; gap: 2px; }
.form-item { display: block; width: 100%; border: 1px solid transparent; border-radius: 7px; padding: 10px; background: transparent; text-align: left; color: #435568; cursor: pointer; font-family: inherit; }
.form-item:hover { background: #fff; }
.form-item.selected { background: #fff; border-color: var(--brand-line); }
.form-item strong { display: block; font-size: 12px; }
.form-item span { display: block; margin-top: 3px; font-size: 11px; color: #617081; }

/* 2: configuração, com abas Etapa | Campo */
.settings-bare { border: 0; border-radius: 0; box-shadow: none; background: transparent; }
.settings-bare:deep(.tm-panel-head) { display: none; }
/* drawer do campo (560 px, altura total, fundo escurecido) */
.scrim { position: fixed; inset: 0; z-index: 1100; background: rgba(23, 34, 48, 0.2); }
.drawer { position: fixed; top: 0; right: 0; z-index: 1101; height: 100dvh; width: min(720px, 92vw); display: flex; flex-direction: column; background: #fff; border-left: 1px solid #d6dee6; box-shadow: -12px 0 30px rgba(25, 46, 68, 0.14); transform: translateX(105%); visibility: hidden; }
.drawer.open { transform: none; visibility: visible; }
@media (prefers-reduced-motion: no-preference) { .drawer { transition: transform 0.18s ease, visibility 0.18s; } }
.drawer-head { flex: none; display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 14px 18px; border-bottom: 1px solid #e9eef2; }
.drawer-actions { display: flex; align-items: center; gap: 6px; flex: none; }
.drawer-head h2 { margin: 0; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 15px; color: #253648; }
.field-host { flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column; overflow: hidden; }
/* tudo o que o Form.io põe em volta do formulário não pode prender a altura nem a rolagem */
.field-host :deep(.tm-inline-edit), .field-host :deep(.component-edit-container), .field-host :deep(.tm-cmp) { flex: 1 1 auto; min-height: 0; height: auto; max-height: none; overflow: hidden; display: flex; flex-direction: column; }
.field-host :deep(.tm-cmp-head) { display: none; }
.field-host :deep(.tm-cmp-body) { flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column; overflow: hidden; padding: 0; }
/* uma só barra vertical, a do corpo; nada de rolagem horizontal */
.field-host :deep(.tm-cmp-form) { flex: 1 1 auto; min-height: 0; overflow-y: auto; overflow-x: hidden; scrollbar-gutter: stable; overscroll-behavior: contain; padding: 0 18px 14px; }
/* abas do Form.io sempre visíveis, mesmo com o corpo rolado: uma linha, sem rolagem vertical nem setas */
/* o sticky vai no .card-header (pai da lista de abas), cujo pai é alto; no <ul> ele ficaria preso à altura do próprio cabeçalho */
.field-host :deep(.card-header:has(> .nav-tabs)) { position: sticky; top: 0; z-index: 2; background: #fff; border-bottom: 1px solid #d6dee6; margin: 0 -18px; padding: 8px 18px 0; }
.field-host :deep(.nav-tabs) { flex-wrap: nowrap; overflow-x: auto; overflow-y: hidden; scrollbar-width: none; }
.field-host :deep(.nav-tabs > li) { flex: none; }
.field-host :deep(.tab-content), .field-host :deep(.card-body) { overflow: visible; }
.field-host :deep(.tm-cmp-form > div), .field-host :deep(.formio-form), .field-host :deep(.row) { max-width: 100%; margin-left: 0; margin-right: 0; }
/* pré-visualização: faixa fixa entre o corpo e o rodapé, com rolagem própria; nunca cobre campos */
.field-host :deep(.tm-cmp-side) { display: block; flex: none; order: 2; padding: 0; background: #fafbfc; border-top: 1px solid #d6dee6; }
.field-host.pv-off :deep(.tm-cmp-side) { display: none; }
.field-host :deep(.tm-cmp-pv) { border: 0; border-radius: 0; background: transparent; }
.field-host :deep(.tm-cmp-pv-h) { padding: 6px 18px 0; }
.field-host :deep(.tm-cmp-pv-b) { max-height: 150px; overflow: auto; overscroll-behavior: contain; padding: 6px 18px 10px; }
.field-host :deep(.tm-cmp-pv-h button), .field-host :deep(.tm-cmp-pv-toggle), .field-host :deep(.tm-cmp-pv-off) { display: none; }
.field-host :deep(.tm-cmp-foot) { flex: none; display: flex; align-items: center; gap: 8px; padding: 12px 18px; background: #fff; border-top: 1px solid #d6dee6; box-shadow: 0 -6px 10px rgba(25, 46, 68, 0.04); }

/* 3: construtor (só o fundo da área; os campos do Form.io não mudam) */
.builder-body { padding: 14px; background: #fafbfc; }
.builder-foot { flex: none; padding: 10px 14px; border-top: 1px solid #d6dee6; color: #617081; font-size: 11px; }
.integration-map-panel { flex: 1 1 auto; min-height: 0; padding: 12px 14px 10px; display: flex; flex-direction: column; gap: 10px; overflow: hidden; }
.integration-map-hint { flex: none; margin: 0; }
.integration-columns { display: grid; grid-template-columns: minmax(200px, 0.95fr) minmax(240px, 1.05fr); grid-template-rows: minmax(0, 1fr); gap: 12px; align-items: stretch; flex: 1 1 auto; min-height: 240px; height: min(680px, calc(100vh - 230px)); overflow: hidden; }
.integration-columns > section { min-width: 0; min-height: 0; height: 100%; display: flex; flex-direction: column; overflow: hidden; border: 1px solid var(--line); border-radius: 10px; background: var(--surface); }
.integration-col-head { flex: none; display: flex; align-items: center; justify-content: space-between; gap: 8px; min-height: 40px; padding: 8px 10px; border-bottom: 1px solid var(--line); background: var(--surface-soft); }
.integration-col-head h3 { margin: 0; color: var(--ink); font-size: 12px; font-weight: 750; letter-spacing: -0.01em; }
.integration-col-head .tm-btn { flex: none; white-space: nowrap; }
.integration-count { color: var(--muted); font-size: 11px; font-weight: 650; }
.integration-search-bar { flex: none; position: relative; display: flex; align-items: center; padding: 8px 10px; border-bottom: 1px solid var(--line); background: var(--surface); }
.integration-search-icon { position: absolute; left: 20px; color: var(--muted); font-size: 12px; pointer-events: none; }
.integration-search-input { width: 100%; min-width: 0; padding: 7px 10px 7px 30px; border: 1px solid var(--line-strong, #d4dde6); border-radius: 6px; background: #fff; color: var(--ink); font: inherit; font-size: 12px; box-sizing: border-box; }
.integration-search-input:focus { border-color: var(--brand,#086b77); outline: none; box-shadow: 0 0 0 2px rgba(8,107,119,.08); }
.integration-col-body { flex: 1 1 auto; min-height: 0; overflow: auto; overscroll-behavior: contain; padding: 8px; scrollbar-gutter: stable; }
.integration-group-title { display: flex; align-items: center; gap: 6px; width: 100%; margin: 12px 0 8px; padding: 8px 10px; border: 0; border-top: 1px solid var(--line); border-bottom: 1px solid var(--line); background: var(--surface-soft); color: var(--brand-text); cursor: pointer; font: inherit; font-size: 12px; font-weight: 750; text-align: left; border-radius: 6px; }
.integration-group-title:first-child { margin-top: 0; }
.integration-group-title small { margin-left: auto; color: var(--muted); font-size: 10px; font-weight: 650; }
.integration-group-fields { display: flex; flex-direction: column; gap: 6px; margin: 0 0 14px; }
.integration-source,.integration-target { display: flex; align-items: center; gap: 9px; min-width: 0; padding: 9px 10px; border: 1px solid var(--line); border-radius: 8px; background: var(--surface); color: var(--ink); }
.integration-map-foot { flex: none; }
.integration-map-foot p { margin: 0; }
.integration-stats { color: var(--green); font-size: 12px; font-weight: 650; }
.integration-pick { display: flex; align-items: center; gap: 6px; }
.integration-pick select { flex: 1 1 auto; min-width: 0; }
.integration-target.mapped { border-color: color-mix(in srgb, var(--green) 35%, var(--line)); background: var(--green-soft); }
.integration-source { width:100%; cursor:grab; user-select:none; transition:border-color .15s ease,background .15s ease,box-shadow .15s ease; }
.integration-source:hover,.integration-source:focus-visible { border-color:var(--brand,#086b77); background:var(--brand-softer,#edf7f8); box-shadow:0 0 0 2px rgba(8,107,119,.08); outline:none; }
.integration-field-icon { display:grid; place-items:center; flex:none; width:28px; height:28px; border-radius:7px; background:var(--brand-softer,#edf7f8); color:var(--brand,#086b77); }
.integration-field-copy { display:flex; flex:1; min-width:0; flex-direction:column; gap:3px; }
.integration-field-copy strong,.integration-target strong { overflow-wrap: anywhere; font-size: 12px; font-weight: 650; }
.integration-field-copy code { width: max-content; color: #526477; }
.integration-field-type { flex: none; color: var(--muted); font-size: 10px; }
.integration-target { align-items: stretch; flex-direction: column; gap: 8px; }
.integration-target-head { display: flex; justify-content: space-between; align-items: center; gap: 8px; }
.integration-target select { width: 100%; min-height: 36px; padding: 6px 9px; border: 1px solid var(--line-strong); border-radius: 7px; background: #fff; color: var(--ink); font: inherit; font-size: 12px; }
.mapped-state,.pending-state { flex: none; border-radius: 999px; padding: 3px 7px; font-size: 10px; font-weight: 650; }
.mapped-state { background: var(--green-soft); color: var(--green); }
.pending-state { background: var(--amber-soft); color: var(--amber); }
.integration-source-label { color: var(--muted); font-size: 11px; }
.integration-source-label i { color: var(--brand-text); }
.preview-sheet { max-width: 760px; margin: 0 auto; padding: 18px; background: #fff; border: 1px solid #e2e8ed; border-radius: 9px; }
code { font-size: 10px; background: #eef2f5; padding: 1px 4px; border-radius: 4px; }

/* empilhado: a altura deixa de ser fixa e as linhas viram horizontais */
@media (max-width: 1280px) {
  .ed { height: auto; }
  .ed.stages, .ed.stages.collapsed { grid-template-columns: 240px minmax(0, 1fr); }
  .ed.stages.collapsed { grid-template-columns: 56px minmax(0, 1fr); }
  .ed.stages > .ed-config { border-right: 0; }
  .ed.stages > .ed-builder { grid-column: 1 / -1; border-top: 1px solid #d6dee6; }
  .ed .scroll { max-height: 70vh; }
}
@container (max-width: 1280px) {
  .ed { height: auto; }
  .ed.stages, .ed.stages.collapsed { grid-template-columns: 240px minmax(0, 1fr); }
  .ed.stages.collapsed { grid-template-columns: 56px minmax(0, 1fr); }
  .ed.stages > .ed-config { border-right: 0; }
  .ed.stages > .ed-builder { grid-column: 1 / -1; border-top: 1px solid #d6dee6; }
  .ed .scroll { max-height: 70vh; }
}
@media (max-width: 900px) {
  .ed.forms, .ed.forms.collapsed { grid-template-columns: 1fr; }
  .ed.forms > .tm-panel { border-right: 0; }
  .ed.forms > .ed-list { border-bottom: 1px solid #d6dee6; }
}
@container (max-width: 760px) {
  .ed.stages, .ed.stages.collapsed { grid-template-columns: 1fr; }
  .ed.stages > .tm-panel { border-right: 0; }
  .ed.stages > .ed-list, .ed.stages > .ed-config { border-bottom: 1px solid #d6dee6; }
  .ed.stages > .ed-builder { border-top: 0; }
}
@media (max-width: 760px) {
  .ed.stages, .ed.stages.collapsed { grid-template-columns: 1fr; }
  .ed.stages > .tm-panel { border-right: 0; }
  .ed.stages > .ed-list, .ed.stages > .ed-config { border-bottom: 1px solid #d6dee6; }
  .ed.stages > .ed-builder { border-top: 0; }
}
</style>
