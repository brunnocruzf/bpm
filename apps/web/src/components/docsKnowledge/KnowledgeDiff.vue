<script setup lang="ts">
import type { DiffLine } from '@/docsKnowledge/lineDiff'

// Diferença em linhas: acrescentadas e removidas com a cor E com a marca (+ / −) e um texto para leitor de tela.
defineProps<{ lines: DiffLine[] }>()

const mark = (kind: DiffLine['kind']) => (kind === 'add' ? '+' : kind === 'del' ? '−' : '')
const spoken = (kind: DiffLine['kind']) => (kind === 'add' ? 'Acrescentada: ' : kind === 'del' ? 'Removida: ' : '')
</script>

<template>
  <div class="docs-kb-diff" role="group" aria-label="Diferença do texto">
    <div v-for="(line, i) in lines" :key="i" class="docs-kb-diff__line" :class="`is-${line.kind}`">
      <span class="docs-kb-diff__mark" aria-hidden="true">{{ mark(line.kind) }}</span>
      <span class="docs-kb-visually-hidden">{{ spoken(line.kind) }}</span>
      <span class="docs-kb-diff__text">{{ line.text || ' ' }}</span>
    </div>
  </div>
</template>
