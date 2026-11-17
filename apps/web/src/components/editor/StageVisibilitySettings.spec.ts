import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import { api } from '@/api/http'
import type { FieldInfo, StageVisibility } from '@/api/types'
import StageVisibilitySettings from './StageVisibilitySettings.vue'

vi.mock('@/api/http', () => ({ api: vi.fn() }))
const apiMock = vi.mocked(api)

const MultiSelectStub = defineComponent({ name: 'MultiSelect', props: ['modelValue'], emits: ['update:modelValue'], template: '<div class="ms" />' })

const fields: FieldInfo[] = [
  { key: 'valor', label: 'Valor', type: 'number', values: [], stages: ['abrir'] },
  { key: 'tipo', label: 'Tipo', type: 'select', values: [{ value: 'a', label: 'A' }], stages: ['abrir'] },
  { key: 'anexo', label: 'Anexo', type: 'file', values: [], stages: ['abrir'] },
]
const groups = [{ key: 'CQ', name: 'Qualidade' }, { key: 'GEF', name: 'Fornecedores' }]
const ana = { type: 'user' as const, id: 'u-ana', name: 'Ana Souza', area: 'TI', active: true }

function render(visibility?: StageVisibility | null, props: Record<string, unknown> = {}) {
  return mount(StageVisibilitySettings, {
    props: { visibility, stageKey: 'analisar', stageName: 'Análise', fields, groups, editable: true, ...props },
    global: { stubs: { MultiSelect: MultiSelectStub } },
  })
}
const updates = (w: ReturnType<typeof render>) => (w.emitted('update') ?? []).map((e) => e[0])
const last = (w: ReturnType<typeof render>) => updates(w).at(-1)
const mode = (w: ReturnType<typeof render>, value: string) => w.find(`button[data-mode="${value}"]`)

beforeEach(() => {
  vi.useFakeTimers()
  apiMock.mockReset()
  apiMock.mockResolvedValue({ data: [] })
})
afterEach(() => vi.useRealTimers())

describe('Visibilidade da etapa: padrão e modos', () => {
  it('abre em "Todos", sem Mostrar/Ocultar e sem enviar nada', () => {
    const wrapper = render()

    expect(wrapper.find('label').text()).toBe('Visibilidade da etapa')
    expect(wrapper.findAll('[role="radiogroup"]')[0].findAll('button').map((b) => b.text())).toEqual(['Todos', 'Usuário/grupo', 'Campo do formulário'])
    expect(mode(wrapper, 'all').attributes('aria-checked')).toBe('true')
    expect(wrapper.find('button[data-show]').exists()).toBe(false)
    expect(updates(wrapper)).toEqual([])
  })

  it('escolher "Usuário/grupo" cria a regra vazia (rascunho) e mostra o aviso de alvo', async () => {
    const wrapper = render()
    await mode(wrapper, 'people').trigger('click')

    expect(last(wrapper)).toEqual({ show: true, by: 'people', users: [], groups: [] })
    expect(wrapper.find('button[data-show="true"]').attributes('aria-checked')).toBe('true')
    expect(wrapper.text()).toContain('Escolha ao menos um grupo ou usuário')
  })

  it('escolher "Campo do formulário" cria a regra sem condições e mostra o painel', async () => {
    const wrapper = render()
    await mode(wrapper, 'field').trigger('click')

    expect(last(wrapper)).toEqual({ show: true, by: 'field', conjunction: 'all', conditions: [] })
    expect(wrapper.find('.tm-cond').exists()).toBe(true)
    expect(wrapper.find('.cx-h').exists()).toBe(false) // sem o título do campo: a seção já tem o dela
    expect(wrapper.find('.cx-seg-group').exists()).toBe(false) // o Mostrar/Ocultar é um só, o da seção
    expect(updates(wrapper)).toHaveLength(1) // o painel publica ao abrir, mas nada mudou
  })

  it('Ocultar quando e "Todos" (tira a regra)', async () => {
    const wrapper = render({ show: true, by: 'people', users: [], groups: ['CQ'] })
    await wrapper.find('button[data-show="false"]').trigger('click')
    expect(last(wrapper)).toEqual({ show: false, by: 'people', users: [], groups: ['CQ'] })
    expect(wrapper.find('button[data-show="false"]').attributes('aria-checked')).toBe('true')

    await mode(wrapper, 'all').trigger('click')
    expect(last(wrapper)).toBeNull()
    expect(wrapper.find('button[data-show]').exists()).toBe(false)
  })

  it('o Mostrar/Ocultar escolhido acompanha a troca de modo', async () => {
    const wrapper = render({ show: false, by: 'people', users: [], groups: ['CQ'] })
    await mode(wrapper, 'field').trigger('click')

    expect(last(wrapper)).toMatchObject({ show: false, by: 'field' })
  })

  it('setas movem a escolha nos dois controles', async () => {
    const wrapper = render()
    await mode(wrapper, 'all').trigger('keydown', { key: 'ArrowRight' })
    expect(last(wrapper)).toMatchObject({ by: 'people' })

    await wrapper.find('button[data-show="true"]').trigger('keydown', { key: 'ArrowRight' })
    expect(last(wrapper)).toMatchObject({ show: false })
  })

  it('somente leitura: nada muda e os botões ficam desabilitados', async () => {
    const wrapper = render({ show: true, by: 'people', users: [], groups: ['CQ'] }, { editable: false })

    expect(wrapper.findAll('button[data-mode]').every((b) => b.attributes('disabled') !== undefined)).toBe(true)
    await mode(wrapper, 'field').trigger('click')
    expect(updates(wrapper)).toEqual([])
    expect(wrapper.find('input[type="search"]').exists()).toBe(false)
  })
})

