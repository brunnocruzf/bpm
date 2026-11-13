<script setup lang="ts">
/**
 * Busca global do topo (M11, protótipo onda-4 boards 01 a 03): procura nas solicitações que a pessoa pode ver por
 * protocolo, solicitante, fluxo e campos pesquisáveis. O foco fica sempre no campo; as setas percorrem as opções
 * (aria-activedescendant), Enter abre a opção ou a página com todos os resultados e Esc fecha a lista.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter, type RouteLocationRaw } from 'vue-router'
import { api, ApiError } from '@/api/http'
import type { SearchResponse } from '@/api/types'
import StatusPill from '@/components/StatusPill.vue'
import { flowCaption, resultCaption, resultCount, SEARCH_MIN, SEARCH_MIN_TEXT } from '@/composables/searchView'

const DEBOUNCE_MS = 300
const router = useRouter()

const root = ref<HTMLElement>()
const input = ref<HTMLInputElement>()
const q = ref('')
const open = ref(false)
const loading = ref(false)
const result = ref<SearchResponse | null>(null)
const error = ref<string | null>(null)
const active = ref(-1)
let timer: number | undefined
let seq = 0

const term = computed(() => q.value.trim())
const tooShort = computed(() => term.value.length > 0 && term.value.length < SEARCH_MIN)
/** resultado do termo atual: enquanto a nova busca não volta, a lista anterior continua na tela */
const shown = computed(() => (tooShort.value ? null : result.value))
const options = computed(() => [
  ...(shown.value?.data ?? []).map((r) => ({ id: `gs-r-${r.id}`, to: { name: 'instance', params: { id: r.id } } as RouteLocationRaw })),
  ...(shown.value?.flows ?? []).map((f) => ({ id: `gs-f-${f.key}`, to: { name: 'monitor', query: { flow: f.key } } as RouteLocationRaw })),
])
const activeId = computed(() => options.value[active.value]?.id)
const allTo = computed<RouteLocationRaw>(() => ({ name: 'search', query: { q: term.value } }))

async function run(text: string) {
  const mine = ++seq
  loading.value = true
  try {
    const res = await api<SearchResponse>('/search', { query: { q: text, scope: 'top', page: 1, perPage: 20 } })
    if (mine !== seq) return
    result.value = res
    error.value = null
    active.value = -1
  } catch (e) {
    if (mine !== seq) return
    result.value = null
    error.value = e instanceof ApiError && e.status === 422 ? (e.errors.q?.[0] ?? e.message) : 'Não foi possível buscar agora. Tente de novo em instantes.'
  } finally {
    if (mine === seq) loading.value = false
  }
}

function onInput() {
  window.clearTimeout(timer)
  open.value = term.value.length > 0
  if (term.value.length < SEARCH_MIN) {
    seq++
    loading.value = false
    result.value = null
    error.value = null
    active.value = -1
    return
  }
  timer = window.setTimeout(() => run(term.value), DEBOUNCE_MS)
}

function close() {
  open.value = false
  active.value = -1
}

function go(to: RouteLocationRaw) {
  close()
  q.value = ''
  result.value = null
  router.push(to)
  input.value?.focus()
}

function onKeydown(e: KeyboardEvent) {
  if (e.key === 'Escape') {
    if (open.value) { e.preventDefault(); close() }
    return
  }
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault()
    if (!term.value) return
    open.value = true
    const n = options.value.length
    if (!n) return
    active.value = e.key === 'ArrowDown' ? (active.value + 1) % n : (active.value <= 0 ? n - 1 : active.value - 1)
    document.getElementById(activeId.value!)?.scrollIntoView({ block: 'nearest' })
    return
  }
  if (e.key === 'Enter') {
    e.preventDefault()
    const option = options.value[active.value]
    if (open.value && option) go(option.to)
    else if (term.value.length >= SEARCH_MIN) go(allTo.value)
    else open.value = term.value.length > 0
  }
}

