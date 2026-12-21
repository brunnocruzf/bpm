<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Menu from 'primevue/menu'
import { useSession } from '@/stores/session'
import { useBranding } from '@/stores/branding'
import { auth } from '@/auth'
import { releaseVersion } from '@/release'
import NotificationBell from '@/components/NotificationBell.vue'
import { useNotifications } from '@/stores/notifications'
import { useNotify } from '@/composables/notify'
import NewCategoryDialog from '@/components/NewCategoryDialog.vue'
import AreaDialogsHost from '@/components/area/AreaDialogsHost.vue'
import AreaMoreButton from '@/components/area/AreaMoreButton.vue'
import { useAreaAdmin } from '@/components/area/useAreaAdmin'
import GlobalSearch from '@/components/GlobalSearch.vue'
import { canOpen } from '@/permissions'
import { useTour } from '@/tour/useTour'
import { CLOSE_MENU, OPEN_MENU, tourBus } from '@/tour/bus'
import TourHelp from '@/components/tour/TourHelp.vue'
import TourStrip from '@/components/tour/TourStrip.vue'

const session = useSession()
const notifications = useNotifications()
const notify = useNotify()
const brand = useBranding()
const route = useRoute()
const router = useRouter()
// o menu mostra só o que a pessoa pode abrir: a mesma regra do guarda do roteador (meta.permission)
const canSee = (name: string) => canOpen(session.can, router.resolve({ name }))
const sidebarOpen = ref(false)
const userMenu = ref()
const newCategoryOpen = ref(false)
const areaAdmin = useAreaAdmin()
const envLabel = computed(() => import.meta.env.VITE_ENV_LABEL || brand.branding.appName)
const year = new Date().getFullYear()
const footerLogo = computed(() => brand.branding.assets.main || brand.branding.assets.compact)
const version = releaseVersion()
const method = auth.method()
const methodLabel = { entra: 'Login: Microsoft Entra ID', google: 'Login: Google Workspace', demo: 'Visitante — ambiente de demonstração', superadmin: 'SuperAdmin — acesso de emergência', local: 'Login: conta local' }[method ?? 'entra']
// sessão SuperAdmin: aviso permanente com a expiração absoluta (o servidor também expira por inatividade)
const superAdmin = auth.superAdminSession()
const superAdminUntil = superAdmin ? new Date(superAdmin.expiresAt).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' }) : null

const categories = computed(() => session.meta?.categories.filter((c) => c !== 'Outros') ?? [])
const activeCategory = computed(() => (route.name === 'catalog' ? (route.query.category as string) || 'Todas' : null))
/** Clicar numa área no menu lateral mantém a aba do catálogo aberta (Publicados, Em construção ou Documentação de processo). */
function areaRoute(category?: string) {
  const query: Record<string, string> = {}
  if (route.name === 'catalog' && typeof route.query.tab === 'string' && route.query.tab) query.tab = route.query.tab
  if (route.name === 'catalog' && route.query.archived === '1') query.archived = '1'
  if (category) query.category = category
  return Object.keys(query).length ? { name: 'catalog', query } : { name: 'catalog' }
}

const menuItems = computed(() => [
  { label: session.me?.name ?? '', items: [
    { label: `Área: ${session.me?.area ?? '—'}`, icon: 'pi pi-building', disabled: true },
    // cada método volta à própria tela de entrada (visitante → /demo, SuperAdmin → /superadmin)
    { label: 'Sair', icon: 'pi pi-sign-out', command: async () => { const entry = auth.loginRoute(); await session.logout(); router.push({ name: entry }) } },
  ] },
])

let timer: number | undefined
onMounted(() => {
  // contador "Minhas tarefas" atualizado periodicamente
  timer = window.setInterval(() => session.refreshCounters(), 30000)
  // sino em tempo real (ADR-0028): o WebSocket avisa na hora e o aviso na tela abre o destino; sem ele, consulta a cada 30 s
  notifications.start({ userId: session.me?.id, realtime: session.me?.realtime, one: notify.notification, many: notify.newNotifications })
  // Tour guiado (N30): oferece diálogo ou faixa uma vez por sessão elegível
  const tour = useTour()
  tour.attach(router)
  void tour.init()
})
// Tour guiado: em janela média o menu lateral está recolhido; o tour o abre quando o próximo alvo é um item dele
const openMenuForTour = () => { sidebarOpen.value = true }
const closeMenuForTour = () => { sidebarOpen.value = false }
tourBus.addEventListener(OPEN_MENU, openMenuForTour)
tourBus.addEventListener(CLOSE_MENU, closeMenuForTour)
onBeforeUnmount(() => { window.clearInterval(timer); notifications.stop(); tourBus.removeEventListener(OPEN_MENU, openMenuForTour); tourBus.removeEventListener(CLOSE_MENU, closeMenuForTour) })
watch(() => route.fullPath, () => { sidebarOpen.value = false })
</script>