describe('Visibilidade da etapa: usuário/grupo', () => {
  it('grupos pelo seletor, com limite de 20', async () => {
    const wrapper = render({ show: true, by: 'people', users: [], groups: [] })
    const select = wrapper.findComponent(MultiSelectStub)

    expect(select.props('modelValue')).toEqual([])
    select.vm.$emit('update:modelValue', ['CQ', 'GEF'])
    await wrapper.vm.$nextTick()

    expect(last(wrapper)).toEqual({ show: true, by: 'people', users: [], groups: ['CQ', 'GEF'] })
    expect(wrapper.text()).toContain('Visível só para 2 grupos.')
  })

  it('busca usuário pelo nome, adiciona e remove', async () => {
    apiMock.mockResolvedValue({ data: [{ type: 'group', id: 'CQ', name: 'Qualidade', area: null, active: true }, ana] })
    const wrapper = render({ show: true, by: 'people', users: [], groups: [] })

    await wrapper.find('input[type="search"]').setValue('an')
    vi.advanceTimersByTime(300)
    await flushPromises()

    expect(apiMock).toHaveBeenCalledWith('/directory/people', { query: { q: 'an' } })
    const options = wrapper.findAll('[data-test="visibility-results"] button')
    expect(options.map((o) => o.text())).toEqual(['Ana Souza · TI']) // grupos não entram na lista de usuários

    await options[0].trigger('click')
    expect(last(wrapper)).toEqual({ show: true, by: 'people', users: ['u-ana'], groups: [] })
    expect(wrapper.find('[data-test="visibility-users"]').text()).toContain('Ana Souza')
    expect(wrapper.text()).toContain('Visível só para 1 usuário.')

    await wrapper.find('button[aria-label="Remover Ana Souza"]').trigger('click')
    expect(last(wrapper)).toEqual({ show: true, by: 'people', users: [], groups: [] })
  })

  it('não busca com menos de 2 letras e avisa quando ninguém é achado ou a busca falha', async () => {
    const wrapper = render({ show: true, by: 'people', users: [], groups: [] })
    await wrapper.find('input[type="search"]').setValue('a')
    vi.advanceTimersByTime(300)
    await flushPromises()
    expect(apiMock).not.toHaveBeenCalled()

    await wrapper.find('input[type="search"]').setValue('zz')
    vi.advanceTimersByTime(300)
    await flushPromises()
    expect(wrapper.text()).toContain('Nenhum usuário ativo encontrado.')

    apiMock.mockRejectedValueOnce(new Error('falhou'))
    await wrapper.find('input[type="search"]').setValue('zzz')
    vi.advanceTimersByTime(300)
    await flushPromises()
    expect(wrapper.text()).toContain('Não foi possível buscar agora.')
  })

  it('resolve os nomes dos usuários gravados e marca o inativo', async () => {
    apiMock.mockResolvedValue({ data: [{ ...ana, active: false }] })
    const wrapper = render({ show: false, by: 'people', users: ['u-ana', 'u-fora'], groups: [] })
    await flushPromises()

    expect(apiMock).toHaveBeenCalledWith('/directory/people', { query: { ids: 'u-ana,u-fora' } })
    const items = wrapper.findAll('[data-test="visibility-users"] li')
    expect(items[0].text()).toContain('Ana Souza · inativo')
    expect(items[1].text()).toContain('Usuário não encontrado')
    expect(wrapper.text()).toContain('Oculta para 2 usuários; os demais veem.')
  })

  it('mostra a explicação de quem sempre vê a etapa', async () => {
    const wrapper = render({ show: true, by: 'people', users: [], groups: ['CQ'] })

    expect(wrapper.text()).toContain('Só quem está na lista vê a etapa.')
    expect(wrapper.text()).toContain('Quem executa a etapa, administradores e auditores sempre a veem')
    await wrapper.find('button[data-show="false"]').trigger('click')
    expect(wrapper.text()).toContain('Todos veem a etapa, menos quem está na lista.')
  })
})

