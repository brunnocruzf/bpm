import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, reactive } from 'vue'
import { api } from '@/api/http'
import AreaDialogsHost from './AreaDialogsHost.vue'
import AreaMenu from './AreaMenu.vue'
import AreaMoreButton from './AreaMoreButton.vue'
import { useAreaAdmin } from './useAreaAdmin'

const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
const refreshMeta = vi.hoisted(() => vi.fn())
const session = reactive({ meta: { categories: ['Qualidade', 'Compras', 'Outros'] }, can: (p: string): boolean => p === 'settingsManage', refreshMeta })
vi.mock('@/stores/session', () => ({ useSession: () => session }))
const route = reactive({ name: 'catalog', query: {} as Record<string, string | undefined> })
const router = vi.hoisted(() => ({ replace: vi.fn() }))
vi.mock('vue-router', () => ({ useRoute: () => route, useRouter: () => router }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const Dialog = { props: ['visible'], emits: ['after-hide', 'update:visible'], template: '<div v-if="visible"><slot name="header" /><slot /><slot name="footer" /></div>' }

/** a barra lateral em miniatura: um link por área com o "⋯" ao lado (irmão, nunca dentro do link) */
const Side = defineComponent({
  setup: () => () => h('nav', [
    ...['Qualidade', 'Compras'].map((c) => h('div', { class: 'ar-row-wrap', key: c }, [h('a', { href: '#', 'data-area-link': c }, c), h(AreaMoreButton, { area: c })])),
    h(AreaMenu),
  ]),
})

beforeEach(() => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  session.meta.categories = ['Qualidade', 'Compras', 'Outros']
  session.can = (p: string) => p === 'settingsManage'
  route.name = 'catalog'; route.query = {}
  document.body.innerHTML = ''
})

describe('menu "⋯" por área', () => {
  const mountSide = () => mount(Side, { attachTo: document.body })
  const more = (w: ReturnType<typeof mountSide>, area: string) => w.find<HTMLButtonElement>(`button[aria-label="Opções da área ${area}"]`)

  it('o botão tem nome, aria-haspopup e aria-expanded; clicar abre o menu sem navegar', async () => {
    const w = mountSide()
    const b = more(w, 'Compras')
    expect(b.attributes('aria-haspopup')).toBe('menu')
    expect(b.attributes('aria-expanded')).toBe('false')
    const clicks: Event[] = []
    w.find('a[data-area-link="Compras"]').element.addEventListener('click', (e) => clicks.push(e))
    await b.trigger('click')
    await flushPromises()
    expect(b.attributes('aria-expanded')).toBe('true')
    expect(clicks).toHaveLength(0)
    const menu = document.querySelector('[role="menu"]')!
    expect(menu.getAttribute('aria-label')).toBe('Opções da área Compras')
    const items = Array.from(menu.querySelectorAll('[role="menuitem"]')).map((i) => i.textContent?.trim())
    expect(items).toEqual(['Renomear área…', 'Excluir área…'])
    expect(document.activeElement).toBe(menu.querySelector('[role="menuitem"]'))
    w.unmount()
  })

  it('setas escolhem, Esc fecha e devolve o foco ao botão', async () => {
    const w = mountSide()
    await more(w, 'Qualidade').trigger('click')
    await flushPromises()
    const menu = document.querySelector<HTMLElement>('[role="menu"]')!
    const [rename, del] = Array.from(menu.querySelectorAll<HTMLElement>('[role="menuitem"]'))
    expect(document.activeElement).toBe(rename)
    menu.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }))
    expect(document.activeElement).toBe(del)
    menu.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }))
    expect(document.activeElement).toBe(rename)
    menu.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await flushPromises()
    expect(document.querySelector('[role="menu"]')).toBeNull()
    expect(document.activeElement).toBe(more(w, 'Qualidade').element)
    expect(more(w, 'Qualidade').attributes('aria-expanded')).toBe('false')
    w.unmount()
  })

  it('Excluir e Renomear abrem as janelas pela store e fecham o menu', async () => {
    const w = mountSide()
    const admin = useAreaAdmin()
    await more(w, 'Compras').trigger('click')
    await flushPromises()
    document.querySelector<HTMLElement>('[role="menuitem"].danger')!.click()
    await flushPromises()
    expect(admin.dialog).toEqual({ kind: 'delete', area: 'Compras' })
    expect(document.querySelector('[role="menu"]')).toBeNull()
    await more(w, 'Qualidade').trigger('click')
    await flushPromises()
    document.querySelector<HTMLElement>('[role="menuitem"].second')!.click()
    expect(admin.dialog).toEqual({ kind: 'rename', area: 'Qualidade' })
    w.unmount()
  })

  it('última área: Excluir fica desabilitado, focável, com o motivo escrito no menu', async () => {
    session.meta.categories = ['Qualidade', 'Outros']
    const w = mountSide()
    const admin = useAreaAdmin()
    await more(w, 'Qualidade').trigger('click')
    await flushPromises()
    const del = document.querySelector<HTMLElement>('[role="menuitem"].danger')!
    expect(del.getAttribute('aria-disabled')).toBe('true')
    expect(del.getAttribute('tabindex')).not.toBe('-1')
    expect(document.getElementById('ar-why-last')?.textContent).toBe('Mantenha ao menos uma área. Crie outra para poder excluir esta.')
    del.click()
    expect(admin.dialog).toBeNull()
    w.unmount()
  })

  it('só settingsManage abre janelas: sem a permissão, a store ignora o pedido', () => {
    session.can = () => false
    const admin = useAreaAdmin()
    admin.openDelete('Compras')
    admin.openRename('Compras')
    admin.openManage()
    expect(admin.dialog).toBeNull()
    expect(admin.manageOpen).toBe(false)
  })
})

