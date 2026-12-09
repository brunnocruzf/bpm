import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import NewFlowDialog from './NewFlowDialog.vue'

vi.mock('@/composables/notify', () => ({ useNotify: () => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }) }))
const session = reactive({ meta: { categories: ['Qualidade', 'Compras', 'Outros'] } })
vi.mock('@/stores/session', () => ({ useSession: () => session }))
vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const Dialog = { props: ['visible'], template: '<div v-if="visible"><slot /></div>' }
const open = async () => {
  const w = mount(NewFlowDialog, { props: { visible: true }, global: { stubs: { Dialog } } })
  await flushPromises()
  return w
}
beforeEach(() => { session.meta.categories = ['Qualidade', 'Compras', 'Outros'] })
afterEach(() => { document.body.innerHTML = '' })

describe('Novo fluxo e as áreas (N31)', () => {
  it('lista só as áreas atuais e começa numa que existe', async () => {
    const w = await open()
    expect(w.findAll('#nf-cat option').map((o) => o.text())).toEqual(['Qualidade', 'Compras', 'Outros'])
    expect((w.find('#nf-cat').element as HTMLSelectElement).value).toBe('Qualidade')
  })
  it('sem a área Qualidade na lista, começa na primeira área do menu (nunca numa que foi excluída)', async () => {
    session.meta.categories = ['Compras', 'Operações', 'Outros']
    const w = await open()
    expect((w.find('#nf-cat').element as HTMLSelectElement).value).toBe('Compras')
    expect(w.findAll('#nf-cat option').map((o) => o.text())).not.toContain('Qualidade')
  })
  it('a área escolhida some com a janela aberta: volta ao padrão e avisa', async () => {
    const w = await open()
    await w.find('#nf-cat').setValue('Compras')
    session.meta.categories = ['Qualidade', 'Outros']
    await flushPromises()
    expect((w.find('#nf-cat').element as HTMLSelectElement).value).toBe('Qualidade')
    expect(w.find('[role="status"]').text()).toBe('Compras não aparece mais: foi excluída.')
  })
  it('Outros explica que reúne fluxos sem área', async () => {
    const w = await open()
    await w.find('#nf-cat').setValue('Outros')
    expect(w.text()).toContain('Outros reúne fluxos sem área.')
  })
})