describe('Visibilidade da etapa: campo do formulário', () => {
  const rule: StageVisibility = { show: true, by: 'field', conjunction: 'all', conditions: [{ component: 'valor', operator: 'greaterThan', value: 100 }] }

  it('só lista campos que o servidor compara (sem arquivo) e não envia nada ao abrir', () => {
    const wrapper = render(rule)

    const options = wrapper.findAll('select[data-part="component"] option').map((o) => o.text())
    expect(options).toEqual(['Valor', 'Tipo'])
    vi.advanceTimersByTime(2000)
    expect(updates(wrapper)).toEqual([])
  })

  it('digitar espera 700 ms e envia o valor como número', async () => {
    const wrapper = render(rule)
    await wrapper.find('input[data-part="value"]').setValue('250')

    vi.advanceTimersByTime(600)
    expect(updates(wrapper)).toEqual([])
    vi.advanceTimersByTime(100)
    expect(last(wrapper)).toEqual({ show: true, by: 'field', conjunction: 'all', conditions: [{ component: 'valor', operator: 'greaterThan', value: 250 }] })
    expect(updates(wrapper)).toHaveLength(1)
  })

  it('com erro de preenchimento nada é enviado e o aviso explica', async () => {
    const wrapper = render(rule)
    await wrapper.find('input[data-part="value"]').setValue('')
    vi.advanceTimersByTime(2000)

    expect(updates(wrapper)).toEqual([])
    expect(wrapper.text()).toContain('a visibilidade não é salva e a etapa continua como estava')
  })

  it('"+ condição" e o conector "qualquer uma" entram na regra', async () => {
    const wrapper = render({ show: true, by: 'field', conjunction: 'all', conditions: [] })
    await wrapper.find('button.cx-link').trigger('click')
    vi.advanceTimersByTime(700)
    expect(updates(wrapper)).toEqual([]) // a linha nova ainda não tem valor: com erro de preenchimento, nada é enviado

    await wrapper.find('input[data-part="value"]').setValue('300')
    vi.advanceTimersByTime(700)
    expect(last(wrapper)).toEqual({ show: true, by: 'field', conjunction: 'all', conditions: [{ component: 'valor', operator: 'isEqual', value: 300 }] })

    const second = render(rule)
    await second.find('select.cx-pick').setValue('any')
    vi.advanceTimersByTime(700)
    expect(last(second)).toMatchObject({ conjunction: 'any' })
  })

  it('a resposta do servidor no meio da digitação não desfaz o que a pessoa digitou', async () => {
    const wrapper = render(rule)
    await wrapper.find('input[data-part="value"]').setValue('250')
    await wrapper.setProps({ visibility: rule }) // eco antigo do servidor, antes de o envio sair

    expect((wrapper.find('input[data-part="value"]').element as HTMLInputElement).value).toBe('250')
    vi.advanceTimersByTime(700)
    expect(last(wrapper)).toMatchObject({ conditions: [{ value: 250 }] })
  })

  it('sem campos de formulário avisa e não mostra o painel', () => {
    const wrapper = render({ show: true, by: 'field', conjunction: 'all', conditions: [] }, { fields: [fields[2]] })

    expect(wrapper.text()).toContain('Este fluxo ainda não tem campos de formulário para comparar')
    expect(wrapper.find('.tm-cond').exists()).toBe(false)
  })

  it('a frase-resumo cita a etapa', () => {
    const wrapper = render(rule)

    expect(wrapper.find('.cx-sum').text()).toBe('Mostrar a etapa "Análise" quando Valor é maior que 100.')
  })
})

describe('Visibilidade da etapa: outra etapa no mesmo painel', () => {
  it('descarta o envio que esperava e passa a mostrar a regra da nova etapa', async () => {
    const rule: StageVisibility = { show: true, by: 'field', conjunction: 'all', conditions: [{ component: 'valor', operator: 'greaterThan', value: 100 }] }
    const wrapper = render(rule)
    await wrapper.find('input[data-part="value"]').setValue('250')

    await wrapper.setProps({ stageKey: 'concluir', stageName: 'Concluir', visibility: { show: false, by: 'people', users: [], groups: ['CQ'] } })
    vi.advanceTimersByTime(2000)

    expect(updates(wrapper)).toEqual([])
    expect(mode(wrapper, 'people').attributes('aria-checked')).toBe('true')
    expect(wrapper.find('button[data-show="false"]').attributes('aria-checked')).toBe('true')
  })
})
