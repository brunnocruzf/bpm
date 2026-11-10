<script setup lang="ts">
/**
 * Diálogo "JSON do formulário": abre com o formulário como está na tela (inclusive alterações do
 * construtor ainda não salvas), permite editar, importar um arquivo e exportar. "Importar arquivo" só
 * troca o conteúdo do editor; o servidor só recebe o JSON em "Salvar formulário" e devolve os erros por campo.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import Dialog from 'primevue/dialog'
import { ApiError, errorMessage } from '@/api/http'
import type { FormSchema } from '@/api/types'
import { loadAce } from './formio'
import { FormJsonError, countFields, formJsonFileName, formJsonText, parseFormJson, type ParsedForm } from './formJson'

const props = defineProps<{
  title: string
  formKey: string
  version: number
  schema: FormSchema
  editable: boolean
  /** o construtor tem alterações ainda não salvas (o JSON já as inclui) */
  pending: boolean
  save: (schema: FormSchema) => Promise<void>
}>()
const emit = defineEmits<{ close: [] }>()

/** Proteção contra arquivo errado (um formulário tem bem menos); o limite real é o do servidor. */
const MAX_FILE_BYTES = 2 * 1024 * 1024
const ARIA_EDITOR = props.editable
  ? 'JSON do formulário. Pressione Enter para editar e Esc para sair.'
  : 'JSON do formulário. Pressione Enter para ler e copiar o texto e Esc para sair.'

const initialText = formJsonText(props.schema, props.title, props.formKey)
const text = ref(initialText)
/** há o que salvar: o JSON mudou ou o construtor tem alterações pendentes */
const dirty = computed(() => props.pending || text.value !== initialText)
const editorEl = ref<HTMLElement>()
const fileInput = ref<HTMLInputElement>()
const editor = shallowRef<any>(null)
const aceFailed = ref(false)
const fileName = ref('')
const fileError = ref('')
const saving = ref(false)
const serverMessage = ref('')
const serverErrors = ref<{ field: string; messages: string[] }[]>([])

const result = computed<{ parsed: ParsedForm | null; error: FormJsonError | null }>(() => {
  try {
    return { parsed: parseFormJson(text.value), error: null }
  } catch (e) {
    return { parsed: null, error: e instanceof FormJsonError ? e : new FormJsonError('JSON inválido. Corrija para salvar.') }
  }
})
const fields = computed(() => countFields(result.value.parsed?.schema.components))
const status = computed(() => result.value.error?.message ?? `JSON válido · ${fields.value} ${fields.value === 1 ? 'campo' : 'campos'}`)

// marca a linha do erro na margem do editor
watch(result, ({ error }) => {
  const session = editor.value?.getSession()
  if (!session) return
  if (error?.line) session.setAnnotations([{ row: error.line - 1, column: (error.column ?? 1) - 1, text: error.message, type: 'error' }])
  else session.clearAnnotations()
})

onMounted(async () => {
  try {
    const ace = await loadAce()
    await nextTick()
    if (!editorEl.value) return
    const ed = ace.edit(editorEl.value, {
      mode: 'ace/mode/json',
      theme: 'ace/theme/xcode',
      useWorker: false,
      readOnly: !props.editable,
      tabSize: 2,
      useSoftTabs: true,
      showPrintMargin: false,
      fontSize: 12,
      // Tab não prende o teclado: o foco chega primeiro na área do editor; Enter começa a editar e Esc sai
      enableKeyboardAccessibility: true,
      textInputAriaLabel: 'JSON do formulário',
    })
    ed.setValue(text.value, -1)
    ed.getSession().getUndoManager().reset()
    ed.on('change', () => {
      text.value = ed.getValue()
    })
    ed.renderer.scroller.setAttribute('aria-label', ARIA_EDITOR)
    editor.value = ed
  } catch {
    aceFailed.value = true
  }
})
onBeforeUnmount(() => editor.value?.destroy())

function setText(value: string) {
  if (editor.value) editor.value.setValue(value, -1)
  else text.value = value
}

async function onFile(ev: Event) {
  const input = ev.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file) return
  fileError.value = ''
  if (file.size > MAX_FILE_BYTES) {
    fileError.value = `"${file.name}" tem mais de 2 MB. Confira se é o JSON de um formulário.`
    return
  }
  setText(await file.text())
  fileName.value = file.name
  serverMessage.value = ''
  serverErrors.value = []
}

function exportJson() {
  const blob = new Blob([text.value], { type: 'application/json' })
  const a = document.createElement('a')
  a.href = URL.createObjectURL(blob)
  a.download = formJsonFileName(props.formKey, props.version)
  a.click()
  URL.revokeObjectURL(a.href)
}

