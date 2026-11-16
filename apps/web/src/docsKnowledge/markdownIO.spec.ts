import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { Editor } from '@tiptap/core'
import { describe, expect, it } from 'vitest'
import { editorExtensions } from './editorExtensions'
import { compactTables, editorMarkdown, isLossless, loadMarkdown, stripTitle, trimStraySpace } from './markdownIO'

describe('compactTables', () => {
  it('tira o preenchimento: "| Campo | O que colocar |" e "|---|---|"', () => {
    const padded = '| Campo                 | O que colocar                  |\n| --------------------- | ------------------------------ |\n| **Nome**              | O que ela decide               |\n'
    expect(compactTables(padded)).toBe('| Campo | O que colocar |\n|---|---|\n| **Nome** | O que ela decide |\n')
  })

  it('mantém o alinhamento da coluna (dois pontos)', () => {
    expect(compactTables('| a | b | c |\n| :--- | :---: | ---: |')).toBe('| a | b | c |\n|:---|:---:|---:|')
  })

  it('não mexe em texto que parece tabela dentro de bloco de código, nem em barra escapada na célula', () => {
    const code = '```\n|  a   |  b  |\n| ---- | --- |\n```'
    expect(compactTables(code)).toBe(code)
    expect(compactTables('| x \\| y | z |')).toBe('| x \\| y | z |')
  })

  it('o editor visual grava a tabela compacta, em linhas curtas', () => {
    const editor = new Editor({ extensions: editorExtensions() })
    loadMarkdown(editor, '| Campo | O que colocar |\n|---|---|\n| Nome da regra | O que ela decide, em poucas palavras. Ex.: Alçada de aprovação do adiantamento. |\n')
    const out = editorMarkdown(editor)
    editor.destroy()
    expect(out).toContain('| Campo | O que colocar |\n|---|---|\n')
    expect(out.split('\n').every((line) => !/-{4,}/.test(line))).toBe(true)
  })

  it('guias reais: nenhuma linha separadora de tabela passa de "|---|---|..."', () => {
    const file = join(__dirname, '../../../api/resources/docs/regras-de-decisao/guia-criar-regra.md')
    const editor = new Editor({ extensions: editorExtensions(), content: readFileSync(file, 'utf8'), contentType: 'markdown' })
    const out = editorMarkdown(editor)
    editor.destroy()
    const separators = out.split('\n').filter((line) => /^\|[-:|]+\|$/.test(line))
    expect(separators.length).toBeGreaterThan(0)
    expect(separators.every((line) => /^\|(:?---:?\|)+$/.test(line))).toBe(true)
  })
})

describe('stripTitle', () => {
  it('tira o "# Título" do começo (o título da página é só o campo Título)', () => {
    expect(stripTitle('# Criar uma integração\n\nTexto.\n')).toBe('Texto.\n')
    expect(stripTitle('\n# Título\nTexto')).toBe('Texto')
  })

  it('só o H1 do começo: título 2, H1 no meio e texto sem título ficam como estão', () => {
    expect(stripTitle('## Seção\n\nTexto')).toBe('## Seção\n\nTexto')
    expect(stripTitle('Texto\n\n# Outro\n')).toBe('Texto\n\n# Outro\n')
    expect(stripTitle('#sem-espaco\n')).toBe('#sem-espaco\n')
  })

  it('é idempotente', () => {
    const once = stripTitle('# A\n\nB\n')
    expect(stripTitle(once)).toBe(once)
  })
})

describe('trimStraySpace', () => {
  it('tira 1 espaço solto no começo do parágrafo depois de linha em branco', () => {
    expect(trimStraySpace('1. a\n\n Parágrafo solto.\n')).toBe('1. a\n\nParágrafo solto.\n')
  })

  it('não mexe em recuo válido (2 ou mais espaços), em código nem em linha sem linha em branco antes', () => {
    const keep = '- item\n\n  continuação do item\n\n```\n x\n```\n1. a\n b'
    expect(trimStraySpace(keep)).toBe(keep)
  })

  it('digitar com espaço depois de uma lista numerada não quebra a volta do editor visual', () => {
    const editor = new Editor({ extensions: editorExtensions() })
    loadMarkdown(editor, '1. um\n2. dois\n')
    editor.chain().focus('end').insertContent({ type: 'paragraph', content: [{ type: 'text', text: ' Meu acréscimo.' }] }).run()
    const out = editorMarkdown(editor)
    editor.destroy()
    expect(out).toContain('\nMeu acréscimo.')
    expect(isLossless(out)).toBe(true)
  })
})
