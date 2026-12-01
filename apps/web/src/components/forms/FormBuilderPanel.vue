<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import type { FormSchema } from '@/api/types'
import { useConfirm } from 'primevue/useconfirm'
import { useSession } from '@/stores/session'
import { clearRemoveConfirm, observeBuilder, removeMessage, setRemoveConfirm } from './builderWindow'
import { Formio, builderOptions, setStrictEvaluation, setupFormio } from './formio'
import { sanitizeForBuilder } from './formJson'
import { editorGesture } from '@/tour/bus'

const props = defineProps<{
  schema: FormSchema
  formKey: string
  flowKey?: string
  tourOpening?: boolean
  readOnly?: boolean
  /** onde abrir as propriedades do campo (aba "Campo" do editor); sem ele, abrem na janela do Form.io */
  editHost?: HTMLElement | null
}>()
const emit = defineEmits<{ change: [schema: FormSchema]; editing: [open: boolean] }>()

const session = useSession()
const confirm = useConfirm()
const noPackages = computed(() => Array.isArray(session.meta?.formPackages) && session.meta.formPackages.length === 0)

// a lixeira do componente e o "Remover campo" da janela pedem a confirmação do sistema, e não o confirm do navegador
const askRemove = ({ label, children }: { label: string; children: number }) => new Promise<boolean>((resolve) => {
  confirm.require({
    header: 'Remover este campo?',
    message: removeMessage(label, children),
    icon: 'pi pi-exclamation-triangle',
    acceptLabel: 'Remover campo', rejectLabel: 'Cancelar', acceptClass: 'p-button-danger',
    accept: () => resolve(true),
    reject: () => resolve(false),
    onHide: () => resolve(false),
  })
})
setRemoveConfirm(askRemove)
const el = ref<HTMLElement>()
let builder: any = null
let stopObserving: (() => void) | null = null
let renderer: any = null

const clone = <T>(v: T): T => JSON.parse(JSON.stringify(v ?? null))

async function create() {
  if (!el.value) return
  setupFormio(session.meta)
  openDialog?.close()
  builder?.destroy?.()
  renderer?.destroy?.(true)
  builder = null
  renderer = null
  el.value.innerHTML = ''
  if (props.readOnly) {
    // Versão publicada: imutável, apenas visualização.
    setStrictEvaluation(true)
    renderer = await (Formio as any).createForm(el.value, clone(props.schema), { readOnly: true, language: 'pt', i18n: builderOptions().i18n, noAlerts: true, buttonSettings: { showSubmit: false } })
    return
  }
  setStrictEvaluation(false)
  // o construtor avalia JavaScript do schema: ele entra sem o que executaria código (ver formJson.ts)
  const schema = clone({ ...props.schema, components: sanitizeForBuilder(props.schema.components ?? []).components })
  const existingKeys = new Set<string>()
  const collectKeys = (value: unknown) => {
    if (!value || typeof value !== 'object') return
    const obj = value as Record<string, unknown>
    if (typeof obj.key === 'string') existingKeys.add(obj.key)
    Object.values(obj).forEach(collectKeys)
  }
  collectKeys(schema.components)
  let editingNewText = false
  builder = await (Formio as any).builder(el.value, schema, builderOptions({ packages: session.meta?.formPackages }))
  stopObserving?.()
  stopObserving = observeBuilder(el.value)
  const notify = () => emit('change', { display: 'form', components: clone(builder.schema?.components ?? []) })
  builder.on('change', notify)
  builder.on('saveComponent', notify)
  builder.on('removeComponent', notify)
  builder.on('updateComponent', notify)
  builder.on('editComponent', (component: { type?: string; key?: string }) => {
    editingNewText = !!props.tourOpening && component?.type === 'textfield' && !!component.key && !existingKeys.has(component.key)
    if (props.flowKey && editingNewText) editorGesture(props.flowKey, 'field-opened')
  })
  builder.on('saveComponent', (component: { type?: string; label?: string; key?: string }, _original: unknown, _parent: unknown, _path: unknown, _index: unknown, isNew: boolean) => {
    if (props.flowKey && editingNewText && isNew && component?.type === 'textfield' && component.label === 'Telefone de contato') editorGesture(props.flowKey, 'field-saved')
    if (component.key) existingKeys.add(component.key)
    editingNewText = false
  })
  inlineEditing(builder.instance ?? builder)
}

/**
 * Propriedades do campo dentro da aba "Campo" em vez da janela: o WebformBuilder do Form.io 5.7 abre a edição por
 * `createModal` e, do diálogo, só usa `close()` e o evento 'close'. Sem API pública para isso; coberto por teste.
 */
let openDialog: (HTMLElement & { close: () => void }) | null = null
function inlineEditing(wb: any) {
  const original = wb.createModal?.bind(wb)
  if (!original) return
  wb.createModal = (element: HTMLElement, ...rest: unknown[]) => {
    const host = props.editHost
    if (!host) return original(element, ...rest)
    const dialog = document.createElement('div') as unknown as HTMLElement & { close: () => void; refs: Record<string, HTMLElement> }
    dialog.className = 'tm-inline-edit'
    dialog.refs = { dialogContents: dialog }
    dialog.appendChild(element)
    host.replaceChildren(dialog)
    // no painel o botão principal aplica ao campo (o rascunho só é salvo pelo salvamento do formulário)
    const save = dialog.querySelector('[ref="saveButton"] span')
    if (save) save.textContent = 'Aplicar ao campo'
    dialog.close = () => {
      if (openDialog === dialog) openDialog = null
      dialog.remove()
      dialog.dispatchEvent(new CustomEvent('close'))
      emit('editing', false)
    }
    openDialog = dialog
    emit('editing', true)
    return dialog
  }
}

onMounted(create)
watch(() => [props.formKey, props.readOnly], create)
onBeforeUnmount(() => {
  openDialog?.close()
  clearRemoveConfirm(askRemove)
  stopObserving?.()
  builder?.destroy?.()
  renderer?.destroy?.(true)
})
</script>

<template>
  <div v-if="!readOnly && noPackages" class="tm-note pkg-empty" role="status">
    <i class="pi pi-box" aria-hidden="true" />
    <span class="pkg-empty-text">Sem pacotes ativos nesta organização.</span>
    <RouterLink v-if="session.can('settingsManage')" :to="{ name: 'settings-form-packages' }">Ativar pacotes</RouterLink>
  </div>
  <div ref="el" class="tm-builder" />
</template>

<style scoped>
.tm-builder { min-height: 320px; }
.pkg-empty { margin: 0 0 8px; align-items: center; gap: 6px; }
.pkg-empty-text { margin-right: 4px; }
</style>
