import { api } from '@/api/http'
import type {
  KnowledgeBaseHome,
  KnowledgeBaseCollectionView,
  KnowledgeBasePage,
  KnowledgeBaseDraft,
  KnowledgeBaseSearchResult,
  KnowledgeBaseVersion,
  KnowledgeBaseSavedPage,
  KnowledgeBasePublishInput,
  KnowledgeBaseHomeShortcut,
} from './catalog'

const BASE = '/docs'

/** `fresh` contorna o cache de 30 s da home no navegador (depois de o administrador mudar documentações ou atalhos). */
export async function getHome(fresh = false): Promise<KnowledgeBaseHome> {
  return api<KnowledgeBaseHome>(`${BASE}`, fresh ? { query: { fresh: Date.now() } } : {})
}

export async function getCollection(collectionSlug: string): Promise<KnowledgeBaseCollectionView> {
  return api<KnowledgeBaseCollectionView>(`${BASE}/${encodeURIComponent(collectionSlug)}`)
}

export async function getPage(collectionSlug: string, slug: string): Promise<KnowledgeBasePage> {
  return api<KnowledgeBasePage>(`${BASE}/${encodeURIComponent(collectionSlug)}/${encodeURIComponent(slug)}`)
}

export async function search(query: string, collectionSlug?: string): Promise<KnowledgeBaseSearchResult> {
  const params = new URLSearchParams()
  params.set('q', query)
  if (collectionSlug) params.set('collection', collectionSlug)
  return api<KnowledgeBaseSearchResult>(`${BASE}/search?${params.toString()}`)
}

export async function getDraft(collectionSlug: string, slug: string): Promise<KnowledgeBaseDraft> {
  return api<KnowledgeBaseDraft>(`${BASE}/${encodeURIComponent(collectionSlug)}/${encodeURIComponent(slug)}/draft`)
}

export async function saveDraft(collectionSlug: string, slug: string, baseVersion: number, title: string, markdown: string): Promise<{ updatedAt: string }> {
  return api<{ updatedAt: string }>(`${BASE}/${encodeURIComponent(collectionSlug)}/${encodeURIComponent(slug)}/draft`, {
    method: 'PUT',
    body: { baseVersion, title, markdown },
  })
}

export async function discardDraft(collectionSlug: string, slug: string): Promise<void> {
  return api<void>(`${BASE}/${encodeURIComponent(collectionSlug)}/${encodeURIComponent(slug)}/draft`, {
    method: 'DELETE',
  })
}

// ---------- escrita (só Bpm.Admin; a API confere o papel em toda rota) ----------

export async function publishPage(collectionSlug: string, slug: string, input: KnowledgeBasePublishInput): Promise<KnowledgeBaseSavedPage> {
  return api<KnowledgeBaseSavedPage>(`${BASE}/${encodeURIComponent(collectionSlug)}/${encodeURIComponent(slug)}/publish`, { method: 'POST', body: input })
}

export async function createPage(
  collectionSlug: string,
  input: { slug: string; title: string; group: string; markdown: string; position?: number },
): Promise<KnowledgeBaseSavedPage> {
  return api<KnowledgeBaseSavedPage>(`${BASE}/${encodeURIComponent(collectionSlug)}/pages`, { method: 'POST', body: input })
}

export async function deletePage(collectionSlug: string, slug: string): Promise<{ warnings: string[] }> {
  return api<{ warnings: string[] }>(`${BASE}/${encodeURIComponent(collectionSlug)}/${encodeURIComponent(slug)}`, { method: 'DELETE' })
}

export async function listVersions(collectionSlug: string, slug: string): Promise<{ currentVersion: number; data: KnowledgeBaseVersion[] }> {
  return api<{ currentVersion: number; data: KnowledgeBaseVersion[] }>(`${BASE}/${encodeURIComponent(collectionSlug)}/${encodeURIComponent(slug)}/versions`)
}

export async function getVersion(collectionSlug: string, slug: string, version: number): Promise<KnowledgeBaseVersion> {
  return api<KnowledgeBaseVersion>(`${BASE}/${encodeURIComponent(collectionSlug)}/${encodeURIComponent(slug)}/versions/${version}`)
}

export async function restoreVersion(collectionSlug: string, slug: string, version: number, baseVersion: number): Promise<KnowledgeBaseSavedPage> {
  return api<KnowledgeBaseSavedPage>(`${BASE}/${encodeURIComponent(collectionSlug)}/${encodeURIComponent(slug)}/versions/${version}/restore`, {
    method: 'POST',
    body: { baseVersion },
  })
}

/** Sobe uma imagem (PNG ou JPEG, até 2 MB); devolve o endereço público para usar no texto. */
export async function uploadAsset(file: File): Promise<{ id: string; url: string; width: number; height: number; size: number }> {
  const body = new FormData()
  body.append('file', file)
  return api<{ id: string; url: string; width: number; height: number; size: number }>(`${BASE}/assets`, { method: 'POST', body })
}

// ---------- documentações (coleções) e atalhos da home ----------

export type KnowledgeBaseCollectionInput = { slug: string; name: string; description: string; icon: string }

export async function createCollection(input: KnowledgeBaseCollectionInput): Promise<KnowledgeBaseCollectionInput & { position: number }> {
  return api<KnowledgeBaseCollectionInput & { position: number }>(`${BASE}/collections`, { method: 'POST', body: input })
}

export async function updateCollection(slug: string, input: KnowledgeBaseCollectionInput): Promise<KnowledgeBaseCollectionInput & { warnings?: string[] }> {
  return api<KnowledgeBaseCollectionInput & { warnings?: string[] }>(`${BASE}/collections/${encodeURIComponent(slug)}`, { method: 'PATCH', body: input })
}

export async function deleteCollection(slug: string): Promise<void> {
  return api<void>(`${BASE}/collections/${encodeURIComponent(slug)}`, { method: 'DELETE' })
}

export type KnowledgeBaseShortcutInput = { label: string; collection: string; slug: string }

/** Grava a lista inteira de atalhos da home (a API aceita até 12). */
export async function saveShortcuts(items: KnowledgeBaseShortcutInput[]): Promise<{ items: KnowledgeBaseHomeShortcut[] }> {
  return api<{ items: KnowledgeBaseHomeShortcut[] }>(`${BASE}/shortcuts`, { method: 'PUT', body: { items } })
}
