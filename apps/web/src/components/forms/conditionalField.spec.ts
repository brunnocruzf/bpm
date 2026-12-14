import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'

/** O painel de condições dentro do formulário de edição do Form.io, como o construtor o monta. */
type FormioModule = typeof import('./formio')
let formio: FormioModule
let lib: typeof import('@formio/js')
const hosts: HTMLElement[] = []
const forms: any[] = []

const formSchema = [
  { type: 'textfield', key: 'destino', label: 'Destino', input: true },
  { type: 'select', key: 'motivo', label: 'Motivo da reprovação', input: true, data: { values: [{ label: 'Avaria', value: 'avaria' }, { label: 'Falta', value: 'falta' }] } },
  { type: 'number', key: 'quantidade', label: 'Quantidade reprovada', input: true },
  { type: 'textfield', key: 'justificativa', label: 'Justificativa da reprovação', input: true },
  { type: 'datetime', key: 'dataHora', label: 'Data', input: true },
  { type: 'time', key: 'hora', label: 'Hora', input: true },
]

beforeAll(async () => {
  vi.stubGlobal('matchMedia', (q: string) => ({ matches: false, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn(), addListener: vi.fn(), removeListener: vi.fn() }))
  lib = await import('@formio/js')
  formio = await import('./formio')
  formio.setupFormio(null)
}, 60_000)

afterEach(() => {
  forms.splice(0).forEach((f) => f.destroy?.(true))
  hosts.splice(0).forEach((h) => h.remove())
})

async function openEditForm(component: Record<string, any>) {
  const host = document.body.appendChild(document.createElement('div'))
  hosts.push(host)
  host.innerHTML = '<div class="component-edit-container"><div ref="editForm"></div><button ref="saveButton">Salvar</button></div>'
  const editForm = new (lib as any).Webform({ language: 'pt', i18n: formio.PT_BR, editForm: { components: formSchema }, editComponent: component })
  forms.push(editForm)
  editForm.form = (lib.Components as any).components.textfield.editForm(structuredClone(formio.editFormOverrides('textfield')))
  editForm.submission = { data: structuredClone(component) }
  const target = host.querySelector('[ref="editForm"]') as HTMLElement
  target.innerHTML = editForm.render()
  await editForm.attach(target)
  await flush()
  return { host, editForm, save: host.querySelector('[ref="saveButton"]') as HTMLButtonElement }
}

const flush = async () => {
  for (let i = 0; i < 4; i++) {
    await nextTick()
    await new Promise((r) => setTimeout(r, 0))
  }
}

const q = <T extends HTMLElement>(host: HTMLElement, sel: string) => host.querySelector(sel) as T
const qa = <T extends HTMLElement>(host: HTMLElement, sel: string) => [...host.querySelectorAll(sel)] as T[]

async function pick(el: HTMLSelectElement | HTMLInputElement, value: string) {
  el.value = value
  el.dispatchEvent(new Event(el instanceof HTMLSelectElement ? 'change' : 'input', { bubbles: true }))
  await flush()
}