describe('depois da exclusão e do renomear (host)', () => {
  const FLOWS = { snapshot: 'initial', counts: { total: 1 }, data: [{ key: 'a', name: 'A', published: { version: 1 }, draft: null, building: false, archived: false }] }
  async function openDelete(area: string) {
    const w = mount(AreaDialogsHost, { attachTo: document.body, global: { stubs: { Dialog } } })
    vi.mocked(api).mockResolvedValueOnce(FLOWS as never)
    useAreaAdmin().openDelete(area)
    await flushPromises()
    return w
  }
  it('excluir: relê o menu, avisa quem mudou, bumpa a mudança e, se estava na área, vai para Todas com aviso', async () => {
    route.query = { category: 'Qualidade' }
    const admin = useAreaAdmin()
    const w = await openDelete('Qualidade')
    await w.find('#ar-dest').setValue('Compras')
    vi.mocked(api).mockResolvedValueOnce({ moved: 1, destination: 'Compras' } as never)
    await w.find('[data-testid="area-confirm"]').trigger('click')
    await flushPromises()
    expect(refreshMeta).toHaveBeenCalled()
    expect(admin.change).toMatchObject({ kind: 'deleted', from: 'Qualidade', to: 'Compras', moved: 1 })
    expect(admin.change.seq).toBe(1)
    expect(notify.success).toHaveBeenCalledWith('1 fluxo movido para Compras. O menu e os filtros já foram atualizados.', 'Área Qualidade excluída.')
    expect(router.replace).toHaveBeenCalledWith({ name: 'catalog', query: { category: undefined } })
    expect(notify.info).toHaveBeenCalledWith('A área Qualidade foi excluída, então você está vendo Todas. Os fluxos dela agora aparecem em Compras.')
    expect(admin.dialog).toBeNull()
    w.unmount()
  })
  it('excluir uma área que não é a que está na tela não troca de área', async () => {
    route.query = { category: 'Compras' }
    const w = await openDelete('Qualidade')
    await w.find('#ar-dest').setValue('Outros')
    vi.mocked(api).mockResolvedValueOnce({ moved: 1, destination: 'Outros' } as never)
    await w.find('[data-testid="area-confirm"]').trigger('click')
    await flushPromises()
    expect(router.replace).not.toHaveBeenCalled()
    expect(notify.info).not.toHaveBeenCalled()
    w.unmount()
  })
  it('área vazia: aviso curto de sucesso', async () => {
    const w = mount(AreaDialogsHost, { attachTo: document.body, global: { stubs: { Dialog } } })
    vi.mocked(api).mockResolvedValueOnce({ data: [], counts: { total: 0 }, snapshot: 'initial' } as never)
    useAreaAdmin().openDelete('Compras')
    await flushPromises()
    vi.mocked(api).mockResolvedValueOnce({ moved: 0, destination: null } as never)
    await w.find('[data-testid="area-confirm"]').trigger('click')
    await flushPromises()
    expect(notify.success).toHaveBeenCalledWith('O menu e os filtros já foram atualizados.', 'Área Compras excluída.')
    w.unmount()
  })
  it('renomear: quem estava na área continua nela, com o nome novo', async () => {
    route.query = { category: 'Qualidade' }
    const admin = useAreaAdmin()
    const w = mount(AreaDialogsHost, { attachTo: document.body, global: { stubs: { Dialog } } })
    vi.mocked(api).mockResolvedValueOnce(FLOWS as never)
    admin.openRename('Qualidade')
    await flushPromises()
    await w.find('#ar-rn').setValue('Qualidade e Metrologia')
    vi.mocked(api).mockResolvedValueOnce({ moved: 1, name: 'Qualidade e Metrologia' } as never)
    await w.find('form').trigger('submit')
    await flushPromises()
    expect(router.replace).toHaveBeenCalledWith({ name: 'catalog', query: { category: 'Qualidade e Metrologia' } })
    expect(admin.change).toMatchObject({ kind: 'renamed', from: 'Qualidade', to: 'Qualidade e Metrologia' })
    w.unmount()
  })
})
