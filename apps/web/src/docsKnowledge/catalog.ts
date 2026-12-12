import type { RouteRecordRaw } from 'vue-router'

export type KnowledgeBaseCollection = {
  slug: string
  name: string
  description: string
  icon: string
  position: number
}

export type KnowledgeBaseGroup = {
  name: string
  pages: {
    slug: string
    title: string
    position: number
    updatedAt?: string
  }[]
}

export type KnowledgeBaseCollectionView = {
  collection: KnowledgeBaseCollection
  groups: KnowledgeBaseGroup[]
}

export type KnowledgeBasePage = {
  collection: { slug: string; name: string }
  slug: string
  title: string
  group: string
  markdown: string
  version: number
  updatedAt: string
  updatedBy: { name: string } | null
  previous: { slug: string; title: string } | null
  next: { slug: string; title: string } | null
}

export type KnowledgeBaseDraft = {
  draft: {
    baseVersion: number
    title: string
    markdown: string
    updatedAt: string
  } | null
  currentVersion: number
}

export type KnowledgeBaseVersion = {
  version: number
  title: string
  note: string | null
  imported: boolean
  author: { name: string } | null
  createdAt: string
  markdown?: string
}

export type KnowledgeBaseSearchResult = {
  data: {
    collection: string
    collectionName: string
    slug: string
    title: string
    group: string
    snippet: string
  }[]
}

/** Atalho da home ("Comece pelo que você faz"). */
export type KnowledgeBaseHomeShortcut = { id: string; label: string; collection: string; slug: string; title: string }

export type KnowledgeBaseHome = {
  collections: (KnowledgeBaseCollection & {
    pageCount: number
    featured: { slug: string; title: string }[]
  })[]
  shortcuts: KnowledgeBaseHomeShortcut[]
}

export const docsKnowledgeRoute: RouteRecordRaw = {
  path: '/docs',
  component: () => import('@/views/docsKnowledge/DocsKnowledgeLayout.vue'),
  meta: { public: true },
  children: [
    { path: '', name: 'docs-knowledge-home', component: () => import('@/views/docsKnowledge/DocsKnowledgeHome.vue') },
    { path: 'search', name: 'docs-knowledge-search', component: () => import('@/views/docsKnowledge/DocsKnowledgeSearch.vue') },
    // "pages" é endereço reservado na API: /docs/<coleção>/pages/nova nunca colide com uma página
    { path: ':collectionSlug/pages/nova', name: 'docs-knowledge-new', component: () => import('@/views/docsKnowledge/DocsKnowledgeEdit.vue'), meta: { editor: true } },
    { path: ':collectionSlug', name: 'docs-knowledge-collection', component: () => import('@/views/docsKnowledge/DocsKnowledgeCollection.vue') },
    { path: ':collectionSlug/:slug/editar', name: 'docs-knowledge-edit', component: () => import('@/views/docsKnowledge/DocsKnowledgeEdit.vue'), meta: { editor: true } },
    { path: ':collectionSlug/:slug', name: 'docs-knowledge-page', component: () => import('@/views/docsKnowledge/DocsKnowledgePage.vue') },
  ],
}
/** Versão atual devolvida junto do 409 de publicação (outra pessoa publicou depois da versão de base). */
export type KnowledgeBaseCurrent = {
  version: number
  title: string
  markdown: string
  updatedAt: string
  updatedBy: { name: string } | null
}

/** Dados da página como a API de escrita devolve (inclui a posição no grupo e os avisos da operação). */
export type KnowledgeBaseSavedPage = KnowledgeBasePage & { position: number; warnings?: string[] }

export type KnowledgeBasePublishInput = {
  baseVersion: number
  title: string
  markdown: string
  note?: string
  group?: string
  position?: number
  slug?: string
}
