import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import type { AiProposalItem } from '@/api/types'
import Details from './ProposalItemDetails.vue'
import AgentProposal from './AgentProposal.vue'
import ProposalFormPreview from './ProposalFormPreview.vue'
import { buildFormPreview, buildProposalGraph, propDiffs } from './proposalModel'

const item = (over: Partial<AiProposalItem> = {}): AiProposalItem => ({ id: 'a', type: 'form_field', change: 'new', label: 'Valor', description: '', selected: true, preview: {}, ...over })

describe('revisão B05 a B07', () => {
  it.each(['textfield', 'textarea', 'number', 'currency', 'email', 'phoneNumber', 'checkbox', 'datetime', 'time', 'select', 'radio', 'selectboxes', 'cpf', 'cnpj', 'cep', 'file', 'consent'])('renderiza campo %s sem alterar o schema', type => {
    const version = { catalog: { name: 'Fluxo' }, stages: [{ key: 's', name: 'Pedido', type: 'user_task', position: 0, form: { formKey: 'form' }, outgoing: [] }] } as unknown as Parameters<typeof buildProposalGraph>[0]
    const schemas = { form: { components: [] } }
    const w = mount(ProposalFormPreview, { props: { version, conversation: { id: 'c', status: 'proposal', createdAt: '', updatedAt: '', proposal: { baseRevision: 1, summary: '', items: [item({ preview: { stageKey: 's', field: { key: 'campo', label: 'Campo de exemplo', type, required: false, options: [{ label: 'Normal', value: 'normal' }, { label: 'Urgente', value: 'urgente' }] } } })] } }, schemas, selected: ['a'], focusId: 'a' } })
    expect(w.text()).toContain('Campo de exemplo')
    expect(w.text()).toContain('NOVO')
    if (['select', 'radio', 'selectboxes'].includes(type)) for (const label of ['Normal', 'Urgente']) expect(w.text()).toContain(label)
    expect(schemas.form.components).toEqual([])
  })
  it.each(['group', 'requester', 'requester_manager', 'field', 'decision_table'])('mostra o modo %s e os detalhes recebidos', kind => {
    const w = mount(Details, { props: { item: item({ type: 'assignee', change: 'changed', preview: { after: { kind, name: 'Responsável', fields: [{ key: 'gestor', label: 'Gestor indicado' }], decisionTable: { id: 'regra', name: 'Alçada' }, inputs: [{ columnKey: 'valor', columnLabel: 'Valor da compra', fieldKey: 'total', fieldLabel: 'Total' }], resultGroupMap: [{ result: 'Alto', group: null }], fallbackGroup: { key: 'compras', name: 'Compras' }, excludeRequester: true } } }) } })
    expect(w.text()).toContain('Depois')
    for (const text of ['Gestor indicado', 'Alçada', 'Valor da compra', 'Total', 'Alto → Sem grupo', 'Exclui quem abriu']) expect(w.text()).toContain(text)
    if (kind !== 'group') expect(w.text()).toContain('Contingência: Compras')
  })
  it('mostra propriedades e a tabela da coluna nova sem reescrever os textos', () => {
    const w = mount(Details, { props: { item: item({ preview: { field: { key: 'total', label: 'Total', type: 'currency', required: false, parent: 'itens', parentLabel: 'Itens da compra', options: [{ label: 'Normal', value: 'normal' }], visible: 'Aparece quando Tipo é Normal', calculation: '= Quantidade × Preço', validateText: 'mínimo 3 e máximo 20 caracteres' } } }) } })
    for (const text of ['Itens da compra', 'Normal', 'Aparece quando Tipo é Normal', '= Quantidade × Preço', 'mínimo 3 e máximo 20 caracteres']) expect(w.text()).toContain(text)
  })
  it('antes/depois de opções, validação e regras fica legível', () => {
    const changes = propDiffs(item({ change: 'changed', preview: { changes: ['options', 'validate', 'visible', 'calculation'], before: { options: [{ label: 'Antiga', value: 'old' }], validate: { min: 1 }, visible: 'Aparece quando Urgente', calculation: '= Total' }, after: { options: [{ label: 'Nova', value: 'new' }], validate: { max: 10 }, visible: null, calculation: null } } }))
    expect(changes.map(d => [d.before, d.after])).toEqual([['Antiga', 'Nova'], ['mínimo: 1', 'máximo: 10'], ['Aparece quando Urgente', 'Sem regra'], ['= Total', 'Sem regra']])
  })
  it('impacto fica aberto, tolera kind desconhecido e não inventa impacto para lista vazia', () => {
    const w = mount(Details, { props: { item: item({ change: 'removed', preview: { references: [{ kind: 'futuro', severity: 'warning', where: 'Fluxo', text: 'Regra ficará pendente.' }] } }) } })
    expect(w.get('[aria-label="O que depende disto"]').text()).toContain('Regra ficará pendente.')
    expect(w.text()).not.toContain('futuro')
    const empty = mount(Details, { props: { item: item({ change: 'removed', preview: { references: [] } }) } })
    expect(empty.find('[aria-label="O que depende disto"]').exists()).toBe(false)
  })
  it('a referência não repete o nome do local que o servidor já traz no começo do texto', () => {
    // frase literal do FlowValidator (AiRemovalImpact manda o nome da etapa no início do texto)
    const w = mount(Details, { props: { item: item({ change: 'removed', preview: { references: [
      { kind: 'field_condition', severity: 'warning', where: 'Solicitar homologação', text: '“Solicitar homologação”: a condição do campo “Documentos” usa “Razão social”, que só existe na etapa “Avaliar documentação”.' },
      { kind: 'due_target', severity: 'warning', where: 'Revisar pedido', text: '"Revisar pedido": a ação ao vencer o prazo aponta para esta etapa.' },
      { kind: 'due_target', severity: 'error', where: 'Fluxo', text: '“Fluxo”: fica sem caminho até o fim.' },
      { kind: 'route_condition', severity: 'warning', where: 'Conferir pedido', text: 'O texto não começa com o nome do local.' },
    ] } }) } })
    const impact = w.get('[aria-label="O que depende disto"]').text()
    expect(impact).toContain('Solicitar homologação: a condição do campo “Documentos”')
    expect(impact).not.toContain('“Solicitar homologação”: a condição')
    expect(impact).toContain('Revisar pedido: a ação ao vencer o prazo aponta para esta etapa.')
    expect(impact).not.toContain('"Revisar pedido": a ação')
    expect(impact).toContain('Fluxo: “Fluxo”: fica sem caminho até o fim.') // where "Fluxo" não é omitido
    expect(impact).toContain('Conferir pedido: O texto não começa com o nome do local.') // sem prefixo no texto: nada muda
  })
  it('remoção mantém coluna riscada mesmo antes de carregar o formulário', () => {
    const fields = buildFormPreview([], [item({ change: 'removed', preview: { stageKey: 's', field: { key: 'total', label: 'Total', type: 'currency', required: false, parent: 'itens', parentLabel: 'Itens' } } })], 's', [])
    expect(fields[0]).toMatchObject({ change: 'removed', dimmed: true, parentLabel: 'Itens' })
  })
  it('desenha somente as rotas de reconexão fornecidas pelo servidor', () => {
    const version = { catalog: { name: 'Fluxo' }, stages: [{ key: 'a', name: 'Entrada', type: 'user_task', position: 0, outgoing: [{ target: 'b' }] }, { key: 'b', name: 'Conferência', type: 'user_task', position: 1, outgoing: [{ target: 'c' }] }, { key: 'c', name: 'Fim', type: 'end', position: 2, outgoing: [] }] } as unknown as Parameters<typeof buildProposalGraph>[0]
    const removal = item({ type: 'stage', change: 'removed', preview: { stageKey: 'b', reconnect: [{ fromName: 'Entrada', toName: 'Fim' }] } })
    const g = buildProposalGraph(version, [removal], [], 'a')
    const route = g.input.flows.find(f => f.src === 'a' && f.tgt === 'c')!
    expect(g.flowMarks[route.id]).toBe('new')
    expect(g.dimmed.has(route.id)).toBe(true)
    expect(g.stageMarks.b).toBe('removed')
    expect(buildProposalGraph(version, [{ ...removal, preview: { stageKey: 'b', reconnect: [] } }], [], null).input.flows).toHaveLength(2)
  })
  it('selecionar todas ignora remoções e mantém a marcação individual disponível', async () => {
    const w = mount(AgentProposal, { props: { conversation: { id: 'c', status: 'proposal', createdAt: '', updatedAt: '', proposal: { baseRevision: 1, summary: '', items: [item(), item({ id: 'remove', change: 'removed', selected: false })] } }, selected: [] } })
    await w.get('[aria-label="Selecionar todas as mudanças"]').setValue(true)
    expect(w.emitted('toggle')).toEqual([['a', true]])
    await w.get('#ag-c-remove').setValue(true)
    expect(w.emitted('toggle')?.[1]).toEqual(['remove', true])
    expect(w.get('.ag-bulk-note').text()).toBe('0 de 2 selecionadas. As remoções chegam desmarcadas. Marque cada uma que quer aplicar: nada é removido sem a sua marca.')
    await w.setProps({ selected: ['a', 'remove'] })
    expect(w.find('.ag-bulk-note').exists()).toBe(false)
    await w.setProps({ selected: [] })
    await w.setProps({ selected: ['a'] })
    expect(w.get<HTMLInputElement>('[aria-label="Selecionar todas as mudanças"]').element.indeterminate).toBe(true)
    expect(w.get<HTMLInputElement>('[aria-label="Selecionar todas as mudanças"]').element.checked).toBe(false)
  })
  it('cartão não repete texto do servidor nem exibe o painel completo de atribuição', () => {
    const w = mount(Details, { props: { card: true, item: item({ description: 'Aparece quando Tipo é Normal. = Quantidade × Preço. mínimo 3 e máximo 20 caracteres.', preview: { field: { key: 'v', label: 'Total', type: 'currency', required: false, visible: 'Aparece quando Tipo é Normal', calculation: '= Quantidade × Preço', validateText: 'mínimo 3 e máximo 20 caracteres' } } }) } })
    expect(w.text()).toBe('')
    const assignment = mount(Details, { props: { card: true, item: item({ type: 'assignee', preview: { after: { kind: 'field', name: 'Por campo', fields: [{ key: 'gestor', label: 'Gestor' }] } } }) } })
    expect(assignment.find('[aria-label="Antes e depois de quem executa"]').exists()).toBe(false)
  })
  it('flow_info mostra descrição e ícone antes/depois e a nota do servidor', () => {
    const note = 'A descrição e o ícone ficam no cadastro do fluxo: o Desfazer do editor não os reverte.'
    const w = mount(Details, { props: { item: item({ type: 'flow_info', change: 'changed', label: 'Dados do fluxo', description: 'Preenche a descrição e o ícone do fluxo.', preview: { before: { description: null, icon: null }, after: { description: 'Pedido de compra com aprovação do gestor.', icon: 'clipboard-check' }, note } }) } })
    for (const text of ['Antes', 'Depois', 'vazia', 'padrão', 'Pedido de compra com aprovação do gestor.', 'Checklist', note]) expect(w.text()).toContain(text)
    const onlyIcon = mount(Details, { props: { item: item({ type: 'flow_info', change: 'changed', label: 'Dados do fluxo', preview: { before: { icon: null }, after: { icon: 'truck' } } }) } })
    expect(onlyIcon.text()).not.toContain('Descrição:')
    expect(onlyIcon.text()).toContain('Caminhão')
  })
  it('proposta de fluxo novo agrupa por tipo, conta os itens e revela o restante do grupo', async () => {
    const fi = item({ id: 'fi', type: 'flow_info', change: 'changed', label: 'Dados do fluxo', description: 'Preenche o ícone do fluxo.', preview: { before: { icon: null }, after: { icon: 'truck' }, note: 'Nota do servidor.' } })
    const list = [
      item({ id: 's1', type: 'stage', change: 'new', label: 'Etapa um', preview: { stageKey: 'new:1' } }),
      item({ id: 's2', type: 'stage', change: 'new', label: 'Etapa dois', preview: { stageKey: 'new:2' } }),
      item({ id: 's3', type: 'stage', change: 'new', label: 'Etapa três', preview: { stageKey: 'new:3' } }),
      item({ id: 'r1', type: 'route', change: 'new', label: 'Decisão por valor', preview: {} }),
      item({ id: 'f1', type: 'form_field', change: 'new', label: 'Valor total', preview: { stageKey: 's1', field: { key: 'valor', label: 'Valor total', type: 'currency', required: true } } }),
      fi,
    ]
    const w = mount(AgentProposal, { props: { conversation: { id: 'c', status: 'proposal', origin: 'new_flow', createdAt: '', updatedAt: '', proposal: { baseRevision: 1, summary: '', items: list } }, selected: list.map(i => i.id) } })
    expect(w.text()).toContain('3 etapas · 1 rotas e decisões · 1 campos · 1 dados do fluxo')
    expect(w.text()).toContain('Até 40 mudanças por pedido. Revise por grupo.')
    expect(w.text()).toContain('Etapas (3)')
    expect(w.text()).toContain('Dados do fluxo (1)')
    expect(w.text()).not.toContain('Etapa três')
    expect(w.text()).toContain('Nota do servidor.')
    expect(w.text()).toContain('Caminhão')
    expect(w.findAll('.ag-chg .go').some(b => (b.attributes('aria-label') ?? '').includes('Dados do fluxo'))).toBe(false)
    const more = w.findAll('button').find(b => b.text().includes('Mostrar mais 1'))!
    await more.trigger('click')
    expect(w.text()).toContain('Etapa três')
    expect(w.findAll('button').some(b => b.text().includes('Mostrar menos'))).toBe(true)
  })
  it('a nota de remoções some quando a remoção já vem marcada (fluxo novo)', () => {
    const w = mount(AgentProposal, { props: { conversation: { id: 'c', status: 'proposal', origin: 'new_flow', createdAt: '', updatedAt: '', proposal: { baseRevision: 1, summary: '', items: [item({ id: 'r', type: 'route', change: 'removed', label: 'Rota antiga', preview: {} })] } }, selected: ['r'] } })
    expect(w.find('.ag-bulk-note').exists()).toBe(false)
    expect(w.text()).toContain('1 selecionada')
  })
  it('painel destaca contingência e resultado sem grupo; impacto de erro tem caixa própria', () => {
    const w = mount(Details, { props: { item: item({ type: 'assignee', preview: { after: { kind: 'decision_table', name: 'Regra', fallbackGroup: null, resultGroupMap: [{ result: 'Alto', group: null }] } } }) } })
    expect(w.findAll('.missing').map(el => el.text())).toEqual(['Sem grupo', 'Contingência: não escolhida'])
    const error = mount(Details, { props: { item: item({ change: 'removed', preview: { references: [{ kind: 'validation', severity: 'error', where: 'Fluxo', text: 'Exemplo interceptado de erro' }] } }) } })
    expect(error.get('.impact li.error').text()).toContain('Erro')
    expect(error.find('.pi-times-circle').exists()).toBe(true)
  })
})
