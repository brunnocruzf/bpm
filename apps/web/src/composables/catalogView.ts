/**
 * Preferência de visualização do Catálogo (lista × cartões), guardada em cookie por decisão do produto.
 * Fica isolada aqui, sem depender do Vue, para a troca de mecanismo ser simples e para testar sozinha.
 * O cookie vale por navegador, não por pessoa; quem grava é o JS, então não pode ser HttpOnly.
 */
export type CatalogViewMode = 'lista' | 'cartoes'

export const CATALOG_VIEW_COOKIE = 'catalogo_visualizacao'
const ONE_YEAR = 31536000

/** Lê o cookie (síncrono, antes do primeiro desenho). Ausente, vazio ou inválido: lista. */
export function readCatalogView(cookies: string = typeof document === 'undefined' ? '' : document.cookie): CatalogViewMode {
  const raw = cookies.split(';').map((part) => part.trim()).find((part) => part.startsWith(`${CATALOG_VIEW_COOKIE}=`))?.slice(CATALOG_VIEW_COOKIE.length + 1)
  return raw === 'cartoes' ? 'cartoes' : 'lista'
}

/** Grava por um ano, para o site todo; `Secure` quando a página é HTTPS. */
export function writeCatalogView(mode: CatalogViewMode): void {
  if (typeof document === 'undefined') return
  const secure = typeof location !== 'undefined' && location.protocol === 'https:' ? '; Secure' : ''
  document.cookie = `${CATALOG_VIEW_COOKIE}=${mode}; Path=/; Max-Age=${ONE_YEAR}; SameSite=Lax${secure}`
}
