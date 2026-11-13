import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { api } from '@/api/http'
import type { UserNotification, UserNotificationList } from '@/api/types'
import { connectUserChannel, type RealtimeConfig, type RealtimeState, type UserChannelConnection } from '@/realtime/userChannel'

/** Sem WebSocket, a consulta periódica do contador é o único jeito de perceber uma notificação nova. */
const POLL_MS = 30000
/** Com o WebSocket conectado a consulta vira só uma rede de segurança (evento perdido numa queda curta). */
const POLL_LIVE_MS = 120000
/** Eventos que chegam juntos viram uma busca só. */
const COALESCE_MS = 250
/** Acima disso, em vez de um aviso por notificação, um aviso só com a quantidade. */
const MAX_TOASTS = 3

export interface NotificationHooks {
  /** Uma notificação nova e visível para a pessoa (o aviso na tela mostra título e destino). */
  one?: (n: UserNotification) => void
  /** Várias novas de uma vez, ou percebidas sem saber quais (consulta periódica, volta da conexão). */
  many?: (count: number) => void
}

export interface StartOptions extends NotificationHooks {
  userId?: string
  /** `realtime` de GET /me; ausente ou null = só a consulta periódica. */
  realtime?: RealtimeConfig | null
}

/**
 * Central de notificações (N08): contador do sino atualizado por WebSocket (ADR-0028) com consulta periódica de reserva;
 * a lista só é buscada quando o evento chega ou o painel abre.
 */
export const useNotifications = defineStore('notifications', () => {
  const items = ref<UserNotification[]>([])
  const unreadCount = ref(0)
  /** WebSocket conectado: o servidor avisa na hora, sem esperar a consulta periódica. */
  const live = ref(false)
  let timer: number | undefined
  let connection: UserChannelConnection | null = null
  let hooks: NotificationHooks = {}
  let countKnown = false
  // conectou alguma vez / caiu depois de conectar (a volta confere o que pode ter passado)
  let everConnected = false
  let dropped = false
  const pending = new Set<string>()
  let flushTimer: number | undefined

  async function refreshCount() {
    try {
      const before = unreadCount.value
      const count = (await api<{ unreadCount: number }>('/me/notifications/summary')).unreadCount
      unreadCount.value = count
      // sem o WebSocket, é aqui que a notificação nova aparece; com ele, o aviso já veio pelo evento
      if (countKnown && !live.value && count > before) hooks.many?.(count - before)
      countKnown = true
    } catch {
      // o sino é auxiliar: uma falha de rede não deve gerar aviso na tela
    }
  }

  /** Últimas notificações do painel do sino. */
  async function refreshList() {
    const res = await api<UserNotificationList>('/me/notifications?perPage=8')
    items.value = res.data
    unreadCount.value = res.unreadCount
    countKnown = true
  }

  /** Lista da página /notifications (a API limita em 50 por página). */
  async function fetchPage(unreadOnly: boolean, page: number) {
    const res = await api<UserNotificationList>(`/me/notifications?status=${unreadOnly ? 'unread' : 'all'}&page=${page}&perPage=50`)
    unreadCount.value = res.unreadCount
    return res
  }

  async function mark(body: { ids: string[] } | { all: true }) {
    const res = await api<{ updated: number; unreadCount: number }>('/me/notifications/read', { method: 'POST', body })
    unreadCount.value = res.unreadCount
    const now = new Date().toISOString()
    const all = 'all' in body
    items.value = items.value.map((n) => (all || body.ids.includes(n.id) ? { ...n, readAt: n.readAt ?? now } : n))
  }
  const markRead = (ids: string[]) => mark({ ids })
  const markAllRead = () => mark({ all: true })

  /** Evento `notification.created`: busca a lista e avisa só das que a API mostra (ela confere o acesso). */
  async function flushIncoming() {
    const ids = [...pending]
    pending.clear()
    try {
      await refreshList()
    } catch {
      return // sem rede agora: a consulta periódica alcança depois
    }
    const fresh = items.value.filter((n) => ids.includes(n.id) && !n.readAt)
    if (fresh.length > MAX_TOASTS) hooks.many?.(fresh.length)
    else fresh.forEach((n) => hooks.one?.(n))
  }

  function onIncoming(id: string | undefined) {
    if (id) pending.add(id)
    window.clearTimeout(flushTimer)
    flushTimer = window.setTimeout(() => void flushIncoming(), COALESCE_MS)
  }

  /** Depois de uma queda o evento pode ter passado: confere a lista e avisa se o contador subiu. */
  async function catchUp() {
    const before = unreadCount.value
    try {
      await refreshList()
    } catch {
      return
    }
    if (unreadCount.value > before) hooks.many?.(unreadCount.value - before)
  }

  function onState(state: RealtimeState) {
    const connected = state === 'connected'
    const changed = connected !== live.value
    live.value = connected
    if (connected) {
      if (dropped) void catchUp()
      everConnected = true
      dropped = false
    } else if (everConnected) {
      dropped = true
    }
    if (changed) schedulePolling()
  }

  function schedulePolling() {
    window.clearInterval(timer)
    timer = window.setInterval(refreshCount, live.value ? POLL_LIVE_MS : POLL_MS)
  }

  function start(options: StartOptions = {}) {
    stop()
    hooks = { one: options.one, many: options.many }
    void refreshCount()
    schedulePolling()
    if (options.realtime && options.userId) {
      try {
        connection = connectUserChannel(options.realtime, options.userId, {
          onEvent: (_event, data) => onIncoming(data.id),
          onState,
        })
      } catch {
        connection = null // sem WebSocket no navegador: segue na consulta periódica
      }
    }
  }
  function stop() {
    window.clearInterval(timer)
    window.clearTimeout(flushTimer)
    timer = undefined
    connection?.close()
    connection = null
    pending.clear()
    live.value = false
    hooks = {}
    countKnown = false
    everConnected = false
    dropped = false
  }

  const badge = computed(() => (unreadCount.value > 99 ? '99+' : String(unreadCount.value)))

  return { items, unreadCount, live, badge, refreshCount, refreshList, fetchPage, markRead, markAllRead, start, stop }
})
