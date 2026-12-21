import { computed, onBeforeUnmount, ref, type Ref } from 'vue'
import { api, ApiError, apiKeepalive, newId, setEditSession } from '@/api/http'
import type { EditState } from '@/api/types'

/** Sem ação por este tempo aparece o aviso; no limite a edição é liberada (o servidor usa o mesmo prazo). */
export const IDLE_WARN_MS = 13 * 60_000
export const IDLE_LIMIT_MS = 15 * 60_000
const RENEW_EVERY_MS = 60_000
const POLL_MS = 20_000
const TICK_MS = 5_000
const SESSION_KEY = 'bpm-edit-session'

/**
 * UUID da aba, só em memória. O id passa ao sessionStorage apenas no `pagehide` (recarregar ou fechar) e a página
 * seguinte o consome e apaga: o F5 retoma a mesma edição, enquanto "Duplicar aba" (que copia o sessionStorage de uma
 * aba viva, sem `pagehide`) não encontra id nenhum e ganha um novo.
 */
let tabId: string | null = null
export function tabSessionId(): string {
  if (tabId) return tabId
  try {
    tabId = sessionStorage.getItem(SESSION_KEY)
    sessionStorage.removeItem(SESSION_KEY)
  } catch { /* sem storage: id novo */ }
  tabId ||= newId()
  return tabId
}
/** Guarda o id para a página recarregada (chamado no `pagehide`). */
export function handOverTabId() {
  try { if (tabId) sessionStorage.setItem(SESSION_KEY, tabId) } catch { /* sem storage */ }
}
/** A página voltou do cache do navegador: o id continua em memória, e o guardado não pode vazar para uma cópia. */
export function reclaimTabId() {
  try { sessionStorage.removeItem(SESSION_KEY) } catch { /* sem storage */ }
}
/** Registra uma edição tomada fora do `useEditLock` (ex.: o diálogo de fluxo novo): o fechamento da página passa a liberá-la com a graça do F5. */
export function holdEdit(path: string) { tabEdits.add(path) }

/** Só para testes: simula um carregamento novo da página. */
export function resetTabIdForTests() { tabId = null; tabEdits.clear() }

/**
 * Edições que esta aba tem (caminho da versão). Sair do editor não libera: a edição continua da aba e aparece no
 * catálogo. Liberam o botão "Liberar edição", o "Liberar" do catálogo, publicar/descartar, a inatividade no servidor
 * e o fechamento da página (todas as do registro, com a graça de 15 s para o F5 retomar).
 */
const tabEdits = new Set<string>()
export const heldEdits = () => [...tabEdits]

function onPageHide() {
  handOverTabId()
  for (const path of tabEdits) apiKeepalive(`${path}/edit-lock/release`, { sessionId: tabSessionId(), deferred: true })
}
const onPageShow = (e: PageTransitionEvent) => { if (e.persisted) reclaimTabId() }
if (typeof window !== 'undefined') {
  window.addEventListener('pagehide', onPageHide)
  window.addEventListener('pageshow', onPageShow)
}

/** "Liberar" fora do editor (catálogo). O servidor libera para o dono mesmo sem a sessão desta aba. */
export async function releaseDraftEdit(path: string) {
  await api(`${path}/edit-lock`, { method: 'DELETE' })
  tabEdits.delete(path)
}

export type EditMode = 'none' | 'mine' | 'other' | 'other-tab' | 'lost' | 'free'

/**
 * Edição exclusiva de um rascunho (uma pessoa, uma aba). A aba é identificada por um UUID só em memória.
 * `base` é o caminho da versão (`/definitions/x/versions/4`); nulo = sem rascunho editável aberto.
 * A decisão é sempre do servidor: aqui só se reflete o `EditState` e se mantém a edição viva.
 */
