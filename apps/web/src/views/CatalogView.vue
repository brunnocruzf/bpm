<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '@/api/http'
import type { CatalogItem } from '@/api/types'
import { useSession } from '@/stores/session'
import { useNotify } from '@/composables/notify'
import Menu from 'primevue/menu'
import { fmtDayNum, fmtTime } from '@/composables/format'
import UserAvatar from '@/components/UserAvatar.vue'
import { useUserPhotos } from '@/components/admin/users/photos'
import { releaseDraftEdit } from '@/composables/useEditLock'
import NewFlowDialog from '@/components/NewFlowDialog.vue'
import StatusPill from '@/components/StatusPill.vue'
import DeleteFlowDialog from '@/components/DeleteFlowDialog.vue'

const route = useRoute()
const router = useRouter()
const session = useSession()
const notify = useNotify()
const items = ref<CatalogItem[]>([])
const loading = ref(true)
const search = ref('')
const category = ref((route.query.category as string) || 'Todas')
const showNew = ref(false)
// fluxo nunca publicado e sem solicitações pode ser excluído (o servidor confirma as regras)
const deleting = ref<CatalogItem | null>(null)

const filtered = computed(() => items.value.filter((f) =>
  (category.value === 'Todas' || f.category === category.value) &&
  (!search.value || `${f.name} ${f.description ?? ''}`.toLowerCase().includes(search.value.toLowerCase())),
))

async function load() {
  loading.value = true
  try {
    items.value = (await api<{ data: CatalogItem[] }>('/catalog/processes')).data
  } catch (e) {
    notify.error(e)
  } finally {
    loading.value = false
  }
}

watch(() => route.query.category, (c) => { category.value = (c as string) || 'Todas' })
watch(category, (c) => { if ((route.query.category || 'Todas') !== c) router.replace({ query: c === 'Todas' ? {} : { category: c } }) })
onMounted(load)

// abaixo de 1280 px a coluna Área e a coluna Em edição por somem (viram linhas dentro da célula) e as ações se agrupam
const wideQuery = typeof window.matchMedia === 'function' ? window.matchMedia('(min-width: 1280px)') : null
const wide = ref(wideQuery?.matches ?? true)
const onWide = (e: MediaQueryListEvent) => (wide.value = e.matches)
wideQuery?.addEventListener('change', onWide)
onBeforeUnmount(() => wideQuery?.removeEventListener('change', onWide))

// foto de quem edita: a minha já está na sessão; a dos outros vem da API, em cache por versão
// a foto de outra pessoa só sai pelo rascunho em que ela aparece (o servidor recusa fora disso)
const photos = useUserPhotos((key) => key)
const editorPhoto = (f: CatalogItem) => {
  const e = f.draftEditor
  if (!e) return null
  if (e.mine) return session.photoUrl ?? null
  return f.draftVersion ? photos.get(`/definitions/${f.key}/versions/${f.draftVersion}/people/${e.id}/photo`, e.photo?.version) : null
}

/** "Liberar" a minha edição sem abrir o editor (telas 6 e 12) */
const releasing = ref<string | null>(null)
async function releaseEdit(f: CatalogItem) {
  if (!f.draftVersion) return
  releasing.value = f.key
  try {
    await releaseDraftEdit(`/definitions/${f.key}/versions/${f.draftVersion}`)
    notify.success(`Edição de "${f.name}" liberada.`)
    await load()
  } catch (e) {
    notify.error(e)
  } finally {
    releasing.value = null
  }
}

const moreMenu = ref<InstanceType<typeof Menu> | null>(null)
const moreItems = ref<{ label: string; command: () => void }[]>([])
function openMore(event: Event, f: CatalogItem) {
  moreItems.value = [
    { label: 'Acompanhar', command: () => router.push({ name: 'monitor', query: { flow: f.key } }) },
    { label: 'Respostas', command: () => router.push({ name: 'flow-results', params: { flowKey: f.key } }) },
  ]
  moreMenu.value?.toggle(event)
}

/** sem descrição, a linha de baixo do nome mostra as solicitações do fluxo */
function instancesText(f: CatalogItem) {
  if (!f.instances) return 'Nenhuma instância'
  const n = `${f.instances} ${f.instances === 1 ? 'instância' : 'instâncias'}`
  return f.openInstances ? `${n} (${f.openInstances} ${f.openInstances === 1 ? 'aberta' : 'abertas'})` : n
}

