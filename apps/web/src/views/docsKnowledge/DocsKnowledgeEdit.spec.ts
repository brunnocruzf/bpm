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

const TREE = {
  collection: { slug: 'regras', name: 'Regras de decisão', description: '', icon: 'pi-table', position: 1 },
  groups: [
    { name: 'Primeiros passos', pages: [{ slug: 'visao-geral', title: 'Visão geral', position: 1 }] },
    { name: 'Guias', pages: [{ slug: 'criar', title: 'Criar', position: 2 }, { slug: 'usar', title: 'Usar', position: 3 }] },
  ],
}
const PAGE = {
  collection: { slug: 'regras', name: 'Regras de decisão' },
  slug: 'criar',
  title: 'Criar',
  group: 'Guias',
  markdown: '# Criar\n\nTexto original da página.\n',
  version: 3,
  updatedAt: '2026-11-16T10:00:00+00:00',
  updatedBy: { name: 'Ana' },
  previous: null,
  next: null,
}

const api = vi.hoisted(() => ({
  getHome: vi.fn(),
  getCollection: vi.fn(),
  getPage: vi.fn(),
  search: vi.fn(),
  getDraft: vi.fn(),
  saveDraft: vi.fn(),
  discardDraft: vi.fn(),
  publishPage: vi.fn(),
  createPage: vi.fn(),
  deletePage: vi.fn(),
  listVersions: vi.fn(),
  getVersion: vi.fn(),
  restoreVersion: vi.fn(),
  uploadAsset: vi.fn(),
}))
vi.mock('@/docsKnowledge/api', () => api)
vi.mock('@/auth', () => ({ auth: { isAuthenticated: () => true, loginRoute: () => 'login' } }))

const Empty = defineComponent({ render: () => h('div') })
const mounted: { unmount: () => void }[] = []

async function open(path: string, roles: string[] | null = ['Bpm.Admin']) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [docsKnowledgeRoute, { path: '/', component: Empty }, { path: '/login', name: 'login', component: Empty }],
  })
  const pinia = createPinia()
  if (roles) useSession(pinia).me = { id: '1', name: 'Ana Administradora', roles, permissions: {} } as unknown as Me
  await router.push(path)
  await router.isReady()
  const wrapper = mount(defineComponent({ render: () => h(RouterView) }), { attachTo: document.body, global: { plugins: [router, PrimeVue, pinia] } })
  mounted.push(wrapper)
  await flushPromises()
  await vi.waitFor(() => expect(['loading']).not.toContain(wrapper.find('.docs-kb-state').exists() ? 'loading' : 'ok'), { timeout: 3000 }).catch(() => undefined)
  await flushPromises()
  return { wrapper, router }
}

async function editMarkdown(wrapper: ReturnType<typeof mount>, text: string) {
  await wrapper.findAll('.docs-kb-segment button').find((b) => b.text() === 'Markdown')!.trigger('click')
  await flushPromises()
  const area = wrapper.find('textarea.docs-kb-markdown')
  await area.setValue(text)
  await flushPromises()
}

// desmonta as telas do teste anterior: o temporizador do rascunho de uma não pode disparar dentro da outra
afterEach(() => {
  mounted.splice(0).forEach((w) => w.unmount())
})

beforeEach(() => {
  resetKnowledgeNav()
  window.scrollTo = vi.fn()
  window.IntersectionObserver = class {
    observe() {}
    disconnect() {}
    unobserve() {}
    takeRecords() { return [] }
  } as unknown as typeof IntersectionObserver
  Object.values(api).forEach((fn) => fn.mockReset())
  api.getHome.mockResolvedValue({ collections: [], shortcuts: [] })
  api.getCollection.mockResolvedValue(TREE)
  api.getPage.mockResolvedValue(PAGE)
  api.getDraft.mockResolvedValue({ draft: null, currentVersion: 3 })
  api.saveDraft.mockResolvedValue({ updatedAt: '2026-11-16T12:30:00+00:00' })
  api.discardDraft.mockResolvedValue(undefined)
  api.publishPage.mockResolvedValue({ ...PAGE, version: 4, position: 2 })
  api.createPage.mockResolvedValue({ ...PAGE, slug: 'nova-pagina', title: 'Nova página', version: 1, position: 4 })
})

