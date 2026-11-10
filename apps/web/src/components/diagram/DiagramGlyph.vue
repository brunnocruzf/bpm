<script setup lang="ts">
import type { GlyphKind } from './interactions'

// Mesmo desenho e mesmas classes (diagram.scss) dos ícones da legenda.
const GLYPHS: Record<GlyphKind, string> = {
  human: '<rect x="4" y="4" width="22" height="14" rx="4" class="human"/><circle cx="9" cy="9" r="2" class="human-icon"/><path d="M6 15c0-3 6-3 6 0" class="human-icon"/>',
  service: '<rect x="4" y="4" width="22" height="14" rx="4" class="service"/><circle cx="10" cy="11" r="3" class="service-icon"/><path d="M10 6v2m0 6v2m-5-5h2m6 0h2m-9-3 2 2m4 4 2 2m0-8-2 2m-4 4-2 2" class="service-icon"/>',
  decision: '<path d="M15 2 25 11 15 20 5 11Z" class="decision"/><path d="m12 8 6 6m0-6-6 6" class="decision-mark"/>',
  parallel: '<path d="M15 2 25 11 15 20 5 11Z" class="decision"/><path d="M15 6v10m-5-5h10" class="decision-mark"/>',
  timer: '<circle cx="15" cy="11" r="8" class="timer"/><path d="M15 6v5l3 2" class="timer-mark"/>',
  start: '<circle cx="15" cy="11" r="8" class="positive"/>',
  positive: '<circle cx="15" cy="11" r="8" class="positive"/><circle cx="15" cy="11" r="3" class="positive-fill"/>',
  negative: '<circle cx="15" cy="11" r="8" class="negative"/><circle cx="15" cy="11" r="3" class="negative-fill"/>',
  neutral: '<circle cx="15" cy="11" r="8" class="neutral"/>',
}
defineProps<{ kind: GlyphKind }>()
</script>

<template>
  <svg class="tm-legend-icon dg-glyph" viewBox="0 0 30 22" aria-hidden="true" v-html="GLYPHS[kind] ?? GLYPHS.neutral" />
</template>
