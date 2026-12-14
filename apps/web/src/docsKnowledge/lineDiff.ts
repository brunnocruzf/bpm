export type DiffLine = { kind: 'same' | 'add' | 'del'; text: string }

// acima disto a tabela de comparação não cabe na memória com folga: mostra tudo como trocado
const MAX_CELLS = 4_000_000

/**
 * Chave de comparação de uma linha: o editor visual realinha tabelas e recua listas, e isso não é mudança de texto.
 * Espaços repetidos, alinhamento de tabela e o tamanho da linha separadora não contam.
 */
const key = (line: string) => line.replace(/-{3,}/g, '---').replace(/\s*\|\s*/g, '|').replace(/\s+/g, ' ').trim()

const lines = (text: string) => text.replace(/\r\n/g, '\n').split('\n').filter((l) => l.trim() !== '')

type Row = { key: string; text: string }
const rows = (text: string): Row[] => lines(text).map((l) => ({ key: key(l), text: l }))

/**
 * Diferença por linhas (acrescentadas e removidas), sem contar linhas em branco nem só espaçamento.
 * Linhas iguais mostram o texto novo; removidas mostram o antigo.
 */
export function lineDiff(before: string, after: string): DiffLine[] {
  const a = rows(before)
  const b = rows(after)
  let start = 0
  while (start < a.length && start < b.length && a[start].key === b[start].key) start++
  let endA = a.length
  let endB = b.length
  while (endA > start && endB > start && a[endA - 1].key === b[endB - 1].key) {
    endA--
    endB--
  }
  const head = b.slice(0, start).map((r): DiffLine => ({ kind: 'same', text: r.text }))
  const tail = b.slice(endB).map((r): DiffLine => ({ kind: 'same', text: r.text }))
  return [...head, ...middle(a.slice(start, endA), b.slice(start, endB)), ...tail]
}

function middle(a: Row[], b: Row[]): DiffLine[] {
  const del = (r: Row): DiffLine => ({ kind: 'del', text: r.text })
  const add = (r: Row): DiffLine => ({ kind: 'add', text: r.text })
  if (a.length === 0 || b.length === 0 || a.length * b.length > MAX_CELLS) return [...a.map(del), ...b.map(add)]
  // maior subsequência comum, de trás para frente
  const width = b.length + 1
  const table = new Uint32Array((a.length + 1) * width)
  for (let i = a.length - 1; i >= 0; i--) {
    for (let j = b.length - 1; j >= 0; j--) {
      table[i * width + j] = a[i].key === b[j].key ? table[(i + 1) * width + j + 1] + 1 : Math.max(table[(i + 1) * width + j], table[i * width + j + 1])
    }
  }
  const out: DiffLine[] = []
  let i = 0
  let j = 0
  while (i < a.length && j < b.length) {
    if (a[i].key === b[j].key) {
      out.push({ kind: 'same', text: b[j].text })
      i++
      j++
    } else if (table[(i + 1) * width + j] >= table[i * width + j + 1]) {
      out.push(del(a[i++]))
    } else {
      out.push(add(b[j++]))
    }
  }
  while (i < a.length) out.push(del(a[i++]))
  while (j < b.length) out.push(add(b[j++]))
  return out
}

/** Só o que mudou, com algumas linhas de contexto em volta (para o diálogo Publicar e o de conflito). */
export function changedHunks(all: DiffLine[], context = 1): DiffLine[] {
  const keep = Array.from({ length: all.length }, () => false)
  all.forEach((line, i) => {
    if (line.kind === 'same') return
    for (let k = Math.max(0, i - context); k <= Math.min(all.length - 1, i + context); k++) keep[k] = true
  })
  return all.filter((_, i) => keep[i])
}

export function hasChanges(all: DiffLine[]): boolean {
  return all.some((line) => line.kind !== 'same')
}
