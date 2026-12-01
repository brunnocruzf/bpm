<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '@/api/http'
import ExampleSeal from '@/components/tour/ExampleSeal.vue'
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
// importar pacote é do designer; quem não pode vê só o "Novo fluxo", sem a seta
const canImport = computed(() => session.can('design'))
const newFlowItems = [{ label: 'Importar pacote…', icon: 'pi pi-upload', command: () => { showImport.value = true } }]
// fluxo nunca publicado e sem solicitações pode ser excluído (o servidor confirma as regras)
const deleting = ref<CatalogItem | null>(null)

const filtered = computed(() => items.value.filter((f) =>
  (!f.archived || showArchived.value) &&
  (category.value === 'Todas' || f.category === category.value) &&
  (!search.value || `${f.name} ${f.description ?? ''}`.toLowerCase().includes(search.value.toLowerCase())),
))
const pinned = computed(() => filtered.value.filter((f) => f.pinned && !f.archived))
const rest = computed(() => filtered.value.filter((f) => !f.pinned && !f.archived))
const archivedRows = computed(() => filtered.value.filter((f) => f.archived))
const ordered = computed(() => [...pinned.value, ...rest.value, ...archivedRows.value])
// linha de grupo antes do primeiro item de cada bloco; sem fixados nem arquivados a lista fica sem grupos
const groupStart = computed(() => {
  const starts = new Map<string, { icon: string; label: string }>()
  if (!pinned.value.length && !archivedRows.value.length) return starts
  if (pinned.value.length) starts.set(pinned.value[0].key, { icon: 'pi pi-thumbtack', label: 'Fixados por você' })
  if (rest.value.length) starts.set(rest.value[0].key, { icon: 'pi pi-list', label: 'Todos os fluxos' })
  if (archivedRows.value.length) starts.set(archivedRows.value[0].key, { icon: 'pi pi-inbox', label: 'Arquivados' })
  return starts
})
const pinning = ref(new Set<string>())
const unarchiving = ref(new Set<string>())
const table = ref<HTMLTableElement | null>(null)

