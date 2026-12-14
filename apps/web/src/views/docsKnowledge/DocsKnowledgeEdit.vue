<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { RouterLink, onBeforeRouteLeave, useRoute, useRouter } from 'vue-router'
import Dialog from 'primevue/dialog'
import { ApiError } from '@/api/http'
import { auth } from '@/auth'
import {
  createPage,
  deletePage,
  discardDraft,
  getCollection,
  getDraft,
  getPage,
  publishPage,
  saveDraft,
} from '@/docsKnowledge/api'
import type { KnowledgeBaseCollectionView, KnowledgeBaseCurrent, KnowledgeBasePublishInput } from '@/docsKnowledge/catalog'
import { isLossless, roundTrip, sameMarkdown, stripTitle } from '@/docsKnowledge/markdownIO'
import { useDocsAdmin } from '@/docsKnowledge/useDocsAdmin'
import { refreshCollection } from '@/docsKnowledge/useKnowledgeNav'
import { slugify } from '@/docs/markdown'
import KnowledgeConflictDialog from '@/components/docsKnowledge/KnowledgeConflictDialog.vue'
import KnowledgeEditor from '@/components/docsKnowledge/KnowledgeEditor.vue'
import KnowledgeHistoryDialog from '@/components/docsKnowledge/KnowledgeHistoryDialog.vue'
import KnowledgePublishDialog from '@/components/docsKnowledge/KnowledgePublishDialog.vue'

// Editor da página (telas 05 e 06): só Bpm.Admin. Rascunho automático no servidor, Publicar com diferença e nota,
// conflito com três saídas, histórico e apagar. A API confere o papel em toda escrita; aqui só se evita oferecer o que não vale.
const route = useRoute()
const router = useRouter()
const { session, ensureSession, isAdmin } = useDocsAdmin()

const isNew = route.name === 'docs-knowledge-new'
const collectionSlug = String(route.params.collectionSlug)
const slugParam = isNew ? '' : String(route.params.slug)
const NEW_GROUP = '__novo__'

const state = ref<'loading' | 'ready' | 'missing' | 'failed'>('loading')
const tree = ref<KnowledgeBaseCollectionView | null>(null)
const editor = ref<InstanceType<typeof KnowledgeEditor> | null>(null)

// o que está publicado (referência para "alterações não publicadas")
const baseline = reactive({ title: '', group: '', slug: '', position: 0, markdown: '', version: 1 })
const baseVersion = ref(1)

// o que a pessoa está editando
const form = reactive({ title: '', slug: '', positionSlot: 1 })
const groupChoice = ref('')
const newGroup = ref('')
const markdown = ref('')
const mode = ref<'visual' | 'markdown'>('visual')
const visualAllowed = ref(true)
const slugTouched = ref(false)
const propsOpen = ref(false)

const banner = ref('')
const draftInfo = ref<{ updatedAt: string } | null>(null)
const fieldErrors = reactive<Record<string, string>>({})
const generalError = ref('')

const group = computed(() => (groupChoice.value === NEW_GROUP ? newGroup.value.trim() : groupChoice.value))
const groups = computed(() => tree.value?.groups ?? [])
const pagesInGroup = computed(() => {
  const g = groups.value.find((x) => x.name === group.value)
  return (g?.pages ?? []).filter((p) => p.slug !== slugParam).sort((a, b) => a.position - b.position)
})
const slotCount = computed(() => pagesInGroup.value.length + 1)

const textChanged = computed(() => form.title.trim() !== baseline.title || !sameMarkdown(markdown.value, baseline.markdown))
const propsChanged = computed(() => group.value !== baseline.group || form.slug !== baseline.slug || positionValue() !== baseline.position)
const dirty = computed(() => (isNew ? form.title.trim() !== '' || markdown.value.trim() !== '' : textChanged.value || propsChanged.value))

