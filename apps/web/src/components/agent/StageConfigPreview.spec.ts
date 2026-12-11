import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import type { AiConversation, AiProposalItem, Stage, Version } from '@/api/types'
import { changesStageSettings, itemHeading } from '@/composables/aiAgent'
import { buildProposalGraph } from './proposalModel'
import AgentProposal from './AgentProposal.vue'
import ProposalDiagram from './ProposalDiagram.vue'
import ProposalItemDetails from './ProposalItemDetails.vue'
import StageProposalDetails from './StageProposalDetails.vue'

vi.mock('@/stores/session', () => ({ useSession: () => ({ groupName: (k: string) => k, can: () => true }) }))

// F06, bloco B14 (boards 08 a 10): subprocesso, e-mail da etapa, devolução e aprovação por várias pessoas.
// Os textos dos itens são os que a API monta (AiProposalValidator e AiStageSpec); a tela só rotula.
const stage = (key: string, name: string, type: Stage['type'], lane: string | null, position: number, to: string[] = [], config: Stage['config'] = {}): Stage => ({
  id: key, key, elementId: key, name, type, lane, position, description: null, config, form: null, incomingCount: 0,
  outgoing: to.map((t, i) => ({ id: `${key}${i}`, elementId: `${key}${i}`, target: t, targetName: t, condition: null, conditionText: '', isDefault: false, label: null })),
})
const version = { catalog: { name: 'Compras' }, stages: [stage('ini', 'Início', 'start', null, 0, ['s1']), stage('s1', 'Análise prévia', 'user_task', 'COMPRAS', 1, ['fim']), stage('fim', 'Fim', 'end', null, 2)] } as unknown as Version
const conversationOf = (...items: AiProposalItem[]) => ({ id: 'c', status: 'proposal', createdAt: '', updatedAt: '', proposal: { baseRevision: 0, summary: '', items } }) as AiConversation

