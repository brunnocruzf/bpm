import { describe, expect, it } from 'vitest'
import { textBlocks } from './agentText'

/** F04 (board 18, revisão do Designer): o texto explicativo do agente vira parágrafos, listas e títulos, sem marcas de negrito. */
describe('textBlocks', () => {
  it('linhas contínuas viram um parágrafo único, com as marcas de negrito tiradas', () => {
    expect(textBlocks('A etapa **Conferência** não tem saída.\nDica: ligue-a ao Fim.')).toEqual([{ kind: 'p', text: 'A etapa Conferência não tem saída. Dica: ligue-a ao Fim.' }])
  })

  it('linhas vazias separam parágrafos', () => {
    expect(textBlocks('Primeiro parágrafo.\n\nSegundo parágrafo.')).toEqual([
      { kind: 'p', text: 'Primeiro parágrafo.' },
      { kind: 'p', text: 'Segundo parágrafo.' },
    ])
  })

  it('- * • e números iniciam lista, e o parágrafo anterior termina antes dela', () => {
    expect(textBlocks('O que costuma resolver:\n- Ligar a etapa ao Fim.\n* Apontar ao fim certo\n• pela raia\n2) Ou pelo formulário')).toEqual([
      { kind: 'p', text: 'O que costuma resolver:' },
      { kind: 'ul', items: ['Ligar a etapa ao Fim.', 'Apontar ao fim certo', 'pela raia', 'Ou pelo formulário'] },
    ])
  })

  it('títulos em ### e em linha só de negrito saem do texto e terminam a lista aberta', () => {
    expect(textBlocks('- Um\n- Dois\n### O que faz depois\n**Resumo**\n- Continua em lista')).toEqual([
      { kind: 'ul', items: ['Um', 'Dois'] },
      { kind: 'h', text: 'O que faz depois' },
      { kind: 'h', text: 'Resumo' },
      { kind: 'ul', items: ['Continua em lista'] },
    ])
  })

  it('título com dois pontos perde os dois pontos; negrito no meio da linha não vira título', () => {
    expect(textBlocks('**O que costuma resolver:**\n- Ligar a etapa ao Fim.')).toEqual([
      { kind: 'h', text: 'O que costuma resolver' },
      { kind: 'ul', items: ['Ligar a etapa ao Fim.'] },
    ])
    expect(textBlocks('Veja **o termo** no meio da linha.')).toEqual([{ kind: 'p', text: 'Veja o termo no meio da linha.' }])
  })

  it('texto nulo ou vazio não gera blocos; CRLF é tratado como quebra', () => {
    expect(textBlocks(null)).toEqual([])
    expect(textBlocks(undefined)).toEqual([])
    expect(textBlocks('')).toEqual([])
    expect(textBlocks('Uma linha.\r\n\r\nOutra linha.')).toEqual([
      { kind: 'p', text: 'Uma linha.' },
      { kind: 'p', text: 'Outra linha.' },
    ])
  })
})