// posição gravada = a da página que ocupa o lugar escolhido (ou depois da última)
function positionValue(): number {
  const list = pagesInGroup.value
  const slot = Math.min(Math.max(form.positionSlot, 1), slotCount.value)
  if (!isNew && group.value === baseline.group && slot === originalSlot.value) return baseline.position
  if (slot <= list.length) return list[slot - 1].position
  const max = Math.max(0, ...(tree.value?.groups.flatMap((g) => g.pages.map((p) => p.position)) ?? [0]))
  return max + 1
}
const originalSlot = ref(1)

// ---------- carregamento ----------
async function start() {
  await ensureSession()
  if (!session.me || !auth.isAuthenticated()) {
    await router.replace({ name: auth.loginRoute(), query: { redirect: route.fullPath } })
    return
  }
  if (!isAdmin.value) {
    await router.replace(
      isNew
        ? { name: 'docs-knowledge-collection', params: { collectionSlug } }
        : { name: 'docs-knowledge-page', params: { collectionSlug, slug: slugParam }, query: { aviso: 'sem-permissao' } },
    )
    return
  }
  try {
    tree.value = await getCollection(collectionSlug)
    if (isNew) {
      baseline.group = tree.value.groups[0]?.name ?? ''
      groupChoice.value = baseline.group || NEW_GROUP
      form.positionSlot = slotCount.value
      document.title = 'Nova página · Base de conhecimento'
      state.value = 'ready'
      return
    }
    const page = await getPage(collectionSlug, slugParam)
    const treePage = tree.value.groups.flatMap((g) => g.pages).find((p) => p.slug === slugParam)
    Object.assign(baseline, { title: page.title, group: page.group, slug: page.slug, position: treePage?.position ?? 0, markdown: stripTitle(page.markdown), version: page.version })
    baseVersion.value = page.version
    form.title = page.title
    form.slug = page.slug
    groupChoice.value = page.group || NEW_GROUP
    originalSlot.value = Math.max(1, pagesInGroup.value.filter((p) => p.position < baseline.position).length + 1)
    form.positionSlot = originalSlot.value
    markdown.value = stripTitle(page.markdown)

    const saved = await getDraft(collectionSlug, slugParam)
    if (saved.draft) {
      form.title = saved.draft.title
      markdown.value = stripTitle(saved.draft.markdown)
      baseVersion.value = saved.draft.baseVersion
      draftInfo.value = { updatedAt: saved.draft.updatedAt }
    }
    if (!isLossless(markdown.value)) {
      mode.value = 'markdown'
      visualAllowed.value = false
      banner.value = 'Esta página tem trechos que o editor visual não reproduz fielmente. Para não perder nada, edite em Markdown.'
    }
    document.title = `Editar ${page.title} · Base de conhecimento`
    state.value = 'ready'
  } catch (e) {
    state.value = e instanceof ApiError && e.status === 404 ? 'missing' : 'failed'
  }
}
void start()

// ---------- rascunho automático ----------
const saveState = ref<'idle' | 'pending' | 'saving' | 'saved' | 'error'>('idle')
const savedAt = ref('')
let draftTimer: ReturnType<typeof setTimeout> | null = null

function clock(iso: string): string {
  return new Date(iso).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })
}

async function saveDraftNow() {
  if (isNew || !textChanged.value) return
  saveState.value = 'saving'
  try {
    const out = await saveDraft(collectionSlug, slugParam, baseVersion.value, form.title.trim() || baseline.title, markdown.value)
    savedAt.value = clock(out.updatedAt)
    saveState.value = 'saved'
  } catch {
    saveState.value = 'error'
  }
}

watch([() => form.title, markdown], () => {
  if (state.value !== 'ready' || isNew || !textChanged.value) return
  saveState.value = 'pending'
  if (draftTimer) clearTimeout(draftTimer)
  draftTimer = setTimeout(saveDraftNow, 1500)
})

const statusText = computed(() => {
  if (isNew) return 'A página só existe depois de criada.'
  if (saveState.value === 'saving') return 'Salvando o rascunho…'
  if (saveState.value === 'error') return 'Não foi possível salvar o rascunho agora. Seu texto continua nesta tela.'
  if (saveState.value === 'saved') return `Rascunho salvo automaticamente às ${savedAt.value}`
  if (draftInfo.value) return `Rascunho de ${new Date(draftInfo.value.updatedAt).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' })}`
  return ''
})

