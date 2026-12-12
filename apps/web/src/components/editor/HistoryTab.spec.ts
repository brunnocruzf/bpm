import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api, ApiError } from '@/api/http'
import type { HistoryItem } from '@/api/types'
import HistoryTab from './HistoryTab.vue'
import UndoRedoBar from './UndoRedoBar.vue'

vi.mock('@/stores/session', () => ({ useSession: () => ({ me: { id: 'eu' }, photoUrl: null }) }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn() }))

const BASE = '/definitions/x/versions/4'
const user = (id: string, name: string) => ({ id, name })
const item = (over: Partial<HistoryItem> = {}): HistoryItem => ({
  id: 'e1', seq: 1, at: new Date().toISOString(), user: user('u1', 'Brunno da Cruz'), area: 'form', kind: 'form.field',
  summary: 'Alterou o rótulo do campo NF.', undone: false, undoneBy: null, canUndo: true, ...over,
})
const page = (items: HistoryItem[], extra = {}) => ({ items, nextCursor: null, total: items.length, draftCreatedAt: '2026-11-09T13:00:00Z', ...extra })
const detail = (event: HistoryItem, later: unknown[] = []) => ({ event, context: { stageName: '1-Item', formTitle: 'Item reprovado' }, changes: [{ label: 'Rótulo', before: 'Nota fiscal', after: 'NF' }], laterChanges: later })

type Route = (path: string, opts?: { method?: string; query?: Record<string, unknown> }) => unknown
/** Chaves: "/caminho" (GET) ou "POST /caminho"; o caminho casa pelo final. */
function routes(map: Record<string, Route | unknown>) {
  vi.mocked(api).mockImplementation((async (path: string, opts?: { method?: string }) => {
    const method = opts?.method ?? 'GET'
    const hits = Object.entries(map).filter(([k]) => {
      const [m, p] = k.includes(' ') ? k.split(' ') : ['GET', k]
      return m === method && path.endsWith(p)
    })
    // o caminho mais específico (mais longo) vence: "/history/a" antes de "/history"
    const hit = hits.sort((a, b) => b[0].length - a[0].length)[0]
    if (!hit) throw new Error('rota não mockada: ' + method + ' ' + path)
    const v = hit[1]
    if (typeof v === 'function') return (v as Route)(path, opts)
    if (v instanceof Error) throw v
    return v
  }) as never)
}

const props = { base: BASE, version: 4, canChange: true, editable: true, unsavedForms: false }
async function render(over = {}) {
  const w = mount(HistoryTab, { props: { ...props, ...over }, global: { stubs: { Dialog: { props: ['visible', 'header'], template: '<div v-if="visible" class="dlg"><h2>{{ header }}</h2><slot /><slot name="footer" /></div>' } } } })
  await flushPromises()
  return w
}

beforeEach(() => {
  vi.clearAllMocks()
  window.matchMedia = ((q: string) => ({ matches: false, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn() })) as never
})

