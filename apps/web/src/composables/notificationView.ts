import type { UserNotification } from '@/api/types'

const ICONS: Record<string, string> = {
  task_assigned: 'pi-inbox',
  // o PrimeIcons 7 não tem users-arrows; é o mesmo ícone do botão Reatribuir
  task_reassigned: 'pi-arrow-right-arrow-left',
  task_passed: 'pi-arrow-right-arrow-left',
  task_returned: 'pi-reply',
  task_reminder: 'pi-clock',
  task_overdue: 'pi-clock',
  task_escalated: 'pi-exclamation-triangle',
  instance_cancelled: 'pi-times-circle',
  instance_ended: 'pi-check-circle',
  instance_comment_mentioned: 'pi-comments',
  instance_commented: 'pi-comments',
  approval_decided: 'pi-check-circle',
  approval_cancelled: 'pi-check-circle',
  comment_hidden: 'pi-eye-slash',
  integration_failed: 'pi-exclamation-triangle',
  instance_waiting_fix: 'pi-wrench',
  call_flow_failed: 'pi-exclamation-triangle',
  // N37: o pedido de revisão chega ao revisor; a decisão chega ao autor (aprovada = check, devolvida = o mesmo "voltar" do botão Devolver)
  docflow_review_requested: 'pi-file-edit',
  docflow_review_decided: 'pi-check-circle',
}
/**
 * A aprovação reprovada usa o X; a API só diz isso no fim do título: "Aprovação concluída: {etapa} (reprovada)".
 * A revisão devolvida usa o "voltar"; a API só diz isso no começo do título: "Revisão devolvida: {documento}".
 */
export const notificationIcon = (n: UserNotification) => {
  if (n.type === 'approval_decided' && /\(reprovada\)\s*$/.test(n.title)) return 'pi-times-circle'
  if (n.type === 'docflow_review_decided' && /^Revisão devolvida\b/.test(n.title)) return 'pi-reply'
  return ICONS[n.type] ?? 'pi-bell'
}


const startOfDay = (d: Date) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime()

/** "agora", "há 5 min", "há 2 h", "ontem" ou "11 de nov." */
export function relativeTime(iso: string, now = new Date()): string {
  const d = new Date(iso)
  const min = Math.floor((now.getTime() - d.getTime()) / 60000)
  if (min < 1) return 'agora'
  if (min < 60) return `há ${min} min`
  const days = Math.round((startOfDay(now) - startOfDay(d)) / 86400000)
  if (days === 0) return `há ${Math.floor(min / 60)} h`
  if (days === 1) return 'ontem'
  return d.toLocaleDateString('pt-BR', { day: 'numeric', month: 'short' })
}

/** Título do grupo por dia: "Hoje", "Ontem" ou "11 de nov." */
export function dayGroup(iso: string, now = new Date()): string {
  const days = Math.round((startOfDay(now) - startOfDay(new Date(iso))) / 86400000)
  if (days === 0) return 'Hoje'
  if (days === 1) return 'Ontem'
  return new Date(iso).toLocaleDateString('pt-BR', { day: 'numeric', month: 'short' })
}

export const clockTime = (iso: string) => new Date(iso).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })
