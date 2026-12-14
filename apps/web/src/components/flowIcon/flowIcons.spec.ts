import { describe, expect, it } from 'vitest'
import { DEFAULT_FLOW_ICON, FLOW_ICON_GROUPS, FLOW_ICONS, flowIconGroupId, flowIconLabel, isKnownFlowIcon, resolveFlowIcon, searchFlowIcons } from './flowIcons'

describe('registro de ícones dos fluxos', () => {
  it('tem 329 ids únicos em 15 grupos, cada um com rótulo em português (único) e componente', () => {
    expect(FLOW_ICON_GROUPS).toHaveLength(15)
    expect(FLOW_ICONS).toHaveLength(329)
    expect(new Set(FLOW_ICONS.map((i) => i.id)).size).toBe(329)
    expect(new Set(FLOW_ICONS.map((i) => i.label)).size).toBe(329)
    expect(new Set(FLOW_ICON_GROUPS.map((g) => g.id)).size).toBe(15)
    for (const i of FLOW_ICONS) {
      expect(i.label.trim().length).toBeGreaterThan(0)
      expect(i.component).toBeTruthy()
      expect(i.id).toMatch(/^[a-z0-9]+(-[a-z0-9]+)*$/)
    }
    expect(FLOW_ICON_GROUPS.map((g) => g.icons.length)).toEqual([24, 24, 24, 24, 24, 24, 24, 22, 24, 18, 16, 20, 20, 24, 17])
    expect(FLOW_ICON_GROUPS.map((g) => g.label).slice(0, 8)).toEqual(['Geral', 'Financeiro', 'Compras e logística', 'Pessoas e RH', 'Qualidade e segurança', 'TI e manutenção', 'Operação e comercial', 'Comunicação'])
  })
  it('o padrão workflow existe e é o primeiro', () => {
    expect(DEFAULT_FLOW_ICON).toBe('workflow')
    expect(FLOW_ICONS[0].id).toBe('workflow')
    expect(flowIconLabel('workflow')).toBe('Fluxo de trabalho')
  })
  it('id nulo, vazio ou desconhecido cai no padrão sem quebrar', () => {
    const padrao = resolveFlowIcon('workflow')
    expect(resolveFlowIcon(null)).toBe(padrao)
    expect(resolveFlowIcon(undefined)).toBe(padrao)
    expect(resolveFlowIcon('')).toBe(padrao)
    expect(resolveFlowIcon('icone-que-a-api-ganhou-depois')).toBe(padrao)
    expect(resolveFlowIcon('truck')).not.toBe(padrao)
    expect(flowIconLabel('desconhecido')).toBe('Fluxo de trabalho')
    expect(isKnownFlowIcon('truck')).toBe(true)
    expect(isKnownFlowIcon('desconhecido')).toBe(false)
    expect(isKnownFlowIcon(null)).toBe(false)
  })
  it('acha o grupo do ícone', () => {
    expect(flowIconGroupId('truck')).toBe('compras-e-logistica')
    expect(flowIconGroupId('workflow')).toBe('geral')
    expect(flowIconGroupId('nada')).toBeNull()
    expect(flowIconGroupId(null)).toBeNull()
  })
  it('busca sem acento e sem maiúscula, no rótulo e no id', () => {
    expect(searchFlowIcons('caminhao').map((i) => i.id)).toEqual(['truck'])
    expect(searchFlowIcons('CAMINHÃO').map((i) => i.id)).toEqual(['truck'])
    expect(searchFlowIcons('piggy').map((i) => i.id)).toEqual(['piggy-bank'])
    expect(searchFlowIcons('car').map((i) => i.id)).toEqual(expect.arrayContaining(['shopping-cart', 'credit-card', 'wallet']))
    expect(searchFlowIcons('foguete')).toEqual([])
    expect(searchFlowIcons('   ')).toEqual([])
  })
  it('busca dentro de um grupo: só acha o que é daquele grupo', () => {
    const todos = searchFlowIcons('car').map((i) => i.id)
    const fin = searchFlowIcons('car', 'financeiro').map((i) => i.id)
    expect(fin.length).toBeGreaterThan(0)
    expect(fin.length).toBeLessThan(todos.length)
    expect(fin.every((id) => flowIconGroupId(id) === 'financeiro')).toBe(true)
    expect(searchFlowIcons('caminhao', 'financeiro')).toEqual([])
    expect(searchFlowIcons('caminhao', 'compras-e-logistica').map((i) => i.id)).toEqual(['truck'])
    expect(searchFlowIcons('car', 'grupo-que-nao-existe')).toEqual([])
  })
  it('os ícones que o SPA tinha com 74 continuam com o mesmo id e rótulo', () => {
    expect(flowIconLabel('wallet')).toBe('Carteira')
    expect(flowIconLabel('truck')).toBe('Caminhão')
    expect(flowIconLabel('lightbulb')).toBe('Ideia')
    expect(flowIconGroupId('lightbulb')).toBe('operacao-e-comercial')
  })
})
