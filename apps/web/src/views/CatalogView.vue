<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '@/api/http'
import ExampleSeal from '@/components/tour/ExampleSeal.vue'
import PinIcon from '@/components/PinIcon.vue'
import { useTour } from '@/tour/useTour'
import type { CatalogItem } from '@/api/types'
import { useSession } from '@/stores/session'
import { useNotify } from '@/composables/notify'
import Menu from 'primevue/menu'
import SplitButton from 'primevue/splitbutton'
import { useConfirm } from 'primevue/useconfirm'
import { fmtDayNum, fmtTime } from '@/composables/format'
import UserAvatar from '@/components/UserAvatar.vue'
import { useUserPhotos } from '@/components/admin/users/photos'
import { releaseDraftEdit } from '@/composables/useEditLock'
import NewFlowDialog from '@/components/NewFlowDialog.vue'
import StatusPill from '@/components/StatusPill.vue'
import DeleteFlowDialog from '@/components/DeleteFlowDialog.vue'
import PackageImportDialog from '@/components/PackageImportDialog.vue'
import BuildingFlowCard from '@/components/catalog/BuildingFlowCard.vue'
import CatalogTabs from '@/components/catalog/CatalogTabs.vue'
import CatalogViewToggle from '@/components/catalog/CatalogViewToggle.vue'
import DraftChip from '@/components/catalog/DraftChip.vue'
import FlowCard from '@/components/catalog/FlowCard.vue'
import FlowIcon from '@/components/flowIcon/FlowIcon.vue'
import { buildingText, countByTab, inTab, instancesText, isPublished, parseTab, type CatalogTab } from '@/components/catalog/catalogTabs'
import { useAreaAdmin } from '@/components/area/useAreaAdmin'
import { readCatalogView, writeCatalogView, type CatalogViewMode } from '@/composables/catalogView'
import { flowDocApi } from '@/api/flowDoc'
import DocCatalogPanel from '@/components/flowdoc/DocCatalogPanel.vue'
import { filterBySituation, parseSituation, type DocSituation } from '@/components/flowdoc/docCatalog'
import type { DocCounts, DocItem } from '@/components/flowdoc/types'

const route = useRoute()
const router = useRouter()
const session = useSession()
const notify = useNotify()
const catalog = ref<CatalogItem[]>([])
// Tour guiado (N30): o cartão do exemplo fica guardado à parte e só entra na lista enquanto o tour está em andamento
const exampleItem = ref<CatalogItem | null>(null)
const loading = ref(true)
const search = ref('')
const category = ref((route.query.category as string) || 'Todas')
const showArchived = computed({
  get: () => session.can('admin') && route.query.archived === '1',
  set: (value: boolean) => { void router.replace({ query: { ...route.query, archived: value ? '1' : undefined } }) },
})
const showNew = ref(false)
const showImport = ref(false)
// N37: o diálogo cria fluxo executável ou documentação de processo; o botão principal segue a aba aberta
const newType = ref<'flow' | 'doc'>('flow')
function openNew(type: 'flow' | 'doc') { newType.value = type; showNew.value = true }
// importar pacote é do designer; o pacote é só de fluxo executável
const canImport = computed(() => session.can('design'))
const newFlowItems = computed(() => [
  tab.value === 'doc'
    ? { label: 'Novo fluxo executável', icon: 'pi pi-plus', command: () => openNew('flow') }
    : { label: 'Nova documentação de processo', icon: 'pi pi-file-edit', command: () => openNew('doc') },
  ...(canImport.value ? [{ label: 'Importar pacote…', icon: 'pi pi-upload', command: () => { showImport.value = true } }] : []),
])
// fluxo nunca publicado e sem solicitações pode ser excluído (o servidor confirma as regras)
const deleting = ref<CatalogItem | null>(null)

// quem não edita fluxos (o mesmo teste do lápis) vê só os publicados: sem abas, sem contador, sem rascunhos
const canEdit = computed(() => session.can('design') || session.can('publish'))
// aba ativa na rota (?tab=construcao); ausente = Publicados. Trocar usa replace, como category e archived
// N37: a aba Documentação de processo é de todos os autenticados; Em construção segue só para quem edita fluxos
const tab = computed<CatalogTab>(() => {
  const parsed = parseTab(route.query.tab)
  return parsed === 'construcao' && !canEdit.value ? 'publicados' : parsed
})
function setTab(next: CatalogTab) {
  if (next === tab.value) return
  void router.replace({ query: { ...route.query, tab: next === 'publicados' ? undefined : next, sit: undefined } })
}

