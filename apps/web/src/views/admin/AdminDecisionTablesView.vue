<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { api, errorMessage } from '@/api/http'
import { useNotify } from '@/composables/notify'
import { fmtDateTime } from '@/composables/format'
import type { DecisionTableSummary } from '@/components/decision/types'

const router = useRouter()
const notify = useNotify()

const loading = ref(true)
const tables = ref<DecisionTableSummary[]>([])

async function load() {
  loading.value = true
  try {
    const res = await api<{ data: DecisionTableSummary[] }>('/admin/decision-tables')
    tables.value = res.data
  } catch (e) {
    notify.error(errorMessage(e), 'Não foi possível carregar as regras de decisão')
  } finally {
    loading.value = false
  }
}

function openTable(id: string) {
  router.push({ name: 'admin-decision-table-detail', params: { id } })
}

function createTable() {
  // Criar uma nova tabela inicial e redirecionar
  router.push({ name: 'admin-decision-table-detail', params: { id: 'new' } })
}

onMounted(() => {
  void load()
})
</script>

<template>
  <div class="tm-page">
    <div class="tm-crumbs">
      <RouterLink :to="{ name: 'catalog' }">Início</RouterLink>
      <span class="sep">›</span>
      <span>Regras de decisão</span>
    </div>

    <div class="tm-heading">
      <div>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
          <h1>Regras de decisão</h1>
        </div>
        <p class="tm-subtitle">
          Tabelas que o negócio edita para decidir um resultado a partir de valores, por exemplo quem aprova conforme o valor.
          Mudar a tabela não exige publicar o fluxo de novo.
        </p>
      </div>
      <div class="tm-actions">
        <button type="button" class="tm-btn primary" @click="createTable">
          <i class="pi pi-plus" aria-hidden="true" /> Nova tabela
        </button>
      </div>
    </div>

    <section class="tm-panel" data-tour="regras-tabela">
      <div class="tm-table-wrap">
        <table class="tm-table" style="min-width:0">
          <thead>
            <tr>
              <th>Tabela</th>
              <th>Entradas → resultado</th>
              <th>Publicada</th>
              <th>Rascunho</th>
              <th>Usada em</th>
              <th>Atualizada</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="t in tables" :key="t.id" class="clickable" @click="openTable(t.id)">
              <td>
                <b>{{ t.name }}</b>
                <div v-if="t.description" class="tm-flow-sub">{{ t.description }}</div>
              </td>
              <td>{{ t.columnsSummary }}</td>
              <td>
                <span v-if="t.publishedVersion" class="tm-pill green">v{{ t.publishedVersion }}</span>
                <span v-else class="tm-pill neutral">Sem versão publicada</span>
              </td>
              <td>
                <span v-if="t.hasDraft" class="tm-pill amber">v{{ t.draftVersion }} em edição</span>
                <span v-else class="o5-muted">—</span>
              </td>
              <td>{{ t.usedInFlowsCount ? `${t.usedInFlowsCount} ${t.usedInFlowsCount === 1 ? 'fluxo' : 'fluxos'}` : '—' }}</td>
              <td>{{ fmtDateTime(t.updatedAt) }}</td>
            </tr>
            <tr v-if="!loading && !tables.length">
              <td colspan="6" class="tm-muted" style="text-align:center;padding:24px">
                Nenhuma regra de decisão cadastrada. Clique em "Nova tabela" para começar.
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <div style="margin-top:12px">
      <div class="tm-note">
        <i class="pi pi-info-circle" aria-hidden="true" />
        <div>Tabelas de decisão versionadas e independentes do ciclo de vida dos fluxos.</div>
      </div>
    </div>
  </div>
</template>

<style scoped>
@import '@/components/decision/decisionTable.css';
.clickable {
  cursor: pointer;
}
.clickable:hover td {
  background: #f8fafc;
}
</style>
