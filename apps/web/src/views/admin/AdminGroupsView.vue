<script setup lang="ts">
import { computed, ref } from 'vue'
import Dialog from 'primevue/dialog'
import InputText from 'primevue/inputtext'
import AutoComplete from 'primevue/autocomplete'
import Checkbox from 'primevue/checkbox'
import Button from 'primevue/button'
import { api, ApiError, errorMessage } from '@/api/http'
import { useSession } from '@/stores/session'
import { useNotify } from '@/composables/notify'
import { fmtDateTime } from '@/composables/format'
import UsersWorkspace from '@/components/admin/users/UsersWorkspace.vue'
import type { UserRow } from '@/components/admin/users/types'

type Tab = 'users' | 'groups' | 'roles'
type UsoKind = 'em_uso' | 'historico' | 'livre'
type GroupState = UsoKind | 'arquivado'
/** Um lugar onde a chave do grupo aparece; `whereLabel` e `versionLabel` vêm prontos do servidor. */
interface GroupUse { flowKey: string; flowName?: string | null; version: number; versionState: 'published' | 'draft' | 'replaced'; versionLabel?: string | null; where: string; whereLabel: string; stageKey?: string | null; stageName?: string | null; active?: boolean; receivesTasks?: boolean; operational?: boolean; instances?: { running: number; closed: number } | null; requests?: number | null; isNew?: boolean }
interface GroupUsos { kind: UsoKind; total: number; items: GroupUse[]; summary?: string | null; inProgress?: number }
interface Group {
  key: string; name: string; description: string | null; entraGroupId: string | null; email: string | null; members: number
  usos?: GroupUsos; activeMembers?: number; entraRefs?: number | boolean; roleMappings?: number; archived?: { at: string; by: string | null } | null
}
interface Role { key: string; alias: string; name: string; active: boolean; userCount: number; permissions: { key: string; source: string }[]; directoryMappings: { group: string | null; entraGroupId: string }[] }
type RoleOrigin = 'token' | 'directory' | 'manual'
interface RoleUser { id: string; name: string; email: string | null; username: string | null; authSource: string; isActive: boolean; origins: RoleOrigin[]; manual: boolean }
interface PageMeta { currentPage: number; lastPage: number; perPage: number; total: number }

const session = useSession()
const notify = useNotify()
const tabs: { id: Tab; label: string }[] = [{ id: 'users', label: 'Usuários' }, { id: 'groups', label: 'Grupos/Raias' }, { id: 'roles', label: 'Papéis' }]
const activeTab = ref<Tab>('users')
const groups = ref<Group[]>([])
const roles = ref<Role[]>([])
const loading = ref(false)
const error = ref('')
const gateDefinitions = [
  { key: 'settings.manage', description: 'Permite administrar configurações globais, identidade visual, Entra ID, e-mail, retenção e gestão de usuários, grupos e papéis.' },
  { key: 'processes.manage', description: 'Permite operar processos: reatribuir tarefas, reprocessar instâncias e administrar notificações operacionais.' },
  { key: 'audit.read', description: 'Permite consultar eventos e registros de auditoria da aplicação.' },
  { key: 'audit.export', description: 'Permite exportar dados de auditoria; é uma permissão separada da leitura para segregação de funções.' },
  { key: 'reports.instance', description: 'Permite consultar relatórios no escopo das instâncias de processo às quais o usuário tem acesso.' },
  { key: 'reports.operational', description: 'Permite consultar relatórios operacionais consolidados da operação.' },
  { key: 'reports.templates', description: 'Permite administrar modelos e configurações de relatórios.' },
  { key: 'data.sensitive', description: 'Permite visualizar campos classificados como sensíveis em relatórios e respostas.' },
]
const ROLE_ORIGIN: Record<RoleOrigin, string> = { token: 'Token Entra', directory: 'Mapeamento Entra', manual: 'Manual — BPM' }
const AUTH_SOURCE: Record<string, string> = { entra: 'Entra ID', local: 'Local', demo: 'Visitante', superadmin: 'SuperAdmin' }
const ROLE_USERS_PER_PAGE = 25
const editing = ref<Group | null>(null)
const membersGroup = ref<Group | null>(null)
const groupMembers = ref<any[]>([])
const groupExcluded = ref<any[]>([])
const groupMembersTotal = ref(0)
const removingMemberId = ref<string | null>(null)
const MEMBER_SOURCE: Record<string, string> = {
  manual: 'Manual — BPM', entra_sync: 'Entra ID — sincronização', entra_token: 'Entra ID — token de login', existing_mapping: 'Mapeamento / cadastro existente', entra_import: 'Importado do Entra ID',
}