function versionStatus(f: CatalogItem) {
  if (f.publishedVersion) return { status: 'published', version: f.publishedVersion.version, deployed: f.publishedVersion.deployed }
  return { status: 'draft', version: f.latestVersion?.version ?? 1, deployed: false }
}
</script>

<template>
  <div class="tm-crumbs"><span>Início</span><span class="sep">›</span><strong style="color:#36495c">Catálogo de fluxos</strong></div>
  <div class="tm-heading">
    <div>
      <h1>Processos de negócio</h1>
      <p class="tm-subtitle">Encontre um fluxo para iniciar uma solicitação, acompanhar as que estão em andamento ou consultar respostas.</p>
    </div>
    <button v-if="session.can('design')" class="tm-btn primary" @click="showNew = true"><i class="pi pi-plus" /> Novo fluxo</button>
  </div>

  <div class="tm-toolbar">
    <div class="tm-toolbar-left">
      <select v-model="category" class="tm-select" aria-label="Filtrar por área">
        <option>Todas</option>
        <option v-for="c in session.meta?.categories" :key="c">{{ c }}</option>
      </select>
      <span class="tm-muted" style="font-size:12px">{{ filtered.length }} fluxo(s)</span>
    </div>
    <input v-model="search" class="tm-input" placeholder="Buscar processo..." aria-label="Buscar processo" />
  </div>
  <div class="tm-table-wrap">
    <table class="tm-table catalog-table" :class="{ wide }">
      <colgroup v-if="wide"><col><col style="width:90px"><col style="width:140px"><col style="width:160px"><col style="width:100px"><col style="width:330px"></colgroup>
      <colgroup v-else><col><col style="width:236px"><col style="width:100px"><col style="width:152px"></colgroup>
      <thead>
        <tr v-if="wide"><th>Fluxo</th><th>Área</th><th>Versão / estado</th><th>Em edição por</th><th>Atualizado</th><th>Ações</th></tr>
        <tr v-else><th>Fluxo</th><th>Versão / estado</th><th>Atualizado</th><th>Ações</th></tr>
      </thead>
      <tbody>
        <tr v-if="loading"><td :colspan="wide ? 6 : 4" class="tm-empty">Carregando...</td></tr>
        <tr v-else-if="!filtered.length"><td :colspan="wide ? 6 : 4"><div class="tm-empty"><strong>Nenhum fluxo encontrado</strong>Crie um novo fluxo ou ajuste os filtros.</div></td></tr>
        <tr v-for="f in filtered" :key="f.key">
          <td>
            <div class="tm-flow-cell">
              <div class="tm-flow-icon"><i class="pi pi-sitemap" /></div>
              <div class="flow-text">
                <div class="tm-flow-title ell" :title="f.name">{{ f.name }}</div>
                <div class="tm-flow-sub ell">{{ wide ? '' : `${f.category} · ` }}{{ f.description || instancesText(f) }}</div>
              </div>
            </div>
          </td>
          <td v-if="wide" class="ell">{{ f.category }}</td>
          <td>
            <div class="stack">
              <div class="line">
                <span class="tm-muted" style="font-size:11px">v{{ versionStatus(f).version }}</span>
                <StatusPill kind="version" :status="versionStatus(f).status" />
                <span v-if="versionStatus(f).status === 'published' && !versionStatus(f).deployed" class="tm-pill amber" v-tooltip="'Aguardando confirmação do engine'">Implantando</span>
                <span v-if="f.hasDraft && f.publishedVersion" class="tm-pill neutral" v-tooltip="'Há um rascunho em edição'">v{{ f.draftVersion }} rascunho</span>
              </div>
              <div v-if="!wide && f.draftEditor" class="line">
                <span class="tm-pill editor-pill" :class="f.draftEditor.mine ? 'brand' : 'amber'" :title="`Em edição por ${f.draftEditor.mine ? 'você' : f.draftEditor.name}`"><i class="pi pi-lock" aria-hidden="true" /><span class="ell">Em edição por {{ f.draftEditor.mine ? 'você' : f.draftEditor.name }}</span></span>
                <button v-if="f.draftEditor.mine" class="tm-link-btn release" :disabled="releasing === f.key" :aria-label="`Liberar a edição de ${f.name}`" @click="releaseEdit(f)">Liberar</button>
              </div>
            </div>
          </td>
          <td v-if="wide">
            <div v-if="f.draftEditor?.name" class="who">
              <UserAvatar :name="f.draftEditor.name" :size="26" :src="editorPhoto(f)" />
              <div class="who-text"><b>{{ f.draftEditor.mine ? 'Você' : f.draftEditor.name }}</b><small>desde {{ fmtTime(f.draftEditor.since) }}<template v-if="f.draftEditor.mine"> · <button class="tm-link-btn release" :disabled="releasing === f.key" :aria-label="`Liberar a edição de ${f.name}`" @click="releaseEdit(f)">Liberar</button></template></small></div>
            </div>
            <span v-else class="tm-muted" title="Ninguém está editando">—</span>
          </td>
          <td>
            <div class="nowrap">{{ fmtDayNum(f.updatedAt) }}</div>
            <div class="tm-muted" style="font-size:11px">{{ fmtTime(f.updatedAt) }}</div>
          </td>
          <td>
            <div class="acts">
              <RouterLink v-if="f.canStart" class="tm-btn small primary" :to="{ name: 'flow-start', params: { flowKey: f.key } }"><i class="pi pi-play" /> Iniciar</RouterLink>
              <template v-if="wide">
                <RouterLink v-if="f.publishedVersion" class="tm-btn small" :to="{ name: 'monitor', query: { flow: f.key } }">Acompanhar</RouterLink>
                <RouterLink v-if="f.publishedVersion" class="tm-btn small" :to="{ name: 'flow-results', params: { flowKey: f.key } }">Respostas</RouterLink>
              </template>
              <button v-else-if="f.publishedVersion" class="tm-btn small icon" aria-label="Mais ações" aria-haspopup="true" v-tooltip.top="'Mais ações'" @click="openMore($event, f)"><i class="pi pi-ellipsis-h" aria-hidden="true" /></button>
              <RouterLink v-if="session.can('design') || session.can('publish')" class="tm-btn small icon" :to="{ name: 'flow-editor', params: { flowKey: f.key } }" v-tooltip.top="'Editar fluxo'" aria-label="Editar fluxo"><i class="pi pi-pencil" /></RouterLink>
              <button v-if="session.can('design') && !f.publishedVersion && !f.instances" class="tm-btn small icon danger" v-tooltip.top="'Excluir fluxo em rascunho'" :aria-label="`Excluir fluxo ${f.name}`" @click="deleting = f"><i class="pi pi-trash" /></button>
            </div>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
  <Menu ref="moreMenu" :model="moreItems" popup />
  <div class="tm-note">
    <i class="pi pi-info-circle" />
    <span><strong>Como funciona:</strong> um fluxo organiza as etapas; cada etapa humana tem seu próprio formulário. Ao criar um novo fluxo, a primeira etapa e o formulário já aparecem associados no editor. Use <b>Iniciar</b> para abrir uma solicitação.</span>
  </div>

  <NewFlowDialog v-model:visible="showNew" />
  <DeleteFlowDialog v-if="deleting" :flow="deleting" mode="flow" @close="deleting = null" @deleted="() => { deleting = null; load() }" />
