<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { createPage } from '@/docsKnowledge/api'
import type { KnowledgeBaseCollectionInput } from '@/docsKnowledge/api'
import { useDocsAdmin } from '@/docsKnowledge/useDocsAdmin'
import { refreshHome, useKnowledgeNav } from '@/docsKnowledge/useKnowledgeNav'
import KnowledgeCollectionDialog from '@/components/docsKnowledge/KnowledgeCollectionDialog.vue'
import KnowledgeShortcutsDialog from '@/components/docsKnowledge/KnowledgeShortcutsDialog.vue'

const router = useRouter()
const { home, failed, loadHome } = useKnowledgeNav()
const { ensureSession, isAdmin } = useDocsAdmin()
const query = ref('')
const loading = ref(!home.value)

loadHome().finally(() => {
  loading.value = false
})
void ensureSession()
// a API guarda a home por 30 s no navegador; quem administra acabou de mudar algo e precisa ver a lista atual
watch(isAdmin, (admin) => {
  if (admin) void loadHome(true)
})
document.title = 'Base de conhecimento'

function submit() {
  const q = query.value.trim()
  router.push({ name: 'docs-knowledge-search', query: q ? { q } : {} })
}

function retry() {
  loading.value = true
  loadHome(true).finally(() => {
    loading.value = false
  })
}

// ---------- administrador: documentações e atalhos ----------
const collectionOpen = ref(false)
const editing = ref<KnowledgeBaseCollectionInput | null>(null)
const shortcutsOpen = ref(false)
const notice = ref('')

const hasShortcuts = computed(() => (home.value?.shortcuts.length ?? 0) > 0)

function newCollection() {
  editing.value = null
  collectionOpen.value = true
}

function editCollection(c: { slug: string; name: string; description: string; icon: string }) {
  editing.value = { slug: c.slug, name: c.name, description: c.description, icon: c.icon }
  collectionOpen.value = true
}

// ao criar, a documentação já nasce com uma primeira página vazia, aberta no editor
async function onCollectionSaved(saved: KnowledgeBaseCollectionInput, created: boolean) {
  if (!created) {
    notice.value = `Documentação “${saved.name}” atualizada.`
    await refreshHome()
    return
  }
  try {
    await createPage(saved.slug, { slug: 'visao-geral', title: 'Visão geral', group: 'Primeiros passos', markdown: '' })
    await refreshHome()
    await router.push({ name: 'docs-knowledge-edit', params: { collectionSlug: saved.slug, slug: 'visao-geral' } })
  } catch {
    await refreshHome()
    notice.value = `Documentação “${saved.name}” criada, mas a primeira página não. Use “Nova página” no cartão.`
  }
}

async function onCollectionDeleted(name: string) {
  notice.value = `Documentação “${name}” apagada.`
  await refreshHome()
}

async function onShortcutsSaved() {
  notice.value = 'Atalhos salvos.'
  await refreshHome()
}
</script>

