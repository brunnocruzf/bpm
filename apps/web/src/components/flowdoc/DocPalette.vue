<script setup lang="ts">
/**
 * Paleta completa BPMN 2.0 em português (70 tipos + ligações + ferramentas + raias).
 * Coluna de categorias (.dg-pal) à esquerda do canvas com Buscar e Limites separados,
 * e menu lateral (.pal-fly) limitado para nunca cobrir a marca d'água `.bjs-powered-by`.
 */
import { computed, nextTick, ref } from 'vue'
import DocGlyph from './DocGlyph.vue'
import { DOC_PALETTE, NOT_SUPPORTED, type DocPaletteCategory, type DocPaletteEntry, type DocPaletteVariant } from './docPaletteData'

const props = defineProps<{ activeTool?: string | null }>()
const emit = defineEmits<{
  trigger: [payload: { entry: DocPaletteEntry; event?: Event; keyboard?: boolean; variant?: DocPaletteVariant }]
}>()

const RAIL_LABEL: Record<string, string> = {
  tools: 'Ferramentas',
  part: 'Pools',
  act: 'Atividades',
  ev: 'Eventos',
  gw: 'Gateways',
  data: 'Dados',
}

type FlyoutMode = string | 'search' | 'limits' | null

const openMode = ref<FlyoutMode>(null)
const query = ref('')
const expandedVariants = ref<string | null>(null)
const railButtons = new Map<string, HTMLButtonElement>()
const searchInput = ref<HTMLInputElement>()

const norm = (s: string) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()

const openCategory = computed<DocPaletteCategory | null>(() =>
  openMode.value && openMode.value !== 'search' && openMode.value !== 'limits'
    ? DOC_PALETTE.find((c) => c.id === openMode.value) ?? null
    : null,
)

function categoryCount(cat: DocPaletteCategory): number {
  return cat.groups.reduce((sum, g) => sum + g.items.length, 0)
}

const allSearchable = computed(() => {
  const out: { category: string; entry: DocPaletteEntry; variant?: DocPaletteVariant }[] = []
  for (const cat of DOC_PALETTE) {
    for (const grp of cat.groups) {
      for (const item of grp.items) {
        out.push({ category: cat.label, entry: item })
        if (item.variants) {
          for (const v of item.variants) {
            out.push({ category: cat.label, entry: item, variant: v })
          }
        }
      }
    }
  }
  return out
})

const searchResults = computed(() => {
  const q = norm(query.value.trim())
  if (!q) return allSearchable.value.slice(0, 8)
  return allSearchable.value.filter((r) =>
    norm(`${r.variant?.label ?? r.entry.label} ${r.entry.hint ?? ''} ${r.category}`).includes(q),
  )
})

function togglePanel(mode: Exclude<FlyoutMode, null>) {
  if (openMode.value === mode) {
    closeFlyout(true)
    return
  }
  openMode.value = mode
  query.value = ''
  expandedVariants.value = null
  if (mode === 'search') {
    void nextTick(() => searchInput.value?.focus({ preventScroll: true }))
  }
}

function closeFlyout(restoreFocus = false) {
  const prev = openMode.value
  openMode.value = null
  query.value = ''
  expandedVariants.value = null
  if (restoreFocus && prev) railButtons.get(prev)?.focus({ preventScroll: true })
}

function onPointerStart(entry: DocPaletteEntry, e: Event, variant?: DocPaletteVariant) {
  if (entry.variants?.length && !variant) {
    expandedVariants.value = expandedVariants.value === entry.id ? null : entry.id
    return
  }
  emit('trigger', { entry, event: e, keyboard: false, variant })
  closeFlyout(false)
}

function onKeyboardPick(entry: DocPaletteEntry, variant?: DocPaletteVariant) {
  if (entry.variants?.length && !variant) {
    expandedVariants.value = expandedVariants.value === entry.id ? null : entry.id
    return
  }
  emit('trigger', { entry, keyboard: true, variant })
  closeFlyout(true)
}

