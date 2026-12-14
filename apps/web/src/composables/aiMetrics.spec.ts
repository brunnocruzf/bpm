import { describe, expect, it } from 'vitest'
import { daysInRange, fillDays, fmtDuration, fmtMoney, fmtPct, fmtPrice, fmtTokens, parsePrice, presetRange, rangeError } from './aiMetrics'

describe('períodos da medição', () => {
  it('30 dias contam hoje: de hoje-29 até hoje, no fuso local', () => {
    expect(presetRange(30, new Date(2026, 11, 9))).toEqual({ from: '2026-11-10', to: '2026-12-09' })
    expect(presetRange(7, new Date(2026, 11, 9))).toEqual({ from: '2026-12-03', to: '2026-12-09' })
    expect(daysInRange('2026-11-10', '2026-12-09')).toBe(30)
  })
  it('personalizado: até 400 dias, ordem certa e as duas datas', () => {
    expect(rangeError('2026-01-01', '2026-02-01')).toBe('')
    expect(rangeError('2025-11-02', '2026-12-09')).toBe('O período pode ter no máximo 400 dias. Este tem 403.')
    expect(rangeError('2025-11-05', '2026-12-09')).toBe('')
    expect(rangeError('2026-03-01', '2026-02-01')).toBe('A data final não pode ser anterior à inicial.')
    expect(rangeError('', '2026-02-01')).toBe('Informe as duas datas.')
  })
  it('preenche os dias sem pedido com zero (a API devolve só os dias com pedido)', () => {
    const bars = fillDays({ period: { from: '2026-12-01', to: '2026-12-04' }, byDay: [{ date: '2026-12-02', requests: 5, applied: 3, invalid: 1, inputTokens: 0, outputTokens: 0 }] })
    expect(bars.map((b) => [b.date, b.requests, b.applied])).toEqual([['2026-12-01', 0, 0], ['2026-12-02', 5, 3], ['2026-12-03', 0, 0], ['2026-12-04', 0, 0]])
  })
})

describe('formatação dos números', () => {
  it('percentual, com divisor zero como "—"', () => {
    expect(fmtPct(0.63)).toBe('63%')
    expect(fmtPct(0)).toBe('0%')
    expect(fmtPct(null)).toBe('—')
  })
  it('tokens: mi, mil e número cheio', () => {
    expect(fmtTokens(3_900_000)).toBe('3,9 mi')
    expect(fmtTokens(710_000)).toBe('710 mil')
    expect(fmtTokens(850)).toBe('850')
  })
  it('tempo por faixa: segundos, decimal e minutos', () => {
    expect(fmtDuration(5000)).toBe('5 s')
    expect(fmtDuration(8400)).toBe('8,4 s')
    expect(fmtDuration(300_000)).toBe('5 min')
    expect(fmtDuration(null)).toBe('—')
  })
  it('custo em reais e dólares; sem preço (null) é "—"', () => {
    expect(fmtMoney({ amount: 111.75, currency: 'BRL' }).replace(/\s/g, ' ')).toBe('R$ 111,75')
    expect(fmtMoney({ amount: 2.5, currency: 'USD' }).replace(/\s/g, ' ')).toBe('US$ 2,50')
    expect(fmtMoney(null)).toBe('—')
  })
})

describe('preço digitado', () => {
  it('lê pt-BR e ponto decimal; vazio é null; fora de 0 a 1.000.000 ou texto é NaN', () => {
    expect(parsePrice('15,00')).toBe(15)
    expect(parsePrice('15.5')).toBe(15.5)
    expect(parsePrice('1.234,50')).toBe(1234.5)
    expect(parsePrice('  ')).toBeNull()
    expect(parsePrice('0')).toBe(0)
    expect(Number.isNaN(parsePrice('abc'))).toBe(true)
    expect(Number.isNaN(parsePrice('-3'))).toBe(true)
    expect(Number.isNaN(parsePrice('1.000.001'))).toBe(true)
  })
  it('mostra o preço salvo com vírgula e duas casas', () => {
    expect(fmtPrice(15)).toBe('15,00')
    expect(fmtPrice(null)).toBe('')
  })
})
