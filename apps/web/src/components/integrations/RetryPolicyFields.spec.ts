import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import RetryPolicyFields from './RetryPolicyFields.vue'
import { defaultRetryPolicy, retrySummary } from './retryPolicy'

const render = (props: Record<string, unknown> = {}) => mount(RetryPolicyFields, { props: { method: 'POST', header: '', policy: defaultRetryPolicy(), ...props } })

describe('Idempotência e repetição (M18)', () => {
  it('escrita sem cabeçalho avisa que não repete e trava a política', () => {
    const wrapper = render()
    expect(wrapper.text()).toContain('Esta é uma escrita (POST).')
    expect(wrapper.text()).toContain('Sem o cabeçalho, escritas nunca são repetidas automaticamente')
    expect(wrapper.find('fieldset').attributes('disabled')).toBeDefined()
  })

  it('com o cabeçalho preenchido a política liga', () => {
    const wrapper = render({ header: 'Idempotency-Key' })
    expect(wrapper.find('fieldset').attributes('disabled')).toBeUndefined()
  })

  it('leitura repete sempre: política ligada, sem o aviso de escrita', () => {
    const wrapper = render({ method: 'GET' })
    expect(wrapper.find('fieldset').attributes('disabled')).toBeUndefined()
    expect(wrapper.text()).not.toContain('Esta é uma escrita')
    expect(wrapper.text()).toContain('Leituras (GET) repetem nos códigos escolhidos acima, nas etapas automáticas.')
  })

  it('emite o cabeçalho digitado, as tentativas, a espera e os códigos marcados', async () => {
    const wrapper = render({ header: 'Idempotency-Key' })
    await wrapper.find('#m18-header').setValue('X-Idem')
    expect(wrapper.emitted('update:header')![0]).toEqual(['X-Idem'])

    await wrapper.find('#m18-attempts').setValue('3')
    expect(wrapper.emitted('update:policy')!.at(-1)![0]).toMatchObject({ attempts: 3 })
    await wrapper.find('#m18-wait').setValue('30')
    expect(wrapper.emitted('update:policy')!.at(-1)![0]).toMatchObject({ waitSeconds: 30 })

    const chip = wrapper.findAll('.chip').find((c) => c.text() === '429')!
    await chip.find('input').setValue(false)
    expect((wrapper.emitted('update:policy')!.at(-1)![0] as { statuses: number[] }).statuses).toEqual([408, 500, 502, 503, 504])
    const none = wrapper.findAll('.chip').find((c) => c.text() === 'sem resposta')!
    await none.find('input').setValue(false)
    expect(wrapper.emitted('update:policy')!.at(-1)![0]).toMatchObject({ onNoResponse: false })
  })

  it('oferece o 425 depois do 429, para uma política salva com ele poder ser desmarcada', () => {
    const wrapper = render({ header: 'Idempotency-Key', policy: { attempts: 2, waitSeconds: 2, statuses: [425], onNoResponse: false } })
    const chips = wrapper.findAll('.chip').map((c) => c.text())
    expect(chips.slice(0, 3)).toEqual(['408', '429', '425'])
    expect(wrapper.findAll('.chip').find((c) => c.text() === '425')!.classes()).toContain('on')
  })

  it('GET não mostra o cabeçalho de idempotência (só escrita usa chave)', () => {
    expect(render({ method: 'GET' }).find('#m18-header').exists()).toBe(false)
    expect(render({ method: 'PUT' }).find('#m18-header').exists()).toBe(true)
  })

  it('mostra o erro de cada campo de repetição', () => {
    const wrapper = render({ header: 'X', errors: { retryAttempts: ['Entre 0 e 5 tentativas extras.'], idempotencyHeader: ['Use só letras, números e hífen (ex.: Idempotency-Key).'] } })
    expect(wrapper.text()).toContain('Entre 0 e 5 tentativas extras.')
    expect(wrapper.text()).toContain('Use só letras, números e hífen')
  })

  it('resume a repetição para a coluna da lista, como o servidor calculou', () => {
    expect(retrySummary('read', 'always')).toBe('leitura: repete sempre')
    expect(retrySummary('write', 'with_key')).toBe('escrita: repete (com chave)')
    expect(retrySummary('write', 'never')).toBe('escrita: não repete')
    expect(retrySummary('read', 'never')).toBe('leitura: não repete')
  })
})