defineExpose({ close: () => closeFlyout(false) })
</script>

<template>
  <div class="pal-wrap" @keydown.esc.stop="closeFlyout(true)">
    <div class="dg-pal" role="toolbar" aria-label="Paleta de elementos BPMN" aria-orientation="vertical">
      <button
        v-for="cat in DOC_PALETTE"
        :key="cat.id"
        :ref="(el) => { if (el) railButtons.set(cat.id, el as HTMLButtonElement) }"
        type="button"
        class="pal-cat"
        :aria-pressed="openMode === cat.id"
        :aria-expanded="openMode === cat.id"
        :aria-label="cat.label"
        :title="cat.label"
        @click="togglePanel(cat.id)"
      >
        <i class="pi" :class="cat.icon" aria-hidden="true" />
        <span>{{ RAIL_LABEL[cat.id] ?? cat.label.split(' ')[0] }}</span>
      </button>

      <span class="pal-sep" aria-hidden="true" />

      <button
        :ref="(el) => { if (el) railButtons.set('search', el as HTMLButtonElement) }"
        type="button"
        class="pal-cat"
        :aria-pressed="openMode === 'search'"
        :aria-expanded="openMode === 'search'"
        aria-label="Buscar elemento"
        title="Buscar elemento"
        @click="togglePanel('search')"
      >
        <i class="pi pi-search" aria-hidden="true" />
        <span>Buscar</span>
      </button>

      <button
        :ref="(el) => { if (el) railButtons.set('limits', el as HTMLButtonElement) }"
        type="button"
        class="pal-cat"
        :aria-pressed="openMode === 'limits'"
        :aria-expanded="openMode === 'limits'"
        aria-label="O que não está na paleta"
        title="O que não está na paleta"
        @click="togglePanel('limits')"
      >
        <i class="pi pi-info-circle" aria-hidden="true" />
        <span>Limites</span>
      </button>
    </div>

    <!-- Categorias -->
    <div
      v-if="openCategory"
      class="pal-fly"
      role="group"
      :aria-label="`Paleta: ${openCategory.label}`"
    >
      <div class="pal-head">
        <b>{{ openCategory.label }}</b>
        <span class="tm-muted pal-n">{{ categoryCount(openCategory) }}</span>
        <button type="button" class="ins-close" aria-label="Fechar paleta" @click="closeFlyout(true)">
          <i class="pi pi-times" aria-hidden="true" />
        </button>
      </div>

      <div class="pal-scroll">
        <template v-for="(grp, gi) in openCategory.groups" :key="gi">
          <h5 v-if="grp.title">{{ grp.title }}</h5>
          <div class="pal-grid">
            <template v-for="item in grp.items" :key="item.id">
              <button
                type="button"
                class="pal-item"
                :title="item.hint || item.label"
                :aria-pressed="item.toolName ? activeTool === item.toolName : undefined"
                :aria-expanded="item.variants ? expandedVariants === item.id : undefined"
                @mousedown.prevent="onPointerStart(item, $event)"
                @keydown.enter.prevent="onKeyboardPick(item)"
                @keydown.space.prevent="onKeyboardPick(item)"
              >
                <span class="g"><DocGlyph :spec="item.sp" /></span>
                <span class="t">
                  <b>{{ item.label }}</b>
                  <small v-if="item.hint">{{ item.hint }}</small>
                </span>
                <i v-if="item.variants" class="pi" :class="expandedVariants === item.id ? 'pi-chevron-up' : 'pi-chevron-down'" aria-hidden="true" />
              </button>

              <div v-if="item.variants && expandedVariants === item.id" class="pal-subgrid">
                <button
                  v-for="v in item.variants"
                  :key="v.id"
                  type="button"
                  class="pal-item pal-subitem"
                  @mousedown.prevent="onPointerStart(item, $event, v)"
                  @keydown.enter.prevent="onKeyboardPick(item, v)"
                  @keydown.space.prevent="onKeyboardPick(item, v)"
                >
                  <span class="g"><DocGlyph :spec="v.sp" /></span>
                  <span class="t"><b>{{ v.label }}</b></span>
                </button>
              </div>
            </template>
          </div>
        </template>

        <p v-if="openCategory.foot" class="pal-foot">
          <i class="pi pi-info-circle" aria-hidden="true" /> {{ openCategory.foot }}
        </p>
      </div>
    </div>

    <!-- Buscar -->
    <div
      v-else-if="openMode === 'search'"
      class="pal-fly"
      role="group"
      aria-label="Buscar elemento"
    >
      <div class="pal-head">
        <b>Buscar elemento</b>
        <button type="button" class="ins-close" aria-label="Fechar paleta" @click="closeFlyout(true)">
          <i class="pi pi-times" aria-hidden="true" />
        </button>
      </div>

      <div class="pal-scroll">
        <div class="dg-search pal-search">
          <i class="pi pi-search" aria-hidden="true" />
          <input
            ref="searchInput"
            v-model="query"
            type="search"
            placeholder="Ex.: temporizador, gateway, raia"
            aria-label="Buscar elemento"
          />
        </div>
        <h5>{{ query.trim() ? `${searchResults.length} resultado(s)` : 'Sugestões' }}</h5>
        <div v-if="searchResults.length" class="pal-grid">
          <button
            v-for="(r, idx) in searchResults"
            :key="`${r.entry.id}-${r.variant?.id ?? idx}`"
            type="button"
            class="pal-item"
            :aria-pressed="r.entry.toolName ? activeTool === r.entry.toolName : undefined"
            @mousedown.prevent="onPointerStart(r.entry, $event, r.variant)"
            @keydown.enter.prevent="onKeyboardPick(r.entry, r.variant)"
            @keydown.space.prevent="onKeyboardPick(r.entry, r.variant)"
          >
            <span class="g"><DocGlyph :spec="r.variant?.sp ?? r.entry.sp" /></span>
            <span class="t">
              <b>{{ r.variant?.label ?? r.entry.label }}</b>
              <small>{{ r.category }}</small>
            </span>
          </button>
        </div>
        <p v-else class="tm-hint">Nada encontrado.</p>
      </div>
    </div>

    <!-- Limites -->
    <div
      v-else-if="openMode === 'limits'"
      class="pal-fly"
      role="group"
      aria-label="Limites da paleta"
    >
      <div class="pal-head">
        <b>O que não está na paleta</b>
        <button type="button" class="ins-close" aria-label="Fechar paleta" @click="closeFlyout(true)">
          <i class="pi pi-times" aria-hidden="true" />
        </button>
      </div>

      <div class="pal-scroll">
        <p class="tm-hint" style="margin-top:0">Não disponíveis neste editor:</p>
        <ul class="pal-lim">
          <li v-for="ns in NOT_SUPPORTED" :key="ns">
            <i class="pi pi-ban" aria-hidden="true" /> {{ ns }}
          </li>
        </ul>
        <p class="pal-foot">
          <i class="pi pi-info-circle" aria-hidden="true" /> Arquivos .bpmn que os contenham não são aceitos na importação.
        </p>
      </div>
    </div>
  </div>
