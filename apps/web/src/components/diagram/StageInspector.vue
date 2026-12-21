<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { STAGE_TYPE_LABELS, fmtTime } from '@/composables/format'
import DiagramGlyph from './DiagramGlyph.vue'
import type { Condition, EditState, FieldInfo, FormSchema, Stage, UserFieldInfo, VirtualField } from '@/api/types'
import type { StageDetails } from './interactions'
import { lastInputWasKeyboard } from './useDiagramView'
import StageSettings from '@/components/editor/StageSettings.vue'
import FormBuilderPanel from '@/components/forms/FormBuilderPanel.vue'

const props = defineProps<{
  details: StageDetails
  ask?: { visible: boolean; disabled: boolean; tip: string } | null
  /** edição exclusiva do rascunho */
  editable: boolean
  /** objeto completo da etapa selecionada (para a aba Configuração) */
  stage: Stage | null
  stages: Stage[]
  fields: FieldInfo[]
  virtualFields?: VirtualField[]
  flowKey?: string
  userFields?: UserFieldInfo[]
  apiBase?: string
  calendarId?: string | null
  /** schema salvo do formulário (via schemas[formKey]) */
  schema?: FormSchema | null
  /** schema pendente (via pending[formKey]) */
  pendingSchema?: FormSchema | null
  /** chave técnica do formulário da etapa selecionada */
  formKey?: string
  /** recria o construtor quando o schema muda por fora dele */
  builderRev?: number
  /** chave da etapa de abertura (para o hint do "Quem executa?") */
  openingStageKey?: string | null
  /** modo atual da trava de edição (mine/other/free/lost/none) */
  lockMode?: 'none' | 'mine' | 'other' | 'other-tab' | 'lost' | 'free'
  /** dados da trava para as faixas */
  lockEdit?: EditState | null
  /** a edição foi perdida para outra pessoa */
  lockLost?: { by: string; at: Date } | null
  /** a edição foi liberada */
  lockFreed?: boolean
  /** formulário com pendência não salvo (para "Copiar JSON") */
  lockUnsavedForm?: string | null
  /** o usuário já pediu aviso quando a edição liberar (estado do botão da faixa) */
  notifyOn?: boolean
}>()
const emit = defineEmits<{
  close: []
  openForm: [stageKey: string]
  askAgent: []
  notify: []
  copyJson: []
  history: []
  update: [stageKey: string, attrs: Record<string, unknown>]
  delete: [stageKey: string]
  transitions: [stageKey: string, t: { target: string; condition: Condition | null; isDefault: boolean; label: string | null }[]]
  builderChange: [formKey: string, schema: FormSchema]
  saveForm: [formKey: string]
  openJson: [formKey: string]
  loadForm: [formKey: string]
}>()

const activeTab = ref<'resumo' | 'configuracao' | 'formulario'>('resumo')
watch([activeTab, () => props.formKey], ([tab, formKey]) => {
  if (tab === 'formulario' && formKey) emit('loadForm', formKey)
})

const tabKeys = ['resumo', 'configuracao', 'formulario'] as const
const tabLabels: Record<(typeof tabKeys)[number], string> = {
  resumo: 'Resumo',
  configuracao: 'Configuração',
  formulario: 'Formulário',
}
function selectTab(tab: (typeof tabKeys)[number], focus = false) {
  activeTab.value = tab
  if (focus) void nextTick(() => {
    const tabEl = document.getElementById(`dg-tab-${tab}`)
    tabEl?.focus({ preventScroll: true })
  })
}
function onTabKey(event: KeyboardEvent) {
  const index = tabKeys.indexOf(activeTab.value)
  let next = index
  if (event.key === 'ArrowRight') next = (index + 1) % tabKeys.length
  else if (event.key === 'ArrowLeft') next = (index - 1 + tabKeys.length) % tabKeys.length
  else if (event.key === 'Home') next = 0
  else if (event.key === 'End') next = tabKeys.length - 1
  else return
  event.preventDefault()
  selectTab(tabKeys[next], true)
}

const TYPE_ICONS: Record<string, string> = {
  user_task: 'pi-user', service_task: 'pi-cog', exclusive_gateway: 'pi-code', parallel_gateway: 'pi-plus-circle', timer: 'pi-clock', start: 'pi-play-circle', end: 'pi-stop-circle',
}
const title = ref<HTMLElement>()
const keyboard = ref(false)

