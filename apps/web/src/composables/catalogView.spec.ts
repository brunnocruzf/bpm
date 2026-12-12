import { afterEach, describe, expect, it } from 'vitest'
import { CATALOG_VIEW_COOKIE, readCatalogView, writeCatalogView } from './catalogView'

const clear = () => { document.cookie = `${CATALOG_VIEW_COOKIE}=; Path=/; Max-Age=0` }
afterEach(clear)

describe('preferência de visualização do Catálogo (cookie)', () => {
  it('sem cookie abre em lista', () => {
    expect(readCatalogView('')).toBe('lista')
    expect(readCatalogView('bpm_local_csrf=abc; outro=1')).toBe('lista')
  })
  it('lê cartoes e lista entre outros cookies', () => {
    expect(readCatalogView('catalogo_visualizacao=cartoes')).toBe('cartoes')
    expect(readCatalogView('a=1; catalogo_visualizacao=cartoes; b=2')).toBe('cartoes')
    expect(readCatalogView('catalogo_visualizacao=lista')).toBe('lista')
  })
  it('valor vazio ou inválido cai em lista', () => {
    expect(readCatalogView('catalogo_visualizacao=')).toBe('lista')
    expect(readCatalogView('catalogo_visualizacao=grade')).toBe('lista')
    expect(readCatalogView('catalogo_visualizacao=CARTOES')).toBe('lista')
    expect(readCatalogView('outro_catalogo_visualizacao=cartoes')).toBe('lista')
  })
  it('grava com Path=/, 1 ano, SameSite=Lax; sem Secure em http', () => {
    const writes: string[] = []
    const desc = Object.getOwnPropertyDescriptor(Document.prototype, 'cookie') ?? Object.getOwnPropertyDescriptor(document, 'cookie')
    Object.defineProperty(document, 'cookie', { configurable: true, get: () => '', set: (v: string) => { writes.push(v) } })
    try {
      writeCatalogView('cartoes')
    } finally {
      delete (document as { cookie?: string }).cookie
      if (desc) Object.defineProperty(Document.prototype, 'cookie', desc)
    }
    expect(writes).toEqual(['catalogo_visualizacao=cartoes; Path=/; Max-Age=31536000; SameSite=Lax'])
    expect(writes[0]).not.toContain('HttpOnly')
  })
  it('grava e lê de volta de verdade', () => {
    writeCatalogView('cartoes')
    expect(readCatalogView()).toBe('cartoes')
    writeCatalogView('lista')
    expect(readCatalogView()).toBe('lista')
  })
  it('em https acrescenta Secure', () => {
    const writes: string[] = []
    const desc = Object.getOwnPropertyDescriptor(Document.prototype, 'cookie')
    Object.defineProperty(document, 'cookie', { configurable: true, get: () => '', set: (v: string) => { writes.push(v) } })
    const loc = Object.getOwnPropertyDescriptor(window, 'location')!
    Object.defineProperty(window, 'location', { configurable: true, value: { protocol: 'https:' } })
    try {
      writeCatalogView('lista')
    } finally {
      Object.defineProperty(window, 'location', loc)
      delete (document as { cookie?: string }).cookie
      if (desc) Object.defineProperty(Document.prototype, 'cookie', desc)
    }
    expect(writes[0]).toBe('catalogo_visualizacao=lista; Path=/; Max-Age=31536000; SameSite=Lax; Secure')
  })
})
