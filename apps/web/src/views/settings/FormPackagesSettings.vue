<script setup lang="ts">
/** Pacotes de formulário (M05): quais conjuntos de componentes aparecem na paleta do editor. */
import { computed, onMounted } from 'vue'
import { useConfirm } from 'primevue/useconfirm'
import { useSetting } from '@/composables/useSetting'
import { useSession } from '@/stores/session'
import SettingHeader from '@/components/settings/SettingHeader.vue'

interface FormPackage { key: string; title: string; description: string; active: boolean; usage: { forms: number; flows: number } }

const emit = defineEmits<{ changed: [] }>()
const session = useSession()
const confirm = useConfirm()
const { setting, saving, err, load, save } = useSetting<{ packages: FormPackage[] }>('form-packages')
const packages = computed(() => setting.value?.value?.packages ?? [])
const ICONS: Record<string, string> = { ax2012: 'pi-database', 'action-plan': 'pi-list-check' }

const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`
const usageText = (p: FormPackage) => p.usage.forms
  ? `Usado em ${plural(p.usage.forms, 'formulário', 'formulários')} de ${plural(p.usage.flows, 'fluxo', 'fluxos')}`
  : 'Nenhum formulário usa este pacote'

async function apply(active: string[], message: string) {
  if (await save({ active }, message)) {
    await session.refreshMeta()
    emit('changed')
  }
}
function activate(p: FormPackage) {
  apply([...packages.value.filter((x) => x.active).map((x) => x.key), p.key], `Pacote ${p.title} ativado.`)
}
function askDeactivate(p: FormPackage) {
  const used = p.usage.forms
    ? `${plural(p.usage.forms, 'formulário', 'formulários')} de ${plural(p.usage.flows, 'fluxo', 'fluxos')} continuam usando esses componentes e seguem funcionando normalmente; só ninguém conseguirá adicionar componentes novos desse pacote.`
    : 'Nenhum formulário usa esses componentes hoje; só ninguém conseguirá adicioná-los até o pacote ser ativado de novo.'
  confirm.require({
    header: `Desativar o pacote ${p.title}?`,
    message: `Os componentes de ${p.title} saem da paleta do editor. ${used}${p.key === 'ax2012' ? ' Integrações da API já configuradas não são alteradas.' : ''}`,
    acceptLabel: 'Desativar pacote',
    rejectLabel: 'Voltar',
    acceptClass: 'p-button-danger',
    accept: () => apply(packages.value.filter((x) => x.active && x.key !== p.key).map((x) => x.key), `Pacote ${p.title} desativado.`),
  })
}
onMounted(load)
</script>

<template>
  <SettingHeader :setting="setting" title="Pacotes de formulário" subtitle="Conjuntos de componentes que aparecem na paleta do editor." />
  <section class="tm-panel">
    <div class="tm-panel-body">
      <p class="tm-hint intro">Desativar um pacote só o esconde da paleta: os formulários que já usam esses componentes continuam abrindo, validando e podendo ser editados.</p>
      <div v-if="err('active')" class="tm-note err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><span>{{ err('active') }}</span></div>
      <div v-for="p in packages" :key="p.key" class="package-row">
        <span class="package-icon" aria-hidden="true"><i class="pi" :class="ICONS[p.key] ?? 'pi-box'" /></span>
        <div class="package-text">
          <strong>{{ p.title }}</strong>
          <div class="tm-hint">{{ p.description }}</div>
          <div class="tm-hint usage">{{ usageText(p) }}</div>
        </div>
        <span v-if="p.active" class="tm-pill green">Ativo</span>
        <span v-else class="tm-pill neutral">Desativado</span>
        <button v-if="p.active" class="tm-btn small" :disabled="saving" :aria-label="`Desativar ${p.title}`" @click="askDeactivate(p)">Desativar</button>
        <button v-else class="tm-btn small primary" :disabled="saving" :aria-label="`Ativar ${p.title}`" @click="activate(p)">Ativar</button>
      </div>
      <div v-if="setting && !packages.length" class="tm-empty">Nenhum pacote disponível.</div>
      <p class="tm-hint footnote">Uma organização nova começa só com <strong>Básicos</strong> e <strong>Dados automáticos</strong>. Ativar ou desativar não muda formulários já publicados.</p>
    </div>
  </section>
</template>

<style scoped>
.intro { margin: 0 0 12px; max-width: 680px; font-size: 13px; color: #526677; }
.package-row { display: flex; align-items: center; gap: 12px; padding: 12px 0; border-top: 1px solid var(--line); }
.package-icon { display: grid; place-items: center; width: 36px; height: 36px; border-radius: 8px; background: var(--surface-soft, #eef3f6); color: var(--accent, #0e7490); flex: none; }
.package-text { flex: 1; min-width: 0; }
.usage { margin-top: 2px; }
.footnote { margin: 14px 0 0; padding-top: 12px; border-top: 1px solid var(--line); }
@media (max-width: 700px) { .package-row { flex-wrap: wrap; } }
</style>