// ao abrir, o foco vai para o título; o anel só aparece se a abertura veio do teclado
function focusTitle() {
  keyboard.value = lastInputWasKeyboard()
  void nextTick(() => title.value?.focus({ preventScroll: true }))
}
onMounted(focusTitle)
watch(() => props.details.key, focusTitle)

/** largura alternada pelos botões da cabeça (Ampliar/Reduzir o painel, protótipos B2/B3); volta ao padrão da aba ao trocar de aba */
const widthOverride = ref<'wide' | 'narrow' | null>(null)
watch(activeTab, () => { widthOverride.value = null })
const isWide = computed(() => {
  if (activeTab.value === 'resumo') return false
  return (widthOverride.value ?? (activeTab.value === 'formulario' ? 'wide' : 'narrow')) === 'wide'
})
const inspectorClass = computed(() => {
  if (activeTab.value === 'resumo') return 'dg-inspector'
  return isWide.value ? 'dg-inspector px-xwide' : 'dg-inspector px-wide'
})
function toggleWidth() {
  widthOverride.value = isWide.value ? 'narrow' : 'wide'
}

/** a etapa selecionada tem formulário de usuário? */
const hasForm = computed(() => !!props.stage && props.stage.type === 'user_task' && !!props.stage.form)

/** chave do formulário para o builder (vazio se não houver) */
const builderFormKey = computed(() => props.formKey ?? '')

/** schema exibido pelo builder: pendente primeiro, depois o salvo */
const builderSchema = computed(() => {
  if (!props.formKey || !hasForm.value) return null
  return props.pendingSchema ?? props.schema ?? null
})

/** há pendência não salva para esta etapa? */
const hasPending = computed(() => !!props.formKey && !!props.pendingSchema)

/** emissor de Abrir formulário em tela cheia (botão da aba Configuração) */
function openFormFull() {
  emit('openForm', props.details.key)
}

/** abre o diálogo JSON do formulário */
function openJson() {
  if (props.formKey) emit('openJson', props.formKey)
}

/** nomes e datas da trava para as faixas */
const holderName = computed(() => props.lockEdit?.holder?.name ?? 'Outra pessoa')
const sinceText = computed(() => fmtTime(props.lockEdit?.since))

/** faixa de estado abaixo das abas (protótipos bx-ed1/bx-ro1): só nas abas onde se edita */
const strip = computed(() => {
  if (activeTab.value === 'resumo') return null
  if (props.lockMode === 'lost' && props.lockLost) return { tone: 'red', icon: 'pi-exclamation-triangle' }
  if (props.lockMode === 'other' || props.lockMode === 'other-tab' || props.lockMode === 'free') return { tone: '', icon: 'pi-lock' }
  return null
})

</script>

