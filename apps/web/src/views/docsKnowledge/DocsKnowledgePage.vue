<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { getPage } from '@/docsKnowledge/api'
import { useDocsAdmin } from '@/docsKnowledge/useDocsAdmin'
import KnowledgeHistoryDialog from '@/components/docsKnowledge/KnowledgeHistoryDialog.vue'
import { renderMarkdown, type RenderedDoc } from '@/docs/markdown'
import type { KnowledgeBasePage } from '@/docsKnowledge/catalog'

const route = useRoute()
const router = useRouter()
const { ensureSession, isAdmin } = useDocsAdmin()
const historyOpen = ref(false)
const notice = ref('')
const page = ref<KnowledgeBasePage | null>(null)
const rendered = ref<RenderedDoc | null>(null)
const loading = ref(true)
const failed = ref(false)
const activeHeading = ref('')
let request = 0
let observer: IntersectionObserver | null = null

async function loadPage() {
  const current = ++request
  notice.value = route.query.aviso === 'sem-permissao' ? 'Só quem administra a documentação pode editar.' : ''
  page.value = null
  rendered.value = null
  failed.value = false
  loading.value = true
  activeHeading.value = ''
  try {
    const data = await getPage(route.params.collectionSlug as string, route.params.slug as string)
    if (current !== request) return
    page.value = data
    // links entre páginas (/docs/<coleção>/<página>) viram rotas do SPA; imagens vêm de /api/v1/docs/assets/<id>
    rendered.value = renderMarkdown(
      data.markdown,
      (href: string) => (/^\/docs\/[a-z0-9-]+\/[a-z0-9-]+$/.test(href) ? href : null),
      (src: string) => (/^\/api\/v1\/docs\/assets\/[0-9a-f-]{36}$/.test(src) ? src : null),
    )
    document.title = `${data.title} · Base de conhecimento`
    window.scrollTo({ top: 0 })
    await nextTick()
    observeHeadings()
    if (route.hash) scrollToHeading(route.hash.slice(1), false)
  } catch {
    if (current === request) failed.value = true
  } finally {
    if (current === request) loading.value = false
  }
}

// destaca no sumário a seção que está sendo lida
function observeHeadings() {
  observer?.disconnect()
  if (!rendered.value?.headings.length) return
  observer = new IntersectionObserver(
    (entries) => {
      const visible = entries.filter((e) => e.isIntersecting).sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top)
      if (visible.length) activeHeading.value = visible[0].target.id
    },
    { rootMargin: '-72px 0px -65% 0px' },
  )
  rendered.value.headings.forEach((h) => {
    const el = document.getElementById(h.id)
    if (el) observer?.observe(el)
  })
}

function scrollToHeading(id: string, smooth = true) {
  document.getElementById(id)?.scrollIntoView({ behavior: smooth ? 'smooth' : 'auto', block: 'start' })
}

function onArticleClick(event: MouseEvent) {
  const link = (event.target as HTMLElement).closest('a')
  const href = link?.getAttribute('href') ?? ''
  if (href.startsWith('#')) {
    event.preventDefault()
    scrollToHeading(href.slice(1))
  } else if (href.startsWith('/docs/')) {
    event.preventDefault()
    router.push(href)
  }
}

function formatDate(iso: string): string {
  return new Date(iso).toLocaleDateString('pt-BR')
}

watch(() => [route.params.collectionSlug, route.params.slug], loadPage, { immediate: true })
void ensureSession()

// restaurar uma versão cria outra: recarrega a página já com o texto novo
function onRestored() {
  void loadPage()
}
onBeforeUnmount(() => observer?.disconnect())
</script>

