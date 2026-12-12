<script setup lang="ts">
import { computed } from 'vue'
import { resolveFlowIcon } from './flowIcons'

/** Ícone do fluxo no catálogo (cartão e lista). Id nulo, vazio ou desconhecido mostra o padrão. */
const props = withDefaults(defineProps<{ icon?: string | null; size?: number }>(), { icon: null, size: 18 })
const component = computed(() => resolveFlowIcon(props.icon))
</script>

<template>
  <component :is="component" class="lu" :size="size" :stroke-width="2" aria-hidden="true" />
</template>
