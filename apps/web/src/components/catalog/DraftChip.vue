<script setup lang="ts">
/** "v2 em edição": chip tracejado que leva à aba Em construção */
defineProps<{ version: number | null }>()
defineEmits<{ open: [] }>()
</script>

<template>
  <button class="x-chip" type="button" :aria-label="`Ver a versão ${version} em edição, na aba Em construção`" @click="$emit('open')"><i class="pi pi-pencil" aria-hidden="true" /> v{{ version }} em edição</button>
</template>

<style scoped>
.x-chip { display: inline-flex; align-items: center; gap: 5px; padding: 2px 8px; border: 1px dashed #e3c48e; border-radius: 999px; background: #fffaf0; color: #8a500d; font: inherit; font-size: 11px; font-weight: 650; white-space: nowrap; cursor: pointer; }
.x-chip i { font-size: 10px; }
.x-chip:hover { background: #fff4df; }
.x-chip:focus-visible { outline: 2px solid var(--focus-ring); outline-offset: 2px; }
</style>
