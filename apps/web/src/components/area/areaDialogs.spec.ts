import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import { api, ApiError } from '@/api/http'
import { classifyAreaError, flowsLabel, flowStates } from './areaApi'
import DeleteAreaDialog from './DeleteAreaDialog.vue'
import ManageAreasDialog from './ManageAreasDialog.vue'
import RenameAreaDialog from './RenameAreaDialog.vue'
import { useAreaAdmin } from './useAreaAdmin'

const notify = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }))
vi.mock('@/composables/notify', () => ({ useNotify: () => notify }))
const refreshMeta = vi.hoisted(() => vi.fn())
const session = reactive({ meta: { categories: ['Qualidade', 'Compras', 'Operações', 'Outros'] }, can: (p: string) => p === 'settingsManage', refreshMeta })
vi.mock('@/stores/session', () => ({ useSession: () => session }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const Dialog = { props: ['visible', 'closable', 'closeOnEscape'], template: '<div v-if="visible"><slot name="header" /><slot /><slot name="footer" /></div>' }
const mountOpts = { global: { stubs: { Dialog } } }
const flow = (key: string, name: string, over = {}) => ({ key, name, published: { version: 1 }, draft: null, building: false, archived: false, ...over })
const FOUR = [
  flow('irr', 'Item Reprovado no Recebimento', { draft: { version: 2 } }),
  flow('demo', 'Demonstração — Testar rascunho'),
  flow('cal', 'Calibração de instrumentos', { published: null, building: true }),
  flow('emb', 'Inspeção de embalagens', { archived: true }),
]
const problem = (status: number, extra: Record<string, unknown> = {}) => new ApiError({ title: 'Erro', status, detail: String(extra.detail ?? 'Falhou'), ...extra } as never)

beforeEach(() => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  session.meta.categories = ['Qualidade', 'Compras', 'Operações', 'Outros']
  document.body.innerHTML = ''
})
afterEach(() => { document.body.innerHTML = '' })

describe('áreas: classificação de erros e textos', () => {
  it('409 area_changed vira conflito com contagem e fluxos; 422 vira regra; o resto é falha', () => {
    const c = classifyAreaError(problem(409, { code: 'area_changed', counts: { total: 5 }, flows: [flow('a', 'A')] }))
    expect(c).toMatchObject({ kind: 'conflict', counts: { total: 5 } })
    expect(classifyAreaError(problem(422, { code: 'area_last', detail: 'Mantenha ao menos uma área.' }))).toMatchObject({ kind: 'rejected', code: 'area_last', message: 'Mantenha ao menos uma área.' })
    expect(classifyAreaError(problem(500, { correlationId: 'abc-1' }))).toMatchObject({ kind: 'failed', correlationId: 'abc-1' })
    expect(classifyAreaError(new Error('rede'))).toMatchObject({ kind: 'failed', message: 'rede' })
  })
  it('rótulos de contagem e de estado', () => {
    expect([flowsLabel(0), flowsLabel(1), flowsLabel(4)]).toEqual(['sem fluxos', '1 fluxo', '4 fluxos'])
    expect(flowStates(FOUR[0]).map((s) => s.label)).toEqual(['● Publicado v1', 'rascunho v2 aberto'])
    expect(flowStates(FOUR[2])).toEqual([{ label: 'Em construção', tone: 'amber', note: 'nunca publicado' }])
    expect(flowStates(FOUR[3]).map((s) => s.label)).toEqual(['Arquivado'])
  })
})

describe('Excluir a área', () => {
  async function open(flows = FOUR, area = 'Qualidade') {
    vi.mocked(api).mockResolvedValueOnce({ data: flows, counts: { total: flows.length }, snapshot: 'initial' } as never)
    const w = mount(DeleteAreaDialog, { ...mountOpts, props: { area, visible: true } })
    await flushPromises()
    return w
  }
  const confirm = (w: Awaited<ReturnType<typeof open>>) => w.find('[data-testid="area-confirm"]')

  it('sem fluxos: texto curto, sem seletor e botão "Excluir área" habilitado; envia destino nulo', async () => {
    const w = await open([])
    expect(w.text()).toContain('Excluir a área Qualidade?')
    expect(w.text()).toContain('Não há fluxos nesta área.')
    expect(w.text()).toContain('A área é só um rótulo do catálogo. Excluir não muda quem vê ou executa nada.')
    expect(w.find('select').exists()).toBe(false)
    expect(confirm(w).text()).toBe('Excluir área')
    vi.mocked(api).mockResolvedValueOnce({ moved: 0, destination: null } as never)
    await confirm(w).trigger('click')
    await flushPromises()
    expect(api).toHaveBeenLastCalledWith('/admin/catalog/areas/Qualidade', { method: 'DELETE', body: { destination: null, snapshot: 'initial' } })
    expect(w.emitted('done')?.[0]?.[0]).toMatchObject({ area: 'Qualidade', moved: 0 })
  })

  it('com fluxos: lista os estados, o botão fica desabilitado até escolher o destino e o seletor não oferece a própria área', async () => {
    const w = await open()
    expect(w.text()).toContain('Esta área tem 4 fluxos.')
    expect(w.text()).toContain('● Publicado v1')
    expect(w.text()).toContain('rascunho v2 aberto')
    expect(w.text()).toContain('Em construção')
    expect(w.text()).toContain('nunca publicado')
    expect(w.text()).toContain('Arquivado')
    expect(w.text()).toContain('Tudo acontece de uma vez: se algo falhar, nada muda.')
    expect(w.find('label[for="ar-dest"]').text()).toContain('Mover os 4 fluxos para…')
    const options = w.findAll('#ar-dest option').map((o) => o.text())
    expect(options).toEqual(['Escolha o destino', 'Compras', 'Operações', '──────────', 'Outros (fluxos sem área)'])
    expect(confirm(w).text()).toBe('Excluir área e mover fluxos')
    expect(confirm(w).attributes('disabled')).toBeDefined()
    await confirm(w).trigger('click')
    expect(api).toHaveBeenCalledTimes(1) // só a leitura dos fluxos: nunca exclui sem destino
  })

  it('destino escolhido: mostra o resumo, habilita o botão e envia o destino; Outros acrescenta a nota', async () => {
    const w = await open()
    await w.find('#ar-dest').setValue('Compras')
    expect(w.find('[data-testid="area-summary"]').text()).toBe('Os 4 fluxos passam a aparecer em Compras. Solicitações, versões e histórico não mudam. Quem está editando um rascunho não perde nada.')
    expect(confirm(w).attributes('disabled')).toBeUndefined()
    await w.find('#ar-dest').setValue('Outros')
    expect(w.find('[data-testid="area-summary"]').text()).toContain('Outros reúne os fluxos sem área e não aparece no menu.')
    vi.mocked(api).mockResolvedValueOnce({ moved: 4, destination: 'Outros' } as never)
    await confirm(w).trigger('click')
    await flushPromises()
    expect(api).toHaveBeenLastCalledWith('/admin/catalog/areas/Qualidade', { method: 'DELETE', body: { destination: 'Outros', snapshot: 'initial' } })
    expect(w.emitted('done')?.[0]?.[0]).toMatchObject({ area: 'Qualidade', moved: 4, destination: 'Outros' })
  })

  it('durante a chamada o botão mostra "Excluindo…", fica desabilitado e a janela não fecha', async () => {
    const w = await open()
    await w.find('#ar-dest').setValue('Compras')
    let finish!: (v: unknown) => void
    vi.mocked(api).mockReturnValueOnce(new Promise((r) => { finish = r }) as never)
    await confirm(w).trigger('click')
    expect(confirm(w).text()).toBe('Excluindo…')
    expect(confirm(w).attributes('disabled')).toBeDefined()
    expect(w.find('#ar-dest').attributes('disabled')).toBeDefined()
    finish({ moved: 4, destination: 'Compras' })
    await flushPromises()
    expect(w.emitted('done')).toHaveLength(1)
  })

  it('conflito (409): aviso âmbar com a nova contagem, o fluxo novo marcado, destino limpo e botão desabilitado; nada é excluído', async () => {
    const w = await open()
    await w.find('#ar-dest').setValue('Compras')
    const five = [...FOUR, flow('cot', 'Cotação de materiais')]
    vi.mocked(api).mockRejectedValueOnce(problem(409, { code: 'area_changed', counts: { total: 5 }, flows: five, snapshot: 'updated' }))
    await confirm(w).trigger('click')
    await flushPromises()
    const note = w.find('[data-testid="area-conflict"]')
    expect(note.text()).toContain('Agora há 5 fluxos nesta área.')
    expect(note.text()).toContain('Alguém acrescentou “Cotação de materiais” enquanto você decidia. Nada foi excluído. Escolha o destino de novo.')
    expect(w.findAll('.ar-flow')).toHaveLength(5)
    expect(w.findAll('.ar-flow.new')).toHaveLength(1)
    expect(w.find('.ar-new').text()).toBe('Novo')
    expect((w.find('#ar-dest').element as HTMLSelectElement).value).toBe('')
    expect(confirm(w).attributes('disabled')).toBeDefined()
    expect(w.emitted('done')).toBeUndefined()
    await w.find('#ar-dest').setValue('Compras')
    vi.mocked(api).mockResolvedValueOnce({ moved: 5, destination: 'Compras' } as never)
    await confirm(w).trigger('click')
    await flushPromises()
    expect(api).toHaveBeenLastCalledWith('/admin/catalog/areas/Qualidade', { method: 'DELETE', body: { destination: 'Compras', snapshot: 'updated' } })
  })

  it('falha: aviso vermelho "Nada foi alterado", código de correlação e botão "Tentar de novo" que repete a chamada', async () => {
    const w = await open()
    await w.find('#ar-dest').setValue('Compras')
    vi.mocked(api).mockRejectedValueOnce(problem(500, { correlationId: 'corr-123' }))
    await confirm(w).trigger('click')
    await flushPromises()
    const note = w.find('[data-testid="area-failed"]')
    expect(note.attributes('role')).toBe('alert')
    expect(note.text()).toContain('Não foi possível excluir a área.')
    expect(note.text()).toContain('Nada foi alterado: a área continua no menu e os 4 fluxos seguem onde estavam.')
    expect(note.text()).toContain('corr-123')
    expect(confirm(w).text()).toBe('Tentar de novo')
    expect(w.find('#ar-dest').element).toHaveProperty('value', 'Compras')
    vi.mocked(api).mockResolvedValueOnce({ moved: 4, destination: 'Compras' } as never)
    await confirm(w).trigger('click')
    await flushPromises()
    expect(w.emitted('done')).toHaveLength(1)
  })

  it('422 de regra (ex.: última área) mostra a mensagem do servidor', async () => {
    const w = await open([])
    vi.mocked(api).mockRejectedValueOnce(problem(422, { code: 'area_last', detail: 'Mantenha ao menos uma área.' }))
    await confirm(w).trigger('click')
    await flushPromises()
    expect(w.text()).toContain('Mantenha ao menos uma área.')
    expect(w.emitted('done')).toBeUndefined()
  })
})

describe('Renomear a área', () => {
  it('bloqueia Esc e fechar durante PATCH, liberando ao terminar', async () => {
    const w = await open()
    await w.find('#ar-rn').setValue('Metrologia')
    let finish!: (value: unknown) => void
    vi.mocked(api).mockReturnValueOnce(new Promise(resolve => { finish = resolve }) as never)
    await w.find('form').trigger('submit')
    expect(w.findComponent(Dialog).props('closeOnEscape')).toBe(false)
    expect(w.findComponent(Dialog).props('closable')).toBe(false)
    finish({ moved: 4, name: 'Metrologia' })
    await flushPromises()
    expect(w.findComponent(Dialog).props('closeOnEscape')).toBe(true)
    expect(w.findComponent(Dialog).props('closable')).toBe(true)
  })
  it('não envia sem snapshot; falha de leitura permite tentar de novo', async () => {
    vi.mocked(api).mockRejectedValueOnce(new Error('rede'))
    const w = mount(RenameAreaDialog, { ...mountOpts, props: { area: 'Qualidade', visible: true } })
    await flushPromises()
    await w.find('#ar-rn').setValue('Metrologia')
    expect(w.find('button[type="submit"]').attributes('disabled')).toBeDefined()
    await w.find('form').trigger('submit')
    expect(api).toHaveBeenCalledTimes(1)
    vi.mocked(api).mockResolvedValueOnce({ data: FOUR, counts: { total: 4 }, snapshot: 'retry' } as never)
    await w.find('.tm-link-btn').trigger('click')
    await flushPromises()
    expect(w.find('button[type="submit"]').attributes('disabled')).toBeUndefined()
  })
  it('409 preserva o nome, atualiza a contagem e só reenvia após reconfirmar com snapshot novo', async () => {
    const w = await open()
    await w.find('#ar-rn').setValue('Metrologia')
    vi.mocked(api).mockRejectedValueOnce(problem(409, { code: 'area_changed', counts: { total: 5 }, flows: FOUR, snapshot: 'updated' }))
    await w.find('form').trigger('submit')
    await flushPromises()
    expect(w.find('[role="status"]').text()).toContain('Nada foi alterado')
    expect(w.find('#ar-rn').element).toHaveProperty('value', 'Metrologia')
    expect(w.text()).toContain('Os 5 fluxos passam')
    expect(w.emitted('done')).toBeUndefined()
    vi.mocked(api).mockResolvedValueOnce({ moved: 5, name: 'Metrologia' } as never)
    await w.find('form').trigger('submit')
    await flushPromises()
    expect(api).toHaveBeenLastCalledWith('/admin/catalog/areas/Qualidade', { method: 'PATCH', body: { name: 'Metrologia', snapshot: 'updated' } })
  })
  async function open() {
    vi.mocked(api).mockResolvedValueOnce({ data: FOUR, counts: { total: FOUR.length }, snapshot: 'initial' } as never)
    const w = mount(RenameAreaDialog, { ...mountOpts, props: { area: 'Qualidade', visible: true } })
    await flushPromises()
    return w
  }
  it('abre com o nome atual, resume os fluxos e só habilita com um nome novo', async () => {
    const w = await open()
    expect(w.text()).toContain('Renomear a área Qualidade')
    expect((w.find('#ar-rn').element as HTMLInputElement).value).toBe('Qualidade')
    expect(w.find('#ar-rn').attributes('maxlength')).toBe('40')
    expect(w.text()).toContain('Os 4 fluxos passam a mostrar o novo nome. Solicitações, versões e histórico não mudam.')
    const save = w.find('button[type="submit"]')
    expect(save.attributes('disabled')).toBeDefined()
    await w.find('#ar-rn').setValue('Qualidade e Metrologia')
    expect(save.attributes('disabled')).toBeUndefined()
  })
  it('envia o novo nome e avisa; o 422 aparece no campo', async () => {
    const w = await open()
    await w.find('#ar-rn').setValue('compras')
    vi.mocked(api).mockRejectedValueOnce(problem(422, { errors: { name: ['Já existe uma área com esse nome.'] } }))
    await w.find('form').trigger('submit')
    await flushPromises()
    expect(api).toHaveBeenLastCalledWith('/admin/catalog/areas/Qualidade', { method: 'PATCH', body: { name: 'compras', snapshot: 'initial' } })
    expect(w.find('[role="alert"]').text()).toBe('Já existe uma área com esse nome.')
    expect(w.emitted('done')).toBeUndefined()
    await w.find('#ar-rn').setValue('Qualidade e Metrologia')
    vi.mocked(api).mockResolvedValueOnce({ moved: 4, name: 'Qualidade e Metrologia' } as never)
    await w.find('form').trigger('submit')
    await flushPromises()
    expect(w.emitted('done')?.[0]?.[0]).toMatchObject({ area: 'Qualidade', name: 'Qualidade e Metrologia', moved: 4 })
  })
})

describe('Gerenciar áreas', () => {
  const summary = (name: string, total: number) => ({ name, counts: { total, published: total, building: 0, archived: 0, withDraft: 0 } })
  async function open() {
    vi.mocked(api).mockResolvedValueOnce({ data: [summary('Qualidade', 4), summary('Compras', 1), summary('Operações', 0)], other: { counts: { total: 0 } } } as never)
    const w = mount(ManageAreasDialog, { ...mountOpts, props: { visible: true } })
    await flushPromises()
    return w
  }
  it('lista as áreas com o número de fluxos, Renomear e Excluir por linha e a linha fixa Outros', async () => {
    const w = await open()
    expect(w.findAll('[data-area-row]').map((r) => r.attributes('data-area-row'))).toEqual(['Qualidade', 'Compras', 'Operações'])
    expect(w.find('[data-area-row="Qualidade"] .ct').text()).toBe('4 fluxos')
    expect(w.find('[data-area-row="Compras"] .ct').text()).toBe('1 fluxo')
    expect(w.find('[data-area-row="Operações"] .ct').text()).toBe('sem fluxos')
    expect(w.find('button[aria-label="Renomear a área Compras"]').exists()).toBe(true)
    expect(w.find('button[aria-label="Excluir a área Compras"]').exists()).toBe(true)
    const fixed = w.find('.ar-row.fixed')
    expect(fixed.text()).toContain('Outros')
    expect(fixed.text()).toContain('reúne fluxos sem área · não aparece no menu · não se exclui')
    expect(fixed.find('button').exists()).toBe(false)
  })
  it('as ações abrem as mesmas janelas (pela store)', async () => {
    const w = await open()
    const admin = useAreaAdmin()
    await w.find('button[aria-label="Excluir a área Compras"]').trigger('click')
    expect(admin.dialog).toEqual({ kind: 'delete', area: 'Compras' })
    await w.find('button[aria-label="Renomear a área Qualidade"]').trigger('click')
    expect(admin.dialog).toEqual({ kind: 'rename', area: 'Qualidade' })
  })
  it('na última área, Excluir fica desabilitado com o motivo escrito', async () => {
    session.meta.categories = ['Qualidade', 'Outros']
    const w = await open()
    const del = w.find('button[aria-label="Excluir a área Qualidade"]')
    expect(del.attributes('aria-disabled')).toBe('true')
    expect(w.find('.ar-row .why').text()).toBe('Mantenha ao menos uma área. Crie outra para poder excluir esta.')
    const admin = useAreaAdmin()
    await del.trigger('click')
    expect(admin.dialog).toBeNull()
  })
  it('cria uma área nova e relê o menu', async () => {
    const w = await open()
    vi.mocked(api).mockResolvedValueOnce({} as never) // PUT categorias
    await w.find('#ar-new').setValue('Logística')
    await w.find('form').trigger('submit')
    await flushPromises()
    expect(api).toHaveBeenCalledWith('/admin/settings/categories', { method: 'PUT', body: { items: ['Qualidade', 'Compras', 'Operações', 'Logística'] } })
    expect(refreshMeta).toHaveBeenCalled()
    expect(notify.success).toHaveBeenCalledWith('Área criada.')
  })
})