export function useEditLock(base: Ref<string | null>, hooks: { onFreed?: () => void } = {}) {
  const sessionId = tabSessionId()
  const edit = ref<EditState | null>(null)
  /** edição perdida para outra pessoa: guarda quem assumiu e quando, para o aviso vermelho */
  const lost = ref<{ by: string; at: Date } | null>(null)
  const freed = ref(false)
  const notifyWhenFree = ref(false)
  const idleWarning = ref(false)
  const busy = ref(false)
  const now = ref(Date.now())
  let lastAction = Date.now()
  let lastRenew = 0
  let renewedAfterAction = true
  let tick: number | undefined
  let poll: number | undefined
  let attached: string | null = null
  let wasHeld = false

  const mine = computed(() => !!edit.value?.mine && !lost.value)
  const idleLeftMin = computed(() => Math.max(1, Math.ceil((IDLE_LIMIT_MS - (now.value - lastAction)) / 60_000)))
  const mode = computed<EditMode>(() => {
    if (!base.value) return 'none'
    if (lost.value) return 'lost'
    if (!edit.value) return 'none'
    if (edit.value.mine) return 'mine'
    if (!edit.value.holder) return 'free'
    return edit.value.sameUserOtherSession ? 'other-tab' : 'other'
  })

  function stopTimers() {
    window.clearInterval(tick)
    window.clearInterval(poll)
    tick = poll = undefined
  }

  function startTimers() {
    stopTimers()
    if (mine.value) tick = window.setInterval(onTick, TICK_MS)
    else if (base.value && edit.value) poll = window.setInterval(refresh, POLL_MS)
  }

  function adopt(next: EditState | null) {
    const heldByOther = !!next?.holder && !next.mine
    if (wasHeld && next && !next.holder) {
      freed.value = true
      if (notifyWhenFree.value) hooks.onFreed?.()
    }
    if (next?.holder) freed.value = false
    wasHeld = heldByOther
    edit.value = next
    if (typeof (next as EditState | null)?.watching === 'boolean') notifyWhenFree.value = !!next?.watching
    if (base.value) {
      if (next?.mine) tabEdits.add(base.value)
      else tabEdits.delete(base.value)
    }
    if (next?.mine) {
      setEditSession(sessionId)
      lost.value = null
    } else {
      setEditSession(null)
      idleWarning.value = false
    }
    startTimers()
  }

  /** Estado vindo do `show` ou de um 423: lê sem tomar a edição. */
  function observe(next: EditState | null | undefined) {
    if (!base.value) return
    adopt(next ?? null)
  }

  /** Abre um rascunho: toma a edição se `canEdit`, senão só lê o estado atual. */
  async function attach(path: string, canEdit: boolean, initial?: EditState | null) {
    // trocar de versão ou de fluxo não libera a edição anterior (ela segue no registro da aba)
    attached = path
    lost.value = null
    freed.value = false
    notifyWhenFree.value = false
    wasHeld = false
    lastAction = Date.now()
    renewedAfterAction = true
    if (initial) adopt(initial)
    if (canEdit) await acquire()
    else if (!initial) await refresh()
  }

  async function setNotifyWhenFree(enabled: boolean) {
    notifyWhenFree.value = enabled
    if (!base.value) return
    try { await api(`${base.value}/edit-lock/watch`, { method: 'POST', body: { enabled } }) } catch { /* o aviso local continua funcionando */ }
  }

  async function acquire(takeover = false) {
    if (!base.value) return false
    busy.value = true
    try {
      const res = await api<{ edit: EditState }>(`${base.value}/edit-lock`, { method: 'POST', body: { sessionId, ...(takeover ? { takeover: true } : {}) } })
      lastAction = Date.now()
      lastRenew = lastAction
      renewedAfterAction = true
      idleWarning.value = false
      adopt(res.edit)
      return true
    } catch (e) {
      if (e instanceof ApiError && e.problem.edit) adopt(e.problem.edit)
      else if (e instanceof ApiError && e.status === 423) await refresh()
      else throw e
      return false
    } finally {
      busy.value = false
    }
  }

  async function refresh() {
    if (!base.value) return
    const before = edit.value
    try {
      const res = await api<{ edit: EditState }>(`${base.value}/edit-lock`)
      // A consulta é um GET: não leva a sessão da aba e por isso nunca diz "minha". Se o estado mudou enquanto ela estava
      // no ar (por exemplo, esta aba assumiu a edição), a resposta é velha e não pode derrubar o que a aba já sabe.
      if (edit.value !== before) return
      // se a edição era desta aba e passou para outra pessoa, o estado é "perdi", não "outra pessoa"
      if (edit.value?.mine && !res.edit.mine && res.edit.holder) markLost(res.edit)
      else adopt(res.edit)
    } catch { /* a próxima consulta tenta de novo */ }
  }

  function markLost(next: EditState | null | undefined) {
    lost.value = { by: next?.holder?.name ?? 'Outra pessoa', at: new Date() }
    adopt(next ?? null)
  }

  /** Erro de qualquer mutação: 423 reconcilia a tela com o servidor. Devolve true se tratou. */
  function handleError(e: unknown): boolean {
    if (!(e instanceof ApiError) || e.status !== 423) return false
    if (e.code === 'edit_lock_lost') markLost(e.problem.edit)
    else if (e.problem.edit) adopt(e.problem.edit)
    else void refresh()
    return true
  }

  /** Ação da pessoa no editor (clique, digitação, arrastar): conta para a renovação e zera a inatividade. */
  function noteActivity() {
    if (!mine.value) return
    lastAction = Date.now()
    renewedAfterAction = false
    now.value = lastAction
    if (idleWarning.value) void keepEditing()
  }

  async function renew() {
    if (!base.value || !mine.value) return
    try {
      const res = await api<{ edit: EditState }>(`${base.value}/edit-lock/renew`, { method: 'POST', body: { sessionId } })
      lastRenew = Date.now()
      renewedAfterAction = true
      adopt(res.edit)
    } catch (e) {
      if (!handleError(e)) { /* falha de rede: tenta no próximo ciclo */ }
    }
  }

  async function keepEditing() {
    idleWarning.value = false
    lastAction = Date.now()
    now.value = lastAction
    await renew()
  }

  async function release() {
    const path = attached
    attached = null
    stopTimers()
    idleWarning.value = false
    // o DELETE leva X-Edit-Session: só depois dele a aba deixa de ter sessão
    if (mine.value && path) {
      try { await api(`${path}/edit-lock`, { method: 'DELETE' }) } catch { /* expira sozinha */ }
    }
    if (path) tabEdits.delete(path)
    setEditSession(null)
    edit.value = null
    lost.value = null
  }

  /** Libera mas continua olhando o rascunho (botão "Liberar edição" e fim por inatividade). */
  async function releaseKeepViewing() {
    const path = base.value
    if (!path) return
    stopTimers()
    idleWarning.value = false
    if (mine.value) {
      try { await api(`${path}/edit-lock`, { method: 'DELETE' }) } catch { /* o servidor expira */ }
    }
    setEditSession(null)
    edit.value = null
    await refresh()
  }


  function onTick() {
    now.value = Date.now()
    if (!mine.value) return
    const idle = now.value - lastAction
    if (idle >= IDLE_LIMIT_MS) {
      void releaseKeepViewing()
      return
    }
    idleWarning.value = idle >= IDLE_WARN_MS
    if (!renewedAfterAction && !idleWarning.value && now.value - lastRenew >= RENEW_EVERY_MS) void renew()
  }

  // sair do editor só para os relógios: a edição continua da aba (fora do editor não há renovação; expira em 15 min)
  onBeforeUnmount(() => {
    stopTimers()
    idleWarning.value = false
  })

  return { sessionId, edit, mode, mine, lost, freed, notifyWhenFree, idleWarning, idleLeftMin, busy, attach, acquire, refresh, observe, handleError, noteActivity, keepEditing, release, releaseKeepViewing, setNotifyWhenFree }
}