interface EntraMember { id: string; name: string; email: string | null; matched: boolean }
const entraMembers = ref<EntraMember[]>([])
const entraSelectedIds = ref<string[]>([])
const entraMembersLoading = ref(false)
const importingEntra = ref(false)
const entraMembersError = ref('')
const entraImportedCount = ref<number | null>(null)
function normalizeEntraMember(raw: any): EntraMember {
  return { id: String(raw.entraUserId ?? raw.id), name: raw.displayName ?? raw.name ?? '—', email: raw.mail ?? raw.userPrincipalName ?? raw.email ?? null, matched: Boolean(raw.matched) }
}
const candidateUsers = ref<UserRow[]>([])
const memberLookup = ref<UserRow | null>(null)
const selectedUserIds = ref<string[]>([])
const selectedGroupUsers = ref<UserRow[]>([])
const memberCandidatesError = ref('')
const loadingCandidates = ref(false)
const roleMembership = ref<Role | null>(null)
const roleCandidateUsers = ref<UserRow[]>([])
const roleLookup = ref<UserRow | null>(null)
const selectedRoleUserIds = ref<string[]>([])
const selectedRoleUsers = ref<UserRow[]>([])
const roleCandidatesError = ref('')
const loadingRoleCandidates = ref(false)
const savingRoleMembers = ref(false)
const roleUsers = ref<RoleUser[]>([])
const roleUsersMeta = ref<PageMeta>({ currentPage: 1, lastPage: 1, perPage: ROLE_USERS_PER_PAGE, total: 0 })
const roleUsersLoading = ref(false)
const roleUsersError = ref('')
const roleFilters = ref({ q: '', origin: '', authSource: '', active: '' })
const removingRoleUserId = ref<string | null>(null)
let roleSearchTimer: ReturnType<typeof setTimeout> | undefined
const newGroupOpen = ref(false)
const creatingGroup = ref(false)
const newGroupDraft = ref({ key: '', name: '', description: '', entraGroupId: '', email: '' })
async function loadGroups() {
  loading.value = true; error.value = ''
  try { groups.value = (await api<{ data: Group[] }>('/admin/groups')).data } catch (e) { error.value = errorMessage(e) } finally { loading.value = false }
}
async function loadRoles() {
  loading.value = true; error.value = ''
  try { roles.value = (await api<{ data: Role[] }>('/admin/roles')).data } catch (e) { error.value = errorMessage(e) } finally { loading.value = false }
}
function selectTab(tab: Tab) {
  activeTab.value = tab
  if (tab === 'groups') void loadGroups()
  if (tab === 'roles') void loadRoles()
}
function onTabKeydown(event: KeyboardEvent, index: number) {
  let next = index
  if (event.key === 'ArrowRight') next = (index + 1) % tabs.length
  else if (event.key === 'ArrowLeft') next = (index + tabs.length - 1) % tabs.length
  else if (event.key === 'Home') next = 0
  else if (event.key === 'End') next = tabs.length - 1
  else return
  event.preventDefault()
  const tab = tabs[next]
  const button = (event.currentTarget as HTMLElement).parentElement?.querySelectorAll<HTMLButtonElement>('[role="tab"]')[next]
  button?.focus(); selectTab(tab.id)
}
async function saveGroup() {
  if (!editing.value) return
  try {
    await api(`/admin/groups/${editing.value.key}`, { method: 'PATCH', body: { name: editing.value.name, description: editing.value.description, entraGroupId: editing.value.entraGroupId || null, email: editing.value.email || null } })
    notify.success('Grupo atualizado.'); editing.value = null; await loadGroups()
  } catch (e) { notify.error(e) }
}
async function openMembers(group: Group) {
  newGroupOpen.value = false
  if (membersGroup.value?.key !== group.key) memberBlock.value = null
  membersGroup.value = group; groupMembers.value = []; groupExcluded.value = []; groupMembersTotal.value = 0; candidateUsers.value = []; memberLookup.value = null; selectedUserIds.value = []; selectedGroupUsers.value = []
  memberCandidatesError.value = ''
  entraMembers.value = []; entraSelectedIds.value = []; entraMembersError.value = ''; entraImportedCount.value = null
  try {
    const res = await api<{ data: any[]; excluded?: any[]; meta?: { total: number } }>(`/admin/groups/${group.key}/members`, { query: { perPage: 100 } })
    groupMembers.value = res.data
    groupExcluded.value = res.excluded ?? []
    groupMembersTotal.value = res.meta?.total ?? res.data.length
  } catch (e) { notify.error(e) }
}
async function searchCandidates(event: { query: string }) {
  const query = event.query.trim()
  if (query.length < 2) { candidateUsers.value = []; return }
  loadingCandidates.value = true
  try {
    memberCandidatesError.value = ''
    const existingIds = new Set([...(membersGroup.value ? groupMembers.value.map((member) => member.id) : []), ...selectedUserIds.value])
    candidateUsers.value = (await api<{ data: UserRow[] }>('/admin/managed-users', { query: { q: query, active: true, perPage: 50 } })).data.filter((u) => ['local', 'entra'].includes(u.authSource ?? '') && !existingIds.has(u.id))
  } catch (e) { memberCandidatesError.value = errorMessage(e) } finally { loadingCandidates.value = false }
}
function selectGroupCandidate(event: { value: UserRow }) {
  const user = event.value
  if (!selectedUserIds.value.includes(user.id)) {
    selectedUserIds.value = [...selectedUserIds.value, user.id]
    selectedGroupUsers.value = [...selectedGroupUsers.value, user]
  }
  memberLookup.value = null
  candidateUsers.value = []
}
function removeSelectedGroupUser(user: UserRow) {
  selectedUserIds.value = selectedUserIds.value.filter((id) => id !== user.id)
  selectedGroupUsers.value = selectedGroupUsers.value.filter((item) => item.id !== user.id)
}
async function addMembers() {
  if (!membersGroup.value || !selectedUserIds.value.length) return
  try {
    await api(`/admin/groups/${membersGroup.value.key}/members`, { method: 'POST', body: { userIds: selectedUserIds.value } })
    notify.success('Membros adicionados ao grupo.'); selectedUserIds.value = []; await openMembers(membersGroup.value); await loadGroups()
  } catch (e) { notify.error(e) }
}
async function loadEntraMembers() {
  const group = membersGroup.value
  if (!group) return
  entraMembersLoading.value = true
  entraMembersError.value = ''
  try {
    entraMembers.value = (await api<{ data: any[] }>(`/admin/groups/${group.key}/entra-members`)).data.map(normalizeEntraMember)
    entraSelectedIds.value = []
    entraImportedCount.value = null
  } catch (e) { entraMembersError.value = errorMessage(e) } finally { entraMembersLoading.value = false }
}
function toggleEntraMember(member: EntraMember) {
  if (!member.matched) return
  entraSelectedIds.value = entraSelectedIds.value.includes(member.id) ? entraSelectedIds.value.filter((id) => id !== member.id) : [...entraSelectedIds.value, member.id]
}
const entraImportableIds = computed(() => entraMembers.value.filter((m) => m.matched).map((m) => m.id))
const entraAllSelected = computed(() => entraImportableIds.value.length > 0 && entraImportableIds.value.every((id) => entraSelectedIds.value.includes(id)))
function toggleAllEntraMembers() {
  entraSelectedIds.value = entraAllSelected.value ? [] : [...entraImportableIds.value]
}
async function importEntraMembers() {
  const group = membersGroup.value
  if (!group || !entraSelectedIds.value.length) return
  importingEntra.value = true
  try {
    const result = await api<{ requested: number; imported: number; skipped: { entraUserId: string; reason: string }[] }>(`/admin/groups/${group.key}/members/import-entra`, { method: 'POST', body: { entraUserIds: entraSelectedIds.value } })
    const skippedCount = result.skipped?.length ?? 0
    notify.success(skippedCount > 0
      ? `${result.imported} usuário(s) importado(s) do Entra ID. ${skippedCount} pulado(s) (sem conta BPM elegível ou inativo).`
      : `${result.imported} usuário(s) importado(s) do Entra ID.`)
    entraSelectedIds.value = []; entraMembers.value = []
    await openMembers(group); await loadGroups()
    entraImportedCount.value = result.imported
  } catch (e) { notify.error(e) } finally { importingEntra.value = false }
}
async function removeMember(member: any) {
  const group = membersGroup.value
  if (!group) return
  const detail = member.source === 'manual'
    ? 'O vínculo manual será removido. Se o acesso também vier do Entra ID ou de um mapeamento, ele será bloqueado apenas neste sistema.'
    : 'Este acesso vem do Entra ID ou de um mapeamento: será bloqueado apenas no BPM (o Entra ID não é alterado) e continuará bloqueado nas próximas sincronizações até você restaurar.'
  if (!window.confirm(`Remover ${member.name} do grupo ${group.name}?\n\n${detail}`)) return
  removingMemberId.value = member.id
  memberBlock.value = null
  try {
    await api(`/admin/groups/${group.key}/exclusions/${member.id}`, { method: 'PUT' })
    notify.success(`${member.name} foi removido(a) do grupo.`); await openMembers(group); await loadGroups()
  } catch (e) {
    // 409 group_last_responsible: o diálogo fica aberto, o motivo do servidor aparece no topo e o botão desse membro trava
    if (e instanceof ApiError && e.code === 'group_last_responsible') memberBlock.value = { memberId: member.id, message: e.message }
    else notify.error(e)
  } finally { removingMemberId.value = null }
}

/* ---------- usos, exclusão e arquivamento ---------- */
const showArchived = ref(false)
const visibleGroups = computed(() => groups.value.filter((g) => showArchived.value || !g.archived))
const archivedCount = computed(() => groups.value.filter((g) => g.archived).length)
const memberBlock = ref<{ memberId: string; message: string } | null>(null)
function groupState(g: Group): GroupState | null { return g.archived ? 'arquivado' : (g.usos?.kind ?? null) }
const STATE_PILL: Record<GroupState, { label: string; cls: string }> = {
  em_uso: { label: 'Em uso', cls: 'blue' }, historico: { label: 'Só histórico', cls: 'amber' }, livre: { label: 'Livre', cls: 'green' }, arquivado: { label: 'Arquivado', cls: 'neutral' },
}
const VERSION_STATE: Record<GroupUse['versionState'], string> = { published: 'publicada', draft: 'rascunho', replaced: 'substituída' }
function useVersion(u: GroupUse) { return u.versionLabel ?? `${VERSION_STATE[u.versionState] ?? u.versionState} v${u.version}` }
function usosCaption(g: Group): string {
  if (g.archived) return `Arquivado em ${fmtDate(g.archived.at)}${g.archived.by ? ` por ${g.archived.by}` : ''}`
  const usos = g.usos
  if (!usos) return ''
  if (usos.summary) return usos.summary
  if (usos.kind === 'livre') return 'Nada usa esta chave hoje'
  if (usos.kind === 'historico') {
    const u = usos.items[0]
    if (!u) return ''
    const reqs = u.instances?.closed ?? u.requests ?? 0
    return `${u.flowKey} v${u.version} (${VERSION_STATE[u.versionState]})${reqs ? ` · ${reqs} solicitações` : ''}`
  }
  const flows = [...new Set(usos.items.map((u) => u.flowKey))]
  return `Fluxos que usam: ${flows.slice(0, 2).join(', ')}${flows.length > 2 ? ` e mais ${flows.length - 2}` : ''}`
}
function fmtDate(iso: string) { const d = new Date(iso); return Number.isNaN(d.getTime()) ? iso : d.toLocaleDateString('pt-BR') }
function entraRefCount(g: Group) { return typeof g.entraRefs === 'number' ? g.entraRefs : (g.entraRefs ?? !!g.entraGroupId) ? 1 : 0 }

