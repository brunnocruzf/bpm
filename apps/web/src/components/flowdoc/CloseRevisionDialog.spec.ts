import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import CloseRevisionDialog from './CloseRevisionDialog.vue'
import type { DocValidation, Finding } from './types'

const people = vi.hoisted(() => ({ load: vi.fn(async () => undefined) }))
vi.mock('./usePeople', () => ({
  usePeople: () => ({ people: { value: [{ id: 'u2', name: 'Helena Rocha' }] }, load: people.load }),
  searchPeople: async () => [],
}))
vi.mock('@/stores/session', () => ({ useSession: () => ({ me: { id: 'u1', name: 'Carlos Lima' }, meta: { groups: [] } }) }))

const DialogStub = {
  props: ['visible', 'header'],
  template: '<div v-if="visible" class="dlg-stub"><slot /><slot name="footer" /></div>',
}
const f = (code: string): Finding => ({ code, message: 'Pendência', elementId: null, elementName: null, elementType: null, field: null })
const props = (validation: DocValidation | null, visible = true) => ({ visible, validation, access: null })
const mountDialog = (validation: DocValidation | null = { blockers: [], warnings: [] }, visible = true) =>
  mount(CloseRevisionDialog, { props: props(validation, visible), global: { stubs: { Dialog: DialogStub, PersonPicker: true } } })

beforeEach(() => vi.clearAllMocks())

describe('CloseRevisionDialog: lista de pessoas só ao abrir', () => {
  it('montado fechado (leitor comum: a tela o monta para todo mundo) não chama /directory/people, que dá 403 para quem não edita', async () => {
    const w = mountDialog({ blockers: [], warnings: [] }, false)
    await flushPromises()
    expect(people.load).not.toHaveBeenCalled()

    await w.setProps({ visible: true })
    await flushPromises()
    expect(people.load).toHaveBeenCalledTimes(1)
    expect(w.find('option[value="user:u2"]').text()).toBe('Helena Rocha')
  })

  it('montado já aberto também carrega (quem pode fechar revisão precisa da lista)', async () => {
    mountDialog({ blockers: [], warnings: [] }, true)
    await flushPromises()
    expect(people.load).toHaveBeenCalledTimes(1)
  })
})

describe('CloseRevisionDialog: singular e plural certos', () => {
  it('um bloqueio impede o pedido; vários impedem', () => {
    const um = mountDialog({ blockers: [f('a')], warnings: [] })
    expect(um.find('.rv-val-h').text()).toBe('1 bloqueio impede o pedido')
    expect(um.text()).toContain('Corrija o bloqueio antes de pedir aprovação.')

    const tres = mountDialog({ blockers: [f('a'), f('b'), f('c')], warnings: [] })
    expect(tres.find('.rv-val-h').text()).toBe('3 bloqueios impedem o pedido')
    expect(tres.text()).toContain('Corrija os 3 bloqueios antes de pedir aprovação.')
  })

  it('um aviso não bloqueia; vários não bloqueiam', () => {
    expect(mountDialog({ blockers: [], warnings: [f('a')] }).find('.rv-val-w').text()).toContain('1 aviso que não bloqueia:')
    expect(mountDialog({ blockers: [], warnings: [f('a'), f('b')] }).find('.rv-val-w').text()).toContain('2 avisos que não bloqueiam:')
    expect(mountDialog({ blockers: [], warnings: [f('a')] }).text()).not.toContain('aviso(s)')
  })
})