<template>
  <aside :class="[inspectorClass, 'dg-stage-drawer']" role="complementary" aria-labelledby="dg-ins-title" @keydown.esc.stop="emit('close')">
    <div class="ins-head">
      <div class="ins-kind">
        <span class="ins-chip"><i class="pi" :class="TYPE_ICONS[details.type]" aria-hidden="true" /><span>{{ STAGE_TYPE_LABELS[details.type] ?? details.type }}<span class="chip-lane"> · {{ details.laneName }}</span></span></span>
        <!-- ferramentas da cabeça (protótipos B2/B3): agente, largura do painel e fechar; na aba Resumo (B1) só fecha -->
        <div class="px-head-tools">
          <button
            v-if="activeTab !== 'resumo' && ask?.visible" class="ins-close" type="button"
            aria-label="Perguntar ao agente sobre isto" title="Perguntar ao agente sobre isto"
            :class="{ 'is-disabled': ask.disabled }" :aria-disabled="ask.disabled ? 'true' : undefined"
            :aria-describedby="ask.tip ? 'dg-ins-ask-tip' : undefined"
            @click="!ask.disabled && emit('askAgent')"
          ><i class="pi pi-sparkles" aria-hidden="true" /></button>
          <button
            v-if="activeTab !== 'resumo'" class="ins-close" type="button"
            :aria-label="isWide ? 'Reduzir o painel' : 'Ampliar o painel'" :title="isWide ? 'Reduzir o painel' : 'Ampliar o painel'"
            @click="toggleWidth"
          ><i class="pi" :class="isWide ? 'pi-window-minimize' : 'pi-window-maximize'" aria-hidden="true" /></button>
          <button class="ins-close" type="button" aria-label="Fechar detalhes" title="Fechar detalhes" @click="emit('close')"><i class="pi pi-times" aria-hidden="true" /></button>
        </div>
      </div>
      <h3 id="dg-ins-title" ref="title" class="ins-title" :class="{ kbd: keyboard }" tabindex="-1">{{ details.title }}</h3>
      <div v-if="details.number" class="ins-sub">Etapa {{ details.number }} da lista<span class="sub-lane"> · raia <strong>{{ details.laneName }}</strong></span></div>
      <div v-else class="ins-sub sub-lane">Raia <strong>{{ details.laneName }}</strong></div>
      <!-- F05: o botão largo do agente fica só na aba Resumo (protótipo B1); nas abas largas ele é o ícone da cabeça -->
      <button
        v-if="activeTab === 'resumo' && ask?.visible" class="tm-btn ins-ask" :class="{ 'is-disabled': ask.disabled }" type="button"
        :aria-disabled="ask.disabled ? 'true' : undefined" :aria-describedby="ask.tip ? 'dg-ins-ask-tip' : undefined"
        @click="!ask.disabled && emit('askAgent')"
      ><i class="pi pi-sparkles" aria-hidden="true" /> Perguntar ao agente sobre isto</button>
      <span v-if="ask?.tip" id="dg-ins-ask-tip" class="tm-sr-only">{{ ask.tip }}</span>

      <!-- abas da opção B -->
      <div class="tm-tabbar px-tabbar" role="tablist" aria-label="Partes da etapa">
        <button
          v-for="tab in tabKeys" :id="`dg-tab-${tab}`" :key="tab" type="button"
          class="tm-tab" :class="{ active: activeTab === tab }"
          role="tab" :aria-selected="activeTab === tab"
          :aria-controls="`dg-panel-${tab}`" :tabindex="activeTab === tab ? 0 : -1"
          @click="selectTab(tab)" @keydown="onTabKey"
        >
          {{ tabLabels[tab] }}<span v-if="tab === 'formulario'" class="tm-tab-count">{{ hasForm ? (props.stage?.form?.fieldCount ?? 0) : 0 }}</span>
        </button>
      </div>
    </div>

    <!-- faixa de estado do painel (mesmas cores das .tm-note do app): edição, somente leitura, liberado, perdida -->
    <div v-if="strip" class="px-strip" :class="strip.tone" :role="props.lockMode === 'lost' ? 'alert' : 'status'">
      <i class="pi" :class="strip.icon" aria-hidden="true" />
      <div class="grow">
        <template v-if="props.lockMode === 'other' && props.lockFreed"><b>Rascunho liberado.</b> Clique em <b>Editar</b> para assumir a edição.</template>
        <template v-else-if="props.lockMode === 'other'">
          <b>Somente leitura.</b> {{ holderName }} está editando desde {{ sinceText }}.
          <div class="px-strip-actions">
            <button class="tm-btn small" type="button" :class="{ primary: props.notifyOn }" :aria-pressed="props.notifyOn ? 'true' : 'false'" aria-label="Avisar quando liberar" @click="emit('notify')"><i class="pi pi-bell" aria-hidden="true" /> Avisar quando liberar</button>
          </div>
        </template>
        <template v-else-if="props.lockMode === 'other-tab'"><b>Você já está editando este rascunho em outra aba, desde {{ sinceText }}.</b> Aqui você pode ver tudo, mas não alterar.</template>
        <template v-else-if="props.lockMode === 'free'"><b>O rascunho foi liberado.</b> Clique em <b>Editar</b> para assumir a edição.</template>
        <template v-else-if="props.lockMode === 'lost' && props.lockLost">
          <b>{{ props.lockLost.by }} assumiu a edição deste rascunho às {{ fmtTime(props.lockLost.at) }}.</b> Tudo o que você salvou até então está no histórico.<template v-if="props.lockUnsavedForm"> O que você ainda não tinha salvo no formulário <b>“{{ props.lockUnsavedForm }}”</b> não foi guardado.</template>
          <div class="px-strip-actions">
            <button v-if="props.lockUnsavedForm" class="tm-btn small" type="button" @click="emit('copyJson')"><i class="pi pi-copy" aria-hidden="true" /> Copiar JSON do formulário</button>
            <button class="tm-btn small" type="button" @click="emit('history')"><i class="pi pi-history" aria-hidden="true" /> Ver histórico</button>
          </div>
        </template>
      </div>
    </div>

    <div class="ins-body">
      <!-- ABA 1: Resumo (somente leitura, conteúdo atual do inspector) -->
      <section v-show="activeTab === 'resumo'" id="dg-panel-resumo" class="ins-resumo" role="tabpanel" aria-labelledby="dg-tab-resumo" tabindex="0">
        <section v-if="details.who.length" class="ins-sec">
          <h4>Quem e quando</h4>
          <dl class="ins-kv"><template v-for="row in details.who" :key="row.label"><dt>{{ row.label }}</dt><dd>{{ row.value }}</dd></template></dl>
        </section>
        <section v-if="details.extra" class="ins-sec">
          <h4>{{ details.extra.heading }}</h4>
          <dl class="ins-kv"><template v-for="row in details.extra.rows" :key="row.label"><dt>{{ row.label }}</dt><dd>{{ row.value }}</dd></template></dl>
        </section>
        <section v-if="details.origins.length" class="ins-sec">
          <h4>Chega de</h4>
          <ul class="ins-list">
            <li v-for="(origin, i) in details.origins" :key="i">
              <span class="ic"><DiagramGlyph :kind="origin.glyph" /></span>
              <span>{{ origin.name }}<small v-if="origin.support">{{ origin.support }}</small></span>
            </li>
          </ul>
        </section>
        <section v-if="details.after.length" class="ins-sec">
          <h4>{{ details.afterTitle }}</h4>
          <div class="ins-paths">
            <div v-for="(path, i) in details.after" :key="i" class="ins-path">
              <span class="dot" :class="path.tone" />
              <span>
                <template v-if="path.label"><b>{{ path.label }}</b> → {{ path.destination }}</template>
                <b v-else>{{ path.destination }}</b>
                <small v-if="path.condition">{{ path.condition }}</small>
              </span>
            </div>
          </div>
        </section>
      </section>

      <!-- ABA 2: Configuração (StageSettings, apenas quando há etapa) -->
      <section v-show="activeTab === 'configuracao'" id="dg-panel-configuracao" role="tabpanel" aria-labelledby="dg-tab-configuracao" tabindex="0" :class="props.stage ? 'tm-panel settings settings-bare' : 'tm-empty'">
        <StageSettings
          v-if="props.stage"
          :stage="props.stage"
          :stages="props.stages"
          :fields="props.fields"
          :virtual-fields="props.virtualFields"
          :flow-key="props.flowKey"
          :user-fields="props.userFields"
          :editable="props.editable"
          :is-opening="props.stage?.key === props.openingStageKey"
          :api-base="props.apiBase"
          :calendar-id="props.calendarId"
          @update="(a) => emit('update', props.details.key, a)"
          @delete="emit('delete', props.details.key)"
          @transitions="(t) => emit('transitions', props.details.key, t)"
          @open-form="openFormFull"
        />
        <strong v-else>Selecione uma etapa para configurar.</strong>
      </section>

      <!-- ABA 3: Formulário (FormBuilderPanel, apenas para user_task com formulário) -->
      <section v-show="activeTab === 'formulario'" id="dg-panel-formulario" role="tabpanel" aria-labelledby="dg-tab-formulario" tabindex="0" class="tm-panel ed-builder">
        <template v-if="hasForm && props.stage?.form">
          <div class="tm-panel-head">
            <div class="head-text">
              <div class="tm-panel-title">{{ props.stage.form.title }}</div>
              <div class="tm-panel-caption">Arraste componentes do menu para o formulário</div>
            </div>
            <div class="tm-actions">
              <button class="tm-btn small icon" aria-label="JSON do formulário" :disabled="!props.schema" v-tooltip.bottom="'JSON do formulário'" @click="openJson"><i class="pi pi-code" aria-hidden="true" /></button>
              <button v-if="props.editable" class="tm-btn small primary" :disabled="!builderSchema || !hasPending" @click="() => emit('saveForm', builderFormKey)">
                Salvar formulário<span v-if="hasPending" class="tm-tab-count"> · não salvo</span>
              </button>
            </div>
          </div>
          <div class="scroll builder-body">
            <template v-if="builderSchema">
              <FormBuilderPanel
                :schema="builderSchema"
                :form-key="builderFormKey"
                :flow-key="props.flowKey"
                :read-only="!props.editable"
                @change="(s) => emit('builderChange', builderFormKey, s)"
              />
            </template>
            <div v-else class="tm-empty">Carregando formulário...</div>
          </div>
          <div class="builder-foot">{{ props.stage.form.fieldCount }} campo(s) salvos · Schema Form.io · chave <code>{{ props.stage.form.formKey }}</code></div>
        </template>
        <div v-else class="tm-empty">
          <div class="tm-empty-icon"><i class="pi" :class="props.stage?.type === 'exclusive_gateway' ? 'pi-question-circle' : props.stage?.type === 'service_task' ? 'pi-cog' : props.stage?.type === 'timer' ? 'pi-clock' : 'pi-flag'" aria-hidden="true" /></div>
          <strong>Esta etapa não precisa de formulário</strong>
          {{ props.stage?.type === 'exclusive_gateway' ? 'Decisões usam dados de etapas anteriores. Configure os caminhos em "O que ocorre depois?".' : 'Configure o comportamento no painel ao lado.' }}
        </div>
      </section>
    </div>

    <!-- rodapé com os atalhos das abas (protótipo B1); nas abas de edição o rodapé é do conteúdo -->
    <div class="ins-foot" v-if="activeTab === 'resumo'">
      <button class="tm-btn primary" type="button" @click="activeTab = 'configuracao'"><i class="pi pi-sliders-h" aria-hidden="true" /> Configurar etapa</button>
      <button v-if="hasForm" class="tm-btn" type="button" @click="activeTab = 'formulario'"><i class="pi pi-file-edit" aria-hidden="true" /> Montar formulário</button>
    </div>
  </aside>
