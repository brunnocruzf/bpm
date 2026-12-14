<script setup lang="ts">
import { computed } from 'vue'
import type { HistoryEntry } from '@/api/types'
import { fmtDateTime } from '@/composables/format'
import FormRenderer from '@/components/forms/FormRenderer.vue'
import AttachmentList from '@/components/runtime/AttachmentList.vue'
import { withoutRequired } from '@/components/forms/formJson'

const props = defineProps<{ entry: HistoryEntry; showHeader?: boolean }>()
// resposta já enviada: sem marcador de obrigatório
const schema = computed(() => props.entry.form ? withoutRequired(props.entry.form.schema) : null)
</script>

<template>
  <div v-if="showHeader !== false" class="tm-muted submission-detail-meta">
    Preenchido por <b>{{ entry.authorName }}</b> em {{ fmtDateTime(entry.createdAt) }}<template v-if="entry.revision !== null"> · revisão {{ entry.revision }}</template><template v-if="entry.form?.hash"> · schema da época <code>{{ entry.form.hash.slice(0, 10) }}</code></template>
  </div>
  <FormRenderer v-if="schema" :schema="schema" :data="entry.payload ?? {}" read-only />
  <div v-if="entry.metadata?.lookups && Object.keys(entry.metadata.lookups).length" class="tm-note">
    <i class="pi pi-database" />
    <span>
      <strong>Consultas à API registradas:</strong>
      <template v-for="(lookup, key) in entry.metadata.lookups" :key="key"> {{ key }} = "{{ lookup.value }}" ({{ lookup.transport }}, {{ fmtDateTime(lookup.at) }});</template>
    </span>
  </div>
  <AttachmentList v-if="entry.attachments?.length" :items="entry.attachments" />
</template>

<style scoped>
.submission-detail-meta { font-size: 12px; margin-bottom: 12px; }
</style>
