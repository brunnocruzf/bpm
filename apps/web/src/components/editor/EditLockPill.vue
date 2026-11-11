<script setup lang="ts">
/** Etiqueta ao lado de "Rascunho vN": quem está com a edição. Estado sempre com ícone e texto, nunca só cor. */
import { computed } from 'vue'
import type { EditMode } from '@/composables/useEditLock'

const props = defineProps<{ mode: EditMode; holder?: string | null; expiring?: boolean; minutesLeft?: number }>()

const info = computed(() => {
  switch (props.mode) {
    case 'mine':
      return props.expiring
        ? { tone: 'amber', icon: 'pi-clock', text: `Sua edição libera em ${props.minutesLeft ?? 2} min` }
        : { tone: 'brand', icon: 'pi-lock', text: 'Em edição por você' }
    case 'other': return { tone: 'amber', icon: 'pi-lock', text: `Em edição por ${props.holder ?? 'outra pessoa'}` }
    case 'other-tab': return { tone: 'amber', icon: 'pi-lock', text: 'Em edição por você, em outra aba' }
    case 'lost': return { tone: 'red', icon: 'pi-lock', text: `Edição assumida por ${props.holder ?? 'outra pessoa'}` }
    case 'free': return { tone: 'neutral', icon: 'pi-lock-open', text: 'Rascunho livre' }
    default: return null
  }
})
</script>

<template>
  <span v-if="info" class="tm-pill" :class="info.tone"><i class="pi" :class="info.icon" aria-hidden="true" /> {{ info.text }}</span>
</template>
