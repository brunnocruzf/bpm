<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useNotify } from '@/composables/notify'
import { ALL_AREAS, type AreaDeleteResult, type AreaRenameResult } from './areaApi'
import AreaMenu from './AreaMenu.vue'
import DeleteAreaDialog from './DeleteAreaDialog.vue'
import ManageAreasDialog from './ManageAreasDialog.vue'
import RenameAreaDialog from './RenameAreaDialog.vue'
import { useAreaAdmin } from './useAreaAdmin'

/** Um só lugar monta o menu e as janelas de área (no AppShell) e trata o que vem depois: aviso, menu, Catálogo e foco. */
const areaAdmin = useAreaAdmin()
const notify = useNotify()
const route = useRoute()
const router = useRouter()

// a janela continua montada até a animação de saída terminar: guarda a última área aberta
const deleteArea = ref('')
const renameArea = ref('')
watch(() => areaAdmin.dialog, (d) => {
  if (d?.kind === 'delete') deleteArea.value = d.area
  if (d?.kind === 'rename') renameArea.value = d.area
}, { immediate: true })
const deleteOpen = computed({ get: () => areaAdmin.dialog?.kind === 'delete', set: (v) => { if (!v) areaAdmin.closeDialog() } })
const renameOpen = computed({ get: () => areaAdmin.dialog?.kind === 'rename', set: (v) => { if (!v) areaAdmin.closeDialog() } })
const manageOpen = computed({ get: () => areaAdmin.manageOpen, set: (v) => { if (!v) areaAdmin.closeManage() } })

const viewing = () => (route.name === 'catalog' ? (route.query.category as string) || ALL_AREAS : null)
const destLabel = (d: string | null) => d ?? ''

/** devolve o foco a quem abriu a janela; se ele sumiu (a área foi excluída), vai para um ponto estável da barra lateral */
async function restoreFocus(from: HTMLElement | null) {
  await nextTick()
  if (from?.isConnected) { from.focus(); return }
  const fallback = document.querySelector<HTMLElement>('.tm-side-label-action, [data-area-link="Todas"]')
  fallback?.focus()
}

async function onDeleted(r: AreaDeleteResult & { area: string }) {
  const wasViewing = viewing() === r.area
  const origin = areaAdmin.origin
  areaAdmin.closeDialog()
  await areaAdmin.applied({ kind: 'deleted', from: r.area, to: r.destination ?? '', moved: r.moved })
  const where = r.destination === 'Outros' ? 'Outros' : destLabel(r.destination)
  notify.success(r.moved ? `${r.moved === 1 ? '1 fluxo movido' : `${r.moved} fluxos movidos`} para ${where}. O menu e os filtros já foram atualizados.` : 'O menu e os filtros já foram atualizados.', `Área ${r.area} excluída.`)
  if (wasViewing) {
    await router.replace({ name: 'catalog', query: { ...route.query, category: undefined } })
    notify.info(r.moved ? `A área ${r.area} foi excluída, então você está vendo Todas. Os fluxos dela agora aparecem em ${where}.` : `A área ${r.area} foi excluída, então você está vendo Todas.`)
  }
  await restoreFocus(origin)
}

async function onRenamed(r: AreaRenameResult & { area: string }) {
  const wasViewing = viewing() === r.area
  const origin = areaAdmin.origin
  areaAdmin.closeDialog()
  await areaAdmin.applied({ kind: 'renamed', from: r.area, to: r.name, moved: r.moved })
  notify.success(r.moved ? `${r.moved === 1 ? '1 fluxo passa' : `${r.moved} fluxos passam`} a mostrar o novo nome. O menu e os filtros já foram atualizados.` : 'O menu e os filtros já foram atualizados.', `Área renomeada para ${r.name}.`)
  // quem estava na área renomeada continua nela, com o nome novo
  if (wasViewing) await router.replace({ name: 'catalog', query: { ...route.query, category: r.name } })
  await restoreFocus(origin)
}
const manageMounted = ref(false)
watch(() => areaAdmin.manageOpen, (v) => { if (v) manageMounted.value = true })
const closed = async () => { await restoreFocus(areaAdmin.origin) }
const manageClosed = async () => { await restoreFocus(areaAdmin.manageOrigin) }
</script>

<template>
  <AreaMenu />
  <DeleteAreaDialog v-if="deleteArea" v-model:visible="deleteOpen" :area="deleteArea" @done="onDeleted" @closed="closed" />
  <RenameAreaDialog v-if="renameArea" v-model:visible="renameOpen" :area="renameArea" @done="onRenamed" @closed="closed" />
  <ManageAreasDialog v-if="areaAdmin.manageOpen || manageMounted" v-model:visible="manageOpen" @closed="manageClosed" />
</template>
