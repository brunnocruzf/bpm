import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import NewFlowDialog from './NewFlowDialog.vue'
import { api, ApiError } from '@/api/http'
import { heldEdits, resetTabIdForTests } from '@/composables/useEditLock'

vi.mock('@/composables/notify', () => ({ useNotify: () => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }) }))
const session = reactive({
  meta: { categories: ['Qualidade', 'Compras', 'Outros'] },
  design: true,
  admin: false,
  can(p: string) { return p === 'design' ? this.design : p === 'admin' ? this.admin : false },
})
vi.mock('@/stores/session', () => ({ useSession: () => session }))
const push = vi.fn()
vi.mock('vue-router', () => ({ useRouter: () => ({ push }) }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const Dialog = { props: ['visible'], template: '<div v-if="visible"><slot /></div>' }
const open = async () => {
  const w = mount(NewFlowDialog, { props: { visible: true }, global: { stubs: { Dialog } } })
  await flushPromises()
  return w
}
beforeEach(() => {
  vi.mocked(api).mockReset(); push.mockClear(); session.design = true; session.admin = false; session.meta.categories = ['Qualidade', 'Compras', 'Outros']
  resetTabIdForTests()
  // jsdom não implementa: o bloco de falha (board 14-5) rola até a vista ao aparecer
  Element.prototype.scrollIntoView = vi.fn()
})

const AVAILABLE = { available: true, reason: 'available', usedToday: 1, dailyLimit: 30, remainingToday: 29, consentRequired: false, provider: 'mock', maxPromptCharacters: 2000 }
/** API roteada por URL para os cenários do agente (F03); askFailures = quantas chamadas de conversa falham antes de dar certo */
function mockApi(availability: unknown = AVAILABLE, askFailures = 0) {
  let failuresLeft = askFailures
  vi.mocked(api).mockImplementation(((url: string) => {
    if (url === '/ai-agent/availability') return availability instanceof Error ? Promise.reject(availability) : Promise.resolve(availability)
    if (url === '/me/ai-agent/consent') return Promise.resolve({ accepted: true, acceptedAt: null })
    if (url.endsWith('/edit-lock')) return Promise.resolve({ edit: { mine: true } })
    if (url === '/flows') return Promise.resolve({ flow: { key: 'novo_fluxo' } })
    if (url.includes('/ai-agent/conversations')) {
      if (failuresLeft-- > 0) return Promise.reject(new ApiError({ title: 'Erro', status: 502, detail: 'O provedor não respondeu.' }))
      return Promise.resolve({ id: 'c1', status: 'preparing' })
    }
    return Promise.resolve({})
  }) as never)
}
const callsTo = (part: string) => vi.mocked(api).mock.calls.filter((c) => String(c[0]).includes(part))
afterEach(() => { document.body.innerHTML = '' })

describe('Novo fluxo e as áreas (N31)', () => {
  it('lista só as áreas atuais e começa numa que existe', async () => {
    const w = await open()
    expect(w.findAll('#nf-cat option').map((o) => o.text())).toEqual(['Qualidade', 'Compras', 'Outros'])
    expect((w.find('#nf-cat').element as HTMLSelectElement).value).toBe('Qualidade')
  })
  it('sem a área Qualidade na lista, começa na primeira área do menu (nunca numa que foi excluída)', async () => {
    session.meta.categories = ['Compras', 'Operações', 'Outros']
    const w = await open()
    expect((w.find('#nf-cat').element as HTMLSelectElement).value).toBe('Compras')
    expect(w.findAll('#nf-cat option').map((o) => o.text())).not.toContain('Qualidade')
  })
  it('a área escolhida some com a janela aberta: volta ao padrão e avisa', async () => {
    const w = await open()
    await w.find('#nf-cat').setValue('Compras')
    session.meta.categories = ['Qualidade', 'Outros']
    await flushPromises()
    expect((w.find('#nf-cat').element as HTMLSelectElement).value).toBe('Qualidade')
    expect(w.find('[role="status"]').text()).toBe('Compras não aparece mais: foi excluída.')
  })
  it('Outros explica que reúne fluxos sem área', async () => {
    const w = await open()
    await w.find('#nf-cat').setValue('Outros')
    expect(w.text()).toContain('Outros reúne fluxos sem área.')
  })
})

describe('Novo fluxo e o ícone', () => {
  const nameInput = (w: Awaited<ReturnType<typeof open>>) => w.find('#nf-name')
  const submit = async (w: Awaited<ReturnType<typeof open>>) => { await w.find('form').trigger('submit'); await flushPromises() }
  const body = () => (vi.mocked(api).mock.calls.find((c) => c[0] === '/flows')![1] as { body: Record<string, unknown> }).body

  it('o campo Ícone vem logo depois do nome e antes da área, sem ícone e com o painel fechado', async () => {
    const w = await open()
    const labels = w.findAll('.tm-field > label').map((l) => l.text())
    expect(labels.slice(0, 3)).toEqual(['Nome do fluxo *', 'Ícone', 'Área / categoria'])
    expect(w.find('.if-name b').text()).toBe('Padrão')
    expect(w.find('.ip').exists()).toBe(false)
  })
  it('sem escolha, o POST não leva a chave icon', async () => {
    vi.mocked(api).mockResolvedValue({ flow: { key: 'novo' } } as never)
    const w = await open()
    await nameInput(w).setValue('Compra de materiais')
    await submit(w)
    expect(callsTo('/flows').length).toBe(1)
    expect('icon' in body()).toBe(false)
  })
  it('com escolha, o POST leva icon', async () => {
    vi.mocked(api).mockResolvedValue({ flow: { key: 'novo' } } as never)
    const w = await open()
    await nameInput(w).setValue('Compra de materiais')
    await w.find('.if-row button').trigger('click')
    await w.find('[role="radio"][aria-label="Caminhão"]').trigger('click')
    expect(w.find('.if-name b').text()).toBe('Caminhão')
    expect(w.find('.ip').exists()).toBe(true)
    await submit(w)
    expect(body().icon).toBe('truck')
  })
  it('"Usar ícone padrão" antes de criar volta a omitir a chave', async () => {
    vi.mocked(api).mockResolvedValue({ flow: { key: 'novo' } } as never)
    const w = await open()
    await nameInput(w).setValue('Compra de materiais')
    await w.find('.if-row button').trigger('click')
    await w.find('[role="radio"][aria-label="Caminhão"]').trigger('click')
    await w.findAll('.ip-foot button')[0].trigger('click')
    await submit(w)
    expect('icon' in body()).toBe(false)
  })
  it('reabrir o diálogo limpa a escolha e fecha o painel', async () => {
    const w = await open()
    await w.find('.if-row button').trigger('click')
    await w.find('[role="radio"][aria-label="Caminhão"]').trigger('click')
    await w.setProps({ visible: false })
    await w.setProps({ visible: true })
    await flushPromises()
    expect(w.find('.if-name b').text()).toBe('Padrão')
    expect(w.find('.ip').exists()).toBe(false)
  })
  it('422 no icon mostra a mensagem abaixo do campo', async () => {
    vi.mocked(api).mockRejectedValue(new ApiError({ title: 'Erro', status: 422, errors: { icon: ['Escolha um ícone da lista.'] } }))
    const w = await open()
    await nameInput(w).setValue('Compra de materiais')
    await submit(w)
    expect(w.find('[data-testid="icon-error"]').text()).toBe('Escolha um ícone da lista.')
  })
})

describe('Novo fluxo com o agente (F03)', () => {
  const submit = async (w: Awaited<ReturnType<typeof open>>) => { await w.find('form').trigger('submit'); await flushPromises() }
  const agentBox = (w: Awaited<ReturnType<typeof open>>) => w.find('#nf-agent')
  const fillAgent = async (w: Awaited<ReturnType<typeof open>>) => {
    await w.find('#nf-name').setValue('Compra emergencial')
    await agentBox(w).setValue(true)
    await w.find('#nf-agent-prompt').setValue('#mock:new_flow Monte um fluxo de compra emergencial')
  }

  it('sem permissão para desenhar, a opção não existe e a disponibilidade nem é consultada', async () => {
    session.design = false
    mockApi()
    const w = await open()
    expect(agentBox(w).exists()).toBe(false)
    expect(callsTo('/ai-agent/availability').length).toBe(0)
    expect(w.text()).not.toContain('Montar o fluxo com o agente')
  })
  it('disponibilidade negada (403) ou com motivo forbidden: a opção some sem explicação', async () => {
    mockApi(new ApiError({ title: 'Proibido', status: 403, detail: 'Sem permissão.' }))
    const w = await open()
    expect(agentBox(w).exists()).toBe(false)
  })
  it('enquanto carrega, a opção aparece desabilitada e sem motivo', async () => {
    vi.mocked(api).mockImplementation(((url: string) => (url === '/ai-agent/availability' ? new Promise(() => {}) : Promise.resolve({ flow: { key: 'x' } }))) as never)
    const w = mount(NewFlowDialog, { props: { visible: true }, global: { stubs: { Dialog } } })
    await flushPromises()
    expect(agentBox(w).exists()).toBe(true)
    expect((agentBox(w).element as HTMLInputElement).disabled).toBe(true)
    expect(w.find('.nf-agent').text()).not.toContain('pedidos de hoje')
  })
  it('desligado pela organização: opção desabilitada com o motivo, e dá para criar sem o agente', async () => {
    mockApi({ ...AVAILABLE, available: false, reason: 'organization_disabled' })
    const w = await open()
    expect((agentBox(w).element as HTMLInputElement).disabled).toBe(true)
    expect(w.text()).toContain('O administrador ainda não ligou o agente.')
    await w.find('#nf-name').setValue('Compra de materiais')
    await submit(w)
    expect(callsTo('/flows').length).toBe(1)
    expect(callsTo('/ai-agent/conversations').length).toBe(0)
    expect(push).toHaveBeenCalledWith({ name: 'flow-editor', params: { flowKey: 'novo_fluxo' } })
  })
  it('limite do dia: opção desabilitada com o motivo completo do board', async () => {
    mockApi({ ...AVAILABLE, available: false, reason: 'daily_limit_reached', usedToday: 30, remainingToday: 0 })
    const w = await open()
    expect((agentBox(w).element as HTMLInputElement).disabled).toBe(true)
    expect(w.text()).toContain('Você usou os 30 pedidos de hoje. Volte amanhã, a partir da meia-noite. O fluxo ainda pode ser criado sem o agente.')
  })
  it('marcada, revela a descrição com contador, exemplos e o botão muda; vazia, o botão fica desabilitado', async () => {
    mockApi()
    const w = await open()
    await w.find('#nf-name').setValue('Compra emergencial')
    await agentBox(w).setValue(true)
    const button = () => w.findAll('button').find((b) => b.text().includes('Criar e montar com o agente'))!
    expect(button().attributes('disabled')).toBeDefined()
    expect(w.find('#nf-agent-count').text()).toBe('0 / 2.000')
    await w.findAll('.nf-ex')[0].trigger('click')
    expect((w.find('#nf-agent-prompt').element as HTMLTextAreaElement).value).toContain('Solicitação de acesso a sistema')
    expect(button().attributes('disabled')).toBeUndefined()
    expect(w.text()).toContain('Não escreva dados pessoais.')
    expect(w.text()).toContain('Depois de criar, o editor abre com a gaveta do agente.')
  })
  it('ciência pendente: opção travada até marcar “Li e entendi”, que grava a ciência', async () => {
    mockApi({ ...AVAILABLE, consentRequired: true })
    const w = await open()
    expect((agentBox(w).element as HTMLInputElement).disabled).toBe(true)
    expect(w.text()).toContain('Marque “Li e entendi” abaixo para usar.')
    const consent = w.find('[data-testid="agent-consent"]')
    expect(consent.exists()).toBe(true)
    expect(consent.text()).toContain('O que ele nunca recebe')
    await consent.find('input[type="checkbox"]').setValue(true)
    await flushPromises()
    expect(callsTo('/me/ai-agent/consent').length).toBe(1)
    expect((agentBox(w).element as HTMLInputElement).disabled).toBe(false)
  })
  it('sequência feliz: cria o fluxo, pergunta com origin new_flow e abre o editor com a gaveta', async () => {
    mockApi()
    const w = await open()
    await fillAgent(w)
    await submit(w)
    const flowCall = callsTo('/flows')[0]
    const askCall = callsTo('/ai-agent/conversations')[0]
    const urls = vi.mocked(api).mock.calls.map((c) => String(c[0]))
    expect(urls.indexOf('/definitions/novo_fluxo/versions/1/edit-lock')).toBeGreaterThan(urls.indexOf('/flows'))
    expect(urls.indexOf('/definitions/novo_fluxo/versions/1/edit-lock')).toBeLessThan(urls.indexOf('/definitions/novo_fluxo/versions/1/ai-agent/conversations'))
    expect(askCall[0]).toBe('/definitions/novo_fluxo/versions/1/ai-agent/conversations')
    expect((askCall[1] as { body: Record<string, unknown> }).body).toEqual({ prompt: '#mock:new_flow Monte um fluxo de compra emergencial', origin: 'new_flow' })
    expect((flowCall[1] as { body: Record<string, unknown> }).body.name).toBe('Compra emergencial')
    expect(push).toHaveBeenCalledWith({ name: 'flow-editor', params: { flowKey: 'novo_fluxo' }, query: { agente: 'novo' } })
  })
  it('falha do ask depois de criar: aviso no diálogo (rolado à vista), “Tentar de novo” reenvia só o pedido (sem criar outro fluxo)', async () => {
    mockApi(AVAILABLE, 1)
    const w = await open()
    await fillAgent(w)
    await submit(w)
    expect(w.find('[role="alert"]').text()).toContain('O fluxo “Compra emergencial” foi criado, mas o agente não conseguiu começar.')
    expect(w.text()).toContain('O fluxo existe em branco e aparece no catálogo, em “Em construção”. Nenhum pedido foi gasto.')
    expect(Element.prototype.scrollIntoView).toHaveBeenCalledWith({ block: 'nearest' }) // o bloco entra na área visível ao aparecer
    const retry = w.findAll('button').find((b) => b.text().includes('Tentar de novo'))!
    await retry.trigger('click')
    await flushPromises()
    expect(callsTo('/flows').length).toBe(1)
    expect(callsTo('/ai-agent/conversations').length).toBe(2)
    expect(push).toHaveBeenCalledWith({ name: 'flow-editor', params: { flowKey: 'novo_fluxo' }, query: { agente: 'novo' } })
  })
  it('“Abrir assim mesmo” abre o editor em branco, sem a gaveta', async () => {
    mockApi(AVAILABLE, 10)
    const w = await open()
    await fillAgent(w)
    await submit(w)
    const openAnyway = w.findAll('button').find((b) => b.text().includes('Abrir assim mesmo'))!
    await openAnyway.trigger('click')
    await flushPromises()
    expect(push).toHaveBeenCalledWith({ name: 'flow-editor', params: { flowKey: 'novo_fluxo' } })
    expect(callsTo('/ai-agent/conversations').length).toBe(1)
  })
  it('sem marcar a opção, criar não chama o agente (comportamento de hoje)', async () => {
    mockApi()
    const w = await open()
    await w.find('#nf-name').setValue('Compra de materiais')
    await submit(w)
    expect(callsTo('/flows').length).toBe(1)
    expect(callsTo('/ai-agent/conversations').length).toBe(0)
    expect(w.findAll('button').some((b) => b.text().trim() === 'Criar fluxo')).toBe(false) // diálogo fechou
  })
  it('lock do diálogo: a edição fica registrada na aba, e fechar o diálogo em falha libera com DELETE', async () => {
    mockApi(AVAILABLE, 10) // o ask falha sempre
    const w = await open()
    await fillAgent(w)
    await submit(w)
    expect(heldEdits()).toContain('/definitions/novo_fluxo/versions/1') // o fechamento da página passa a liberar
    await w.setProps({ visible: false })
    await flushPromises()
    const del = vi.mocked(api).mock.calls.find((c) => c[0] === '/definitions/novo_fluxo/versions/1/edit-lock' && (c[1] as { method?: string }).method === 'DELETE')
    expect(del).toBeDefined()
    expect(heldEdits()).not.toContain('/definitions/novo_fluxo/versions/1')
  })
  it('“Abrir assim mesmo” não libera o lock: quem fecha a página continua liberando, e o editor assume', async () => {
    mockApi(AVAILABLE, 10)
    const w = await open()
    await fillAgent(w)
    await submit(w)
    const openAnyway = w.findAll('button').find((b) => b.text().includes('Abrir assim mesmo'))!
    await openAnyway.trigger('click')
    await flushPromises()
    expect(heldEdits()).toContain('/definitions/novo_fluxo/versions/1')
    const deletes = vi.mocked(api).mock.calls.filter((c) => c[0] === '/definitions/novo_fluxo/versions/1/edit-lock' && (c[1] as { method?: string }).method === 'DELETE')
    expect(deletes.length).toBe(0)
    expect(push).toHaveBeenCalledWith({ name: 'flow-editor', params: { flowKey: 'novo_fluxo' } })
  })
  it('no sucesso, o lock tomado pelo diálogo segue registrado na aba até o editor assumir', async () => {
    mockApi()
    const w = await open()
    await fillAgent(w)
    await submit(w)
    expect(heldEdits()).toContain('/definitions/novo_fluxo/versions/1')
    expect(push).toHaveBeenCalledWith({ name: 'flow-editor', params: { flowKey: 'novo_fluxo' }, query: { agente: 'novo' } })
  })
})
