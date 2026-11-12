import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/http'
import type { DraftTest } from '@/api/types'
import TestRunView from './TestRunView.vue'

const push = vi.hoisted(() => vi.fn())
vi.mock('vue-router', () => ({ useRouter: () => ({ push }) }))
vi.mock('@/composables/notify', () => ({ useNotify: () => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }) }))
vi.mock('@/stores/session', () => ({ useSession: () => ({ meta: null }) }))
vi.mock('@/components/forms/FormRenderer.vue', () => ({ default: { name: 'FormRenderer', props: ['schema', 'data', 'taskId'], methods: { validate: async () => ({ valid: true, data: { nf: '1' } }) }, template: '<div class="fr" />' } }))
vi.mock('@/components/runtime/BpmnViewer.vue', () => ({ default: { name: 'BpmnViewer', props: ['xml', 'active', 'completed', 'endElement'], template: '<div class="dg" />' } }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const t = (over: Partial<DraftTest> = {}): DraftTest => ({
  id: 't1', number: 'IRR-T0003', displayNumber: 'T-0003', status: 'running', createdBy: { id: 'u1', name: 'Eu' }, createdAt: '2026-11-12T15:00:00Z', startedAt: '2026-11-12T15:01:00Z', endedAt: null,
  draftVersion: 4, draftHash: 'abc', draftChangedSince: false, reusedDeployment: false, expiresAt: '2026-11-26T15:00:00Z',
  flow: { key: 'irr', name: 'Item Reprovado' }, result: null, endStageKey: null, startForm: null,
  currentTasks: [], completedStages: [], timeline: [], history: [], error: null, ...over,
})

async function render(test: DraftTest) {
  vi.mocked(api).mockResolvedValue(test as never)
  const w = mount(TestRunView, { props: { flowKey: 'irr', id: 't1' }, global: { stubs: { RouterLink: { template: '<a><slot /></a>' }, TestModeBanner: false, Dialog: { props: ['visible', 'header'], template: '<div v-if="visible" class="dlg"><h2>{{ header }}</h2><slot /><slot name="footer" /></div>' } } } })
  await flushPromises()
  return w
}

beforeEach(() => { vi.clearAllMocks(); document.title = 'BPM' })

describe('execução do teste de rascunho', () => {
  it('toda tela de teste tem a faixa MODO TESTE (role=status), a etiqueta TESTE e [TESTE] no título da aba', async () => {
    const w = await render(t())
    expect(w.find('.test-banner').attributes('role')).toBe('status')
    expect(w.text()).toContain('MODO TESTE')
    expect(w.find('.test-pill').text()).toContain('TESTE')
    expect(w.find('h1').text()).toContain('T-0003')
    expect(w.find('h1').attributes('title')).toBe('IRR-T0003')
    expect(document.title).toMatch(/^\[TESTE\] T-0003/)
  })

  it('pronto: abre a solicitação de teste e "Iniciar teste" manda os dados do formulário', async () => {
    const w = await render(t({ status: 'ready', displayNumber: null, startForm: { stageKey: 'abertura', stageName: 'Abertura', schema: { components: [] } } }))
    expect(w.text()).toContain('Abrir solicitação de teste')
    vi.mocked(api).mockClear()
    await w.findAll('button').find((b) => b.text().includes('Iniciar teste'))!.trigger('click')
    await flushPromises()
    expect(api).toHaveBeenCalledWith('/draft-tests/t1/start', { method: 'POST', body: { data: { nf: '1' } } })
  })

  it('etapa atual: mostra "na vida real iria para…" e conclui como o testador, com a rowVersion', async () => {
    const w = await render(t({ currentTasks: [{ id: 'k1', stageKey: 's2', stageName: 'Análise', rowVersion: 7, schema: { components: [] }, data: {}, wouldAssignTo: { group: { key: 'g', name: 'Qualidade' }, users: [{ id: 'a', name: 'Ana' }, { id: 'b', name: 'Bia' }] } }] }))
    expect(w.text()).toContain('Na vida real iria para o grupo Qualidade (2 pessoas)')
    vi.mocked(api).mockClear()
    await w.findAll('button').find((b) => b.text().includes('Concluir etapa como eu'))!.trigger('click')
    await flushPromises()
    expect(api).toHaveBeenCalledWith('/draft-tests/t1/tasks/k1/complete', { method: 'POST', body: { data: { nf: '1' }, rowVersion: 7 } })
  })

  it('processando: mostra "Processando…" e consulta de novo com espera crescente', async () => {
    vi.useFakeTimers()
    const w = await render(t({ status: 'processing' }))
    expect(w.text()).toContain('Processando…')
    const calls = vi.mocked(api).mock.calls.length
    await vi.advanceTimersByTimeAsync(1100)
    expect(vi.mocked(api).mock.calls.length).toBeGreaterThan(calls)
    w.unmount()
    vi.useRealTimers()
  })

  it('falha de roteamento: "O teste parou na etapa" com "Corrigir a etapa no editor" que leva à etapa', async () => {
    const w = await render(t({ status: 'failed', error: { code: 'routing_error', message: 'Nenhum caminho atende à condição.', stageKey: 'decisao' } }))
    expect(w.find('[role="alert"]').text()).toContain('O teste parou na etapa "decisao"')
    await w.findAll('button').find((b) => b.text().includes('Corrigir a etapa no editor'))!.trigger('click')
    expect(push).toHaveBeenCalledWith({ name: 'flow-editor', params: { flowKey: 'irr' }, query: { stage: 'decisao' } })
  })

  it('encerrado por publicação mostra o banner do ticket', async () => {
    const w = await render(t({ status: 'stopped', draftChangedSince: true }))
    expect(w.text()).toContain('Este teste foi encerrado porque o rascunho foi publicado.')
    expect(w.findAll('button').some((b) => b.text().includes('Encerrar teste'))).toBe(false)
  })

  it('"Encerrar teste" pede confirmação antes de encerrar', async () => {
    const w = await render(t())
    vi.mocked(api).mockClear()
    await w.findAll('button').find((b) => b.text().includes('Encerrar teste'))!.trigger('click')
    expect(api).not.toHaveBeenCalled()
    expect(w.find('.dlg').text()).toContain('Encerrar este teste?')
    expect(w.find('.dlg').text()).toContain('não poderá ser retomado')
    await w.findAll('.dlg button').find((b) => b.text().includes('Cancelar'))!.trigger('click')
    expect(api).not.toHaveBeenCalled()
    await w.findAll('button').find((b) => b.text().includes('Encerrar teste'))!.trigger('click')
    await w.findAll('.dlg button').find((b) => b.text().includes('Encerrar teste'))!.trigger('click')
    await flushPromises()
    expect(api).toHaveBeenCalledWith('/draft-tests/t1/stop', { method: 'POST' })
  })

  it('linha do tempo: "Ver e-mail" abre o e-mail interceptado com o destinatário original', async () => {
    const w = await render(t({ timeline: [{ at: '2026-11-12T15:02:00Z', kind: 'email', summary: 'E-mail para Qualidade', stageKey: 's2', ref: 'm1' }] }))
    vi.mocked(api).mockImplementation(async (p: string) => (p === '/draft-tests/t1/emails/m1' ? { id: 'm1', event: 'task', subject: '[TESTE] Nova tarefa', body: 'Este e-mail é de um teste.', state: 'sent', sentTo: { name: 'Eu', address: 'eu@x.com' }, originalRecipients: { to: [{ recipient: 'user', name: 'Ana', address: 'ana@x.com' }], cc: [] }, originalSubject: 'Nova tarefa', reason: null, createdAt: '' } : t()) as never)
    await w.findAll('button').find((b) => b.text().includes('Ver e-mail'))!.trigger('click')
    await flushPromises()
    expect(w.find('.dlg').text()).toContain('só para você')
    expect(w.find('.dlg').text()).toContain('Ana <ana@x.com>')
    expect(w.find('.dlg').text()).toContain('[TESTE] Nova tarefa')
  })

  const ax = { jobId: 'j1', stageKey: 'ax', stageName: 'Consultar item no AX', operation: { key: 'op', label: 'Consultar item', axOperation: 'ItemInquiry' }, input: [{ key: 'item', label: 'Código do item', value: 'A1' }], outputs: [{ key: 'descricao', label: 'Descrição', type: 'string', default: 'Item de teste' }], lastFailure: null }
  const failureTypes = [{ type: 'timeout', label: 'Tempo esgotado', defaultMessage: 'O AX não respondeu a tempo.' }, { type: 'ax_error', label: 'Erro do AX', defaultMessage: 'O AX recusou a operação.' }]

  it('AX pausado: mostra o que seria enviado e continua com a resposta simulada editável', async () => {
    const w = await render(t({ status: 'paused_ax', pendingIntegrations: [ax], failureTypes }))
    expect(w.text()).toContain('Código do item')
    expect(w.text()).toContain('Nada foi enviado ao AX')
    await w.find('input[type="text"]').setValue('Outra descrição')
    vi.mocked(api).mockClear()
    await w.findAll('button').find((b) => b.text().includes('Continuar com esta resposta'))!.trigger('click')
    await flushPromises()
    expect(api).toHaveBeenCalledWith('/draft-tests/t1/ax/j1/resolve', { method: 'POST', body: { outputs: { descricao: 'Outra descrição' } } })
  })

  it('AX: "Simular falha" manda o tipo e a mensagem; depois da falha o botão vira "Tentar de novo" e o texto explica a regra', async () => {
    const w = await render(t({ status: 'paused_ax', pendingIntegrations: [ax], failureTypes }))
    vi.mocked(api).mockClear()
    await w.find('details select').setValue('ax_error')
    await w.findAll('button').find((b) => b.text().includes('Simular esta falha'))!.trigger('click')
    await flushPromises()
    expect(api).toHaveBeenCalledWith('/draft-tests/t1/ax/j1/fail', { method: 'POST', body: { type: 'ax_error', message: 'O AX recusou a operação.' } })
    const w2 = await render(t({ status: 'paused_ax', pendingIntegrations: [{ ...ax, lastFailure: { type: 'timeout', message: 'O AX não respondeu a tempo.', at: '2026-11-12T15:00:00Z' } }], failureTypes }))
    expect(w2.text()).toContain('Tentar de novo com esta resposta')
    expect(w2.text()).toContain('Não existe um caminho de erro no fluxo')
  })

  it('a etapa de integração e a de espera também ficam em destaque no desenho (não só tarefas)', async () => {
    const w = await render(t({ status: 'paused_ax', pendingIntegrations: [ax], failureTypes }))
    const apiMock = vi.mocked(api)
    apiMock.mockImplementation(async (p: string) => (p.includes('/versions/') && !p.endsWith('/bpmn') ? { version: 2, stages: [{ key: 'ax', elementId: 'Activity_ax' }, { key: 'tm', elementId: 'Activity_tm' }] } : p.endsWith('/bpmn') ? '<xml/>' : t({ status: 'paused_ax', pendingIntegrations: [ax], failureTypes })) as never)
    const w2 = mount(TestRunView, { props: { flowKey: 'irr', id: 't1' }, global: { stubs: { RouterLink: { template: '<a><slot /></a>' } } } })
    await flushPromises()
    expect(w2.findComponent({ name: 'BpmnViewer' }).props('active')).toEqual(['Activity_ax'])
    expect(w.text()).toContain('Consultar item')
  })

  it('a etapa de espera também é a etapa atual destacada no desenho', async () => {
    const waiting = t({ status: 'waiting_timer', waitingTimer: { stageKey: 'tm', stageName: 'Prazo do gestor', dueAt: '2026-11-14T12:00:00Z' } })
    await render(waiting)
    vi.mocked(api).mockImplementation(async (p: string) => (
      p.includes('/versions/') && !p.endsWith('/bpmn')
        ? { version: 2, stages: [{ key: 'tm', elementId: 'Activity_tm' }] }
        : p.endsWith('/bpmn') ? '<xml/>'
          : waiting
    ) as never)
    const w = mount(TestRunView, { props: { flowKey: 'irr', id: 't1' }, global: { stubs: { RouterLink: { template: '<a><slot /></a>' } } } })
    await flushPromises()
    expect(w.findComponent({ name: 'BpmnViewer' }).props('active')).toEqual(['Activity_tm'])
  })

  it('o rótulo do campo simulado é o label; a chave técnica fica só na dica', async () => {
    const w = await render(t({ status: 'paused_ax', pendingIntegrations: [ax], failureTypes }))
    const l = w.find('label[for="ax-j1-descricao"]')
    expect(l.text()).toBe('Descrição')
    expect(l.attributes('title')).toContain('descricao')
  })

  it('espera de prazo: "Avançar o tempo" chama a API', async () => {
    const w = await render(t({ status: 'waiting_timer', waitingTimer: { stageKey: 'tm', stageName: 'Prazo do gestor', dueAt: '2026-11-14T12:00:00Z' } }))
    expect(w.text()).toContain('Aguardando o prazo')
    vi.mocked(api).mockClear()
    await w.findAll('button').find((b) => b.text().includes('Avançar o tempo'))!.trigger('click')
    await flushPromises()
    expect(api).toHaveBeenCalledWith('/draft-tests/t1/advance-timer', { method: 'POST' })
  })

  it('concluído: lista os caminhos não percorridos', async () => {
    const w = await render(t({ status: 'completed', coverage: { visited: ['a', 'b'], notVisited: [{ stageKey: 'c', stageName: 'Aprovação do comitê', type: 'user_task' }], emails: 2 } }))
    expect(w.text()).toContain('Caminhos não percorridos')
    expect(w.text()).toContain('Aprovação do comitê')
    expect(w.text()).toContain('2 e-mails interceptados')
  })

  it('mostra o histórico do que foi preenchido acima da etapa atual, como na tarefa real', async () => {
    const w = await render(t({
      currentTasks: [{ id: 'k1', stageKey: 'rh', stageName: 'Aprovar Horas — RH', rowVersion: 1, schema: { components: [] }, data: {}, wouldAssignTo: { group: null, users: [] } }],
      history: [{ id: 'h1', kind: 'form', stageKey: 'registrar', stageName: 'Registrar Horas', authorName: 'Eu', createdAt: '2026-11-12T15:01:00Z', revision: 1, form: { title: 'Registrar', hash: null, schema: { components: [] } }, payload: {} }],
    }))
    const html = w.html()
    expect(w.find('.stage-history').text()).toContain('Registrar Horas')
    expect(w.find('.stage-history').text()).toContain('Preenchido por Eu')
    expect(html.indexOf('stage-history')).toBeLessThan(html.indexOf('Etapa atual: Aprovar Horas — RH'))
  })

  it('sem nada preenchido ainda, não mostra o histórico', async () => {
    expect((await render(t({ status: 'ready' }))).find('.stage-history').exists()).toBe(false)
  })

  it('teste que não existe mais (404): faixa TESTE, mensagem clara e "Voltar ao catálogo"', async () => {
    const { ApiError } = await import('@/api/http')
    vi.mocked(api).mockRejectedValue(new ApiError({ title: 'Não encontrado', status: 404, code: 'test_gone', detail: 'Este teste não existe mais: o rascunho foi descartado ou removido.' }))
    const w = mount(TestRunView, { props: { flowKey: 'irr', id: 't1' }, global: { stubs: { RouterLink: { template: '<a><slot /></a>' } } } })
    await flushPromises()
    expect(w.find('.test-banner').exists()).toBe(true)
    expect(w.text()).toContain('Este teste não existe mais')
    expect(w.text()).toContain('o rascunho foi descartado ou removido')
    expect(w.text()).toContain('Voltar ao catálogo')
  })

  it('removido por retenção (14 dias): mostra o texto do servidor', async () => {
    const w = await render(t({ status: 'stopped', error: { code: 'expired', message: 'Este teste foi removido por ter passado de 14 dias.', stageKey: null } }))
    expect(w.text()).toContain('Este teste foi removido por ter passado de 14 dias.')
  })

  it('concluído: resumo com o caminho percorrido e "Voltar ao editor"', async () => {
    const w = await render(t({ status: 'completed', result: 'concluido', endedAt: '2026-11-12T15:20:00Z', completedStages: [{ taskId: 'k1', stageKey: 's1', stageName: 'Abertura', completedAt: '2026-11-12T15:05:00Z', actedAsTester: true, wouldAssignTo: { group: null, users: [] } }] }))
    expect(w.text()).toContain('Teste concluído')
    expect(w.text()).toContain('Abertura')
    expect(w.text()).toContain('concluída por você')
    await w.findAll('button').find((b) => b.text().includes('Voltar ao editor'))!.trigger('click')
    expect(push).toHaveBeenCalledWith({ name: 'flow-editor', params: { flowKey: 'irr' } })
    await w.findAll('button').find((b) => b.text().includes('Testar de novo'))!.trigger('click')
    expect(push).toHaveBeenCalledWith({ name: 'flow-editor', params: { flowKey: 'irr' }, query: { run: '1' } })
  })
})
