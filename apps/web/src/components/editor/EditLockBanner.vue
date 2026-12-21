<script setup lang="ts">
/** Faixa de aviso da edição exclusiva, nos textos do desenho aprovado (telas 1, 2 e 4). */
import { computed } from 'vue'
import type { EditState } from '@/api/types'
import type { EditMode } from '@/composables/useEditLock'
import { fmtTime } from '@/composables/format'

const props = defineProps<{
  mode: EditMode
  edit: EditState | null
  lost?: { by: string; at: Date } | null
  freed?: boolean
  notifying?: boolean
  /** havia formulário não salvo quando a edição foi assumida */
  unsavedForm?: string | null
  /**
   * Sem a margem negativa no alto. O editor de fluxos puxa a faixa para cima para ela encostar no cabeçalho; quando ela
   * divide a linha com botões (documentação de processo), a margem a deixa 6 px acima deles.
   */
  flush?: boolean
  /** Nome do botão que assume a edição, para o texto "Clique em …" (no documento é "Editar rascunho"). */
  editLabel?: string
}>()
const emit = defineEmits<{ release: []; history: []; takeover: []; edit: []; notify: []; copyJson: [] }>()

const since = computed(() => fmtTime(props.edit?.since))
const holder = computed(() => props.edit?.holder?.name ?? 'Outra pessoa')
const label = computed(() => props.editLabel ?? 'Editar')
/** margem de cima das faixas: -6px puxa para cima; `flush` zera */
const top = computed(() => (props.flush ? '0' : '-6px'))
</script>

<template>
  <div v-if="mode === 'mine'" class="tm-note compact" :style="{ margin: `${top} 0 12px` }">
    <i class="pi pi-lock" aria-hidden="true" />
    <span>Você está com a edição desde {{ since }} · libera após 15 min sem atividade · <button class="tm-link-btn" @click="emit('history')">histórico</button></span>
  </div>

  <div v-else-if="mode === 'other' || mode === 'other-tab'" class="tm-note warn" role="status" :style="{ margin: `${top} 0 14px` }">
    <i class="pi pi-lock" aria-hidden="true" />
    <span v-if="mode === 'other-tab'">Você já está editando este rascunho em outra aba, desde {{ since }}. Aqui você pode ver tudo, mas não alterar. Use <b>Continuar aqui</b> para passar a edição para esta aba.</span>
    <span v-else-if="freed"><b>O rascunho foi liberado.</b> Clique em <b>{{ label }}</b> para assumir a edição.</span>
    <span v-else><b>{{ holder }}</b> está editando este rascunho desde {{ since }}<template v-if="edit?.lastActivityAt"> (última atividade às {{ fmtTime(edit.lastActivityAt) }})</template>. Você pode ver tudo, mas não pode alterar nada agora. Avise-me quando liberar{{ edit?.canTakeOver ? ', ou assuma a edição se for urgente' : '' }}.</span>
  </div>

  <div v-else-if="mode === 'free'" class="tm-note" role="status" :style="{ margin: `${top} 0 14px` }">
    <i class="pi pi-lock-open" aria-hidden="true" />
    <span><b>O rascunho foi liberado.</b> Clique em <b>{{ label }}</b> para assumir a edição.</span>
  </div>

  <div v-else-if="mode === 'lost' && lost" class="tm-note err" role="alert" :style="{ margin: `${top} 0 14px` }">
    <i class="pi pi-exclamation-triangle" aria-hidden="true" />
    <span><b>{{ lost.by }} assumiu a edição deste rascunho às {{ fmtTime(lost.at) }}.</b> Tudo o que você salvou até então está no histórico.<template v-if="unsavedForm"> O que você ainda não tinha salvo no formulário <b>"{{ unsavedForm }}"</b> não foi guardado.</template></span>
    <span class="tm-actions">
      <button v-if="unsavedForm" class="tm-btn small" @click="emit('copyJson')"><i class="pi pi-copy" aria-hidden="true" /> Copiar JSON do formulário</button>
      <button class="tm-btn small" @click="emit('history')"><i class="pi pi-history" aria-hidden="true" /> Ver histórico</button>
    </span>
  </div>
</template>

<style scoped>
.compact { align-items: center; padding: 6px 12px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.compact > i { margin-top: 0; }
.compact > span { min-width: 0; overflow: hidden; text-overflow: ellipsis; }
</style>
