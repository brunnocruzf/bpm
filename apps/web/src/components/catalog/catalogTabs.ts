import type { CatalogItem } from '@/api/types'

/** Abas do Catálogo: o que já aceita solicitações × o que ainda está em construção × a documentação de processo (N37, sem solicitações). */
export type CatalogTab = 'publicados' | 'construcao' | 'doc'

/** `?tab=construcao` abre Em construção, `?tab=doc` abre Documentos; ausente ou qualquer outro valor é Publicados. */
export function parseTab(value: unknown): CatalogTab {
  return value === 'construcao' || value === 'doc' ? value : 'publicados'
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
  if (tab === 'doc') return false // documentação não é fluxo executável: a lista dela vem de /doc-flows
  return tab === 'publicados' ? isPublished(f) : isBuilding(f)
}

export function countByTab(items: Pick<CatalogItem, 'publishedVersion' | 'hasDraft' | 'tourExample'>[], doc = 0): Record<CatalogTab, number> {
  return { publicados: items.filter(isPublished).length, construcao: items.filter(isBuilding).length, doc }
}

/** Setas, Home e End entre as abas (padrão WAI-ARIA tabs); devolve a aba para onde o foco vai, ou null se a tecla não é de navegação. */
export const TAB_ORDER: CatalogTab[] = ['publicados', 'construcao', 'doc']
/** quem não edita fluxos vê Publicados | Documentos (sem Em construção) */
export const tabsFor = (canEdit: boolean): CatalogTab[] => (canEdit ? TAB_ORDER : TAB_ORDER.filter((t) => t !== 'construcao'))
export function tabForKey(key: string, current: CatalogTab, order: CatalogTab[] = TAB_ORDER): CatalogTab | null {
  const at = order.indexOf(current)
  if (key === 'ArrowRight') return order[(at + 1) % order.length]
  if (key === 'ArrowLeft') return order[(at - 1 + order.length) % order.length]
  if (key === 'Home') return order[0]
  if (key === 'End') return order[order.length - 1]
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
