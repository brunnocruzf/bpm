<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { api, errorMessage } from '@/api/http'
import type { CatalogItem, Migration } from '@/api/types'
import { fmtDateTime } from '@/composables/format'
import { migrationState, requesterName } from '@/components/migration/migration'

const props = defineProps<{ flowKey: string }>()

const list = ref<Migration[] | null>(null)
const flowName = ref('')
const error = ref('')

onMounted(async () => {
  try {
    list.value = (await api<{ data: Migration[] }>(`/definitions/${encodeURIComponent(props.flowKey)}/migrations`)).data
  } catch (e) {
    error.value = errorMessage(e)
  }
  try { flowName.value = (await api<CatalogItem>(`/flows/${encodeURIComponent(props.flowKey)}`)).name } catch { flowName.value = props.flowKey }
})
</script>

<template>
  <div class="tm-page">
    <div class="tm-crumbs">
      <RouterLink :to="{ name: 'catalog' }">Catálogo de fluxos</RouterLink><span class="sep">›</span>
      <RouterLink :to="{ name: 'flow-editor', params: { flowKey } }">{{ flowName || flowKey }}</RouterLink><span class="sep">›</span>
      <span>Migrações</span>
    </div>
    <div class="tm-heading">
      <div>
        <h1>Migrações entre versões</h1>
        <p class="tm-subtitle">Solicitações em andamento que passaram para uma versão nova ao publicar.</p>
      </div>
    </div>

    <div v-if="error" class="tm-note err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><span>{{ error }}</span></div>
    <div v-else-if="list === null" class="tm-panel tm-empty">Carregando...</div>
    <div v-else-if="!list.length" class="tm-panel tm-empty">Nenhuma solicitação foi migrada neste fluxo. A migração é oferecida ao publicar uma versão compatível com as solicitações em andamento.</div>
    <section v-else class="tm-panel">
      <div class="tm-table-wrap">
        <table class="tm-table" style="min-width:0">
          <thead><tr><th>Migração</th><th>Situação</th><th>Solicitações</th><th>Iniciada</th><th /></tr></thead>
          <tbody>
            <tr v-for="m in list" :key="m.id">
              <td class="tm-strong">Para a v{{ m.toVersion }} <span class="tm-muted">(da v{{ m.fromVersion }})</span></td>
              <td><span class="tm-pill" :class="migrationState(m).tone">● {{ migrationState(m).label }}</span></td>
              <td>{{ m.counts.total }}</td>
              <td>{{ fmtDateTime(m.createdAt) }} · {{ requesterName(m) }}</td>
              <td><RouterLink class="tm-btn small" :to="{ name: 'flow-migration', params: { flowKey, id: m.id } }">Abrir relatório</RouterLink></td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</template>