type GroupDialog =
  | { mode: 'delete'; group: Group; refused?: { message: string; items: GroupUse[] } }
  | { mode: 'archive'; group: Group; refused?: { message: string } }
  | { mode: 'blocked'; group: Group; title: string; message: string; items: GroupUse[] }
const groupDialog = ref<GroupDialog | null>(null)
const groupDialogBusy = ref(false)
let dialogOpener: HTMLElement | null = null
const dialogTitle = computed(() => {
  const d = groupDialog.value
  if (!d) return ''
  if (d.mode === 'delete') return `Excluir o grupo ${d.group.name}?`
  if (d.mode === 'archive') return `Arquivar o grupo ${d.group.name}?`
  return d.title
})
function openGroupDialog(d: GroupDialog, event?: Event) {
  dialogOpener = (event?.currentTarget as HTMLElement | null) ?? (document.activeElement as HTMLElement | null)
  groupDialog.value = d
}
function closeGroupDialog() { if (!groupDialogBusy.value) groupDialog.value = null }
function focusDialogTitle() { (document.getElementById('group-dialog-title') as HTMLElement | null)?.focus() }
function restoreDialogFocus() { dialogOpener?.focus?.(); dialogOpener = null }
function problemItems(e: ApiError): GroupUse[] {
  const p = e.problem as unknown as { usos?: { items?: GroupUse[] }; items?: GroupUse[] }
  return p.usos?.items ?? p.items ?? []
}
async function confirmDelete() {
  const d = groupDialog.value
  if (!d || d.mode !== 'delete') return
  groupDialogBusy.value = true
  try {
    await api<{ key?: string } | undefined>(`/admin/groups/${d.group.key}`, { method: 'DELETE' })
    notify.success(`O grupo ${d.group.name} foi excluído.`)
    groupDialogBusy.value = false; groupDialog.value = null; await loadGroups()
  } catch (e) {
    if (e instanceof ApiError && e.code === 'group_still_in_use') groupDialog.value = { ...d, refused: { message: e.message, items: problemItems(e) } }
    else if (e instanceof ApiError && e.code === 'group_in_use') groupDialog.value = { mode: 'blocked', group: d.group, title: e.problem.title || 'Este grupo não pode ser excluído', message: e.message, items: problemItems(e) }
    else notify.error(e)
  } finally { groupDialogBusy.value = false }
}
async function confirmArchive() {
  const d = groupDialog.value
  if (!d || d.mode !== 'archive') return
  groupDialogBusy.value = true
  try {
    await api<{ key?: string } | undefined>(`/admin/groups/${d.group.key}/archive`, { method: 'POST' })
    notify.success(`O grupo ${d.group.name} foi arquivado.`)
    groupDialogBusy.value = false; groupDialog.value = null; await loadGroups()
  } catch (e) {
    if (e instanceof ApiError && e.code === 'group_active_use') groupDialog.value = { mode: 'blocked', group: d.group, title: e.problem.title || 'Este grupo não pode ser arquivado', message: e.message, items: problemItems(e) }
    // 409 group_not_archivable: grupo livre se exclui, não se arquiva — o diálogo fica aberto com o motivo do servidor
    else if (e instanceof ApiError && e.code === 'group_not_archivable') groupDialog.value = { ...d, refused: { message: e.message } }
    else notify.error(e)
  } finally { groupDialogBusy.value = false }
}
const unarchivingKey = ref<string | null>(null)
/** Desarquivar não pede confirmação (padrão do arquivar-fluxos). */
async function unarchiveGroup(g: Group) {
  unarchivingKey.value = g.key
  try {
    await api<{ key?: string } | undefined>(`/admin/groups/${g.key}/unarchive`, { method: 'POST' })
    notify.success(`O grupo ${g.name} voltou a valer.`); await loadGroups()
  } catch (e) { notify.error(e) } finally { unarchivingKey.value = null }
}
async function restoreMember(member: any) {
  const group = membersGroup.value
  if (!group) return
  removingMemberId.value = member.id
  try {
    await api(`/admin/groups/${group.key}/exclusions/${member.id}`, { method: 'DELETE' })
    notify.success(`Bloqueio removido: ${member.name} volta a valer no grupo se a origem ainda concede o acesso.`); await openMembers(group); await loadGroups()
  } catch (e) { notify.error(e) } finally { removingMemberId.value = null }
}
async function openRoleMembers(role: Role) {
  roleMembership.value = role; roleCandidateUsers.value = []; roleLookup.value = null; selectedRoleUserIds.value = []; selectedRoleUsers.value = []; roleCandidatesError.value = ''
  roleFilters.value = { q: '', origin: '', authSource: '', active: '' }; roleUsers.value = []
  await loadRoleUsers(1)
}
async function loadRoleUsers(page = roleUsersMeta.value.currentPage) {
  const role = roleMembership.value
  if (!role) return
  roleUsersLoading.value = true; roleUsersError.value = ''
  const f = roleFilters.value
  try {
    const res = await api<{ data: RoleUser[]; meta: PageMeta }>(`/admin/roles/${encodeURIComponent(role.key)}/users`, {
      query: { page, perPage: ROLE_USERS_PER_PAGE, ...(f.q.trim() ? { q: f.q.trim() } : {}), ...(f.origin ? { origin: f.origin } : {}), ...(f.authSource ? { authSource: f.authSource } : {}), ...(f.active ? { active: f.active } : {}) },
    })
    roleUsers.value = res.data; roleUsersMeta.value = res.meta
  } catch (e) { roleUsersError.value = errorMessage(e) } finally { roleUsersLoading.value = false }
}
function onRoleSearchInput() {
  clearTimeout(roleSearchTimer)
  roleSearchTimer = setTimeout(() => void loadRoleUsers(1), 350)
}
function clearRoleFilters() {
  roleFilters.value = { q: '', origin: '', authSource: '', active: '' }
  void loadRoleUsers(1)
}
async function refreshRoleAfterChange(roleKey: string) {
  await Promise.all([loadRoles(), loadRoleUsers()])
  if (roleMembership.value?.key === roleKey) roleMembership.value = roles.value.find((r) => r.key === roleKey) ?? roleMembership.value
}
async function searchRoleCandidates(event: { query: string }) {
  const query = event.query.trim()
  if (query.length < 2) { roleCandidateUsers.value = []; return }
  loadingRoleCandidates.value = true
  try {
    roleCandidatesError.value = ''
    const roleKey = roleMembership.value?.key ?? ''
    const selected = new Set(selectedRoleUserIds.value)
    roleCandidateUsers.value = (await api<{ data: UserRow[] }>('/admin/managed-users', { query: { q: query, active: true, perPage: 50 } })).data.filter((u) => ['local', 'entra'].includes(u.authSource ?? '') && !selected.has(u.id) && !(u.roles ?? []).includes(roleKey))
  } catch (e) { roleCandidatesError.value = errorMessage(e) } finally { loadingRoleCandidates.value = false }
}
function selectRoleCandidate(event: { value: UserRow }) {
  const user = event.value
  if (!selectedRoleUserIds.value.includes(user.id)) {
    selectedRoleUserIds.value = [...selectedRoleUserIds.value, user.id]
    selectedRoleUsers.value = [...selectedRoleUsers.value, user]
  }
  roleLookup.value = null
  roleCandidateUsers.value = []
}
function removeSelectedRoleUser(user: UserRow) {
  selectedRoleUserIds.value = selectedRoleUserIds.value.filter((id) => id !== user.id)
  selectedRoleUsers.value = selectedRoleUsers.value.filter((item) => item.id !== user.id)
}
async function addRoleMembers() {
  if (!roleMembership.value || !selectedRoleUserIds.value.length) return
  savingRoleMembers.value = true
  try {
    await api(`/admin/roles/${encodeURIComponent(roleMembership.value.key)}/users`, { method: 'POST', body: { userIds: selectedRoleUserIds.value } })
    notify.success('Usuários adicionados ao papel.')
    selectedRoleUserIds.value = []; selectedRoleUsers.value = []; roleCandidateUsers.value = []
    await refreshRoleAfterChange(roleMembership.value.key)
  } catch (e) { notify.error(e) } finally { savingRoleMembers.value = false }
}
async function removeRoleMember(member: RoleUser) {
  const role = roleMembership.value
  if (!role || !member.manual) return
  const detail = member.origins.length > 1 ? '\n\nO papel continuará efetivo porque também vem do Entra ID.' : ''
  if (!window.confirm(`Remover a atribuição manual de ${role.name} para ${member.name}?${detail}`)) return
  removingRoleUserId.value = member.id
  try {
    await api(`/admin/roles/${encodeURIComponent(role.key)}/users/${member.id}`, { method: 'DELETE' })
    notify.success('Atribuição manual removida.')
    await refreshRoleAfterChange(role.key)
  } catch (e) { notify.error(e) } finally { removingRoleUserId.value = null }
}
function startNewGroup() {
  membersGroup.value = null
  groupMembers.value = []
  newGroupDraft.value = { key: '', name: '', description: '', entraGroupId: '', email: '' }
  memberLookup.value = null; candidateUsers.value = []; selectedUserIds.value = []; selectedGroupUsers.value = []; memberCandidatesError.value = ''
  newGroupOpen.value = true
}
async function createGroup() {
  const key = newGroupDraft.value.key.trim().toUpperCase()
  if (!/^[A-Z][A-Z0-9_]{0,39}$/.test(key)) { notify.error('Use uma chave iniciada por letra, com letras, números ou _ (até 40 caracteres).'); return }
  creatingGroup.value = true
  let created = false
  try {
    await api('/admin/groups', { method: 'POST', body: { ...newGroupDraft.value, key, description: newGroupDraft.value.description || null, entraGroupId: newGroupDraft.value.entraGroupId || null, email: newGroupDraft.value.email || null } })
    created = true
    if (selectedUserIds.value.length) await api(`/admin/groups/${encodeURIComponent(key)}/members`, { method: 'POST', body: { userIds: selectedUserIds.value } })
    notify.success('Grupo/raia criado e membros vinculados.')
    newGroupOpen.value = false; await loadGroups()
  } catch (e) {
    if (created) {
      newGroupOpen.value = false; await loadGroups()
      notify.error(`O grupo ${key} foi criado, mas não foi possível vincular todos os membros. Abra “Membros” para concluir a associação. ${errorMessage(e)}`)
    } else notify.error(e)
  } finally { creatingGroup.value = false }
}
</script>