// ---------- N37: Documentação de processo ----------
const docItems = ref<DocItem[]>([])
const docCounts = ref<DocCounts>({ all: 0, current: 0, drafting: 0, in_review: 0, returned: 0, archived: 0 })
const docLoading = ref(true)
const docPinning = ref(new Set<string>())
const docUnarchiving = ref(new Set<string>())
const docSituation = computed<DocSituation>({
  get: () => parseSituation(route.query.sit),
  set: (value) => { void router.replace({ query: { ...route.query, sit: value === 'all' ? undefined : value } }) },
})
let docLoadId = 0
async function loadDocs() {
  const id = ++docLoadId
  docLoading.value = true
  try {
    const res = await flowDocApi.list({ area: category.value === 'Todas' ? undefined : category.value, q: search.value.trim() || undefined, archived: showArchived.value })
    if (id === docLoadId) { docItems.value = res.data; docCounts.value = res.meta.counts }
  } catch (e) {
    if (id === docLoadId) notify.error(e)
  } finally {
    if (id === docLoadId) docLoading.value = false
  }
}
const docShown = computed(() => filterBySituation(docItems.value, docSituation.value))
const docFiltered = computed(() => category.value !== 'Todas' || !!search.value.trim() || docSituation.value !== 'all')
async function toggleDocPin(d: DocItem, event: Event) {
  if (docPinning.value.has(d.key)) return
  const hadFocus = document.activeElement === event.currentTarget
  docPinning.value.add(d.key)
  const previous = d.pinned
  d.pinned = !previous
  try {
    await flowDocApi.pin(d.key, !previous)
    notify.success(previous ? 'Fixação removida.' : 'Fixado no topo.')
  } catch (e) { d.pinned = previous; notify.error(e) } finally {
    docPinning.value.delete(d.key)
    if (hadFocus) { await nextTick(); (document.querySelector(`[data-doc-key="${d.key}"] .flow-pin`) as HTMLElement | null)?.focus() }
  }
}
async function unarchiveDoc(d: DocItem) {
  if (docUnarchiving.value.has(d.key)) return
  docUnarchiving.value.add(d.key)
  try { await flowDocApi.unarchive(d.key); notify.success('Documento desarquivado.'); await loadDocs() } catch (e) { notify.error(e) } finally { docUnarchiving.value.delete(d.key) }
}
async function releaseDoc(d: DocItem) {
  try { await flowDocApi.releaseEdit(d.key); notify.success('Edição liberada. Outra pessoa já pode editar.'); await loadDocs() } catch (e) { notify.error(e) }
}
function clearDocFilters() { search.value = ''; category.value = 'Todas'; docSituation.value = 'all' }
let docTimer: ReturnType<typeof setTimeout> | undefined
watch([category, search, showArchived], () => { clearTimeout(docTimer); docTimer = setTimeout(loadDocs, 200) })
onBeforeUnmount(() => clearTimeout(docTimer))
// visualização em lista ou cartões: o cookie é lido na criação da tela, antes do primeiro desenho (sem piscar a lista)
const view = ref<CatalogViewMode>(readCatalogView())
function setView(mode: CatalogViewMode) {
  view.value = mode
  writeCatalogView(mode)
}

// área, busca e "mostrar arquivados" valem para as duas abas; os contadores das abas seguem esses filtros
const filtered = computed(() => items.value.filter((f) =>
  (canEdit.value || isPublished(f)) &&
  (!f.archived || showArchived.value) &&
  (category.value === 'Todas' || f.category === category.value) &&
  (!search.value || `${f.name} ${f.description ?? ''}`.toLowerCase().includes(search.value.toLowerCase())),
))
const counts = computed(() => countByTab(filtered.value, docCounts.value.all))
const shown = computed(() => filtered.value.filter((f) => inTab(f, tab.value)))
// "Fixados por você" só existe em Publicados
const pinned = computed(() => (tab.value === 'publicados' ? shown.value.filter((f) => f.pinned && !f.archived) : []))
const rest = computed(() => shown.value.filter((f) => !f.archived && !(tab.value === 'publicados' && f.pinned)))
const archivedRows = computed(() => shown.value.filter((f) => f.archived))
// blocos da lista: sem fixados nem arquivados não há títulos de grupo
const sections = computed(() => {
  const out: { key: string; icon: string; label: string; items: CatalogItem[] }[] = []
  if (pinned.value.length) out.push({ key: 'pinned', icon: 'pin', label: 'Fixados por você', items: pinned.value })
  if (rest.value.length) out.push({ key: 'rest', icon: 'pi pi-list', label: 'Todos os fluxos', items: rest.value })
  if (archivedRows.value.length) out.push({ key: 'archived', icon: 'pi pi-inbox', label: 'Arquivados', items: archivedRows.value })
  return out
})
const grouped = computed(() => pinned.value.length > 0 || archivedRows.value.length > 0)
// lista plana (a ordem dos blocos) e o título que abre cada bloco: um único v-for mantém os elementos ao fixar, e o foco com eles
const ordered = computed(() => sections.value.flatMap((s) => s.items))
const groupStart = computed(() => {
  const starts = new Map<string, { icon: string; label: string }>()
  if (grouped.value) for (const s of sections.value) starts.set(s.items[0].key, { icon: s.icon, label: s.label })
  return starts
})
const pinning = ref(new Set<string>())
const unarchiving = ref(new Set<string>())
const panel = ref<HTMLElement | null>(null)

