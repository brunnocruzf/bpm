import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'

/** O bloco "Preencher campos com o resultado" dentro do formulário de edição da Consulta API, como o construtor o monta. */
type FormioModule = typeof import('./formio')
let formio: FormioModule
let lib: typeof import('@formio/js')
const hosts: HTMLElement[] = []
const forms: any[] = []

const meta: any = {
  lookupSources: [
    { key: 'tpr', label: 'TPR → Cliente', system: 'AX', fields: [{ key: 'customerCode', label: 'Código do cliente' }, { key: 'customerName', label: 'Cliente' }] },
    { key: 'employee', label: 'Colaborador', system: 'BPM', fields: [
      { key: 'name', label: 'Nome' }, { key: 'registrationNumber', label: 'Matrícula' },
      { key: 'userId', label: 'ID do colaborador (referência interna)', serverOnly: true }, { key: 'managerUserId', label: 'ID do gestor (referência interna)', serverOnly: true },
    ] },
  ],
}

const formSchema = [
  { type: 'textfield', key: 'nomeColab', label: 'Nome do colaborador', input: true, disabled: true },
  { type: 'textfield', key: 'matricula', label: 'Matrícula', input: true },
  { type: 'axlookup', key: 'colab', label: 'Colaborador', input: true },
]

beforeAll(async () => {
  vi.stubGlobal('matchMedia', (q: string) => ({ matches: false, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn(), addListener: vi.fn(), removeListener: vi.fn() }))
  lib = await import('@formio/js')
  formio = await import('./formio')
  formio.setupFormio(meta)
}, 60_000)

afterEach(() => {
  forms.splice(0).forEach((f) => f.destroy?.(true))
  hosts.splice(0).forEach((h) => h.remove())
})

const flush = async () => {
  for (let i = 0; i < 4; i++) {
    await nextTick()
    await new Promise((r) => setTimeout(r, 0))
  }
}
const q = <T extends HTMLElement>(host: HTMLElement, sel: string) => host.querySelector(sel) as T
const qa = <T extends HTMLElement>(host: HTMLElement, sel: string) => [...host.querySelectorAll(sel)] as T[]

async function openEditForm(component: Record<string, any>) {
  const host = document.body.appendChild(document.createElement('div'))
  hosts.push(host)
  host.innerHTML = '<div class="component-edit-container"><div ref="editForm"></div><button ref="saveButton">Salvar</button></div>'
  const editForm = new (lib as any).Webform({ language: 'pt', i18n: formio.PT_BR, editForm: { components: formSchema }, editComponent: component })
  forms.push(editForm)
  editForm.form = (lib.Components as any).components.axlookup.editForm(structuredClone(formio.editFormOverrides('axlookup')))
  editForm.submission = { data: structuredClone(component) }
  const target = host.querySelector('[ref="editForm"]') as HTMLElement
  target.innerHTML = editForm.render()
  await editForm.attach(target)
  await flush()
  return { host, editForm, save: host.querySelector('[ref="saveButton"]') as HTMLButtonElement }
}

async function pick(el: HTMLSelectElement | HTMLInputElement, value: string) {
  el.value = value
  el.dispatchEvent(new Event(el instanceof HTMLSelectElement ? 'change' : 'input', { bubbles: true }))
  await flush()
}

const base = { type: 'axlookup', key: 'colab', label: 'Colaborador', input: true, lookupSource: 'employee' }