// ---------- modo ----------
function setMode(next: 'visual' | 'markdown') {
  if (next === mode.value) return
  banner.value = visualAllowed.value ? '' : banner.value
  if (next === 'markdown') {
    markdown.value = editor.value?.flush() ?? markdown.value
    mode.value = 'markdown'
    return
  }
  if (!visualAllowed.value || !isLossless(markdown.value)) {
    visualAllowed.value = false
    banner.value = 'Este texto tem trechos que o editor visual não reproduz fielmente. Continue em Markdown para não perder nada.'
    return
  }
  mode.value = 'visual'
}

// ---------- publicar ----------
const publishOpen = ref(false)
const busy = ref(false)
const publishError = ref('')
const conflict = ref<KnowledgeBaseCurrent | null>(null)
const conflictOpen = ref(false)
const copied = ref(false)

function validate(): boolean {
  Object.keys(fieldErrors).forEach((k) => delete fieldErrors[k])
  if (!form.title.trim()) fieldErrors.title = 'Dê um título à página.'
  else if (form.title.trim().length > 120) fieldErrors.title = 'O título tem no máximo 120 caracteres.'
  if (!/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(form.slug) || form.slug.length > 60) fieldErrors.slug = 'Use só letras minúsculas, números e hífen (até 60 caracteres).'
  if (groupChoice.value === NEW_GROUP && !newGroup.value.trim()) fieldErrors.group = 'Dê um nome ao grupo.'
  return Object.keys(fieldErrors).length === 0
}

function openPublish() {
  generalError.value = ''
  publishError.value = ''
  const text = mode.value === 'visual' ? editor.value?.flush() ?? markdown.value : markdown.value
  markdown.value = text
  if (!validate()) {
    propsOpen.value = true
    return
  }
  // o que será gravado precisa voltar igual ao reabrir: senão o editor visual não é seguro para este texto
  if (mode.value === 'visual' && !sameMarkdown(roundTrip(text), text)) {
    generalError.value = 'O editor visual não conseguiu reproduzir este texto com segurança. Troque para Markdown e publique por lá.'
    return
  }
  publishOpen.value = true
}

const propertyChanges = computed(() => {
  const out: string[] = []
  if (!isNew && form.title.trim() !== baseline.title) out.push(`Título: “${baseline.title}” → “${form.title.trim()}”`)
  if (!isNew && group.value !== baseline.group) out.push(`Grupo no menu: “${baseline.group || 'sem grupo'}” → “${group.value || 'sem grupo'}”`)
  if (!isNew && form.slug !== baseline.slug) out.push(`Endereço: /docs/${collectionSlug}/${baseline.slug} → /docs/${collectionSlug}/${form.slug}. Links antigos deixam de funcionar.`)
  if (!isNew && propsChanged.value && positionValue() !== baseline.position && group.value === baseline.group) out.push('Posição no grupo alterada')
  return out
})

function describe(e: unknown): string {
  if (!(e instanceof ApiError)) return 'Não foi possível publicar agora. Tente de novo.'
  const messages = Object.entries(e.errors).flatMap(([key, list]) => (Array.isArray(list) ? list.map((m) => (key === 'markdown' || key === 'note' ? m : `${m}`)) : []))
  return messages.length ? messages.join(' ') : e.message
}

function applyFieldErrors(e: ApiError) {
  for (const key of ['title', 'slug', 'group', 'position']) {
    const first = (e.errors as Record<string, string[]>)[key]?.[0]
    if (first) fieldErrors[key] = first
  }
}

