<script setup lang="ts">
import { ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import { api } from '@/api/http'
import type { FormSchema, HistoryEntry } from '@/api/types'
import { useNotify } from '@/composables/notify'
import SubmissionDetailContent from './SubmissionDetailContent.vue'

interface SubmissionDetail {
  id: string
  instance: { id: string; number: string }
  stage: { key: string; name: string }
  form: { title: string; schema: FormSchema; hash: string | null }
  payload: Record<string, any>
  metadata: { lookups?: Record<string, { source: string; value: string; transport: string; at: string }> }
  authorName: string
  revision: number
  createdAt: string
}

const id = defineModel<string | null>('id', { required: true })
const notify = useNotify()
const detail = ref<SubmissionDetail | null>(null)

watch(id, async (v) => {
  detail.value = null
  if (!v) return
  try {
    detail.value = await api<SubmissionDetail>(`/submissions/${v}`)
  } catch (e) {
    notify.error(e)
    id.value = null
  }
})
</script>

<template>
  <Dialog :visible="!!id" modal :header="detail ? `${detail.stage.name} — ${detail.instance.number}` : 'Resposta'" :style="{ width: 'min(820px, 96vw)' }" @update:visible="(v) => { if (!v) id = null }">
    <template v-if="detail">
      <SubmissionDetailContent :entry="{ ...detail, kind: 'form', stageKey: detail.stage.key, stageName: detail.stage.name, revision: detail.revision } as HistoryEntry" />
    </template>
    <div v-else class="tm-empty">Carregando...</div>
  </Dialog>
</template>
