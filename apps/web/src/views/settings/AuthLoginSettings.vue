<script setup lang="ts">
/**
 * Configurações → Autenticação — login da aplicação (ADR-0043). A página não nasce com o nome de um provedor: a pessoa
 * escolhe entre Microsoft Entra ID e Google Workspace, e só então vê a configuração daquele provedor.
 */
import { configuringProvider } from '@/composables/authProvider'
import IdentityProviderPicker from '@/components/settings/IdentityProviderPicker.vue'
import EntraAuthSettings from './EntraAuthSettings.vue'
import GoogleAuthSettings from './GoogleAuthSettings.vue'

const emit = defineEmits<{ changed: [] }>()
</script>

<template>
  <div class="tm-heading" style="margin-top:0">
    <div>
      <h1>Autenticação — login da aplicação</h1>
      <p class="tm-subtitle">Escolha como as pessoas desta organização entram no BPM. O servidor valida cada login; a tela só guarda parâmetros públicos, nunca segredos.</p>
    </div>
  </div>

  <IdentityProviderPicker @changed="emit('changed')" />

  <div class="provider-body">
    <EntraAuthSettings v-if="configuringProvider === 'entra'" :key="'entra'" @changed="emit('changed')" />
    <GoogleAuthSettings v-else-if="configuringProvider === 'google'" :key="'google'" @changed="emit('changed')" />
    <p v-else-if="configuringProvider === 'none'" class="tm-note" role="note">
      <i class="pi pi-info-circle" aria-hidden="true" /><span>Sem provedor corporativo não há nada a configurar aqui. As contas locais ficam em Administração → Usuários e o SuperAdmin de emergência em <code>/superadmin</code>.</span>
    </p>
    <p v-else class="tm-note" role="note">
      <i class="pi pi-arrow-up" aria-hidden="true" /><span>Escolha um provedor acima para ver e editar a configuração dele.</span>
    </p>
  </div>
</template>

<style scoped>
.provider-body { margin-top: 18px; }
code { font-size: 11px; background: #eef2f5; padding: 1px 4px; border-radius: 4px; }
</style>
