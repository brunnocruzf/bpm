/**
 * "Preencher campos com o resultado" da Consulta API: o `fillMap` do componente (`[{ from, to }]`, até 10 linhas),
 * que diz para qual campo do formulário vai cada dado da consulta. O JSON gravado não muda; aqui ficam as regras da
 * tela (destinos possíveis, "só no servidor", erros, "adicionar todos" e a frase-resumo).
 */
import type { FieldInfo } from './conditions'

export const MAX_FILL = 10
/** Mesmo padrão de chave do servidor (FormioSchema::KEY_PATTERN). */
export const KEY_PATTERN = /^[A-Za-z][A-Za-z0-9_]{0,62}$/

export interface SourceField { key: string; label: string; serverOnly?: boolean }
export interface FillRow { from: string; to: string }

export interface FillProblem {
  row: number
  part: 'from' | 'to'
  /** o campo de destino deixou de existir (aviso âmbar; também bloqueia o salvamento) */
  gone?: boolean
  message: string
}

export interface SummaryPart { text: string; strong?: boolean }

/** Enquanto a API não manda `serverOnly`, vale a lista fixa: os IDs internos da consulta de colaborador. */
export const SERVER_ONLY_FALLBACK = ['userId', 'managerUserId']

export const isServerOnly = (f: SourceField | undefined) => !!f && (f.serverOnly ?? SERVER_ONLY_FALLBACK.includes(f.key))

export function readRows(raw: unknown): FillRow[] {
  if (!Array.isArray(raw)) return []
  return raw.filter((r) => r && typeof r === 'object').map((r: any) => ({ from: String(r.from ?? ''), to: String(r.to ?? '') }))
}

export const writeRows = (rows: FillRow[]): FillRow[] => rows.map((r) => ({ from: r.from, to: r.to }))

/** O destino é o nome interno de um dado "só no servidor": a chave não é de campo nenhum do formulário. */
export function isServerTarget(row: FillRow, sources: SourceField[], fields: FieldInfo[]): boolean {
  return !!row.to && isServerOnly(sources.find((s) => s.key === row.from)) && !fields.some((f) => f.key === row.to)
}

/** Chave interna sugerida: a do próprio dado; com outro campo ou outra linha já usando, acrescenta um número. */
export function suggestServerKey(dado: string, fields: FieldInfo[], rows: FillRow[]): string {
  const used = new Set([...fields.map((f) => f.key), ...rows.map((r) => r.to)])
  if (!used.has(dado)) return dado
  for (let n = 2; ; n++) if (!used.has(dado + n)) return dado + n
}

export function validateKey(key: string, fields: FieldInfo[], rows: FillRow[], ownRow: number): string | null {
  if (!KEY_PATTERN.test(key)) return 'Use só letras e números, começando por letra (até 63 caracteres).'
  if (fields.some((f) => f.key === key) || rows.some((r, i) => i !== ownRow && r.to === key)) return 'Esse nome já é de outro campo ou de outra linha.'
  return null
}

export function validateFill(rows: FillRow[], sources: SourceField[], fields: FieldInfo[]): FillProblem[] {
  const out: FillProblem[] = []
  const labelOf = (key: string) => fields.find((f) => f.key === key)?.label ?? key
  rows.forEach((r, i) => {
    const n = i + 1
    if (!r.from || !sources.some((s) => s.key === r.from)) {
      out.push({ row: i, part: 'from', message: `Linha ${n}: escolha o dado da consulta.` })
    }
    if (!r.to) {
      out.push({ row: i, part: 'to', message: `Linha ${n}: escolha o campo que será preenchido.` })
      return
    }
    const server = isServerTarget(r, sources, fields)
    if (!server && !fields.some((f) => f.key === r.to)) {
      out.push({ row: i, part: 'to', gone: true, message: `Linha ${n}: o campo "${r.to}" não existe mais neste formulário. Escolha outro campo.` })
      return
    }
    const first = rows.findIndex((o) => o.to === r.to)
    if (first !== -1 && first < i) {
      out.push({ row: i, part: 'to', message: `Linha ${n}: o campo "${labelOf(r.to)}" já recebe outro dado (linha ${first + 1}). Escolha outro campo.` })
    }
  })
  return out
}

const norm = (s: string) => s.trim().toLocaleLowerCase('pt-BR')

/** "Adicionar todos": uma linha para cada dado ainda sem linha, até 10; destino pela chave ou pelo rótulo iguais. */
export function addAll(rows: FillRow[], sources: SourceField[], fields: FieldInfo[]): FillRow[] {
  const out = writeRows(rows)
  for (const s of sources) {
    if (out.length >= MAX_FILL) break
    if (out.some((r) => r.from === s.key)) continue
    let to = ''
    if (isServerOnly(s)) {
      to = suggestServerKey(s.key, fields, out)
    } else {
      const match = fields.find((f) => f.key === s.key) ?? fields.find((f) => norm(f.label) === norm(s.label))
      if (match && !out.some((r) => r.to === match.key)) to = match.key
    }
    out.push({ from: s.key, to })
  }
  return out
}

/** "Ao consultar, A recebe X, B recebe Y e C recebe Z." Sem linha válida, sem frase. */
export function summarizeFill(rows: FillRow[], sources: SourceField[], fields: FieldInfo[]): SummaryPart[] {
  const pairs: SummaryPart[][] = []
  for (const r of rows) {
    const dado = sources.find((s) => s.key === r.from)
    if (!dado || !r.to) continue
    const target = fields.find((f) => f.key === r.to)
    if (target) pairs.push([{ text: target.label, strong: true }, { text: ' recebe ' }, { text: dado.label, strong: true }])
    else if (isServerTarget(r, sources, fields)) pairs.push([{ text: `o valor interno ${r.to}`, strong: false }, { text: ' recebe ' }, { text: dado.label, strong: true }])
  }
  if (!pairs.length) return []
  const parts: SummaryPart[] = [{ text: 'Ao consultar, ' }]
  pairs.forEach((p, i) => {
    if (i > 0) parts.push({ text: i === pairs.length - 1 ? ' e ' : ', ' })
    parts.push(...p)
  })
  parts.push({ text: '.' })
  return parts
}
