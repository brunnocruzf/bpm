import { describe, expect, it } from 'vitest'
import { fmtDateOnly } from './format'

describe('fmtDateOnly (data pura do servidor)', () => {
  it('troca AAAA-MM-DD por dd/mm/aaaa sem deslocar o dia pelo fuso', () => {
    expect(fmtDateOnly('2027-01-15')).toBe('15/01/2027')
    expect(fmtDateOnly('2026-12-01')).toBe('01/12/2026')
    // new Date('2027-01-01') é meia-noite UTC: no Brasil (UTC-3) viraria 31/12/2026
    expect(fmtDateOnly('2027-01-01')).toBe('01/01/2027')
  })

  it('vazio vira traço e o que não é data pura volta como veio', () => {
    expect(fmtDateOnly(null)).toBe('—')
    expect(fmtDateOnly(undefined)).toBe('—')
    expect(fmtDateOnly('')).toBe('—')
    expect(fmtDateOnly('   ')).toBe('—')
    expect(fmtDateOnly('depois do verão')).toBe('depois do verão')
  })
})
