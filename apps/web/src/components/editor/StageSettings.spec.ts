import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import type { Stage, UserFieldInfo } from '@/api/types'
import StageSettings from './StageSettings.vue'

vi.mock('@/stores/session', () => ({
  useSession: () => ({
    meta: {
      groups: [{ key: 'PONTO_GESTOR', name: 'Gestor — Ponto' }],
      serviceOperations: [
        { key: 'ax:antes', label: 'Integração anterior', inputs: ['pedido'], outputs: [], active: true },
        { key: 'ax:depois', label: 'Integração seguinte', inputs: ['numero'], outputs: [], active: true },
      ],
      endResults: [],
    },
    groupName: (k: string | null | undefined) => (k === 'PONTO_GESTOR' ? 'Gestor — Ponto' : k ?? '—'),
  }),
}))

const stage = (config: Record<string, unknown> = {}): Stage => ({
  id: 's1', key: 'aprovar', elementId: 'aprovar', name: 'Aprovar', type: 'user_task', lane: 'PONTO_GESTOR', position: 1, description: null,
  config, form: null, incomingCount: 1, outgoing: [],
})
const userFields: UserFieldInfo[] = [
  { key: 'gestorImediatoId', label: 'Matrícula → Gestor', stages: ['abrir'] },
  { key: 'gestorSubstitutoId', label: 'Substituto → Colaborador', stages: ['abrir'] },
]

function render(config: Record<string, unknown> = {}, props: Record<string, unknown> = {}) {
  return mount(StageSettings, {
    props: { stage: stage(config), stages: [], fields: [], userFields, editable: true, isOpening: false, ...props },
    global: { stubs: { MultiSelect: true, RoutingEditor: true, StageNotification: true } },
  })
}
const lastConfig = (w: ReturnType<typeof render>) => (w.emitted('update')!.at(-1)![0] as { config: Record<string, any> }).config

describe('Quem executa?', () => {
  it('oferece os quatro modos e mantém a raia como grupo no modo grupo', () => {
    const wrapper = render()

    expect(wrapper.findAll('#st-who option').map((o) => o.text())).toEqual(['Grupo', 'Campo do formulário', 'Solicitante', 'Gestor do solicitante', 'Resultado de uma regra de decisão'])
    expect(wrapper.find('label[for="st-lane"]').text()).toContain('Grupo responsável')
    expect(wrapper.find('#st-who-fallback').exists()).toBe(false)
  })


  it('modo regra de decisão (N13) pede regra, mapeamento de entradas e de grupos', async () => {
    const wrapper = render()
    await wrapper.find('#st-who').setValue('decision_table')

    expect(lastConfig(wrapper).assignment).toMatchObject({ mode: 'decision_table', fallbackGroup: 'PONTO_GESTOR' })
    expect(wrapper.find('#st-decision-table').exists()).toBe(true)
  })

  it('fora do modo grupo separa a raia e pede o grupo de contingência', async () => {
    const wrapper = render()
    await wrapper.find('#st-who').setValue('field')

    expect(lastConfig(wrapper).assignment).toEqual({ mode: 'field', fallbackGroup: 'PONTO_GESTOR' })
    expect(wrapper.find('label[for="st-lane"]').text()).toContain('Raia no diagrama')
    expect(wrapper.find('#st-who-fallback').exists()).toBe(true)
  })

  it('o modo solicitante não tem a opção de excluir o solicitante', async () => {
    const wrapper = render()
    await wrapper.find('#st-who').setValue('requester')

    expect(wrapper.find('.who-check').exists()).toBe(false)
  })

  it('ordena os campos e preserva o que não tem controle na tela', async () => {
    const rule = { mode: 'field', fields: ['gestorImediatoId', 'gestorSubstitutoId'], fallbackGroup: 'PONTO_GESTOR', excludeFields: ['colaboradorUserId'], requiredUnless: { solicitanteGestor: 'sim' } }
    const wrapper = render({ assignment: rule })

    await wrapper.findAll('button[aria-label="Subir"]')[1].trigger('click')

    expect(lastConfig(wrapper).assignment).toEqual({ ...rule, fields: ['gestorSubstitutoId', 'gestorImediatoId'] })
  })

  it('adiciona só campos ainda não usados', async () => {
    const wrapper = render({ assignment: { mode: 'field', fields: ['gestorImediatoId'] } })

    expect(wrapper.findAll('#st-who-field option').map((o) => o.attributes('value'))).toEqual(['', 'gestorSubstitutoId'])
    await wrapper.find('#st-who-field').setValue('gestorSubstitutoId')
    expect(lastConfig(wrapper).assignment.fields).toEqual(['gestorImediatoId', 'gestorSubstitutoId'])
  })

  it('sem referência de usuário, explica como criar uma', () => {
    const wrapper = render({ assignment: { mode: 'field' } }, { userFields: [] })

    expect(wrapper.find('#st-who-field').attributes('disabled')).toBeDefined()
    expect(wrapper.find('.who-empty').text()).toContain('ainda não tem campo que identifique um usuário')
  })

  it('com referências disponíveis, não mostra o aviso', () => {
    expect(render({ assignment: { mode: 'field' } }).find('.who-empty').exists()).toBe(false)
  })

  it('voltar ao modo grupo remove a regra', async () => {
    const wrapper = render({ assignment: { mode: 'requester', fallbackGroup: 'PONTO_GESTOR' } })
    await wrapper.find('#st-who').setValue('group')

    expect(lastConfig(wrapper).assignment).toBeNull()
  })

  it('a etapa de abertura fica no modo grupo', () => {
    expect(render({}, { isOpening: true }).find('#st-who').attributes('disabled')).toBeDefined()
  })
})

