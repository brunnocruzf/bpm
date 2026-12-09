<script setup lang="ts">
// Alfinete de fixar: contorno com a agulha cheia, inclinado 45°; herda a cor do texto (currentColor).
</script>

<template>
  <svg class="pin-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
    <g transform="rotate(45 12 12)">
      <path d="M8.9 3.5h6.2a.9.9 0 0 1 .9.9v1.2l-1.2 1v3.6l1.5 1.5c.4.4.8.6 1.2.6a1.2 1.2 0 0 1 0 2.4H6.5a1.2 1.2 0 0 1 0-2.4c.4 0 .8-.2 1.2-.6l1.5-1.5V6.6l-1.2-1V4.4a.9.9 0 0 1 .9-.9z" />
      <path d="M10.8 15.1h2.4L12 21.6z" fill="currentColor" />
    </g>
  </svg>
</template>

<style scoped>
.pin-ico { width: 15px; height: 15px; flex: none; display: inline-block; vertical-align: -2px; }
</style>
