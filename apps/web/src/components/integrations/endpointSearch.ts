import type { EndpointRow } from './types'

/** minúsculas, sem acento e sem pontuação: "Get_Nome-Cliente" e "getnomecliente" ficam iguais */
const plain = (s: string) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase()
const compact = (s: string) => plain(s).replace(/[^a-z0-9]+/g, '')

/** O que o filtro do assistente pesquisa em cada endpoint (o operationId do Swagger vem do detalhe e, quando a lista o traz, também entra). */
export function endpointHaystack(e: EndpointRow): string {
  return [e.key, e.name, e.path, e.tag, e.operationId, e.connection?.name].filter(Boolean).join(' ')
}

/** Todas as palavras digitadas precisam aparecer (em qualquer ordem); caixa, acento e separadores (_ - / espaço) não contam. */
export function endpointMatches(e: EndpointRow, query: string): boolean {
  const words = plain(query).split(/\s+/).filter(Boolean)
  if (!words.length) return true
  const hay = endpointHaystack(e)
  const spaced = plain(hay)
  const solid = compact(hay)
  return words.every((w) => spaced.includes(w) || (compact(w) !== '' && solid.includes(compact(w))))
}
