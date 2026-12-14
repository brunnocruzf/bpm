import Pusher from 'pusher-js'
import { api } from '@/api/http'

/** Como o servidor manda o navegador abrir o WebSocket (campo `realtime` de GET /me). */
export interface RealtimeConfig { key: string; path: string; channel?: string }

export type RealtimeState = 'connecting' | 'connected' | 'disconnected'

export interface UserChannelHandlers {
  /** Evento do canal da pessoa (hoje só `notification.created`, com o id da notificação). */
  onEvent: (event: string, data: { id?: string }) => void
  onState: (state: RealtimeState) => void
}

export interface UserChannelConnection { close: () => void }

/** Eventos do canal que a tela sabe tratar; qualquer outro é ignorado. */
export const USER_EVENTS = ['notification.created'] as const

const STATES: Record<string, RealtimeState> = { connected: 'connected', connecting: 'connecting', initialized: 'connecting' }

/**
 * Abre o WebSocket do tempo real (ADR-0028) e escuta o canal privado `users.{id}` da pessoa.
 *
 * O servidor só avisa que há algo novo; o conteúdo continua vindo da API (que confere o acesso). A assinatura do canal
 * sai de POST /broadcasting/auth pelo mesmo `api()` das demais chamadas (Bearer e CSRF do login local). A reconexão
 * é do próprio pusher-js; quem usa trata a queda pela mudança de estado.
 */
export function connectUserChannel(config: RealtimeConfig, userId: string, handlers: UserChannelHandlers): UserChannelConnection {
  const secure = window.location.protocol === 'https:'
  const port = Number(window.location.port) || (secure ? 443 : 80)
  const pusher = new Pusher(config.key, {
    // o pusher-js exige um cluster mesmo com host próprio; o valor não é usado
    cluster: 'mt1',
    wsHost: window.location.hostname,
    wsPort: port,
    wssPort: port,
    wsPath: config.path,
    forceTLS: secure,
    enabledTransports: ['ws', 'wss'],
    disableStats: true,
    channelAuthorization: {
      customHandler: ({ socketId, channelName }, callback) => {
        api<{ auth: string }>('/broadcasting/auth', { method: 'POST', body: { socket_id: socketId, channel_name: channelName } })
          .then((res) => callback(null, res))
          .catch((e: unknown) => callback(e instanceof Error ? e : new Error('Falha ao autorizar o canal.'), null))
      },
    },
  })

  // depois de close() nada mais chega a quem usa (o disconnect() também dispara um state_change)
  let closed = false
  pusher.connection.bind('state_change', ({ current }: { current: string }) => { if (!closed) handlers.onState(STATES[current] ?? 'disconnected') })
  const channel = pusher.subscribe(`private-${config.channel ?? `users.${userId}`}`)
  for (const event of USER_EVENTS) channel.bind(event, (data: { id?: string }) => { if (!closed) handlers.onEvent(event, data ?? {}) })
  handlers.onState(STATES[pusher.connection.state] ?? 'disconnected')

  return { close: () => { closed = true; pusher.disconnect() } }
}
