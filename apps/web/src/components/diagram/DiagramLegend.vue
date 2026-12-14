<script setup lang="ts">
defineProps<{ tracking?: boolean }>()

const items = [
  ['human', 'Tarefa de pessoa'],
  ['service', 'Integração (sistema)'],
  ['decision', 'Decisão'],
  ['parallel', 'Caminhos paralelos'],
  ['timer', 'Timer'],
  ['start', 'Início'],
  ['positive', 'Fim concluído'],
  ['negative', 'Fim reprovado ou cancelado'],
  ['neutral', 'Fim de um ramo'],
  ['negative-flow', 'Caminho até reprovação ou cancelamento'],
  ['return', 'Retorno a uma etapa anterior'],
  ['default', 'Caminho padrão (caso contrário)'],
  ['number', 'Nº da etapa na lista'],
  ['deadline', 'Prazo da tarefa'],
] as const
</script>

<template>
  <div v-if="tracking" class="tm-diagram-tracking-legend">
    Azul: etapas atuais · verde: concluídas · apagadas: ainda não alcançadas
  </div>
  <section v-else class="tm-diagram-legend" aria-label="Legenda">
    <h3>Legenda</h3>
    <ul>
      <li v-for="[kind, label] in items" :key="kind">
        <svg class="tm-legend-icon" viewBox="0 0 30 22" aria-hidden="true">
          <template v-if="kind === 'human'"><rect x="4" y="4" width="22" height="14" rx="4" class="human"/><circle cx="9" cy="9" r="2" class="human-icon"/><path d="M6 15c0-3 6-3 6 0" class="human-icon"/></template>
          <template v-else-if="kind === 'service'"><rect x="4" y="4" width="22" height="14" rx="4" class="service"/><circle cx="10" cy="11" r="3" class="service-icon"/><path d="M10 6v2m0 6v2m-5-5h2m6 0h2m-9-3 2 2m4 4 2 2m0-8-2 2m-4 4-2 2" class="service-icon"/></template>
          <template v-else-if="kind === 'decision'"><path d="M15 2 25 11 15 20 5 11Z" class="decision"/><path d="m12 8 6 6m0-6-6 6" class="decision-mark"/></template>
          <template v-else-if="kind === 'parallel'"><path d="M15 2 25 11 15 20 5 11Z" class="decision"/><path d="M15 6v10m-5-5h10" class="decision-mark"/></template>
          <template v-else-if="kind === 'timer'"><circle cx="15" cy="11" r="8" class="timer"/><path d="M15 6v5l3 2" class="timer-mark"/></template>
          <template v-else-if="kind === 'start'"><circle cx="15" cy="11" r="8" class="positive"/></template>
          <template v-else-if="kind === 'positive'"><circle cx="15" cy="11" r="8" class="positive"/><circle cx="15" cy="11" r="3" class="positive-fill"/></template>
          <template v-else-if="kind === 'negative'"><circle cx="15" cy="11" r="8" class="negative"/><circle cx="15" cy="11" r="3" class="negative-fill"/></template>
          <template v-else-if="kind === 'neutral'"><circle cx="15" cy="11" r="8" class="neutral"/></template>
          <template v-else-if="kind === 'negative-flow'"><path d="M2 11h21m-5-4 5 4-5 4" class="negative-line"/></template>
          <template v-else-if="kind === 'return'"><path d="M26 6H9a5 5 0 0 0 0 10h3m-4-4 4 4-4 4" class="return-line"/></template>
          <template v-else-if="kind === 'default'"><path d="M2 11h24" class="default-line"/><path d="m8 15 8-8" class="default-line"/></template>
          <template v-else-if="kind === 'number'"><circle cx="21" cy="8" r="7" class="number"/><text x="21" y="11" text-anchor="middle">3</text></template>
          <template v-else><rect x="3" y="7" width="24" height="11" rx="6" class="deadline"/><circle cx="9" cy="12.5" r="3" class="deadline-icon"/><path d="M9 10.5v2l1.4.8" class="deadline-icon"/></template>
        </svg>
        <span>{{ label }}</span>
      </li>
    </ul>
  </section>
</template>
