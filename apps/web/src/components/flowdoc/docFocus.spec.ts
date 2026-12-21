import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { FOCUS_WAIT_MS, focusDocField, focusTargetIds } from './docFocus'

// O foco do painel "Documentação do fluxo" a pedido da faixa ("Editar", "Falta preencher", lápis) e do "Corrigir" da
// validação. jsdom não tem layout nem rolagem de verdade: aqui vale a lógica (esperar, abrir a seção, desistir, uma vez);
// o resto se confere ao vivo.

const add = (html: string) => document.body.insertAdjacentHTML('beforeend', html)
const activeId = () => (document.activeElement as HTMLElement | null)?.id ?? ''

const scrollIntoView = vi.fn()
const setReducedMotion = (reduce: boolean) =>
  Object.defineProperty(window, 'matchMedia', {
    configurable: true,
    writable: true,
    value: (query: string) => ({ matches: reduce && query.includes('prefers-reduced-motion'), media: query }),
  })

beforeEach(() => {
  vi.useFakeTimers()
  scrollIntoView.mockReset()
  Element.prototype.scrollIntoView = scrollIntoView
  setReducedMotion(false)
})
afterEach(() => {
  vi.useRealTimers()
  document.body.innerHTML = ''
  delete (Element.prototype as { scrollIntoView?: unknown }).scrollIntoView
  delete (window as { matchMedia?: unknown }).matchMedia
})

describe('focusTargetIds', () => {
  it('cada campo é o `doc-fld-<campo>` do painel; o dono cai no botão Trocar e, sem permissão, no bloco de leitura', () => {
    expect(focusTargetIds('objective')).toEqual(['doc-fld-objective'])
    expect(focusTargetIds('code')).toEqual(['doc-fld-code'])
    expect(focusTargetIds('owner')).toEqual(['doc-fld-owner', 'doc-fld-owner-change', 'doc-fld-owner-ro'])
  })
})

describe('focusDocField', () => {
  it('foca na hora o campo que já existe e avisa uma vez', () => {
    add('<textarea id="doc-fld-objective"></textarea>')
    const done = vi.fn()
    focusDocField('objective', { onDone: done })
    expect(activeId()).toBe('doc-fld-objective')
    expect(done).toHaveBeenCalledTimes(1)
    expect(done).toHaveBeenCalledWith(true)
  })

  it('espera o campo aparecer (troca de Visualizar para Editar) e foca assim que ele existe', async () => {
    const done = vi.fn()
    focusDocField('scope', { onDone: done })
    expect(done).not.toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(120)
    expect(done).not.toHaveBeenCalled()

    add('<textarea id="doc-fld-scope"></textarea>')
    await vi.advanceTimersByTimeAsync(60)
    expect(activeId()).toBe('doc-fld-scope')
    expect(done).toHaveBeenCalledTimes(1)
    expect(done).toHaveBeenCalledWith(true)
  })

  it('desiste sem erro quando o campo não existe, avisa uma vez e não mexe no foco', async () => {
    const done = vi.fn()
    expect(() => focusDocField('objective', { onDone: done })).not.toThrow()
    await vi.advanceTimersByTimeAsync(FOCUS_WAIT_MS + 300)
    expect(done).toHaveBeenCalledTimes(1)
    expect(done).toHaveBeenCalledWith(false)
    expect(document.activeElement).toBe(document.body)
    expect(scrollIntoView).not.toHaveBeenCalled()
  })

  it('o campo que surge depois do prazo não recebe foco: o pedido já foi dado por perdido', async () => {
    const done = vi.fn()
    focusDocField('objective', { onDone: done })
    await vi.advanceTimersByTimeAsync(FOCUS_WAIT_MS + 300)
    add('<textarea id="doc-fld-objective"></textarea>')
    await vi.advanceTimersByTimeAsync(300)
    expect(activeId()).toBe('')
    expect(done).toHaveBeenCalledTimes(1)
  })

  it('abre a seção recolhida que contém o campo, e as que a contêm, antes de focar', () => {
    add('<details id="fora"><summary>Fora</summary><details id="dentro"><summary>Dentro</summary><input id="doc-fld-code"></details></details>')
    const fora = document.getElementById('fora') as HTMLDetailsElement
    const dentro = document.getElementById('dentro') as HTMLDetailsElement
    expect([fora.open, dentro.open]).toEqual([false, false])
    focusDocField('code')
    expect([fora.open, dentro.open]).toEqual([true, true])
    expect(activeId()).toBe('doc-fld-code')
  })

  it('dono: sem pessoa escolhida foca a busca; com pessoa escolhida cai no botão Trocar', () => {
    add('<div id="com-dono"><button id="doc-fld-owner-change">Trocar</button></div>')
    focusDocField('owner')
    expect(activeId()).toBe('doc-fld-owner-change')

    document.body.innerHTML = ''
    add('<input id="doc-fld-owner">')
    focusDocField('owner')
    expect(activeId()).toBe('doc-fld-owner')
  })

  it('dono sem permissão de defini-lo: não há campo nem Trocar, e o foco cai no bloco de leitura, uma vez', () => {
    add('<div id="doc-fld-owner-ro" tabindex="-1" role="group">Não definido</div>')
    const done = vi.fn()
    focusDocField('owner', { onDone: done })
    expect(activeId()).toBe('doc-fld-owner-ro')
    expect(done).toHaveBeenCalledTimes(1)
    expect(done).toHaveBeenCalledWith(true)
  })

  it('dono: a busca e o botão Trocar têm preferência sobre o bloco de leitura', () => {
    add('<div id="doc-fld-owner-ro" tabindex="-1">Não definido</div><button id="doc-fld-owner-change">Trocar</button>')
    focusDocField('owner')
    expect(activeId()).toBe('doc-fld-owner-change')
  })

  it('rola até o campo, no meio da tela: suave por padrão e sem animação quando a pessoa pede menos movimento', () => {
    add('<textarea id="doc-fld-objective"></textarea>')
    focusDocField('objective')
    expect(scrollIntoView).toHaveBeenLastCalledWith({ block: 'center', behavior: 'smooth' })

    setReducedMotion(true)
    focusDocField('objective')
    expect(scrollIntoView).toHaveBeenLastCalledWith({ block: 'center', behavior: 'auto' })
  })

  it('o foco não rola sozinho: quem rola é o scrollIntoView, para respeitar a preferência de movimento', () => {
    add('<textarea id="doc-fld-objective"></textarea>')
    const focus = vi.spyOn(HTMLElement.prototype, 'focus')
    focusDocField('objective')
    expect(focus).toHaveBeenCalledWith({ preventScroll: true })
    focus.mockRestore()
  })

  it('cancelar impede o foco e o aviso (o painel saiu antes de atender)', async () => {
    const done = vi.fn()
    const attempt = focusDocField('objective', { onDone: done })
    attempt.cancel()
    add('<textarea id="doc-fld-objective"></textarea>')
    await vi.advanceTimersByTimeAsync(FOCUS_WAIT_MS + 300)
    expect(activeId()).toBe('')
    expect(done).not.toHaveBeenCalled()
  })

  it('um campo que existe mas não aceita foco (desabilitado) conta como "não deu": desiste no prazo', async () => {
    add('<textarea id="doc-fld-objective" disabled></textarea>')
    const done = vi.fn()
    focusDocField('objective', { onDone: done })
    await vi.advanceTimersByTimeAsync(FOCUS_WAIT_MS + 300)
    expect(done).toHaveBeenCalledTimes(1)
    expect(done).toHaveBeenCalledWith(false)
    expect(scrollIntoView).not.toHaveBeenCalled()
  })
})