async function submit() {
  const parsed = result.value.parsed
  if (!parsed || saving.value) return
  saving.value = true
  serverMessage.value = ''
  serverErrors.value = []
  try {
    await props.save(parsed.schema)
    emit('close')
  } catch (e) {
    serverMessage.value = e instanceof ApiError ? e.problem.detail || e.problem.title : errorMessage(e)
    if (e instanceof ApiError) serverErrors.value = Object.entries(e.errors).map(([field, messages]) => ({ field, messages }))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <Dialog
    :visible="true"
    modal
    :header="`JSON do formulário — ${title}`"
    :style="{ width: 'min(980px, 96vw)' }"
    @show="editor?.resize()"
    @update:visible="(v) => !v && emit('close')"
  >
    <p v-if="editable" class="intro">
      Edite o formulário em JSON (formato do Form.io), importe um arquivo ou exporte uma cópia.
      Importar um arquivo só troca o conteúdo do editor: nada vai para o servidor até você clicar em <strong>Salvar formulário</strong>.
      Ao salvar, o servidor remove scripts e recusa componentes que o sistema não aceita.
    </p>
    <p v-else class="intro">Versão publicada: o JSON pode ser consultado e exportado, mas não alterado.</p>

    <div v-if="pending" class="tm-note pending"><i class="pi pi-info-circle" aria-hidden="true" /><span>Inclui alterações do construtor ainda não salvas.</span></div>

    <div class="bar">
      <button v-if="editable" class="tm-btn small" @click="fileInput?.click()"><i class="pi pi-upload" aria-hidden="true" /> Importar arquivo</button>
      <button class="tm-btn small" :disabled="!!result.error" @click="exportJson"><i class="pi pi-download" aria-hidden="true" /> Exportar JSON</button>
      <input ref="fileInput" type="file" accept="application/json,.json" hidden @change="onFile" />
      <span v-if="fileName" class="file">Arquivo no editor: {{ fileName }}</span>
    </div>
    <div v-if="fileError" class="tm-note err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><span>{{ fileError }}</span></div>
    <!-- acima do editor, para ser lida antes de salvar -->
    <div v-if="editable && result.parsed?.notes.length" class="tm-note warn notes">
      <i class="pi pi-exclamation-triangle" aria-hidden="true" />
      <span>Ao salvar, estes ajustes serão feitos:<ul><li v-for="n in result.parsed.notes" :key="n">{{ n }}</li></ul></span>
    </div>

    <div v-show="!aceFailed" ref="editorEl" class="json-editor" />
    <textarea v-if="aceFailed" v-model="text" class="json-editor fallback" aria-label="JSON do formulário" spellcheck="false" :readonly="!editable" />

    <div class="status" :class="{ err: !!result.error }" aria-live="polite">
      <i class="pi" :class="result.error ? 'pi-times-circle' : 'pi-check-circle'" aria-hidden="true" /> {{ status }}
    </div>
    <p v-if="!aceFailed" class="keys">
      {{ editable ? 'Pelo teclado: Enter começa a editar, Esc para de editar e Tab segue para o próximo controle.' : 'Pelo teclado: Enter entra no texto para ler e copiar, Esc sai e Tab segue para o próximo controle.' }}
    </p>

    <div v-if="serverMessage" class="tm-note err" role="alert">
      <i class="pi pi-times-circle" aria-hidden="true" />
      <span>{{ serverMessage }}<ul v-if="serverErrors.length"><li v-for="e in serverErrors" :key="e.field"><code>{{ e.field }}</code>: {{ e.messages.join(' ') }}</li></ul></span>
    </div>

    <template #footer>
      <template v-if="editable">
        <button class="tm-btn" @click="emit('close')">Cancelar</button>
        <button class="tm-btn primary" :disabled="!result.parsed || !dirty || saving" @click="submit">{{ saving ? 'Salvando...' : 'Salvar formulário' }}</button>
      </template>
      <button v-else class="tm-btn" @click="emit('close')">Fechar</button>
    </template>
  </Dialog>
</template>

<style scoped>
/* textos de apoio em --muted, 12 px (4,7:1); o .tm-hint fica abaixo de 4,5:1 */
.intro, .keys, .bar .file { color: var(--muted); font-size: 12px; line-height: 1.5; }
.intro { margin-top: 0; }
.pending { margin: 0 0 10px; }
.bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 8px; }
.notes { margin: 0 0 8px; }
.json-editor { width: 100%; height: min(52vh, 520px); border: 1px solid var(--line-strong); border-radius: 8px; font-size: 12px; }
.json-editor.fallback { padding: 8px 10px; font-family: ui-monospace, SFMono-Regular, Consolas, monospace; resize: vertical; }
.json-editor :deep(.ace_keyboard-focus:focus) { outline: none; box-shadow: var(--focus-ring); }
/* texto na cor da tinta: o verde do token fica abaixo de 4,5:1 em 12px; só o ícone leva a cor */
.status { display: flex; align-items: center; gap: 6px; margin-top: 8px; font-size: 12px; font-weight: 650; color: var(--ink); }
.status .pi { color: var(--green); }
.status.err, .status.err .pi { color: var(--red); }
.keys { margin: 4px 0 0; }
.tm-note ul { margin: 6px 0 0; padding-left: 18px; }
</style>
