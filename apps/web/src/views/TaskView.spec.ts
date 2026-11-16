import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/http'
import TaskView from './TaskView.vue'

const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
vi.mock('@/stores/session', () => ({ useSession: () => ({ me: { id: 'u1' }, refreshCounters: vi.fn() }) }))
vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('@/components/forms/FormRenderer.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/api/http', async (importOriginal) => ({
  ...await importOriginal<typeof import('@/api/http')>(),
  api: vi.fn(),
}))

const task = (overrides = {}) => ({
  id: 't1', name: 'Aprovar', stageKey: 'aprovar', status: 'claimed', candidateGroup: null, candidateGroupName: null,
  assignee: { id: 'u1', name: 'Gestor' }, completedBy: null, dueAt: null, createdAt: '', completedAt: null, ageHours: 0, overdue: false,
  rowVersion: 1, canWork: true, canClaim: false, canRelease: false, canReassign: false, form: null, data: {}, draft: null, submission: null,
  actionPlan: null, attachments: [], timeline: [], history: [], description: null, instance: { id: 'i1', number: 'OCP-1', flowKey: 'f', flowName: 'FOR-784', requesterName: 'Ana', requesterArea: null, startedAt: '', status: 'running' },
  ...overrides,
})

async function render(overrides = {}) {
  vi.mocked(api).mockResolvedValue(task(overrides) as never)
  const wrapper = mount(TaskView, {
    props: { id: 't1' },
    global: {
      stubs: { RouterLink: RouterLinkStub, ActionPlanPanel: true, TimelineList: true, AttachmentList: true, StatusPill: true, ReassignDialog: { props: ['visible'], template: '<div class="reassign" :data-open="visible" />' }, PassTaskDialog: { props: ['visible'], template: '<div class="pass" :data-open="visible" />' }, ReturnTaskDialog: { props: ['visible'], emits: ['done'], template: '<button class="return" :data-open="visible" @click="$emit(\'done\', \'09 — Avaliação de urgência\')" />' } },
    },
  })
  await flushPromises()
  return wrapper
}
const buttons = (w: Awaited<ReturnType<typeof render>>) => w.findAll('.tm-heading button').map((b) => b.text())

