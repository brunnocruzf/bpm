import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import DocSummaryStrip from './DocSummaryStrip.vue'
import type { DocItem, DocProfile, DocValidation, Finding } from './types'

// Só o rascunho tem validação. Leitor comum, visão Vigente e retratos chegam com `validation` nula, e nula NÃO é "zero
// pendências": a faixa não pode dizer "Pronto para revisão" nem mostrar "Falta preencher" para quem só lê.

const item = (over: Partial<DocItem> = {}): DocItem => ({
  key: 'compra_doc', name: 'Compra de materiais', summary: null, area: 'Compras', icon: null, code: 'POP-COM-001', mapping: 'as-is',
  owner: { id: 'u1', name: 'Carlos Lima' }, tags: [], states: ['current'], current: null, pending: null, returned: null, draftChanged: false,
  editing: null, pinned: false, archivedAt: null, updatedAt: '2026-10-02T10:00:00Z',
  permissions: { canSeeDraft: false, canEdit: false, canRequestReview: false, canReview: false, canApprove: false, canManageAccess: false, canArchive: false, canDelete: false },
  ...over,
})
const profile = (over: Partial<DocProfile> = {}): DocProfile => ({
  objective: 'Padronizar compras.', scope: 'Da requisição ao recebimento.', trigger: '', outputs: '', involvedAreas: [], systems: [], rules: '', kpis: '',
  risks: [], glossary: [], related: [], executableKey: null, mapping: 'as-is', code: 'POP-COM-001', nextReviewOn: null, tags: [], ...over,
})
const finding = (code: string): Finding => ({ code, message: 'Pendência', elementId: null, elementName: null, elementType: null, field: null })

const perms = (canManageAccess: boolean): DocItem['permissions'] => ({
  canSeeDraft: true, canEdit: true, canRequestReview: false, canReview: false, canApprove: false, canManageAccess, canArchive: false, canDelete: false,
})

const mountStrip = (validation: DocValidation | null, over: { profile?: Partial<DocProfile>; item?: Partial<DocItem>; canEdit?: boolean } = {}) =>
  mount(DocSummaryStrip, {
    props: { item: item(over.item), profile: profile(over.profile), validation, activityCounts: { done: 2, total: 3 }, canEdit: over.canEdit },
  })

describe('DocSummaryStrip sem validação (leitor comum, Vigente e retrato)', () => {
  it('nasce aberta e não mostra os selos de preparo nem contagens de bloqueio', () => {
    const w = mountStrip(null)
    expect(w.find('.dx-facts').exists()).toBe(true)
    expect(w.find('.dx-strip-prog').exists()).toBe(false)
    expect(w.find('button.dx-mini').exists()).toBe(false)
    expect(w.text()).not.toContain('Pronto')
    expect(w.text()).not.toContain('bloqueio')
    expect(w.text()).not.toContain('aviso')
    expect(w.text()).not.toContain('Atividades')
  })

  it('botão Ficha do processo emite openSheet e o chevron recolhe/expande os fatos', async () => {
    const w = mountStrip(null)
    await w.find('.acts button.primary').trigger('click')
    expect(w.emitted('openSheet')).toHaveLength(1)
    const toggle = w.find('.acts button[aria-expanded]')
    expect(toggle.attributes('aria-expanded')).toBe('true')
    await toggle.trigger('click')
    expect(w.find('.dx-facts').exists()).toBe(false)
    expect(toggle.attributes('aria-expanded')).toBe('false')
  })

  it('objetivo, escopo e dono vazios viram "—", sem "Falta preencher" nem "Comece por aqui"', () => {
    const w = mountStrip(null, { profile: { objective: '', scope: '' }, item: { owner: null } })
    expect(w.text()).not.toContain('Falta preencher')
    expect(w.text()).not.toContain('Falta definir')
    expect(w.text()).not.toContain('Comece por aqui')
    expect(w.findAll('.dx-facts p').slice(0, 3).map((p) => p.text())).toEqual(['—', '—', '—'])
  })
})