describe('aba Condicional do construtor', () => {
  it('monta duas condições "todas" e grava só conditions no componente', async () => {
    const { host, editForm } = await openEditForm({ type: 'textfield', key: 'justificativa', label: 'Justificativa da reprovação', input: true, conditional: { show: null, when: null, eq: '' } })
    expect(q(host, '.tm-cond')).toBeTruthy()
    expect(q(host, '.tm-cond').textContent).toContain('Sem condições, o campo fica sempre visível')

    q<HTMLButtonElement>(host, '.cx-link').click()
    await flush()
    const first = qa<HTMLSelectElement>(host, '.cx-rule')[0]
    await pick(first.querySelector('[data-part="component"]') as HTMLSelectElement, 'motivo')
    await pick(first.querySelector('[data-part="value"]') as HTMLSelectElement, 'avaria')

    q<HTMLButtonElement>(host, '.cx-link').click()
    await flush()
    const second = qa(host, '.cx-rule')[1]
    await pick(second.querySelector('[data-part="component"]') as HTMLSelectElement, 'quantidade')
    await pick(second.querySelector('.op') as HTMLSelectElement, 'greaterThan')
    await pick(second.querySelector('[data-part="value"]') as HTMLInputElement, '10')

    expect(editForm.submission.data.conditional).toEqual({
      show: true,
      conjunction: 'all',
      conditions: [{ component: 'motivo', operator: 'isEqual', value: 'avaria' }, { component: 'quantidade', operator: 'greaterThan', value: 10 }],
    })
    expect(q(host, '.cx-sum').textContent).toBe('Mostrar Justificativa da reprovação quando Motivo da reprovação é igual a Avaria e Quantidade reprovada é maior que 10.')
    expect(q(host, '.cx-count').textContent).toBe('2 de 10 condições')
  })

  it('componente antigo (when/eq) abre com uma condição e sai só com conditions, sem salvar nada na tela', async () => {
    const { host, editForm } = await openEditForm({ type: 'textfield', key: 'justificativa', label: 'Justificativa', input: true, conditional: { show: true, when: 'motivo', eq: 'avaria' } })
    expect(qa(host, '.cx-rule')).toHaveLength(1)
    expect((q(host, '[data-part="component"]') as HTMLSelectElement).value).toBe('motivo')
    expect((q(host, '[data-part="value"]') as HTMLSelectElement).value).toBe('avaria')
    const saved = editForm.submission.data.conditional
    expect(saved).toEqual({ show: true, conjunction: 'all', conditions: [{ component: 'motivo', operator: 'isEqual', value: 'avaria' }] })
    expect(saved).not.toHaveProperty('when')
    expect(saved).not.toHaveProperty('eq')
  })

  it('Ocultar quando + qualquer uma grava show false e conjunction any', async () => {
    const { host, editForm } = await openEditForm({ type: 'textfield', key: 'justificativa', label: 'Justificativa', input: true, conditional: { show: true, conjunction: 'all', conditions: [{ component: 'quantidade', operator: 'lessThan', value: 3 }] } })
    ;(qa(host, '.cx-seg')[1] as HTMLButtonElement).click()
    await flush()
    await pick(q<HTMLSelectElement>(host, '.cx-pick'), 'any')
    expect(editForm.submission.data.conditional).toMatchObject({ show: false, conjunction: 'any' })
  })

  it('bloqueia o Salvar do diálogo enquanto houver erro e libera quando corrigido', async () => {
    const { host, save } = await openEditForm({ type: 'textfield', key: 'justificativa', label: 'Justificativa', input: true, conditional: { show: true, conjunction: 'all', conditions: [{ component: 'setor', operator: 'isEqual', value: 'x' }] } })
    expect(save.disabled).toBe(true)
    expect(q(host, '.cx-msg').textContent).toBe('Condição 1: o campo "setor" não existe mais neste formulário. Escolha outro campo.')
    q<HTMLButtonElement>(host, '.cx-rule-x').click()
    await flush()
    expect(save.disabled).toBe(false)
  })

  it('o painel não lista o próprio componente', async () => {
    const { host } = await openEditForm({ type: 'textfield', key: 'justificativa', label: 'Justificativa', input: true, conditional: { show: null, when: null, eq: '' } })
    q<HTMLButtonElement>(host, '.cx-link').click()
    await flush()
    const options = qa<HTMLOptionElement>(host, '[data-part="component"] option').map((o) => o.value)
    expect(options).toEqual(['destino', 'motivo', 'quantidade', 'dataHora', 'hora'])
  })
})

describe('linha nova', () => {
  it('só mostra o erro da linha depois de a pessoa mexer nela; o aviso de pontos a corrigir aparece na hora', async () => {
    const { host, save } = await openEditForm({ type: 'textfield', key: 'justificativa', label: 'Justificativa', input: true, conditional: { show: null, when: null, eq: '' } })
    q<HTMLButtonElement>(host, '.cx-link').click()
    await flush()
    expect(qa(host, '.cx-msg')).toHaveLength(0)
    expect(q(host, '.cx-sum').textContent).toContain('Há 1 ponto a corrigir.')
    expect(save.disabled).toBe(true)

    q<HTMLInputElement>(host, '[data-part="value"]').dispatchEvent(new Event('blur'))
    await flush()
    expect(q(host, '.cx-msg').textContent).toBe('Condição 1: digite um valor.')
  })

  it('data só oferece "está vazio" e "não está vazio"; hora oferece igualdade e usa campo de hora', async () => {
    const { host } = await openEditForm({ type: 'textfield', key: 'justificativa', label: 'Justificativa', input: true, conditional: { show: null, when: null, eq: '' } })
    q<HTMLButtonElement>(host, '.cx-link').click()
    await flush()
    await pick(q<HTMLSelectElement>(host, '[data-part="component"]'), 'dataHora')
    expect(qa<HTMLOptionElement>(host, '.op option').map((o) => o.textContent)).toEqual(['está vazio', 'não está vazio'])
    await pick(q<HTMLSelectElement>(host, '[data-part="component"]'), 'hora')
    expect(qa<HTMLOptionElement>(host, '.op option').map((o) => o.value)).toEqual(['isEqual', 'isNotEqual', 'isEmpty', 'isNotEmpty'])
    expect(q<HTMLInputElement>(host, '[data-part="value"]').type).toBe('time')
  })
})
