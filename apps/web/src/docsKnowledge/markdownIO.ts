import { Editor } from '@tiptap/core'
import MarkdownIt from 'markdown-it'
import { editorExtensions } from './editorExtensions'

/**
 * Remove escapes que o serializador acrescenta sem necessidade (`CPF\_CNPJ`, `lines\[\]`): o leitor mostra o mesmo
 * texto com ou sem eles, e o Markdown gravado não deve mudar por o autor só ter aberto a página no editor visual.
 */
export function cleanEscapes(markdown: string): string {
  return markdown
    .replace(/(\w)\\_(?=\w)/g, '$1_')
    .replace(/\\\[([^\\[\]\n]*)\\\](?![(:[])/g, '[$1]')
}

/**
 * Tabelas compactas, como nos arquivos originais: `| Campo | O que colocar |` e `|---|---|`, sem preencher a largura da
 * célula (o serializador do editor alinha as colunas com espaços e traços, o que quebra em várias linhas no Markdown).
 */
export function compactTables(markdown: string): string {
  let fenced = false
  return markdown
    .split('\n')
    .map((line) => {
      if (/^\s*(```|~~~)/.test(line)) fenced = !fenced
      const trimmed = line.trim()
      if (fenced || !trimmed.startsWith('|') || !trimmed.endsWith('|') || trimmed.length < 2) return line
      const cells = trimmed.slice(1, -1).split(/(?<!\\)\|/).map((c) => c.trim())
      if (cells.every((c) => /^:?-{3,}:?$/.test(c))) {
        return `|${cells.map((c) => `${c.startsWith(':') ? ':' : ''}---${c.endsWith(':') ? ':' : ''}`).join('|')}|`
      }
      return `| ${cells.join(' | ')} |`
    })
    .join('\n')
}

/**
 * Um espaço solto no começo de um parágrafo (depois de linha em branco) não aparece na leitura, mas depois de uma lista
 * o Markdown o relê como continuação do último item. Só 1 espaço: lista usa 2 ou mais, então nada válido é tocado.
 */
export function trimStraySpace(markdown: string): string {
  let fenced = false
  let afterBlank = false
  return markdown
    .split('\n')
    .map((line) => {
      if (/^\s*(```|~~~)/.test(line)) fenced = !fenced
      const out = !fenced && afterBlank && /^ \S/.test(line) ? line.slice(1) : line
      afterBlank = line.trim() === ''
      return out
    })
    .join('\n')
}

/** Markdown do editor visual, pronto para gravar. */
export function editorMarkdown(editor: Editor): string {
  return `${trimStraySpace(compactTables(cleanEscapes(editor.getMarkdown()))).trimEnd()}\n`
}

/**
 * O título da página é só o campo Título: o corpo não carrega o `# Título` do arquivo importado. O leitor já esconde
 * esse H1 e usa o campo, então tirar da edição não muda o que se vê.
 */
export function stripTitle(markdown: string): string {
  return markdown.replace(/^\s*# [^\n]*(\n+|$)/, '')
}

/** Troca o conteúdo do editor visual por um texto em Markdown (sem entrar no histórico de desfazer). */
export function loadMarkdown(editor: Editor, markdown: string): void {
  editor.commands.setContent(markdown, { contentType: 'markdown', emitUpdate: false })
}

const reader = new MarkdownIt({ html: false, linkify: false })

/**
 * Forma comparável: o que o leitor (markdown-it, o mesmo de docs/markdown.ts) mostra. Só a forma de escrever pode
 * mudar: recuo de lista, alinhamento de tabela, linhas em branco, lista solta ou compacta.
 */
export function comparable(markdown: string): string {
  const tokens = reader.parse(markdown.replace(/\r\n/g, '\n'), {})
  // dentro de item de lista, parágrafo separado e texto corrido mostram o mesmo (lista solta x compacta)
  let depth = 0
  for (const token of tokens) {
    if (token.type === 'list_item_open') depth++
    else if (token.type === 'list_item_close') depth--
    else if (depth > 0 && (token.type === 'paragraph_open' || token.type === 'paragraph_close')) token.hidden = true
  }
  return reader.renderer
    .render(tokens, reader.options, {})
    .replace(/\s*(<\/?(?:img|blockquote|ul|ol|li|table|thead|tbody|tr|th|td|pre|hr|h[1-6])\b[^>]*>)\s*/g, '$1')
    .replace(/\s+/g, ' ')
    .trim()
}

export function sameMarkdown(a: string, b: string): boolean {
  return comparable(a) === comparable(b)
}

/** Abre o texto no editor visual e devolve o Markdown que ele gravaria. */
export function roundTrip(markdown: string): string {
  const editor = new Editor({ extensions: editorExtensions(), content: markdown, contentType: 'markdown' })
  try {
    return editorMarkdown(editor)
  } finally {
    editor.destroy()
  }
}

/**
 * O editor visual reproduz este texto sem mudar nada além da forma de escrever, também na segunda vez (quem abre uma
 * página já editada e grava de novo não pode perder nada)? Senão, a página só deve ser editada em Markdown.
 */
export function isLossless(markdown: string): boolean {
  const once = roundTrip(markdown)
  return sameMarkdown(once, markdown) && sameMarkdown(roundTrip(once), markdown)
}
