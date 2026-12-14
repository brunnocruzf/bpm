import { flushPromises, mount } from '@vue/test-utils'
import PrimeVue from 'primevue/config'
import ToastService from 'primevue/toastservice'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import GoogleDirectorySettings from './GoogleDirectorySettings.vue'

vi.mock('@/auth', () => ({ auth: { getToken: async () => 'dev:admin' } }))

const SCOPES = [
  'https://www.googleapis.com/auth/admin.directory.user.readonly',
  'https://www.googleapis.com/auth/admin.directory.group.readonly',
  'https://www.googleapis.com/auth/admin.directory.group.member.readonly',
]

const view = (value: Record<string, unknown> = {}) => ({
  key: 'google.directory', label: 'Google Workspace — importação', status: 'test_pending', statusDetail: 'Teste a conexão.', version: 3, requiresActivation: false, activatedAt: null,
  updatedAt: null, updatedBy: null, lastValidation: null, lastValidatedAt: null,
  value: {
    enabled: true, transport: 'google', customerId: 'my_customer', adminEmail: 'admin@tmsa.example', scope: 'groups', groups: [{ id: 'compras@tmsa.example', name: 'Compras' }], includeSuspended: false,
    scheduleMinutes: 0, staleAfterHours: 48, checklist: {}, scopes: SCOPES,
    serviceAccount: { clientEmail: 'bpm-sync@proj.iam.gserviceaccount.com', clientId: '123456789012345678901', projectId: 'proj', keyId: 'k1' }, credential: { configured: true }, ...value,
  },
})

const run = (over: Record<string, unknown> = {}) => ({
  id: 'r1', mode: 'full', trigger: 'manual', status: 'completed', transport: 'google', startedAt: '2026-12-12T10:00:00Z', finishedAt: '2026-12-12T10:00:05Z', durationMs: 5000,
  totals: { created: 3, updated: 0, disabled: 0, unchanged: 0 }, errorCode: null, errorMessage: null, cursorAdvanced: true, requestedBy: 'Admin', createdAt: '2026-12-12T10:00:00Z', correlationId: 'c1', errorsCount: 0, ...over,
})

