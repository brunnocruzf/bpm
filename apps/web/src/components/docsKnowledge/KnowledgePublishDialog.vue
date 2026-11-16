<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import KnowledgeDiff from './KnowledgeDiff.vue'
import { changedHunks, hasChanges, lineDiff } from '@/docsKnowledge/lineDiff'

// Publicar alterações (tela 07): mostra o que muda e pede a nota "O que mudou?" (opcional).
const props = defineProps<{
  visible: boolean
  before: string
  after: string
  /** Mudanças que não estão no texto (título, grupo, endereço, posição), uma frase cada. */
  propertyChanges: string[]
  busy: boolean
  error: string
}>()
const emit = defineEmits<{ 'update:visible': [boolean]; confirm: [note: string] }>()

const note = ref('')
const diff = computed(() => lineDiff(props.before, props.after))
const hunks = computed(() => changedHunks(diff.value, 1))

watch(() => props.visible, (open) => { if (open) note.value = '' })
</script>

<template>
  <Dialog append-to="self" :visible="visible" modal header="Publicar alterações" :style="{ width: 'min(600px, 94vw)' }" @update:visible="emit('update:visible', $event)">
    <p class="docs-kb-dialog__lead">
      Quem abrir a página, inclusive sem entrar no BPM, passa a ver a versão nova. A versão anterior fica guardada no histórico.
    </p>
    <ul v-if="propertyChanges.length" class="docs-kb-changes">
      <li v-for="c in propertyChanges" :key="c">{{ c }}</li>
    </ul>
    <KnowledgeDiff v-if="hasChanges(diff)" :lines="hunks" />
    <p v-else-if="!propertyChanges.length" class="docs-kb-dialog__lead">O texto não mudou.</p>

    <label class="docs-kb-field" for="docs-kb-note">O que mudou? (opcional)</label>
    <textarea id="docs-kb-note" v-model="note" class="docs-kb-input" rows="3" maxlength="300" placeholder="Ex.: corrigi o nome do menu" autofocus />
    <p class="docs-kb-hint">Aparece no histórico, para quem editar depois de você.</p>
    <p v-if="error" class="docs-kb-dialog__error" role="alert">{{ error }}</p>

    <div class="docs-kb-dialog__actions">
      <button type="button" class="docs-kb-btn" @click="emit('update:visible', false)">Voltar a editar</button>
      <button type="button" class="docs-kb-btn docs-kb-btn--primary" :disabled="busy" @click="emit('confirm', note.trim())">
        <i class="pi pi-check" aria-hidden="true" /> {{ busy ? 'Publicando…' : 'Publicar' }}
      </button>
    </div>
  </Dialog>
</template>
