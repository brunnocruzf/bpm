/** Texto devolvido pelo agente: só parágrafos e listas simples ("- item"). Nunca HTML: a tela escapa tudo. */
export type TextBlock = { kind: 'p'; text: string } | { kind: 'ul'; items: string[] }

export function textBlocks(text: string | null | undefined): TextBlock[] {
  const blocks: TextBlock[] = []
  for (const raw of (text ?? '').replace(/\r\n/g, '\n').split(/\n{2,}/)) {
    const lines = raw.split('\n').map((l) => l.trim()).filter(Boolean)
    let para: string[] = []
    let list: string[] = []
    const flushPara = () => { if (para.length) blocks.push({ kind: 'p', text: para.join(' ') }); para = [] }
    const flushList = () => { if (list.length) blocks.push({ kind: 'ul', items: list }); list = [] }
    for (const line of lines) {
      const m = /^(?:[-*•]|\d+[.)])\s+(.*)$/.exec(line)
      if (m) { flushPara(); list.push(m[1]) } else { flushList(); para.push(line) }
    }
    flushPara()
    flushList()
  }
  return blocks
}
