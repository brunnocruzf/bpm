<script setup lang="ts">
import { ref } from 'vue'
import { useAreaAdmin } from './useAreaAdmin'

/** O "⋯" da linha de uma área na barra lateral. É irmão do link (nunca dentro dele); o toque não abre a área. */
const props = defineProps<{ area: string }>()
const areaAdmin = useAreaAdmin()
const button = ref<HTMLButtonElement | null>(null)

function toggle() {
  const open = areaAdmin.menu?.area === props.area
  if (open) areaAdmin.closeMenu(true)
  else if (button.value) areaAdmin.openMenu(props.area, button.value)
}
</script>

<template>
  <button
    ref="button" class="ar-more" type="button" :aria-label="`Opções da área ${area}`" aria-haspopup="menu"
    :aria-expanded="areaAdmin.menu?.area === area" :data-area-more="area" @click.stop.prevent="toggle" @keydown.down.prevent="!areaAdmin.menu && toggle()"
  >
    <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="1.9" /><circle cx="12" cy="12" r="1.9" /><circle cx="19" cy="12" r="1.9" /></svg>
  </button>
</template>