async function focusPin(key: string, previous: Element | null) {
  await nextTick()
  // A pessoa pode ter usado Tab enquanto a chamada estava pendente: não roube o foco nesse caso.
  if (document.activeElement !== previous && document.activeElement !== document.body) return
  const button = Array.from(panel.value?.querySelectorAll<HTMLButtonElement>('.flow-pin') ?? []).find((el) => el.dataset.flowKey === key)
  button?.focus()
}
async function togglePin(f: CatalogItem, event: Event) {
  if (pinning.value.has(f.key)) return
  const previous = f.pinned
  const button = event.currentTarget as HTMLButtonElement
  const hadFocus = document.activeElement === button
  pinning.value.add(f.key)
  f.pinned = !previous
  if (hadFocus) void focusPin(f.key, button)
  try {
    await api(`/flows/${f.key}/pin`, { method: previous ? 'DELETE' : 'PUT' })
    notify.success(previous ? 'Fixação removida.' : 'Fixado no topo.')
  } catch (e) {
    const current = items.value.find((item) => item.key === f.key)
    if (current) current.pinned = previous
    notify.error(e)
    if (hadFocus) void focusPin(f.key, button)
  } finally { pinning.value.delete(f.key) }
}
async function unarchive(f: CatalogItem, event?: Event) {
  if (unarchiving.value.has(f.key)) return
  const button = event?.currentTarget as HTMLButtonElement | undefined
  const hadFocus = !!button && document.activeElement === button
  unarchiving.value.add(f.key)
  try {
    await api(`/flows/${f.key}/unarchive`, { method: 'POST' })
    notify.success('Fluxo desarquivado.')
    await load()
    if (hadFocus) await focusPin(f.key, button ?? null)
  } catch (e) { notify.error(e) } finally { unarchiving.value.delete(f.key) }
}

let loadId = 0
const tour = useTour()
const areaAdmin = useAreaAdmin()
const items = computed<CatalogItem[]>(() => {
  const ex = tour.exampleVisible ? exampleItem.value : null
  return ex ? [ex, ...catalog.value.filter((f) => f.key !== ex.key)] : catalog.value
})
async function tourExampleItem(): Promise<CatalogItem | null> {
  const ex = tour.example
  if (!ex || ex.status !== 'ready' || !ex.flowKey) return null
  try {
    const res = await api<{ flow: CatalogItem }>(`/flows/${ex.flowKey}`)
    return { ...res.flow, category: 'Compras', tourExample: true, canStart: true, pinned: false, archived: null }
  } catch { return null }
}
async function load() {
  const id = ++loadId
  loading.value = true
  try {
    const result = await api<{ data: CatalogItem[] }>('/catalog/processes', showArchived.value ? { query: { includeArchived: 1 } } : undefined)
    // Tour guiado (N30): o exemplo da pessoa não vem do catálogo; entra aqui, marcado, para o passo "Inicie a Homologação"
    const example = await tourExampleItem()
    if (id === loadId) { catalog.value = result.data; exampleItem.value = example }
  } catch (e) {
    if (id === loadId) notify.error(e)
  } finally {
    if (id === loadId) loading.value = false
  }
}

// M08: rascunhos de abertura do próprio usuário (a API só devolve os que ele pode abrir e que não expiraram)
const confirm = useConfirm()
const startDrafts = computed(() => items.value.filter((f) => !f.archived && f.startDraft && f.canStart !== false))
const discarding = ref<string | null>(null)
function draftWhen(iso: string) {
  const d = new Date(iso)
  const startOfDay = (x: Date) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime()
  const diff = Math.round((startOfDay(new Date()) - startOfDay(d)) / 86400000)
  const day = diff === 0 ? 'hoje' : diff === 1 ? 'ontem' : `em ${d.toLocaleDateString('pt-BR')}`
  return `${day} às ${fmtTime(iso)}`
}
function draftDaysLeft(iso: string) {
  const days = Math.max(0, 30 - Math.floor((Date.now() - new Date(iso).getTime()) / 86400000))
  return days === 1 ? '1 dia' : `${days} dias`
}
function discardStartDraft(f: CatalogItem) {
  confirm.require({
    header: 'Descartar rascunho?',
    message: `O rascunho da solicitação de ${f.name} será apagado.`,
    acceptLabel: 'Descartar',
    rejectLabel: 'Manter',
    acceptClass: 'p-button-danger',
    accept: async () => {
      discarding.value = f.key
      try {
        await api(`/flows/${f.key}/start-draft`, { method: 'DELETE' })
        catalog.value = catalog.value.map((i) => (i.key === f.key ? { ...i, startDraft: null } : i))
        notify.success('Rascunho descartado.')
      } catch (e) { notify.error(e) } finally { discarding.value = null }
    },
  })
}

