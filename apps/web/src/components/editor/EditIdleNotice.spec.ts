import { afterEach, describe, expect, it } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import EditIdleNotice from './EditIdleNotice.vue'

// O aviso de trava ociosa é `position: fixed` e fica no body, como os diálogos e os avisos do app. Com o cartão do
// diagrama de documentação ampliado, tudo dentro de #app fora do cartão fica `inert`: se o aviso morasse dentro de
// #app ele continuaria visível, mas "Continuar editando" não responderia ao clique.

let w: VueWrapper | null = null
afterEach(() => {
  w?.unmount()
  w = null
  document.body.innerHTML = ''
})

const mountIn = (visible: boolean) => {
  document.body.innerHTML = '<div id="app"></div>'
  w = mount(EditIdleNotice, { props: { visible }, attachTo: document.getElementById('app') as HTMLElement })
  return w
}

describe('EditIdleNotice', () => {
  it('não aparece enquanto não for hora do aviso', () => {
    mountIn(false)
    expect(document.body.querySelector('.idle-notice')).toBeNull()
  })

  it('aparece como filho direto do body, fora de #app (por isso não fica inert com o cartão ampliado)', () => {
    mountIn(true)
    const notice = document.body.querySelector('.idle-notice')
    expect(notice).not.toBeNull()
    expect(notice?.parentElement).toBe(document.body)
    expect(notice?.closest('#app')).toBeNull()
    expect(notice?.getAttribute('role')).toBe('alert')
  })

  it('continua usável com #app inteiro inert: Continuar editando emite keep e Liberar agora emite release', async () => {
    const wrapper = mountIn(true)
    document.getElementById('app')?.setAttribute('inert', '')
    const buttons = Array.from(document.body.querySelectorAll<HTMLButtonElement>('.idle-notice button'))
    expect(buttons.map((b) => b.textContent?.trim())).toEqual(['Continuar editando', 'Liberar agora'])
    expect(buttons.every((b) => !b.closest('[inert]'))).toBe(true)

    buttons[0].click()
    buttons[1].click()
    expect(wrapper.emitted('keep')).toHaveLength(1)
    expect(wrapper.emitted('release')).toHaveLength(1)
  })
})
