<script setup lang="ts">
/** Aviso fixo de inatividade (tela 5): a edição será liberada em 2 minutos. */
defineProps<{ visible: boolean }>()
const emit = defineEmits<{ keep: []; release: [] }>()
</script>

<template>
  <!-- Fora de #app (irmão dele no body): com o cartão do diagrama ampliado a página fica inert,
       e o aviso de trava ociosa precisa continuar visível E usável, como os diálogos do app. -->
  <Teleport to="body">
    <div v-if="visible" class="idle-notice" role="alert">
      <strong><i class="pi pi-clock" aria-hidden="true" /> Você está sem atividade há 13 minutos</strong>
      <p>Para outras pessoas poderem editar, a edição deste rascunho será liberada em 2 minutos. O que você salvou não se perde.</p>
      <div class="tm-actions">
        <button class="tm-btn small primary" @click="emit('keep')">Continuar editando</button>
        <button class="tm-btn small" @click="emit('release')">Liberar agora</button>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.idle-notice { position: fixed; right: 28px; bottom: 28px; z-index: 1100; width: min(360px, calc(100vw - 32px)); padding: 14px 16px; border: 1px solid var(--line); border-left: 4px solid var(--amber); border-radius: 10px; background: #fff; box-shadow: 0 12px 34px rgba(25, 46, 68, 0.18); color: #344455; font-size: 12px; line-height: 1.5; }
.idle-notice strong { display: block; color: var(--amber); font-size: 13px; }
.idle-notice strong i { margin-right: 6px; }
.idle-notice p { margin: 6px 0 12px; }
@media (prefers-reduced-motion: no-preference) { .idle-notice { animation: idle-in 0.18s ease-out; } }
@keyframes idle-in { from { opacity: 0; transform: translateY(8px); } }
</style>