describe('Prazo (M14)', () => {
  it('envia valor e unidade juntos, num único PATCH e sem slaDays', async () => {
    const wrapper = render()
    await wrapper.find('#st-sla').setValue('2')

    expect(wrapper.emitted('update')).toHaveLength(1)
    expect(lastConfig(wrapper)).toMatchObject({ slaValue: 2, slaUnit: 'days' })
    expect('slaDays' in lastConfig(wrapper)).toBe(false)
  })

  it('trocar a unidade reenvia o valor com a unidade nova e descarta o legado slaDays', async () => {
    const wrapper = render({ slaDays: 2 })
    await wrapper.find('#st-sla-unit').setValue('hours')

    expect(wrapper.emitted('update')).toHaveLength(1)
    expect(lastConfig(wrapper)).toMatchObject({ slaValue: 2, slaUnit: 'hours' })
    expect('slaDays' in lastConfig(wrapper)).toBe(false)
  })

  it('apagar o valor tira a chave slaValue, que a API recusaria nula', async () => {
    const wrapper = render({ slaValue: 3, slaUnit: 'days' })
    await wrapper.find('#st-sla').setValue('')

    expect('slaValue' in lastConfig(wrapper)).toBe(false)
  })
})

describe('Ações do executor', () => {
  const passBox = (w: ReturnType<typeof render>) => w.findAll('.o4-chk').find((l) => l.text().includes('O responsável pode passar a tarefa'))!

  it('liga e desliga "O responsável pode passar a tarefa" (M13); desligado remove a chave', async () => {
    const wrapper = render()
    await passBox(wrapper).find('input').setValue(true)
    expect(lastConfig(wrapper).allowPass).toBe(true)

    await passBox(wrapper).find('input').setValue(false)
    expect('allowPass' in JSON.parse(JSON.stringify(lastConfig(wrapper)))).toBe(false)
  })

  describe('Grupos da aba Configuração', () => {
    it('separa ações, visibilidade, notificação e formulário sem alterar os controles', () => {
      const wrapper = render()
      expect(wrapper.find('[data-config-section="actions"] h3').text()).toBe('Ações do executor')
      expect(wrapper.find('[data-config-section="visibility"]').exists()).toBe(true)
      expect(wrapper.find('[data-config-section="notifications"] h3').text()).toBe('Notificar ao concluir')
      expect(wrapper.find('[data-config-section="form"] h3').text()).toBe('Formulário associado')
    })

    it('usa tratamentos visuais distintos por seção sem cores fixas', () => {
      const wrapper = render()
      expect(wrapper.find('[data-config-section="actions"].settings-section-actions').exists()).toBe(true)
      expect(wrapper.find('[data-config-section="visibility"].settings-section-visibility').exists()).toBe(true)
      expect(wrapper.find('[data-config-section="notifications"].settings-section-notifications').exists()).toBe(true)
      expect(wrapper.find('[data-config-section="form"].settings-section-form').exists()).toBe(true)
    })
  })

  it('liga "Permite devolver à etapa anterior" (M09), acima da de passar; desligado remove a chave', async () => {
    const wrapper = render()
    const boxes = wrapper.findAll('.o4-chk')
    expect(boxes.map((b) => b.find('b').text())).toEqual(['Tarefa de sistema', 'Permite devolver à etapa anterior', 'O responsável pode passar a tarefa', 'Aprovação simples novo'])

    await boxes[1]!.find('input').setValue(true)
    expect(lastConfig(wrapper).allowReturn).toBe(true)
    await boxes[1]!.find('input').setValue(false)
    expect('allowReturn' in JSON.parse(JSON.stringify(lastConfig(wrapper)))).toBe(false)
  })

  it('exige opção explícita para concluir pela API e permite remover a autorização', async () => {
    const wrapper = render()
    const input = wrapper.findAll('.o4-chk').find(l => l.text().includes('Tarefa de sistema'))!.get('input')
    expect(input.element.checked).toBe(false)
    await input.setValue(true)
    expect(lastConfig(wrapper).systemTask).toBe(true)
    await input.setValue(false)
    expect(lastConfig(wrapper).systemTask).toBeUndefined()
  })

  it('liga "Aprovação simples" (M12); desligado remove a chave', async () => {
    const wrapper = render()
    const box = wrapper.findAll('.o4-chk').find((l) => l.text().includes('Aprovação simples'))!
    await box.find('input').setValue(true)
    expect(lastConfig(wrapper).simpleApproval).toBe(true)
    await box.find('input').setValue(false)
    expect('simpleApproval' in JSON.parse(JSON.stringify(lastConfig(wrapper)))).toBe(false)
  })

  it('fica desabilitada quando o responsável é definido por regra', () => {
    const box = passBox(render({ assignment: { mode: 'requester_manager', fallbackGroup: 'PONTO_GESTOR' } }))

    expect(box.find('input').attributes('disabled')).toBeDefined()
    expect(box.text()).toContain('Indisponível quando o responsável é definido por regra')
  })

  it('não aparece na etapa de abertura', () => {
    expect(render({}, { isOpening: true }).find('.o4-exec').exists()).toBe(false)
  })
})