watch(() => route.query.category, (c) => { category.value = (c as string) || 'Todas' })
watch(category, (c) => { if ((route.query.category || 'Todas') !== c) router.replace({ query: { ...route.query, category: c === 'Todas' ? undefined : c } }) })
watch(showArchived, load)
// excluir ou renomear uma área move os fluxos: a lista é lida de novo, sem recarregar a tela
watch(() => areaAdmin.change.seq, () => { void load() })
// Tour guiado: o exemplo da pessoa entra (ou sai) da lista quando é criado ou removido
watch(() => [tour.example?.status, tour.example?.flowKey], () => { void load() })
// o exemplo é um publicado: quando o tour o mostra, a aba Publicados precisa estar ativa para o passo encontrar o alvo
watch(() => tour.exampleVisible, (visible) => { if (visible && tab.value !== 'publicados') setTab('publicados') }, { immediate: true })
onMounted(() => { void load(); void loadDocs() })

// abaixo de 1280 px a coluna Área e a coluna Em edição por somem (viram linhas dentro da célula) e as ações se agrupam
const wideQuery = typeof window.matchMedia === 'function' ? window.matchMedia('(min-width: 1280px)') : null
const wide = ref(wideQuery?.matches ?? true)
const onWide = (e: MediaQueryListEvent) => (wide.value = e.matches)
wideQuery?.addEventListener('change', onWide)
onBeforeUnmount(() => wideQuery?.removeEventListener('change', onWide))
const colCount = computed(() => (tab.value === 'publicados' ? (wide.value ? 5 : 4) : (wide.value ? 6 : 4)))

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
    ...(f.archived && session.can('admin') ? [{ label: 'Desarquivar', command: () => { void unarchive(f) } }] : []),
  ]
  moreMenu.value?.toggle(event)
}

const canDelete = (f: CatalogItem) => session.can('design') && !f.publishedVersion && !f.instances
</script>

