<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { Editor, EditorContent } from '@tiptap/vue-3'
import Dialog from 'primevue/dialog'
import { ApiError } from '@/api/http'
import { uploadAsset } from '@/docsKnowledge/api'
import { editorExtensions } from '@/docsKnowledge/editorExtensions'
import { editorMarkdown, loadMarkdown } from '@/docsKnowledge/markdownIO'

// Editor da Base de conhecimento: visual (Tiptap, saída em Markdown) ou Markdown puro. O texto é sempre Markdown;
// quem decide o modo é a tela (cabeçalho do editor). Imagens sobem pela API e entram como ![alt](/api/v1/docs/assets/id).
const props = defineProps<{ modelValue: string; mode: 'visual' | 'markdown' }>()
const emit = defineEmits<{ 'update:modelValue': [string] }>()

const MAX_IMAGE_BYTES = 2 * 1024 * 1024
const editor = shallowRef<Editor | null>(null)
const tick = ref(0)
const wrapper = ref<HTMLElement | null>(null)
const toolbar = ref<HTMLElement | null>(null)
const textarea = ref<HTMLTextAreaElement | null>(null)
const fileInput = ref<HTMLInputElement | null>(null)
const message = ref('')
const uploading = ref(false)
let lastEmitted = props.modelValue
let timer: ReturnType<typeof setTimeout> | null = null

// ---------- estado do editor (reativo a cada transação) ----------
const active = (name: string, attrs?: Record<string, unknown>) => {
  void tick.value
  return !!editor.value?.isActive(name, attrs)
}
const inTable = computed(() => (void tick.value, !!editor.value?.isActive('table')))
const style = computed(() => {
  void tick.value
  const e = editor.value
  if (!e) return 'paragraph'
  if (e.isActive('heading', { level: 1 })) return 'h1'
  if (e.isActive('heading', { level: 2 })) return 'h2'
  if (e.isActive('heading', { level: 3 })) return 'h3'
  return 'paragraph'
})

function publish(immediate = false) {
  if (timer) clearTimeout(timer)
  const send = () => {
    timer = null
    if (!editor.value) return
    lastEmitted = editorMarkdown(editor.value)
    emit('update:modelValue', lastEmitted)
  }
  if (immediate) send()
  else timer = setTimeout(send, 250)
}

/** Texto atual do editor, sem esperar o atraso do salvamento (o botão Publicar e a troca de modo usam isto). */
function flush(): string {
  if (props.mode === 'markdown' || !editor.value) return props.modelValue
  publish(true)
  return lastEmitted
}

// ---------- menu "/" e barra flutuante ----------
type SlashItem = { key: string; label: string; hint?: string; icon: string; run: () => void }
const slash = ref<{ from: number; query: string; x: number; y: number; up: boolean } | null>(null)
const slashIndex = ref(0)
const bubble = ref<{ x: number; y: number } | null>(null)

const slashItems = computed<SlashItem[]>(() => {
  const e = editor.value
  if (!e) return []
  return [
    { key: 'tabela', label: 'Tabela', hint: '3 colunas', icon: 'pi-table', run: () => e.chain().focus().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run() },
    { key: 'aviso', label: 'Aviso destacado', icon: 'pi-info-circle', run: () => e.chain().focus().setBlockquote().run() },
    { key: 'imagem', label: 'Imagem ou captura de tela', icon: 'pi-image', run: () => chooseImage() },
    { key: 'codigo', label: 'Bloco de código', icon: 'pi-code', run: () => e.chain().focus().setCodeBlock().run() },
    { key: 'titulo', label: 'Título de seção', icon: 'pi-minus', run: () => e.chain().focus().setHeading({ level: 2 }).run() },
  ]
})
const plain = (text: string) => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()
const filteredSlash = computed(() => {
  const q = plain(slash.value?.query ?? '')
  return slashItems.value.filter((item) => !q || plain(item.label).includes(q) || item.key.startsWith(q))
})

// posição do cursor dentro da área do editor (x, y de baixo) e a de cima, para abrir o menu para o outro lado
function place(pos: number): { x: number; y: number; top: number; room: number } | null {
  const e = editor.value
  const box = wrapper.value?.getBoundingClientRect()
  if (!e || !box) return null
  const c = e.view.coordsAtPos(pos)
  return { x: c.left - box.left, y: c.bottom - box.top, top: c.top - box.top, room: window.innerHeight - c.bottom }
}

