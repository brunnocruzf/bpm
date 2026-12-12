import { flushPromises, mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import PrimeVue from 'primevue/config'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { docsKnowledgeRoute } from '@/docsKnowledge/catalog'
import { resetKnowledgeNav } from '@/docsKnowledge/useKnowledgeNav'
import { useSession } from '@/stores/session'
import type { Me } from '@/api/types'

const HOME = {
  collections: [
    { slug: 'regras', name: 'Regras de decisão', description: 'Tabelas de decisão.', icon: 'pi-table', position: 1, pageCount: 2, featured: [{ slug: 'visao-geral', title: 'Visão geral' }] },
  ],
  shortcuts: [],
}
const TREE = {
  collection: { slug: 'regras', name: 'Regras de decisão', description: 'Tabelas de decisão.', icon: 'pi-table', position: 1 },
  groups: [{ name: 'Guias', pages: [{ slug: 'visao-geral', title: 'Visão geral', position: 1, updatedAt: '2026-11-16T10:00:00+00:00' }, { slug: 'criar', title: 'Criar', position: 2 }] }],
}
const PAGE = {
  collection: { slug: 'regras', name: 'Regras de decisão' },
  slug: 'visao-geral',
  title: 'Visão geral',
  group: 'Guias',
  markdown: '# Visão geral\n\nTexto inicial com [próxima](/docs/regras/criar).\n\n## Primeiro passo\n\nConteúdo.\n',
  version: 1,
  updatedAt: '2026-11-16T10:00:00+00:00',
  updatedBy: null,
  previous: null,
  next: { slug: 'criar', title: 'Criar' },
}

const api = vi.hoisted(() => ({ getHome: vi.fn(), getCollection: vi.fn(), getPage: vi.fn(), search: vi.fn() }))
vi.mock('@/docsKnowledge/api', () => api)

const Empty = defineComponent({ render: () => h('div') })

async function open(path: string, me: Partial<Me> | null = null) {
  const router = createRouter({ history: createMemoryHistory(), routes: [docsKnowledgeRoute, { path: '/', component: Empty }, { path: '/login', name: 'login', component: Empty }] })
  const pinia = createPinia()
  if (me) useSession(pinia).me = me as Me
  await router.push(path)
  await router.isReady()
  const wrapper = mount(defineComponent({ render: () => h(RouterView) }), {
    global: { plugins: [router, PrimeVue, pinia] },
  })
  await flushPromises()
  return { wrapper, router }
}

beforeEach(() => {
  resetKnowledgeNav()
  window.IntersectionObserver = class {
    observe() {}
    disconnect() {}
    unobserve() {}
    takeRecords() { return [] }
  } as unknown as typeof IntersectionObserver
  window.scrollTo = vi.fn()
  api.getHome.mockReset().mockResolvedValue(HOME)
  api.getCollection.mockReset().mockResolvedValue(TREE)
  api.getPage.mockReset().mockResolvedValue(PAGE)
  api.search.mockReset().mockResolvedValue({ data: [{ collection: 'regras', collectionName: 'Regras de decisão', slug: 'criar', title: 'Criar', group: 'Guias', snippet: 'Como criar uma regra' }] })
})

describe('Base de conhecimento (/docs, pública)', () => {
  it('home: sem barra lateral; cartão com ícone, total, três links e o botão "Abrir {nome}"', async () => {
    const { wrapper } = await open('/docs')

    expect(api.getHome).toHaveBeenCalled()
    expect(wrapper.find('.docs-kb-sidebar').exists()).toBe(false)
    expect(wrapper.find('h1').text()).toBe('Base de conhecimento')
    const card = wrapper.find('.docs-kb-card')
    expect(card.text()).toContain('Regras de decisão')
    expect(card.text()).toContain('2 páginas')
    expect(card.find('i.pi.pi-table').exists()).toBe(true)
    expect(card.find('.docs-kb-card__featured a').text()).toContain('Visão geral')
    expect(card.find('.docs-kb-cta').text()).toContain('Abrir regras de decisão')
  })

  it('home: a seção "Comece pelo que você faz" só aparece quando há atalhos', async () => {
    const { wrapper: semAtalhos } = await open('/docs')
    expect(semAtalhos.text()).not.toContain('Comece pelo que você faz')

    resetKnowledgeNav()
    api.getHome.mockResolvedValue({ ...HOME, shortcuts: [{ id: '1', label: 'Mantenho as regras', collection: 'regras', slug: 'criar', title: 'Criar uma regra' }] })
    const { wrapper } = await open('/docs')
    expect(wrapper.find('.docs-kb-shortcuts').text()).toContain('Mantenho as regras')
    expect(wrapper.find('.docs-kb-shortcuts').text()).toContain('Criar uma regra')
  })

  it('home: mostra o erro com "Tentar de novo" quando a API falha', async () => {
    api.getHome.mockRejectedValue(new Error('boom'))
    const { wrapper } = await open('/docs')

    expect(wrapper.find('[role="alert"]').text()).toContain('Não foi possível carregar a Base de conhecimento')
    expect(wrapper.find('.docs-kb-link-button').exists()).toBe(true)
  })

  it('coleção: /docs/:coleção abre a primeira página da documentação', async () => {
    const { router } = await open('/docs/regras')
    await flushPromises()

    expect(api.getCollection).toHaveBeenCalledWith('regras')
    // a troca de rota espera o carregamento preguiçoso da página
    await vi.waitFor(() => expect(router.currentRoute.value.path).toBe('/docs/regras/visao-geral'))
  })

  it('coleção inexistente: mensagem com volta à Base', async () => {
    api.getCollection.mockRejectedValue(new Error('404'))
    const { wrapper } = await open('/docs/nada')

    expect(wrapper.find('[role="alert"]').text()).toContain('Documentação não encontrada')
  })

  it('página: renderiza o Markdown, a data, o sumário e a próxima página; link interno vira rota do SPA', async () => {
    const { wrapper, router } = await open('/docs/regras/visao-geral')

    expect(api.getPage).toHaveBeenCalledWith('regras', 'visao-geral')
    expect(wrapper.find('.docs-article').text()).toContain('Texto inicial')
    expect(wrapper.find('.docs-kb-meta').text()).toContain('16/11/2026')
    expect(wrapper.findAll('.docs-toc a').map((a) => a.text())).toEqual(['Primeiro passo'])
    expect(wrapper.find('.docs-kb-pager__item--next').text()).toContain('Criar')

    await wrapper.find('.docs-article a').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/docs/regras/criar')
  })

  it('página inexistente: mensagem com volta ao início, sem quebrar', async () => {
    api.getPage.mockRejectedValue(new Error('404'))
    const { wrapper } = await open('/docs/regras/nao-existe')

    expect(wrapper.find('[role="alert"]').text()).toContain('Página não encontrada')
  })

  it('busca: usa o termo do endereço, mostra o total e o caminho do resultado', async () => {
    const { wrapper } = await open('/docs/search?q=regra')

    expect(api.search).toHaveBeenCalledWith('regra', undefined)
    expect(wrapper.find('.docs-kb-results__count').text()).toContain('1 resultado para “regra”')
    expect(wrapper.find('.docs-kb-results a').text()).toContain('Regras de decisão · Guias')
  })

  it('busca: destaca o termo no trecho (sem acento e sem diferenciar maiúsculas) e tira o espaço antes da pontuação', async () => {
    api.search.mockResolvedValue({ data: [{ collection: 'regras', collectionName: 'Regras de decisão', slug: 'criar', title: 'Criar', group: 'Guias', snippet: 'Alçada de aprovação por valor . A Alcada vale.' }] })
    const { wrapper } = await open('/docs/search?q=alcada')

    const marks = wrapper.findAll('.docs-kb-results__snippet mark').map((m) => m.text())
    expect(marks).toEqual(['Alçada', 'Alcada'])
    expect(wrapper.find('.docs-kb-results__snippet').text()).toBe('Alçada de aprovação por valor. A Alcada vale.')
  })

  it('busca: com menos de 2 caracteres não chama a API', async () => {
    await open('/docs/search?q=r')

    expect(api.search).not.toHaveBeenCalled()
  })

  it('página: o menu lateral é o da coleção aberta (voltar, nome, busca, grupos) e marca a página atual', async () => {
    const { wrapper } = await open('/docs/regras/visao-geral')

    const side = wrapper.find('.docs-kb-sidebar')
    expect(side.find('.docs-kb-sidebar__back').text()).toContain('Base de conhecimento')
    expect(side.find('.docs-kb-sidebar__title').text()).toBe('Regras de decisão')
    expect(side.find('input[type="search"]').attributes('placeholder')).toBe('Buscar nesta documentação')
    expect(side.find('.docs-group__toggle').text()).toBe('Guias')
    const active = side.find('a.is-active')
    expect(active.text()).toBe('Visão geral')
    expect(active.attributes('aria-current')).toBe('page')
  })

  it('cabeçalho: sem sessão mostra "Entrar para editar" com retorno à página', async () => {
    const { wrapper } = await open('/docs/regras/visao-geral')

    const login = wrapper.find('.docs-kb-login')
    expect(login.text()).toContain('Entrar para editar')
    expect(decodeURIComponent(login.attributes('href') ?? '')).toContain('redirect=/docs/regras/visao-geral')
  })

  it('cabeçalho: com sessão mostra o nome e a etiqueta Admin só para Bpm.Admin', async () => {
    const admin = await open('/docs', { name: 'Ana Administradora', roles: ['Bpm.Admin'] })
    expect(admin.wrapper.find('.docs-kb-login').exists()).toBe(false)
    expect(admin.wrapper.find('.docs-kb-user').text()).toContain('Ana Administradora')
    expect(admin.wrapper.find('.docs-kb-badge').text()).toBe('Admin')

    const worker = await open('/docs', { name: 'Carla', roles: ['Bpm.TaskWorker'] })
    expect(worker.wrapper.find('.docs-kb-user').text()).toContain('Carla')
    expect(worker.wrapper.find('.docs-kb-badge').exists()).toBe(false)
  })
})
