/** Único ponto de acesso à API do tour (contrato proposto ao Dev Back-end; ajustes entram só aqui). */
import { api } from '@/api/http'
import type { TourExample, TourProgressBody, TourState } from './types'

export interface ExampleResult { example: TourExample; progress?: { key: string; done: boolean }[] }

export const tourApi = {
  state: () => api<TourState>('/me/tour'),
  saveProgress: (body: TourProgressBody) => api<TourState | null>('/me/tour/progress', { method: 'PUT', body: body as unknown as Record<string, unknown> }),
  snooze: () => api<TourState>('/me/tour/snooze', { method: 'POST' }),
  dismiss: () => api<TourState>('/me/tour/dismiss', { method: 'POST' }),
  reset: () => api<TourState>('/me/tour/reset', { method: 'POST' }),
  createExample: () => api<ExampleResult>('/me/tour/example', { method: 'POST' }),
  removeExample: () => api<void>('/me/tour/example', { method: 'DELETE' }),
}
