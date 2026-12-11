<script setup lang="ts">
/** Texto do agente em blocos (parágrafos, listas e títulos curtos). Nunca HTML: tudo é escapado. */
import { computed } from 'vue'
import { textBlocks } from './agentText'

const props = defineProps<{ text: string | null | undefined }>()
const blocks = computed(() => textBlocks(props.text))
</script>

<template>
  <!-- display: contents: os blocos entram no grid de quem usa (mensagem do agente, premissas), com o espaçamento dele -->
  <div class="ag-text">
    <template v-for="(b, i) in blocks" :key="i">
      <h4 v-if="b.kind === 'h'">{{ b.text }}</h4>
      <p v-else-if="b.kind === 'p'">{{ b.text }}</p>
      <ul v-else><li v-for="(li, j) in b.items" :key="j">{{ li }}</li></ul>
    </template>
  </div>
</template>

<style scoped>
.ag-text { display: contents; }
.ag-text p { margin: 0; }
.ag-text ul { margin: 0; padding-left: 18px; }
.ag-text li { margin: 2px 0; }
.ag-text h4 { margin: 4px 0 -4px; font-size: 12px; color: #43566a; }
</style>