<template>
  <div class="tm-crumbs"><span>Início</span><span class="sep">›</span><strong style="color:#36495c">Catálogo de fluxos</strong></div>
  <div class="tm-heading">
    <div>
      <h1>Processos de negócio</h1>
      <p class="tm-subtitle">
        {{
          tab === 'doc'
            ? 'Desenho e documentação oficial dos processos de trabalho: objetivo, dono, diagrama e detalhamento de cada elemento.'
            : 'Encontre um fluxo para iniciar uma solicitação, acompanhar as que estão em andamento ou consultar respostas.'
        }}
      </p>
    </div>
    <div v-if="session.can('design')" class="tm-actions">
      <!-- na aba Documentação o botão principal cria documentação; a seta oferece o outro tipo -->
      <SplitButton
        class="new-flow-split"
        :label="tab === 'doc' ? 'Nova documentação' : 'Novo fluxo'"
        icon="pi pi-plus"
        :model="newFlowItems"
        :button-props="{ type: 'button' }"
        :menu-button-props="{ 'aria-label': tab === 'doc' ? 'Mais opções para nova documentação' : 'Mais opções para novo fluxo' }"
        @click="openNew(tab === 'doc' ? 'doc' : 'flow')"
      />
    </div>
  </div>

  <section v-if="startDrafts.length && tab !== 'doc'" class="draft-cards" aria-label="Solicitações começadas">
    <div v-for="f in startDrafts" :key="f.key" class="draft-card">
      <i class="pi pi-pencil draft-icon" aria-hidden="true" />
      <div class="draft-text">
        <strong>Você começou uma solicitação de {{ f.name }}</strong>
        <div class="tm-hint">Salva {{ draftWhen(f.startDraft!.savedAt) }} · apagada em {{ draftDaysLeft(f.startDraft!.savedAt) }} se não for enviada</div>
      </div>
      <button class="tm-btn small ghost" type="button" :disabled="discarding === f.key" @click="discardStartDraft(f)"><i class="pi pi-trash" /> Descartar</button>
      <RouterLink class="tm-btn small primary" :to="{ name: 'flow-start', params: { flowKey: f.key } }"><i class="pi pi-play" /> Continuar</RouterLink>
    </div>
  </section>

  <p v-if="category === 'Outros'" class="tm-note area-other" role="note"><i class="pi pi-info-circle" aria-hidden="true" /><span><b>Outros</b> reúne fluxos e documentos sem área. Ele não aparece no menu, mas os itens continuam em Todas e dá para escolher uma área no editor.</span></p>
  <CatalogTabs :model-value="tab" :counts="counts" :can-edit="canEdit" @update:model-value="setTab" />

  <div id="catalog-panel" ref="panel" role="tabpanel" :aria-labelledby="`catalog-tab-${tab}`">
    <div class="tm-toolbar" :class="{ solo: view === 'cartoes' }">
      <div class="tm-toolbar-left">
        <select v-model="category" class="tm-select" aria-label="Filtrar por área">
          <option>Todas</option>
          <option v-for="c in session.meta?.categories" :key="c">{{ c }}</option>
        </select>
        <span class="tm-muted" style="font-size:12px">{{ tab === 'doc' ? `${docShown.length} documento(s)` : `${shown.length} fluxo(s)` }}</span>
        <label v-if="session.can('admin')" class="show-archived" for="catalog-archived"><input id="catalog-archived" v-model="showArchived" type="checkbox" /> Mostrar arquivados</label>
      </div>
      <div class="tm-toolbar-left">
        <input v-model="search" class="tm-input" placeholder="Buscar processo..." aria-label="Buscar processo" />
        <CatalogViewToggle :model-value="view" @update:model-value="setView" />
      </div>
    </div>

    <!-- N37: Documentação de processo (lista e cartões próprios; nunca Iniciar, Acompanhar nem Respostas) -->
    <DocCatalogPanel
      v-if="tab === 'doc'"
      v-model:situation="docSituation"
      :items="docItems" :counts="docCounts" :loading="docLoading" :view="view" :can-create="session.can('design')" :can-unarchive="session.can('admin')"
      :filtered="docFiltered" :pinning="docPinning" :unarchiving="docUnarchiving"
      @pin="toggleDocPin" @unarchive="unarchiveDoc" @release="releaseDoc" @create="openNew('doc')" @clear="clearDocFilters"
    />

    <!-- visualização em lista -->
    <div v-else-if="view === 'lista'" class="tm-table-wrap">
      <table class="tm-table catalog-table" :class="{ wide }">
        <colgroup v-if="tab === 'publicados' && wide"><col><col style="width:110px"><col style="width:230px"><col style="width:120px"><col :style="{ width: showArchived ? '390px' : '356px' }"></colgroup>
        <colgroup v-else-if="tab === 'publicados'"><col><col style="width:210px"><col style="width:100px"><col :style="{ width: showArchived ? '260px' : '196px' }"></colgroup>
        <colgroup v-else-if="wide"><col><col style="width:100px"><col style="width:150px"><col style="width:160px"><col style="width:110px"><col style="width:260px"></colgroup>
        <colgroup v-else><col><col style="width:210px"><col style="width:100px"><col style="width:260px"></colgroup>
        <thead>
          <tr v-if="tab === 'publicados' && wide"><th>Fluxo</th><th>Área</th><th>Versão em uso</th><th>Atualizado</th><th>Ações</th></tr>
          <tr v-else-if="tab === 'publicados'"><th>Fluxo</th><th>Versão em uso</th><th>Atualizado</th><th>Ações</th></tr>
          <tr v-else-if="wide"><th>Fluxo</th><th>Área</th><th>Situação</th><th>Em edição por</th><th>Atualizado</th><th>Ações</th></tr>
          <tr v-else><th>Fluxo</th><th>Situação</th><th>Atualizado</th><th>Ações</th></tr>
        </thead>
        <tbody>
          <tr v-if="loading"><td :colspan="colCount" class="tm-empty">Carregando...</td></tr>
          <tr v-else-if="!shown.length"><td :colspan="colCount"><div class="tm-empty"><strong>{{ tab === 'construcao' ? 'Nenhum fluxo em construção' : 'Nenhum fluxo encontrado' }}</strong>{{ tab === 'construcao' ? 'Os fluxos novos e as novas versões em edição aparecem aqui.' : 'Crie um novo fluxo ou ajuste os filtros.' }}</div></td></tr>
          <template v-for="f in ordered" :key="f.key">
            <tr v-if="groupStart.get(f.key)" class="flow-group"><th scope="colgroup" :colspan="colCount"><PinIcon v-if="groupStart.get(f.key)!.icon === 'pin'" /><i v-else :class="groupStart.get(f.key)!.icon" aria-hidden="true" /> {{ groupStart.get(f.key)!.label }}</th></tr>
            <tr :class="{ 'flow-archived': f.archived }" :data-flow-key="f.key">
              <td>
                <div class="tm-flow-cell">
                  <template v-if="tab === 'publicados'">
                    <button v-if="!f.archived && !f.tourExample" class="flow-pin" :class="{ pinned: f.pinned }" type="button" :data-flow-key="f.key" :aria-pressed="!!f.pinned" :aria-label="f.pinned ? `Desafixar ${f.name} do topo` : `Fixar ${f.name} no topo`" :aria-disabled="pinning.has(f.key)" v-tooltip="f.pinned ? 'Desafixar do topo' : 'Fixar no topo'" @click="togglePin(f, $event)"><PinIcon /></button>
                    <span v-else class="flow-pin-spacer" aria-hidden="true" />
                  </template>
                  <div class="tm-flow-icon"><FlowIcon :icon="f.icon" /></div>
                  <div class="flow-text">
                    <div class="tm-flow-title ell" :title="f.name">{{ f.name }} <ExampleSeal v-if="f.tourExample" /></div>
                    <div v-if="tab === 'publicados'" class="tm-flow-sub ell">{{ wide ? '' : `${f.category} · ` }}{{ f.description || instancesText(f) }}</div>
                    <div v-else class="tm-flow-sub ell">{{ wide ? '' : `${f.category} · ` }}{{ buildingText(f) }}</div>
                  </div>
                </div>
              </td>
              <td v-if="wide" class="ell">{{ f.category }}</td>

              <!-- Publicados: versão em uso; chip tracejado quando há nova versão em edição -->
              <td v-if="tab === 'publicados'">
                <div class="stack">
                  <div class="line">
                    <span class="tm-muted" style="font-size:11px">v{{ f.publishedVersion?.version ?? f.latestVersion?.version ?? 1 }}</span>
                    <span v-if="f.archived" class="tm-pill neutral"><i class="pi pi-inbox" aria-hidden="true" /> Arquivado</span>
                    <StatusPill v-else kind="version" :status="f.publishedVersion ? 'published' : 'draft'" />
                    <span v-if="!f.archived && f.publishedVersion && !f.publishedVersion.deployed" class="tm-pill amber" v-tooltip="'Aguardando confirmação do engine'">Implantando</span>
                  </div>
                  <DraftChip v-if="canEdit && f.hasDraft && f.publishedVersion && !f.archived" :version="f.draftVersion" @open="setTab('construcao')" />
                </div>
              </td>

              <!-- Em construção: situação do rascunho -->
              <td v-else>
                <div class="stack">
                  <div class="line">
                    <span v-if="f.archived" class="tm-pill neutral"><i class="pi pi-inbox" aria-hidden="true" /> Arquivado</span>
                    <span v-else class="tm-pill amber">● v{{ f.draftVersion ?? f.latestVersion?.version ?? 1 }} rascunho</span>
                  </div>
                  <span class="tm-muted" style="font-size:11px">{{ f.publishedVersion ? `Em uso: v${f.publishedVersion.version} publicada` : 'Nunca publicado' }}</span>
                  <div v-if="!wide && f.draftEditor" class="line">
                    <span class="tm-pill editor-pill" :class="f.draftEditor.mine ? 'brand' : 'amber'" :title="`Em edição por ${f.draftEditor.mine ? 'você' : f.draftEditor.name}`"><i class="pi pi-lock" aria-hidden="true" /><span class="ell">Em edição por {{ f.draftEditor.mine ? 'você' : f.draftEditor.name }}</span></span>
                    <button v-if="f.draftEditor.mine" class="tm-link-btn release" :disabled="releasing === f.key" :aria-label="`Liberar a edição de ${f.name}`" @click="releaseEdit(f)">Liberar</button>
                  </div>
                </div>
              </td>
              <td v-if="tab === 'construcao' && wide">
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
                  <button v-if="f.archived && session.can('admin')" class="tm-btn small" type="button" :disabled="unarchiving.has(f.key)" @click="unarchive(f, $event)"><i :class="unarchiving.has(f.key) ? 'pi pi-spinner pi-spin' : 'pi pi-undo'" aria-hidden="true" /> Desarquivar</button>
                  <template v-if="tab === 'publicados'">
                    <RouterLink v-if="!f.archived && f.canStart" class="tm-btn small primary" :data-tour="f.tourExample ? 'catalogo-exemplo-iniciar' : undefined" :to="{ name: 'flow-start', params: { flowKey: f.key } }"><i class="pi pi-play" /> {{ f.startDraft ? 'Continuar' : 'Iniciar' }}</RouterLink>
                    <template v-if="wide">
                      <RouterLink v-if="f.publishedVersion" class="tm-btn small" :to="{ name: 'monitor', query: { flow: f.key } }">Acompanhar</RouterLink>
                      <RouterLink v-if="f.publishedVersion" class="tm-btn small" :to="{ name: 'flow-results', params: { flowKey: f.key } }">Respostas</RouterLink>
                    </template>
                    <button v-else-if="f.publishedVersion" class="tm-btn small icon" aria-label="Mais ações" aria-haspopup="true" v-tooltip.top="'Mais ações'" @click="openMore($event, f)"><i class="pi pi-ellipsis-h" aria-hidden="true" /></button>
                    <RouterLink v-if="canEdit" class="tm-btn small icon" :data-tour="f.tourExample ? 'catalogo-exemplo-abrir' : undefined" :to="{ name: 'flow-editor', params: { flowKey: f.key } }" v-tooltip.top="'Editar fluxo'" aria-label="Editar fluxo"><i class="pi pi-pencil" /></RouterLink>
                  </template>
                  <template v-else>
                    <RouterLink v-if="!f.archived && canEdit" class="tm-btn small" :to="{ name: 'flow-editor', params: { flowKey: f.key } }"><i class="pi pi-pencil" /> Continuar editando</RouterLink>
                    <button v-if="canDelete(f)" class="tm-btn small icon danger" v-tooltip.top="'Excluir fluxo em rascunho'" :aria-label="`Excluir fluxo ${f.name}`" @click="deleting = f"><i class="pi pi-trash" /></button>
                  </template>
                </div>
              </td>
            </tr>
          </template>
        </tbody>
      </table>
    </div>

    <!-- visualização em cartões -->
    <template v-else>
      <p v-if="loading" class="tm-empty cards-empty">Carregando...</p>
      <div v-else-if="!shown.length" class="tm-empty cards-empty"><strong>{{ tab === 'construcao' ? 'Nenhum fluxo em construção' : 'Nenhum fluxo encontrado' }}</strong>{{ tab === 'construcao' ? 'Os fluxos novos e as novas versões em edição aparecem aqui.' : 'Crie um novo fluxo ou ajuste os filtros.' }}</div>
      <div v-else-if="tab === 'publicados'" class="cards3">
        <template v-for="f in ordered" :key="f.key">
          <h2 v-if="groupStart.get(f.key)" class="cards-group"><PinIcon v-if="groupStart.get(f.key)!.icon === 'pin'" /><i v-else :class="groupStart.get(f.key)!.icon" aria-hidden="true" /> {{ groupStart.get(f.key)!.label }}</h2>
          <FlowCard :flow="f" :pinning="pinning.has(f.key)" :unarchiving="unarchiving.has(f.key)" @pin="togglePin(f, $event)" @unarchive="unarchive(f, $event)" @open-building="setTab('construcao')" />
        </template>
      </div>
      <div v-else class="x-card draft hatch">
        <div class="dlist3">
          <template v-for="f in ordered" :key="f.key">
            <h2 v-if="groupStart.get(f.key)" class="cards-group"><i :class="groupStart.get(f.key)!.icon" aria-hidden="true" /> {{ groupStart.get(f.key)!.label }}</h2>
            <BuildingFlowCard v-if="!f.archived" :flow="f" :photo="editorPhoto(f)" :releasing="releasing === f.key" @release="releaseEdit(f)" @remove="deleting = f" />
            <FlowCard v-else :flow="f" :unarchiving="unarchiving.has(f.key)" @unarchive="unarchive(f, $event)" />
          </template>
        </div>
      </div>
    </template>
  </div>
  <Menu ref="moreMenu" :model="moreItems" popup />
  <div v-if="tab !== 'doc'" class="tm-note">
    <i class="pi pi-info-circle" />
    <span><strong>Como funciona:</strong> um fluxo organiza as etapas; cada etapa humana tem seu próprio formulário. Ao criar um novo fluxo, a primeira etapa e o formulário já aparecem associados no editor. Use <b>Iniciar</b> para abrir uma solicitação.</span>
  </div>

  <NewFlowDialog v-model:visible="showNew" :initial-type="newType" :area="category !== 'Todas' ? category : null" @created-doc="loadDocs" />
  <PackageImportDialog v-model:visible="showImport" @imported="load" />
  <DeleteFlowDialog v-if="deleting" :flow="deleting" mode="flow" @close="deleting = null" @deleted="() => { deleting = null; load() }" />
