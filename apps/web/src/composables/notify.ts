import { useToast } from 'primevue/usetoast'
import type { ToastMessageOptions } from 'primevue/toast'
import { errorMessage } from '@/api/http'
import type { UserNotification } from '@/api/types'

/** Aviso clicável: o `<Toast>` do App.vue lê `data` ao clicar (o tipo do PrimeVue não declara o campo, mas o repassa). */
type LinkedToast = ToastMessageOptions & { data: { url: string; notificationId?: string } }

/** Toasts padronizados (sucesso/erro) no estilo do protótipo. */
export function useNotify() {
  const toast = useToast()
  const linked = (message: LinkedToast) => toast.add(message)
  return {
    success(detail: string, summary = 'Pronto') {
      toast.add({ severity: 'success', summary, detail, life: 4000 })
    },
    info(detail: string, summary = 'Informação') {
      toast.add({ severity: 'info', summary, detail, life: 4000 })
    },
    /** Aviso que a pessoa precisa ler (fica mais tempo na tela que o de sucesso). */
    warn(detail: string, summary = 'Atenção') {
      toast.add({ severity: 'warn', summary, detail, life: 10000 })
    },
    error(e: unknown, summary = 'Não foi possível concluir') {
      toast.add({ severity: 'error', summary, detail: errorMessage(e), life: 6500 })
    },
    /** Notificação nova do sino (tempo real): clicar no aviso abre o destino e marca como lida. */
    notification(n: UserNotification) {
      linked({ severity: 'info', summary: n.title, detail: n.subtitle ?? undefined, life: 8000, styleClass: 'o4-toast-n', data: { notificationId: n.id, url: n.url } })
    },
    /** Várias notificações novas de uma vez (ou percebidas sem saber quais): clicar leva à lista. */
    newNotifications(count: number) {
      linked({
        severity: 'info', summary: count === 1 ? 'Nova notificação' : 'Novas notificações', life: 8000, styleClass: 'o4-toast-n',
        detail: count === 1 ? 'Você tem 1 notificação nova.' : `Você tem ${count} notificações novas.`, data: { url: '/notifications' },
      })
    },
  }
}
