<script setup lang="ts">
/**
 * Login Google Workspace (ADR-0043): só parâmetros públicos (client ID e domínios do Workspace). A ativação segue o
 * mesmo rito do Entra: descoberta OIDC real + teste de login real nesta versão da configuração.
 */
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { api, errorMessage } from '@/api/http'
import { renderGoogleButton } from '@/auth/google'
import { useSetting } from '@/composables/useSetting'
import SettingHeader from '@/components/settings/SettingHeader.vue'

const emit = defineEmits<{ changed: [] }>()
const { setting, saving, err, load, save, action } = useSetting<any>('google/auth')
const origin = window.location.origin
const inUse = ref(false)
const testHost = ref<HTMLElement>()
const testError = ref('')
const testing = ref(false)

const form = reactive({
  clientId: '', allowedDomains: '', autoProvision: false,
  checklist: { project: false, consentInternal: false, scopesBasic: false, webClient: false, origins: false } as Record<string, boolean>,
})

const CHECKLIST: { key: string; label: string }[] = [
  { key: 'project', label: 'Projeto no Google Cloud dentro da organização do Workspace.' },
  { key: 'consentInternal', label: 'Tela de consentimento OAuth do tipo Interno (só contas do seu Workspace).' },
  { key: 'scopesBasic', label: 'Escopos apenas openid, e-mail e perfil (nenhum escopo sensível).' },
  { key: 'webClient', label: 'ID do cliente OAuth criado como "Aplicativo da Web" (sem client secret neste fluxo).' },
  { key: 'origins', label: 'O endereço desta aplicação consta em "Origens JavaScript autorizadas" do cliente (sem URI de redirecionamento).' },
]

const lines = (v: string) => v.split(/[\n,;\s]+/).map((s) => s.trim()).filter(Boolean)

function fill() {
  const v = setting.value?.value
  if (!v) return
  Object.assign(form, { clientId: v.clientId, allowedDomains: (v.allowedDomains ?? []).join('\n'), autoProvision: !!v.autoProvision, checklist: { ...form.checklist, ...(v.checklist ?? {}) } })
}
watch(setting, () => { fill(); void mountTestButton() })

onMounted(async () => {
  await load()
  try { inUse.value = await providerInUse() } catch { inUse.value = false }
})

async function providerInUse(): Promise<boolean> {
  const p = await api<{ value: { chosen: boolean; effective: string } }>('/admin/settings/identity/provider')
  return p.value.chosen && p.value.effective === 'google'
}

async function submit() {
  if (await save({ clientId: form.clientId, allowedDomains: lines(form.allowedDomains), autoProvision: form.autoProvision, checklist: form.checklist })) emit('changed')
}

async function discover() {
  if (await action('google/auth/validate')) emit('changed')
}

/** O botão do Google fica na página de teste: o ID token obtido é enviado uma vez ao servidor e descartado. */
async function mountTestButton() {
  const clientId = setting.value?.value?.clientId
  if (!clientId || setting.value?.status === 'incomplete' || !testHost.value) return
  testError.value = ''
  try {
    await renderGoogleButton(testHost.value, { clientId, hostedDomain: null }, (credential) => { void tokenTest(credential) })
  } catch (e) {
    testError.value = errorMessage(e)
  }
}

async function tokenTest(credential: string) {
  testing.value = true
  try {
    if (await action('google/auth/token-test', { credential })) emit('changed')
  } finally {
    testing.value = false
  }
}

async function activate() {
  if (await action('google/auth/activate', {}, 'Configuração do Google ativada. Ela já está pronta para ser usada como provedor.')) emit('changed')
}
async function deactivate() {
  if (await action('google/auth/deactivate', {}, 'Configuração do Google desativada.')) emit('changed')
}
const canActivate = computed(() => setting.value?.status === 'configured' && setting.value?.lastValidation?.code === 'token_ok' && !setting.value?.activatedAt)
const locked = computed(() => inUse.value)
</script>