</template>

<style scoped>
/* SplitButton com o visual do botão primário do app: seta com borda clara à esquerda, cantos só nas pontas */
.new-flow-split :deep(.p-splitbutton-button),
.new-flow-split :deep(.p-splitbutton-dropdown) {
  height: 36px; border: 1px solid var(--brand); background: var(--brand); color: var(--on-brand);
  font-size: 12px; font-weight: 650; box-shadow: 0 3px 8px var(--brand-shadow); gap: 8px;
}
.new-flow-split :deep(.p-splitbutton-button) { border-radius: 8px 0 0 8px; padding: 0 14px; }
.new-flow-split :deep(.p-splitbutton-dropdown) { border-radius: 0 8px 8px 0; width: 32px; padding: 0; border-left-color: rgb(255 255 255 / 0.45); }
.new-flow-split :deep(.p-splitbutton-button:hover),
.new-flow-split :deep(.p-splitbutton-dropdown:hover) { background: var(--brand-hover); border-color: var(--brand-hover); border-left-color: rgb(255 255 255 / 0.45); }

.draft-cards { display: grid; gap: 8px; margin: 0 0 14px; }
.draft-card { display: flex; align-items: center; gap: 12px; padding: 12px 14px; border: 1px solid var(--line); border-left: 3px solid var(--accent, #0e7490); border-radius: 8px; background: #fff; }
.draft-icon { color: var(--accent, #0e7490); }
.draft-text { flex: 1; min-width: 0; }
@media (max-width: 700px) { .draft-card { flex-wrap: wrap; } }
/* em cartões a barra de filtros vira um cartão próprio, com o raio completo */
.tm-toolbar { margin-top: 0; }
.tm-toolbar.solo { border-radius: 11px; }
.tm-toolbar-left { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
.catalog-table { table-layout: fixed; width: 100%; min-width: 0; }
/* nenhuma célula invade a vizinha: o que não cabe quebra (versão) ou corta com reticências (nomes) */
.catalog-table td { overflow: hidden; }
.catalog-table:not(.wide) { min-width: 760px; }
/* discreto: o tachinha em cinza claro (3:1), sem fundo; só ganha cor ao passar o mouse na linha, ao focar ou quando o fluxo está fixado */
.flow-pin { width: 28px; height: 28px; flex: 0 0 28px; display: inline-flex; align-items: center; justify-content: center; border: 0; border-radius: 7px; background: transparent; color: var(--muted-2, #8b98a7); cursor: pointer; }
.flow-pin .pin-ico { width: 15px; height: 15px; vertical-align: 0; }
.catalog-table tr:hover .flow-pin:not(.pinned) { color: #6b7a8a; }
/* o tachinha de quem não está fixado só aparece ao passar o mouse na linha ou ao focar; em tela de toque fica sempre visível */
.flow-pin:not(.pinned) { opacity: 0; }
.catalog-table tr:hover .flow-pin:not(.pinned), .flow-pin:not(.pinned):hover, .flow-pin:not(.pinned):focus-visible { opacity: 1; }
@media (hover: none) { .flow-pin:not(.pinned) { opacity: 1; } }
.flow-pin.pinned { color: color-mix(in srgb, var(--brand-text) 78%, #fff); }
.flow-pin:hover, .flow-pin:focus-visible { background: var(--brand-soft); color: var(--brand-text); }
.flow-pin:focus-visible, .show-archived input:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 2px; }
.flow-pin[aria-disabled="true"] { cursor: progress; }
.catalog-table .flow-group th { background: #f4f7f9; color: #43566a; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; }
.catalog-table .flow-group i, .catalog-table .flow-group .pin-ico { margin-right: 5px; font-size: 12px; color: #43566a; }
.catalog-table .flow-group .pin-ico { width: 14px; height: 14px; }
.flow-pin-spacer { width: 28px; flex: 0 0 28px; }
.catalog-table .flow-archived td { background: #fafbfc; }
.flow-archived .tm-flow-icon, .flow-archived .tm-flow-title { opacity: .72; }
.show-archived { display: inline-flex; align-items: center; gap: 8px; font-size: 12px; cursor: pointer; }
.show-archived input { accent-color: var(--brand); }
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
.acts > * { flex-shrink: 0; }
.acts { display: flex; gap: 6px; align-items: center; flex-wrap: nowrap; white-space: nowrap; }
.who { display: flex; gap: 8px; align-items: center; min-width: 0; }
.who-text { min-width: 0; }
.who b, .who small { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.who b { display: block; color: #2c3e50; font-size: 12px; line-height: 1.2; }
.who small { display: block; color: #7b8896; font-size: 11px; line-height: 1.3; }

/* visualização em cartões: grade de 3 colunas (~1176 px), 1 coluna abaixo de 700 px, 16px abaixo da barra de filtros */
.cards3 { display: grid; grid-template-columns: repeat(auto-fill, minmax(340px, 1fr)); gap: 14px; margin-top: 16px; }
.cards-group { grid-column: 1 / -1; display: flex; align-items: center; gap: 6px; margin: 0 0 10px; color: #43566a; font-size: 11px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; }
.cards-group i, .cards-group .pin-ico { font-size: 12px; width: 14px; height: 14px; }
.cards-empty { margin-top: 16px; padding: 28px; border: 1px solid var(--line); border-radius: 11px; background: #fff; }
/* Em construção: contêiner tracejado com fundo listrado, como no protótipo */
.x-card.draft { margin-top: 16px; padding: 14px; border: 1.5px dashed #e3c48e; border-radius: 11px; }
.hatch { background: repeating-linear-gradient(135deg, rgb(168 101 19 / .06) 0 8px, transparent 8px 16px), var(--amber-soft); }
.dlist3 { display: grid; grid-template-columns: repeat(auto-fill, minmax(340px, 1fr)); gap: 12px; }
@media (max-width: 700px) { .cards3, .dlist3 { grid-template-columns: 1fr; } }
</style>
