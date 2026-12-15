import { flushPromises, mount } from '@vue/test-utils'
import PrimeVue from 'primevue/config'
import ToastService from 'primevue/toastservice'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useSession } from '@/stores/session'
import AdminGroupsView from './AdminGroupsView.vue'

vi.mock('vue-router', () => ({ useRoute: () => ({ query: {} }), useRouter: () => ({ replace: vi.fn() }) }))
vi.mock('@/auth', () => ({ auth: { getToken: async () => 'dev:admin' } }))

const group = { key: 'CQ', name: 'CQ / Recebimento', description: 'Qualidade', entraGroupId: null, email: null, members: 2 }
const members = {
  group: { key: 'CQ', name: 'CQ / Recebimento' },
  data: [
    { id: 'u1', name: 'Pessoa Manual', email: 'manual@example.test', authSource: 'local', active: true, source: 'manual', createdAt: '2026-10-16T12:00:00Z', createdBy: 'Ana' },
    { id: 'u2', name: 'Pessoa Entra', email: 'entra@example.test', authSource: 'entra', active: true, source: 'entra_sync', createdAt: null, createdBy: null },
  ],
  excluded: [{ id: 'u3', name: 'Pessoa Bloqueada', email: 'bloq@example.test', authSource: 'entra', createdAt: '2026-10-16T13:00:00Z', createdBy: 'Ana' }],
  meta: { currentPage: 1, lastPage: 1, total: 2 },
}

describe('AdminGroupsView — membros de grupos/raias', () => {
  let calls: { method: string; url: string }[]

  beforeEach(() => {
    calls = []
    vi.stubGlobal('confirm', vi.fn(() => true))
    vi.stubGlobal('matchMedia', (q: string) => ({ matches: true, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn(), addListener: vi.fn(), removeListener: vi.fn() }))
    vi.stubGlobal('fetch', vi.fn(async (url: string | URL, init?: RequestInit) => {
      const u = String(url)
      const method = init?.method ?? 'GET'
      calls.push({ method, url: u })
      if (method !== 'GET') return new Response(null, { status: 204 })
      if (u.includes('/admin/groups/CQ/members')) return new Response(JSON.stringify(members), { status: 200 })
      if (u.includes('/admin/groups')) return new Response(JSON.stringify({ data: [group] }), { status: 200 })
      if (u.includes('/facets')) return new Response(JSON.stringify({ data: { total: 0, source: {}, active: { true: 0, false: 0 }, category: {}, attention: {}, areas: [], roles: [] } }), { status: 200 })
      return new Response(JSON.stringify({ data: [], meta: { currentPage: 1, lastPage: 1, perPage: 25, total: 0 } }), { status: 200 })
    }))
  })
  afterEach(() => vi.unstubAllGlobals())

  async function open(manage: boolean) {
    const pinia = createPinia()
    setActivePinia(pinia)
    const session = useSession()
    session.me = { id: 'a', name: 'Ana', email: null, area: null, roles: [], groups: [], permissions: { settingsManage: manage } } as never
    session.meta = { groups: [] } as never
    const w = mount(AdminGroupsView, { global: { plugins: [PrimeVue, ToastService, pinia], stubs: { RouterLink: true, Dialog: { props: ['visible', 'header'], template: '<div v-if="visible" class="dlg"><slot /></div>' }, Drawer: true } } })
    await flushPromises()
    await w.findAll('[role="tab"]').find((t) => t.text() === 'Grupos/Raias')!.trigger('click')
    await flushPromises()
    await w.findAll('button').find((b) => b.text() === 'Membros')?.trigger('click')
    await flushPromises()
    return w
  }

  it('mostra a origem de cada vínculo e oferece "Remover do grupo" para qualquer origem; o bloqueio chama a API e recarrega', async () => {
    const w = await open(true)
    const dialog = w.find('.dlg')
    expect(dialog.text()).toContain('Manual — BPM')
    expect(dialog.text()).toContain('Entra ID — sincronização')
    expect(dialog.text()).not.toContain('entra_sync')
    expect(calls.find((c) => c.url.includes('/admin/groups/CQ/members'))!.url).toContain('perPage=100')

    const removeButtons = dialog.findAll('button').filter((b) => b.text() === 'Remover do grupo')
    expect(removeButtons).toHaveLength(2)
    const before = calls.length
    await removeButtons[1].trigger('click')
    await flushPromises()
    const put = calls.slice(before).find((c) => c.method === 'PUT')!
    expect(put.url).toContain('/admin/groups/CQ/exclusions/u2')
    expect(calls.slice(before).some((c) => c.method === 'GET' && c.url.includes('/admin/groups/CQ/members'))).toBe(true)
    expect(window.confirm).toHaveBeenCalledTimes(1)
    expect(String((window.confirm as unknown as ReturnType<typeof vi.fn>).mock.calls[0][0])).toContain('o Entra ID não é alterado')
  })

  it('lista os removidos neste sistema e permite restaurar', async () => {
    const w = await open(true)
    const dialog = w.find('.dlg')
    expect(dialog.text()).toContain('Removidos neste sistema (1)')
    expect(dialog.text()).toContain('Pessoa Bloqueada')
    const before = calls.length
    await dialog.findAll('button').find((b) => b.text() === 'Restaurar')!.trigger('click')
    await flushPromises()
    const del = calls.slice(before).find((c) => c.method === 'DELETE')!
    expect(del.url).toContain('/admin/groups/CQ/exclusions/u3')
  })

  it('sem settings.manage não há como abrir os membros nem remover/restaurar (a API também nega)', async () => {
    const w = await open(false)
    expect(w.find('.dlg').exists()).toBe(false)
    expect(w.findAll('button').filter((b) => ['Membros', 'Remover do grupo', 'Restaurar'].includes(b.text()))).toHaveLength(0)
  })
})

