import { describe, expect, it } from 'vitest'
import { FORBIDDEN_TARGETS, PARTS, allSteps, partById } from './script'
import { pieces, plain } from './richText'

/** Telas do tour que só olham: nenhuma é de teste de conexão, sincronização, e-mail de teste, restauração ou salvamento. */
const LOOK_ONLY_ROUTES = new Set(['flow-editor', 'catalog', 'flow-start', 'inbox', 'task', 'monitor', 'instance', 'admin-groups', 'admin-integrations', 'admin-decision-tables', 'settings', 'docs-knowledge-home'])

describe('roteiro do tour', () => {
  it('ids únicos, na ordem, e cada passo pertence à sua parte', () => {
    const ids = allSteps().map((s) => s.id)
    expect(new Set(ids).size).toBe(ids.length)
    for (const p of PARTS) for (const s of p.steps) expect(s.id.startsWith(`${p.id}.`)).toBe(true)
    // a regra do servidor para o id do passo
    for (const id of ids) expect(id).toMatch(/^\d{1,2}\.\d{1,2}[a-z]?$/)
  })

  it('a Parte 4 (agente de IA) tem 16 passos, exige o perfil de desenho e o agente ligado, e só o aplicar altera o exemplo', () => {
    const p = partById(4)!
    expect(p.steps).toHaveLength(16)
    expect(p.needsDesign).toBe(true)
    expect(p.needsAgent).toBe(true)
    // o clique que grava algo é o de aplicar, e é a pessoa quem o faz
    expect(p.steps.filter((s) => s.gesture?.click === 'agente-aplicar').map((s) => s.id)).toEqual(['4.11'])
    expect(p.steps.find((s) => s.id === '4.8')!.gesture?.click).toBe('agente-enviar')
  })

  it('Parte 2 tem 18 passos e a Parte 3 tem 10 (mais o passo de quem não tem administração)', () => {
    expect(partById(2)!.steps).toHaveLength(18)
    expect(partById(3)!.steps.filter((s) => s.id !== '3.0')).toHaveLength(10)
  })

  it('todo passo tem título e texto; só o fim de parte fica sem alvo', () => {
    for (const s of allSteps()) {
      expect(s.title.length).toBeGreaterThan(3)
      expect(s.text.length).toBeGreaterThan(10)
      if (!s.end) expect(s.target, `passo ${s.id} sem alvo`).toBeTruthy()
    }
    expect(allSteps().filter((s) => s.end).map((s) => s.id)).toEqual(['2.18', '3.10', '4.16'])
  })

  it('"Próximo" só existe em explicar: passo de ação tem gesto (ou é o 2.4, que termina em "Já fiz")', () => {
    for (const s of allSteps()) {
      if (s.kind === 'explicar') expect(s.gesture, `explicar ${s.id} com gesto`).toBeUndefined()
      if (s.kind === 'agir' && s.id !== '2.4') expect(s.gesture, `agir ${s.id} sem gesto`).toBeTruthy()
    }
  })

  it('o tour nunca aciona teste de conexão, sincronização, e-mail de teste, restauração nem salvamento', () => {
    for (const s of allSteps()) {
      const targets = Array.isArray(s.target) ? s.target : s.target ? [s.target] : []
      for (const t of [...targets, s.gesture?.click ?? '']) expect(FORBIDDEN_TARGETS, `${s.id}: ${t}`).not.toContain(t)
      if (s.gesture?.route) expect(LOOK_ONLY_ROUTES.has(s.gesture.route.name), `${s.id}: ${s.gesture.route.name}`).toBe(true)
      if (s.action) expect(s.action.id).toBe('fill-example')
      // nada de texto que peça para salvar configuração, testar conexão ou restaurar
      expect(`${s.title} ${s.text}`).not.toMatch(/clique em (salvar configura|testar conex|sincronizar|restaurar|enviar e-mail de teste)/i)
    }
  })

  it('só os passos 2.4 e 4.7 oferecem preenchimento, com dados fictícios', () => {
    expect(allSteps().filter((s) => s.action).map((s) => s.id)).toEqual(['2.4', '4.7'])
  })

  it('os passos de menu da Parte 3 exigem a tela correspondente (D6)', () => {
    const need: Record<string, string> = { '3.1': 'admin-groups', '3.3': 'admin-integrations', '3.5': 'admin-decision-tables', '3.7': 'settings' }
    for (const [id, route] of Object.entries(need)) expect(allSteps().find((s) => s.id === id)!.routes).toContain(route)
    expect(allSteps().find((s) => s.id === '3.0')!.withoutRoutes).toEqual(['admin-groups', 'admin-integrations', 'admin-decision-tables', 'settings'])
  })

  it('passo 2.5 espera o sistema depois do clique (Observar) e tem o termo "solicitação"', () => {
    const s = allSteps().find((x) => x.id === '2.5')!
    expect(s.gesture?.click).toBe('abertura-enviar')
    expect(s.afterClick?.route).toBe('instance')
    expect(s.term?.name).toBe('Solicitação')
  })

  it('texto do balão: só **negrito**', () => {
    expect(pieces('a **b** c')).toEqual([{ text: 'a ', bold: false }, { text: 'b', bold: true }, { text: ' c', bold: false }])
    expect(plain('a **b** c')).toBe('a b c')
    for (const s of allSteps()) expect(s.text.split('**').length % 2, `negrito aberto em ${s.id}`).toBe(1)
  })

  it('a Parte 1 tem o roteiro completo (Fase 2) e exige perfil de desenho', () => {
    const p = partById(1)!
    expect(p.soon).not.toBe(true)
    expect(p.needsDesign).toBe(true)
    expect(p.steps).toHaveLength(22)
  })
})