function syncOverlays() {
  const e = editor.value
  if (!e || props.mode !== 'visual') return
  const { selection } = e.state
  const { $from, empty, from, to } = selection
  // menu "/": parágrafo só com a barra e o filtro, com o cursor no fim
  const text = $from.parent.textContent
  const match = empty && $from.parent.type.name === 'paragraph' && $from.parentOffset === text.length ? /^\/([\p{L}]*)$/u.exec(text) : null
  if (match) {
    const at = place($from.pos)
    if (at) {
      if (!slash.value || slash.value.query !== match[1]) slashIndex.value = 0
      // o menu tem ~270 px: sem espaço embaixo, abre para cima do cursor
      const up = at.room < 290
      slash.value = { from: $from.start(), query: match[1], x: at.x, y: up ? at.top - 6 : at.y + 6, up }
    }
  } else {
    slash.value = null
  }
  // barra flutuante: só com texto selecionado fora de bloco de código
  if (!empty && !e.isActive('codeBlock') && !match) {
    const start = place(from)
    const end = place(to)
    bubble.value = start && end ? { x: (start.x + end.x) / 2, y: start.y - 52 } : null
  } else {
    bubble.value = null
  }
}

function runSlash(item: SlashItem) {
  const e = editor.value
  if (!e || !slash.value) return
  const to = e.state.selection.$from.pos
  e.chain().focus().deleteRange({ from: slash.value.from, to }).run()
  slash.value = null
  item.run()
}

function onKeydown(event: KeyboardEvent): boolean {
  if (!slash.value) return false
  const items = filteredSlash.value
  if (event.key === 'ArrowDown') {
    slashIndex.value = (slashIndex.value + 1) % Math.max(items.length, 1)
  } else if (event.key === 'ArrowUp') {
    slashIndex.value = (slashIndex.value - 1 + items.length) % Math.max(items.length, 1)
  } else if (event.key === 'Enter' && items[slashIndex.value]) {
    runSlash(items[slashIndex.value])
  } else if (event.key === 'Escape') {
    slash.value = null
  } else {
    return false
  }
  event.preventDefault()
  return true
}

// ---------- imagem ----------
const alt = ref('')
const altOpen = ref(false)
const pendingImage = ref<{ url: string } | null>(null)

function chooseImage() {
  fileInput.value?.click()
}

async function startImage(file: File) {
  message.value = ''
  if (!['image/png', 'image/jpeg'].includes(file.type)) {
    message.value = 'Use uma imagem PNG ou JPEG.'
    return
  }
  if (file.size > MAX_IMAGE_BYTES) {
    message.value = 'A imagem passa de 2 MB. Reduza o tamanho e tente de novo.'
    return
  }
  uploading.value = true
  try {
    const asset = await uploadAsset(file)
    pendingImage.value = { url: asset.url }
    alt.value = ''
    altOpen.value = true
  } catch (e) {
    message.value = e instanceof ApiError ? (e.errors.file?.[0] ?? e.message) : 'Não foi possível enviar a imagem.'
  } finally {
    uploading.value = false
  }
}

function onFile(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (file) void startImage(file)
}

function insertImage() {
  const image = pendingImage.value
  const text = alt.value.trim()
  if (!image || !text) return
  if (props.mode === 'markdown') {
    const area = textarea.value
    const snippet = `![${text}](${image.url})`
    const at = area?.selectionStart ?? props.modelValue.length
    const end = area?.selectionEnd ?? at
    emit('update:modelValue', `${props.modelValue.slice(0, at)}${snippet}${props.modelValue.slice(end)}`)
  } else {
    editor.value?.chain().focus().setImage({ src: image.url, alt: text }).run()
  }
  altOpen.value = false
  pendingImage.value = null
}

// ---------- link ----------
const linkOpen = ref(false)
const linkUrl = ref('')
const linkError = ref('')

function openLink() {
  const e = editor.value
  if (!e) return
  linkUrl.value = (e.getAttributes('link').href as string | undefined) ?? ''
  linkError.value = ''
  linkOpen.value = true
}