describe('aba Histórico', () => {
  it('agrupa por dia, mostra área, riscado + "Desfeita por" e o fim da lista', async () => {
    const hoje = new Date()
    const ontem = new Date(Date.now() - 86_400_000)
    routes({
      '/history': page([
        item({ id: 'a', at: hoje.toISOString() }),
        item({ id: 'b', at: hoje.toISOString(), undone: true, undoneBy: { eventId: 'z', at: hoje.toISOString(), user: user('u1', 'Brunno da Cruz') }, summary: 'Reorganizou o diagrama.', area: 'diagram' }),
        item({ id: 'c', at: ontem.toISOString(), user: user('u2', 'Maria Souza'), area: 'stage' }),
        item({ id: 'd', at: ontem.toISOString(), area: 'edit', canUndo: false, summary: 'Assumiu a edição do rascunho.' }),
      ]),
    })
    const w = await render()
    const heads = w.findAll('.h-day-head').map((h) => h.text())
    expect(heads[0]).toMatch(/^Hoje, /)
    expect(heads[0]).toContain('A entrada mais recente é o estado atual do rascunho')
    expect(heads[1]).toMatch(/^Ontem, /)
    const rows = w.findAll('.h-row')
    expect(rows[1].classes()).toContain('undone')
    expect(rows[1].text()).toContain('Desfeita por Brunno da Cruz')
    expect(rows[1].find('.h-undo').attributes('disabled')).toBeDefined()
    expect(rows[3].find('.h-undo').exists()).toBe(false) // edição não tem botão
    expect(w.text()).toContain('O histórico começa a partir daqui')
    expect(w.text()).toContain('3 alterações') // o evento de edição não conta
  })

  it('evento do agente: selo "via agente", prefixo em negrito, filtro "Agente" e detalhe com o pedido resumido', async () => {
    const agente = item({
      id: 'ag', area: 'agent', kind: 'ai_applied', origin: 'agent', summary: 'Agente: aplicou 4 mudanças propostas (Aprovação do gestor, campo Valor estimado)',
      agent: { itemCount: 4, itemTitles: ['Etapa “Aprovação do gestor”', 'Campo “Valor estimado (R$)”'], requestSummary: 'Depois da análise prévia, inclua uma aprovação do gestor…', skippedItems: [{ number: 5, title: 'Rota “Análise → Fim” removida', reason: 'not_selected' }] },
    })
    routes({ '/history': page([agente]), '/history/ag': detail(agente) })
    const w = await render()
    const row = w.find('.h-row')
    expect(row.find('.h-sum b').text()).toBe('Agente:')
    expect(row.text()).toContain('aplicou 4 mudanças propostas')
    expect(row.text()).toContain('via agente')
    expect(row.find('.h-undo').exists()).toBe(true)
    expect(w.find('select[aria-label="Filtrar por área"]').text()).toContain('Agente')
    await row.find('.h-main').trigger('click')
    await flushPromises()
    expect(w.find('.hd-agent').text()).toContain('Depois da análise prévia, inclua uma aprovação do gestor…')
    expect(w.find('.hd-agent').text()).toContain('Etapa “Aprovação do gestor”')
    expect(w.find('.hd-agent').text()).toContain('a auditoria guarda só o resumo')
    expect(w.find('.hd-agent').text()).toContain('Ficou de fora')
    expect(w.find('.hd-agent').text()).toContain('Item 5 (Rota “Análise → Fim” removida): a pessoa não selecionou')
  })

  it('o botão Desfazer tem rótulo completo e sem a edição fica desabilitado', async () => {
    routes({ '/history': page([item({ id: 'a' })]) })
    const w = await render({ editable: false })
    const b = w.find('.h-undo')
    expect(b.attributes('aria-label')).toMatch(/^Desfazer a alteração de \d\d:\d\d por Brunno da Cruz$/)
    expect(b.attributes('disabled')).toBeDefined()
  })

  it('versão publicada: sem Desfazer nem Voltar', async () => {
    routes({ '/history': page([item({ id: 'a' })]), '/history/a': detail(item({ id: 'a' })) })
    const w = await render({ canChange: false, editable: false })
    expect(w.find('.h-undo').exists()).toBe(false)
    await w.find('.h-main').trigger('click')
    await flushPromises()
    expect(w.text()).not.toContain('Voltar o rascunho a este ponto')
  })

  it('compõe a hora no "Desfez a alteração" e marca o selo', async () => {
    const at = '2026-11-11T17:40:00Z'
    routes({ '/history': page([item({ id: 'u', summary: 'Desfez a alteração: o diagrama voltou.', reverts: { id: 'r', at }, area: 'history' })]) })
    const w = await render()
    expect(w.find('.h-sum').text()).toMatch(/^Desfez a alteração de \d\d:\d\d: o diagrama voltou\.$/)
    expect(w.text()).toContain('Desfez uma alteração')
  })

  it('estados: vazio e erro com "Tentar de novo"', async () => {
    routes({ '/history': page([]) })
    expect((await render()).text()).toContain('Nenhuma alteração ainda neste rascunho')

    let calls = 0
    routes({ '/history': () => { if (calls++ === 0) throw new ApiError({ title: 'Erro', status: 500, detail: 'Falhou' }); return page([item()]) } })
    const w = await render()
    expect(w.find('[role="alert"]').text()).toContain('Falhou')
    await w.find('[role="alert"] button').trigger('click')
    await flushPromises()
    expect(w.findAll('.h-row')).toHaveLength(1)
  })

  it('filtro de área vai para a API e "Carregar mais" usa o cursor', async () => {
    routes({ '/history': ((_p: string, o?: { query?: Record<string, unknown> }) => (o?.query?.cursor ? page([item({ id: 'b' })]) : page([item({ id: 'a' })], { nextCursor: 'c2' }))) as Route })
    const w = await render()
    await w.find('button.tm-btn.small:not(.h-undo)').trigger('click')
    await flushPromises()
    expect(w.findAll('.h-row')).toHaveLength(2)
    expect(vi.mocked(api).mock.calls.at(-1)?.[1]).toMatchObject({ query: { cursor: 'c2' } })

    await w.find('select[aria-label="Filtrar por área"]').setValue('form')
    await flushPromises()
    expect(vi.mocked(api).mock.calls.at(-1)?.[1]).toMatchObject({ query: { area: 'form' } })
  })

  it('detalhe: antes/depois por coluna e nota de mudanças posteriores', async () => {
    const ev = item({ id: 'a' })
    routes({ '/history': page([ev]), '/history/a': detail(ev) })
    const w = await render()
    await w.find('.h-main').trigger('click')
    await flushPromises()
    expect(w.find('.h-row').attributes('class')).toContain('selected')
    expect(w.find('.h-main').attributes('aria-current')).toBe('true')
    expect(w.find('.hd-table').text()).toContain('Antes')
    expect(w.find('.hd-table').text()).toContain('Depois')
    expect(w.find('.hd-table .before').text()).toBe('Nota fiscal')
    expect(w.text()).toContain('Mudanças posteriores nesse campo: nenhuma')
  })

  it('desfazer pela lista pede confirmação e só então chama a API', async () => {
    const ev = item({ id: 'a' })
    routes({ '/history': page([ev]), 'POST /history/a/undo': { version: { version: 4 }, event: item({ id: 'n' }), undoState: {} } })
    const w = await render()
    const post = () => vi.mocked(api).mock.calls.filter(([, o]) => (o as { method?: string })?.method === 'POST').length
    await w.find('.h-undo').trigger('click')
    expect(post()).toBe(0)
    expect(w.find('.dlg').text()).toContain('Desfazer esta alteração?')
    await w.findAll('.dlg button').find((b) => b.text().includes('Desfazer alteração'))!.trigger('click')
    await flushPromises()
    expect(post()).toBe(1)
    expect(w.emitted('result')).toHaveLength(1)
  })

  it('undo_conflict abre o conflito em vez de erro genérico', async () => {
    const ev = item({ id: 'a' })
    routes({ '/history': page([ev]), 'POST /history/a/undo': new ApiError({ title: 'Conflito', status: 409, code: 'undo_conflict', detail: 'Não dá para desfazer só esta alteração: a etapa 5 foi excluída.', blockedBy: { id: 'x', at: '2026-11-10T20:20:00Z', summary: 'Excluiu a etapa 5.' } }) })
    const w = await render()
    await w.find('.h-undo').trigger('click')
    await w.findAll('.dlg button').find((b) => b.text().includes('Desfazer alteração'))!.trigger('click')
    await flushPromises()
    expect(w.emitted('conflict')?.[0][0]).toMatchObject({ message: expect.stringContaining('a etapa 5'), blockedBy: { id: 'x' } })
    expect(w.emitted('failed')).toBeUndefined()
  })

  describe('voltar a este ponto', () => {
    const ev = item({ id: 'a' })
    const preview = (over = {}) => ({ events: [{ id: 'p1', at: '2026-11-11T18:12:00Z', user: user('u1', 'Brunno da Cruz'), summary: 'Reorganizou o diagrama.' }], total: 1, othersCount: 0, others: [], ...over })
    const open = async (pv: unknown, extra = {}) => {
      routes({ '/history': page([ev]), '/history/a': detail(ev), '/history/a/restore-preview': pv, 'POST /history/a/restore': { version: { version: 4 }, event: item({ id: 'r' }), undoState: {} }, ...extra })
      const w = await render()
      await w.find('.h-main').trigger('click')
      await flushPromises()
      await w.findAll('.hd-actions button').find((b) => b.text().includes('Voltar o rascunho'))!.trigger('click')
      await flushPromises()
      return w
    }

    it('variante A: só alterações minhas, botão primário', async () => {
      const w = await open(preview())
      expect(w.find('.dlg').text()).toContain('Esta alteração será desfeita')
      expect(w.find('.dlg .tm-note.warn').exists()).toBe(false)
      expect(w.find('.dlg .tm-btn.primary').exists()).toBe(true)
      expect(w.find('.dlg').text()).toContain('Nada é apagado')
    })

    it('variante B: avisa das alterações de outras pessoas e usa o botão âmbar', async () => {
      const events = Array.from({ length: 5 }, (_, i) => ({ id: 'p' + i, at: '2026-11-11T18:12:00Z', user: user('u2', 'Maria Souza'), summary: 'Alteração ' + i }))
      const w = await open(preview({ events, total: 5, othersCount: 3, others: [{ id: 'u2', name: 'Maria Souza', count: 2 }, { id: 'u3', name: 'Zé', count: 1 }] }))
      expect(w.find('.dlg .tm-note.warn').text()).toBe('Isto inclui 3 alterações de Maria Souza e de mais 1. Se a pessoa ainda precisar do que fez, avise antes.')
      expect(w.find('.dlg .tm-btn.warn').exists()).toBe(true)
      expect(w.find('.dlg').text()).toContain('Serão desfeitas 5 alterações')
      expect(w.find('.dlg').text()).toContain('e mais 1 alteração')
    })

    it('singular: "1 alteração de Maria Souza"', async () => {
      const w = await open(preview({ othersCount: 1, others: [{ id: 'u2', name: 'Maria Souza', count: 1 }] }))
      expect(w.find('.dlg .tm-note.warn').text()).toContain('Isto inclui 1 alteração de Maria Souza.')
    })

    it('com formulário não salvo avisa e, ao confirmar, descarta o local e mostra o aviso com Desfazer', async () => {
      const w = await open(preview())
      await w.setProps({ unsavedForms: true })
      expect(w.find('.dlg').text()).toContain('Formulários que você ainda não salvou nesta sessão também serão descartados.')
      await w.findAll('.dlg button').find((b) => b.text().includes('Voltar a este ponto'))!.trigger('click')
      await flushPromises()
      expect(w.emitted('discardLocal')).toHaveLength(1)
      expect(w.emitted('result')).toHaveLength(1)
      const notice = w.find('.restored')
      expect(notice.attributes('role')).toBe('status')
      expect(notice.text()).toContain('1 alteração desfeita')
      expect(notice.text()).toContain('Se não era isso, volte a outro ponto do histórico.')
    })
  })
})