describe('DocSummaryStrip com validação (rascunho)', () => {
  it('selo: verde sem pendências, pronto com avisos e vermelho com bloqueios, no singular e no plural', () => {
    expect(mountStrip({ blockers: [], warnings: [] }).find('button.dx-mini').text()).toBe('Pronto para revisão')
    expect(mountStrip({ blockers: [], warnings: [finding('a')] }).find('button.dx-mini').text()).toBe('Pronto · 1 aviso')
    expect(mountStrip({ blockers: [], warnings: [finding('a'), finding('b')] }).find('button.dx-mini').text()).toBe('Pronto · 2 avisos')
    expect(mountStrip({ blockers: [finding('a')], warnings: [] }).find('button.dx-mini').text()).toBe('1 bloqueio')
    const red = mountStrip({ blockers: [finding('a'), finding('b'), finding('c')], warnings: [] })
    expect(red.find('button.dx-mini').text()).toBe('3 bloqueios')
    expect(red.find('button.dx-mini').classes()).toContain('bad')
  })

  it('o selo abre a validação e a faixa exibe Atividades 2/3', async () => {
    const w = mountStrip({ blockers: [], warnings: [finding('a')] })
    await w.find('button.dx-mini').trigger('click')
    expect(w.emitted('openValidation')).toHaveLength(1)
    expect(w.text()).toContain('Atividades 2/3')
  })

  it('objetivo vazio no rascunho diz "Comece por aqui" e "Falta preencher"', () => {
    const w = mountStrip({ blockers: [finding('objective_missing')], warnings: [] }, { profile: { objective: '' } })
    expect(w.text()).toContain('Comece por aqui: o diagrama pode vir depois.')
    expect(w.text()).toContain('Falta preencher')
  })
})

// Front-end 4: a faixa leva ao campo certo do painel Fluxo. Os controles só existem com `canEdit` (rascunho com a edição
// na mão, tela de 760 px ou mais); sem ele a faixa é exatamente a de antes.
const withBlocker: DocValidation = { blockers: [finding('objective_missing')], warnings: [] }
const missingAll = { profile: { objective: '', scope: '' }, item: { owner: null, permissions: perms(true) } }

describe('DocSummaryStrip sem canEdit (só leitura, como sempre)', () => {
  it('não tem botão Editar nem lápis, e os marcadores continuam sendo texto', () => {
    const w = mountStrip(withBlocker, missingAll)
    expect(w.findAll('.acts button').map((b) => b.text())).toEqual(['Ficha do processo', ''])
    expect(w.findAll('.dx-pen')).toHaveLength(0)
    expect(w.findAll('.miss-btn')).toHaveLength(0)
    expect(w.findAll('em.miss').map((e) => e.text())).toEqual(['Falta preencher', 'Falta preencher', 'Falta definir'])
    expect(w.text()).not.toContain('Peça a um administrador')
  })

  it('com tudo preenchido também não há lápis', () => {
    const w = mountStrip(withBlocker, { item: { permissions: perms(true) } })
    expect(w.findAll('.dx-fact button')).toHaveLength(0)
  })
})

describe('DocSummaryStrip com canEdit: botão Editar no cabeçalho', () => {
  it('fica antes da Ficha do processo, é secundário e tem nome acessível que contém o texto visível', () => {
    const w = mountStrip(withBlocker, { ...missingAll, canEdit: true })
    const buttons = w.findAll('.acts button')
    expect(buttons.map((b) => b.text())).toEqual(['Editar', 'Ficha do processo', ''])
    const [edit, sheet] = buttons
    expect(edit.attributes('aria-label')).toBe('Editar a documentação do fluxo')
    expect(edit.attributes('aria-label')).toContain(edit.text())
    expect(edit.classes()).toContain('tm-btn')
    expect(edit.classes()).not.toContain('primary') // a Ficha do processo continua o único primário
    expect(sheet.classes()).toContain('primary')
    expect(edit.attributes('aria-expanded')).toBeUndefined() // os testes de sempre procuram o botão de recolher por aria-expanded
    expect(edit.find('i.pi-pencil').exists()).toBe(true)
  })

  it('recolher a faixa não esconde o Editar', async () => {
    const w = mountStrip(withBlocker, { ...missingAll, canEdit: true })
    await w.find('.acts button[aria-expanded]').trigger('click')
    expect(w.find('.dx-facts').exists()).toBe(false)
    expect(w.findAll('.acts button').map((b) => b.text())[0]).toBe('Editar')
  })

  it('emite o primeiro que falta (Objetivo, Escopo, Dono só com permissão) e o Objetivo quando nada falta', async () => {
    const firstFor = async (over: { profile?: Partial<DocProfile>; item?: Partial<DocItem> }) => {
      const w = mountStrip(withBlocker, { ...over, canEdit: true })
      await w.find('.acts button').trigger('click')
      return w.emitted('openFlowPanel')![0]
    }
    expect(await firstFor({ profile: { objective: '', scope: '' }, item: { owner: null, permissions: perms(true) } })).toEqual(['objective'])
    expect(await firstFor({ profile: { scope: '' }, item: { owner: null, permissions: perms(true) } })).toEqual(['scope'])
    expect(await firstFor({ item: { owner: null, permissions: perms(true) } })).toEqual(['owner'])
    // sem permissão para definir o dono não há o que pedir dele: nada falta que a pessoa possa preencher
    expect(await firstFor({ item: { owner: null, permissions: perms(false) } })).toEqual(['objective'])
    expect(await firstFor({ item: { permissions: perms(true) } })).toEqual(['objective'])
  })
})

