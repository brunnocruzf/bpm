/**
 * Orquestra as janelas e o menu de áreas (N31). Um só lugar abre "Excluir", "Renomear" e "Gerenciar áreas" — o menu "⋯" da barra
 * lateral e a engrenagem entram aqui — e um só lugar avisa o resto da tela (Catálogo, Novo fluxo, editor) de que as áreas mudaram.
 */
import { computed, ref } from 'vue'
import { defineStore } from 'pinia'
import { useSession } from '@/stores/session'
import { OTHER_AREA } from './areaApi'

export type AreaDialog = { kind: 'delete' | 'rename'; area: string }
/** o que mudou, para quem está com a tela aberta (Catálogo, editor): `seq` sobe a cada mudança */
export interface AreaChange { seq: number; kind: 'deleted' | 'renamed' | 'created' | null; from: string; to: string; moved: number }

export const useAreaAdmin = defineStore('areaAdmin', () => {
  const session = useSession()
  const menu = ref<{ area: string; anchor: HTMLElement } | null>(null)
  const dialog = ref<AreaDialog | null>(null)
  const manageOpen = ref(false)
  /** quem abriu a janela: o foco volta para lá ao fechar */
  const origin = ref<HTMLElement | null>(null)
  /** quem abriu o "Gerenciar áreas" (as janelas filhas guardam o próprio `origin`) */
  const manageOrigin = ref<HTMLElement | null>(null)
  const change = ref<AreaChange>({ seq: 0, kind: null, from: '', to: '', moved: 0 })

  /** as áreas do menu (sem Outros, que é o resíduo fixo) */
  const areas = computed(() => session.meta?.categories.filter((c) => c !== OTHER_AREA) ?? [])
  const canManage = computed(() => session.can('settingsManage'))
  /** a lista nunca fica sem áreas: a última não se exclui */
  const isLast = (area: string) => areas.value.length <= 1 && areas.value.includes(area)

  function openMenu(area: string, anchor: HTMLElement) { menu.value = { area, anchor } }
  function closeMenu(restoreFocus = false) {
    const m = menu.value
    menu.value = null
    if (restoreFocus) m?.anchor.focus()
  }
  function openDelete(area: string, from?: HTMLElement | null) {
    if (!canManage.value) return
    origin.value = from ?? menu.value?.anchor ?? (document.activeElement as HTMLElement | null)
    menu.value = null
    dialog.value = { kind: 'delete', area }
  }
  function openRename(area: string, from?: HTMLElement | null) {
    if (!canManage.value) return
    origin.value = from ?? menu.value?.anchor ?? (document.activeElement as HTMLElement | null)
    menu.value = null
    dialog.value = { kind: 'rename', area }
  }
  function openManage(from?: HTMLElement | null) {
    if (!canManage.value) return
    manageOrigin.value = from ?? (document.activeElement as HTMLElement | null)
    manageOpen.value = true
  }
  function closeDialog() { dialog.value = null }
  function closeManage() { manageOpen.value = false }

  /** depois de uma mudança aceita pelo servidor: lê o menu de novo e avisa quem está com a tela aberta */
  async function applied(next: Omit<AreaChange, 'seq'>) {
    await session.refreshMeta()
    change.value = { ...next, seq: change.value.seq + 1 }
  }

  return { menu, dialog, manageOpen, origin, manageOrigin, change, areas, canManage, isLast, openMenu, closeMenu, openDelete, openRename, openManage, closeDialog, closeManage, applied }
})
