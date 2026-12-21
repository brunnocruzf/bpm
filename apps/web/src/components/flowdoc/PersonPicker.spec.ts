import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import PersonPicker from './PersonPicker.vue'

const search = vi.hoisted(() => vi.fn())
vi.mock('./usePeople', () => ({ searchPeople: search }))

const ANA = { id: 'u-ana', name: 'Ana Administradora', area: 'TI', type: 'user', is_active: true }
const DIEGO = { id: 'u-diego', name: 'Diego Designer', area: 'Processos', type: 'user', is_active: true }

const mountPicker = (modelValue: { id: string; name: string } | null = null) =>
  mount(PersonPicker, { props: { modelValue, inputId: 'owner' }, attachTo: document.body })

beforeEach(() => {
  vi.useFakeTimers()
  search.mockReset()
  search.mockResolvedValue([ANA, DIEGO])
})
afterEach(() => { vi.useRealTimers(); document.body.innerHTML = '' })

describe('PersonPicker (dono do documento, busca em /directory/people)', () => {
  it('ao focar já lista as primeiras pessoas; digitar busca por nome depois de uma pausa', async () => {
    const w = mountPicker()
    await w.find('input').trigger('focus')
    await flushPromises()
    expect(search).toHaveBeenCalledWith('', { groups: false })
    expect(w.findAll('[role="option"]').map((o) => o.text())).toEqual(['Ana Administradora · TI', 'Diego Designer · Processos'])

    search.mockResolvedValue([DIEGO])
    await w.find('input').setValue('die')
    expect(search).toHaveBeenCalledTimes(1) // ainda dentro da pausa
    await vi.advanceTimersByTimeAsync(300)
    expect(search).toHaveBeenLastCalledWith('die', { groups: false })
    expect(w.findAll('[role="option"]').map((o) => o.text())).toEqual(['Diego Designer · Processos'])
    w.unmount()
  })

  it('teclado: setas e Enter escolhem; o valor volta como {id, name}', async () => {
    const w = mountPicker()
    const input = w.find('input')
    await input.trigger('focus')
    await flushPromises()
    expect(input.attributes('role')).toBe('combobox')
    expect(input.attributes('aria-expanded')).toBe('true')
    await input.trigger('keydown', { key: 'ArrowDown' })
    expect(w.findAll('[role="option"]')[1].attributes('aria-selected')).toBe('true')
    expect(input.attributes('aria-activedescendant')).toBe('owner-list-1')
    await input.trigger('keydown', { key: 'Enter' })
    expect(w.emitted('update:modelValue')?.[0]).toEqual([{ id: 'u-diego', name: 'Diego Designer', type: 'user' }])
    w.unmount()
  })

  it('com grupos: pede os grupos à busca, marca a linha como grupo e devolve o tipo escolhido', async () => {
    const GRUPO = { id: 'COMITE', name: 'Comitê de Qualidade', area: null, type: 'group', is_active: true }
    search.mockResolvedValue([ANA, GRUPO])
    const w = mount(PersonPicker, { props: { modelValue: null, inputId: 'rev', groups: true }, attachTo: document.body })
    await w.find('input').trigger('focus')
    await flushPromises()
    expect(search).toHaveBeenCalledWith('', { groups: true })
    expect(w.findAll('[role="option"]').map((o) => o.text())).toEqual(['Ana Administradora · TI', 'Comitê de Qualidade · grupo'])
    expect(w.find('[role="listbox"]').attributes('aria-label')).toBe('Pessoas e grupos')

    await w.findAll('[role="option"]')[1].trigger('mousedown')
    expect(w.emitted('update:modelValue')?.[0]).toEqual([{ id: 'COMITE', name: 'Comitê de Qualidade', type: 'group' }])
    w.unmount()
  })

  it('com grupos, o leitor de tela ouve "resultados" (a lista mistura pessoas e grupos) e o vazio diz pessoa ou grupo', async () => {
    const GRUPO = { id: 'COMITE', name: 'Comitê de Qualidade', area: null, type: 'group', is_active: true }
    search.mockResolvedValue([ANA, GRUPO])
    const w = mount(PersonPicker, { props: { modelValue: null, inputId: 'rev', groups: true }, attachTo: document.body })
    await w.find('input').trigger('focus')
    await flushPromises()
    expect(w.find('[role="status"]').text()).toBe('2 resultados encontrados')

    search.mockResolvedValue([GRUPO])
    await w.find('input').setValue('com')
    await vi.advanceTimersByTimeAsync(300)
    expect(w.find('[role="status"]').text()).toBe('1 resultado encontrado')

    search.mockResolvedValue([])
    await w.find('input').setValue('zzz')
    await vi.advanceTimersByTimeAsync(300)
    expect(w.find('[role="status"]').text()).toBe('0 resultados encontrados')
    expect(w.find('.pp-note').text()).toBe('Nenhuma pessoa ou grupo encontrado.')
    w.unmount()

    // só pessoas: o texto continua o de sempre
    search.mockResolvedValue([])
    const p = mount(PersonPicker, { props: { modelValue: null, inputId: 'own' }, attachTo: document.body })
    await p.find('input').trigger('focus')
    await flushPromises()
    expect(p.find('.pp-note').text()).toBe('Ninguém encontrado.')
    p.unmount()
  })

  it('campo obrigatório (clearable=false) não oferece Remover, mas continua oferecendo Trocar', () => {
    const chosen = { id: 'u-ana', name: 'Ana Administradora' }
    const free = mount(PersonPicker, { props: { modelValue: chosen, inputId: 'a' } })
    expect(free.findAll('button').map((b) => b.text())).toEqual(['Trocar', 'Remover'])
    const required = mount(PersonPicker, { props: { modelValue: chosen, inputId: 'b', clearable: false } })
    expect(required.findAll('button').map((b) => b.text())).toEqual(['Trocar'])
  })

  it('o botão Trocar tem id derivado do inputId: é o alvo do foco do painel quando já há pessoa escolhida', () => {
    const w = mount(PersonPicker, { props: { modelValue: { id: 'u-ana', name: 'Ana Administradora' }, inputId: 'doc-fld-owner' } })
    const trocar = w.findAll('button').find((b) => b.text() === 'Trocar')!
    expect(trocar.attributes('id')).toBe('doc-fld-owner-change')
    // sem pessoa escolhida existe o campo (`doc-fld-owner`) e o botão não
    const vazio = mount(PersonPicker, { props: { modelValue: null, inputId: 'doc-fld-owner' } })
    expect(vazio.find('#doc-fld-owner').exists()).toBe(true)
    expect(vazio.find('#doc-fld-owner-change').exists()).toBe(false)
  })

  it('quem já foi escolhido não volta na lista (exclude), e usuário e grupo com o mesmo id não se confundem', async () => {
    search.mockResolvedValue([ANA, { ...DIEGO, id: 'x1' }, { id: 'x1', name: 'Grupo X1', area: null, type: 'group', is_active: true }])
    const w = mount(PersonPicker, { props: { modelValue: null, inputId: 'add', groups: true, exclude: ['user:u-ana', 'user:x1'] }, attachTo: document.body })
    await w.find('input').trigger('focus')
    await flushPromises()
    expect(w.findAll('[role="option"]').map((o) => o.text())).toEqual(['Grupo X1 · grupo'])
    w.unmount()
  })

  it('Esc fecha a lista sem escolher', async () => {
    const w = mountPicker()
    const input = w.find('input')
    await input.trigger('focus')
    await flushPromises()
    await input.trigger('keydown', { key: 'Escape' })
    expect(input.attributes('aria-expanded')).toBe('false')
    expect(w.emitted('update:modelValue')).toBeUndefined()
    w.unmount()
  })

  it('Esc cancela a troca ("Trocar") e marca o evento como tratado, para o Esc não reduzir o cartão ampliado do diagrama', async () => {
    const w = mountPicker({ id: 'u-ana', name: 'Ana Administradora' })
    await w.findAll('button')[0].trigger('click') // Trocar
    expect(w.find('input').exists()).toBe(true)

    // com a lista aberta o primeiro Esc a fecha; sem lista, o Esc cancela a troca. Os dois são do seletor.
    const input = w.find('input')
    for (let i = 0; i < 2 && w.find('input').exists(); i++) {
      const ev = new KeyboardEvent('keydown', { key: 'Escape', cancelable: true, bubbles: true })
      input.element.dispatchEvent(ev)
      await flushPromises()
      expect(ev.defaultPrevented).toBe(true)
    }
    expect(w.find('input').exists()).toBe(false) // voltou ao nome da pessoa
    expect(w.text()).toContain('Ana Administradora')
    expect(w.emitted('update:modelValue')).toBeUndefined()
    w.unmount()
  })

  it('com pessoa escolhida mostra o nome com Trocar e Remover', async () => {
    const w = mountPicker({ id: 'u-ana', name: 'Ana Administradora' })
    expect(w.find('input').exists()).toBe(false)
    expect(w.text()).toContain('Ana Administradora')
    const [trocar, remover] = w.findAll('button')
    expect(trocar.text()).toBe('Trocar')
    await remover.trigger('click')
    expect(w.emitted('update:modelValue')?.[0]).toEqual([null])
    await trocar.trigger('click')
    expect(w.find('input').exists()).toBe(true)
    w.unmount()
  })

  it('falha na busca mostra aviso em vez de lista vazia enganosa', async () => {
    search.mockRejectedValue(new Error('403'))
    const w = mountPicker()
    await w.find('input').trigger('focus')
    await flushPromises()
    expect(w.text()).toContain('Não foi possível buscar agora')
    expect(w.findAll('[role="option"]')).toHaveLength(0)
    w.unmount()
  })
})
