<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import type { FormSchema } from '@/api/types'
import { useConfirm } from 'primevue/useconfirm'
import { useSession } from '@/stores/session'
import { clearRemoveConfirm, observeBuilder, removeMessage, setRemoveConfirm } from './builderWindow'
import { Formio, builderOptions, setStrictEvaluation, setupFormio } from './formio'
import { sanitizeForBuilder } from './formJson'

const props = defineProps<{ schema: FormSchema; formKey: string; readOnly?: boolean }>()
const emit = defineEmits<{ change: [schema: FormSchema] }>()

const session = useSession()
const confirm = useConfirm()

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
  builder = await (Formio as any).builder(el.value, schema, builderOptions())
  stopObserving?.()
  stopObserving = observeBuilder(el.value)
  const notify = () => emit('change', { display: 'form', components: clone(builder.schema?.components ?? []) })
  builder.on('change', notify)
  builder.on('saveComponent', notify)
  builder.on('removeComponent', notify)
  builder.on('updateComponent', notify)
}

onMounted(create)
watch(() => [props.formKey, props.readOnly], create)
onBeforeUnmount(() => {
  clearRemoveConfirm(askRemove)
  stopObserving?.()
  builder?.destroy?.()
  renderer?.destroy?.(true)
})
</script>

<template>
  <div ref="el" class="tm-builder" />
</template>

<style scoped>
.tm-builder { min-height: 320px; }
</style>