function onPointerDown(e: PointerEvent) {
  if (open.value && root.value && !root.value.contains(e.target as Node)) close()
}

onMounted(() => document.addEventListener('pointerdown', onPointerDown))
onBeforeUnmount(() => {
  document.removeEventListener('pointerdown', onPointerDown)
  window.clearTimeout(timer)
})
</script>

<template>
  <form ref="root" class="tm-search" role="search" @submit.prevent>
    <i class="pi pi-search" aria-hidden="true" />
    <input
      ref="input" v-model="q" type="text" placeholder="Buscar solicitação por número (ex.: IRR-000001/26)..." aria-label="Buscar solicitação"
      role="combobox" aria-autocomplete="list" aria-controls="gs-list" :aria-expanded="open" :aria-activedescendant="open ? activeId : undefined"
      autocomplete="off" @input="onInput" @keydown="onKeydown" @focus="open = term.length > 0"
    />
    <div v-if="open" id="gs-list" class="o4-sdrop" role="listbox" aria-label="Resultados da busca">
      <div v-if="tooShort" class="o4-sempty"><i class="pi pi-search" aria-hidden="true" /><span>{{ SEARCH_MIN_TEXT }}</span></div>
      <div v-else-if="error" class="o4-sempty"><i class="pi pi-search" aria-hidden="true" /><span>{{ error }}</span></div>
      <div v-else-if="!shown" class="o4-sempty"><i class="pi pi-search" aria-hidden="true" /><span>Buscando…</span></div>
      <div v-else-if="!shown.data.length && !shown.flows.length" class="o4-sempty">
        <i class="pi pi-search" aria-hidden="true" />
        <span><b>Nada encontrado para “{{ shown.query }}”.</b><br />A busca mostra só as solicitações que você pode ver. Confira o número ou procure pelo nome de quem abriu.</span>
      </div>
      <template v-else>
        <template v-if="shown.data.length">
          <div class="o4-sg" role="presentation">Solicitações</div>
          <RouterLink
            v-for="(r, i) in shown.data" :id="`gs-r-${r.id}`" :key="r.id" class="o4-sr" :class="{ sel: active === i }" role="option" :aria-selected="active === i"
            tabindex="-1" :to="{ name: 'instance', params: { id: r.id } }" @click.prevent="go({ name: 'instance', params: { id: r.id } })" @mousemove="active = i"
          >
            <span class="o4-sr-id">{{ r.number }}</span>
            <span class="o4-sr-main"><b>{{ r.flowName }}</b><small>{{ resultCaption(r) }}</small></span>
            <StatusPill :status="r.status" />
          </RouterLink>
        </template>
        <template v-if="shown.flows.length">
          <div class="o4-sg" role="presentation">Fluxos</div>
          <RouterLink
            v-for="(f, j) in shown.flows" :id="`gs-f-${f.key}`" :key="f.key" class="o4-sr" :class="{ sel: active === shown.data.length + j }" role="option"
            :aria-selected="active === shown.data.length + j" tabindex="-1" :to="{ name: 'monitor', query: { flow: f.key } }"
            @click.prevent="go({ name: 'monitor', query: { flow: f.key } })" @mousemove="active = shown.data.length + j"
          >
            <span class="o4-sr-id"><i class="pi pi-sitemap" aria-hidden="true" /></span>
            <span class="o4-sr-main"><b>{{ f.name }}</b><small>{{ flowCaption(f.name, f.runningCount) }}</small></span>
          </RouterLink>
        </template>
        <div class="o4-sfoot" role="presentation">
          <span>{{ resultCount(shown.meta.total, shown.meta.totalCapped) }}</span>
          <RouterLink :to="allTo" tabindex="-1" @click.prevent="go(allTo)">Ver todos os resultados</RouterLink>
        </div>
      </template>
      <span class="tm-sr-only" aria-live="polite">{{ loading ? '' : shown ? resultCount(shown.meta.total, shown.meta.totalCapped) : '' }}</span>
    </div>
  </form>
</template>