describe('editor da Base de conhecimento (/docs/:coleção/:página/editar)', () => {
  it('sem sessão: vai ao login e volta para o editor', async () => {
    const { router } = await open('/docs/regras/criar/editar', null)

    expect(router.currentRoute.value.name).toBe('login')
    expect(router.currentRoute.value.query.redirect).toBe('/docs/regras/criar/editar')
  })

  it('quem não é Bpm.Admin volta para a página com o aviso, sem chamar a API de escrita', async () => {
    const { router } = await open('/docs/regras/criar/editar', ['Bpm.ProcessAdmin', 'Bpm.TaskWorker'])

    expect(router.currentRoute.value.path).toBe('/docs/regras/criar')
    expect(router.currentRoute.value.query.aviso).toBe('sem-permissao')
    expect(api.getDraft).not.toHaveBeenCalled()
  })

  it('administrador: abre no modo visual com o texto, sem alterações e com Publicar desligado', async () => {
    const { wrapper } = await open('/docs/regras/criar/editar')

    expect(wrapper.find('.docs-kb-segment .is-on').text()).toBe('Visual')
    expect(wrapper.find('.ProseMirror').text()).toContain('Texto original da página.')
    expect(wrapper.find('.docs-kb-pill').text()).toBe('Sem alterações')
    expect(wrapper.find('.docs-kb-edit__publish').attributes('disabled')).toBeDefined()
    expect((wrapper.find('#docs-kb-title').element as HTMLInputElement).value).toBe('Criar')
    expect((wrapper.find('#docs-kb-slug').element as HTMLInputElement).value).toBe('criar')
  })

  it('editar marca "Alterações não publicadas" e salva o rascunho sozinho com a versão de base', async () => {
    const { wrapper } = await open('/docs/regras/criar/editar')
    await editMarkdown(wrapper, 'Texto mudado.\n')

    expect(wrapper.find('.docs-kb-pill').text()).toBe('Alterações não publicadas')
    await vi.waitFor(() => expect(api.saveDraft).toHaveBeenCalledWith('regras', 'criar', 3, 'Criar', 'Texto mudado.\n'), { timeout: 4000 })
    await flushPromises()
    expect(wrapper.find('.docs-kb-edit__saved').text()).toContain('Rascunho salvo automaticamente')
  })

  it('publica com a diferença e a nota, manda a versão de base e volta para a página', async () => {
    const { wrapper, router } = await open('/docs/regras/criar/editar')
    await editMarkdown(wrapper, 'Texto mudado.\n')

    await wrapper.find('.docs-kb-edit__publish').trigger('click')
    await flushPromises()
    expect(wrapper.find('.docs-kb-diff__line.is-add').text()).toContain('Texto mudado.')
    await wrapper.find('#docs-kb-note').setValue('Troquei o texto')
    await wrapper.findAll('.docs-kb-dialog__actions button').find((b) => b.text().includes('Publicar'))!.trigger('click')
    await flushPromises()
    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('docs-knowledge-page'))

    expect(api.publishPage).toHaveBeenCalledWith('regras', 'criar', {
      baseVersion: 3,
      title: 'Criar',
      markdown: 'Texto mudado.\n',
      note: 'Troquei o texto',
      group: 'Guias',
      slug: 'criar',
      position: 2,
    })
    expect(api.discardDraft).toHaveBeenCalledWith('regras', 'criar')
  })

  it('conflito (409): mostra quem publicou e "Publicar a minha mesmo assim" reenvia com a versão atual', async () => {
    const current = { version: 5, title: 'Criar', markdown: '# Criar\n\nTexto da outra pessoa.\n', updatedAt: '2026-11-16T11:00:00+00:00', updatedBy: { name: 'Bruno' } }
    api.publishPage.mockRejectedValueOnce(new ApiError({ title: 'Conflito', status: 409, detail: 'Outra pessoa publicou', code: 'docs_conflict', current } as never))
    const { wrapper } = await open('/docs/regras/criar/editar')
    await editMarkdown(wrapper, 'Meu texto.\n')

    await wrapper.find('.docs-kb-edit__publish').trigger('click')
    await flushPromises()
    await wrapper.findAll('.docs-kb-dialog__actions button').find((b) => b.text().includes('Publicar'))!.trigger('click')
    await flushPromises()

    expect(wrapper.find('.docs-kb-warning').text()).toContain('Bruno publicou a versão 5 enquanto você editava.')
    expect(wrapper.text()).toContain('Descartar a minha')
    expect(wrapper.text()).toContain('Copiar o meu texto')
    await wrapper.findAll('.docs-kb-dialog__actions button').find((b) => b.text().includes('mesmo assim'))!.trigger('click')
    await flushPromises()

    expect(api.publishPage).toHaveBeenCalledTimes(2)
    expect(api.publishPage.mock.calls[1][2]).toMatchObject({ baseVersion: 5, markdown: 'Meu texto.\n' })
  })

  it('descartar a minha (conflito) apaga o rascunho e volta para a página', async () => {
    const current = { version: 5, title: 'Criar', markdown: 'x', updatedAt: '2026-11-16T11:00:00+00:00', updatedBy: null }
    api.publishPage.mockRejectedValueOnce(new ApiError({ title: 'Conflito', status: 409, detail: 'x', code: 'docs_conflict', current } as never))
    const { wrapper, router } = await open('/docs/regras/criar/editar')
    await editMarkdown(wrapper, 'Meu texto.\n')
    await wrapper.find('.docs-kb-edit__publish').trigger('click')
    await flushPromises()
    await wrapper.findAll('.docs-kb-dialog__actions button').find((b) => b.text().includes('Publicar'))!.trigger('click')
    await flushPromises()

    await wrapper.findAll('.docs-kb-dialog__actions button').find((b) => b.text() === 'Descartar a minha')!.trigger('click')
    await flushPromises()
    await vi.waitFor(() => expect(router.currentRoute.value.path).toBe('/docs/regras/criar'))
    expect(api.discardDraft).toHaveBeenCalled()
  })

  it('erro de validação do servidor aparece no campo (endereço repetido) sem perder o texto', async () => {
    api.publishPage.mockRejectedValueOnce(new ApiError({ title: 'Erro', status: 422, detail: 'x', code: 'validation_error', errors: { slug: ['Já existe uma página com este endereço nesta documentação.'] } } as never))
    const { wrapper } = await open('/docs/regras/criar/editar')
    await editMarkdown(wrapper, 'Texto mudado.\n')
    await wrapper.find('#docs-kb-slug').setValue('usar')
    await wrapper.find('.docs-kb-edit__publish').trigger('click')
    await flushPromises()
    await wrapper.findAll('.docs-kb-dialog__actions button').find((b) => b.text().includes('Publicar'))!.trigger('click')
    await flushPromises()

    expect(wrapper.find('.docs-kb-edit__props').text()).toContain('Já existe uma página com este endereço')
    expect((wrapper.find('textarea.docs-kb-markdown').element as HTMLTextAreaElement).value).toBe('Texto mudado.\n')
  })

  it('texto que o editor visual não reproduz (HTML cru) abre só em Markdown, com aviso', async () => {
    api.getPage.mockResolvedValue({ ...PAGE, markdown: '# Criar\n\n<div class="x">bloco</div>\n' })
    const { wrapper } = await open('/docs/regras/criar/editar')

    expect(wrapper.find('.docs-kb-segment .is-on').text()).toBe('Markdown')
    expect(wrapper.find('.docs-kb-notice').text()).toContain('não reproduz fielmente')
    expect(wrapper.findAll('.docs-kb-segment button')[0].attributes('disabled')).toBeDefined()
    expect((wrapper.find('textarea.docs-kb-markdown').element as HTMLTextAreaElement).value).toContain('<div class="x">bloco</div>')
  })

  it('rascunho salvo é carregado no lugar do texto publicado, com a versão em que começou', async () => {
    api.getDraft.mockResolvedValue({ draft: { baseVersion: 2, title: 'Criar (rascunho)', markdown: '# Criar\n\nTexto do rascunho.\n', updatedAt: '2026-11-16T09:00:00+00:00' }, currentVersion: 3 })
    const { wrapper } = await open('/docs/regras/criar/editar')

    expect(wrapper.find('.ProseMirror').text()).toContain('Texto do rascunho.')
    expect((wrapper.find('#docs-kb-title').element as HTMLInputElement).value).toBe('Criar (rascunho)')
    expect(wrapper.text()).toContain('Você tem um rascunho salvo.')
    expect(wrapper.find('.docs-kb-pill').text()).toBe('Alterações não publicadas')
  })

  it('página nova: gera o endereço pelo título e cria na posição escolhida', async () => {
    const { wrapper } = await open('/docs/regras/pages/nova')

    await wrapper.find('#docs-kb-title').setValue('Minha página nova')
    expect((wrapper.find('#docs-kb-slug').element as HTMLInputElement).value).toBe('minha-pagina-nova')
    await editMarkdown(wrapper, 'Conteúdo novo.\n')
    await wrapper.find('.docs-kb-edit__publish').trigger('click')
    await flushPromises()
    await wrapper.findAll('.docs-kb-dialog__actions button').find((b) => b.text().includes('Publicar'))!.trigger('click')
    await flushPromises()

    expect(api.createPage).toHaveBeenCalledWith('regras', { slug: 'minha-pagina-nova', title: 'Minha página nova', group: 'Primeiros passos', markdown: 'Conteúdo novo.\n', position: 4 })
    expect(api.saveDraft).not.toHaveBeenCalled()
  })
})