describe('Configurações → Autenticação → Google Workspace — usuários e grupos', () => {
  let calls: { method: string; url: string; body: any }[]
  let effective: string
  let current: ReturnType<typeof view>

  beforeEach(() => {
    calls = []
    effective = 'google'
    current = view()
    vi.stubGlobal('matchMedia', (q: string) => ({ matches: false, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn(), addListener: vi.fn(), removeListener: vi.fn() }))
    vi.stubGlobal('fetch', vi.fn(async (url: string | URL, init?: RequestInit) => {
      const u = String(url)
      const body = init?.body ? JSON.parse(String(init.body)) : null
      calls.push({ method: init?.method ?? 'GET', url: u, body })
      const ok = (data: unknown, status = 200) => new Response(JSON.stringify(data), { status })
      if (u.endsWith('/identity/provider')) return ok({ value: { effective, chosen: true } })
      if (u.includes('/admin/google/') && effective !== 'google') return ok({ status: 404, title: 'Não encontrado', code: 'not_found' }, 404)
      if (u.endsWith('/admin/google/sync/runs')) return ok({ data: [run()], overview: { lastSuccessAt: '2026-12-12T10:00:05Z', nextRunAt: null, alerts: [{ code: 'stale', message: 'Nenhuma importação concluída nas últimas 48 horas.' }], counts: { users: 3, activeUsers: 3, groups: 2, memberships: 3 } } })
      if (u.endsWith('/admin/google/mappings') && init?.method !== 'POST') return ok({ data: [], roles: ['Bpm.Reporter', 'Bpm.Admin'], privilegedRoles: ['Bpm.Admin'], groups: [{ key: 'CQ', name: 'CQ' }] })
      if (u.endsWith('/admin/google/groups')) return ok({ data: [{ objectId: 'grp-compras', name: 'Compras', members: 2, removed: false }] })
      if (u.endsWith('/admin/google/sync/preview') || u.endsWith('/admin/google/sync/run')) return ok(run({ status: 'queued', mode: u.endsWith('preview') ? 'preview' : 'full' }), 202)
      if (init?.method === 'PUT') current = view(body.removeCredential ? { credential: { configured: false }, serviceAccount: null } : { adminEmail: body.adminEmail })
      return ok(current)
    }))
  })
  afterEach(() => vi.unstubAllGlobals())

  async function render() {
    setActivePinia(createPinia())
    const w = mount(GoogleDirectorySettings, { global: { plugins: [PrimeVue, ToastService], stubs: { RouterLink: true } } })
    await flushPromises()
    return w
  }
  const btn = (w: Awaited<ReturnType<typeof render>>, text: string) => w.findAll('button').find((b) => b.text().includes(text))!

  it('mostra a conta de serviço gravada, o ID do cliente e os três escopos somente leitura para a delegação — e nunca a chave', async () => {
    const w = await render()
    expect(w.text()).toContain('bpm-sync@proj.iam.gserviceaccount.com')
    expect(w.text()).toContain('123456789012345678901')
    for (const s of SCOPES) expect(w.text()).toContain(s)
    expect(SCOPES.every((s) => s.endsWith('.readonly'))).toBe(true)
    expect(w.text()).not.toContain('PRIVATE KEY')
    expect((w.find('#gd-key').element as HTMLTextAreaElement).value).toBe('')
  })

  it('envia a chave JSON só ao salvar, limpa o campo e não a mantém na tela', async () => {
    const w = await render()
    await w.find('#gd-key').setValue('{"type":"service_account"}')
    await btn(w, 'Salvar').trigger('click')
    await flushPromises()
    const put = calls.find((c) => c.method === 'PUT')!
    expect(put.url).toContain('/admin/settings/google/directory')
    expect(put.body.serviceAccountJson).toBe('{"type":"service_account"}')
    expect(put.body.adminEmail).toBe('admin@tmsa.example')
    expect((w.find('#gd-key').element as HTMLTextAreaElement).value).toBe('')
  })

  it('com o Google em uso, lista execuções, alertas e permite prévia e importação', async () => {
    const w = await render()
    expect(w.text()).toContain('Execuções')
    expect(w.text()).toContain('Nenhuma importação concluída nas últimas 48 horas')
    expect(w.text()).toContain('3 ativos de 3')
    await btn(w, 'Executar prévia').trigger('click')
    await flushPromises()
    expect(calls.some((c) => c.method === 'POST' && c.url.endsWith('/admin/google/sync/preview'))).toBe(true)
    await btn(w, 'Importar agora').trigger('click')
    await flushPromises()
    expect(calls.some((c) => c.method === 'POST' && c.url.endsWith('/admin/google/sync/run'))).toBe(true)
  })

  it('sem o Google em uso, prepara e testa a conexão mas não chama importação, histórico nem mapeamentos', async () => {
    effective = 'entra'
    const w = await render()
    expect(w.text()).toContain('só ficam disponíveis quando o')
    expect(calls.some((c) => c.url.includes('/admin/google/'))).toBe(false)
    expect(btn(w, 'Executar prévia').attributes('disabled')).toBeDefined()
    expect(btn(w, 'Importar agora').attributes('disabled')).toBeDefined()
    await btn(w, 'Testar conexão e permissões').trigger('click')
    await flushPromises()
    expect(calls.some((c) => c.method === 'POST' && c.url.endsWith('/admin/settings/google/directory/test'))).toBe(true)
  })

  it('mapeamento de grupo importado exige justificativa para papel privilegiado', async () => {
    const w = await render()
    await w.find('#gm-g').setValue('grp-compras')
    expect(w.text()).not.toContain('Justificativa (aprovação)')
    // escolher um papel privilegiado pelo estado do formulário
    ;(w.vm as any).mapForm.tmsaRoles = ['Bpm.Admin']
    await flushPromises()
    expect(w.text()).toContain('Justificativa (aprovação)')
  })

  it('remover a chave pede ao servidor (somente escrita) e a tela deixa de mostrá-la', async () => {
    const w = await render()
    await btn(w, 'Remover a chave').trigger('click')
    await flushPromises()
    expect(calls.find((c) => c.method === 'PUT')!.body).toEqual({ removeCredential: true })
    expect(w.text()).not.toContain('Chave gravada para')
  })
})
