import { flushPromises, mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import PrimeVue from 'primevue/config'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '@/api/http'
import type { Me } from '@/api/types'
import { docsKnowledgeRoute } from '@/docsKnowledge/catalog'
import { resetKnowledgeNav } from '@/docsKnowledge/useKnowledgeNav'
import { useSession } from '@/stores/session'

const HOME = {
  collections: [
    { slug: 'regras', name: 'Regras de decisão', description: 'Tabelas.', icon: 'pi-table', position: 1, pageCount: 2, featured: [{ slug: 'visao-geral', title: 'Visão geral' }] },
    { slug: 'vazia', name: 'Vazia', description: '', icon: 'pi-book', position: 2, pageCount: 0, featured: [] },
  ],
  shortcuts: [{ id: '1', label: 'Mantenho as regras', collection: 'regras', slug: 'criar', title: 'Criar uma regra' }],
}
const TREE = {
  collection: HOME.collections[0],
  groups: [{ name: 'Guias', pages: [{ slug: 'criar', title: 'Criar uma regra', position: 1 }, { slug: 'usar', title: 'Usar no fluxo', position: 2 }] }],
}

const api = vi.hoisted(() => ({
  getHome: vi.fn(),
  getCollection: vi.fn(),
  getPage: vi.fn(),
  search: vi.fn(),
  createCollection: vi.fn(),
  updateCollection: vi.fn(),
  deleteCollection: vi.fn(),
  createPage: vi.fn(),
  saveShortcuts: vi.fn(),
}))
vi.mock('@/docsKnowledge/api', () => api)
vi.mock('@/auth', () => ({ auth: { isAuthenticated: () => true, loginRoute: () => 'login' } }))

const Empty = defineComponent({ render: () => h('div') })
const mounted: { unmount: () => void }[] = []

async function open(roles: string[] | null) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [docsKnowledgeRoute, { path: '/', component: Empty }, { path: '/login', name: 'login', component: Empty }],
  })
  const pinia = createPinia()
  if (roles) useSession(pinia).me = { id: '1', name: 'Ana', roles, permissions: {} } as unknown as Me
  await router.push('/docs')
  await router.isReady()
  const wrapper = mount(defineComponent({ render: () => h(RouterView) }), { attachTo: document.body, global: { plugins: [router, PrimeVue, pinia] } })
  mounted.push(wrapper)
  await flushPromises()
  return { wrapper, router }
}

const button = (wrapper: ReturnType<typeof mount>, text: string) => wrapper.findAll('button').find((b) => b.text().includes(text))!

afterEach(() => {
  mounted.splice(0).forEach((w) => w.unmount())
})

beforeEach(() => {
  resetKnowledgeNav()
  Object.values(api).forEach((fn) => fn.mockReset())
  api.getHome.mockResolvedValue(HOME)
  api.getCollection.mockResolvedValue(TREE)
  api.createCollection.mockResolvedValue({})
  api.updateCollection.mockResolvedValue({})
  api.deleteCollection.mockResolvedValue(undefined)
  api.createPage.mockResolvedValue({})
  api.saveShortcuts.mockResolvedValue({ items: [] })
})