<template>
  <SettingHeader :setting="setting" title="Google Workspace — login da aplicação" subtitle="O botão do Google devolve um ID token; a API o valida (assinatura, emissor, client ID, domínio do Workspace) e o troca por uma sessão do BPM. Somente parâmetros públicos: não há client secret." />

  <div v-if="locked" class="tm-note err" role="status" style="margin-top:0">
    <i class="pi pi-lock" aria-hidden="true" /><span>O Google Workspace é o provedor em uso. Para alterar esta configuração, escolha outro provedor acima; senão o login ficaria sem configuração.</span>
  </div>
  <div class="tm-note" style="margin-top:0"><i class="pi pi-info-circle" aria-hidden="true" /><span>
    O Google não entrega papéis nem grupos: <strong>só entra quem já tem conta</strong> no BPM (cadastrada pelo administrador). Com "criar conta no primeiro acesso" ligado, qualquer pessoa do domínio ganha uma conta com os papéis padrão.
  </span></div>

  <div class="grid">
    <section class="tm-panel">
      <div class="tm-panel-head"><div class="tm-panel-title">Parâmetros (não secretos)</div></div>
      <div class="tm-panel-body">
        <div class="tm-field"><label for="g-client">ID do cliente (Google Cloud) <span class="tm-req">*</span></label>
          <input id="g-client" v-model="form.clientId" :disabled="locked" placeholder="123456789012-abc….apps.googleusercontent.com" spellcheck="false" />
          <div v-if="err('clientId')" class="tm-hint err">{{ err('clientId') }}</div></div>
        <div class="tm-field"><label for="g-domains">Domínios do Workspace aceitos (um por linha) <span class="tm-req">*</span></label>
          <textarea id="g-domains" v-model="form.allowedDomains" :disabled="locked" placeholder="suaempresa.com.br" spellcheck="false" />
          <div class="tm-hint">O ID token precisa trazer um destes domínios (claim <code>hd</code>). Contas pessoais (@gmail.com) são sempre recusadas.</div>
          <div v-if="err('allowedDomains')" class="tm-hint err">{{ err('allowedDomains') }}</div></div>
        <label class="check"><input v-model="form.autoProvision" type="checkbox" :disabled="locked" /> <span>Criar a conta no primeiro acesso (com os papéis padrão). Desligado, só entra quem o administrador cadastrou.</span></label>
        <p class="tm-hint">Origem a autorizar no cliente do Google Cloud: <code>{{ origin }}</code></p>
        <div class="tm-actions"><button class="tm-btn primary" :disabled="saving || locked" @click="submit">Salvar</button></div>
      </div>
    </section>

    <section class="tm-panel">
      <div class="tm-panel-head"><div class="tm-panel-title">Checklist do Google Cloud</div></div>
      <div class="tm-panel-body">
        <label v-for="c in CHECKLIST" :key="c.key" class="check"><input v-model="form.checklist[c.key]" type="checkbox" :disabled="locked" /> <span>{{ c.label }}</span></label>
        <p class="tm-hint">É um registro do que foi feito no console do Google; a ativação depende das validações reais abaixo.</p>
      </div>
      <div class="tm-panel-head" style="border-top:1px solid #edf1f4"><div class="tm-panel-title">Validação e ativação</div></div>
      <div class="tm-panel-body steps">
        <div class="step"><strong>1. Descoberta OIDC</strong><span class="tm-muted">O servidor consulta o documento OpenID do Google e as chaves de assinatura.</span>
          <button class="tm-btn small" :disabled="saving || setting?.status === 'incomplete'" @click="discover">Validar descoberta</button></div>
        <div class="step"><strong>2. Teste de login</strong><span class="tm-muted">Entre com uma conta do domínio pelo botão do Google. O ID token é enviado uma vez ao servidor e descartado.</span>
          <div ref="testHost" class="gbtn" :aria-busy="testing" aria-label="Botão de teste do Google" />
          <span v-if="!setting?.value?.clientId || setting?.status === 'incomplete'" class="tm-hint">Salve o ID do cliente e o domínio para liberar o teste.</span>
          <span v-if="testError" class="tm-hint err">{{ testError }}</span></div>
        <div class="step"><strong>3. Ativar</strong><span class="tm-muted">Somente após 1 e 2 nesta versão. Alterações posteriores exigem nova validação.</span>
          <div class="tm-actions"><button class="tm-btn small primary" :disabled="!canActivate || saving" @click="activate">Ativar configuração</button><button v-if="setting?.activatedAt" class="tm-btn small ghost" :disabled="saving || locked" @click="deactivate">Desativar</button></div>
          <span class="tm-hint">Ativar não troca o provedor: depois, escolha o Google Workspace no topo da página.</span></div>
      </div>
    </section>
  </div>
</template>

<style scoped>
.grid { display: grid; grid-template-columns: minmax(0, 1fr) 380px; gap: 16px; align-items: start; }
@media (max-width: 1300px) { .grid { grid-template-columns: 1fr; } }
.check { display: flex; gap: 8px; align-items: flex-start; font-size: 12px; margin-bottom: 9px; color: #43586a; }
.check input { margin-top: 2px; }
.steps { display: flex; flex-direction: column; gap: 12px; }
.step { display: flex; flex-direction: column; gap: 5px; font-size: 12px; }
.step .tm-btn { align-self: flex-start; }
.gbtn { min-height: 44px; }
.err { color: var(--red); }
code { font-size: 11px; background: #eef2f5; padding: 1px 4px; border-radius: 4px; overflow-wrap: anywhere; }
</style>