<template>
  <header class="tm-topbar">
    <div style="display:flex;align-items:center;gap:10px">
      <button class="tm-btn icon tm-menu-btn" aria-label="Abrir menu" @click="sidebarOpen = !sidebarOpen"><i class="pi pi-bars" /></button>
      <RouterLink to="/" class="tm-brand" :aria-label="`${brand.branding.appName} — início`">
        <img v-if="brand.branding.assets.main" :src="brand.branding.assets.main" :alt="brand.branding.orgName" class="tm-brand-logo" />
        <template v-else>
          <img v-if="brand.branding.assets.compact" :src="brand.branding.assets.compact" alt="" class="tm-brand-logo" style="width:34px" />
          <div v-else class="tm-brand-mark" aria-hidden="true">{{ brand.initials }}</div>
          <div class="tm-brand-name">{{ brand.branding.appName }}<span class="tm-brand-sub">{{ brand.branding.tagline }}</span></div>
        </template>
      </RouterLink>
    </div>
    <GlobalSearch data-tour="busca-global" />
    <div class="tm-top-actions">
      <NotificationBell data-tour="sino" />
      <div class="tm-user-name"><strong>{{ session.me?.name }}</strong>{{ session.me?.groups.map((g) => g.name).join(', ') || session.me?.area }}</div>
      <button class="tm-avatar" :title="methodLabel" :aria-label="`Menu de ${session.me?.name ?? 'usuário'}`" @click="(e) => userMenu.toggle(e)"><img v-if="session.photoUrl" :src="session.photoUrl" alt="" class="tm-avatar-img" /><template v-else>{{ session.initials }}</template></button>
      <Menu ref="userMenu" :model="menuItems" popup />
    </div>
  </header>

  <div v-if="superAdmin" class="tm-superadmin-bar" role="status">
    <i class="pi pi-shield" aria-hidden="true" />
    <span><strong>Sessão SuperAdmin (acesso de emergência).</strong> Use somente para restabelecer o acesso corporativo; todas as ações são auditadas. Expira às {{ superAdminUntil }} ou após inatividade.</span>
  </div>

  <div v-if="session.me?.safeMode" class="tm-superadmin-bar" role="status">
    <i class="pi pi-shield" aria-hidden="true" />
    <span><strong>Modo seguro.</strong> Os dados foram restaurados e só administradores entram. E-mails e integrações estão pausados até a liberação. <RouterLink :to="{ name: 'settings-backups-review' }">Revisar restauração</RouterLink></span>
  </div>

  <div class="tm-layout">
    <aside class="tm-sidebar" :class="{ open: sidebarOpen }">
      <nav>
        <div class="tm-side-label">Espaço de trabalho</div>
        <RouterLink class="tm-side-item" data-tour="menu-catalogo" :class="{ active: route.name === 'catalog' }" :to="{ name: 'catalog' }"><i class="pi pi-th-large" />Catálogo de fluxos</RouterLink>
        <RouterLink class="tm-side-item" data-tour="menu-minhas-tarefas" :class="{ active: route.name === 'inbox' || route.name === 'task' }" :to="{ name: 'inbox' }">
          <i class="pi pi-inbox" />Minhas tarefas<span v-if="session.me?.counters.openTasks" class="tm-side-count">{{ session.me.counters.openTasks }}</span>
        </RouterLink>
        <RouterLink class="tm-side-item" data-tour="menu-acompanhar" :class="{ active: route.name === 'monitor' || route.name === 'instance' }" :to="{ name: 'monitor' }"><i class="pi pi-eye" />Acompanhar</RouterLink>
      </nav>
      <nav>
        <div class="tm-side-label">
          Áreas
          <span v-if="session.can('settingsManage')" class="ar-label-actions">
            <button type="button" class="tm-side-label-action" title="Gerenciar áreas" aria-label="Gerenciar áreas" aria-haspopup="dialog" data-area-manage @click="areaAdmin.openManage($event.currentTarget as HTMLElement)"><i class="pi pi-cog" aria-hidden="true" /></button>
            <button type="button" class="tm-side-label-action" title="Nova área" aria-label="Adicionar área" @click="newCategoryOpen = true"><i class="pi pi-plus-circle" aria-hidden="true" /></button>
          </span>
        </div>
        <RouterLink class="tm-side-item tm-side-sub" data-area-link="Todas" :class="{ active: activeCategory === 'Todas' }" :to="areaRoute()"><i class="pi pi-folder" />Todas</RouterLink>
        <div v-for="c in categories" :key="c" class="ar-row-wrap" :class="{ 'ar-has-more': areaAdmin.canManage }">
          <RouterLink class="tm-side-item tm-side-sub" :data-area-link="c" :data-tour="c === 'Compras' ? 'menu-area-compras' : undefined" :class="{ active: activeCategory === c }" :to="areaRoute(c)"><i class="pi pi-folder" /><span class="ar-name">{{ c }}</span></RouterLink>
          <AreaMoreButton v-if="areaAdmin.canManage" :area="c" />
        </div>
      </nav>
      <nav v-if="canSee('reports') || canSee('audit')" data-tour="menu-analise">
        <div class="tm-side-label">Análise</div>
        <RouterLink v-if="canSee('reports')" class="tm-side-item" :class="{ active: route.name === 'reports' }" :to="{ name: 'reports' }"><i class="pi pi-chart-bar" />Relatórios</RouterLink>
        <RouterLink v-if="canSee('audit')" class="tm-side-item" :class="{ active: route.name === 'audit' }" :to="{ name: 'audit' }"><i class="pi pi-shield" />Auditoria</RouterLink>
      </nav>
      <nav v-if="canSee('admin-groups') || canSee('admin-integrations') || canSee('admin-decision-tables') || canSee('platform-tenants')">
        <div class="tm-side-label">Administração</div>
        <RouterLink v-if="canSee('platform-tenants')" class="tm-side-item" data-menu="platform-tenants" :class="{ active: route.name === 'platform-tenants' }" :to="{ name: 'platform-tenants' }"><i class="pi pi-building" />Clientes (tenants)</RouterLink>
        <RouterLink v-if="canSee('admin-groups')" class="tm-side-item" data-tour="menu-usuarios-grupos" :class="{ active: route.name === 'admin-groups' }" :to="{ name: 'admin-groups' }"><i class="pi pi-users" />Usuários e grupos</RouterLink>
        <RouterLink v-if="canSee('admin-integrations')" class="tm-side-item" data-tour="menu-integracoes" :class="{ active: route.name === 'admin-integrations' }" :to="{ name: 'admin-integrations' }"><i class="pi pi-sitemap" />Integrações e entregas</RouterLink>
        <RouterLink v-if="canSee('admin-decision-tables')" class="tm-side-item" data-tour="menu-regras" :class="{ active: route.name === 'admin-decision-tables' || route.name === 'admin-decision-table-detail' }" :to="{ name: 'admin-decision-tables' }"><i class="pi pi-table" />Regras de decisão</RouterLink>
      </nav>
      <nav v-if="canSee('settings')" aria-label="Configurações">
        <div class="tm-side-label">Configurações</div>
        <RouterLink class="tm-side-item" data-tour="menu-configuracoes" :class="{ active: String(route.name ?? '').startsWith('settings') }" :to="{ name: 'settings' }"><i class="pi pi-cog" />Configurações</RouterLink>
      </nav>
      <nav aria-label="Ajuda">
        <div class="tm-side-label">Ajuda</div>
        <TourHelp />
        <RouterLink class="tm-side-item" data-tour="menu-base-conhecimento" :class="{ active: String(route.name ?? '').startsWith('docs-knowledge') }" :to="{ name: 'docs-knowledge-home' }">
          <i class="pi pi-book" />Base de conhecimento
        </RouterLink>
      </nav>
      <div class="tm-side-footer">
        {{ brand.branding.orgName }} · {{ envLabel }}<br />
        <template v-if="version">Versão {{ version }}<br /></template>
        <strong style="color:#627384;font-weight:650">{{ methodLabel }}</strong>
      </div>
    </aside>
    <main class="tm-main">
      <div class="tm-page">
        <TourStrip />
        <RouterView :key="route.path" />
      </div>
      <footer class="tm-footer">
        <img v-if="footerLogo" :src="footerLogo" alt="" class="tm-footer-logo" />
        <p class="tm-footer-copy">© {{ year }} Btech. Todos os direitos reservados.</p>
      </footer>
    </main>
  </div>
  <NewCategoryDialog v-model:visible="newCategoryOpen" />
  <AreaDialogsHost v-if="areaAdmin.canManage" />
</template>