<template>
  <div class="docs-kb-page">
    <nav class="docs-breadcrumb" aria-label="Você está em">
      <ol>
        <li><RouterLink :to="{ name: 'docs-knowledge-home' }">Base de conhecimento</RouterLink></li>
        <li>
          <RouterLink :to="{ name: 'docs-knowledge-collection', params: { collectionSlug: route.params.collectionSlug } }">
            {{ page?.collection.name ?? route.params.collectionSlug }}
          </RouterLink>
        </li>
        <li aria-current="page">{{ page?.title ?? '…' }}</li>
      </ol>
    </nav>

    <p v-if="loading" class="docs-kb-state">Carregando…</p>
    <div v-else-if="failed || !page || !rendered" class="docs-kb-state" role="alert">
      <h1 class="docs-title">Página não encontrada</h1>
      <p>Esta página não existe ou foi removida. <RouterLink :to="{ name: 'docs-knowledge-home' }">Voltar ao início</RouterLink>.</p>
    </div>
    <div v-else class="docs-content docs-kb-content">
      <div class="docs-content__main">
        <p class="docs-kb-eyebrow">{{ page.group }}</p>
        <h1 class="docs-title">{{ page.title }}</h1>
        <p class="docs-kb-meta">
          <i class="pi pi-clock" aria-hidden="true" />
          <template v-if="isAdmin">Última edição<template v-if="page.updatedBy"> por {{ page.updatedBy.name }}</template> em {{ formatDate(page.updatedAt) }} · versão {{ page.version }}</template>
          <template v-else>Atualizado em {{ formatDate(page.updatedAt) }}<template v-if="page.updatedBy"> por {{ page.updatedBy.name }}</template></template>
        </p>
        <p v-if="notice" class="docs-kb-notice" role="status">{{ notice }}</p>
        <div v-if="isAdmin" class="docs-kb-admin-actions">
          <RouterLink class="docs-kb-btn docs-kb-btn--primary" :to="{ name: 'docs-knowledge-edit', params: { collectionSlug: page.collection.slug, slug: page.slug } }">
            <i class="pi pi-pencil" aria-hidden="true" /> Editar página
          </RouterLink>
          <button type="button" class="docs-kb-btn" @click="historyOpen = true">
            <i class="pi pi-history" aria-hidden="true" /> Histórico
          </button>
        </div>

        <!-- onde o sumário lateral não cabe (celular e telas médias), ele vira um bloco recolhido acima do texto -->
        <details v-if="rendered.headings.length > 0" class="docs-kb-toc-inline">
          <summary>Nesta página</summary>
          <ul>
            <li v-for="h in rendered.headings" :key="h.id" :class="h.level === 3 ? 'docs-toc__item--sub' : undefined">
              <a :href="`#${h.id}`" @click.prevent="scrollToHeading(h.id)">{{ h.text }}</a>
            </li>
          </ul>
        </details>

        <!-- HTML gerado por renderMarkdown (html: false): sem HTML bruto dos arquivos -->
        <article class="docs-article" @click="onArticleClick" v-html="rendered.html" />

        <nav v-if="page.previous || page.next" class="docs-kb-pager" aria-label="Páginas vizinhas">
          <RouterLink
            v-if="page.previous"
            class="docs-kb-pager__item"
            :to="{ name: 'docs-knowledge-page', params: { collectionSlug: page.collection.slug, slug: page.previous.slug } }"
          >
            <small><i class="pi pi-arrow-left" aria-hidden="true" /> Anterior</small>
            <span>{{ page.previous.title }}</span>
          </RouterLink>
          <span v-else />
          <RouterLink
            v-if="page.next"
            class="docs-kb-pager__item docs-kb-pager__item--next"
            :to="{ name: 'docs-knowledge-page', params: { collectionSlug: page.collection.slug, slug: page.next.slug } }"
          >
            <small>Próxima <i class="pi pi-arrow-right" aria-hidden="true" /></small>
            <span>{{ page.next.title }}</span>
          </RouterLink>
        </nav>
      </div>

      <aside v-if="rendered.headings.length > 0" class="docs-toc" aria-label="Nesta página">
        <p class="docs-toc__title">Nesta página</p>
        <ul>
          <li v-for="h in rendered.headings" :key="h.id" :class="h.level === 3 ? 'docs-toc__item--sub' : undefined">
            <a :href="`#${h.id}`" :class="{ 'is-active': activeHeading === h.id }" @click.prevent="scrollToHeading(h.id)">{{ h.text }}</a>
          </li>
        </ul>
      </aside>
    </div>
    <KnowledgeHistoryDialog
      v-if="page"
      v-model:visible="historyOpen"
      :collection-slug="page.collection.slug"
      :slug="page.slug"
      :title="page.title"
      @restored="onRestored"
    />
  </div>
</template>
