<script setup lang="ts">
/** Etiqueta TESTE ao lado do número da instância (ícone e texto, nunca só cor). */
</script>

<template>
  <span class="test-pill"><i class="pi pi-bolt" aria-hidden="true" /> TESTE</span>
</template>

<style scoped>
/* a marca precisa ser inconfundível: violeta sólido, texto branco (contraste ~9:1) */
.test-pill { display: inline-flex; align-items: center; gap: 5px; padding: 3px 9px; border-radius: 999px; background: #5a3d86; color: #fff; font-size: 11px; font-weight: 800; letter-spacing: 0.04em; white-space: nowrap; }
</style>
