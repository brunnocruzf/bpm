import { describe, expect, it } from 'vitest'
import { addLabel, datagridForm, datagridHtml, minRows, removeDisabled, rowCountText } from './gridTemplates'

const column = (key: string, label: string, extra: Record<string, unknown> = {}) => ({ key, label, ...extra })

function ctx(overrides: Record<string, unknown> = {}, rows = 2) {
  const columns = [column('data', 'Data', { validate: { required: true } }), column('motivo', 'Motivo', { tooltip: 'Por que o ponto mudou.' })]
  return {
    component: { label: 'Ocorrência Ponto', addAnother: 'Adicionar ocorrência', validate: { required: true } },
    datagridKey: 'datagrid-oc', key: 'oc', tabIndex: 0, hasHeader: true, columns, hasExtraColumn: true, hasRemoveButtons: true, hasAddButton: true,
    hasGroups: false, groups: [], builder: false, readOnly: false, numColumns: 3, canAddColumn: false, placeholder: '',
    rows: Array.from({ length: rows }, (_, i) => ({ data: `<input data-row="${i}">`, motivo: `<input data-motivo="${i}">` })),
    t: (s: string) => s, iconClass: (n: string) => `bi bi-${n}`,
    ...overrides,
  }
}

describe('contagem de linhas e botão de adicionar', () => {
  it('"1 linha" e "N linhas"', () => {
    expect(rowCountText(1)).toBe('1 linha')
    expect(rowCountText(0)).toBe('0 linhas')
    expect(rowCountText(7)).toBe('7 linhas')
  })

  it('o botão usa o texto que o designer escolheu; sem ele, "Adicionar linha"', () => {
    expect(addLabel({ addAnother: 'Adicionar ação' })).toBe('Adicionar ação')
    expect(addLabel({ addAnother: '' })).toBe('Adicionar linha')
    expect(addLabel({ addAnother: '   ' })).toBe('Adicionar linha')
    expect(addLabel({})).toBe('Adicionar linha')
  })
})

describe('lixeira da única linha', () => {
  it('fica desabilitada só com uma linha e repetidor que exige no mínimo uma', () => {
    expect(removeDisabled({ validate: { required: true } }, 1)).toBe(true)
    expect(removeDisabled({ validate: { minLength: 1 } }, 1)).toBe(true)
    expect(removeDisabled({ validate: { required: true } }, 2)).toBe(false)
    expect(removeDisabled({ validate: {} }, 1)).toBe(false)
    expect(removeDisabled({}, 1)).toBe(false)
  })

  it('o mínimo é o maior entre minLength e "obrigatório"', () => {
    expect(minRows({ validate: { required: true, minLength: 3 } })).toBe(3)
    expect(minRows({ validate: { required: true } })).toBe(1)
    expect(minRows({})).toBe(0)
  })
})

