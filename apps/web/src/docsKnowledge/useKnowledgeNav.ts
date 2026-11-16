import { reactive, ref } from 'vue'
import { getCollection, getHome } from './api'
import type { KnowledgeBaseCollectionView, KnowledgeBaseHome } from './catalog'

// Navegação compartilhada (barra lateral, home, coleção): carrega uma vez e reaproveita entre páginas.
const home = ref<KnowledgeBaseHome | null>(null)
const trees = reactive<Record<string, KnowledgeBaseCollectionView>>({})
const failed = ref(false)
let homeRequest: Promise<void> | null = null
const treeRequests = new Map<string, Promise<void>>()

function loadHome(force = false): Promise<void> {
  if (force) homeRequest = null
  homeRequest ??= getHome(force)
    .then((data) => {
      home.value = data
      failed.value = false
    })
    .catch(() => {
      failed.value = true
      homeRequest = null
    })
  return homeRequest
}

function loadTree(slug: string): Promise<void> {
  if (trees[slug]) return Promise.resolve()
  let pending = treeRequests.get(slug)
  if (!pending) {
    pending = getCollection(slug)
      .then((data) => {
        trees[slug] = data
      })
      .catch(() => undefined)
      .finally(() => treeRequests.delete(slug))
    treeRequests.set(slug, pending)
  }
  return pending
}

/** Depois de criar, mover, publicar ou apagar página: recarrega a home e o menu da coleção. */
export async function refreshCollection(slug: string): Promise<void> {
  delete trees[slug]
  treeRequests.delete(slug)
  await Promise.all([loadHome(true), loadTree(slug)])
}

/** Depois de criar, editar ou apagar documentação e atalhos: recarrega a home e esquece os menus guardados. */
export async function refreshHome(): Promise<void> {
  Object.keys(trees).forEach((k) => delete trees[k])
  treeRequests.clear()
  await loadHome(true)
}

/** Descarta o cache (usado nos testes). */
export function resetKnowledgeNav() {
  home.value = null
  failed.value = false
  homeRequest = null
  treeRequests.clear()
  Object.keys(trees).forEach((k) => delete trees[k])
}

export function useKnowledgeNav() {
  return { home, trees, failed, loadHome, loadTree }
}