describe('DocSummaryStrip com canEdit: marcadores e lápis', () => {
  it('"Falta preencher" e "Falta definir" viram botões que abrem o campo certo; onde há botão não entra lápis', async () => {
    const w = mountStrip(withBlocker, { ...missingAll, canEdit: true })
    const markers = w.findAll('.miss-btn')
    expect(markers.map((m) => m.attributes('aria-label'))).toEqual([
      'Falta preencher o objetivo. Abre o campo no painel do documento.',
      'Falta preencher o escopo. Abre o campo no painel do documento.',
      'Falta definir o dono. Abre o campo no painel do documento.',
    ])
    // o texto visível está contido no nome acessível
    for (const m of markers) expect(m.attributes('aria-label')).toContain(m.text())
    expect(markers.map((m) => m.text())).toEqual(['Falta preencher', 'Falta preencher', 'Falta definir'])
    expect(w.find('em.miss').exists()).toBe(false)
    for (const m of markers) await m.trigger('click')
    expect(w.emitted('openFlowPanel')).toEqual([['objective'], ['scope'], ['owner']])
    // um controle por informação: só sobra o lápis do Código, que nunca é marcado como faltando
    expect(w.findAll('.dx-pen').map((p) => p.attributes('aria-label'))).toEqual(['Editar código e mapeamento'])
  })

  it('com tudo preenchido há um lápis por informação, com nome e dica, e cada um abre o seu campo', async () => {
    const w = mountStrip(withBlocker, { canEdit: true, item: { permissions: perms(true) } })
    const pens = w.findAll('.dx-pen')
    const names = ['Editar objetivo', 'Editar escopo', 'Editar dono', 'Editar código e mapeamento']
    expect(pens.map((p) => p.attributes('aria-label'))).toEqual(names)
    expect(pens.map((p) => p.attributes('title'))).toEqual(names)
    expect(w.findAll('.miss-btn')).toHaveLength(0)
    for (const p of pens) await p.trigger('click')
    expect(w.emitted('openFlowPanel')).toEqual([['objective'], ['scope'], ['owner'], ['code']])
  })

  it('o lápis fica ao lado do rótulo, dentro dele, e o valor continua texto', () => {
    const w = mountStrip(withBlocker, { canEdit: true, item: { permissions: perms(true) } })
    const facts = w.findAll('.dx-fact')
    expect(facts.map((f) => f.find('span').classes())).toEqual([['has-pen'], ['has-pen'], ['has-pen'], ['has-pen']])
    expect(facts[0].find('span .dx-pen').exists()).toBe(true)
    expect(facts[0].find('p button').exists()).toBe(false)
    expect(facts[0].find('p').text()).toBe('Padronizar compras.')
  })

  it('Código · mapeamento tem lápis mesmo sem código e sem mapeamento', () => {
    const w = mountStrip(withBlocker, { canEdit: true, item: { code: null, mapping: null } })
    expect(w.find('.dx-pen[aria-label="Editar código e mapeamento"]').exists()).toBe(true)
  })

  it('sem canEdit o rótulo não ganha classe nenhuma (a faixa é a de antes)', () => {
    const w = mountStrip(withBlocker)
    expect(w.findAll('.dx-fact > span').every((s) => !s.attributes('class'))).toBe(true)
  })
})

describe('DocSummaryStrip com canEdit: dono sem permissão', () => {
  it('sem dono: "Falta definir" fica texto, sem botão nem lápis, e diz a quem pedir', () => {
    const w = mountStrip(withBlocker, { canEdit: true, item: { owner: null, permissions: perms(false) } })
    const dono = w.findAll('.dx-fact')[2]
    expect(dono.find('button').exists()).toBe(false)
    expect(dono.find('em.miss').text()).toBe('Falta definir')
    expect(dono.find('.dx-ask').text()).toBe('Peça a um administrador para definir.')
    // o resto da faixa segue editável
    expect(w.findAll('.dx-pen').map((p) => p.attributes('aria-label'))).toEqual(['Editar objetivo', 'Editar escopo', 'Editar código e mapeamento'])
  })

  it('com dono a faixa não muda: sem lápis no Dono e sem dica', () => {
    const w = mountStrip(withBlocker, { canEdit: true, item: { permissions: perms(false) } })
    const dono = w.findAll('.dx-fact')[2]
    expect(dono.find('button').exists()).toBe(false)
    expect(dono.text()).toContain('Carlos Lima')
    expect(w.text()).not.toContain('Peça a um administrador')
  })
})
