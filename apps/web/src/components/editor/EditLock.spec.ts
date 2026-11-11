import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import type { EditState } from '@/api/types'
import EditLockPill from './EditLockPill.vue'
import EditLockBanner from './EditLockBanner.vue'

const edit = (over: Partial<EditState> = {}): EditState => ({
  holder: { id: 'u2', name: 'Maria Souza' }, since: '2026-11-11T17:32:00Z', lastActivityAt: '2026-11-11T17:50:00Z', expiresAt: null, mine: false, sameUserOtherSession: false, canTakeOver: true, ...over,
})

describe('EditLockPill', () => {
  it.each([
    ['mine', 'brand', 'pi-lock', 'Em edição por você', {}],
    ['mine', 'amber', 'pi-clock', 'Sua edição libera em 2 min', { expiring: true, minutesLeft: 2 }],
    ['other', 'amber', 'pi-lock', 'Em edição por Maria Souza', { holder: 'Maria Souza' }],
    ['lost', 'red', 'pi-lock', 'Edição assumida por Maria Souza', { holder: 'Maria Souza' }],
    ['other-tab', 'amber', 'pi-lock', 'Em edição por você, em outra aba', {}],
  ] as const)('estado %s: ícone e texto, nunca só cor', (mode, tone, icon, text, extra) => {
    const w = mount(EditLockPill, { props: { mode, ...extra } })
    expect(w.classes()).toContain(tone)
    expect(w.find('i').classes()).toContain(icon)
    expect(w.text()).toBe(text)
  })

  it('sem estado, nada aparece', () => {
    expect(mount(EditLockPill, { props: { mode: 'none' } }).html()).toBe('<!--v-if-->')
  })
})

describe('EditLockBanner', () => {
  it('outra pessoa: texto de somente leitura com role=status e sem "assumir" quando não pode', () => {
    const w = mount(EditLockBanner, { props: { mode: 'other', edit: edit({ canTakeOver: false }) } })
    expect(w.attributes('role')).toBe('status')
    expect(w.text()).toContain('Maria Souza está editando este rascunho')
    expect(w.text()).not.toContain('assuma a edição')
  })

  it('com permissão, sugere assumir', () => {
    const w = mount(EditLockBanner, { props: { mode: 'other', edit: edit() } })
    expect(w.text()).toContain('assuma a edição se for urgente')
  })

  it('perdi a edição: alerta vermelho com Copiar JSON só se havia formulário sem salvar', async () => {
    const lost = { by: 'Maria Souza', at: new Date('2026-11-11T18:02:00Z') }
    const sem = mount(EditLockBanner, { props: { mode: 'lost', edit: edit(), lost } })
    expect(sem.attributes('role')).toBe('alert')
    expect(sem.classes()).toContain('err')
    expect(sem.text()).not.toContain('Copiar JSON')

    const com = mount(EditLockBanner, { props: { mode: 'lost', edit: edit(), lost, unsavedForm: 'Item reprovado' } })
    expect(com.text()).toContain('Copiar JSON do formulário')
    expect(com.text()).toContain('"Item reprovado"')
    await com.findAll('button')[0].trigger('click')
    expect(com.emitted('copyJson')).toHaveLength(1)
  })

  it('minha edição: nunca usa a palavra check-out', () => {
    const w = mount(EditLockBanner, { props: { mode: 'mine', edit: edit({ mine: true }) } })
    expect(w.text()).toContain('Você está com a edição deste rascunho')
    expect(w.text().toLowerCase()).not.toContain('check')
  })
})