describe('AdminGroupsView — importar usuários do Entra ID', () => {
  let calls: { method: string; url: string; body?: unknown }[]

  const entraGroup = { key: 'CQ', name: 'CQ / Recebimento', description: 'Qualidade', entraGroupId: 'entra-group-1', email: null, members: 1 }
  const entraMembers = {
    data: [
      { id: 'e1', displayName: 'Entra Um', mail: 'um@example.test', matched: true },
      { id: 'e2', displayName: 'Entra Dois', mail: 'dois@example.test', matched: false },
    ],
  }

  beforeEach(() => {
    calls = []
    vi.stubGlobal('matchMedia', (q: string) => ({ matches: true, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn(), addListener: vi.fn(), removeListener: vi.fn() }))
  })
  afterEach(() => vi.unstubAllGlobals())

  function stubFetch(opts: { withEntra?: boolean; entraMembersStatus?: number; importedMember?: boolean } = {}) {
    const { withEntra = true, entraMembersStatus = 200, importedMember = false } = opts
    vi.stubGlobal('fetch', vi.fn(async (url: string | URL, init?: RequestInit) => {
      const u = String(url)
      const method = init?.method ?? 'GET'
      calls.push({ method, url: u, body: init?.body })
      if (method === 'POST' && u.includes('/members/import-entra')) return new Response(JSON.stringify({ imported: 1 }), { status: 200 })
      if (method !== 'GET') return new Response(null, { status: 204 })
      if (withEntra && u.includes('/admin/groups/CQ/entra-members')) return entraMembersStatus === 200
        ? new Response(JSON.stringify(entraMembers), { status: 200 })
        : new Response(JSON.stringify({ title: 'Erro', status: 422, detail: 'O grupo BPM não tem Object ID do Entra ID.', code: 'group_without_entra_id' }), { status: 422 })
      if (u.includes('/admin/groups/CQ/members')) {
        const data = importedMember
          ? [{ id: 'u4', name: 'Pessoa Importada', email: 'importada@example.test', authSource: 'entra', active: true, source: 'entra_import', createdAt: '2026-12-11T12:00:00Z', createdBy: null }]
          : members.data
        return new Response(JSON.stringify({ ...members, data }), { status: 200 })
      }
      if (u.includes('/admin/groups')) return new Response(JSON.stringify({ data: [withEntra ? entraGroup : group] }), { status: 200 })
      if (u.includes('/facets')) return new Response(JSON.stringify({ data: { total: 0, source: {}, active: { true: 0, false: 0 }, category: {}, attention: {}, areas: [], roles: [] } }), { status: 200 })
      return new Response(JSON.stringify({ data: [], meta: { currentPage: 1, lastPage: 1, perPage: 25, total: 0 } }), { status: 200 })
    }))
  }

  async function open(manage: boolean, opts: { withEntra?: boolean; entraMembersStatus?: number; importedMember?: boolean } = {}) {
    stubFetch(opts)
    const pinia = createPinia()
    setActivePinia(pinia)
    const session = useSession()
    session.me = { id: 'a', name: 'Ana', email: null, area: null, roles: [], groups: [], permissions: { settingsManage: manage } } as never
    session.meta = { groups: [] } as never
    const w = mount(AdminGroupsView, { global: { plugins: [PrimeVue, ToastService, pinia], stubs: { RouterLink: true, Dialog: { props: ['visible', 'header'], template: '<div v-if="visible" class="dlg"><slot /></div>' }, Drawer: true } } })
    await flushPromises()
    await w.findAll('[role="tab"]').find((t) => t.text() === 'Grupos/Raias')!.trigger('click')
    await flushPromises()
    await w.findAll('button').find((b) => b.text() === 'Membros')?.trigger('click')
    await flushPromises()
    return w
  }

  it('sem entra_group_id a seção "Importar do Entra ID" não aparece', async () => {
    const w = await open(true, { withEntra: false })
    expect(w.find('.dlg').text()).not.toContain('Importar do Entra ID')
    expect(calls.some((c) => c.url.includes('/entra-members'))).toBe(false)
  })

  it('busca usuários do Entra ID, desabilita os não-matched e importa os selecionados recarregando a lista', async () => {
    const w = await open(true)
    const dialog = w.find('.dlg')
    expect(dialog.text()).toContain('Importar do Entra ID')

    const importBtn = () => dialog.findAll('button').find((b) => b.text() === 'Importar selecionados')!
    expect(importBtn().attributes('disabled')).toBeDefined()
    expect(calls.some((c) => c.url.includes('/entra-members'))).toBe(false)

    await dialog.findAll('button').find((b) => b.text() === 'Buscar usuários do Entra ID')!.trigger('click')
    await flushPromises()
    expect(calls.some((c) => c.url.includes('/admin/groups/CQ/entra-members'))).toBe(true)
    expect(dialog.text()).toContain('Entra Um')
    expect(dialog.text()).toContain('Entra Dois')
    expect(dialog.text()).toContain('Sem usuário no BPM (não importável)')
    expect(importBtn().attributes('disabled')).toBeDefined()

    const inputs = dialog.findAll('input[type="checkbox"]')
    expect(inputs).toHaveLength(2)
    expect(inputs[1].attributes('disabled')).toBeDefined()
    await inputs[0].trigger('change')
    await inputs[1].trigger('change')
    expect(importBtn().attributes('disabled')).toBeUndefined()

    const before = calls.length
    await importBtn().trigger('click')
    await flushPromises()
    const post = calls.slice(before).find((c) => c.method === 'POST' && c.url.includes('/admin/groups/CQ/members/import-entra'))!
    expect(JSON.parse(String(post.body))).toEqual({ entraUserIds: ['e1'] })
    expect(calls.slice(before).some((c) => c.method === 'GET' && c.url.includes('/admin/groups/CQ/members'))).toBe(true)
    expect(dialog.text()).toContain('1 usuário(s) importado(s) do Entra ID')
  })

  it('"Selecionar todos" marca só os importáveis e alterna para "Desmarcar todos"', async () => {
    const w = await open(true)
    const dialog = w.find('.dlg')
    await dialog.findAll('button').find((b) => b.text() === 'Buscar usuários do Entra ID')!.trigger('click')
    await flushPromises()

    const selectAll = () => dialog.findAll('button').find((b) => b.text() === 'Selecionar todos')!
    const importBtn = () => dialog.findAll('button').find((b) => b.text() === 'Importar selecionados')!
    await selectAll().trigger('click')
    await flushPromises()
    expect(dialog.text()).toContain('1 selecionado(s) de 2 no Entra ID')
    expect(importBtn().attributes('disabled')).toBeUndefined()
    expect(dialog.findAll('input[type="checkbox"]')[1].attributes('disabled')).toBeDefined()

    await dialog.findAll('button').find((b) => b.text() === 'Desmarcar todos')!.trigger('click')
    await flushPromises()
    expect(dialog.text()).toContain('0 selecionado(s) de 2 no Entra ID')
    expect(importBtn().attributes('disabled')).toBeDefined()
  })

  it('mostra mensagem de erro (errorMessage) quando a busca falha', async () => {
    const w = await open(true, { entraMembersStatus: 422 })
    const dialog = w.find('.dlg')
    await dialog.findAll('button').find((b) => b.text() === 'Buscar usuários do Entra ID')!.trigger('click')
    await flushPromises()
    expect(dialog.text()).toContain('O grupo BPM não tem Object ID do Entra ID.')
  })

  it('exibe a nova origem "Importado do Entra ID" na tabela de membros', async () => {
    const w = await open(true, { importedMember: true })
    const dialog = w.find('.dlg')
    expect(dialog.text()).toContain('Importado do Entra ID')
    expect(dialog.text()).toContain('Pessoa Importada')
    expect(dialog.text()).not.toContain('entra_import')
  })
})
