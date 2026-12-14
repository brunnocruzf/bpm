/** M18: política de repetição de um endpoint (ver RetryPolicyFields.vue). */
export interface RetryPolicy {
  /** tentativas extras depois da primeira */
  attempts: number
  waitSeconds: number
  /** códigos HTTP em que repete */
  statuses: number[]
  /** tempo esgotado ou queda de conexão */
  onNoResponse: boolean
}

/** Os códigos que o servidor aceita repetir (RetryPolicy::STATUSES). */
export const RETRY_CODES = [408, 429, 425, 500, 502, 503, 504]
/** Padrão do servidor para endpoint sem nada salvo (sem o 425). */
export const DEFAULT_RETRY_CODES = [408, 429, 500, 502, 503, 504]
/** O servidor aceita de 0 a 30 s de espera entre as tentativas (a repetição roda em segundo plano). */
export const RETRY_WAITS = [{ seconds: 2, label: '2 segundos' }, { seconds: 5, label: '5 segundos' }, { seconds: 10, label: '10 segundos' }, { seconds: 30, label: '30 segundos' }]

export const defaultRetryPolicy = (): RetryPolicy => ({ attempts: 2, waitSeconds: 2, statuses: [...DEFAULT_RETRY_CODES], onNoResponse: true })

/** always = leitura que repete; with_key = escrita com cabeçalho de idempotência; never = não repete (já calculado pelo servidor). */
export type RetryMode = 'always' | 'with_key' | 'never'

/** Texto da coluna "Repetição" da lista de endpoints; `never` cobre escrita sem cabeçalho e qualquer endpoint com 0 tentativas. */
export function retrySummary(kind: 'read' | 'write', mode: RetryMode | undefined): string {
  if (mode === 'always') return 'leitura: repete sempre'
  if (mode === 'with_key') return 'escrita: repete (com chave)'
  return kind === 'write' ? 'escrita: não repete' : 'leitura: não repete'
}