describe('ações da tarefa', () => {
  beforeEach(() => vi.clearAllMocks())

  it('tarefa atribuída diretamente não oferece devolver ao grupo', async () => {
    const wrapper = await render()

    expect(buttons(wrapper)).not.toContain('Devolver ao grupo')
    expect(wrapper.text()).toContain('responsável direto')
  })

  it('tarefa assumida de um grupo pode voltar ao grupo', async () => {
    const wrapper = await render({ candidateGroup: 'CQ', candidateGroupName: 'CQ / Recebimento', canRelease: true })

    expect(buttons(wrapper)).toContain('Devolver ao grupo')
    expect(wrapper.text()).toContain('grupo CQ / Recebimento')
  })

  it('reatribuir só aparece com a permissão e abre o diálogo', async () => {
    expect(buttons(await render())).not.toContain('Reatribuir')

    const wrapper = await render({ canReassign: true })
    await wrapper.findAll('.tm-heading button').find((b) => b.text() === 'Reatribuir')!.trigger('click')

    expect(wrapper.find('.reassign').attributes('data-open')).toBe('true')
  })

  it('tarefa concluída em somente leitura mostra o histórico de etapas', async () => {
    const wrapper = await render({
      status: 'completed',
      canWork: false,
      history: [{
        id: 'h1', kind: 'form', stageKey: 's1', stageName: 'Conferência', authorName: 'Ana',
        createdAt: '2026-11-12T10:00:00Z', revision: 1,
        form: { title: 'Conferência', hash: null, schema: { components: [] } }, payload: {},
      }],
    })

    expect(wrapper.find('.stage-history').exists()).toBe(true)
    expect(wrapper.text()).toContain('Conferência')
    expect(wrapper.text()).toContain('Ana')
    // o formulário da tarefa fica separado do histórico
    expect(wrapper.find('.current-stage-title').text()).toBe('Etapa atual')
  })

  it('não renderiza o histórico quando a API devolve history vazio', async () => {
    const wrapper = await render({ history: [] })

    expect(wrapper.find('.stage-history').exists()).toBe(false)
    expect(wrapper.find('.current-stage-title').exists()).toBe(false)
  })

  it('passar a um colega (M13) só aparece com canPass e abre o diálogo', async () => {
    expect(buttons(await render())).not.toContain('Passar a um colega')

    const wrapper = await render({ candidateGroup: 'GEF', candidateGroupName: 'GEF', canPass: true })
    await wrapper.findAll('.tm-heading button').find((b) => b.text() === 'Passar a um colega')!.trigger('click')

    expect(wrapper.find('.pass').attributes('data-open')).toBe('true')
  })

  it('quem passou a tarefa vê o aviso no lugar do somente leitura genérico (M13)', async () => {
    const wrapper = await render({
      status: 'claimed', canWork: false, assignee: { id: 'u2', name: 'Helena — GEF' },
      passedByYou: { toName: 'Helena — GEF', at: '2026-11-13T13:04:00Z' },
    })

    expect(wrapper.find('.o4-passed').text()).toContain('Você passou esta tarefa para Helena — GEF')
    expect(wrapper.find('.o4-passed').text()).toContain('Você continua vendo a solicitação, mas não pode mais executá-la.')
    expect(wrapper.text()).not.toContain('Somente leitura')
    expect(buttons(wrapper)).not.toContain('Passar a um colega')
  })

  it('somente leitura mostra o motivo que a API manda (workBlock)', async () => {
    const message = 'Sua conta está no grupo TI, mas não tem o papel de executor de tarefas (Bpm.TaskWorker). Peça a um administrador.'
    const wrapper = await render({ status: 'open', canWork: false, assignee: null, workBlock: { code: 'missing_role', message }, claimBlock: { code: 'missing_role', message } })

    expect(wrapper.find('.o4-readonly').text()).toBe(`Somente leitura. ${message}`)
    expect(buttons(wrapper)).not.toContain('Assumir')
  })

  it('somente leitura sem motivo da API fica no texto de antes; quem pode assumir é convidado a assumir', async () => {
    expect((await render({ status: 'claimed', canWork: false, assignee: { id: 'u2', name: 'Bia' } })).find('.o4-readonly').text())
      .toBe('Somente leitura: esta tarefa está com outra pessoa ou pertence a outro grupo.')
    expect((await render({ status: 'open', canWork: false, canClaim: true, assignee: null })).find('.o4-readonly').text())
      .toBe('Somente leitura: assuma a tarefa para preenchê-la.')
  })

  it('devolver à etapa anterior (M09) só aparece com canReturn e abre o diálogo', async () => {
    expect(buttons(await render())).not.toContain('Devolver à etapa anterior')

    const wrapper = await render({ canReturn: true })
    await wrapper.findAll('.tm-heading button').find((b) => b.text() === 'Devolver à etapa anterior')!.trigger('click')

    expect(wrapper.find('.return').attributes('data-open')).toBe('true')
  })

  it('depois de devolver acompanha o engine e vai para a solicitação quando a tarefa fica devolvida (M09)', async () => {
    vi.useFakeTimers()
    try {
      const wrapper = await render({ canReturn: true })
      vi.mocked(api).mockResolvedValue(task({ status: 'returned', canReturn: false }) as never)
      await wrapper.find('.return').trigger('click')
      await flushPromises()

      expect(wrapper.text()).toContain('A devolução para "09 — Avaliação de urgência" foi registrada')
      expect(buttons(wrapper)).not.toContain('Devolver à etapa anterior')
      await vi.advanceTimersByTimeAsync(1600)

      expect(notify.success).toHaveBeenCalledWith('Solicitação OCP-1 devolvida para "09 — Avaliação de urgência".')
    } finally {
      vi.useRealTimers()
    }
  })

  it('a tarefa reaberta mostra quem devolveu e o motivo (M09)', async () => {
    const wrapper = await render({ returnedFrom: { fromStageName: '11 — Gerar RACF', byName: 'Gisele — Gestão de processos', reason: 'Faltou a justificativa de urgência.', at: '2026-11-13T13:21:00Z' } })

    expect(wrapper.text()).toContain('Devolvida por Gisele — Gestão de processos')
    expect(wrapper.text()).toContain('a partir de "11 — Gerar RACF". Motivo: "Faltou a justificativa de urgência."')
  })
})

describe('N11: tarefa de aprovação múltipla', () => {
  beforeEach(() => vi.clearAllMocks())
  const approval = {
    roundId: 'r1', position: 2, total: 3, label: 'Aprovação 2 de 3', mode: 'parallel', ruleLabel: 'Maioria', ruleText: 'Esta etapa tem 3 aprovadores. Vale a maioria.', showWho: true, decided: false, decisionField: null, answered: 1,
    roster: [{ userId: 'u9', name: 'Clara', status: 'responded', respondedAt: null, isYou: false }, { userId: 'u1', name: 'Gestor', status: 'pending', respondedAt: null, isYou: true }],
    note: 'O voto de cada pessoa só aparece depois da decisão.',
  }

  it('mostra a posição, a regra, quem responde e troca o botão por "Enviar resposta"', async () => {
    const wrapper = await render({ approval })
    expect(wrapper.text()).toContain('Aprovação 2 de 3')
    expect(wrapper.text()).toContain('Esta etapa tem 3 aprovadores. Vale a maioria.')
    expect(wrapper.text()).toContain('Quem responde')
    expect(wrapper.text()).toContain('Você — Gestor')
    expect(wrapper.text()).toContain('Enviar resposta')
    expect(wrapper.text()).not.toContain('Concluir etapa')
  })

  it('tarefa comum não ganha nada disso', async () => {
    const wrapper = await render()
    expect(wrapper.text()).not.toContain('Quem responde')
    expect(wrapper.text()).toContain('Concluir etapa')
  })
})
