/** Texto do roteiro: só `**negrito**`. A tela monta os nós; nunca HTML solto. */
export type Piece = { text: string; bold: boolean }

export function pieces(text: string): Piece[] {
  return text.split('**').map((t, i) => ({ text: t, bold: i % 2 === 1 })).filter((p) => p.text !== '')
}

/** O mesmo texto sem as marcas, para leitores de tela e para testes. */
export const plain = (text: string) => text.split('**').join('')
