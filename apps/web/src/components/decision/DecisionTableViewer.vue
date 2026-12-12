<script setup lang="ts">
import type { DecisionTableDetail } from '@/components/decision/types'

defineProps<{
  table: DecisionTableDetail
}>()

const emit = defineEmits<{
  openRule: [id: string]
}>()
</script>

<template>
  <div class="decision-viewer">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
      <h2 style="font-size:15px;margin:0;font-weight:700">
        {{ table.name }}<template v-if="table.publishedVersion"> · v{{ table.publishedVersion }}</template>
      </h2>
      <button type="button" class="tm-btn small" @click="emit('openRule', table.id)">
        Abrir a regra
      </button>
    </div>

    <div class="tm-table-wrap">
      <table class="o5-dt">
        <thead>
          <tr>
            <th style="width:36px">#</th>
            <th v-for="inp in table.inputs" :key="inp.key" class="in">{{ inp.label }}</th>
            <th class="out">→ {{ table.output.label }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(r, idx) in table.rows" :key="r.id || idx">
            <td class="n">{{ idx + 1 }}</td>
            <td v-for="inp in table.inputs" :key="inp.key">
              <span v-if="r.conditions[inp.key]">{{ r.conditions[inp.key] }}</span>
              <span v-else class="o5-any">qualquer</span>
            </td>
            <td>{{ r.result }}</td>
          </tr>
          <tr class="def">
            <td class="n">~</td>
            <td v-for="inp in table.inputs" :key="inp.key">
              <span class="o5-any">nenhuma linha casou</span>
            </td>
            <td>{{ table.defaultRow?.result || '—' }}</td>
          </tr>
        </tbody>
      </table>
    </div>

    <div class="tm-note" style="margin-top:14px">
      <i class="pi pi-info-circle" aria-hidden="true" />
      <div>
        <b>Mudar a tabela não exige publicar este fluxo de novo.</b>
        Quando uma nova versão for publicada, as solicitações novas passam a usá-la; as que já decidiram guardam a versão que usaram.
      </div>
    </div>
  </div>
</template>

<style scoped>
@import './decisionTable.css';
.decision-viewer {
  padding: 14px;
}
</style>
