<script setup lang="ts">
import { FILL_EXAMPLE, tourBus } from '@/tour/bus'
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useConfirm } from 'primevue/useconfirm'
import { api, ApiError, newId } from '@/api/http'
import type { FormSchema, InstanceSummary } from '@/api/types'
import { useNotify } from '@/composables/notify'
import { fmtTime } from '@/composables/format'
import FormRenderer from '@/components/forms/FormRenderer.vue'

interface StartForm {
  flow: { key: string; name: string; description: string | null; category: string }
  version: number
  deployed: boolean
  canStart: boolean
  stage: { key: string; name: string; description: string | null } | null
  form: { id: string; title: string; schema: FormSchema } | null
  data: Record<string, any>
}

const props = defineProps<{ flowKey: string }>()
const router = useRouter()
const notify = useNotify()
const info = ref<StartForm | null>(null)
const renderer = ref<InstanceType<typeof FormRenderer>>()
const serverErrors = ref<Record<string, string[]>>({})
const sending = ref(false)
// Mesma chave em tentativas repetidas (ex.: queda de rede) evita solicitação duplicada.
let idempotencyKey = newId()

// M08: rascunho da abertura, só do próprio usuário; salvo à mão ou sozinho depois de uma pausa na digitação
interface StartDraft { version: number; currentVersion: number; versionChanged: boolean; droppedFields: string[]; data: Record<string, any>; savedAt: string }
const confirm = useConfirm()
const draft = ref<StartDraft | null>(null)
const draftBusy = ref(false)
const draftNotice = ref<{ kept: number; dropped: number; from: number; to: number } | null>(null)
let baseData: Record<string, any> = {}
let lastSaved = ''
let autoTimer: number | undefined
const hasContent = (data: Record<string, any>) => Object.values(data).some((v) => v !== '' && v !== null && v !== undefined && !(Array.isArray(v) && !v.length) && v !== false)

onMounted(async () => {
  try {
    info.value = await api<StartForm>(`/flows/${props.flowKey}/start-form`)
    baseData = JSON.parse(JSON.stringify(info.value.data ?? {}))
  } catch (e) {
    notify.error(e)
    return
  }
  try {
    const res = await api<{ draft: StartDraft | null }>(`/flows/${props.flowKey}/start-draft`)
    if (res.draft && info.value) {
      draft.value = res.draft
      lastSaved = JSON.stringify(res.draft.data)
      info.value = { ...info.value, data: { ...info.value.data, ...res.draft.data } }
      if (res.draft.versionChanged) {
        draftNotice.value = { kept: Object.keys(res.draft.data).length, dropped: res.draft.droppedFields.length, from: res.draft.version, to: res.draft.currentVersion }
      }
    }
  } catch {
    // sem rascunho legível, o formulário abre vazio
  }
})
/** Tour guiado, passo 2.4: "Preencher com exemplo" (só dados fictícios; o anexo fica para a pessoa). */
function fillExample() {
  if (!info.value?.form) return
  const out: Record<string, unknown> = { ...(renderer.value?.getData() ?? {}) }
  const walk = (list: any[] | undefined) => {
    for (const c of list ?? []) {
      if (c.key && c.type === 'select') out[c.key] = c.data?.values?.[0]?.value ?? out[c.key]
      else if (c.key && /cnpj/i.test(c.key)) out[c.key] = '11.222.333/0001-81'
      else if (c.key && /razao/i.test(c.key)) out[c.key] = 'Fornecedor Exemplo Ltda'
      else if (c.key && c.type === 'textfield' && !out[c.key]) out[c.key] = 'Exemplo'
      walk(c.components)
      for (const col of c.columns ?? []) walk(col.components)
    }
  }
  walk(info.value.form.schema?.components)
  info.value = { ...info.value, data: out }
}
tourBus.addEventListener(FILL_EXAMPLE, fillExample)
onBeforeUnmount(() => { window.clearTimeout(autoTimer); tourBus.removeEventListener(FILL_EXAMPLE, fillExample) })

async function saveDraft(auto = false) {
  if (sending.value) return
  const data = renderer.value?.getData() ?? {}
  if (!hasContent(data) || JSON.stringify(data) === lastSaved) return
  draftBusy.value = true
  try {
    const res = await api<{ draft: StartDraft }>(`/flows/${props.flowKey}/start-draft`, { method: 'PUT', body: { data, auto } })
    draft.value = res.draft
    lastSaved = JSON.stringify(data)
    draftNotice.value = null
    if (!auto) notify.success('Rascunho salvo. Só você vê.')
  } catch (e) {
    if (!auto) notify.error(e)
  } finally {
    draftBusy.value = false
  }
}
function onFormChange() {
  window.clearTimeout(autoTimer)
  autoTimer = window.setTimeout(() => saveDraft(true), 4000)
}
function discardDraft() {
  confirm.require({
    header: 'Descartar rascunho?',
    message: 'Os dados salvos deste rascunho serão apagados e o formulário volta em branco.',
    acceptLabel: 'Descartar',
    rejectLabel: 'Manter',
    acceptClass: 'p-button-danger',
    accept: async () => {
      window.clearTimeout(autoTimer)
      try {
        await api(`/flows/${props.flowKey}/start-draft`, { method: 'DELETE' })
        draft.value = null
        draftNotice.value = null
        lastSaved = ''
        if (info.value) info.value = { ...info.value, data: JSON.parse(JSON.stringify(baseData)) }
        notify.success('Rascunho descartado.')
      } catch (e) { notify.error(e) }
    },
  })
}