const callFlow = (over: Partial<NonNullable<NonNullable<AiProposalItem['preview']['config']>['callFlow']>> = {}): AiProposalItem => ({
  id: 'cf', type: 'stage', change: 'new', selected: true, pending: [], label: 'Nova etapa: "Conferir fornecedor"',
  description: 'Chamar fluxo depois de "Análise prévia": abre uma solicitação de "Cadastro de fornecedor" e espera ela terminar; envia 1 campo e traz 1 campo de volta.',
  preview: {
    stageKey: 'new:1', name: 'Conferir fornecedor', kind: 'service_task', afterStageKey: 's1', assignee: null,
    config: { callFlow: {
      flowKey: 'cadastro_fornecedor', flowName: 'Cadastro de fornecedor', wait: true,
      inputs: [{ from: 'cnpj_fornecedor', fromLabel: 'CNPJ do fornecedor', to: 'cnpj', toLabel: 'CNPJ' }],
      outputs: [{ from: 'situacao', fromLabel: 'Situação cadastral', to: 'situacao_fornecedor', toLabel: 'Situação do fornecedor' }],
      ...over,
    } },
  },
})
const noFlow = (): AiProposalItem => ({
  ...callFlow({ flowKey: null, flowName: null, inputs: [], outputs: [] }),
  description: 'Chamar fluxo depois de "Análise prévia": abre uma solicitação de outro fluxo, ainda a escolher.',
  pending: ['Escolha o fluxo que a etapa vai chamar.'],
})
const newApproval = (): AiProposalItem => ({
  id: 'na', type: 'stage', change: 'new', selected: true, pending: [], label: 'Nova etapa: "Aprovação do comitê"',
  description: 'Aprovação por várias pessoas depois de "Análise prévia": precisam aprovar todos os membros do grupo Comitê de compras, em paralelo; uma reprovação já reprova a etapa.',
  preview: {
    stageKey: 'new:1', name: 'Aprovação do comitê', kind: 'user_task', afterStageKey: 's1',
    assignee: { kind: 'group', name: null as unknown as string },
    config: { multiApproval: { text: 'Precisam aprovar todos os membros do grupo Comitê de compras, em paralelo; uma reprovação já reprova a etapa.', approvers: { kind: 'group', name: 'Comitê de compras' }, mode: 'parallel', rule: { type: 'all' }, rejectEndsNow: true } },
  },
})
const changedStage = (id: string, label: string, description: string, preview: Partial<AiProposalItem['preview']>): AiProposalItem => ({
  id, type: 'stage', change: 'changed', selected: true, pending: [], label, description,
  preview: { stageKey: 's1', name: 'Análise prévia', kind: 'user_task', afterStageKey: null, assignee: null, ...preview },
})
const BODY = 'Olá,\n\nHá uma solicitação ABC-000123/26 (exemplo) aguardando a sua decisão.\n\nAcesse a tarefa: [link da tarefa, com login (exemplo)]'
const emailOn = () => changedStage('em', 'E-mail de "Análise prévia"', 'Quem recebe a tarefa passa a ser avisado por e-mail, com o texto proposto.', {
  changes: ['notification'],
  before: { notification: { enabled: false, groupPolicy: 'members' } },
  after: { notification: { enabled: true, groupPolicy: 'members', textChanged: true, subject: 'Tarefa para você: {{etapa}}', subjectExample: 'Tarefa para você: Análise prévia', bodyExample: BODY } },
})
const emailOff = () => changedStage('eo', 'E-mail de "Análise prévia"', 'A etapa deixa de avisar por e-mail quem recebe a tarefa.', {
  changes: ['notification'],
  before: { notification: { enabled: true, groupPolicy: 'members' } },
  after: { notification: { enabled: false, groupPolicy: 'members', textChanged: false, subject: null, subjectExample: null, bodyExample: null } },
})
const returnOn = () => changedStage('dv', 'Devolução em "Análise prévia"', 'Quem executa a etapa passa a poder devolver a solicitação a uma etapa anterior, informando o motivo.', {
  changes: ['return'], before: { return: { allowReturn: false } }, after: { return: { allowReturn: true } },
})
const approvalOn = () => changedStage('ma', 'Aprovação de "Análise prévia"', 'A etapa passa a ser uma aprovação por várias pessoas: precisam aprovar pelo menos 2 pessoas indicadas no campo "Aprovadores", em sequência.', {
  changes: ['multiApproval'],
  before: { multiApproval: null },
  after: { multiApproval: { text: 'Precisam aprovar pelo menos 2 pessoas indicadas no campo "Aprovadores", em sequência.', approvers: { kind: 'field', name: 'Aprovadores' }, mode: 'sequential', rule: { type: 'min', min: 2 }, rejectEndsNow: false } },
})
const panel = (item: AiProposalItem) => mount(StageProposalDetails, { props: { item } })
const card = (item: AiProposalItem) => mount(StageProposalDetails, { props: { item, card: true } })

describe('B14: títulos e botão de pré-visualização', () => {
  it.each([
    [callFlow(), 'Subprocesso novo', 'Ver no diagrama'],
    [newApproval(), 'Aprovação por várias pessoas nova', 'Ver no diagrama'],
    [emailOn(), 'E-mail da etapa', 'Ver na etapa'],
    [returnOn(), 'Devolução', 'Ver na etapa'],
    [approvalOn(), 'Aprovação por várias pessoas', 'Ver no diagrama'],
  ])('%#: título e destino do "Ver"', (item, heading, go) => {
    expect(itemHeading(item)).toBe(heading)
    expect(changesStageSettings(item)).toBe(go === 'Ver na etapa')
    const w = mount(AgentProposal, { props: { conversation: conversationOf(item), selected: [item.id] } })
    expect(w.find('.ag-tag').text()).toBe(heading)
    expect(w.find('.go').text()).toBe(go)
  })
  it('as etapas novas de integração e de espera e o prazo continuam com os títulos de antes', () => {
    const base = { id: 'x', type: 'stage', selected: true, label: 'x', description: '' } as const
    expect(itemHeading({ ...base, change: 'new', preview: { kind: 'service_task', config: { operation: null } } })).toBe('Etapa de integração nova')
    expect(itemHeading({ ...base, change: 'new', preview: { kind: 'timer' } })).toBe('Etapa de espera nova')
    expect(itemHeading({ ...base, change: 'new', preview: { kind: 'user_task' } })).toBe('Etapa nova')
    expect(itemHeading({ ...base, change: 'changed', preview: { changes: ['sla'] } })).toBe('Prazo alterado')
    expect(itemHeading({ ...base, change: 'changed', preview: { changes: ['name'] } })).toBe('Etapa alterada')
  })
  it('itens do B14 entram em "Selecionar todas" como qualquer mudança', async () => {
    const items = [callFlow(), emailOn(), returnOn(), approvalOn()]
    const w = mount(AgentProposal, { props: { conversation: conversationOf(...items), selected: [] } })
    await w.find('input[aria-label="Selecionar todas as mudanças"]').setValue(true)
    expect((w.emitted('toggle') ?? []).map(([id, on]) => `${id}:${on}`)).toEqual(['cf:true', 'em:true', 'dv:true', 'ma:true'])
  })
})

