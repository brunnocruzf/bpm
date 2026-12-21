import { BPMN_TYPE_LABELS } from './docPaletteData'
import type { Finding } from './types'

/** O servidor manda o tipo sem prefixo (`userTask`); o bpmn-js e o mapa de rótulos usam `bpmn:UserTask`. */
const withPrefix = (type: string) => (type.includes(':') ? type : `bpmn:${type.charAt(0).toUpperCase()}${type.slice(1)}`)

/** Rótulo do tipo do elemento do achado, em português: o do servidor ou, sem ele, o que a tela já conhece. Nunca o identificador cru. */
export function findingTypeLabel(f: Pick<Finding, 'elementType' | 'elementTypeLabel'>): string | null {
  if (f.elementTypeLabel) return f.elementTypeLabel
  return f.elementType ? (BPMN_TYPE_LABELS[withPrefix(f.elementType)] ?? null) : null
}

/**
 * Texto de um achado da validação, fora do contexto de um elemento selecionado:
 * `mensagem · “nome”`; sem nome, `mensagem · tipo` ("Elemento sem nome · Evento de fim"); sem elemento, só a mensagem.
 * A API manda a mensagem sem o nome, então cinco atividades sem descrição não viram cinco linhas iguais.
 */
export function findingText(f: Pick<Finding, 'message' | 'elementName' | 'elementType' | 'elementTypeLabel'>): string {
  const name = f.elementName?.trim()
  if (name) return `${f.message} · “${name}”`
  const label = findingTypeLabel(f)
  return label ? `${f.message} · ${label}` : f.message
}
