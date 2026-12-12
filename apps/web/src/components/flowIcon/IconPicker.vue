<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import FlowIcon from './FlowIcon.vue'
import { FLOW_ICON_GROUPS, flowIconGroupId, flowIconLabel, isKnownFlowIcon, searchFlowIcons, type FlowIconEntry } from './flowIcons'

/**
 * Campo "Ícone" com o seletor que abre dentro do formulário (não é popover: o diálogo rola e cortaria o painel).
 * Usado no "Criar novo fluxo" (`variant="create"`) e nos Dados do fluxo (`variant="settings"`).
 * Esc dentro do painel fecha só o painel e não chega ao diálogo.
 */
const props = withDefaults(defineProps<{
  modelValue: string | null
  variant: 'create' | 'settings'
  disabled?: boolean
  /** troca a linha de apoio (ex.: "Era “Adiantamento”. Falta salvar as configurações.") */
  note?: string
  /** texto da linha de apoio sem permissão */
  disabledNote?: string
}>(), { disabled: false, note: '', disabledNote: '' })
const emit = defineEmits<{ 'update:modelValue': [value: string | null] }>()

const uid = useId()
const panelId = `${uid}-panel`
const labelId = `${uid}-label`
const open = ref(false)
const query = ref('')
/** filtro "Grupo de ícones": vazio = Todos os grupos; não muda o ícone escolhido */
const groupFilter = ref('')
const focusId = ref<string | null>(null)
const root = ref<HTMLElement | null>(null)
const toggle = ref<HTMLButtonElement | null>(null)
const search = ref<HTMLInputElement | null>(null)

/** o id vindo da API que o SPA ainda não conhece vale como "padrão" na tela */
const current = computed(() => (isKnownFlowIcon(props.modelValue) ? props.modelValue : null))
const name = computed(() => (current.value ? flowIconLabel(current.value) : 'Padrão'))
const support = computed(() => {
  if (props.disabled && props.disabledNote) return props.disabledNote
  if (props.note) return props.note
  if (props.variant === 'create') {
    return current.value ? 'Aparece no catálogo ao lado do nome.' : 'Fluxo de trabalho. Escolha outro para reconhecer o fluxo mais rápido no catálogo.'
  }
  return 'Aparece no catálogo ao lado do nome do fluxo.'
})
const buttonLabel = computed(() => {
  if (open.value) return 'Fechar'
  return props.variant === 'settings' && current.value ? 'Alterar ícone' : 'Escolher ícone'
})

const searching = computed(() => query.value.trim().length > 0)
const results = computed(() => searchFlowIcons(query.value, groupFilter.value || null))
/** o grupo do ícone atual vai no topo (sem ícone, "Geral" já é o primeiro) */
const groups = computed(() => {
  if (groupFilter.value) return FLOW_ICON_GROUPS.filter((g) => g.id === groupFilter.value)
  const first = flowIconGroupId(current.value)
  if (!first) return FLOW_ICON_GROUPS
  return [...FLOW_ICON_GROUPS.filter((g) => g.id === first), ...FLOW_ICON_GROUPS.filter((g) => g.id !== first)]
})
const groupLabel = computed(() => FLOW_ICON_GROUPS.find((g) => g.id === groupFilter.value)?.label ?? '')
const plural = (n: number) => `${n} ${n === 1 ? 'ícone' : 'ícones'}`
/** anúncio para o leitor de tela: busca com resultado (a linha visível), ou o total do grupo filtrado. Sem resultado, quem fala é o bloco "Nenhum ícone…". */
const statusText = computed(() => {
  const q = query.value.trim()
  if (searching.value) return results.value.length ? `${plural(results.value.length)} para “${q}”${groupLabel.value ? ` no grupo ${groupLabel.value}` : ''}` : ''
  return groupLabel.value ? `${plural(groups.value[0]?.icons.length ?? 0)} no grupo ${groupLabel.value}` : ''
})
/** busca sem resultado: com grupo ativo diz que o grupo está filtrando (senão parece que o ícone não existe) */
const emptyTitle = computed(() => (groupLabel.value ? `Nenhum ícone para “${query.value.trim()}” no grupo ${groupLabel.value}.` : 'Nenhum ícone encontrado.'))

async function openPanel() {
  open.value = true
  focusId.value = null
  await nextTick()
  search.value?.focus()
}
function closePanel(returnFocus = true) {
  open.value = false
  query.value = ''
  groupFilter.value = ''
  if (returnFocus) nextTick(() => toggle.value?.focus())
}
function onToggle() {
  if (props.disabled) return
  if (open.value) closePanel()
  else void openPanel()
}
/** Esc dentro do painel: fecha só o painel, devolve o foco ao botão e não deixa o Esc chegar ao diálogo */
function onPanelKeydown(e: KeyboardEvent) {
  if (e.key !== 'Escape') return
  e.stopPropagation()
  e.preventDefault()
  closePanel()
}

function choose(id: string | null) {
  emit('update:modelValue', id)
}