function applyLink() {
  const e = editor.value
  const url = linkUrl.value.trim()
  if (!e) return
  if (!url) {
    e.chain().focus().extendMarkRange('link').unsetLink().run()
    linkOpen.value = false
    return
  }
  if (!/^(https?:\/\/|mailto:|\/|#)/i.test(url)) {
    linkError.value = 'Use um endereço que comece com https://, http://, mailto:, / ou #.'
    return
  }
  const chain = e.chain().focus().extendMarkRange('link')
  if (e.state.selection.empty && !e.isActive('link')) chain.insertContent({ type: 'text', text: url, marks: [{ type: 'link', attrs: { href: url } }] }).run()
  else chain.setLink({ href: url }).run()
  linkOpen.value = false
}

// ---------- barra de ferramentas ----------
function setStyle(value: string) {
  const e = editor.value
  if (!e) return
  const chain = e.chain().focus()
  if (value === 'paragraph') chain.setParagraph().run()
  else chain.setHeading({ level: Number(value.slice(1)) as 2 | 3 }).run()
}

// setas movem o foco entre os botões (padrão de barra de ferramentas)
function onToolbarKey(event: KeyboardEvent) {
  if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') return
  const buttons = [...(toolbar.value?.querySelectorAll<HTMLElement>('button:not([disabled]), select') ?? [])]
  const i = buttons.indexOf(document.activeElement as HTMLElement)
  if (i < 0) return
  event.preventDefault()
  buttons[(i + (event.key === 'ArrowRight' ? 1 : -1) + buttons.length) % buttons.length]?.focus()
}

function create() {
  editor.value = new Editor({
    extensions: editorExtensions('Escreva aqui. Digite / para inserir tabela, aviso ou imagem.'),
    content: props.modelValue,
    contentType: 'markdown',
    editorProps: {
      attributes: { 'aria-label': 'Texto da página', 'aria-multiline': 'true' },
      handleKeyDown: (_view, event) => onKeydown(event),
      handlePaste: (_view, event) => {
        const file = [...(event.clipboardData?.files ?? [])].find((f) => f.type.startsWith('image/'))
        if (!file) return false
        void startImage(file)
        return true
      },
      handleDrop: (_view, event) => {
        const file = [...(event.dataTransfer?.files ?? [])].find((f) => f.type.startsWith('image/'))
        if (!file) return false
        event.preventDefault()
        void startImage(file)
        return true
      },
    },
    onTransaction: () => { tick.value++ },
    onUpdate: () => publish(),
    onSelectionUpdate: syncOverlays,
  })
  editor.value.on('update', syncOverlays)
}

onMounted(create)
onBeforeUnmount(() => {
  if (timer) clearTimeout(timer)
  editor.value?.destroy()
})

// mudanças vindas da tela (rascunho carregado, troca de modo, descartar): o editor recarrega o texto
watch(
  () => [props.modelValue, props.mode] as const,
  ([value, mode]) => {
    if (mode === 'visual' && editor.value && value !== lastEmitted) {
      loadMarkdown(editor.value, value)
      lastEmitted = value
    }
    if (mode === 'markdown') lastEmitted = value
    slash.value = null
    bubble.value = null
  },
)

function focus() {
  if (props.mode === 'markdown') textarea.value?.focus()
  else editor.value?.commands.focus()
}

defineExpose({ flush, focus })
</script>

<template>
  <div class="docs-kb-editor">
    <div v-if="mode === 'visual'" ref="toolbar" class="docs-kb-toolbar" role="toolbar" aria-label="Formatação do texto" @keydown="onToolbarKey">
      <select class="docs-kb-toolbar__style" aria-label="Estilo do texto" :value="style" @change="setStyle(($event.target as HTMLSelectElement).value)">
        <option value="paragraph">Parágrafo</option>
        <option v-if="style === 'h1'" value="h1" disabled>Título 1</option>
        <option value="h2">Título 2</option>
        <option value="h3">Título 3</option>
      </select>
      <span class="docs-kb-toolbar__sep" aria-hidden="true" />
      <button type="button" aria-label="Negrito (Ctrl+B)" title="Negrito (Ctrl+B)" :aria-pressed="active('bold')" :class="{ 'is-on': active('bold') }" @click="editor?.chain().focus().toggleBold().run()"><strong>N</strong></button>
      <button type="button" aria-label="Itálico (Ctrl+I)" title="Itálico (Ctrl+I)" :aria-pressed="active('italic')" :class="{ 'is-on': active('italic') }" @click="editor?.chain().focus().toggleItalic().run()"><em>I</em></button>
      <button type="button" aria-label="Código" title="Código" :aria-pressed="active('code')" :class="{ 'is-on': active('code') }" @click="editor?.chain().focus().toggleCode().run()"><i class="pi pi-code" aria-hidden="true" /></button>
      <span class="docs-kb-toolbar__sep" aria-hidden="true" />
      <button type="button" aria-label="Lista" title="Lista" :aria-pressed="active('bulletList')" :class="{ 'is-on': active('bulletList') }" @click="editor?.chain().focus().toggleBulletList().run()"><i class="pi pi-list" aria-hidden="true" /></button>
      <button type="button" aria-label="Lista numerada" title="Lista numerada" :aria-pressed="active('orderedList')" :class="{ 'is-on': active('orderedList') }" @click="editor?.chain().focus().toggleOrderedList().run()"><i class="pi pi-sort-numeric-down" aria-hidden="true" /></button>
      <button type="button" title="Tabela" @click="editor?.chain().focus().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run()"><i class="pi pi-table" aria-hidden="true" /> <span>Tabela</span></button>
      <button type="button" title="Aviso destacado" :aria-pressed="active('blockquote')" :class="{ 'is-on': active('blockquote') }" @click="editor?.chain().focus().toggleBlockquote().run()"><i class="pi pi-info-circle" aria-hidden="true" /> <span>Aviso</span></button>
      <span class="docs-kb-toolbar__sep" aria-hidden="true" />
      <button type="button" title="Link (Ctrl+K)" :aria-pressed="active('link')" :class="{ 'is-on': active('link') }" @click="openLink"><i class="pi pi-link" aria-hidden="true" /> <span>Link</span></button>
      <button type="button" title="Imagem" :disabled="uploading" @click="chooseImage"><i class="pi pi-image" aria-hidden="true" /> <span>{{ uploading ? 'Enviando…' : 'Imagem' }}</span></button>
      <span class="docs-kb-toolbar__sep" aria-hidden="true" />
      <button type="button" aria-label="Desfazer" title="Desfazer (Ctrl+Z)" :disabled="!editor?.can().undo()" @click="editor?.chain().focus().undo().run()"><i class="pi pi-undo" aria-hidden="true" /></button>
      <button type="button" aria-label="Refazer" title="Refazer (Ctrl+Y)" :disabled="!editor?.can().redo()" @click="editor?.chain().focus().redo().run()"><i class="pi pi-refresh" aria-hidden="true" /></button>
      <template v-if="inTable">
        <span class="docs-kb-toolbar__sep" aria-hidden="true" />
        <button type="button" title="Acrescentar linha abaixo" @click="editor?.chain().focus().addRowAfter().run()">Linha +</button>
        <button type="button" title="Acrescentar coluna à direita" @click="editor?.chain().focus().addColumnAfter().run()">Coluna +</button>
        <button type="button" title="Excluir a linha" @click="editor?.chain().focus().deleteRow().run()">Linha −</button>
        <button type="button" title="Excluir a coluna" @click="editor?.chain().focus().deleteColumn().run()">Coluna −</button>
        <button type="button" title="Excluir a tabela" @click="editor?.chain().focus().deleteTable().run()">Excluir tabela</button>
      </template>
    </div>
    <div v-else class="docs-kb-toolbar" role="toolbar" aria-label="Markdown">
      <button type="button" title="Imagem" :disabled="uploading" @click="chooseImage"><i class="pi pi-image" aria-hidden="true" /> <span>{{ uploading ? 'Enviando…' : 'Imagem' }}</span></button>
      <span class="docs-kb-toolbar__hint">Você está editando o texto em Markdown.</span>
    </div>

    <p v-if="message" class="docs-kb-editor__message" role="alert">{{ message }}</p>
    <input ref="fileInput" type="file" accept="image/png,image/jpeg" class="docs-kb-visually-hidden" tabindex="-1" aria-hidden="true" @change="onFile" />

    <div ref="wrapper" class="docs-kb-editor__surface">
      <textarea
        v-if="mode === 'markdown'"
        ref="textarea"
        class="docs-kb-markdown"
        spellcheck="false"
        aria-label="Texto da página em Markdown"
        :value="modelValue"
        @input="emit('update:modelValue', ($event.target as HTMLTextAreaElement).value)"
      />
      <div v-show="mode === 'visual'" class="docs-article docs-kb-prose" @keydown.ctrl.k.prevent="openLink">
        <EditorContent v-if="editor" :editor="editor" />
      </div>

      <div v-if="slash && filteredSlash.length" class="docs-kb-popup docs-kb-slash" role="listbox" aria-label="Inserir" :class="{ 'is-up': slash.up }" :style="{ left: `${slash.x}px`, top: `${slash.y}px` }">
        <button
          v-for="(item, i) in filteredSlash"
          :key="item.key"
          type="button"
          role="option"
          :aria-selected="i === slashIndex"
          :class="{ 'is-active': i === slashIndex }"
          @mousedown.prevent="runSlash(item)"
        >
          <i :class="['pi', item.icon]" aria-hidden="true" />
          <span>{{ item.label }}</span>
          <small v-if="item.hint">{{ item.hint }}</small>
        </button>
      </div>

      <div v-if="bubble" class="docs-kb-popup docs-kb-bubble" role="toolbar" aria-label="Formatar a seleção" :style="{ left: `${bubble.x}px`, top: `${bubble.y}px` }">
        <button type="button" aria-label="Negrito" :class="{ 'is-on': active('bold') }" @mousedown.prevent="editor?.chain().focus().toggleBold().run()"><strong>N</strong></button>
        <button type="button" aria-label="Itálico" :class="{ 'is-on': active('italic') }" @mousedown.prevent="editor?.chain().focus().toggleItalic().run()"><em>I</em></button>
        <button type="button" aria-label="Link" :class="{ 'is-on': active('link') }" @mousedown.prevent="openLink"><i class="pi pi-link" aria-hidden="true" /></button>
        <button type="button" aria-label="Código" :class="{ 'is-on': active('code') }" @mousedown.prevent="editor?.chain().focus().toggleCode().run()"><i class="pi pi-code" aria-hidden="true" /></button>
      </div>
    </div>

    <Dialog append-to="self" v-model:visible="linkOpen" modal header="Link" :style="{ width: 'min(440px, 94vw)' }">
      <form @submit.prevent="applyLink">
        <label class="docs-kb-field" for="docs-kb-link-url">Endereço do link</label>
        <input id="docs-kb-link-url" v-model="linkUrl" class="docs-kb-input" type="text" placeholder="https://…" autofocus />
        <p v-if="linkError" class="docs-kb-dialog__error" role="alert">{{ linkError }}</p>
        <p class="docs-kb-hint">Deixe em branco para remover o link. Para outra página da Base, use /docs/coleção/página.</p>
        <div class="docs-kb-dialog__actions">
          <button type="button" class="docs-kb-btn" @click="linkOpen = false">Cancelar</button>
          <button type="submit" class="docs-kb-btn docs-kb-btn--primary">Aplicar</button>
        </div>
      </form>
    </Dialog>

    <Dialog append-to="self" v-model:visible="altOpen" modal header="Descreva a imagem" :style="{ width: 'min(440px, 94vw)' }" @after-hide="pendingImage = null">
      <form @submit.prevent="insertImage">
        <label class="docs-kb-field" for="docs-kb-alt">Texto alternativo</label>
        <input id="docs-kb-alt" v-model="alt" class="docs-kb-input" type="text" maxlength="200" placeholder="Ex.: Tela de Integrações, aba Visão geral" autofocus />
        <p class="docs-kb-hint">Quem usa leitor de tela e quem não carrega a imagem lê este texto.</p>
        <div class="docs-kb-dialog__actions">
          <button type="button" class="docs-kb-btn" @click="altOpen = false">Cancelar</button>
          <button type="submit" class="docs-kb-btn docs-kb-btn--primary" :disabled="!alt.trim()">Inserir imagem</button>
        </div>
      </form>
    </Dialog>
  </div>
</template>