<template>
  <div class="docs-kb-home">
    <div v-if="isAdmin" class="docs-kb-adminbar">
      <span><i class="pi pi-pencil" aria-hidden="true" /> Você é administrador: pode editar as páginas e criar documentos.</span>
      <button type="button" class="docs-kb-btn" @click="newCollection"><i class="pi pi-plus" aria-hidden="true" /> Novo documento</button>
    </div>
    <p v-if="notice" class="docs-kb-notice" role="status">{{ notice }}</p>

    <h1 class="docs-kb-home__title">Base de conhecimento</h1>
    <p class="docs-kb-lead">Guias para configurar e usar o BPM. Escolha uma documentação ou busque pelo que você precisa.</p>
    <form class="docs-kb-hero__search" role="search" @submit.prevent="submit">
      <i class="pi pi-search" aria-hidden="true" />
      <input v-model="query" type="search" placeholder="Buscar na documentação" aria-label="Buscar em toda a documentação" />
      <button type="submit">Buscar</button>
    </form>

    <p v-if="loading && !home" class="docs-kb-state">Carregando…</p>
    <div v-else-if="failed && !home" class="docs-kb-state" role="alert">
      <p>Não foi possível carregar a Base de conhecimento.</p>
      <button type="button" class="docs-kb-link-button" @click="retry">Tentar de novo</button>
    </div>
    <template v-else-if="home">
      <p v-if="home.collections.length === 0" class="docs-kb-state">Ainda não há documentação publicada.</p>

      <section v-else aria-labelledby="docs-kb-collections">
        <h2 id="docs-kb-collections" class="docs-kb-section-title">Escolha uma documentação</h2>
        <div class="docs-kb-home__grid">
          <article v-for="c in home.collections" :key="c.slug" class="docs-kb-card">
            <span class="docs-kb-card__icon"><i :class="['pi', c.icon || 'pi-book']" aria-hidden="true" /></span>
            <h3>{{ c.name }}</h3>
            <p>{{ c.description }}</p>
            <span class="docs-kb-card__count">{{ c.pageCount }} {{ c.pageCount === 1 ? 'página' : 'páginas' }}</span>
            <ul v-if="c.featured.length" class="docs-kb-card__featured">
              <li v-for="f in c.featured" :key="f.slug">
                <RouterLink :to="{ name: 'docs-knowledge-page', params: { collectionSlug: c.slug, slug: f.slug } }">
                  <span>{{ f.title }}</span>
                  <i class="pi pi-arrow-right" aria-hidden="true" />
                </RouterLink>
              </li>
            </ul>
            <div class="docs-kb-card__actions">
              <RouterLink v-if="c.pageCount > 0" class="docs-kb-cta" :to="{ name: 'docs-knowledge-collection', params: { collectionSlug: c.slug } }">
                Abrir {{ c.name.toLowerCase() }} <i class="pi pi-arrow-right" aria-hidden="true" />
              </RouterLink>
              <template v-if="isAdmin">
                <RouterLink class="docs-kb-btn" :to="{ name: 'docs-knowledge-new', params: { collectionSlug: c.slug } }"><i class="pi pi-plus" aria-hidden="true" /> Nova página</RouterLink>
                <button type="button" class="docs-kb-btn docs-kb-btn--ghost" :aria-label="`Editar ${c.name}`" @click="editCollection(c)"><i class="pi pi-pencil" aria-hidden="true" /> Editar</button>
              </template>
            </div>
          </article>
        </div>
      </section>

      <section v-if="hasShortcuts || isAdmin" aria-labelledby="docs-kb-shortcuts">
        <div class="docs-kb-section-head">
          <h2 id="docs-kb-shortcuts" class="docs-kb-section-title">Comece pelo que você faz</h2>
          <button v-if="isAdmin" type="button" class="docs-kb-btn" @click="shortcutsOpen = true"><i class="pi pi-pencil" aria-hidden="true" /> Editar atalhos</button>
        </div>
        <ul v-if="hasShortcuts" class="docs-kb-shortcuts">
          <li v-for="s in home.shortcuts" :key="s.id">
            <RouterLink :to="{ name: 'docs-knowledge-page', params: { collectionSlug: s.collection, slug: s.slug } }">
              <small>{{ s.label }}</small>
              <strong>{{ s.title }}</strong>
              <span class="docs-kb-shortcuts__go">Ler o guia <i class="pi pi-arrow-right" aria-hidden="true" /></span>
            </RouterLink>
          </li>
        </ul>
        <p v-else class="docs-kb-hint">Nenhum atalho ainda. Quem lê não vê esta seção até você criar o primeiro.</p>
      </section>
    </template>

    <KnowledgeCollectionDialog v-model:visible="collectionOpen" :collection="editing" @saved="onCollectionSaved" @deleted="onCollectionDeleted" />
    <KnowledgeShortcutsDialog v-model:visible="shortcutsOpen" :home="home" @saved="onShortcutsSaved" />

  </div>
</template>
