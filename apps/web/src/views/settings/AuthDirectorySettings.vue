<script setup lang="ts">
/**
 * Configurações → Autenticação — usuários e grupos (ADR-0039/0035). Mesmo seletor da página de login; a importação
 * existe para o Microsoft Entra ID (Graph, com delta) e para o Google Workspace (Admin SDK, enumeração completa).
 */
import { configuringProvider } from '@/composables/authProvider'
import IdentityProviderPicker from '@/components/settings/IdentityProviderPicker.vue'
import DirectorySettings from './DirectorySettings.vue'
import GoogleDirectorySettings from './GoogleDirectorySettings.vue'

const emit = defineEmits<{ changed: [] }>()
</script>

<template>
  <div class="tm-heading" style="margin-top:0">
    <div>
      <h1>Autenticação — usuários e grupos</h1>
      <p class="tm-subtitle">De onde vêm as pessoas, os grupos e as raias da organização. A importação automática depende do provedor escolhido.</p>
    </div>
  </div>

  <IdentityProviderPicker @changed="emit('changed')" />

  <div class="provider-body">
    <DirectorySettings v-if="configuringProvider === 'entra'" :key="'entra'" @changed="emit('changed')" />
    <GoogleDirectorySettings v-else-if="configuringProvider === 'google'" :key="'google'" @changed="emit('changed')" />
    <p v-else-if="configuringProvider === 'none'" class="tm-note" role="note">
      <i class="pi pi-info-circle" aria-hidden="true" /><span>Sem provedor corporativo não há importação. As pessoas entram por conta local ou SuperAdmin.</span>
    </p>
    <p v-else class="tm-note" role="note">
      <i class="pi pi-arrow-up" aria-hidden="true" /><span>Escolha um provedor acima para ver a origem de usuários e grupos dele.</span>
    </p>
  </div>
</template>

<style scoped>
.provider-body { margin-top: 18px; }
</style>
