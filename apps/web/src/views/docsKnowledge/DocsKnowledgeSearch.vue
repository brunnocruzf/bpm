<script setup lang="ts">
import { ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { search } from '@/docsKnowledge/api'
import { useKnowledgeNav } from '@/docsKnowledge/useKnowledgeNav'
import type { KnowledgeBaseSearchResult } from '@/docsKnowledge/catalog'

const route = useRoute()
const router = useRouter()
const { home, loadHome } = useKnowledgeNav()
loadHome()

const query = ref(typeof route.query.q === 'string' ? route.query.q : '')
const collection = ref(typeof route.query.collection === 'string' ? route.query.collection : '')
const results = ref<KnowledgeBaseSearchResult['data']>([])
const searched = ref('')
const loading = ref(false)
const error = ref('')
let request = 0

// trecho do resultado com o termo buscado em destaque; sem v-html: o texto da API nunca vira HTML
type Part = { text: string; hit: boolean }
const plain = (text: string) => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()

function highlight(snippet: string, q: string): Part[] {
  // o espaço antes de pontuação vem da remoção de marcas do Markdown no servidor
  const text = snippet.replace(/\s+([.,;:!?])/g, '$1')
  const hay = [...text].map((c) => plain(c) || c).join('')
  if (hay.length !== text.length) return [{ text, hit: false }]
  const ranges: [number, number][] = []
  for (const term of plain(q).split(/\s+/).filter((t) => t.length >= 2)) {
    for (let i = hay.indexOf(term); i >= 0; i = hay.indexOf(term, i + term.length)) ranges.push([i, i + term.length])
  }
  ranges.sort((a, b) => a[0] - b[0])
  const parts: Part[] = []
  let pos = 0
  for (const [start, end] of ranges) {
    if (end <= pos) continue
    const from = Math.max(start, pos)
    if (from > pos) parts.push({ text: text.slice(pos, from), hit: false })
    parts.push({ text: text.slice(from, end), hit: true })
    pos = end
  }
  if (pos < text.length) parts.push({ text: text.slice(pos), hit: false })
  return parts
}

async function run() {
  const q = query.value.trim()
  const current = ++request
  error.value = ''
  if (q.length < 2) {
    results.value = []
    searched.value = ''
    loading.value = false
    return
  }
  loading.value = true
  try {
    const data = await search(q, collection.value || undefined)
    if (current !== request) return
    results.value = data.data
    searched.value = q
  } catch {
    if (current !== request) return
    error.value = 'Não foi possível buscar agora. Tente de novo em instantes.'
    results.value = []
  } finally {
    if (current === request) loading.value = false
  }
}

// o endereço guarda a busca (link compartilhável, botão Voltar)
function submit() {
  const q = query.value.trim()
  router.push({ name: 'docs-knowledge-search', query: { ...(q ? { q } : {}), ...(collection.value ? { collection: collection.value } : {}) } })
}

watch(
  () => route.query,
  (q) => {
    query.value = typeof q.q === 'string' ? q.q : ''
    collection.value = typeof q.collection === 'string' ? q.collection : ''
    run()
  },
  { immediate: true },
)
document.title = 'Buscar · Base de conhecimento'
</script>

<template>
  <div class="docs-kb-page docs-kb-search">
    <nav class="docs-breadcrumb" aria-label="Você está em">
      <ol>
        <li><RouterLink :to="{ name: 'docs-knowledge-home' }">Base de conhecimento</RouterLink></li>
        <li aria-current="page">Buscar</li>
      </ol>
    </nav>
    <h1 class="docs-title">Buscar</h1>

    <form class="docs-kb-searchbar" role="search" @submit.prevent="submit">
      <label class="docs-kb-searchbar__field">
        <i class="pi pi-search" aria-hidden="true" />
        <input v-model="query" type="search" placeholder="Digite pelo menos 2 caracteres" aria-label="Termo de busca" autofocus />
      </label>
      <select v-model="collection" aria-label="Filtrar por documentação" @change="submit">
        <option value="">Todas as documentações</option>
        <option v-for="c in home?.collections ?? []" :key="c.slug" :value="c.slug">{{ c.name }}</option>
      </select>
      <button type="submit">Buscar</button>
    </form>

    <p v-if="loading" class="docs-kb-state">Buscando…</p>
    <p v-else-if="error" class="docs-kb-state" role="alert">{{ error }}</p>
    <template v-else-if="searched">
      <p class="docs-kb-results__count" role="status">
        {{ results.length === 0 ? 'Nenhum resultado' : `${results.length} ${results.length === 1 ? 'resultado' : 'resultados'}` }} para “{{ searched }}”
      </p>
      <ul v-if="results.length" class="docs-kb-results">
        <li v-for="r in results" :key="`${r.collection}/${r.slug}`">
          <RouterLink :to="{ name: 'docs-knowledge-page', params: { collectionSlug: r.collection, slug: r.slug } }">
            <span class="docs-kb-results__title">{{ r.title }}</span>
            <span class="docs-kb-results__path">{{ r.collectionName }} · {{ r.group }}</span>
            <span class="docs-kb-results__snippet"><template v-for="(p, i) in highlight(r.snippet, searched)" :key="i"><mark v-if="p.hit">{{ p.text }}</mark><template v-else>{{ p.text }}</template></template></span>
          </RouterLink>
        </li>
      </ul>
      <p v-else class="docs-kb-state">Tente outras palavras ou escolha “Todas as documentações”.</p>
    </template>
    <p v-else class="docs-kb-state">Digite pelo menos 2 caracteres para buscar.</p>
  </div>
</template>