</template>

<style scoped>
.catalog-table { table-layout: fixed; width: 100%; min-width: 0; }
/* nenhuma célula invade a vizinha: o que não cabe quebra (versão) ou corta com reticências (nomes) */
.catalog-table td { overflow: hidden; }
.catalog-table:not(.wide) { min-width: 640px; }
.ell { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.flow-text { min-width: 0; }
.stack { display: flex; flex-direction: column; gap: 5px; align-items: flex-start; }
.line { display: flex; flex-wrap: wrap; gap: 4px 6px; align-items: center; }
/* a etiqueta corta o nome com reticências e mantém o cadeado */
.editor-pill { max-width: 100%; min-width: 0; overflow: hidden; }
.editor-pill .ell { min-width: 0; }
.catalog-table td { min-width: 0; }
.line { min-width: 0; max-width: 100%; }
.release { font-size: 11px; }
.editor-pill i { flex: none; }
.nowrap { white-space: nowrap; }
.acts { display: flex; gap: 6px; align-items: center; flex-wrap: nowrap; white-space: nowrap; }
.who { display: flex; gap: 8px; align-items: center; min-width: 0; }
.who-text { min-width: 0; }
.who b, .who small { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.who b { display: block; color: #2c3e50; font-size: 12px; line-height: 1.2; }
.who small { display: block; color: #7b8896; font-size: 11px; line-height: 1.3; }
</style>