async function focusPin(key: string, previous: Element | null) {
  await nextTick()
  // A pessoa pode ter usado Tab enquanto a chamada estava pendente: não roube o foco nesse caso.
  if (document.activeElement !== previous && document.activeElement !== document.body) return
  const button = Array.from(table.value?.querySelectorAll<HTMLButtonElement>('.flow-pin') ?? []).find((el) => el.dataset.flowKey === key)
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
// Tour guiado: o exemplo da pessoa entra (ou sai) da lista quando é criado ou removido
watch(() => [tour.example?.status, tour.example?.flowKey], () => { void load() })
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
    ...(f.archived && session.can('admin') ? [{ label: 'Desarquivar', command: () => { void unarchive(f) } }] : []),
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
    <div v-if="session.can('design')" class="tm-actions">
      <SplitButton
        v-if="canImport"
        class="new-flow-split"
        label="Novo fluxo"
        icon="pi pi-plus"
        :model="newFlowItems"
        :button-props="{ type: 'button' }"
        :menu-button-props="{ 'aria-label': 'Mais opções para novo fluxo' }"
        @click="showNew = true"
      />
      <button v-else class="tm-btn primary" @click="showNew = true"><i class="pi pi-plus" /> Novo fluxo</button>
    </div>
  </div>

  <section v-if="startDrafts.length" class="draft-cards" aria-label="Solicitações começadas">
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

  <div class="tm-toolbar">
    <div class="tm-toolbar-left">
      <select v-model="category" class="tm-select" aria-label="Filtrar por área">
        <option>Todas</option>
        <option v-for="c in session.meta?.categories" :key="c">{{ c }}</option>
      </select>
      <span class="tm-muted" style="font-size:12px">{{ filtered.length }} fluxo(s)</span>
      <label v-if="session.can('admin')" class="show-archived" for="catalog-archived"><input id="catalog-archived" v-model="showArchived" type="checkbox" /> Mostrar arquivados</label>
    </div>
    <input v-model="search" class="tm-input" placeholder="Buscar processo..." aria-label="Buscar processo" />
  </div>
  <div class="tm-table-wrap">
    <table ref="table" class="tm-table catalog-table" :class="{ wide }">
      <colgroup v-if="wide"><col><col style="width:90px"><col style="width:140px"><col style="width:160px"><col style="width:100px"><col :style="{ width: showArchived ? '370px' : '330px' }"></colgroup>
      <colgroup v-else><col><col style="width:200px"><col style="width:100px"><col :style="{ width: showArchived ? '240px' : '152px' }"></colgroup>
      <thead>
        <tr v-if="wide"><th>Fluxo</th><th>Área</th><th>Versão / estado</th><th>Em edição por</th><th>Atualizado</th><th>Ações</th></tr>
        <tr v-else><th>Fluxo</th><th>Versão / estado</th><th>Atualizado</th><th>Ações</th></tr>
      </thead>
      <tbody>
        <tr v-if="loading"><td :colspan="wide ? 6 : 4" class="tm-empty">Carregando...</td></tr>
        <tr v-else-if="!filtered.length"><td :colspan="wide ? 6 : 4"><div class="tm-empty"><strong>Nenhum fluxo encontrado</strong>Crie um novo fluxo ou ajuste os filtros.</div></td></tr>
        <template v-for="f in ordered" :key="f.key">
        <tr v-if="groupStart.get(f.key)" class="flow-group"><th scope="colgroup" :colspan="wide ? 6 : 4"><i :class="groupStart.get(f.key)!.icon" aria-hidden="true" /> {{ groupStart.get(f.key)!.label }}</th></tr>
        <tr :class="{ 'flow-archived': f.archived }" :data-flow-key="f.key">
          <td>
            <div class="tm-flow-cell">
              <button v-if="!f.archived && !f.tourExample" class="flow-pin" :class="{ pinned: f.pinned }" type="button" :data-flow-key="f.key" :aria-pressed="!!f.pinned" :aria-label="f.pinned ? `Desafixar ${f.name} do topo` : `Fixar ${f.name} no topo`" :aria-disabled="pinning.has(f.key)" v-tooltip="f.pinned ? 'Desafixar do topo' : 'Fixar no topo'" @click="togglePin(f, $event)"><i class="pi pi-thumbtack" aria-hidden="true" /></button>
              <span v-else class="flow-pin-spacer" aria-hidden="true" />
              <div class="tm-flow-icon"><i class="pi pi-sitemap" /></div>
              <div class="flow-text">
                <div class="tm-flow-title ell" :title="f.name">{{ f.name }} <ExampleSeal v-if="f.tourExample" /></div>
                <div class="tm-flow-sub ell">{{ wide ? '' : `${f.category} · ` }}{{ f.description || instancesText(f) }}</div>
              </div>
            </div>
          </td>
          <td v-if="wide" class="ell">{{ f.category }}</td>
          <td>
            <div class="stack">
              <div class="line">
                <span class="tm-muted" style="font-size:11px">v{{ versionStatus(f).version }}</span>
                <span v-if="f.archived" class="tm-pill neutral"><i class="pi pi-inbox" aria-hidden="true" /> Arquivado</span>
                <StatusPill v-else kind="version" :status="versionStatus(f).status" />
                <span v-if="!f.archived && versionStatus(f).status === 'published' && !versionStatus(f).deployed" class="tm-pill amber" v-tooltip="'Aguardando confirmação do engine'">Implantando</span>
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
              <button v-if="f.archived && session.can('admin')" class="tm-btn small" type="button" :disabled="unarchiving.has(f.key)" @click="unarchive(f, $event)"><i :class="unarchiving.has(f.key) ? 'pi pi-spinner pi-spin' : 'pi pi-undo'" aria-hidden="true" /> Desarquivar</button>
              <RouterLink v-else-if="!f.archived && f.canStart" class="tm-btn small primary" :data-tour="f.tourExample ? 'catalogo-exemplo-iniciar' : undefined" :to="{ name: 'flow-start', params: { flowKey: f.key } }"><i class="pi pi-play" /> {{ f.startDraft ? 'Continuar' : 'Iniciar' }}</RouterLink>
              <template v-if="wide">
                <RouterLink v-if="f.publishedVersion" class="tm-btn small" :to="{ name: 'monitor', query: { flow: f.key } }">Acompanhar</RouterLink>
                <RouterLink v-if="f.publishedVersion" class="tm-btn small" :to="{ name: 'flow-results', params: { flowKey: f.key } }">Respostas</RouterLink>
              </template>
              <button v-else-if="f.publishedVersion" class="tm-btn small icon" aria-label="Mais ações" aria-haspopup="true" v-tooltip.top="'Mais ações'" @click="openMore($event, f)"><i class="pi pi-ellipsis-h" aria-hidden="true" /></button>
              <RouterLink v-if="session.can('design') || session.can('publish')" class="tm-btn small icon" :data-tour="f.tourExample ? 'catalogo-exemplo-abrir' : undefined" :to="{ name: 'flow-editor', params: { flowKey: f.key } }" v-tooltip.top="'Editar fluxo'" aria-label="Editar fluxo"><i class="pi pi-pencil" /></RouterLink>
              <button v-if="session.can('design') && !f.publishedVersion && !f.instances" class="tm-btn small icon danger" v-tooltip.top="'Excluir fluxo em rascunho'" :aria-label="`Excluir fluxo ${f.name}`" @click="deleting = f"><i class="pi pi-trash" /></button>
            </div>
          </td>
        </tr>
        </template>
      </tbody>
    </table>
  </div>
  <Menu ref="moreMenu" :model="moreItems" popup />
  <div class="tm-note">
    <i class="pi pi-info-circle" />
    <span><strong>Como funciona:</strong> um fluxo organiza as etapas; cada etapa humana tem seu próprio formulário. Ao criar um novo fluxo, a primeira etapa e o formulário já aparecem associados no editor. Use <b>Iniciar</b> para abrir uma solicitação.</span>
  </div>

  <NewFlowDialog v-model:visible="showNew" />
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
.catalog-table { table-layout: fixed; width: 100%; min-width: 0; }
/* nenhuma célula invade a vizinha: o que não cabe quebra (versão) ou corta com reticências (nomes) */
.catalog-table td { overflow: hidden; }
.catalog-table:not(.wide) { min-width: 760px; }
.flow-pin { width: 28px; height: 28px; flex: 0 0 28px; display: inline-flex; align-items: center; justify-content: center; border: 0; border-radius: 7px; background: transparent; color: #6b7a8a; cursor: pointer; }
.flow-pin i { font-size: 13px; }
.flow-pin.pinned, .flow-pin:hover, .flow-pin:focus-visible { background: var(--brand-soft); color: var(--brand-text); }
.flow-pin:focus-visible, .show-archived input:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 2px; }
.flow-pin[aria-disabled="true"] { cursor: progress; }
.catalog-table .flow-group th { background: #f4f7f9; color: #43566a; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; }
.catalog-table .flow-group i { margin-right: 5px; font-size: 12px; color: #43566a; }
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
</style>
