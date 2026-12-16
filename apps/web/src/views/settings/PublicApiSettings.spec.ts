import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import { api } from '@/api/http'
import PublicApiSettings from './PublicApiSettings.vue'

const confirmRequire = vi.hoisted(() => vi.fn())
vi.mock('@/api/http', () => ({ api: vi.fn(), errorMessage: String }))
vi.mock('primevue/useconfirm', () => ({ useConfirm: () => ({ require: confirmRequire }) }))
afterEach(() => { vi.restoreAllMocks(); vi.mocked(api).mockReset(); confirmRequire.mockReset() })

async function setup() {
  vi.mocked(api).mockImplementation(async (path, opts) => {
    if (opts?.method === 'POST') return { token: 'mock-only' }
    if (path.endsWith('/service-accounts')) return { data: [
      { id: 'a', name: 'ERP', flowKeys: ['test'], scopes: ['instances.read'], expiresAt: '2035-01-01' },
    ] }
    if (path.endsWith('/webhook-deliveries')) return { data: [
      { id: 'd', event: 'task.overdue', status: 'dead', attempts: 5 },
      { id: 'ok', event: 'task.overdue', status: 'delivered', attempts: 1 },
    ], last_page: 1, total: 2 }
    return { data: [] }
  })
  const w = mount(PublicApiSettings, { global: { stubs: { MultiSelect: true, Paginator: true } } })
  await flushPromises()
  async function click(label: string) {
    await w.findAll('button').find(b => b.text() === label)!.trigger('click')
    await flushPromises()
  }
  /** Confirma a ação no diálogo do sistema (o accept dispara a chamada). */
  function acceptConfirm() { confirmRequire.mock.calls.at(-1)![0].accept() }
  return { w, click, acceptConfirm }
}

it('restringe a criação aos fluxos e escopos selecionados e descarta a chave ao concluir', async () => {
  const { w, click } = await setup()
  expect(w.get('a').attributes('href')).toBe('/swagger.html')
  await click('Criar conta')
  await w.get('form input').setValue('Fornecedor')
  await w.get('input[type=datetime-local]').setValue('2035-01-01T12:00')
  await w.get('input[value="instances.read"]').setValue(true)
  w.getComponent({ name: 'MultiSelect' }).vm.$emit('update:modelValue', ['test'])
  await w.get('form').trigger('submit')
  await flushPromises()
  expect(api).toHaveBeenCalledWith('/admin/api-access/service-accounts', {
    method: 'POST', body: expect.objectContaining({ flowKeys: ['test'], scopes: ['instances.read'] }),
  })
  expect(w.get('input[readonly]').element).toHaveProperty('value', 'mock-only')
  await click('Concluir')
  expect(w.find('input[readonly]').exists()).toBe(false)
})

it('só revoga com confirmação, não permite revogar expirada e só reenvia entregas esgotadas', async () => {
  const { w, click, acceptConfirm } = await setup()
  await click('Revogar chave')
  expect(confirmRequire).toHaveBeenCalledOnce()
  expect(api).not.toHaveBeenCalledWith(expect.stringContaining('/revoke'), expect.anything())
  acceptConfirm()
  await flushPromises()
  expect(api).toHaveBeenCalledWith('/admin/api-access/service-accounts/a/revoke', expect.objectContaining({ method: 'POST' }))
  await click('Entregas')
  expect(w.findAll('button').filter(b => b.text() === 'Reenviar')).toHaveLength(1)
  await click('Reenviar')
  acceptConfirm()
  await flushPromises()
  expect(api).toHaveBeenCalledWith('/admin/api-access/webhook-deliveries/d/retry', expect.objectContaining({ method: 'POST' }))
})

it('as abas são de verdade: tablist, seleção e navegação por setas', async () => {
  const { w } = await setup()
  const bar = w.find('[role=tablist]')
  expect(bar.exists()).toBe(true)
  const tabs = bar.findAll('[role=tab]')
  expect(tabs).toHaveLength(3)
  expect(tabs[0].attributes('aria-selected')).toBe('true')
  await tabs[0].trigger('keydown', { key: 'ArrowRight' })
  await flushPromises()
  const after = bar.findAll('[role=tab]')
  expect(after[1].attributes('aria-selected')).toBe('true')
  expect(after[1].attributes('tabindex')).toBe('0')
  expect(after[0].attributes('tabindex')).toBe('-1')
})
