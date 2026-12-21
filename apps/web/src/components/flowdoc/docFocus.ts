/**
 * Foco por campo no painel "Documentação do fluxo" (N37, Front-end 4).
 *
 * Dois caminhos pedem o foco num campo do painel Fluxo: a faixa de resumo ("Editar", "Falta preencher", lápis) e o
 * "Corrigir" da aba Validação. O painel pode montar DEPOIS do pedido (aba Validação ou Elementos, dock recolhido,
 * elemento selecionado) e, na troca de Visualizar para Editar, os campos só passam a existir um instante depois. Por
 * isso o pedido é atendido por tentativas curtas, uma única vez, e desiste sem erro quando o campo não aparece.
 */

/** Informações que a faixa sabe pedir. O "Corrigir" da validação pode pedir qualquer `doc-fld-<campo>` do painel. */
export type DocFocusField = 'objective' | 'scope' | 'owner' | 'code'

/** Pedido de foco que o diagrama entrega ao painel. `n` muda a cada pedido, para o painel perceber o novo. */
export interface DocFocusRequest { field: string; n: number }

/** Quanto esperar o campo existir antes de desistir, e de quanto em quanto tentar de novo. */
export const FOCUS_WAIT_MS = 500
const FOCUS_RETRY_MS = 40

/**
 * Ids do alvo, em ordem de preferência. Sem dono o campo é a busca do seletor (`doc-fld-owner`); com dono o alvo é o
 * botão "Trocar" dele, que o seletor identifica por `<inputId>-change`. Quem não pode definir o dono não tem nenhum dos
 * dois: o foco vai ao bloco de leitura do Dono (`doc-fld-owner-ro`), para não ficar no corpo da página.
 */
export function focusTargetIds(field: string): string[] {
  const id = `doc-fld-${field}`
  return field === 'owner' ? [id, `${id}-change`, `${id}-ro`] : [id]
}

const prefersReducedMotion = () =>
  typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches

export interface DocFocusAttempt { cancel: () => void }

/**
 * Leva o foco ao campo, esperando-o existir por até `waitMs`. Abre a seção (`<details>`) que o contém, rola até ele
 * (suave, a não ser que a pessoa peça menos movimento) e foca. `onDone(true)` quando focou, `onDone(false)` quando
 * desistiu; nunca depois de `cancel()`. O pedido vale uma vez: quem chama zera o pedido em `onDone`.
 */
export function focusDocField(
  field: string,
  opts: { waitMs?: number; retryMs?: number; onDone?: (focused: boolean) => void } = {},
): DocFocusAttempt {
  const { waitMs = FOCUS_WAIT_MS, retryMs = FOCUS_RETRY_MS, onDone } = opts
  const deadline = Date.now() + waitMs
  let timer: number | undefined
  let over = false

  const finish = (focused: boolean) => {
    if (over) return
    over = true
    window.clearTimeout(timer)
    onDone?.(focused)
  }

  const attempt = () => {
    if (over) return
    const target = focusTargetIds(field)
      .map((id) => document.getElementById(id))
      .find((el): el is HTMLElement => el !== null)
    if (target) {
      // seção recolhida esconde o campo, e foco em campo escondido não funciona: abre a do alvo e as que a contêm
      for (let d = target.closest('details'); d; d = d.parentElement?.closest('details') ?? null) d.open = true
      // o foco não rola por conta própria: a rolagem é a de baixo, suave ou não conforme a preferência da pessoa
      target.focus({ preventScroll: true })
      if (document.activeElement === target) {
        target.scrollIntoView?.({ block: 'center', behavior: prefersReducedMotion() ? 'auto' : 'smooth' })
        finish(true)
        return
      }
    }
    if (Date.now() >= deadline) {
      finish(false)
      return
    }
    timer = window.setTimeout(attempt, retryMs)
  }

  attempt()
  return { cancel: () => { over = true; window.clearTimeout(timer) } }
}