describe('B14a: subprocesso', () => {
  it('painel mostra o fluxo chamado, a espera e o mapeamento de entrada e de saída', () => {
    const w = panel(callFlow())
    expect(w.text()).toContain('Chama o fluxo Cadastro de fornecedor e espera terminar antes de seguir.')
    const rows = w.findAll('table').map((t) => t.findAll('th, td').map((c) => c.text()))
    expect(rows).toEqual([
      ['Entrada: este fluxo', 'Entrada: fluxo chamado', 'CNPJ do fornecedor', 'CNPJ'],
      ['Saída: fluxo chamado', 'Saída: este fluxo', 'Situação cadastral', 'Situação do fornecedor'],
    ])
    expect(w.text()).not.toContain('Integração não escolhida')
    expect(w.text()).not.toContain('[object Object]')
  })
  it('sem esperar e sem dados: a frase muda e o mapeamento diz que nada vai nem volta', () => {
    const w = panel(callFlow({ wait: false, inputs: [], outputs: [] }))
    expect(w.text()).toContain('Chama o fluxo Cadastro de fornecedor e segue sem esperar.')
    expect(w.text()).toContain('Nenhum campo vai nem volta entre os dois fluxos.')
  })
  it('cartão não repete o que a frase do servidor já diz', () => {
    expect(card(callFlow()).text()).toBe('')
  })
  it('o cartão usa as-card e não a classe literal card, que herda o .card do Bootstrap (linha e caixa indevidas)', () => {
    const root = card(emailOn()).find('.cfg')
    expect(root.exists()).toBe(true)
    expect(root.classes()).toContain('as-card')
    expect(root.classes()).not.toContain('card')
  })
  it('sem fluxo escolhido: o painel avisa, o cartão deixa a pendência falar', () => {
    expect(panel(noFlow()).text()).toContain('Fluxo chamado ainda não escolhido.')
    expect(panel(noFlow()).find('table').exists()).toBe(false)
    const w = mount(AgentProposal, { props: { conversation: conversationOf(noFlow()), selected: ['cf'] } })
    expect(w.find('.ag-pend').text()).toBe('Falta decidir: Escolha o fluxo que a etapa vai chamar.')
    expect(w.text()).not.toContain('ainda não escolhido')
  })
})

describe('B14b: e-mail da etapa', () => {
  it('painel: antes e depois, aviso de que o e-mail não leva dado do formulário e o modelo marcado como exemplo', () => {
    const w = panel(emailOn())
    const sides = w.findAll('.cfg-side').map((s) => s.text())
    expect(sides[0]).toContain('E-mail ao responsável')
    expect(sides[0]).toContain('Desligado')
    expect(sides[1]).toContain('Ligado')
    expect(w.find('.cfg-banner').text()).toContain('O e-mail nunca leva dado do formulário.')
    expect(w.find('.cfg-mail-head').text()).toContain('Exemplo')
    expect(w.find('.cfg-mail').text()).toContain('Assunto: Tarefa para você: Análise prévia')
    expect(w.find('.cfg-mail').text()).toContain('Para: quem for responsável pela etapa')
    expect(w.find('.cfg-mail .b').element.textContent).toBe(BODY)
    expect(w.text()).not.toContain('Destinatários')
  })
  it('cartão mostra só o assunto, com a marca de exemplo', () => {
    const w = card(emailOn())
    expect(w.text()).toContain('Assunto: “Tarefa para você: Análise prévia”')
    expect(w.text()).toContain('Exemplo')
    expect(w.find('.cfg-mail').exists()).toBe(false)
  })
  it('desligar: antes e depois, sem modelo de e-mail', () => {
    const w = panel(emailOff())
    expect(w.findAll('.cfg-side').map((s) => s.text())).toEqual(['AntesE-mail ao responsávelLigado', 'DepoisE-mail ao responsávelDesligado'])
    expect(w.find('.cfg-mail').exists()).toBe(false)
    expect(card(emailOff()).text()).toBe('')
  })
  it('texto atual mantido: avisa que o texto não muda; destinatários diferentes aparecem no antes e depois', () => {
    const item = changedStage('ep', 'E-mail de "Análise prévia"', 'Em tarefa de grupo, o e-mail vai para a caixa do grupo.', {
      changes: ['notification'],
      before: { notification: { enabled: true, groupPolicy: 'members' } },
      after: { notification: { enabled: true, groupPolicy: 'group_mailbox', textChanged: false, subject: null, subjectExample: null, bodyExample: null } },
    })
    const w = panel(item)
    expect(w.text()).toContain('O texto atual do e-mail fica como está.')
    expect(w.find('.cfg-mail').exists()).toBe(false)
    const sides = w.findAll('.cfg-side').map((s) => s.text())
    expect(sides[0]).toContain('Membros ativos do grupo responsável')
    expect(sides[1]).toContain('Caixa de e-mail do grupo')
  })
})