describe('UndoRedoBar', () => {
  const mountBar = (p = {}) => mount(UndoRedoBar, { props: { undoLabel: null, redoLabel: null, ...p }, global: { directives: { tooltip: {} } } })

  it('sem nada: desabilitados e com a dica "Nada para desfazer nesta aba"', () => {
    const b = mountBar().findAll('button')
    expect(b[0].attributes('disabled')).toBeDefined()
    expect(b[0].attributes('aria-label')).toBe('Nada para desfazer nesta aba')
    expect(b[1].attributes('disabled')).toBeDefined()
  })

  it('a dica diz o que volta; só ícones abaixo de 760 px mantêm o rótulo acessível', async () => {
    const w = mountBar({ undoLabel: 'adicionou o campo NF (ainda não salvo)', redoLabel: 'x', iconOnly: true })
    const b = w.findAll('button')
    expect(b[0].attributes('aria-label')).toBe('Desfazer: adicionou o campo NF (ainda não salvo)')
    expect(b[0].text()).toBe('')
    expect(b[1].find('i').classes()).toContain('mirrored')
    expect(b[1].find('i').attributes('aria-hidden')).toBe('true')
    await b[0].trigger('click')
    await b[1].trigger('click')
    expect(w.emitted('undo')).toHaveLength(1)
    expect(w.emitted('redo')).toHaveLength(1)
  })
})
