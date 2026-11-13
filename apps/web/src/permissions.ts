/**
 * Quem vê cada tela: a mesma regra decide o guarda do roteador e os itens do menu (M25).
 * É só apresentação — a API continua sendo a autoridade (403/404).
 */
import type { RouteLocationNormalized, RouteLocationResolved } from 'vue-router'
import type { Me } from './api/types'

export type Permission = keyof Me['permissions']
/** basta uma das permissões da lista */
export type PermissionRule = Permission | Permission[]

declare module 'vue-router' {
  interface RouteMeta {
    public?: boolean
    permission?: PermissionRule
  }
}

export function allows(can: (p: Permission) => boolean, rule?: PermissionRule): boolean {
  if (!rule) return true
  return (Array.isArray(rule) ? rule : [rule]).some(can)
}

/** cada nível da rota (layout e filha) precisa permitir */
export function canOpen(can: (p: Permission) => boolean, route: RouteLocationNormalized | RouteLocationResolved): boolean {
  return route.matched.every((r) => allows(can, r.meta.permission))
}
