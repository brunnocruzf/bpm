/**
 * Texto devolvido pelo agente: parágrafos, listas simples ("- item") e títulos curtos ("### Título" ou uma linha só em
 * "**negrito**", board 18 do F04). Nunca HTML: a tela escapa tudo; as marcas de negrito saem do texto.
 */
export type TextBlock = { kind: 'p'; text: string } | { kind: 'ul'; items: string[] } | { kind: 'h'; text: string }

const plain = (s: string) => s.replace(/\*\*(.+?)\*\*/g, '$1')

export function textBlocks(text: string | null | undefined): TextBlock[] {
  const blocks: TextBlock[] = []
  for (const raw of (text ?? '').replace(/\r\n/g, '\n').split(/\n{2,}/)) {
    const lines = raw.split('\n').map((l) => l.trim()).filter(Boolean)
    let para: string[] = []
    let list: string[] = []
    const flushPara = () => { if (para.length) blocks.push({ kind: 'p', text: plain(para.join(' ')) }); para = [] }
    const flushList = () => { if (list.length) blocks.push({ kind: 'ul', items: list }); list = [] }
    for (const line of lines) {
      const h = /^#{1,4}\s+(.+?)\s*#*$/.exec(line) ?? /^\*\*([^*]+?)\*\*:?$/.exec(line)
      if (h) { flushPara(); flushList(); blocks.push({ kind: 'h', text: plain(h[1]).replace(/:$/, '').trim() }); continue }
      const m = /^(?:[-*•]|\d+[.)])\s+(.*)$/.exec(line)
      if (m) { flushPara(); list.push(plain(m[1])) } else { flushList(); para.push(line) }
    }
    flushPara()
    flushList()
  }
  return blocks
}
