<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import AutoComplete from 'primevue/autocomplete'
import DiagramGlyph from './DiagramGlyph.vue'
import type { DiagramView, SearchItem } from './useDiagramView'

// Barra do diagrama. `reduced` (acompanhamento): zoom, Ajustar, Tela cheia e Minimapa.
const props = defineProps<{ view: DiagramView; reduced?: boolean }>()
const emit = defineEmits<{ found: [elementId: string] }>()
const { zoomPercent, minimapOpen, numbersOn, legendOn, fullscreen, rootEl } = props.view

const query = ref<string | SearchItem>('')
const suggestions = ref<SearchItem[]>([])
const searchOpen = ref(false)
const fullscreenLabel = computed(() => (fullscreen.value ? 'Sair da tela cheia (Esc)' : 'Tela cheia'))
const INPUT_ID = `dg-search-${Math.random().toString(36).slice(2, 8)}`

const plain = (text: string) => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
function complete(event: { query: string }) {
  const term = plain(event.query.trim())
  suggestions.value = props.view.searchItems().filter((item) => plain(item.name).includes(term)).slice(0, 12)
}
// Busca, Enter e clique na sugestão passam pelo mesmo caminho: centraliza, seleciona (com destaque) e abre os detalhes
function onSelect(event: { value: SearchItem }) {
  query.value = event.value.name
  if (props.view.goTo(event.value.key)) emit('found', event.value.key)
}
async function openSearch() {
  searchOpen.value = !searchOpen.value
  if (searchOpen.value) { await nextTick(); document.getElementById(INPUT_ID)?.focus() }
}

// Ctrl+F só é capturado com o foco dentro do painel do diagrama; fora dele o do navegador continua valendo
function onKeydown(e: KeyboardEvent) {
  if (props.reduced || !(e.ctrlKey || e.metaKey) || e.key.toLowerCase() !== 'f') return
  if (!rootEl.value?.contains(document.activeElement)) return
  e.preventDefault()
  searchOpen.value = true
  void nextTick(() => { const input = document.getElementById(INPUT_ID) as HTMLInputElement | null; input?.focus(); input?.select() })
}
onMounted(() => window.addEventListener('keydown', onKeydown))
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown))
</script>

<template>
  <div class="dg-toolbar" role="toolbar" aria-label="Ferramentas do diagrama">
    <template v-if="!reduced">
      <button class="dg-toggle dg-search-btn" type="button" aria-label="Buscar etapa" title="Buscar etapa" :aria-expanded="searchOpen" @click="openSearch"><i class="pi pi-search" aria-hidden="true" /></button>
      <div class="dg-search" :class="{ open: searchOpen }">
        <i class="pi pi-search" aria-hidden="true" />
        <AutoComplete
          v-model="query"
          :suggestions="suggestions"
          option-label="name"
          :input-id="INPUT_ID"
          placeholder="Buscar etapa (Ctrl+F)"
          aria-label="Buscar etapa"
          append-to="self"
          :auto-option-focus="true"
          :min-length="1"
          @complete="complete"
          @option-select="onSelect"
        >
          <template #option="{ option }">
            <span class="dg-suggest"><DiagramGlyph :kind="option.glyph" />{{ option.name }}<span class="k">Etapa {{ option.number }}</span></span>
          </template>
        </AutoComplete>
      </div>
      <span class="dg-sep" />
    </template>
    <div class="dg-zoom">
      <button type="button" aria-label="Diminuir zoom" title="Diminuir zoom" :disabled="zoomPercent <= 25" @click="view.zoomOut()"><i class="pi pi-minus" aria-hidden="true" /></button>
      <span aria-live="polite">{{ zoomPercent }}%</span>
      <button type="button" aria-label="Aumentar zoom" title="Aumentar zoom" :disabled="zoomPercent >= 200" @click="view.zoomIn()"><i class="pi pi-plus" aria-hidden="true" /></button>
    </div>
    <button class="dg-toggle" type="button" aria-label="Ajustar" title="Ajustar" @click="view.fit()"><i class="pi pi-arrows-alt" aria-hidden="true" /><span class="lbl">Ajustar</span></button>
    <button class="dg-toggle" type="button" :aria-label="fullscreenLabel" :title="fullscreenLabel" @click="view.toggleFullscreen()">
      <i class="pi" :class="fullscreen ? 'pi-window-minimize' : 'pi-window-maximize'" aria-hidden="true" /><span class="lbl">{{ fullscreenLabel }}</span>
    </button>
    <span class="dg-sep sep-view" />
    <button class="dg-toggle dg-minimap-btn" type="button" aria-label="Minimapa" title="Minimapa" :aria-pressed="minimapOpen" @click="view.toggleMinimap()"><i class="pi pi-map" aria-hidden="true" /><span class="lbl">Minimapa</span></button>
    <template v-if="!reduced">
      <button class="dg-toggle" type="button" aria-label="Números" title="Números" :aria-pressed="numbersOn" @click="view.toggleNumbers()"><i class="pi pi-hashtag" aria-hidden="true" /><span class="lbl">Números</span></button>
      <button class="dg-toggle" type="button" aria-label="Legenda" title="Legenda" :aria-pressed="legendOn" @click="view.toggleLegend()"><i class="pi pi-list" aria-hidden="true" /><span class="lbl">Legenda</span></button>
    </template>
  </div>
</template>
