/**
 * Repetidor (datagrid) no padrão do BPM: moldura única, cabeçalho à esquerda, linhas finas, remover só com ícone,
 * rodapé com o botão e a contagem, e cartões por linha no celular (o CSS está em styles/formio.scss, `tm-grid-*`).
 * Os refs do Form.io (`{chave}-addRow`, `-removeRow`, `-tbody`, `-row`, `-group-header`, `liveRegion`) ficam como
 * estão: o comportamento (mínimo e máximo, grupos, valores) continua sendo o do Form.io.
 */

const esc = (s: unknown) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c] as string)

/** "1 linha" / "N linhas". */
export const rowCountText = (n: number) => (n === 1 ? '1 linha' : `${n} linhas`)

/** O texto que quem desenhou o formulário escolheu; sem ele, "Adicionar linha". */
export const addLabel = (component: any): string => String(component?.addAnother ?? '').trim() || 'Adicionar linha'

/** Linhas que o repetidor exige no mínimo (obrigatório = ao menos uma). */
export const minRows = (component: any): number => Math.max(Number(component?.validate?.minLength) || 0, component?.validate?.required ? 1 : 0)

/** A lixeira da única linha fica desabilitada quando o repetidor exige no mínimo uma. */
export const removeDisabled = (component: any, rows: number): boolean => rows === 1 && minRows(component) >= 1

/** Nome da coluna no cartão do celular: o asterisco das colunas obrigatórias vem junto (o do campo fica escondido). */
const cardLabel = (col: any, label: string) => (label && col.validate?.required ? label + ' *' : label)

function header(ctx: any, hidden: (col: any) => boolean): string {
  if (!ctx.hasHeader) return ''
  const cells = ctx.columns
    .filter((col: any) => !hidden(col))
    .map((col: any) => {
      const label = col.hideLabel ? '' : ctx.t(col.label || col.title, { _userInput: true })
      const tip = col.tooltip ? ` <i ref="tooltip" role="button" tabindex="0" aria-label="Ajuda sobre ${esc(label)}" data-title="${esc(col.tooltip)}" class="${ctx.iconClass('question-sign')} text-muted" data-tooltip="${esc(col.tooltip)}"></i>` : ''
      return `<th scope="col" class="${col.validate?.required ? 'field-required' : ''}">${label}${tip}</th>`
    })
    .join('')
  const extra = ctx.hasExtraColumn ? '<th scope="col" class="tm-grid-act"><span class="visually-hidden">Ações</span></th>' : ''
  const drag = ctx.component.reorder ? '<th scope="col"></th>' : ''
  return `<thead><tr>${drag}${cells}${extra}</tr></thead>`
}

/** Repetidor do formulário que a pessoa preenche, do somente leitura (sem botões) e do construtor. */
export function datagridForm(ctx: any): string {
  const key = ctx.datagridKey
  const hidden = (col: any) => !!col.hidden && !ctx.builder
  const cols = ctx.columns.filter((c: any) => !hidden(c)).map(() => '<col>').join('')
  const rows = ctx.rows
    .map((row: any, index: number) => {
      const group = ctx.hasGroups && ctx.groups[index]
        ? `<tr ref="${key}-group-header" class="datagrid-group-header${ctx.hasToggle ? ' clickable' : ''}"><td ref="${key}-group-label" colspan="${ctx.numColumns}" class="datagrid-group-label">${ctx.groups[index].label}</td></tr>`
        : ''
      const drag = ctx.component.reorder ? `<td><button type="button" class="formio-drag-button btn btn-default bi bi-list" data-key="${key}" style="display: block; margin: 0 auto"></button></td>` : ''
      const cells = ctx.columns
        .filter((col: any) => !hidden(col))
        .map((col: any) => {
          const label = col.hideLabel ? '' : ctx.t(col.label || col.title, { _userInput: true })
          const width = col.key && col.overlay && col.overlay.width ? ` style="width: ${col.overlay.width}px"` : ''
          return `<td ref="${key}" data-label="${esc(cardLabel(col, label))}"${width}>${row[col.key]}</td>`
        })
        .join('')
      let extra = ''
      if (ctx.hasExtraColumn) {
        if (ctx.hasRemoveButtons) {
          const only = removeDisabled(ctx.component, ctx.rows.length)
          const name = only ? 'Remover linha 1 (indisponível: é a única linha)' : `Remover linha ${index + 1}`
          extra += `<td class="tm-grid-act"><button type="button" class="tm-grid-rm formio-button-remove-row" ref="${key}-removeRow" tabindex="${ctx.tabIndex}" aria-label="${name}" title="${name}"${only ? ' disabled' : ''}><i class="pi pi-trash" aria-hidden="true"></i></button></td>`
        }
        if (ctx.canAddColumn) extra += `<td ref="${ctx.key}-container">${ctx.placeholder}</td>`
      }
      return `${group}<tr ref="${key}-row">${drag}${cells}${extra}</tr>`
    })
    .join('')
  const footer = !ctx.builder && ctx.hasAddButton
    ? `<div class="tm-grid-foot"><button type="button" class="tm-grid-add formio-button-add-row" ref="${key}-addRow" tabindex="${ctx.tabIndex}"><i class="pi pi-plus" aria-hidden="true"></i><span>${esc(addLabel(ctx.component))}</span></button><span class="tm-grid-count" aria-live="polite">${rowCountText(ctx.rows.length)}</span></div>`
    : ''
  return `<div class="tm-grid"><div class="tm-grid-box"><table class="tm-grid-table datagrid-table"${ctx.component.layoutFixed || ctx.readOnly ? ' style="table-layout: fixed;"' : ''}>
<caption class="visually-hidden">${ctx.t(ctx.component.label)}</caption>
<colgroup>${ctx.component.reorder ? '<col>' : ''}${cols}${ctx.hasExtraColumn && !ctx.builder ? '<col class="extra-remove-col">' : ''}</colgroup>
${header(ctx, hidden)}<tbody ref="${key}-tbody" data-key="${key}">${rows}</tbody></table>${footer}</div></div><span class="visually-hidden" ref="liveRegion" aria-live="polite"></span>`
}

/** Repetidor no modo HTML (somente leitura sem controles): a mesma tabela, sem coluna de remover nem rodapé. */
export function datagridHtml(ctx: any): string {
  const rows = ctx.rows
    .map((row: any) => `<tr>${ctx.columns.map((col: any) => `<td ref="${ctx.datagridKey}" data-label="${esc(cardLabel(col, col.hideLabel ? '' : ctx.t(col.label || col.title, { _userInput: true })))}">${row[col.key]}</td>`).join('')}</tr>`)
    .join('')
  return `<div class="tm-grid"><div class="tm-grid-box"><table class="tm-grid-table datagrid-table"><caption class="visually-hidden">${ctx.t(ctx.component.label)}</caption>${header({ ...ctx, hasExtraColumn: false, component: { ...ctx.component, reorder: false } }, () => false)}<tbody>${rows}</tbody></table></div></div>`
}
