import type { CatalogItem } from '@/api/types'

/** Abas do Catálogo: o que já aceita solicitações × o que ainda está em construção. */
export type CatalogTab = 'publicados' | 'construcao'

/** `?tab=construcao` abre Em construção; ausente ou qualquer outro valor é Publicados. */
export function parseTab(value: unknown): CatalogTab {
  return value === 'construcao' ? 'construcao' : 'publicados'
}

/** Publicados: tem versão publicada. O exemplo do tour é sempre um publicado. */
export function isPublished(f: Pick<CatalogItem, 'publishedVersion' | 'tourExample'>): boolean {
  return !!f.publishedVersion || !!f.tourExample
}

/**
 * Em construção: nunca foi publicado OU é um publicado com nova versão em edição (aparece nas duas abas, de propósito).
 * O exemplo do tour nunca entra aqui.
 */
export function isBuilding(f: Pick<CatalogItem, 'publishedVersion' | 'hasDraft' | 'tourExample'>): boolean {
  if (f.tourExample) return false
  return !f.publishedVersion || !!f.hasDraft
}

export function inTab(f: Pick<CatalogItem, 'publishedVersion' | 'hasDraft' | 'tourExample'>, tab: CatalogTab): boolean {
  return tab === 'publicados' ? isPublished(f) : isBuilding(f)
}

export function countByTab(items: Pick<CatalogItem, 'publishedVersion' | 'hasDraft' | 'tourExample'>[]): Record<CatalogTab, number> {
  return { publicados: items.filter(isPublished).length, construcao: items.filter(isBuilding).length }
}

/** Setas, Home e End entre as abas (padrão WAI-ARIA tabs); devolve a aba para onde o foco vai, ou null se a tecla não é de navegação. */
export const TAB_ORDER: CatalogTab[] = ['publicados', 'construcao']
export function tabForKey(key: string, current: CatalogTab): CatalogTab | null {
  const at = TAB_ORDER.indexOf(current)
  if (key === 'ArrowRight') return TAB_ORDER[(at + 1) % TAB_ORDER.length]
  if (key === 'ArrowLeft') return TAB_ORDER[(at - 1 + TAB_ORDER.length) % TAB_ORDER.length]
  if (key === 'Home') return TAB_ORDER[0]
  if (key === 'End') return TAB_ORDER[TAB_ORDER.length - 1]
  return null
}

/** sem descrição, a linha de baixo do nome mostra as solicitações do fluxo */
export function instancesText(f: Pick<CatalogItem, 'instances' | 'openInstances'>): string {
  if (!f.instances) return 'Nenhuma instância'
  const n = `${f.instances} ${f.instances === 1 ? 'instância' : 'instâncias'}`
  return f.openInstances ? `${n} (${f.openInstances} ${f.openInstances === 1 ? 'aberta' : 'abertas'})` : n
}

/** linha de baixo do nome em Em construção: a descrição, ou o que o rascunho é */
export function buildingText(f: Pick<CatalogItem, 'description' | 'publishedVersion' | 'instances' | 'openInstances'>): string {
  return f.description || (f.publishedVersion ? 'Nova versão do fluxo publicado' : instancesText(f))
}