describe('B14c: devolução', () => {
  it('antes → depois com a frase do servidor; o cartão não repete', () => {
    const w = panel(returnOn())
    const sides = w.findAll('.cfg-side').map((s) => s.text())
    expect(sides[0]).toContain('Não permitida')
    expect(sides[1]).toContain('Permitida')
    expect(sides[1]).toContain('Quem executa a etapa passa a poder devolver a solicitação a uma etapa anterior, informando o motivo.')
    expect(card(returnOn()).text()).toBe('')
  })
})

describe('B14d: aprovação por várias pessoas', () => {
  it('etapa nova: regra da aprovação com o texto do servidor, aprovadores, modo e regra', () => {
    const w = panel(newApproval())
    const rows = w.findAll('.cfg-kv dt').map((dt, i) => `${dt.text()}: ${w.findAll('.cfg-kv dd')[i].text()}`)
    expect(rows).toEqual([
      'Texto: Precisam aprovar todos os membros do grupo Comitê de compras, em paralelo; uma reprovação já reprova a etapa.',
      'Aprovadores: Grupo Comitê de compras',
      'Modo: Em paralelo',
      'Regra: Todos precisam aprovar',
      'Uma reprovação: Encerra na hora',
    ])
    expect(card(newApproval()).text()).toBe('')
  })
  it('grupo ainda não escolhido aparece marcado; o "Quem executa" vazio não aparece', () => {
    const item = newApproval()
    item.preview.config!.multiApproval!.approvers.name = null
    const w = panel(item)
    expect(w.find('dd.missing').text()).toBe('Grupo ainda não escolhido')
    expect(mount(ProposalItemDetails, { props: { item } }).text()).not.toContain('Quem executa')
  })
  it('etapa existente: antes "Simples" e depois a regra nova', () => {
    const w = panel(approvalOn())
    const [before, after] = w.findAll('.cfg-side')
    expect(before.text()).toContain('Simples')
    expect(after.text()).toContain('Por várias pessoas')
    expect(after.text()).toContain('Precisam aprovar pelo menos 2 pessoas indicadas no campo "Aprovadores", em sequência.')
    expect(after.text()).toContain('Pessoas do campo “Aprovadores”')
    expect(after.text()).toContain('Em sequência')
    expect(after.text()).toContain('Mínimo de 2 aprovações')
    expect(after.text()).not.toContain('Uma reprovação')
    expect(card(approvalOn()).text()).toBe('')
  })
})