describe('Decisão por regra (N13)', () => {
  const gateway = (config: Record<string, unknown> = {}): Stage => ({ ...stage(config), key: 'exige_diretoria', type: 'exclusive_gateway' })

  it('o gateway oferece "pelo resultado de uma regra" e grava config.decision', async () => {
    const wrapper = render({}, { stage: gateway() })
    expect(wrapper.find('#st-gw-mode').exists()).toBe(true)
    expect(wrapper.find('#st-who').exists()).toBe(false)

    await wrapper.find('#st-gw-mode').setValue('decision_table')
    expect(lastConfig(wrapper).decision).toEqual({ mode: 'decision_table', decisionTableId: '', inputs: {} })
    expect(wrapper.find('#st-gw-table').exists()).toBe(true)

  })

  it('voltar para "condições dos caminhos" remove config.decision', async () => {
    const wrapper = render({ decision: { mode: 'decision_table', decisionTableId: 't1', inputs: {} } }, { stage: gateway({ decision: { mode: 'decision_table', decisionTableId: 't1', inputs: {} } }) })
    await wrapper.find('#st-gw-mode').setValue('conditions')
    expect(lastConfig(wrapper).decision).toBeNull()
  })
})

describe('Aprovação múltipla (N11)', () => {
  const multi = { multiApproval: { approvers: { source: 'group', group: 'PONTO_GESTOR' }, mode: 'parallel', rule: { type: 'majority' } } }

  it('mostra a configuração da aprovação e esconde "Quem executa?" e as ações do executor', () => {
    const wrapper = render(multi)
    expect(wrapper.find('#st-type').element).toHaveProperty('value', 'Aprovação múltipla')
    expect(wrapper.text()).toContain('Quem aprova')
    expect(wrapper.text()).toContain('Quando está decidido')
    expect(wrapper.find('#st-who').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Permite devolver à etapa anterior')
    expect(wrapper.find('label[for="st-lane"]').text()).toContain('Raia no diagrama')
  })

  it('etapa comum não mostra a configuração da aprovação', () => {
    const wrapper = render()
    expect(wrapper.text()).not.toContain('Quem aprova')
  })
})

describe('Chamar fluxo (N12)', () => {
  const call = (config: Record<string, unknown> = {}): Stage => ({ ...stage({ operation: null, callFlow: { flowKey: null, version: null, wait: true, inputs: [], outputs: [], ...config } }), key: 'chamar', type: 'service_task' })

  it('mostra a configuração do fluxo chamado, trava o tipo e não oferece operação de integração', () => {
    const wrapper = render({}, { stage: call() })
    expect(wrapper.find('#st-type').element).toHaveProperty('value', 'Chamar fluxo')
    expect(wrapper.find('#cf-flow').exists()).toBe(true)
    expect(wrapper.text()).toContain('Depois de chamar')
    expect(wrapper.text()).not.toContain('Operação')
  })
})

describe('Operação da integração', () => {
  const integration = (config: Record<string, unknown> = {}): Stage => ({ ...stage(config), key: 'integrar', type: 'service_task' })

  it('remove o de/para antigo ao trocar a operação', async () => {
    const wrapper = render({ operation: 'ax:antes', inputMap: { pedido: 'numeroSolicitacao' } }, { stage: integration({ operation: 'ax:antes', inputMap: { pedido: 'numeroSolicitacao' } }) })

    await wrapper.find('#st-op').setValue('ax:depois')

    expect(lastConfig(wrapper)).toEqual({ operation: 'ax:depois' })
  })

  it('preserva o de/para quando a operação não muda', async () => {
    const inputMap = { pedido: 'numeroSolicitacao' }
    const wrapper = render({ operation: 'ax:antes', inputMap }, { stage: integration({ operation: 'ax:antes', inputMap }) })

    await wrapper.find('#st-op').setValue('ax:antes')

    expect(lastConfig(wrapper)).toEqual({ operation: 'ax:antes', inputMap })
  })
})

describe('Visibilidade da etapa (ADR-0029)', () => {
  const visible = (w: ReturnType<typeof render>) => w.find('[data-test="stage-visibility"]').exists()

  it('aparece em tarefa humana, em integração e em chamada de fluxo, e não na abertura nem em timer, decisão ou fim', () => {
    expect(visible(render())).toBe(true)
    expect(visible(render({}, { stage: { ...stage({ operation: null }), key: 'integrar', type: 'service_task' } }))).toBe(true)
    expect(visible(render({}, { stage: { ...stage({ operation: null, callFlow: { flowKey: null, version: null, wait: true, inputs: [], outputs: [] } }), key: 'chamar', type: 'service_task' } }))).toBe(true)
    expect(visible(render({}, { isOpening: true }))).toBe(false)
    for (const type of ['timer', 'end', 'exclusive_gateway', 'start'] as const) {
      expect(visible(render({}, { stage: { ...stage(), key: 'x', type } }))).toBe(false)
    }
  })

  it('o padrão é "Todos": sem chave na configuração e nada enviado', () => {
    const wrapper = render()

    expect(wrapper.find('button[data-mode="all"]').attributes('aria-checked')).toBe('true')
    expect(wrapper.emitted('update')).toBeUndefined()
  })

  it('escolher usuário/grupo grava config.visibility junto do resto da configuração', async () => {
    const wrapper = render({ allowReturn: true })
    await wrapper.find('button[data-mode="people"]').trigger('click')

    expect(lastConfig(wrapper)).toEqual({ allowReturn: true, visibility: { show: true, by: 'people', users: [], groups: [] } })
  })

  it('"Todos" tira a chave em vez de gravar um valor', async () => {
    const wrapper = render({ allowReturn: true, visibility: { show: false, by: 'people', users: [], groups: ['PONTO_GESTOR'] } })
    expect(wrapper.find('button[data-mode="people"]').attributes('aria-checked')).toBe('true')

    await wrapper.find('button[data-mode="all"]').trigger('click')

    expect(lastConfig(wrapper)).toEqual({ allowReturn: true })
    expect('visibility' in lastConfig(wrapper)).toBe(false)
  })

  it('Ocultar quando preserva o restante da regra', async () => {
    const wrapper = render({ visibility: { show: true, by: 'people', users: [], groups: ['PONTO_GESTOR'] } })
    await wrapper.find('button[data-show="false"]').trigger('click')

    expect(lastConfig(wrapper).visibility).toEqual({ show: false, by: 'people', users: [], groups: ['PONTO_GESTOR'] })
  })

  it('em versão publicada (somente leitura) mostra a regra sem poder mudá-la', async () => {
    const wrapper = render({ visibility: { show: true, by: 'people', users: [], groups: ['PONTO_GESTOR'] } }, { editable: false })

    expect(wrapper.find('button[data-mode="people"]').attributes('aria-checked')).toBe('true')
    await wrapper.find('button[data-mode="all"]').trigger('click')
    expect(wrapper.emitted('update')).toBeUndefined()
  })
})