<template>
  <div class="tm-crumbs"><span>Administração</span><span class="sep">›</span><span>Usuários e grupos</span></div>
  <div class="tm-heading"><div><h1>Usuários e grupos</h1><p class="tm-subtitle">Gerencie contas locais, consulte identidades Entra e administre grupos internos do BPM.</p></div></div>

<div class="tm-tabbar" data-tour="grupos-tabela" role="tablist" aria-label="Administração de identidades">
    <button v-for="(item, index) in tabs" :id="`identity-tab-${item.id}`" :key="item.id" class="tm-tab" :class="{ active: activeTab === item.id }" role="tab" :aria-selected="activeTab === item.id" :aria-controls="`identity-panel-${item.id}`" :tabindex="activeTab === item.id ? 0 : -1" @click="selectTab(item.id)" @keydown="onTabKeydown($event, index)">{{ item.label }}</button>
  </div>

  <div v-if="activeTab === 'users'" id="identity-panel-users" role="tabpanel" aria-labelledby="identity-tab-users" tabindex="0"><UsersWorkspace /></div>

  <section v-else-if="activeTab === 'groups'" id="identity-panel-groups" role="tabpanel" aria-labelledby="identity-tab-groups" tabindex="0" class="tm-panel">
    <div class="tm-panel-head"><div><div class="tm-panel-title">Grupos/Raias internos e associações</div><div class="tm-panel-caption">Vínculos manuais afetam somente o BPM; a sincronização Entra permanece independente. Raias usam hoje a chave global do grupo: o acesso alcança tarefas abertas que compartilham essa chave.</div></div><Button v-if="session.can('settingsManage')" class="tm-btn primary" label="Novo grupo/raia" @click="startNewGroup" /></div>
    <p v-if="error" class="tm-error" role="alert">{{ error }}</p><p v-else-if="loading" class="tm-empty" role="status">Carregando grupos…</p>
    <div v-if="!error && !loading" class="tm-group-toolbar"><label class="tm-group-archived-toggle"><Checkbox v-model="showArchived" binary input-id="groups-show-archived" /><span>Mostrar arquivados<template v-if="archivedCount"> ({{ archivedCount }})</template></span></label></div>
    <div v-if="!error && !loading" class="tm-table-wrap"><table class="tm-table tm-groups-table" style="min-width:0"><thead><tr><th>Chave</th><th>Grupo</th><th>Referência Entra</th><th>E-mail</th><th>Membros</th><th>Usos</th><th>Ações</th></tr></thead><tbody>
      <tr v-for="g in visibleGroups" :key="g.key" :class="{ 'tm-group-archived': g.archived }" :data-state="groupState(g) ?? undefined"><td><code>{{ g.key }}</code></td><td class="tm-strong">{{ g.name }}<div class="tm-flow-sub">{{ g.description }}</div></td><td><code v-if="g.entraGroupId">{{ g.entraGroupId }}</code><span v-else class="tm-pill amber">Sem grupo Entra</span></td><td>{{ g.email || '—' }}</td><td>{{ g.members }}</td>
        <td class="tm-group-usos"><template v-if="groupState(g)"><span class="tm-pill" :class="STATE_PILL[groupState(g)!].cls">{{ STATE_PILL[groupState(g)!].label }}<template v-if="groupState(g) === 'em_uso' && g.usos"> ({{ g.usos.total }})</template></span><div class="tm-flow-sub">{{ usosCaption(g) }}</div></template><span v-else class="tm-flow-sub">—</span></td>
        <td><div v-if="session.can('settingsManage')" class="tm-actions">
          <template v-if="g.archived"><button class="tm-btn small" :disabled="unarchivingKey === g.key" :aria-label="`Desarquivar o grupo ${g.name}`" @click="unarchiveGroup(g)">Desarquivar</button></template>
          <template v-else>
            <button class="tm-btn small" @click="openMembers(g)">Membros</button><button class="tm-btn small" @click="editing = { ...g }">Editar</button>
            <button v-if="groupState(g) === 'livre'" class="tm-btn small danger-outline" :aria-label="`Excluir o grupo ${g.name}`" @click="openGroupDialog({ mode: 'delete', group: g }, $event)"><i class="pi pi-trash" aria-hidden="true" />Excluir</button>
            <button v-else-if="groupState(g) === 'historico'" class="tm-btn small" :aria-label="`Arquivar o grupo ${g.name}`" @click="openGroupDialog({ mode: 'archive', group: g }, $event)"><i class="pi pi-inbox" aria-hidden="true" />Arquivar</button>
          </template>
        </div></td></tr>
      <tr v-if="!visibleGroups.length"><td colspan="7" class="tm-empty">{{ groups.length ? 'Nenhum grupo ativo. Marque "Mostrar arquivados" para ver os arquivados.' : 'Nenhum grupo cadastrado.' }}</td></tr>
    </tbody></table></div>
  </section>

  <section v-else id="identity-panel-roles" role="tabpanel" aria-labelledby="identity-tab-roles" tabindex="0" class="tm-panel">
    <div class="tm-panel-head"><div><div class="tm-panel-title">Papéis e permissões efetivas</div><div class="tm-panel-caption">Atribuições manuais valem somente no BPM; papéis do token e do Entra permanecem sob gestão das respectivas origens.</div></div></div>
    <section class="tm-gate-legend" aria-labelledby="gate-legend-title"><div class="tm-gate-legend-head"><h2 id="gate-legend-title">Legenda das permissões efetivas (Gates)</h2><p>Um Gate é uma permissão verificada pela API para autorizar uma capacidade. As permissões exibidas em cada papel são as capacidades efetivas daquele papel.</p></div><dl class="tm-gate-list"><div v-for="gate in gateDefinitions" :key="gate.key" class="tm-gate-item"><dt><code>{{ gate.key }}</code></dt><dd>{{ gate.description }}</dd></div></dl></section>
    <p v-if="error" class="tm-error" role="alert">{{ error }}</p><p v-else-if="loading" class="tm-empty" role="status">Carregando papéis…</p>
    <div v-else class="tm-table-wrap"><table class="tm-table" style="min-width:0"><thead><tr><th>Papel</th><th>Permissões efetivas (Gates)</th><th>Usuários relacionados</th><th>Mapeamentos Entra</th></tr></thead><tbody>
      <tr v-for="role in roles" :key="role.key"><td class="tm-strong">{{ role.name }}<div class="tm-flow-sub"><code>{{ role.key }}</code> · {{ role.userCount }} usuário(s)</div></td><td><span v-for="p in role.permissions" :key="p.key" class="tm-pill neutral" style="margin:2px">{{ p.key }}</span><span v-if="!role.permissions.length">—</span></td><td><Button class="tm-btn small" :label="`Ver usuários (${role.userCount})`" aria-haspopup="dialog" @click="openRoleMembers(role)" /></td><td><div v-for="m in role.directoryMappings" :key="m.entraGroupId">{{ m.group || m.entraGroupId }}</div><span v-if="!role.directoryMappings.length">—</span></td></tr>
      <tr v-if="!roles.length"><td colspan="4" class="tm-empty">Nenhum papel configurado.</td></tr>
    </tbody></table></div>
  </section>


  <Dialog :visible="!!membersGroup" modal header="Membros do grupo" :style="{ width: 'min(850px, 96vw)' }" @update:visible="(v) => { if (!v) membersGroup = null }">
    <template v-if="membersGroup"><div v-if="memberBlock" class="tm-note err tm-member-block" role="alert"><i class="pi pi-ban" aria-hidden="true" /><span>{{ memberBlock.message }}</span></div><p>{{ membersGroup.name }} · <code>{{ membersGroup.key }}</code>. Alterações manuais não escrevem no Entra ID.</p>
      <div class="tm-table-wrap"><table class="tm-table" style="min-width:0"><thead><tr><th>Usuário</th><th>Origem do vínculo</th><th>Ator / data</th><th>Ação</th></tr></thead><tbody><tr v-for="m in groupMembers" :key="m.id"><td>{{ m.name }}<div class="tm-flow-sub">{{ m.email }}</div></td><td>{{ MEMBER_SOURCE[m.source] ?? m.source }}</td><td>{{ m.createdBy || '—' }} {{ fmtDateTime(m.createdAt) }}</td><td><button v-if="session.can('settingsManage')" class="tm-btn small" :disabled="removingMemberId === m.id || memberBlock?.memberId === m.id" :aria-label="`Remover ${m.name} do grupo`" @click="removeMember(m)">Remover do grupo</button></td></tr><tr v-if="!groupMembers.length"><td colspan="4">Nenhum membro neste grupo.</td></tr></tbody></table></div>
      <p v-if="groupMembersTotal > groupMembers.length" class="tm-flow-sub" role="status">Mostrando {{ groupMembers.length }} de {{ groupMembersTotal }} membros.</p>
      <div v-if="groupExcluded.length" class="tm-panel" style="margin-top:16px;padding:14px"><h3 class="tm-membership-title">Removidos neste sistema ({{ groupExcluded.length }})</h3><p class="tm-flow-sub">O acesso ainda pode existir no Entra ID ou no mapeamento, mas não vale no BPM enquanto o bloqueio existir. Restaurar não escreve no Entra ID.</p>
        <div class="tm-table-wrap"><table class="tm-table" style="min-width:0"><thead><tr><th>Usuário</th><th>Removido por / data</th><th>Ação</th></tr></thead><tbody><tr v-for="x in groupExcluded" :key="x.id"><td>{{ x.name }}<div class="tm-flow-sub">{{ x.email }}</div></td><td>{{ x.createdBy || '—' }} {{ fmtDateTime(x.createdAt) }}</td><td><button v-if="session.can('settingsManage')" class="tm-btn small" :disabled="removingMemberId === x.id" :aria-label="`Restaurar ${x.name} no grupo`" @click="restoreMember(x)">Restaurar</button></td></tr></tbody></table></div></div>
      <div v-if="session.can('settingsManage')" class="tm-panel tm-membership-form tm-member-add-pinned" style="margin-top:16px;padding:14px"><h3 class="tm-membership-title">Adicionar usuários ativos</h3><div class="tm-lookup-field"><label for="group-member-lookup">Buscar e selecionar usuário</label><AutoComplete id="group-member-lookup" v-model="memberLookup" class="tm-identity-autocomplete" input-class="tm-identity-input" :suggestions="candidateUsers" option-label="name" :delay="300" :min-length="2" :loading="loadingCandidates" force-selection aria-label="Buscar usuários ativos por nome ou e-mail" placeholder="Digite ao menos 2 caracteres do nome ou e-mail" @complete="searchCandidates" @item-select="selectGroupCandidate"><template #option="{ option }"><div class="tm-user-option"><span>{{ option.name }}</span><small>{{ option.email || option.username || option.authSource }}</small></div></template></AutoComplete></div><div class="tm-selected-users"><span class="tm-selected-label">{{ selectedGroupUsers.length }} selecionado(s)</span><div v-for="user in selectedGroupUsers" :key="user.id" class="tm-selected-user"><span>{{ user.name }}<small>{{ user.email || user.username }}</small></span><Button class="tm-btn small" label="Remover" aria-label="Remover usuário selecionado" @click="removeSelectedGroupUser(user)" /></div><span v-if="!selectedGroupUsers.length" class="tm-flow-sub">Os usuários escolhidos aparecerão aqui.</span></div><Button class="tm-btn primary tm-membership-submit" label="Adicionar selecionados" :disabled="!selectedUserIds.length" @click="addMembers"/><p v-if="memberCandidatesError" class="tm-error tm-membership-error" role="alert">{{ memberCandidatesError }}</p></div>
      <div v-if="membersGroup.entraGroupId && session.can('settingsManage')" class="tm-panel tm-membership-form tm-entra-import" style="margin-top:16px;padding:14px">
        <h3 class="tm-membership-title">Importar do Entra ID</h3>
        <p class="tm-flow-sub" style="grid-column:1/-1">Busca os usuários do grupo {{ membersGroup.entraGroupId }} no Entra ID. Somente quem já tem conta no BPM pode ser importado; o Entra ID não é alterado.</p>
        <div class="tm-entra-actions"><Button class="tm-btn" label="Buscar usuários do Entra ID" :loading="entraMembersLoading" :disabled="entraMembersLoading || importingEntra" @click="loadEntraMembers" /><Button class="tm-btn primary" label="Importar selecionados" :loading="importingEntra" :disabled="!entraSelectedIds.length || entraMembersLoading || importingEntra" @click="importEntraMembers" /></div>
        <p v-if="entraImportedCount !== null" class="tm-flow-sub" role="status" style="grid-column:1/-1">{{ entraImportedCount }} usuário(s) importado(s) do Entra ID para este grupo.</p>
        <p v-if="entraMembersError" class="tm-error tm-membership-error" role="alert">{{ entraMembersError }}</p>
        <div v-else-if="entraMembers.length" class="tm-selected-users" style="grid-column:1/-1">
          <div class="tm-entra-select-head">
            <span class="tm-selected-label">{{ entraSelectedIds.length }} selecionado(s) de {{ entraMembers.length }} no Entra ID</span>
            <Button class="tm-btn small" :label="entraAllSelected ? 'Desmarcar todos' : 'Selecionar todos'" :disabled="!entraImportableIds.length || importingEntra" @click="toggleAllEntraMembers" />
          </div>
          <div v-for="member in entraMembers" :key="member.id" class="tm-entra-member" :class="{ disabled: !member.matched }">
            <Checkbox :input-id="`entra-member-${member.id}`" :model-value="entraSelectedIds.includes(member.id)" binary :disabled="!member.matched" :aria-label="`Selecionar ${member.name}`" @update:model-value="toggleEntraMember(member)" />
            <label :for="`entra-member-${member.id}`" class="tm-entra-member-label"><span>{{ member.name }}<small>{{ member.email || '—' }}</small></span><span v-if="!member.matched" class="tm-flow-sub">Sem usuário no BPM (não importável)</span></label>
          </div>
        </div>
        <p v-else-if="!entraMembersLoading" class="tm-flow-sub" style="grid-column:1/-1">Nenhum usuário retornado do Entra ID. Clique em “Buscar usuários do Entra ID” para consultar.</p>
      </div>
    </template>
  </Dialog>

  <Dialog :visible="!!roleMembership" modal :header="roleMembership ? `Usuários do papel ${roleMembership.name}` : 'Usuários do papel'" :style="{ width: 'min(980px, 96vw)' }" @update:visible="(v) => { if (!v) roleMembership = null }">
    <template v-if="roleMembership"><p class="tm-flow-sub"><code>{{ roleMembership.key }}</code> · {{ roleMembership.userCount }} usuário(s) com o papel efetivo. Atribuições manuais valem somente nesta aplicação; vínculos do token e do Entra são gerenciados na origem.</p>
      <form class="tm-role-filters" role="search" aria-label="Filtrar usuários do papel" @submit.prevent="loadRoleUsers(1)">
        <div class="tm-lookup-field tm-role-filter-q"><label for="role-users-q">Buscar</label><InputText id="role-users-q" v-model="roleFilters.q" class="tm-identity-input" placeholder="Nome, e-mail ou usuário" @input="onRoleSearchInput" /></div>
        <div class="tm-lookup-field"><label for="role-users-origin">Origem do vínculo</label><select id="role-users-origin" v-model="roleFilters.origin" class="tm-identity-input tm-role-select" @change="loadRoleUsers(1)"><option value="">Todas</option><option v-for="(label, key) in ROLE_ORIGIN" :key="key" :value="key">{{ label }}</option></select></div>
        <div class="tm-lookup-field"><label for="role-users-source">Tipo de conta</label><select id="role-users-source" v-model="roleFilters.authSource" class="tm-identity-input tm-role-select" @change="loadRoleUsers(1)"><option value="">Todas</option><option v-for="(label, key) in AUTH_SOURCE" :key="key" :value="key">{{ label }}</option></select></div>
        <div class="tm-lookup-field"><label for="role-users-active">Situação</label><select id="role-users-active" v-model="roleFilters.active" class="tm-identity-input tm-role-select" @change="loadRoleUsers(1)"><option value="">Todas</option><option value="true">Ativas</option><option value="false">Inativas</option></select></div>
        <Button type="button" class="tm-btn small tm-role-filter-clear" label="Limpar" :disabled="!roleFilters.q && !roleFilters.origin && !roleFilters.authSource && !roleFilters.active" @click="clearRoleFilters" />
      </form>
      <p v-if="roleUsersError" class="tm-error" role="alert">{{ roleUsersError }}</p>
      <div class="tm-table-wrap tm-role-users-wrap" :aria-busy="roleUsersLoading"><table class="tm-table" style="min-width:0"><thead><tr><th>Usuário</th><th>Conta</th><th>Origem do vínculo</th><th>Ação</th></tr></thead><tbody>
        <tr v-for="u in roleUsers" :key="u.id"><td class="tm-strong">{{ u.name }}<div class="tm-flow-sub">{{ u.email || u.username || '—' }}</div></td><td>{{ AUTH_SOURCE[u.authSource] ?? u.authSource }}<div v-if="!u.isActive"><span class="tm-pill amber">Inativa</span></div></td><td><span v-for="o in u.origins" :key="o" class="tm-pill" :class="o === 'manual' ? 'amber' : 'neutral'" style="margin:2px">{{ ROLE_ORIGIN[o] }}</span><span v-if="!u.origins.length" class="tm-pill neutral">Papel efetivo</span></td><td><Button v-if="u.manual && session.can('settingsManage')" class="tm-btn small" label="Remover vínculo" :disabled="removingRoleUserId === u.id" :aria-label="`Remover vínculo manual de ${u.name}`" @click="removeRoleMember(u)" /><span v-else class="tm-flow-sub">Gerenciado pela origem</span></td></tr>
        <tr v-if="!roleUsers.length"><td colspan="4" class="tm-empty">{{ roleUsersLoading ? 'Carregando usuários…' : 'Nenhum usuário encontrado com esses filtros.' }}</td></tr>
      </tbody></table></div>
      <div class="tm-role-pager"><span class="tm-flow-sub" role="status">{{ roleUsersMeta.total }} resultado(s) · página {{ roleUsersMeta.currentPage }} de {{ roleUsersMeta.lastPage }}</span><div class="tm-actions"><Button class="tm-btn small" label="Anterior" :disabled="roleUsersMeta.currentPage <= 1 || roleUsersLoading" @click="loadRoleUsers(roleUsersMeta.currentPage - 1)" /><Button class="tm-btn small" label="Próxima" :disabled="roleUsersMeta.currentPage >= roleUsersMeta.lastPage || roleUsersLoading" @click="loadRoleUsers(roleUsersMeta.currentPage + 1)" /></div></div>
      <div v-if="session.can('settingsManage')" class="tm-panel tm-membership-form tm-role-membership-form"><h3 class="tm-membership-title">Adicionar usuários ativos ao papel</h3>
        <div class="tm-lookup-field"><label for="role-member-lookup">Buscar e selecionar usuário</label><AutoComplete id="role-member-lookup" v-model="roleLookup" class="tm-identity-autocomplete" input-class="tm-identity-input" :suggestions="roleCandidateUsers" option-label="name" :delay="300" :min-length="2" :loading="loadingRoleCandidates" force-selection aria-label="Buscar usuários ativos por nome ou e-mail" placeholder="Digite ao menos 2 caracteres do nome ou e-mail" @complete="searchRoleCandidates" @item-select="selectRoleCandidate"><template #option="{ option }"><div class="tm-user-option"><span>{{ option.name }}</span><small>{{ option.email || option.username || option.authSource }}</small></div></template></AutoComplete></div>
        <div class="tm-selected-users"><span class="tm-selected-label">{{ selectedRoleUsers.length }} selecionado(s)</span><div v-for="user in selectedRoleUsers" :key="user.id" class="tm-selected-user"><span>{{ user.name }}<small>{{ user.email || user.username }}</small></span><Button class="tm-btn small" label="Remover" aria-label="Remover usuário selecionado" @click="removeSelectedRoleUser(user)" /></div><span v-if="!selectedRoleUsers.length" class="tm-flow-sub">Os usuários escolhidos aparecerão aqui.</span></div>
        <Button class="tm-btn primary tm-membership-submit" label="Adicionar ao papel" :disabled="!selectedRoleUserIds.length || savingRoleMembers" :loading="savingRoleMembers" @click="addRoleMembers"/>
        <p v-if="roleCandidatesError" class="tm-error tm-membership-error" role="alert">{{ roleCandidatesError }}</p>
      </div>
    </template>
  </Dialog>


  <Dialog :visible="newGroupOpen" modal header="Novo grupo/raia" :style="{ width: 'min(720px, 96vw)' }" @update:visible="(v) => { newGroupOpen = v }"><form v-if="newGroupOpen" class="tm-form tm-group-create-form" @submit.prevent="createGroup"><p class="tm-flow-sub">Cadastre a raia e, se desejar, vincule usuários ativos já existentes. O vínculo é interno ao BPM e não altera o Microsoft Entra ID.</p><div class="tm-field"><label for="new-group-key">Chave</label><InputText id="new-group-key" v-model="newGroupDraft.key" required maxlength="40" class="tm-identity-input" placeholder="Ex.: RH ou COMPRAS" /><small>Inicie com uma letra; use letras maiúsculas, números e _.</small></div><div class="tm-field"><label for="new-group-name">Nome</label><InputText id="new-group-name" v-model="newGroupDraft.name" required maxlength="120" class="tm-identity-input" /></div><div class="tm-field"><label for="new-group-description">Descrição</label><InputText id="new-group-description" v-model="newGroupDraft.description" maxlength="400" class="tm-identity-input" /></div><div class="tm-field"><label for="new-group-entra">Object ID do grupo no Entra ID (opcional)</label><InputText id="new-group-entra" v-model="newGroupDraft.entraGroupId" class="tm-identity-input" placeholder="UUID" /></div><div class="tm-field"><label for="new-group-email">E-mail de notificação (opcional)</label><InputText id="new-group-email" v-model="newGroupDraft.email" type="email" maxlength="200" class="tm-identity-input" /></div><div class="tm-field"><label for="new-group-member-lookup">Vincular membros cadastrados</label><AutoComplete id="new-group-member-lookup" v-model="memberLookup" class="tm-identity-autocomplete" input-class="tm-identity-input" :suggestions="candidateUsers" option-label="name" :delay="300" :min-length="2" :loading="loadingCandidates" force-selection aria-label="Buscar usuários ativos para vincular ao novo grupo" placeholder="Digite ao menos 2 caracteres do nome ou e-mail" @complete="searchCandidates" @item-select="selectGroupCandidate"><template #option="{ option }"><div class="tm-user-option"><span>{{ option.name }}</span><small>{{ option.email || option.username || option.authSource }}</small></div></template></AutoComplete><div class="tm-selected-users"><span class="tm-selected-label">{{ selectedGroupUsers.length }} selecionado(s)</span><div v-for="user in selectedGroupUsers" :key="user.id" class="tm-selected-user"><span>{{ user.name }}<small>{{ user.email || user.username }}</small></span><Button class="tm-btn small" label="Remover" aria-label="Remover usuário selecionado" @click="removeSelectedGroupUser(user)" /></div></div></div><div class="tm-actions" style="justify-content:flex-end"><Button type="button" class="tm-btn" label="Cancelar" @click="newGroupOpen = false" /><Button type="submit" class="tm-btn primary" label="Criar grupo e vincular" :disabled="creatingGroup" :loading="creatingGroup" /></div></form></Dialog>

  <Dialog :visible="!!groupDialog" modal :style="{ width: 'min(560px, 96vw)' }" :closable="!groupDialogBusy" :close-on-escape="groupDialog?.mode === 'blocked'" :dismissable-mask="groupDialog?.mode === 'blocked'" aria-labelledby="group-dialog-title" @update:visible="(v) => { if (!v) closeGroupDialog() }" @show="focusDialogTitle" @after-hide="restoreDialogFocus">
    <template #header><h2 id="group-dialog-title" class="tm-group-dialog-title" tabindex="-1">{{ dialogTitle }}</h2></template>
    <div v-if="groupDialog" class="tm-group-dialog" :data-mode="groupDialog.mode">
      <template v-if="groupDialog.mode === 'delete'">
        <template v-if="groupDialog.refused">
          <div class="tm-note err" role="alert"><i class="pi pi-ban" aria-hidden="true" /><span>{{ groupDialog.refused.message }}</span></div>
          <ul class="tm-group-uses" aria-label="Usos atuais da chave"><li v-for="(u, i) in groupDialog.refused.items" :key="i" class="tm-group-use"><div class="tm-group-use-head"><strong>{{ u.flowName || u.flowKey }}</strong><span class="tm-pill neutral">{{ useVersion(u) }}</span><span v-if="u.isNew !== false" class="tm-pill red">Novo</span></div><div class="tm-flow-sub">{{ u.whereLabel }}</div></li></ul>
        </template>
        <template v-else>
          <div class="tm-note ok"><i class="pi pi-check-circle" aria-hidden="true" /><span>O grupo está livre: nenhum fluxo, rascunho, regra ou catálogo usa a chave <code>{{ groupDialog.group.key }}</code>.</span></div>
          <dl class="tm-group-counts">
            <div><dt>Membros ativos</dt><dd>{{ groupDialog.group.activeMembers ?? groupDialog.group.members }}</dd></div>
            <div><dt>Referência Entra ID</dt><dd>{{ entraRefCount(groupDialog.group) }}</dd></div>
            <div><dt>Mapeamentos de papel</dt><dd>{{ groupDialog.group.roleMappings ?? 0 }}</dd></div>
          </dl>
          <div class="tm-note warn"><i class="pi pi-exclamation-triangle" aria-hidden="true" /><span>Quem só tinha acesso por este grupo <strong>perde o acesso às raias dele</strong>. Os vínculos com o Entra ID e os papéis do Entra não são alterados.</span></div>
          <p class="tm-flow-sub">A exclusão é definitiva: a chave, os membros manuais e os mapeamentos de papel do BPM são removidos.</p>
        </template>
      </template>
      <template v-else-if="groupDialog.mode === 'archive'">
        <div v-if="groupDialog.refused" class="tm-note err" role="alert"><i class="pi pi-ban" aria-hidden="true" /><span>{{ groupDialog.refused.message }}</span></div>
        <div v-else class="tm-note"><i class="pi pi-info-circle" aria-hidden="true" /><span>O grupo some das escolhas de "Quem executa?", contingência, regras de decisão e grupo iniciador. Ele continua nos registros antigos (linha do tempo, relatórios e tarefas encerradas). É possível desarquivar a qualquer momento.</span></div>
      </template>
      <template v-else>
        <div class="tm-note err" role="alert"><i class="pi pi-ban" aria-hidden="true" /><span>{{ groupDialog.message }}</span></div>
        <ul class="tm-group-uses" aria-label="Usos da chave"><li v-for="(u, i) in groupDialog.items" :key="i" class="tm-group-use"><div class="tm-group-use-head"><strong>{{ u.flowName || u.flowKey }}</strong><span class="tm-pill neutral">{{ useVersion(u) }}</span></div><div class="tm-flow-sub">{{ u.whereLabel }}</div></li></ul>
        <p class="tm-flow-sub">Para excluir, tire o grupo destes usos no editor e publique. Se o uso que resta for <strong>só histórico</strong> (versões substituídas e solicitações antigas), a tela oferece <strong>Arquivar</strong> no lugar da exclusão.</p>
      </template>
      <div class="tm-actions tm-group-dialog-actions">
        <button class="tm-btn" :disabled="groupDialogBusy" @click="closeGroupDialog">Voltar</button>
        <button v-if="groupDialog.mode === 'delete' && !groupDialog.refused" class="tm-btn danger-solid" :disabled="groupDialogBusy" @click="confirmDelete"><i class="pi pi-trash" aria-hidden="true" />Excluir grupo</button>
        <button v-else-if="groupDialog.mode === 'archive' && !groupDialog.refused" class="tm-btn primary" :disabled="groupDialogBusy" @click="confirmArchive"><i class="pi pi-inbox" aria-hidden="true" />Arquivar</button>
      </div>
    </div>
  </Dialog>

  <Dialog :visible="!!editing" modal header="Editar grupo" :style="{ width: 'min(480px, 96vw)' }" @update:visible="(v) => { if (!v) editing = null }"><template v-if="editing">
    <div class="tm-field"><label for="group-name">Nome</label><input id="group-name" v-model="editing.name" /></div><div class="tm-field"><label for="group-description">Descrição</label><textarea id="group-description" v-model="editing.description" /></div><div class="tm-field"><label for="group-entra">Object ID do grupo no Entra ID</label><input id="group-entra" v-model="editing.entraGroupId" /><div class="tm-hint">Associação de referência para sincronização. A edição não altera o diretório.</div></div><div class="tm-field"><label for="group-email">E-mail de notificação</label><input id="group-email" v-model="editing.email" type="email" /></div><div class="tm-actions" style="justify-content:flex-end"><button class="tm-btn" @click="editing = null">Cancelar</button><button class="tm-btn primary" @click="saveGroup">Salvar</button></div>
  </template></Dialog>
