import type { DocHistoryItem } from './types'

/** Pílula da área de cada evento do histórico. Desfazer e "voltar a um ponto" chegam com `area: 'history'`. */
export const AREA_PILL: Record<DocHistoryItem['area'], { label: string; tone: string }> = {
  diagram: { label: 'Diagrama', tone: 'violet' },
  doc: { label: 'Documentação do fluxo', tone: 'blue' },
  elems: { label: 'Elementos', tone: 'brand' },
  edit: { label: 'Edição', tone: 'neutral' },
  history: { label: 'Histórico', tone: 'neutral' },
}

export const areaPill = (area: string) => AREA_PILL[area as DocHistoryItem['area']] ?? AREA_PILL.edit
