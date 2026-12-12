import { Markdown } from '@tiptap/markdown'
import Image from '@tiptap/extension-image'
import Placeholder from '@tiptap/extension-placeholder'
import { Table, TableCell, TableHeader, TableRow } from '@tiptap/extension-table'
import StarterKit from '@tiptap/starter-kit'
import type { Extensions } from '@tiptap/core'

/**
 * Extensões do editor visual da Base de conhecimento. O texto continua sendo Markdown: o que o editor não representa
 * não pode ser alterado em silêncio, por isso só entram os blocos que o leitor (docs/markdown.ts) também desenha.
 */
export function editorExtensions(placeholder = ''): Extensions {
  return [
    StarterKit.configure({
      heading: { levels: [1, 2, 3] },
      // links só abrem fora do editor; sem autolink para não criar link sem o autor pedir
      link: { openOnClick: false, autolink: false, linkOnPaste: false },
    }),
    Table,
    TableRow,
    TableHeader,
    TableCell,
    Image,
    Markdown,
    ...(placeholder ? [Placeholder.configure({ placeholder })] : []),
  ]
}
