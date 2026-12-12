<script setup lang="ts">
/** Confirmação de "Assumir edição" (tela 3): a outra pessoa perde a edição na hora. */
import { computed } from 'vue'
import Dialog from 'primevue/dialog'
import type { EditState } from '@/api/types'
import { fmtTime } from '@/composables/format'

const props = defineProps<{ visible: boolean; edit: EditState | null; busy?: boolean }>()
const emit = defineEmits<{ 'update:visible': [v: boolean]; confirm: [] }>()

const name = computed(() => props.edit?.holder?.name ?? 'Outra pessoa')
const idleMin = computed(() => {
  const at = props.edit?.lastActivityAt
  return at ? Math.max(0, Math.round((Date.now() - new Date(at).getTime()) / 60_000)) : null
})
</script>

<template>
  <Dialog :visible="visible" modal header="Assumir a edição do rascunho?" :style="{ width: 'min(540px, 96vw)' }" @update:visible="(v) => emit('update:visible', v)">
    <p style="margin:0 0 10px"><b>{{ name }}</b> está com este rascunho desde {{ fmtTime(edit?.since) }}<template v-if="idleMin !== null"> e esteve ativa há {{ idleMin }} {{ idleMin === 1 ? 'minuto' : 'minutos' }}</template>.</p>
    <p style="margin:0 0 10px">Ao assumir, {{ name }} perde a edição na hora e é avisada. O que já foi salvo continua no histórico, mas <b>alterações de formulário ainda não salvas serão perdidas</b>.</p>
    <p style="margin:0;color:#667587">Prefere esperar? Use <b>Avisar quando liberar</b>.</p>
    <template #footer>
      <button class="tm-btn" @click="emit('update:visible', false)">Cancelar</button>
      <button class="tm-btn warn" :disabled="busy" @click="emit('confirm')"><i class="pi pi-lock-open" aria-hidden="true" /> Assumir edição</button>
    </template>
  </Dialog>
</template>