/** um único tabindex="0" por grupo: o último movido, senão o selecionado, senão o primeiro */
function tabbable(list: FlowIconEntry[]): string {
  const ids = list.map((i) => i.id)
  if (focusId.value && ids.includes(focusId.value)) return focusId.value
  if (current.value && ids.includes(current.value)) return current.value
  return ids[0]
}
function onGridKeydown(e: KeyboardEvent, list: FlowIconEntry[], index: number) {
  const last = list.length - 1
  let next = index
  if (e.key === 'ArrowRight' || e.key === 'ArrowDown') next = index === last ? 0 : index + 1
  else if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') next = index === 0 ? last : index - 1
  else if (e.key === 'Home') next = 0
  else if (e.key === 'End') next = last
  else return
  e.preventDefault()
  const id = list[next].id
  focusId.value = id
  choose(id)
  nextTick(() => root.value?.querySelector<HTMLElement>(`[data-icon-id="${id}"]`)?.focus())
}
</script>

<template>
  <div ref="root" class="tm-field if-field">
    <label :id="labelId">Ícone</label>
    <div class="if-row" role="group" :aria-labelledby="labelId">
      <div class="if-tile"><FlowIcon :icon="current" :size="22" /></div>
      <div class="if-name grow"><b>{{ name }}</b><span>{{ support }}</span></div>
      <button
        ref="toggle"
        type="button"
        class="tm-btn small"
        :disabled="disabled"
        :aria-expanded="open"
        :aria-controls="panelId"
        @click="onToggle"
      >{{ buttonLabel }}</button>
    </div>
    <div v-if="open" :id="panelId" class="ip" role="group" aria-label="Escolher ícone" @keydown="onPanelKeydown">
      <div class="ip-search">
        <div class="sw">
          <i class="pi pi-search" aria-hidden="true" />
          <input ref="search" v-model="query" type="search" placeholder="Buscar ícone (ex.: caminhão, contrato)" aria-label="Buscar ícone" autocomplete="off" />
        </div>
        <select v-model="groupFilter" class="ip-group" aria-label="Grupo de ícones">
          <option value="">Todos os grupos</option>
          <option v-for="g in FLOW_ICON_GROUPS" :key="g.id" :value="g.id">{{ g.label }}</option>
        </select>
      </div>
      <div v-if="statusText" :class="searching ? 'ip-live' : 'tm-sr-only'" role="status">{{ statusText }}</div>
      <div v-if="searching && !results.length" class="ip-empty" role="status">
        <i class="pi pi-search" style="font-size:18px" aria-hidden="true" />
        <span><b>{{ emptyTitle }}</b><br />Tente outra palavra, como o nome do setor ou do objeto do processo.</span>
        <span class="ip-empty-acts">
          <button v-if="groupFilter" type="button" class="tm-btn small" @click="groupFilter = ''; search?.focus()">Ver todos os grupos</button>
          <button type="button" class="tm-btn small" @click="query = ''; search?.focus()">Limpar busca</button>
        </span>
      </div>
      <div v-else class="ip-scroll">
        <section v-if="searching">
          <div class="ip-grid" role="radiogroup" aria-label="Resultado da busca">
            <button
              v-for="(ic, i) in results"
              :key="ic.id"
              type="button"
              role="radio"
              :data-icon-id="ic.id"
              :aria-checked="current === ic.id"
              :aria-label="ic.label"
              :title="ic.label"
              :tabindex="tabbable(results) === ic.id ? 0 : -1"
              @click="choose(ic.id)"
              @keydown="onGridKeydown($event, results, i)"
            ><component :is="ic.component" class="lu" :size="18" :stroke-width="2" aria-hidden="true" /></button>
          </div>
        </section>
        <template v-else>
          <section v-for="g in groups" :key="g.id">
            <h4 :id="`${uid}-g-${g.id}`">{{ g.label }}</h4>
            <div class="ip-grid" role="radiogroup" :aria-labelledby="`${uid}-g-${g.id}`">
              <button
                v-for="(ic, i) in g.icons"
                :key="ic.id"
                type="button"
                role="radio"
                :data-icon-id="ic.id"
                :aria-checked="current === ic.id"
                :aria-label="ic.label"
                :title="ic.label"
                :tabindex="tabbable(g.icons) === ic.id ? 0 : -1"
                @click="choose(ic.id)"
                @keydown="onGridKeydown($event, g.icons, i)"
              ><component :is="ic.component" class="lu" :size="18" :stroke-width="2" aria-hidden="true" /></button>
            </div>
          </section>
        </template>
      </div>
      <div class="ip-foot">
        <span v-if="current">Selecionado: <b>{{ flowIconLabel(current) }}</b></span>
        <span v-else>Nenhum escolhido: vale o ícone padrão.</span>
        <button type="button" class="tm-btn small ghost" :disabled="!current" @click="choose(null)">Usar ícone padrão</button>
      </div>
    </div>
  </div>
</template>
