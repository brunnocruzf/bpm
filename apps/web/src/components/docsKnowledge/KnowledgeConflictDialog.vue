<script setup lang="ts">
import { computed } from 'vue'
import Dialog from 'primevue/dialog'
import KnowledgeDiff from './KnowledgeDiff.vue'
import type { KnowledgeBaseCurrent } from '@/docsKnowledge/catalog'
import { changedHunks, lineDiff } from '@/docsKnowledge/lineDiff'
import { stripTitle } from '@/docsKnowledge/markdownIO'

// Conflito (tela 08): outra pessoa publicou depois da versão em que a edição começou. Três saídas, sem perder texto.
const props = defineProps<{ visible: boolean; current: KnowledgeBaseCurrent | null; mine: string; busy: boolean; copied: boolean }>()
const emit = defineEmits<{ 'update:visible': [boolean]; discard: []; copy: []; force: [] }>()

const hunks = computed(() => (props.current ? changedHunks(lineDiff(stripTitle(props.current.markdown), props.mine), 1) : []))
const who = computed(() => props.current?.updatedBy?.name ?? 'Outra pessoa')
</script>

<template>
  <Dialog append-to="self" :visible="visible" modal :style="{ width: 'min(620px, 94vw)' }" @update:visible="emit('update:visible', $event)">
    <template #header>
      <h2 class="p-dialog-title docs-kb-dialog__title" tabindex="-1" autofocus>Outra pessoa publicou esta página</h2>
    </template>
    <div v-if="current" class="docs-kb-warning" role="alert">
      <strong>{{ who }} publicou a versão {{ current.version }} enquanto você editava.</strong>
      <span>Se você publicar agora, a alteração dessa pessoa será substituída.</span>
    </div>
    <p class="docs-kb-dialog__lead">Em vermelho, o que está publicado agora; em verde, o seu texto.</p>
    <KnowledgeDiff :lines="hunks" />
    <p v-if="copied" class="docs-kb-hint" role="status">Texto copiado. Cole em um lugar seguro antes de descartar.</p>

    <div class="docs-kb-dialog__actions docs-kb-dialog__actions--wrap">
      <button type="button" class="docs-kb-btn" :disabled="busy" @click="emit('discard')">Descartar a minha</button>
      <button type="button" class="docs-kb-btn" :disabled="busy" @click="emit('copy')">Copiar o meu texto</button>
      <button type="button" class="docs-kb-btn docs-kb-btn--primary" :disabled="busy" @click="emit('force')">
        {{ busy ? 'Publicando…' : 'Publicar a minha mesmo assim' }}
      </button>
    </div>
  </Dialog>
</template>
