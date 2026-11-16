<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { useKnowledgeNav } from '@/docsKnowledge/useKnowledgeNav'
import { useDocsAdmin } from '@/docsKnowledge/useDocsAdmin'

// Menu da coleção aberta (como no desenho): volta à home, nome da coleção, busca na coleção e grupos de páginas.
const route = useRoute()
const router = useRouter()
const { trees, loadTree } = useKnowledgeNav()
const { isAdmin } = useDocsAdmin()

const collectionSlug = computed(() => String(route.params.collectionSlug ?? ''))
const activePage = computed(() => (typeof route.params.slug === 'string' ? route.params.slug : ''))
const tree = computed(() => trees[collectionSlug.value] ?? null)
const missing = ref(false)

const query = ref('')
const collapsed = reactive<Record<string, boolean>>({})

watch(
  collectionSlug,
  async (slug) => {
    if (!slug) return
    missing.value = false
    query.value = ''
    await loadTree(slug)
    missing.value = !trees[slug]
  },
  { immediate: true },
)

function toggle(group: string) {
  collapsed[group] = !collapsed[group]
}

function submit() {
  const q = query.value.trim()
  router.push({ name: 'docs-knowledge-search', query: { ...(q ? { q } : {}), collection: collectionSlug.value } })
}
</script>

<template>
  <aside class="docs-sidebar docs-kb-sidebar" aria-label="Menu da documentação">
    <RouterLink class="docs-kb-sidebar__back" :to="{ name: 'docs-knowledge-home' }">‹ Base de conhecimento</RouterLink>
    <p class="docs-kb-sidebar__title">{{ tree?.collection.name ?? '…' }}</p>

    <form class="docs-search" role="search" @submit.prevent="submit">
      <input v-model="query" type="search" placeholder="Buscar nesta documentação" aria-label="Buscar nesta documentação" />
    </form>

    <nav aria-label="Páginas da documentação">
      <p v-if="missing" class="docs-sidebar__empty">Não foi possível carregar o menu.</p>
      <p v-else-if="!tree" class="docs-sidebar__empty">Carregando…</p>
      <template v-else>
        <div v-for="g in tree.groups" :key="g.name" class="docs-group">
          <button type="button" class="docs-group__toggle" :aria-expanded="!collapsed[g.name]" @click="toggle(g.name)">
            <i :class="collapsed[g.name] ? 'pi pi-chevron-right' : 'pi pi-chevron-down'" aria-hidden="true" />
            <span>{{ g.name }}</span>
          </button>
          <ul v-if="!collapsed[g.name]" class="docs-group__items">
            <li v-for="p in g.pages" :key="p.slug">
              <RouterLink
                :to="{ name: 'docs-knowledge-page', params: { collectionSlug, slug: p.slug } }"
                :class="{ 'is-active': activePage === p.slug }"
                :aria-current="activePage === p.slug ? 'page' : undefined"
              >
                {{ p.title }}
              </RouterLink>
            </li>
          </ul>
        </div>
      </template>
    </nav>
    <RouterLink v-if="isAdmin" class="docs-kb-btn docs-kb-sidebar__new" :to="{ name: 'docs-knowledge-new', params: { collectionSlug } }">
      <i class="pi pi-plus" aria-hidden="true" /> Nova página
    </RouterLink>
  </aside>
</template>
