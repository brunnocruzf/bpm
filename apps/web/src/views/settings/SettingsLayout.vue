<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { authState } from '@/auth'
import { useRoute } from 'vue-router'
import { api } from '@/api/http'
import type { SettingView } from '@/api/types'
import SettingStatus from '@/components/settings/SettingStatus.vue'
import { agentApi, settingsState, STATE_PILL } from '@/composables/aiAgent'
import { useBranding } from '@/stores/branding'
import { visibleSettingsSections } from './sections'

const route = useRoute()
const brand = useBranding()
const statuses = ref<Record<string, string>>({})

const sections = computed(() => visibleSettingsSections(authState.provider))
// o agente de IA tem configuração própria (ADR-0030): o selo vem dela, não da lista de configurações
const agentPill = ref<{ label: string; tone: string } | null>(null)

async function refresh() {
  try {
    const res = await api<{ data: (SettingView & { slug: string })[] }>('/admin/settings')
    statuses.value = Object.fromEntries(res.data.map((s) => [s.slug, s.status]))
  } catch {
    /* a própria seção mostra o erro */
  }
  try { agentPill.value = STATE_PILL[settingsState(await agentApi.config())] } catch { agentPill.value = null }
}
onMounted(refresh)
</script>

<template>
  <div class="tm-crumbs"><RouterLink to="/">Início</RouterLink><span class="sep">/</span><RouterLink :to="{ name: 'settings' }">Configurações</RouterLink></div>
  <div class="settings-grid">
    <nav class="tm-panel settings-nav" aria-label="Seções de configuração">
      <div class="tm-panel-head"><div><div class="tm-panel-title">Configurações</div><div class="tm-panel-caption">Organização {{ brand.branding.orgName }}</div></div></div>
      <RouterLink :to="{ name: 'settings' }" class="nav-item" :class="{ active: route.name === 'settings' }"><i class="pi pi-th-large" aria-hidden="true" /><span>Visão geral</span></RouterLink>
      <RouterLink v-for="s in sections" :key="s.name" :to="{ name: s.name }" class="nav-item" :class="{ active: route.name === s.name }">
        <i class="pi" :class="s.icon" aria-hidden="true" /><span>{{ s.label }}</span>
        <SettingStatus v-if="statuses[s.slug]" :status="statuses[s.slug]" class="nav-status" />
        <span v-else-if="s.slug === 'ai-agent' && agentPill" class="tm-pill nav-status" :class="agentPill.tone">{{ agentPill.label }}</span>
      </RouterLink>
    </nav>
    <section class="settings-content">
      <RouterView v-slot="{ Component }">
        <component :is="Component" @changed="refresh" />
      </RouterView>
    </section>
  </div>
</template>

<style scoped>
.settings-grid { display: grid; grid-template-columns: 290px minmax(0, 1fr); gap: 18px; align-items: start; }
@media (max-width: 1000px) { .settings-grid { grid-template-columns: 1fr; } }
.settings-nav { padding-bottom: 8px; position: sticky; top: 80px; }
.nav-item { display: flex; align-items: center; gap: 10px; padding: 10px 14px; color: #48596b; text-decoration: none; font-size: 12px; flex-wrap: wrap; border-left: 3px solid transparent; }
.nav-item:hover { background: var(--brand-softer); }
.nav-item.active { color: var(--brand-text); background: var(--brand-soft); font-weight: 700; border-left-color: var(--brand); }
.nav-item i { width: 16px; color: #708192; }
.nav-item span { flex: 1; min-width: 150px; }
.nav-status { font-size: 10px; margin-left: 26px; }
.settings-content { min-width: 0; }
/* em coluna única o menu rola junto com a página: grudado, ele cobriria o conteúdo da seção */
@media (max-width: 1000px) { .settings-nav { position: static; } }
</style>