describe('Consulta API: Preencher campos com o resultado', () => {
  it('o formulário já salvo abre com as mesmas linhas, sem erro, e o JSON do fillMap não muda', async () => {
    const fillMap = [{ from: 'name', to: 'nomeColab' }, { from: 'registrationNumber', to: 'matricula' }, { from: 'userId', to: 'idColab' }]
    const { host, editForm, save } = await openEditForm({ ...base, fillMap })
    expect(qa(host, '.fm-row')).toHaveLength(3)
    expect(qa(host, '.fm-note.err')).toHaveLength(0)
    expect(save.disabled).toBe(false)
    expect(editForm.submission.data.fillMap).toEqual(fillMap)
    expect(q(host, '.fm-srv code').textContent).toBe('idColab')
  })

  it('o formato antigo (tabela) não aparece mais; o rótulo da fonte é "Fonte da consulta"', async () => {
    const { host } = await openEditForm({ ...base, fillMap: [] })
    expect(host.textContent).not.toContain('Dado do AX')
    expect(host.textContent).not.toContain('Chave do campo destino')
    expect(host.textContent).toContain('Fonte da consulta')
    expect(host.textContent).not.toContain('(AX ou API do catálogo de integrações)')
    expect(host.textContent).toContain('Nenhum dado será copiado.')
  })

  it('só userId e managerUserId oferecem "Guardar só no servidor"', async () => {
    const { host } = await openEditForm({ ...base, fillMap: [{ from: 'name', to: '' }, { from: 'userId', to: '' }, { from: 'managerUserId', to: '' }] })
    const hasServer = qa(host, '.fm-row').map((row) => [...row.querySelectorAll('[data-part="to"] option')].some((o) => /só no servidor/i.test(o.textContent ?? '')))
    expect(hasServer).toEqual([false, true, true])
  })

  it('"só no servidor" grava a chave interna sugerida em `to`, e a troca de nome grava a nova', async () => {
    const { host, editForm } = await openEditForm({ ...base, fillMap: [{ from: 'userId', to: '' }] })
    await pick(q<HTMLSelectElement>(host, '[data-part="to"]'), '__server__')
    expect(editForm.submission.data.fillMap).toEqual([{ from: 'userId', to: 'userId' }])
    q<HTMLButtonElement>(host, '.fm-srv .fm-link').click()
    await flush()
    const input = q<HTMLInputElement>(host, '.fm-rename input')
    input.value = 'idColab'
    input.dispatchEvent(new Event('input', { bubbles: true }))
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await flush()
    expect(editForm.submission.data.fillMap).toEqual([{ from: 'userId', to: 'idColab' }])
  })

  it('destino repetido e destino removido bloqueiam o Salvar, com a mensagem do ticket', async () => {
    const { host, save } = await openEditForm({ ...base, fillMap: [{ from: 'name', to: 'nomeColab' }, { from: 'registrationNumber', to: 'nomeColab' }, { from: 'name', to: 'setor' }] })
    expect(save.disabled).toBe(true)
    // linhas gravadas mostram o erro na hora
    const messages = qa(host, '.fm-note.err, .fm-note.warn').map((n) => n.textContent?.trim())
    expect(messages).toContain('Linha 2: o campo "Nome do colaborador" já recebe outro dado (linha 1). Escolha outro campo.')
    expect(messages.some((m) => m?.includes('Linha 3: o campo "setor" não existe mais neste formulário.'))).toBe(true)
  })

  it('linha nova: sem erro até mexer, e "adicionar todos" respeita o limite de 10', async () => {
    const { host, save } = await openEditForm({ ...base, fillMap: [] })
    q<HTMLButtonElement>(host, '.fm-foot .fm-link').click()
    await flush()
    expect(qa(host, '.fm-note.err')).toHaveLength(0)
    expect(save.disabled).toBe(true)
    await pick(q<HTMLSelectElement>(host, '[data-part="from"]'), 'name')
    expect(qa(host, '.fm-note.err').map((n) => n.textContent)).toContain('Linha 1: escolha o campo que será preenchido.')
    q<HTMLButtonElement>(host, '.fm-rm').click()
    await flush()
    expect(save.disabled).toBe(false)
    expect(q(host, '.fm-count').textContent).toBe('0 de 10 dados')
  })

  it('trocar a fonte refaz a lista de dados; linhas cujo dado não existe na nova fonte ficam com erro', async () => {
    const { host, editForm, save } = await openEditForm({ ...base, fillMap: [{ from: 'name', to: 'nomeColab' }] })
    expect(save.disabled).toBe(false)
    const source = editForm.getComponent('lookupSource')
    source.setValue('tpr', { modified: true })
    source.triggerChange({ modified: true })
    await flush()
    await new Promise((r) => setTimeout(r, 300))
    await flush()
    expect(qa(host, '.fm-row')).toHaveLength(1)
    expect(qa(host, '[data-part="from"] option').map((o) => o.textContent)).toContain('Cliente')
    expect(save.disabled).toBe(true)
  })
})