async function confirmPublish(note: string, overrideBase?: number) {
  busy.value = true
  publishError.value = ''
  allowLeave = true
  try {
    if (isNew) {
      const created = await createPage(collectionSlug, { slug: form.slug, title: form.title.trim(), group: group.value, markdown: markdown.value, position: positionValue() })
      await refreshCollection(collectionSlug)
      await router.replace({ name: 'docs-knowledge-page', params: { collectionSlug, slug: created.slug } })
      return
    }
    const body: KnowledgeBasePublishInput = {
      baseVersion: overrideBase ?? baseVersion.value,
      title: form.title.trim(),
      markdown: markdown.value,
      ...(note ? { note } : {}),
      group: group.value,
      slug: form.slug,
      position: positionValue(),
    }
    const saved = await publishPage(collectionSlug, slugParam, body)
    await discardDraft(collectionSlug, slugParam).catch(() => undefined)
    publishOpen.value = false
    conflictOpen.value = false
    await refreshCollection(collectionSlug)
    await router.replace({ name: 'docs-knowledge-page', params: { collectionSlug, slug: saved.slug } })
  } catch (e) {
    allowLeave = false
    if (e instanceof ApiError && e.code === 'docs_conflict') {
      conflict.value = (e.problem as unknown as { current: KnowledgeBaseCurrent }).current
      publishOpen.value = false
      conflictOpen.value = true
      copied.value = false
    } else {
      if (e instanceof ApiError) applyFieldErrors(e)
      publishError.value = describe(e)
      if (Object.keys(fieldErrors).length) {
        publishOpen.value = false
        propsOpen.value = true
        generalError.value = publishError.value
      }
    }
  } finally {
    busy.value = false
  }
}

// ---------- conflito ----------
async function discardMine() {
  allowLeave = true
  await discardDraft(collectionSlug, slugParam).catch(() => undefined)
  conflictOpen.value = false
  await router.replace({ name: 'docs-knowledge-page', params: { collectionSlug, slug: slugParam } })
}

async function copyMine() {
  try {
    await navigator.clipboard.writeText(markdown.value)
    copied.value = true
  } catch {
    generalError.value = 'Não foi possível copiar. Selecione o texto no modo Markdown e copie por lá.'
    conflictOpen.value = false
  }
}

function forcePublish() {
  if (conflict.value) void confirmPublish('', conflict.value.version)
}

// ---------- apagar ----------
const deleteOpen = ref(false)
async function confirmDelete() {
  busy.value = true
  allowLeave = true
  try {
    await deletePage(collectionSlug, slugParam)
    deleteOpen.value = false
    await refreshCollection(collectionSlug)
    await router.replace({ name: 'docs-knowledge-collection', params: { collectionSlug } })
  } catch (e) {
    allowLeave = false
    generalError.value = e instanceof ApiError ? e.message : 'Não foi possível apagar a página.'
    deleteOpen.value = false
  } finally {
    busy.value = false
  }
}

// ---------- histórico ----------
const historyOpen = ref(false)
function onRestored() {
  allowLeave = true
  void router.replace({ name: 'docs-knowledge-page', params: { collectionSlug, slug: slugParam } })
}

// ---------- endereço a partir do título (página nova) ----------
watch(() => form.title, (title) => {
  if (isNew && !slugTouched.value) form.slug = slugify(title).slice(0, 60)
})

// ---------- sair com alterações ----------
let allowLeave = false
onBeforeRouteLeave(() => {
  if (!dirty.value || allowLeave) return true
  return window.confirm(isNew ? 'A página ainda não foi criada. Sair mesmo assim?' : 'Há alterações não publicadas. Sair mesmo assim? O rascunho fica salvo.')
})
function beforeUnload(event: BeforeUnloadEvent) {
  if (dirty.value && !allowLeave) event.preventDefault()
}
window.addEventListener('beforeunload', beforeUnload)
onBeforeUnmount(() => {
  window.removeEventListener('beforeunload', beforeUnload)
  if (draftTimer) clearTimeout(draftTimer)
})

async function discardDraftAndReload() {
  await discardDraft(collectionSlug, slugParam).catch(() => undefined)
  allowLeave = true
  window.location.reload()
}
</script>