</template>

<style scoped>
.ins-head .tm-btn.ins-ask { margin-top: 10px; width: 100%; justify-content: center; }
.ins-head .tm-btn.ins-ask.is-disabled, .ins-head .tm-btn.ins-ask[aria-disabled='true'] { opacity: 0.55; cursor: not-allowed; }
/* ferramentas da cabeça (protótipos B2/B3): agente, largura do painel e fechar */
.px-head-tools { display: flex; align-items: center; gap: 2px; }
.px-head-tools .ins-close.is-disabled { opacity: 0.55; cursor: not-allowed; }
/* abas da opção B (protótipos B1-B3): o mesmo desenho da .tm-tabbar do editor, na altura de um painel,
   encostadas na borda da cabeça (o sublinhado da aba ativa fica sobre ela) */
.ins-head { padding-bottom: 0; }
.px-tabbar { height: 38px; gap: 18px; margin: 10px 0 0; border-bottom: 0; }
.px-tabbar .tm-tab { display: inline-flex; align-items: center; }
.px-tabbar .tm-tab::after { bottom: 0; }
.px-tabbar .tm-tab-count { margin-left: 6px; }
/* faixa de estado abaixo das abas (cores das .tm-note do app) */
.px-strip { display: flex; gap: 10px; align-items: flex-start; flex: 0 0 auto; padding: 10px 16px; font-size: 12px; line-height: 1.5; color: #526677; background: var(--surface-soft); border-bottom: 1px solid #edf1f4; }
.px-strip > i { flex: 0 0 auto; margin-top: 2px; }
.px-strip .grow { flex: 1 1 auto; min-width: 0; }
.px-strip b { color: inherit; font-weight: 700; }
.px-strip-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
.px-strip.amber { background: var(--amber-soft); color: #7d5418; border-bottom-color: #f1d8a6; }
.px-strip.red { background: var(--red-soft); color: #87413a; border-bottom-color: #f0cdc8; }
/* cabeça do builder dentro do inspector */
.ins-body .tm-panel-head { flex: none; border-bottom: 1px solid #d6dee6; padding: 10px 14px; display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.ins-body .tm-panel-head .tm-panel-title { font-size: 13px; font-weight: 750; }
.ins-body .tm-panel-head .tm-panel-caption { font-size: 11px; color: #617081; }
.ins-body .builder-body { flex: 1; min-height: 0; overflow-y: auto; padding: 14px; background: #fafbfc; }
.ins-body .builder-foot { flex: none; padding: 10px 14px; border-top: 1px solid #d6dee6; color: #617081; font-size: 11px; }
</style>