</template>

<style scoped>
.pal-wrap { position: absolute; inset: 0; pointer-events: none; z-index: 42; }
.dg-pal {
  pointer-events: auto;
  position: absolute; left: 10px; top: 10px; z-index: 42;
  width: 68px; max-height: calc(100% - 20px); overflow-y: auto; scrollbar-width: thin;
  padding: 5px 4px; background: #fff; border: 1px solid #c4d1dc; border-radius: 10px;
  box-shadow: 0 6px 18px rgba(25, 46, 68, .1); display: grid; gap: 2px;
}
.pal-cat {
  display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 3px;
  padding: 6px 2px; border: 0; border-radius: 7px; background: transparent;
  color: #344659; font-family: inherit; font-size: 9.5px; font-weight: 650; cursor: pointer; text-align: center; line-height: 1.15;
}
.pal-cat i { font-size: 13px; color: #4e6275; }
.pal-cat:hover { background: #f2f6f9; }
.pal-cat[aria-pressed="true"] { background: var(--brand-soft); color: var(--brand-ink); }
.pal-cat[aria-pressed="true"] i { color: var(--brand-text); }
.pal-cat:focus-visible, .pal-item:focus-visible, .ins-close:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 2px; }
.pal-sep { height: 1px; background: var(--line); margin: 3px 4px; }

.pal-fly {
  pointer-events: auto;
  position: absolute; left: 84px; top: 10px; z-index: 45;
  width: min(316px, calc(100% - 96px));
  /* Folga inferior de 70px garante que o flyout termine acima da marca d'água mesmo em stage estreito */
  max-height: calc(100% - 70px);
  background: #fff; border: 1px solid #c4d1dc; border-radius: 10px;
  box-shadow: 0 12px 28px rgba(25, 46, 68, .16); display: flex; flex-direction: column; overflow: hidden;
}
.pal-head { display: flex; align-items: center; gap: 8px; padding: 9px 12px; border-bottom: 1px solid #edf1f4; font-size: 12.5px; color: #1f2d3b; flex: none; }
.pal-head .ins-close { margin-left: auto; }
.pal-n { font-size: 11px; }
.pal-scroll { padding: 10px 12px; overflow-y: auto; display: grid; gap: 8px; flex: 1 1 auto; min-height: 0; align-content: start; }
.pal-scroll h5 { margin: 4px 0 2px; font-size: 10px; text-transform: uppercase; letter-spacing: .08em; color: #647587; font-weight: 750; }
.pal-grid { display: grid; gap: 3px; }
.pal-subgrid { display: grid; gap: 2px; margin: 2px 0 4px 18px; padding-left: 8px; border-left: 2px solid #e3eaf0; }
.pal-item {
  display: flex; align-items: center; gap: 9px; padding: 6px 8px;
  border: 1px solid transparent; border-radius: 7px; background: transparent;
  text-align: left; font-family: inherit; cursor: grab; color: #26384a; width: 100%;
}
.pal-item:hover, .pal-item[aria-pressed="true"] { background: #f3f7fa; border-color: #e1e8ef; }
.pal-item .g { width: 26px; height: 20px; display: grid; place-items: center; flex: none; color: #31465a; }
.pal-item .t { min-width: 0; flex: 1 1 auto; }
.pal-item .t b { display: block; font-size: 12px; font-weight: 600; color: #1f2d3b; }
.pal-item .t small { display: block; font-size: 10.5px; color: var(--muted); line-height: 1.3; }
.pal-subitem { padding: 5px 6px; }
.pal-foot { margin: 4px 0 0; padding: 8px 10px; border-radius: 7px; background: #f6f9fb; color: #526677; font-size: 11px; line-height: 1.4; display: flex; gap: 6px; align-items: flex-start; }
.pal-lim { margin: 0; padding: 0; list-style: none; display: grid; gap: 6px; font-size: 12px; color: #7b3636; }
.pal-lim li { display: flex; gap: 7px; align-items: center; padding: 6px 8px; border-radius: 7px; background: var(--red-soft); }

.pal-search { position: relative; width: 100%; max-width: none; }
.pal-search > i { position: absolute; left: 10px; top: 50%; transform: translateY(-50%); font-size: 12px; color: #6b7a8a; pointer-events: none; }
.pal-search input { width: 100%; box-sizing: border-box; height: 30px; padding: 0 10px 0 30px; border: 1px solid #c4d1dc; border-radius: 7px; font: inherit; font-size: 12px; color: #22313f; }
.pal-search input:focus { outline: 2px solid var(--focus-ring); outline-offset: 1px; }
</style>
