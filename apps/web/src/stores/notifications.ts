import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { api } from '@/api/http'
import type { UserNotification, UserNotificationList } from '@/api/types'

const POLL_MS = 30000

/** Central de notificações (N08): contador do sino por consulta periódica barata; a lista só é buscada ao abrir. */
export const useNotifications = defineStore('notifications', () => {
  const items = ref<UserNotification[]>([])
  const unreadCount = ref(0)
  let timer: number | undefined

  async function refreshCount() {
    try {
      unreadCount.value = (await api<{ unreadCount: number }>('/me/notifications/summary')).unreadCount
    } catch {
      // o sino é auxiliar: uma falha de rede não deve gerar aviso na tela
    }
  }

  /** Últimas notificações do painel do sino. */
  async function refreshList() {
    const res = await api<UserNotificationList>('/me/notifications?perPage=8')
    items.value = res.data
    unreadCount.value = res.unreadCount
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

  function start() {
    stop()
    void refreshCount()
    timer = window.setInterval(refreshCount, POLL_MS)
  }
  function stop() {
    window.clearInterval(timer)
    timer = undefined
  }

  const badge = computed(() => (unreadCount.value > 99 ? '99+' : String(unreadCount.value)))

  return { items, unreadCount, badge, refreshCount, refreshList, fetchPage, markRead, markAllRead, start, stop }
})
