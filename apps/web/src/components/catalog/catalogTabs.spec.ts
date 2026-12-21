import { describe, expect, it } from 'vitest'
import { buildingText, countByTab, inTab, instancesText, parseTab, tabForKey, tabsFor } from './catalogTabs'

const published = { publishedVersion: { version: 1, deployed: true, publishedAt: null }, hasDraft: false }
const never = { publishedVersion: null, hasDraft: false }
const publishedWithDraft = { publishedVersion: { version: 3, deployed: true, publishedAt: null }, hasDraft: true }

describe('abas do Catálogo', () => {
  it('?tab=construcao abre Em construção, ?tab=doc abre Documentos; o resto, Publicados', () => {
    expect(parseTab('construcao')).toBe('construcao')
    expect(parseTab('doc')).toBe('doc')
    expect(parseTab(undefined)).toBe('publicados')
    expect(parseTab('publicados')).toBe('publicados')
    expect(parseTab('qualquer')).toBe('publicados')
    expect(parseTab(['construcao'])).toBe('publicados')
  })
  it('classifica: publicado, nunca publicado e publicado com nova versão em edição (nas duas); doc nunca vem de fluxos executáveis', () => {
    expect([inTab(published, 'publicados'), inTab(published, 'construcao'), inTab(published, 'doc')]).toEqual([true, false, false])
    expect([inTab(never, 'publicados'), inTab(never, 'construcao'), inTab(never, 'doc')]).toEqual([false, true, false])
    expect([inTab(publishedWithDraft, 'publicados'), inTab(publishedWithDraft, 'construcao'), inTab(publishedWithDraft, 'doc')]).toEqual([true, true, false])
  })
  it('o exemplo do tour é sempre publicado e nunca entra em Em construção', () => {
    const ex = { ...never, tourExample: true }
    expect([inTab(ex, 'publicados'), inTab(ex, 'construcao')]).toEqual([true, false])
    expect(inTab({ ...publishedWithDraft, tourExample: true }, 'construcao')).toBe(false)
  })
  it('conta por aba (incluindo doc)', () => {
    expect(countByTab([published, never, publishedWithDraft], 4)).toEqual({ publicados: 2, construcao: 2, doc: 4 })
    expect(countByTab([])).toEqual({ publicados: 0, construcao: 0, doc: 0 })
  })
  it('setas, Home e End dão a volta entre as abas visíveis (3 para editores, 2 para leitores)', () => {
    expect(tabForKey('ArrowRight', 'publicados')).toBe('construcao')
    expect(tabForKey('ArrowRight', 'construcao')).toBe('doc')
    expect(tabForKey('ArrowRight', 'doc')).toBe('publicados')
    expect(tabForKey('ArrowLeft', 'publicados')).toBe('doc')
    expect(tabForKey('Home', 'doc')).toBe('publicados')
    expect(tabForKey('End', 'publicados')).toBe('doc')
    expect(tabForKey('Enter', 'publicados')).toBeNull()
    const readerOrder = tabsFor(false)
    expect(readerOrder).toEqual(['publicados', 'doc'])
    expect(tabForKey('ArrowRight', 'publicados', readerOrder)).toBe('doc')
    expect(tabForKey('ArrowRight', 'doc', readerOrder)).toBe('publicados')
  })
  it('textos da segunda linha do nome', () => {
    expect(instancesText({ instances: 0, openInstances: 0 })).toBe('Nenhuma instância')
    expect(instancesText({ instances: 3, openInstances: 1 })).toBe('3 instâncias (1 aberta)')
    expect(buildingText({ description: 'Texto', publishedVersion: null, instances: 0, openInstances: 0 })).toBe('Texto')
    expect(buildingText({ description: null, publishedVersion: { version: 1, deployed: true, publishedAt: null }, instances: 2, openInstances: 0 })).toBe('Nova versão do fluxo publicado')
    expect(buildingText({ description: null, publishedVersion: null, instances: 0, openInstances: 0 })).toBe('Nenhuma instância')
  })
})