describe('home da Base de conhecimento: modo administrador', () => {
  it('quem só lê não vê nenhum controle de edição', async () => {
    const { wrapper } = await open(null)

    expect(wrapper.find('.docs-kb-adminbar').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Novo documento')
    expect(wrapper.text()).not.toContain('Editar atalhos')
    expect(wrapper.text()).not.toContain('Apagar')
    expect(wrapper.find('.docs-kb-shortcuts').exists()).toBe(true)
  })

  it('Bpm.ProcessAdmin também só lê', async () => {
    const { wrapper } = await open(['Bpm.ProcessAdmin'])

    expect(wrapper.find('.docs-kb-adminbar').exists()).toBe(false)
  })

  it('administrador vê a barra, as ações do cartão (Abrir, Nova página, Editar) e "Editar atalhos"; Apagar não fica no cartão', async () => {
    const { wrapper } = await open(['Bpm.Admin'])

    expect(wrapper.find('.docs-kb-adminbar').text()).toContain('Você é administrador')
    const cards = wrapper.findAll('.docs-kb-card')
    expect(cards[0].text()).toContain('Nova página')
    expect(cards[0].text()).toContain('Editar')
    expect(cards[0].text()).not.toContain('Apagar')
    expect(cards[1].text()).not.toContain('Apagar')
    expect(cards[1].text()).not.toContain('Abrir vazia')
    expect(wrapper.text()).toContain('Editar atalhos')
  })

  it('Novo documento: gera o endereço pelo nome, cria a documentação e abre a 1ª página vazia no editor', async () => {
    const { wrapper, router } = await open(['Bpm.Admin'])

    await button(wrapper, 'Novo documento').trigger('click')
    await flushPromises()
    await wrapper.find('#docs-kb-col-name').setValue('Formulários e campos')
    expect((wrapper.find('#docs-kb-col-slug').element as HTMLInputElement).value).toBe('formularios-e-campos')
    expect(wrapper.findAll('.docs-kb-icons__item')).toHaveLength(8)
    await wrapper.findAll('.docs-kb-icons__item input')[2].setValue(true)
    await wrapper.find('#docs-kb-col-desc').setValue('Como montar formulários.')
    await wrapper.find('.docs-kb-dialog__actions button[type="submit"]').trigger('click')
    await flushPromises()

    expect(api.createCollection).toHaveBeenCalledWith({ slug: 'formularios-e-campos', name: 'Formulários e campos', description: 'Como montar formulários.', icon: 'pi-table' })
    expect(api.createPage).toHaveBeenCalledWith('formularios-e-campos', { slug: 'visao-geral', title: 'Visão geral', group: 'Primeiros passos', markdown: '' })
    // a troca de rota espera o carregamento preguiçoso do editor (mais lento com a suíte inteira rodando)
    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('docs-knowledge-edit'), { timeout: 8000 })
    expect(router.currentRoute.value.params).toMatchObject({ collectionSlug: 'formularios-e-campos', slug: 'visao-geral' })
  })

  it('endereço reservado ou repetido aparece no campo e nada é criado', async () => {
    const { wrapper } = await open(['Bpm.Admin'])
    await button(wrapper, 'Novo documento').trigger('click')
    await flushPromises()

    await wrapper.find('#docs-kb-col-name').setValue('Busca')
    await wrapper.find('#docs-kb-col-slug').setValue('search')
    await wrapper.find('.docs-kb-dialog__actions button[type="submit"]').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Este endereço é reservado')
    expect(api.createCollection).not.toHaveBeenCalled()

    api.createCollection.mockRejectedValueOnce(new ApiError({ title: 'Erro', status: 422, detail: 'x', code: 'validation_error', errors: { slug: ['Já existe uma documentação com este endereço.'] } } as never))
    await wrapper.find('#docs-kb-col-slug').setValue('regras')
    await wrapper.find('.docs-kb-dialog__actions button[type="submit"]').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Já existe uma documentação com este endereço.')
  })

  it('Editar abre o mesmo diálogo com os dados e sem o campo de endereço, e salva por PATCH', async () => {
    const { wrapper } = await open(['Bpm.Admin'])

    await button(wrapper.findAll('.docs-kb-card')[0] as never, 'Editar').trigger('click')
    await flushPromises()
    expect((wrapper.find('#docs-kb-col-name').element as HTMLInputElement).value).toBe('Regras de decisão')
    expect(wrapper.find('#docs-kb-col-slug').exists()).toBe(false)
    await wrapper.find('#docs-kb-col-name').setValue('Regras')
    await wrapper.find('.docs-kb-dialog__actions button[type="submit"]').trigger('click')
    await flushPromises()

    expect(api.updateCollection).toHaveBeenCalledWith('regras', { slug: 'regras', name: 'Regras', description: 'Tabelas.', icon: 'pi-table' })
  })

  it('Apagar fica no rodapé do diálogo Editar: pede confirmação e mostra a mensagem do servidor se recusar', async () => {
    const { wrapper } = await open(['Bpm.Admin'])

    await button(wrapper.findAll('.docs-kb-card')[1] as never, 'Editar').trigger('click')
    await flushPromises()
    expect(wrapper.find('.docs-kb-dialog__actions .docs-kb-btn--danger').text()).toContain('Apagar documentação')
    await button(wrapper, 'Apagar documentação').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('deixam de existir')
    expect(api.deleteCollection).not.toHaveBeenCalled()

    api.deleteCollection.mockRejectedValueOnce(new ApiError({ title: 'Conflito', status: 409, detail: 'Só dá para apagar uma documentação sem páginas.', code: 'docs_collection_not_empty' } as never))
    await button(wrapper, 'Apagar documentação').trigger('click')
    await flushPromises()
    expect(wrapper.find('.docs-kb-dialog__error').text()).toContain('Só dá para apagar uma documentação sem páginas.')

    await button(wrapper, 'Apagar documentação').trigger('click')
    await flushPromises()
    expect(api.deleteCollection).toHaveBeenLastCalledWith('vazia')
    expect(wrapper.text()).toContain('Documentação “Vazia” apagada.')
  })

  it('"Voltar" na confirmação não apaga nada e volta ao formulário', async () => {
    const { wrapper } = await open(['Bpm.Admin'])
    await button(wrapper.findAll('.docs-kb-card')[1] as never, 'Editar').trigger('click')
    await flushPromises()
    await button(wrapper, 'Apagar documentação').trigger('click')
    await flushPromises()

    await button(wrapper, 'Voltar').trigger('click')
    await flushPromises()
    expect(api.deleteCollection).not.toHaveBeenCalled()
    expect(wrapper.find('#docs-kb-col-name').exists()).toBe(true)
  })

  it('Editar atalhos: lista as linhas, adiciona, escolhe a página e grava a lista inteira', async () => {
    const { wrapper } = await open(['Bpm.Admin'])

    await button(wrapper, 'Editar atalhos').trigger('click')
    await flushPromises()
    expect(wrapper.findAll('.docs-kb-shortcut-row')).toHaveLength(1)
    expect((wrapper.find('.docs-kb-shortcut-row input').element as HTMLInputElement).value).toBe('Mantenho as regras')

    await button(wrapper, 'Adicionar atalho').trigger('click')
    const rows = wrapper.findAll('.docs-kb-shortcut-row')
    expect(rows).toHaveLength(2)
    await rows[1].find('input').setValue('Dou suporte')
    await rows[1].find('select').setValue('regras/usar')
    await wrapper.find('.docs-kb-dialog__actions button[type="submit"]').trigger('click')
    await flushPromises()

    expect(api.saveShortcuts).toHaveBeenCalledWith([
      { label: 'Mantenho as regras', collection: 'regras', slug: 'criar' },
      { label: 'Dou suporte', collection: 'regras', slug: 'usar' },
    ])
  })

  it('atalho sem texto ou sem página não vai à API; subir e remover reordenam a lista', async () => {
    const { wrapper } = await open(['Bpm.Admin'])
    await button(wrapper, 'Editar atalhos').trigger('click')
    await flushPromises()
    await button(wrapper, 'Adicionar atalho').trigger('click')

    await wrapper.find('.docs-kb-dialog__actions button[type="submit"]').trigger('click')
    await flushPromises()
    expect(api.saveShortcuts).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('Escreva o texto do atalho')

    const rows = wrapper.findAll('.docs-kb-shortcut-row')
    await rows[1].find('input').setValue('Segundo')
    await rows[1].find('select').setValue('regras/usar')
    await rows[1].find('button[aria-label="Subir o atalho 2"]').trigger('click')
    expect((wrapper.findAll('.docs-kb-shortcut-row')[0].find('input').element as HTMLInputElement).value).toBe('Segundo')
    await wrapper.findAll('.docs-kb-shortcut-row')[1].find('button[aria-label^="Remover"]').trigger('click')
    expect(wrapper.findAll('.docs-kb-shortcut-row')).toHaveLength(1)
  })

  it('o limite de 12 atalhos desliga "Adicionar atalho"', async () => {
    api.getHome.mockResolvedValue({ ...HOME, shortcuts: Array.from({ length: 12 }, (_, i) => ({ id: String(i), label: `Atalho ${i}`, collection: 'regras', slug: 'criar', title: 'Criar' })) })
    const { wrapper } = await open(['Bpm.Admin'])
    await button(wrapper, 'Editar atalhos').trigger('click')
    await flushPromises()

    expect(button(wrapper, 'Adicionar atalho').attributes('disabled')).toBeDefined()
    expect(wrapper.text()).toContain('12 de 12')
  })
})
