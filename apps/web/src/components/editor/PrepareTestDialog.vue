<script setup lang="ts">
/**
 * Diálogo "Preparando o teste": rascunho salvo e validado · cópia criada · implantando (aria-live), com Cancelar,
 * a variante de implantação reaproveitada e a falha engine_unavailable com "Tentar de novo".
 */
import { computed } from 'vue'
import Dialog from 'primevue/dialog'
import { fmtTime } from '@/composables/format'
import TestPill from './TestPill.vue'

export type PrepareStatus = 'preparing' | 'reused' | 'failed'

const props = defineProps<{
  visible: boolean
  status: PrepareStatus
  /** hora da implantação reaproveitada */
  deployedAt?: string | null
  /** mensagem do servidor quando falha */
  error?: string | null
  /** test_limit: oferece levar à aba Testes */
  errorCode?: string | null
  /** quantas etapas da preparação já terminaram (0 a 3) */
  done: number
}>()
const emit = defineEmits<{ cancel: []; retry: []; seeTests: [] }>()

const steps = computed(() => [
  { label: 'Rascunho salvo e validado', ok: props.done >= 1 },
  { label: 'Cópia criada', ok: props.done >= 2 },
  { label: props.status === 'reused' ? `Reaproveitando a implantação${props.deployedAt ? ` (não mudou desde ${fmtTime(props.deployedAt)})` : ''}` : 'Implantando…', ok: props.done >= 3 },
])
</script>

<template>
  <Dialog :visible="visible" modal :closable="false" :style="{ width: 'min(460px, 96vw)' }" aria-labelledby="prep-title" @update:visible="(v) => { if (!v) emit('cancel') }">
    <template #header>
      <span id="prep-title" class="prep-title">Preparando o teste <TestPill /></span>
    </template>
    <ol class="prep-steps" aria-live="polite">
      <li v-for="(s, i) in steps" :key="i" :class="{ ok: s.ok, now: !s.ok && i === done && status !== 'failed' }">
        <i v-if="s.ok" class="pi pi-check-circle" aria-hidden="true" />
        <span v-else-if="i === done && status !== 'failed'" class="tm-spinner small" aria-hidden="true" />
        <i v-else class="pi pi-circle" aria-hidden="true" />
        <span>{{ s.label }}</span>
      </li>
    </ol>
    <div v-if="status === 'failed'" class="tm-note err" role="alert" style="margin-top:12px"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>{{ error || 'O motor não respondeu; o rascunho continua salvo.' }}</span></div>
    <template #footer>
      <button class="tm-btn" @click="emit('cancel')">{{ status === 'failed' ? 'Fechar' : 'Cancelar' }}</button>
      <button v-if="status === 'failed' && errorCode === 'test_limit'" class="tm-btn primary" @click="emit('seeTests')"><i class="pi pi-bolt" aria-hidden="true" /> Ver meus testes</button>
      <button v-else-if="status === 'failed'" class="tm-btn primary" @click="emit('retry')"><i class="pi pi-refresh" aria-hidden="true" /> Tentar de novo</button>
    </template>
  </Dialog>
</template>

<style scoped>
.prep-title { display: inline-flex; align-items: center; gap: 10px; font-size: 17px; font-weight: 760; }
.prep-steps { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 10px; font-size: 13px; color: #667788; }
.prep-steps li { display: flex; align-items: center; gap: 10px; }
.prep-steps li.ok { color: #344455; }
.prep-steps li.ok i { color: var(--green); }
.prep-steps li.now { color: #253648; font-weight: 650; }
.tm-spinner.small { width: 14px; height: 14px; border-width: 2px; }
</style>
