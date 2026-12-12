<script setup lang="ts">
/**
 * Configurações → Autenticação — usuários e grupos (ADR-0034). Mesmo seletor da página de login; a importação de
 * usuários e grupos existe hoje só para o Microsoft Entra ID (Graph). Para o Google as pessoas são cadastradas à mão.
 */
import { configuringProvider } from '@/composables/authProvider'
import IdentityProviderPicker from '@/components/settings/IdentityProviderPicker.vue'
import DirectorySettings from './DirectorySettings.vue'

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
    <section v-else-if="configuringProvider === 'google'" class="tm-panel">
      <div class="tm-panel-head"><div class="tm-panel-title">Google Workspace — usuários e grupos</div></div>
      <div class="tm-panel-body">
        <p class="tm-note" role="note" style="margin-top:0"><i class="pi pi-info-circle" aria-hidden="true" /><span>
          A importação de usuários e grupos do Google (Admin SDK Directory API) <strong>ainda não está disponível</strong>. Enquanto isso, o acesso é por cadastro.
        </span></p>
        <ul class="how">
          <li>Cadastre cada pessoa pelo comando <code>php artisan bpm:google-user &lt;e-mail&gt;</code> no servidor, ou ligue "criar a conta no primeiro acesso" em <strong>Autenticação — login da aplicação</strong>.</li>
          <li>Papéis, raias e grupos são concedidos nas telas de Administração, como para qualquer usuário. O Google não envia papéis nem grupos no login.</li>
          <li>Quem não está cadastrado é recusado, mesmo com conta válida do domínio.</li>
        </ul>
      </div>
    </section>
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
.how { margin: 0; padding-left: 18px; display: flex; flex-direction: column; gap: 6px; font-size: 13px; }
code { font-size: 11px; background: #eef2f5; padding: 1px 4px; border-radius: 4px; }
</style>