</template>

<style scoped>
.tm-group-toolbar { display: flex; justify-content: flex-end; padding: 10px 14px; border-bottom: 1px solid #edf1f4; }
.tm-group-archived-toggle { display: inline-flex; align-items: center; gap: 8px; color: #53677b; font-size: 12px; cursor: pointer; }
.tm-group-usos { min-width: 170px; }
.tm-group-usos .tm-flow-sub { margin-top: 4px; }
.tm-groups-table tr.tm-group-archived td { color: #8794a1; background: #f7f9fa; }
.tm-groups-table tr.tm-group-archived code { opacity: .75; }
.tm-actions .tm-btn .pi { font-size: 11px; }
.tm-group-dialog-title { margin: 0; color: #2c3e50; font-size: 16px; font-weight: 750; outline: none; }
.tm-group-dialog .tm-note:first-child { margin-top: 0; }
.tm-note.ok { background: var(--green-soft); color: #2f6a45; }
.tm-group-counts { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; margin: 14px 0 0; }
.tm-group-counts > div { padding: 10px 12px; border: 1px solid var(--line, #e7ebef); border-radius: 8px; background: #fbfcfd; }
.tm-group-counts dt { color: #738397; font-size: 11px; }
.tm-group-counts dd { margin: 2px 0 0; color: #2c3e50; font-size: 18px; font-weight: 750; }
.tm-group-uses { display: grid; gap: 8px; margin: 14px 0 0; padding: 0; list-style: none; }
.tm-group-use { padding: 10px 12px; border: 1px solid var(--line, #e7ebef); border-radius: 8px; }
.tm-group-use-head { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; color: #344455; font-size: 12px; }
.tm-group-dialog-actions { justify-content: flex-end; margin-top: 18px; }
.tm-member-block { margin: 0 0 12px; }
@media (max-width: 560px) { .tm-group-counts { grid-template-columns: 1fr; } }
.tm-membership-form { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: start; gap: 12px; }
.tm-membership-title { grid-column: 1 / -1; margin: 0 0 2px; color: #344455; font-size: 14px; }
.tm-identity-input { width: 100%; min-height: 38px; font-size: 12px; }
.tm-identity-autocomplete { display: flex; width: 100%; }
.tm-identity-autocomplete :deep(.p-autocomplete-input) { width: 100%; min-height: 38px; border-radius: 7px; border-color: var(--line, #d5dde6); font-size: 12px; }
.tm-identity-autocomplete :deep(.p-autocomplete-input:focus) { border-color: #f47b43; box-shadow: 0 0 0 2px rgb(244 123 67 / 14%); }
.tm-lookup-field, .tm-selected-users { display: grid; gap: 7px; min-width: 0; }
.tm-lookup-field > label { color: #53677b; font-size: 12px; font-weight: 600; }
.tm-selected-users { grid-column: 1 / -1; padding: 10px; border: 1px solid var(--line, #e7ebef); border-radius: 8px; background: #fbfcfd; }
.tm-selected-label { color: #53677b; font-size: 11px; font-weight: 700; }
.tm-selected-user { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 8px 0; border-top: 1px solid var(--line, #e7ebef); color: #344455; font-size: 12px; }
.tm-selected-user > span { display: grid; gap: 2px; }
.tm-selected-user small { color: #8794a1; font-size: 11px; }
.tm-membership-submit { min-height: 38px; align-self: end; }
.tm-membership-error { grid-column: 1 / -1; margin: 0; }
.tm-entra-actions { display: flex; gap: 8px; flex-wrap: wrap; grid-column: 1 / -1; }
.tm-entra-select-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; }
.tm-member-add-pinned { position: sticky; top: 0; z-index: 2; box-shadow: 0 8px 14px -10px rgba(28, 50, 69, 0.35); }
.tm-entra-member { display: flex; align-items: flex-start; gap: 8px; padding: 8px 0; border-top: 1px solid var(--line, #e7ebef); color: #344455; font-size: 12px; }
.tm-entra-member.disabled { color: #8794a1; }
.tm-entra-member-label { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex: 1; min-width: 0; cursor: pointer; }
.tm-entra-member.disabled .tm-entra-member-label { cursor: default; }
.tm-entra-member-label > span:first-child { display: grid; gap: 2px; min-width: 0; }
.tm-entra-member-label small { color: #8794a1; font-size: 11px; }
.tm-user-option { display: flex; flex-direction: column; gap: 2px; }
.tm-user-option small { color: #8794a1; font-size: 11px; }
.tm-role-user { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; margin: 3px 0; }
.tm-role-membership-form { margin-top: 14px; padding: 14px; }
.tm-gate-legend { margin: 0 16px 14px; border: 1px solid var(--line, #e7ebef); border-radius: 8px; overflow: hidden; }
.tm-gate-legend-head { padding: 13px 15px; background: #fbfcfd; border-bottom: 1px solid var(--line, #e7ebef); }
.tm-gate-legend-head h2 { margin: 0 0 4px; color: #344455; font-size: 13px; }
.tm-gate-legend-head p { margin: 0; color: #738397; font-size: 11px; }
.tm-gate-list { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); margin: 0; }
.tm-gate-item { display: grid; grid-template-columns: minmax(150px, .7fr) minmax(0, 1.5fr); gap: 10px; padding: 10px 14px; border-bottom: 1px solid var(--line, #edf0f3); }
.tm-gate-item:nth-child(odd) { border-right: 1px solid var(--line, #edf0f3); }
.tm-gate-item dt { font-size: 11px; font-weight: 700; }
.tm-gate-item dd { margin: 0; color: #617388; font-size: 11px; line-height: 1.5; }
.tm-role-filters { display: grid; grid-template-columns: minmax(200px, 2fr) repeat(3, minmax(130px, 1fr)) auto; align-items: end; gap: 10px; margin: 12px 0; }
.tm-role-select { padding: 0 8px; border: 1px solid var(--line, #d5dde6); border-radius: 7px; background: #fff; color: #344455; }
.tm-role-filter-clear { min-height: 38px; }
.tm-role-users-wrap { max-height: 46vh; overflow: auto; }
.tm-role-users-wrap[aria-busy="true"] { opacity: .6; }
.tm-role-pager { display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-top: 10px; }
.tm-group-create-form { gap: 12px; }
.tm-group-create-form > .tm-flow-sub, .tm-group-create-form > .tm-actions { grid-column: 1 / -1; }
.tm-group-create-form .tm-field { margin: 0; }
.tm-group-create-form .tm-field > small { color: #7c8b9b; font-size: 11px; }
@media (max-width: 760px) { .tm-membership-form { grid-template-columns: 1fr; } .tm-membership-title, .tm-membership-error, .tm-selected-users { grid-column: auto; } .tm-membership-submit { justify-self: start; } .tm-gate-list { grid-template-columns: 1fr; } .tm-gate-item:nth-child(odd) { border-right: 0; } .tm-role-filters { grid-template-columns: 1fr 1fr; } .tm-role-filter-q { grid-column: 1 / -1; } .tm-role-pager { flex-direction: column; align-items: flex-start; } }
@media (max-width: 480px) { .tm-gate-item { grid-template-columns: 1fr; gap: 4px; } }
</style>