async function submit() {
  serverErrors.value = {}
  const result = await renderer.value?.validate()
  if (info.value?.form && !result?.valid) {
    notify.info('Verifique os campos destacados no formulário.', 'Formulário incompleto')
    return
  }
  window.clearTimeout(autoTimer)
  sending.value = true
  try {
    const res = await api<{ instance: InstanceSummary }>('/process-instances', {
      method: 'POST',
      idempotencyKey,
      body: { flowKey: props.flowKey, data: result?.data ?? {} },
    })
    idempotencyKey = newId()
    notify.success(`Solicitação ${res.instance.number} recebida. Processando no engine...`)
    router.push({ name: 'instance', params: { id: res.instance.id } })
  } catch (e) {
    if (e instanceof ApiError && e.status === 422) {
      serverErrors.value = e.errors
      idempotencyKey = newId()
    } else if (e instanceof ApiError && e.status !== 0) {
      idempotencyKey = newId()
    }
    notify.error(e)
  } finally {
    sending.value = false
  }
}
</script>

<template>
  <div class="tm-crumbs"><RouterLink to="/">Catálogo de fluxos</RouterLink><span class="sep">›</span><span>{{ info?.flow.name }}</span><span class="sep">›</span><span>Nova solicitação</span></div>
  <template v-if="info">
    <div class="tm-heading">
      <div>
        <h1>{{ info.flow.name }}</h1>
        <p class="tm-subtitle">{{ info.stage?.description || info.flow.description }}</p>
      </div>
      <span class="tm-pill neutral">v{{ info.version }}</span>
    </div>
    <div v-if="!info.deployed" class="tm-note warn"><i class="pi pi-clock" /><span>A versão publicada ainda está sendo implantada no engine. Tente novamente em instantes.</span></div>
    <div v-else-if="!info.canStart" class="tm-note err"><i class="pi pi-lock" /><span>Você não tem permissão para abrir solicitações deste fluxo.</span></div>
    <div class="tm-grid-2" style="margin-top:14px">
      <section class="tm-panel" data-tour="abertura-formulario">
        <div class="tm-panel-head"><div><div class="tm-panel-title">{{ info.stage?.name ?? 'Abertura' }}</div><div class="tm-panel-caption">{{ info.form?.title }}</div></div></div>
        <div class="tm-panel-body">
          <div v-if="Object.keys(serverErrors).length" class="tm-note err" style="margin-top:0">
            <i class="pi pi-times-circle" />
            <span><strong>O servidor recusou alguns dados:</strong><br /><template v-for="(msgs, k) in serverErrors" :key="k">• {{ msgs.join(' ') }}<br /></template></span>
          </div>
          <div v-if="draftNotice" class="tm-note warn" style="margin-top:0" role="status">
            <i class="pi pi-info-circle" aria-hidden="true" />
            <span><strong>O formulário mudou desde que você salvou (v{{ draftNotice.from }} → v{{ draftNotice.to }}).</strong> Reaproveitamos {{ draftNotice.kept }} dos {{ draftNotice.kept + draftNotice.dropped }} campos.<template v-if="draftNotice.dropped"> {{ draftNotice.dropped === 1 ? '1 campo saiu' : `${draftNotice.dropped} campos saíram` }} do formulário e não foi reaproveitado.</template> Confira antes de abrir a solicitação.</span>
          </div>
          <FormRenderer v-if="info.form" ref="renderer" :schema="info.form.schema" :data="info.data" :flow-key="flowKey" @change="onFormChange" />
          <div v-else class="tm-muted">Este fluxo não pede dados na abertura.</div>
        </div>
        <div class="tm-actions" style="justify-content:flex-end;align-items:center;padding:12px 14px;border-top:1px solid #edf1f4">
          <template v-if="draft">
            <span class="tm-muted" style="font-size:12px;margin-right:auto" role="status">Rascunho salvo às {{ fmtTime(draft.savedAt) }} · só você vê</span>
            <button class="tm-btn ghost" type="button" :disabled="draftBusy" @click="discardDraft"><i class="pi pi-trash" /> Descartar rascunho</button>
          </template>
          <button v-if="info.form" class="tm-btn" type="button" :disabled="draftBusy || !info.canStart" @click="saveDraft(false)"><i class="pi pi-save" /> Salvar rascunho</button>
          <button class="tm-btn primary" data-tour="abertura-enviar" :disabled="sending || !info.deployed || !info.canStart" @click="submit"><i class="pi pi-send" /> Abrir solicitação</button>
        </div>
      </section>
      <aside class="tm-panel tm-panel-body" style="font-size:12px;color:#526677;line-height:1.6">
        <strong style="color:#2c3e50">Como funciona</strong>
        <ol style="margin:6px 0 0;padding-left:18px">
          <li>Preencha o formulário e clique em <b>Abrir solicitação</b>.</li>
          <li>O sistema gera o número da solicitação e registra você como solicitante.</li>
          <li>O fluxo é iniciado e você acompanha cada etapa na tela da solicitação.</li>
        </ol>
      </aside>
    </div>
  </template>
  <div v-else class="tm-panel tm-empty">Carregando formulário...</div>
</template>
