<script setup lang="ts">
/** Faixa "MODO TESTE": presente em toda tela que mostra uma instância de teste. Estado nunca só por cor (ícone e texto). */
</script>

<template>
  <div class="test-banner" role="status">
    <span class="mark" aria-hidden="true"><i class="pi pi-bolt" /></span>
    <span><b>MODO TESTE.</b> Nada é publicado · e-mails só para você · integrações API simuladas · consultas de leitura são reais.</span>
  </div>
</template>

<style scoped>
.test-banner { display: flex; align-items: center; gap: 10px; padding: 8px 14px; border: 1px solid #d9c9ee; border-radius: 9px; background: #f1ebf9; color: #3f2a66; font-size: 12px; line-height: 1.5; }
.mark { flex: none; display: grid; place-items: center; width: 26px; height: 26px; border-radius: 7px; background: #5a3d86; color: #fff; }
</style>
