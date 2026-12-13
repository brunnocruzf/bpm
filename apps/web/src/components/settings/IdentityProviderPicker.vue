<script setup lang="ts">
/**
 * Escolha do provedor de identidade da organização (ADR-0039). Nada vem pré-selecionado com o nome de um provedor:
 * a pessoa escolhe entre Microsoft Entra ID, Google Workspace ou nenhum. Escolher mostra a configuração daquele
 * provedor; "Usar este provedor" só funciona quando o servidor diz que ele está validado e ativado.
 */
import { computed, onMounted, ref } from 'vue'
import { api, ApiError, errorMessage } from '@/api/http'
import type { SettingView } from '@/api/types'
import { configuringProvider, PROVIDER_LABEL, type ProviderChoice } from '@/composables/authProvider'
import { useNotify } from '@/composables/notify'

interface ProviderValue {
  provider: ProviderChoice | ''
  effective: ProviderChoice
  chosen: boolean
  environment: ProviderChoice
  ready: Record<ProviderChoice, boolean>
}

const emit = defineEmits<{ changed: [] }>()
const notify = useNotify()
const setting = ref<SettingView<ProviderValue> | null>(null)
const saving = ref(false)
const needsAck = ref(false)

const OPTIONS: { id: ProviderChoice; text: string }[] = [
  { id: 'entra', text: 'Login Microsoft (MSAL) e importação de usuários e grupos pelo Microsoft Graph.' },
  { id: 'google', text: 'Login com a conta Google do Workspace. As pessoas precisam estar cadastradas; a importação de usuários e grupos do Google ainda não existe.' },
  { id: 'none', text: 'Sem login corporativo: só contas locais e o SuperAdmin de emergência.' },
]

const value = computed(() => setting.value?.value ?? null)
const inUse = computed<ProviderChoice | null>(() => (value.value?.chosen ? value.value.effective : null))
const selected = computed(() => configuringProvider.value)
const ready = (id: ProviderChoice) => value.value?.ready?.[id] ?? false
const canUse = computed(() => !!selected.value && selected.value !== inUse.value && ready(selected.value))

async function load() {
  try {
    setting.value = await api<SettingView<ProviderValue>>('/admin/settings/identity/provider')
    // abre já no provedor em uso; sem escolha gravada nada fica selecionado
    if (configuringProvider.value === null && inUse.value) configuringProvider.value = inUse.value
  } catch (e) {
    notify.error(e)
  }
}
onMounted(load)

function pick(id: ProviderChoice) {
  configuringProvider.value = id
  needsAck.value = false
}

async function use(acknowledgeLockout = false) {
  if (!selected.value) return
  saving.value = true
  try {
    setting.value = await api<SettingView<ProviderValue>>('/admin/settings/identity/provider', { method: 'PUT', body: { provider: selected.value, acknowledgeLockout } })
    needsAck.value = false
    notify.success(`${PROVIDER_LABEL[selected.value]} é agora o provedor de identidade da organização.`)
    emit('changed')
  } catch (e) {
    if (e instanceof ApiError && e.code === 'lockout_confirmation_required') needsAck.value = true
    else notify.error(new Error(errorMessage(e)))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section class="tm-panel" aria-labelledby="idp-title">
    <div class="tm-panel-head"><div><div id="idp-title" class="tm-panel-title">Provedor de identidade da organização</div>
      <div class="tm-panel-caption">Um só por vez. Conta local e SuperAdmin de emergência continuam disponíveis com qualquer escolha.</div></div></div>
    <div class="tm-panel-body">
      <p v-if="value && !value.chosen" class="tm-note" role="status" style="margin:0 0 12px">
        <i class="pi pi-info-circle" aria-hidden="true" /><span>Nenhum provedor foi escolhido para esta organização. Enquanto isso vale o padrão do ambiente (<strong>{{ PROVIDER_LABEL[value.environment] }}</strong>). Escolha abaixo para configurar e usar.</span>
      </p>
      <div class="opts" role="radiogroup" aria-label="Provedor de identidade">
        <label v-for="o in OPTIONS" :key="o.id" class="opt" :class="{ on: selected === o.id }">
          <input type="radio" name="idp" :value="o.id" :checked="selected === o.id" @change="pick(o.id)" />
          <span class="opt-body">
            <strong>{{ PROVIDER_LABEL[o.id] }}</strong>
            <span class="tm-muted">{{ o.text }}</span>
            <span class="badges">
              <span v-if="inUse === o.id" class="tm-pill green">Em uso</span>
              <span v-else-if="o.id !== 'none'" class="tm-pill" :class="ready(o.id) ? 'blue' : 'amber'">{{ ready(o.id) ? 'Pronto para usar' : 'Falta configurar e ativar' }}</span>
            </span>
          </span>
        </label>
      </div>

      <div v-if="selected" class="use">
        <template v-if="selected === inUse">
          <span class="tm-hint">{{ PROVIDER_LABEL[selected] }} é o provedor em uso.</span>
        </template>
        <template v-else>
          <button class="tm-btn primary" type="button" :disabled="!canUse || saving" @click="use()">Usar {{ PROVIDER_LABEL[selected] }}</button>
          <span v-if="!canUse && selected !== 'none'" class="tm-hint">Configure, valide e ative abaixo para poder usar este provedor.</span>
          <span v-else-if="selected === 'none'" class="tm-hint">Os logins corporativos deixam de valer; só conta local e SuperAdmin entram.</span>
        </template>
      </div>

      <div v-if="needsAck" class="tm-note err" role="alert" style="margin:12px 0 0">
        <i class="pi pi-exclamation-triangle" aria-hidden="true" />
        <div>
          <strong>Você vai perder esta sessão.</strong> Está logado pelo provedor que será desligado. Confirme que tem conta local ou SuperAdmin (ou outra forma de entrar) antes de continuar.
          <div class="tm-actions" style="margin-top:8px"><button class="tm-btn small primary" type="button" :disabled="saving" @click="use(true)">Entendo, trocar mesmo assim</button><button class="tm-btn small ghost" type="button" @click="needsAck = false">Cancelar</button></div>
        </div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.opts { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 10px; }
.opt { display: flex; gap: 10px; align-items: flex-start; border: 1px solid var(--line, #d9e1e7); border-radius: 10px; padding: 12px 14px; cursor: pointer; background: #fff; }
.opt.on { border-color: var(--brand, #1f6f8b); box-shadow: 0 0 0 1px var(--brand, #1f6f8b); }
.opt input { margin-top: 3px; }
.opt-body { display: flex; flex-direction: column; gap: 4px; font-size: 12px; min-width: 0; }
.opt-body strong { font-size: 13px; }
.badges { margin-top: 2px; }
.use { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-top: 12px; }
</style>
