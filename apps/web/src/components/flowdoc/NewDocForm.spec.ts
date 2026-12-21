import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import NewDocForm from './NewDocForm.vue'
import { ApiError } from '@/api/http'
import { flowDocApi } from '@/api/flowDoc'
import type { Problem } from '@/api/types'

const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn(), warn: vi.fn() }))
const router = vi.hoisted(() => ({ push: vi.fn() }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
vi.mock('vue-router', () => ({ useRouter: () => router }))
vi.mock('@/stores/session', () => ({ useSession: () => ({ meta: { categories: ['Compras', 'Outros'] } }) }))
vi.mock('@/api/flowDoc', () => ({ flowDocApi: { create: vi.fn() } }))

const problem = (over: Partial<Problem>): ApiError => new ApiError({ type: 'about:blank', title: 'Erro', status: 500, ...over })

const mountForm = () => mount(NewDocForm, { attachTo: document.body, global: { stubs: { IconPicker: true, PersonPicker: true } } })

const fill = async (w: ReturnType<typeof mountForm>) => {
  await w.find('#nd-name').setValue('Solicitação de compra')
  await w.find('form').trigger('submit')
  await flushPromises()
}

beforeEach(() => vi.clearAllMocks())
afterEach(() => { document.body.innerHTML = '' })

describe('NewDocForm: respostas do servidor ao criar', () => {
  it('chave repetida: o servidor responde 409 duplicate_key SEM o mapa errors, e a mensagem aparece no campo da chave, com foco', async () => {
    // formato real (ApiProblem::conflict): a mensagem vem em `detail`; não existe `errors`
    const msg = 'Já existe um fluxo ou documento com a chave solicitacao_de_compra. Escolha outra chave.'
    vi.mocked(flowDocApi.create).mockRejectedValue(problem({ status: 409, title: 'Conflito', detail: msg, code: 'duplicate_key' }))
    const w = mountForm()
    await fill(w)

    const err = w.find('#nd-key-err')
    expect(err.exists()).toBe(true)
    expect(err.text()).toBe(msg)
    expect(err.attributes('role')).toBe('alert')
    const input = w.find('#nd-key')
    expect(input.attributes('aria-invalid')).toBe('true')
    expect(input.attributes('aria-describedby')).toBe('nd-key-err')
    expect(document.activeElement).toBe(input.element)
    expect(notify.error).not.toHaveBeenCalled() // a mensagem já está na tela, no lugar certo
    expect(router.push).not.toHaveBeenCalled()
  })

  it('editar a chave tira o aviso de chave repetida (ele falava da chave anterior)', async () => {
    vi.mocked(flowDocApi.create).mockRejectedValue(problem({ status: 409, detail: 'Já existe um fluxo ou documento com a chave x. Escolha outra chave.', code: 'duplicate_key' }))
    const w = mountForm()
    await fill(w)
    expect(w.find('#nd-key-err').exists()).toBe(true)

    await w.find('#nd-key').setValue('solicitacao_de_compra_2')
    expect(w.find('#nd-key-err').exists()).toBe(false)
    expect(w.find('#nd-key').attributes('aria-invalid')).toBeUndefined()
  })

  it('422 com o mapa errors mostra cada mensagem no seu campo', async () => {
    vi.mocked(flowDocApi.create).mockRejectedValue(problem({ status: 422, errors: { name: ['Use de 3 a 90 caracteres.'] } }))
    const w = mountForm()
    await fill(w)
    expect(w.text()).toContain('Use de 3 a 90 caracteres.')
    expect(notify.error).not.toHaveBeenCalled()
  })

  it('erro inesperado vai para o aviso da tela, e a criação certa abre o documento', async () => {
    vi.mocked(flowDocApi.create).mockRejectedValueOnce(problem({ status: 500, detail: 'Falha no servidor.' }))
    const w = mountForm()
    await fill(w)
    expect(notify.error).toHaveBeenCalledTimes(1)
    expect(w.find('#nd-key-err').exists()).toBe(false)

    vi.mocked(flowDocApi.create).mockResolvedValueOnce({ key: 'solicitacao_de_compra' } as never)
    await w.find('form').trigger('submit')
    await flushPromises()
    expect(router.push).toHaveBeenCalledWith({ name: 'doc-flow', params: { flowKey: 'solicitacao_de_compra' } })
    expect(w.emitted('created')?.[0]).toEqual(['solicitacao_de_compra'])
  })

  it('o aviso do diálogo não promete mais "implantado no engine": diz que o sistema não executa o item', () => {
    const w = mountForm()
    expect(w.text()).toContain('não é executado pelo sistema')
    expect(w.text()).not.toContain('engine')
  })
})
