<script setup lang="ts">
/** Diálogo "Devolver com comentário" (comentário obrigatório para o revisor devolver a revisão). */
import { computed, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import type { DocRevision } from './types'

const props = defineProps<{
  visible: boolean
  revision: DocRevision | null
  busy?: boolean
  error?: string | null
}>()

const emit = defineEmits<{
  'update:visible': [v: boolean]
  submit: [comment: string]
}>()

/** Mesmo mínimo do título da revisão e do contrato do Back-end (3 a 1.000): evita devolver por engano com 1 ou 2 letras. */
const MIN_COMMENT = 3

const comment = ref('')
const text = computed(() => comment.value.trim())
const valid = computed(() => text.value.length >= MIN_COMMENT)

watch(() => props.visible, (open) => {
  if (open) comment.value = ''
})

function onSubmit() {
  if (!valid.value || props.busy) return
  emit('submit', text.value)
}
</script>

<template>
  <Dialog
    :visible="visible"
    modal
    header="Devolver com comentário"
    :style="{ width: 'min(520px, 96vw)' }"
    @update:visible="(v: boolean) => emit('update:visible', v)"
  >
    <p v-if="revision" class="tm-muted" style="margin:0 0 12px;font-size:12.5px;line-height:1.5">
      Rev. {{ revision.number }} · <b>{{ revision.title }}</b>. {{ revision.author.name }} recebe o comentário e pode ajustar o rascunho e pedir novamente.
    </p>

    <div v-if="error" class="tm-note err" role="alert" style="margin:0 0 12px">
      <i class="pi pi-exclamation-triangle" aria-hidden="true" />
      <span>{{ error }}</span>
    </div>

    <div class="tm-field">
      <label for="dv-comment">Comentário <span class="tm-req">*</span></label>
      <textarea
        id="dv-comment"
        v-model="comment"
        rows="5"
        maxlength="1000"
        placeholder="O que precisa mudar para aprovar esta revisão?"
      />
      <div class="tm-hint counter">
        <!-- neutra com o campo vazio; vermelha só depois que a pessoa digitou e ainda não bastou -->
        <span :style="{ color: comment.length && !valid ? '#a13434' : undefined }">Explique o que precisa mudar (mínimo 3 caracteres).</span>
        <span>{{ comment.length }} / 1000</span>
      </div>
    </div>

    <template #footer>
      <button type="button" class="tm-btn" @click="emit('update:visible', false)">Cancelar</button>
      <button type="button" class="tm-btn danger-solid" :disabled="busy || !valid" @click="onSubmit">
        <i class="pi pi-reply" aria-hidden="true" /> Devolver
      </button>
    </template>
  </Dialog>
</template>

<style scoped>
.tm-field label { display: block; font-size: 12px; font-weight: 650; color: #344659; margin-bottom: 4px; }
.tm-field textarea { width: 100%; box-sizing: border-box; font: inherit; font-size: 13px; padding: 8px 10px; border: 1px solid #c4d1dc; border-radius: 7px; resize: vertical; }
.tm-hint.counter { display: flex; justify-content: space-between; margin-top: 4px; }
</style>