describe('modelo do repetidor no formulário', () => {
  it('tabela com cabeçalho de verdade, sem as bordas do Bootstrap, e coluna "Ações" oculta para leitores de tela', () => {
    const html = datagridForm(ctx())
    expect(html).not.toContain('table-bordered')
    expect(html).toContain('<th scope="col" class="field-required">Data</th>')
    expect(html).toContain('<span class="visually-hidden">Ações</span>')
    expect(html).toContain('data-label="Data *"')
    expect(html).toContain('data-label="Motivo"')
  })

  it('cada linha tem a lixeira só com ícone e o número da linha no nome acessível; os refs do Form.io continuam', () => {
    const html = datagridForm(ctx({}, 3))
    expect(html).toContain('aria-label="Remover linha 1"')
    expect(html).toContain('aria-label="Remover linha 3"')
    expect(html).toContain('ref="datagrid-oc-removeRow"')
    expect(html).toContain('ref="datagrid-oc-addRow"')
    expect(html).toContain('ref="datagrid-oc-tbody"')
    expect(html).toContain('ref="liveRegion"')
    expect(html).not.toMatch(/btn-secondary|btn-primary/)
  })

  it('rodapé com o texto do designer e a contagem', () => {
    expect(datagridForm(ctx({}, 2))).toContain('<span>Adicionar ocorrência</span>')
    expect(datagridForm(ctx({}, 2))).toContain('>2 linhas<')
    expect(datagridForm(ctx({}, 1))).toContain('>1 linha<')
    expect(datagridForm(ctx({ component: { label: 'X', addAnother: '' } }, 1))).toContain('<span>Adicionar linha</span>')
  })

  it('a única linha de um repetidor obrigatório: lixeira desabilitada, com o nome que explica', () => {
    const html = datagridForm(ctx({}, 1))
    expect(html).toContain('aria-label="Remover linha 1 (indisponível: é a única linha)"')
    expect(html).toMatch(/formio-button-remove-row"[^>]*disabled/)
    expect(datagridForm(ctx({ component: { label: 'X', addAnother: 'A', validate: {} } }, 1))).not.toMatch(/formio-button-remove-row"[^>]*disabled/)
  })

  it('somente leitura: sem lixeira, sem coluna de ações e sem rodapé', () => {
    const html = datagridForm(ctx({ readOnly: true, hasExtraColumn: false, hasRemoveButtons: false, hasAddButton: false }))
    expect(html).not.toContain('formio-button-remove-row')
    expect(html).not.toContain('tm-grid-foot')
    expect(html).not.toContain('Ações')
    expect(html).toContain('data-row="0"')
  })

  it('construtor: sem rodapé; a coluna com o espaço para soltar componentes continua', () => {
    const html = datagridForm(ctx({ builder: true, canAddColumn: true, placeholder: '<div>soltar</div>', hasRemoveButtons: false, rows: [{}] }))
    expect(html).not.toContain('tm-grid-foot')
    expect(html).toContain('<td ref="oc-container"><div>soltar</div></td>')
  })

  it('o tooltip da coluna é um botão focável com nome', () => {
    expect(datagridForm(ctx())).toContain('role="button" tabindex="0" aria-label="Ajuda sobre Motivo"')
  })

  it('o texto das colunas (digitado pelo designer) não vira HTML no rótulo do cartão do celular', () => {
    const html = datagridForm(ctx({ columns: [column('a', '"><img src=x onerror=alert(1)>')] }))
    expect(html).not.toContain('data-label=""><img')
    expect(html).toContain('data-label="&quot;&gt;&lt;img')
  })

  it('o asterisco das colunas obrigatórias vai no nome da coluna do cartão (o de dentro do campo fica escondido)', () => {
    const html = datagridForm(ctx())
    expect(html).toContain('data-label="Data *"')
    expect(html).toContain('data-label="Motivo"')
  })

  it('opções do repetidor que continuam valendo: reordenar, colunas de mesma largura e impedir incluir e remover', () => {
    const reorder = datagridForm(ctx({ component: { label: 'X', addAnother: 'A', reorder: true } }))
    expect(reorder).toContain('formio-drag-button')
    expect(reorder).toContain('<th scope="col"></th>')
    expect(datagridForm(ctx({ component: { label: 'X', addAnother: 'A', layoutFixed: true } }))).toContain('table-layout: fixed')
    expect(datagridForm(ctx({}))).not.toContain('table-layout')
    const locked = datagridForm(ctx({ hasExtraColumn: false, hasRemoveButtons: false, hasAddButton: false }))
    expect(locked).not.toContain('formio-button-remove-row')
    expect(locked).not.toContain('formio-button-add-row')
  })

  it('o modo HTML (somente leitura sem controles) usa a mesma tabela', () => {
    const html = datagridHtml(ctx())
    expect(html).toContain('tm-grid-table')
    expect(html).toContain('scope="col"')
    expect(html).not.toContain('tm-grid-foot')
    expect(html).not.toContain('Ações')
  })
})