<template>
  <div class="docs-kb-edit">
    <p v-if="state === 'loading'" class="docs-kb-state">Carregando o editor…</p>
    <div v-else-if="state !== 'ready'" class="docs-kb-state" role="alert">
      <h1 class="docs-title">{{ state === 'missing' ? 'Página não encontrada' : 'Não foi possível abrir o editor' }}</h1>
      <p>Volte para a <RouterLink :to="{ name: 'docs-knowledge-home' }">Base de conhecimento</RouterLink> e tente de novo.</p>
    </div>

    <template v-else>
      <header class="docs-kb-edit__bar">
        <div class="docs-kb-edit__crumbs">
          <nav class="docs-breadcrumb" aria-label="Você está em">
            <ol>
              <li><RouterLink :to="{ name: 'docs-knowledge-collection', params: { collectionSlug } }">{{ tree?.collection.name }}</RouterLink></li>
              <li aria-current="page">{{ isNew ? 'Nova página' : baseline.title }}</li>
            </ol>
          </nav>
          <div class="docs-kb-edit__status">
            <span class="docs-kb-pill" :class="{ 'is-dirty': dirty }">{{ dirty ? 'Alterações não publicadas' : 'Sem alterações' }}</span>
            <span class="docs-kb-edit__saved" aria-live="polite">{{ statusText }}</span>
          </div>
        </div>
        <div class="docs-kb-edit__tools">
          <div class="docs-kb-segment" role="group" aria-label="Modo de edição">
            <button type="button" :aria-pressed="mode === 'visual'" :class="{ 'is-on': mode === 'visual' }" :disabled="!visualAllowed && mode !== 'visual'" :title="visualAllowed ? undefined : 'Esta página só pode ser editada em Markdown'" @click="setMode('visual')">Visual</button>
            <button type="button" :aria-pressed="mode === 'markdown'" :class="{ 'is-on': mode === 'markdown' }" @click="setMode('markdown')">Markdown</button>
          </div>
          <button v-if="!isNew" type="button" class="docs-kb-btn" aria-label="Histórico" title="Histórico" @click="historyOpen = true">
            <i class="pi pi-history" aria-hidden="true" /> <span class="docs-kb-hide-mobile">Histórico</span>
          </button>
          <button type="button" class="docs-kb-btn docs-kb-edit__props-toggle" :aria-expanded="propsOpen" @click="propsOpen = !propsOpen">
            <i class="pi pi-sliders-h" aria-hidden="true" /> Propriedades
          </button>
          <RouterLink class="docs-kb-btn" aria-label="Cancelar" title="Cancelar" :to="isNew ? { name: 'docs-knowledge-collection', params: { collectionSlug } } : { name: 'docs-knowledge-page', params: { collectionSlug, slug: slugParam } }">
            <i class="pi pi-times docs-kb-only-mobile" aria-hidden="true" /> <span class="docs-kb-hide-mobile">Cancelar</span>
          </RouterLink>
        </div>
        <button type="button" class="docs-kb-btn docs-kb-btn--primary docs-kb-edit__publish" :disabled="busy || (!dirty && !isNew)" @click="openPublish">
          <i class="pi pi-check" aria-hidden="true" /> {{ isNew ? 'Criar página' : 'Publicar' }}<span v-if="!isNew" class="docs-kb-hide-mobile"> alterações</span>
        </button>
      </header>

      <p v-if="banner" class="docs-kb-notice" role="status">{{ banner }}</p>
      <p v-if="draftInfo && !isNew" class="docs-kb-notice" role="status">
        Você tem um rascunho salvo. <button type="button" class="docs-kb-link-button" @click="discardDraftAndReload">Descartar o rascunho</button>
      </p>
      <p v-if="generalError" class="docs-kb-dialog__error docs-kb-edit__error" role="alert">{{ generalError }}</p>

      <div class="docs-kb-edit__body">
        <aside class="docs-kb-edit__props" :class="{ 'is-open': propsOpen }" aria-label="Propriedades da página">
          <label class="docs-kb-field" for="docs-kb-title">Título</label>
          <input id="docs-kb-title" v-model="form.title" class="docs-kb-input" type="text" maxlength="120" :aria-invalid="!!fieldErrors.title" />
          <p v-if="fieldErrors.title" class="docs-kb-dialog__error" role="alert">{{ fieldErrors.title }}</p>

          <label class="docs-kb-field" for="docs-kb-group">Grupo no menu</label>
          <select id="docs-kb-group" v-model="groupChoice" class="docs-kb-input">
            <option v-for="g in groups" :key="g.name" :value="g.name">{{ g.name }}</option>
            <option :value="NEW_GROUP">Novo grupo…</option>
          </select>
          <input v-if="groupChoice === NEW_GROUP" v-model="newGroup" class="docs-kb-input" type="text" maxlength="60" placeholder="Nome do grupo" aria-label="Nome do novo grupo" />
          <p v-if="fieldErrors.group" class="docs-kb-dialog__error" role="alert">{{ fieldErrors.group }}</p>

          <label class="docs-kb-field" for="docs-kb-slug">Endereço</label>
          <div class="docs-kb-slug">
            <span aria-hidden="true">/docs/{{ collectionSlug }}/</span>
            <input id="docs-kb-slug" v-model="form.slug" class="docs-kb-input" type="text" maxlength="60" :aria-invalid="!!fieldErrors.slug" @input="slugTouched = true" />
          </div>
          <p v-if="fieldErrors.slug" class="docs-kb-dialog__error" role="alert">{{ fieldErrors.slug }}</p>
          <p v-else-if="!isNew" class="docs-kb-hint">Mudar o endereço quebra links antigos.</p>

          <label class="docs-kb-field" for="docs-kb-pos">Posição no grupo</label>
          <select id="docs-kb-pos" v-model.number="form.positionSlot" class="docs-kb-input">
            <option v-for="n in slotCount" :key="n" :value="n">{{ n }}º</option>
          </select>

          <button v-if="!isNew" type="button" class="docs-kb-btn docs-kb-btn--danger" @click="deleteOpen = true"><i class="pi pi-trash" aria-hidden="true" /> Apagar página</button>
          <p class="docs-kb-hint docs-kb-edit__public"><i class="pi pi-eye" aria-hidden="true" /> Esta página é pública: não coloque senhas nem dados pessoais.</p>
        </aside>

        <section class="docs-kb-edit__editor" aria-label="Texto da página">
          <h1 class="docs-title docs-kb-edit__title">{{ form.title || 'Sem título' }}</h1>
          <KnowledgeEditor ref="editor" v-model="markdown" :mode="mode" />
        </section>
      </div>

      <KnowledgePublishDialog
        v-model:visible="publishOpen"
        :before="baseline.markdown"
        :after="markdown"
        :property-changes="propertyChanges"
        :busy="busy"
        :error="publishError"
        @confirm="confirmPublish($event)"
      />
      <KnowledgeConflictDialog
        v-model:visible="conflictOpen"
        :current="conflict"
        :mine="markdown"
        :busy="busy"
        :copied="copied"
        @discard="discardMine"
        @copy="copyMine"
        @force="forcePublish"
      />
      <KnowledgeHistoryDialog v-if="!isNew" v-model:visible="historyOpen" :collection-slug="collectionSlug" :slug="slugParam" :title="baseline.title" @restored="onRestored" />

      <Dialog append-to="self" v-model:visible="deleteOpen" modal header="Apagar esta página?" :style="{ width: 'min(440px, 94vw)' }">
        <p class="docs-kb-dialog__lead">“{{ baseline.title }}” some do menu e o endereço deixa de abrir. Os atalhos da página inicial que apontam para ela também saem.</p>
        <div class="docs-kb-dialog__actions">
          <button type="button" class="docs-kb-btn" autofocus @click="deleteOpen = false">Cancelar</button>
          <button type="button" class="docs-kb-btn docs-kb-btn--danger" :disabled="busy" @click="confirmDelete">Apagar página</button>
        </div>
      </Dialog>
    </template>
  </div>
</template>
