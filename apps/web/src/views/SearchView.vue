<script setup lang="ts">
/** "Ver todos os resultados" da busca global (M11, protótipo onda-4 board 04): contagem exata e paginação. */
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Paginator from 'primevue/paginator'
import { api, ApiError } from '@/api/http'
import type { SearchResponse } from '@/api/types'
import StatusPill from '@/components/StatusPill.vue'
import { matchLabel, SEARCH_MIN, SEARCH_MIN_TEXT } from '@/composables/searchView'

const PER_PAGE = 20
const route = useRoute()
const router = useRouter()

const result = ref<SearchResponse | null>(null)
const loading = ref(false)
const error = ref<string | null>(null)
const term = computed(() => String(route.query.q ?? '').trim())
const page = computed(() => Math.max(1, Number(route.query.page) || 1))
const total = computed(() => result.value?.meta.total ?? 0)

let seq = 0
async function load() {
  const mine = ++seq
  result.value = null
  error.value = null
  if (term.value.length < SEARCH_MIN) {
    error.value = SEARCH_MIN_TEXT
    return
  }
  loading.value = true
  try {
    const res = await api<SearchResponse>('/search', { query: { q: term.value, scope: 'all', page: page.value, perPage: PER_PAGE } })
    if (mine === seq) result.value = res
  } catch (e) {
    if (mine === seq) error.value = e instanceof ApiError && e.status === 422 ? (e.errors.q?.[0] ?? e.message) : 'Não foi possível buscar agora. Tente de novo em instantes.'
  } finally {
    if (mine === seq) loading.value = false
  }
}

watch(() => [term.value, page.value], load, { immediate: true })

function toPage(p: number) {
  router.push({ query: { ...route.query, page: p > 1 ? String(p) : undefined } })
  window.scrollTo({ top: 0 })
}
</script>

<template>
  <div class="tm-crumbs"><RouterLink :to="{ name: 'catalog' }">Início</RouterLink><span class="sep">›</span><span>Busca</span></div>
  <div class="tm-heading">
    <div>
      <h1>Resultados para “{{ term }}”</h1>
      <p v-if="result" class="tm-subtitle">{{ total === 1 ? '1 solicitação' : `${total} solicitações` }} que você pode ver. Busca por protocolo, solicitante, fluxo e campos marcados como pesquisáveis.</p>
    </div>
  </div>

  <div v-if="error" class="tm-panel tm-empty">{{ error }}</div>
  <div v-else-if="loading && !result" class="tm-panel tm-empty">Carregando…</div>
  <div v-else-if="result && !result.data.length" class="tm-panel o4-sempty">
    <i class="pi pi-search" aria-hidden="true" />
    <span><b>Nada encontrado para “{{ result.query }}”.</b><br />A busca mostra só as solicitações que você pode ver. Confira o número ou procure pelo nome de quem abriu.</span>
  </div>
  <section v-else-if="result" class="tm-panel">
    <div class="tm-table-wrap">
      <table class="tm-table" style="min-width:0">
        <thead><tr><th>Solicitação</th><th>Fluxo</th><th>Solicitante</th><th>Etapa atual</th><th>Status</th><th>Encontrado em</th></tr></thead>
        <tbody>
          <tr v-for="r in result.data" :key="r.id">
            <td style="white-space:nowrap"><RouterLink :to="{ name: 'instance', params: { id: r.id } }"><b>{{ r.number }}</b></RouterLink></td>
            <td>{{ r.flowName }}</td>
            <td>{{ r.requesterName }}</td>
            <td><template v-if="r.currentStages.length"><div v-for="s in r.currentStages" :key="s">{{ s }}</div></template><span v-else class="tm-muted">—</span></td>
            <td><StatusPill :status="r.status" /></td>
            <td class="o4-why">{{ matchLabel(r) }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
  <Paginator v-if="total > PER_PAGE" :rows="PER_PAGE" :total-records="total" :first="(page - 1) * PER_PAGE" @page="(e) => toPage(e.page + 1)" />
</template>
