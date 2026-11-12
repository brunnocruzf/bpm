import { onBeforeUnmount, ref } from 'vue'
import { api, ApiError, errorMessage } from '@/api/http'
import type { DraftTest, ValidationProblem } from '@/api/types'
import type { PrepareStatus } from '@/components/editor/PrepareTestDialog.vue'

/**
 * "Testar rascunho": espera tudo estar salvo, pede ao servidor para preparar o teste (cópia + implantação) e acompanha a
 * preparação com polling e espera crescente, sem travar a tela. O contrato é o PROPOSTO no ticket do Dev Back-end.
 * `saveAll` salva o que estiver pendente (formulários, autosave) e devolve false se não deu.
 */
export function useDraftTest(base: () => string, saveAll: () => Promise<boolean>) {
  /** botão: aguardando salvar → preparando → livre */
  const phase = ref<'idle' | 'saving' | 'preparing'>('idle')
  const dialog = ref(false)
  const status = ref<PrepareStatus>('preparing')
  const done = ref(0)
  const deployedAt = ref<string | null>(null)
  const error = ref<string | null>(null)
  /** código do erro (test_limit leva a "Ver meus testes") */
  const errorCode = ref<string | null>(null)
  /** erros de validação devolvidos pelo servidor (422) */
  const problems = ref<ValidationProblem[] | null>(null)
  let cancelled = false
  let timer: number | undefined

  let wake: (() => void) | null = null
  const sleep = (ms: number) => new Promise<void>((resolve) => { wake = resolve; timer = window.setTimeout(resolve, ms) })

  /** Devolve o teste pronto, ou null se foi cancelado, falhou ou o rascunho tem erros. */
  async function start(): Promise<DraftTest | null> {
    if (phase.value !== 'idle') return null
    cancelled = false
    error.value = null
    errorCode.value = null
    problems.value = null
    phase.value = 'saving'
    if (!(await saveAll())) { phase.value = 'idle'; return null }
    phase.value = 'preparing'
    dialog.value = true
    status.value = 'preparing'
    done.value = 1
    try {
      let test = await api<DraftTest>(`${base()}/tests`, { method: 'POST' })
      if (cancelled) return finish(null)
      done.value = 2
      deployedAt.value = null
      if (test.reusedDeployment) status.value = 'reused'
      // a implantação confirma depois: espera crescente (1 s até 5 s), no máximo ~2 min
      let wait = 1000
      for (let i = 0; test.status === 'preparing' && i < 40; i++) {
        await sleep(wait)
        if (cancelled) return finish(null)
        wait = Math.min(5000, Math.round(wait * 1.5))
        test = await api<DraftTest>(`/draft-tests/${test.id}`)
      }
      if (test.status === 'preparing') throw new ApiError({ title: 'Demorou', status: 503, code: 'engine_unavailable', detail: 'A preparação está demorando mais que o normal. O rascunho continua salvo; tente de novo em instantes.' })
      if (test.status === 'failed') throw new ApiError({ title: 'Falhou', status: 503, code: test.error?.code ?? 'engine_unavailable', detail: test.error?.message ?? 'O motor não respondeu; o rascunho continua salvo.' })
      done.value = 3
      return finish(test)
    } catch (e) {
      if (e instanceof ApiError && e.status === 422 && e.problem.problems?.length) {
        // rascunho com erros: o front mostra o painel de problemas em vez do diálogo
        problems.value = e.problem.problems
        dialog.value = false
        phase.value = 'idle'
        return null
      }
      status.value = 'failed'
      error.value = errorMessage(e)
      errorCode.value = e instanceof ApiError ? e.code ?? null : null
      phase.value = 'idle'
      return null
    }
  }

  function finish(test: DraftTest | null) {
    phase.value = 'idle'
    dialog.value = false
    return test
  }

  function cancel() {
    cancelled = true
    window.clearTimeout(timer)
    wake?.() // a espera termina na hora e start() devolve null
    dialog.value = false
    phase.value = 'idle'
  }

  onBeforeUnmount(() => { cancelled = true; window.clearTimeout(timer) })

  return { phase, dialog, status, done, deployedAt, error, errorCode, problems, start, cancel }
}
