import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { Editor } from '@tiptap/core'
import { describe, expect, it } from 'vitest'
import { editorExtensions } from './editorExtensions'
import { comparable, editorMarkdown, isLossless, loadMarkdown, roundTrip, sameMarkdown } from './markdownIO'

// Raiz dos guias importados pela API (a mesma cópia que a Base carrega como versão 1).
const ROOT = join(__dirname, '../../../api/resources/docs')

function markdownFiles(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const path = join(dir, name)
    return statSync(path).isDirectory() ? markdownFiles(path) : name.endsWith('.md') ? [path] : []
  })
}

describe('ida e volta do editor visual com os guias importados (só espaços podem mudar)', () => {
  const files = markdownFiles(ROOT)

  it('encontra os 13 guias importados', () => {
    expect(files.length).toBe(13)
  })

  // na segunda volta o editor muda a estrutura de lista aninhada com imagem ou texto depois (item numerado): só Markdown
  const ONLY_MARKDOWN = ['guia-consumir-formulario.md', 'guia-mapeamentos-e-mock.md']

  for (const file of files) {
    const only = ONLY_MARKDOWN.some((name) => file.endsWith(name))
    it(`${file.replace(ROOT, '')} ${only ? 'é detectado como "só Markdown"' : 'volta igual, nas duas voltas'}`, () => {
      const source = readFileSync(file, 'utf8')
      expect(comparable(roundTrip(source))).toBe(comparable(source))
      expect(isLossless(source)).toBe(!only)
    })
  }
})

describe('texto que o editor visual não reproduz fielmente', () => {
  it('HTML cru não é "sem perda": a página fica só em Markdown', () => {
    expect(isLossless('Texto\n\n<div class="x">bloco</div>\n')).toBe(false)
  })

  it('comparação ignora espaços, mas não ignora texto nem parágrafos', () => {
    expect(sameMarkdown('| a | b |\n|---|---|\n| 1 | 2 |\n', '| a | b |\n| --- | --- |\n| 1 | 2 |')).toBe(true)
    expect(sameMarkdown('um\n\ndois', 'um dois')).toBe(false)
    expect(sameMarkdown('um', 'uma')).toBe(false)
  })

  it('carregar Markdown no editor e ler de volta mantém títulos, negrito, lista e link', () => {
    const editor = new Editor({ extensions: editorExtensions() })
    loadMarkdown(editor, '## Título\n\nTexto **forte** e [link](https://exemplo.com).\n\n- um\n- dois\n')
    const out = editorMarkdown(editor)
    editor.destroy()
    expect(out).toContain('## Título')
    expect(out).toContain('**forte**')
    expect(out).toContain('[link](https://exemplo.com)')
    expect(out).toMatch(/- um\n- dois/)
  })
})