describe('B14: grafo da pré-visualização', () => {
  it('subprocesso novo: marca de chamar fluxo com o fluxo e a espera, sem virar integração', () => {
    const g = buildProposalGraph(version, [callFlow()], ['cf'], 'cf')
    expect(g.calls['new:1']).toEqual({ flowName: 'Cadastro de fornecedor', wait: true })
    expect('new:1' in g.integrations).toBe(false)
    expect(g.input.stages.find((s) => s.key === 'new:1')?.type).toBe('service_task')
    expect(g.stageMarks['new:1']).toBe('new')
  })
  it('aprovação por várias pessoas: etapa nova e etapa existente ganham a marca no modo proposto', () => {
    expect(buildProposalGraph(version, [newApproval()], ['na'], null).approvals['new:1']).toEqual({ mode: 'parallel', proposed: true })
    const g = buildProposalGraph(version, [approvalOn()], ['ma'], 'ma')
    expect(g.approvals.s1).toEqual({ mode: 'sequential', proposed: true })
    expect(g.stageMarks.s1).toBe('changed')
  })
  it('e-mail e devolução marcam a etapa como alterada, sem símbolo novo', () => {
    const g = buildProposalGraph(version, [emailOn(), returnOn()], ['em', 'dv'], 'em')
    expect(g.stageMarks.s1).toBe('changed')
    expect(g.calls).toEqual({})
    expect(g.approvals).toEqual({})
  })
  it('subprocessos e aprovações que já estão no rascunho ganham o mesmo símbolo, sem texto da proposta', () => {
    const v = { catalog: { name: 'Compras' }, stages: [
      stage('ini', 'Início', 'start', null, 0, ['ap']),
      stage('ap', 'Aprovação', 'user_task', 'COMPRAS', 1, ['ch'], { multiApproval: { approvers: { source: 'group', group: 'COMPRAS' }, mode: 'sequential', rule: { type: 'all' } } }),
      stage('ch', 'Cadastro', 'service_task', 'COMPRAS', 2, ['fim'], { callFlow: { flowKey: 'cad', version: null, wait: true, inputs: [], outputs: [] } }),
      stage('fim', 'Fim', 'end', null, 3),
    ] } as unknown as Version
    const g = buildProposalGraph(v, [], [], null)
    expect(g.calls).toEqual({ ch: null })
    expect(g.approvals).toEqual({ ap: { mode: 'sequential', proposed: false } })
  })
})

describe('B14: desenho da pré-visualização', () => {
  const draw = (item: AiProposalItem) => mount(ProposalDiagram, { props: { version, conversation: conversationOf(item), selected: [item.id], focusId: item.id } })
  it('subprocesso: símbolo de chamar fluxo, fluxo chamado e espera abaixo da etapa, e o mapeamento no painel', () => {
    const w = draw(callFlow())
    expect(w.find('[aria-label="Etapa de subprocesso"]').exists()).toBe(true)
    expect(w.find('[aria-label="Etapa de integração"]').exists()).toBe(false)
    expect(w.find('.pv-call-text').text()).toContain('Chama: Cadastro de fornecedor')
    expect(w.find('.pv-call-wait').text()).toBe('espera terminar')
    expect(w.text()).not.toContain('Integração não escolhida')
    expect(w.find('.pv-stage-detail').text()).toContain('Mapeamento de dados')
    expect(w.findAll('ul.tm-sr-only li').map((l) => l.text())).toContain('Etapa nova: Conferir fornecedor — subprocesso. Chama: Cadastro de fornecedor · espera terminar')
  })
  it('subprocesso sem fluxo escolhido: o desenho avisa', () => {
    const w = draw(noFlow())
    expect(w.find('.pv-call-none').text()).toBe('Fluxo não escolhido')
    expect(w.find('.pv-stage-detail').text()).toContain('Falta decidir: Escolha o fluxo que a etapa vai chamar.')
  })
  it('aprovação por várias pessoas: marca de várias instâncias, rótulo abaixo da etapa e a regra no painel', () => {
    const w = draw(approvalOn())
    expect(w.find('path.pv-multi').attributes('aria-label')).toBe('Aprovação por várias pessoas, em sequência')
    expect(w.find('.pv-multi-text').text()).toBe('Aprovação por várias pessoas')
    expect(w.text()).toContain('ALTERADA')
    expect(w.find('.pv-stage-detail').text()).toContain('Mínimo de 2 aprovações')
    expect(w.findAll('ul.tm-sr-only li').map((l) => l.text())).toContain('Etapa alterada: Análise prévia — aprovação por várias pessoas')
  })
  it('e-mail da etapa: a etapa aparece alterada e o painel traz o modelo de exemplo', () => {
    const w = draw(emailOn())
    expect(w.text()).toContain('ALTERADA')
    expect(w.find('.pv-stage-detail .cfg-banner').text()).toContain('O e-mail nunca leva dado do formulário.')
    expect(w.find('.pv-multi').exists()).toBe(false)
    expect(w.find('[aria-label="Etapa de subprocesso"]').exists()).toBe(false)
  })
})
