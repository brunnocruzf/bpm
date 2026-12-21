import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import { ApiError } from './api/http'
import { auth } from './auth'
import { useSession } from './stores/session'
import { docsKnowledgeRoute } from './docsKnowledge/catalog'
import { canOpen } from './permissions'
import { useTour } from './tour/useTour'

const routes: RouteRecordRaw[] = [
  // Base de conhecimento (/docs): pública, antes do layout autenticado. Substitui o portal estático de integrações
  // (src/docs): a coleção "integracoes" agora vem da API, e o caminho estático /docs/integracoes vencia a rota da Base
  docsKnowledgeRoute,
  // restauração em andamento: pública, a API responde sem banco
  { path: '/manutencao', name: 'maintenance', component: () => import('./views/MaintenanceView.vue'), meta: { public: true } },
  // login: Microsoft Entra ID e conta local. Visitante (ambiente de demonstração) e SuperAdmin (emergência) têm
  // endereço próprio e não aparecem na tela de login (ADR-0022)
  { path: '/login', name: 'login', component: () => import('./views/LoginView.vue'), meta: { public: true }, props: { mode: 'entra' } },
  { path: '/demo', name: 'demo', component: () => import('./views/LoginView.vue'), meta: { public: true }, props: { mode: 'demo' } },
  { path: '/superadmin', name: 'superadmin', component: () => import('./views/LoginView.vue'), meta: { public: true }, props: { mode: 'superadmin' } },
  // endereços anteriores (favoritos e guias antigos)
  { path: '/login/visitante', redirect: (to) => ({ name: 'demo', query: to.query }) },
  { path: '/login/superadmin', redirect: (to) => ({ name: 'superadmin', query: to.query }) },
  { path: '/login/local', name: 'login-local', component: () => import('./views/LoginView.vue'), meta: { public: true }, props: { mode: 'local' } },
  { path: '/login/local/activate', name: 'login-local-activate', component: () => import('./views/LoginView.vue'), meta: { public: true }, props: { mode: 'activate' } },
  { path: '/login/local/reset', name: 'login-local-reset', component: () => import('./views/LoginView.vue'), meta: { public: true }, props: { mode: 'reset' } },
  {
    path: '/',
    component: () => import('./layouts/AppShell.vue'),
    children: [
      { path: '', name: 'catalog', component: () => import('./views/CatalogView.vue') },
      // N37: Documentação de processo (rota própria; todos os autenticados podem abrir o vigente — a API decide 403/404)
      { path: 'doc-flows/:flowKey', name: 'doc-flow', component: () => import('./views/FlowDocView.vue'), props: true },
      // quem vê cada tela (meta.permission: basta uma da lista) — mesma regra do menu, ver permissions.ts
      { path: 'flows/:flowKey/edit', name: 'flow-editor', component: () => import('./views/FlowEditorView.vue'), props: true, meta: { permission: ['design', 'publish', 'audit'] } },
      { path: 'flows/:flowKey/migrations', name: 'flow-migrations', component: () => import('./views/MigrationsView.vue'), props: true, meta: { permission: ['design', 'publish', 'audit'] } },
      { path: 'flows/:flowKey/migrations/:id', name: 'flow-migration', component: () => import('./views/MigrationView.vue'), props: true, meta: { permission: ['design', 'publish', 'audit'] } },
      { path: 'flows/:flowKey/tests/:id', name: 'flow-test', component: () => import('./views/TestRunView.vue'), props: true, meta: { permission: 'design' } },
      { path: 'flows/:flowKey/start', name: 'flow-start', component: () => import('./views/StartView.vue'), props: true, meta: { permission: 'start' } },
      { path: 'flows/:flowKey/results', name: 'flow-results', component: () => import('./views/ResultsView.vue'), props: true },
      { path: 'tasks', name: 'inbox', component: () => import('./views/InboxView.vue') },
      { path: 'tasks/:id', name: 'task', component: () => import('./views/TaskView.vue'), props: true },
      { path: 'instances/:id', name: 'instance', component: () => import('./views/InstanceView.vue'), props: true },
      { path: 'notifications', name: 'notifications', component: () => import('./views/NotificationsView.vue') },
      { path: 'monitor', name: 'monitor', component: () => import('./views/MonitorView.vue') },
      { path: 'search', name: 'search', component: () => import('./views/SearchView.vue') },
      { path: 'admin/groups', name: 'admin-groups', component: () => import('./views/admin/AdminGroupsView.vue'), meta: { permission: ['admin', 'design', 'settingsManage', 'processesManage'] } },
      { path: 'admin/tenants', name: 'platform-tenants', component: () => import('./views/admin/PlatformTenantsView.vue'), meta: { permission: 'platformTenantsManage' } },
      { path: 'admin/integrations', name: 'admin-integrations', component: () => import('./views/admin/AdminIntegrationsView.vue'), meta: { permission: ['admin', 'audit', 'processesManage'] } },
      { path: 'admin/decision-tables', name: 'admin-decision-tables', component: () => import('./views/admin/AdminDecisionTablesView.vue'), meta: { permission: ['processesManage', 'admin'] } },
      { path: 'admin/decision-tables/:id', name: 'admin-decision-table-detail', component: () => import('./views/admin/AdminDecisionTableDetailView.vue'), props: true, meta: { permission: ['processesManage', 'admin'] } },
      { path: 'reports', name: 'reports', component: () => import('./views/ReportsView.vue'), meta: { permission: ['reportsInstance', 'reportsOperational'] } },
      { path: 'audit', name: 'audit', component: () => import('./views/AuditView.vue'), meta: { permission: 'auditRead' } },
      {
        path: 'settings',
        component: () => import('./views/settings/SettingsLayout.vue'),
        meta: { permission: 'settingsManage' },
        children: [
          { path: '', name: 'settings', component: () => import('./views/settings/SettingsOverview.vue') },
          { path: 'branding', name: 'settings-branding', component: () => import('./views/settings/BrandingSettings.vue') },
          // Autenticação (ADR-0043): o provedor (Entra ID ou Google Workspace) se escolhe na própria página
          { path: 'auth-login', name: 'settings-auth-login', component: () => import('./views/settings/AuthLoginSettings.vue') },
          { path: 'auth-directory', name: 'settings-auth-directory', component: () => import('./views/settings/AuthDirectorySettings.vue') },
          { path: 'entra-login', redirect: { name: 'settings-auth-login' } },
          { path: 'entra-directory', redirect: { name: 'settings-auth-directory' } },
          { path: 'email', name: 'settings-email', component: () => import('./views/settings/EmailSettings.vue') },
          { path: 'audit-retention', name: 'settings-audit', component: () => import('./views/settings/AuditRetentionSettings.vue') },
          { path: 'reports', name: 'settings-reports', component: () => import('./views/settings/ReportSettings.vue') },
          { path: 'backups', name: 'settings-backups', component: () => import('./views/settings/BackupSettings.vue') },
          { path: 'backups/review', name: 'settings-backups-review', component: () => import('./views/settings/BackupReview.vue') },
          { path: 'attachments-storage', name: 'settings-attachments-storage', component: () => import('./views/settings/AttachmentStorageSettings.vue') },
          { path: 'publishing', name: 'settings-publishing', component: () => import('./views/settings/PublishingSettings.vue') },
          { path: 'form-packages', name: 'settings-form-packages', component: () => import('./views/settings/FormPackagesSettings.vue') },
          { path: 'teams', name: 'settings-teams', component: () => import('./views/settings/TeamsSettings.vue') },
          { path: 'api-access', name: 'settings-api-access', component: () => import('./views/settings/PublicApiSettings.vue') },
          { path: 'ai-agent', name: 'settings-ai-agent', component: () => import('./views/settings/AiAgentSettings.vue') },
          { path: 'calendars', name: 'settings-calendars', component: () => import('./views/settings/BusinessCalendarsSettings.vue') },
        ],
      },
      { path: ':pathMatch(.*)*', name: 'not-found', component: () => import('./views/NotFoundView.vue') },
    ],
  },
]

export const router = createRouter({
  history: createWebHistory(),
  routes,
  scrollBehavior: () => ({ top: 0 }),
})

router.beforeEach(async (to) => {
  if (to.meta.public) return true
  // tela de entrada do método desta aba, calculada antes que um 401 apague a sessão (SuperAdmin volta a /superadmin)
  const entry = { name: auth.loginRoute(), query: { redirect: to.fullPath } }
  if (!auth.isAuthenticated()) return entry
  const session = useSession()
  if (!session.me) {
    try {
      await session.load()
    } catch (e) {
      if (e instanceof ApiError && e.status === 503) return { name: 'maintenance' }
      return entry
    }
  }
  // conveniência de navegação: a autorização real é feita pela API (403/404); a mesma regra monta o menu
  if (!canOpen(session.can, to)) {
    // Tour guiado: o dono abre a solicitação do próprio exemplo sem o perfil Iniciador (só no exemplo; a API continua decidindo)
    if (to.name === 'flow-start' && useTour().example?.flowKey === to.params.flowKey) return true
    return { name: 'not-found' }
  }
  return true
})
