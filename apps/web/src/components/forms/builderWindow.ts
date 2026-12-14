/**
 * Janela de edição de componente do construtor no padrão do BPM: moldura (cabeçalho com o ícone do tipo,
 * abas, conteúdo que rola e rodapé fixo), pré-visualização recolhível e confirmação do sistema ao remover.
 * O CSS está em styles/formio.scss (classes `tm-cmp-*`).
 */
import { Builders, Templates } from '@formio/js'
import { datagridForm, datagridHtml } from './gridTemplates'

interface TypeInfo { icon: string; lead: string }

/** Ícone (primeicons) e apoio do cabeçalho, por tipo de componente. */
const TYPE_INFO: Record<string, TypeInfo> = {
  textfield: { icon: 'pi-align-left', lead: 'Texto de uma linha' },
  textarea: { icon: 'pi-align-justify', lead: 'Texto de várias linhas' },
  number: { icon: 'pi-hashtag', lead: 'Número' },
  checkbox: { icon: 'pi-check-square', lead: 'Marcar ou desmarcar' },
  selectboxes: { icon: 'pi-list-check', lead: 'Marcar uma ou mais opções' },
  select: { icon: 'pi-chevron-down', lead: 'Escolher uma opção numa lista' },
  radio: { icon: 'pi-stop-circle', lead: 'Escolher uma entre poucas opções' },
  email: { icon: 'pi-at', lead: 'Endereço de e-mail' },
  phoneNumber: { icon: 'pi-phone', lead: 'Número de telefone' },
  datetime: { icon: 'pi-calendar', lead: 'Data, com ou sem hora' },
  time: { icon: 'pi-clock', lead: 'Hora do dia' },
  currency: { icon: 'pi-dollar', lead: 'Valor em moeda' },
  datagrid: { icon: 'pi-table', lead: 'Repete um conjunto de campos em linhas' },
  panel: { icon: 'pi-window-maximize', lead: 'Agrupa campos sob um título' },
  columns: { icon: 'pi-objects-column', lead: 'Coloca campos lado a lado' },
  fieldset: { icon: 'pi-box', lead: 'Agrupa campos com uma legenda' },
  well: { icon: 'pi-stop', lead: 'Destaca um grupo de campos' },
  content: { icon: 'pi-file', lead: 'Texto explicativo no formulário' },
  htmlelement: { icon: 'pi-code', lead: 'Trecho de HTML no formulário' },
  axlookup: { icon: 'pi-search', lead: 'Consulta que preenche outros campos do formulário' },
  file: { icon: 'pi-paperclip', lead: 'Envio de arquivos' },
}
const DEFAULT_INFO: TypeInfo = { icon: 'pi-pencil', lead: 'Campo do formulário' }

const escapeHtml = (s: unknown) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c] as string)

/** Janela de edição (opção `builderEditForm` do template do Form.io). */
export function builderEditFormTemplate(ctx: any): string {
  const t = (text: string, opts?: object) => ctx.t(text, opts)
  const type = String(ctx.componentInfo?.schema?.type ?? ctx.componentInfo?.key ?? '')
  const info = TYPE_INFO[type] ?? DEFAULT_INFO
  const canPreview = !!(ctx.preview && ctx.preview !== 'false')
  const showPreview = !!(ctx.showPreview && canPreview)
  const previewToggle = (open: boolean) => `
    <button type="button" class="tm-cmp-btn small" ref="previewButton" ${open ? '' : 'aria-expanded="false"'}>
      <i class="pi ${open ? 'pi-eye-slash' : 'pi-eye'}" aria-hidden="true"></i><span>${open ? 'Ocultar' : 'Mostrar'}</span>
    </button>`
  return `
<div class="tm-cmp" data-tm-cmp>
  <header class="tm-cmp-head">
    <span class="tm-cmp-type" aria-hidden="true"><i class="pi ${info.icon}"></i></span>
    <div class="tm-cmp-title">
      <h2 id="tm-cmp-title">${t('component')}: ${t(ctx.componentInfo.title, { _userInput: true })}</h2>
      <small>${escapeHtml(info.lead)}</small>
    </div>
  </header>
  <div class="tm-cmp-body ${showPreview ? '' : 'no-preview'}">
    <div class="tm-cmp-form">
      ${canPreview && !showPreview ? `<div class="tm-cmp-pv-off"><span>Pré-visualização oculta</span>${previewToggle(false)}</div>` : ''}
      <div ref="editForm">${ctx.editForm}</div>
    </div>
    ${showPreview ? `
    <aside class="tm-cmp-side" data-tm-preview>
      <div class="tm-cmp-pv">
        <div class="tm-cmp-pv-h">
          <span>Pré-visualização</span>
          ${previewToggle(true)}
          <button type="button" class="tm-cmp-pv-toggle" data-tm-pv-toggle aria-expanded="false"><i class="pi pi-chevron-up" aria-hidden="true"></i><span>Pré-visualização</span></button>
        </div>
        <div class="tm-cmp-pv-b">
          <p class="tm-cmp-pv-lead">É assim que a pessoa vê o campo ao preencher o formulário.</p>
          <div class="component-preview" ref="preview">${ctx.preview}</div>
        </div>
      </div>
    </aside>` : ''}
  </div>
  <footer class="tm-cmp-foot">
    <button type="button" class="tm-cmp-btn danger" data-tm-remove aria-label="Remover campo"><i class="pi pi-trash" aria-hidden="true"></i><span>Remover campo</span></button>
    <button type="button" hidden ref="removeButton" tabindex="-1" aria-hidden="true"></button>
    <span class="tm-cmp-sp"></span>
    <button type="button" class="tm-cmp-btn" ref="cancelButton">Cancelar</button>
    <button type="button" class="tm-cmp-btn primary" ref="saveButton"><i class="pi pi-check" aria-hidden="true"></i><span>Salvar</span></button>
  </footer>
</div>`
}

/**
 * Campo na área de construção: barra de ações no canto (mover, editar, duplicar, remover), sempre alcançável pelo
 * teclado e com nome em português (inclui "Editar JSON" do componente). "Duplicar" aciona os botões ocultos de copiar e colar abaixo do Form.io.
 */
export function builderComponentTemplate(ctx: any): string {
  if (ctx.disableBuilderActions) return `<div class="builder-component" ref="dragComponent" tabindex="-1">${ctx.html}</div>`
  // barra de ferramentas com tabindex móvel: só o primeiro botão entra na ordem do Tab; as setas percorrem os outros
  let first = true
  const button = (cls: string, ref: string, label: string, icon: string, attrs = '', tip = label) =>
    `<div role="button" tabindex="${first ? ((first = false), 0) : -1}" aria-label="${label}" title="${tip}" class="tm-bc-btn component-settings-button ${cls}" ref="${ref}" ${attrs}><i class="pi ${icon}" aria-hidden="true"></i></div>`
  const canEdit = !(ctx.design && ctx.childComponent?.type === 'reviewpage') && ctx.editComponent
  return `<div class="builder-component" ref="dragComponent" tabindex="-1">
  <div class="component-btn-group tm-bc-bar" data-noattach="true" role="toolbar" aria-label="Ações do campo">
    ${button('component-settings-button-move', 'moveComponent', 'Mover campo', 'pi-arrows-alt')}
    ${canEdit ? button('component-settings-button-edit', 'editComponent', 'Editar campo', 'pi-pencil') : ''}
    ${!ctx.design && ctx.editJson !== false ? button('component-settings-button-edit-json', 'editJson', 'Editar JSON do componente', 'pi-code', '', 'JSON do componente') : ''}
    ${!ctx.design ? `${button('component-settings-button-duplicate', 'duplicateComponent', 'Duplicar campo', 'pi-clone', 'data-tm-duplicate')}
    <span hidden><span ref="copyComponent" class="component-settings-button-copy"></span><span ref="pasteComponent" class="component-settings-button-paste"></span></span>` : ''}
    ${button('component-settings-button-remove tm-bc-danger', 'removeComponent', 'Remover campo', 'pi-trash')}
  </div>
  ${ctx.html}
</div>`
}

/** Casca do modal do Form.io: cartão sobre o fundo escurecido, "×" na faixa do cabeçalho. */
export function dialogTemplate(): string {
  return `
<div class="formio-dialog formio-dialog-theme-default tm-cmp-dialog" role="dialog" aria-modal="true" aria-labelledby="tm-cmp-title">
  <div class="formio-dialog-overlay" ref="dialogOverlay"></div>
  <div class="formio-dialog-content" ref="dialogContents">
    <button type="button" class="tm-cmp-x" ref="dialogClose" aria-label="Fechar"><i class="pi pi-times" aria-hidden="true"></i></button>
  </div>
</div>`
}

// ---------- Salvar bloqueado por erro ----------

const blockers = new WeakMap<HTMLElement, Set<string>>()

/**
 * Painéis com erro (condições, preenchimento da Consulta API) bloqueiam o Salvar da janela. Cada painel é um `id`:
 * o botão só volta quando nenhum deles tem erro. Chamar de novo ao montar, porque ocultar a pré-visualização refaz o rodapé.
 */
export function setSaveBlocked(from: HTMLElement | null | undefined, id: string, blocked: boolean) {
  const dialog = from?.closest?.<HTMLElement>('.component-edit-container')
  if (!dialog) return
  const set = blockers.get(dialog) ?? new Set<string>()
  blockers.set(dialog, set)
  if (blocked) set.add(id)
  else set.delete(id)
  dialog.querySelectorAll<HTMLButtonElement>('[ref="saveButton"], [data-ref="saveButton"]').forEach((btn) => { btn.disabled = set.size > 0 })
}

// ---------- confirmação ao remover ----------

export interface RemoveRequest { label: string; children: number }
type Confirmer = (request: RemoveRequest) => Promise<boolean>

let confirmer: Confirmer | null = null
let confirmedOnce = false
let editing: any = null

/** O painel do construtor registra a confirmação do sistema (PrimeVue), que um módulo sem componente não alcança. */
export function setRemoveConfirm(fn: Confirmer) {
  confirmer = fn
}

/** Desfaz o registro, se ainda for este (outro painel do construtor pode ter registrado o dele depois). */
export function clearRemoveConfirm(fn: Confirmer) {
  if (confirmer === fn) confirmer = null
}

/** Quantos campos há dentro do componente (repetidor, painel, colunas...). */
export function countChildren(component: any): number {
  let n = 0
  const visit = (list: unknown) => {
    if (!Array.isArray(list)) return
    for (const c of list) {
      if (!c || typeof c !== 'object') continue
      n += 1
      visit(c.components)
      if (Array.isArray(c.columns)) c.columns.forEach((col: any) => visit(col?.components))
      visit(c.rows)
    }
  }
  visit(component?.components)
  if (Array.isArray(component?.columns)) component.columns.forEach((col: any) => visit(col?.components))
  return n
}

export function removeMessage(label: string, children: number): string {
  return children > 0
    ? `O campo "${label}" tem ${children} ${children === 1 ? 'campo dentro, que sai junto' : 'campos dentro, que saem junto'}. Condições e consultas de outros campos que usam ${children === 1 ? 'ele' : 'algum deles'} ficarão com erro até você escolher outro campo. Só vale depois de salvar o formulário.`
    : `O campo "${label}" sai do formulário. Condições e consultas de outros campos que usam "${label}" ficarão com erro até você escolher outro campo. Só vale depois de salvar o formulário.`
}

/** Acessibilidade que o Form.io não dá: abas como tablist e o "?" como botão com nome ('Ajuda sobre {rótulo}'). */
function enhance(dialog: HTMLElement) {
  dialog.querySelectorAll<HTMLElement>('.nav-tabs').forEach((ul) => {
    ul.setAttribute('role', 'tablist')
    ul.querySelectorAll<HTMLElement>('li').forEach((li) => li.setAttribute('role', 'presentation'))
    ul.querySelectorAll<HTMLElement>('a.nav-link').forEach((a) => {
      a.setAttribute('role', 'tab')
      a.setAttribute('aria-selected', String(a.classList.contains('active')))
      a.tabIndex = a.classList.contains('active') ? 0 : -1
    })
  })
  dialog.querySelectorAll<HTMLElement>('[ref="tooltip"]').forEach((icon) => {
    if (icon.getAttribute('role') === 'button') return
    const label = icon.closest('.formio-component')?.querySelector('label')?.textContent?.replace(/[*?]/g, '').trim()
    icon.setAttribute('role', 'button')
    icon.setAttribute('aria-label', label ? `Ajuda sobre ${label}` : 'Ajuda')
  })
}

/** Nome do campo como a pessoa o vê: painel pelo título, grupo de campos pela legenda, o resto pelo rótulo. */
const labelOf = (component: any) => String((component?.type === 'panel' ? component.title : component?.type === 'fieldset' ? component.legend : '') || component?.label || component?.title || component?.legend || component?.key || 'campo')

/** O Form.io abre e fecha os grupos da paleta pela classe "show" e não atualiza aria-expanded: o botão (e a seta) acompanham. */
function syncPaletteGroups(root: HTMLElement) {
  root.querySelectorAll<HTMLElement>('.builder-group-button').forEach((button) => {
    const panel = button.getAttribute('aria-controls') ? root.querySelector<HTMLElement>('#' + CSS.escape(button.getAttribute('aria-controls') as string)) : null
    if (panel) button.setAttribute('aria-expanded', String(panel.classList.contains('show')))
  })
}

/** Observa a área do construtor (paleta e campos) enquanto o painel está na tela; devolve a função que desliga. */
export function observeBuilder(root: HTMLElement): () => void {
  syncPaletteGroups(root)
  const observer = new MutationObserver(() => syncPaletteGroups(root))
  observer.observe(root, { subtree: true, childList: true, attributes: true, attributeFilter: ['class'] })
  return () => observer.disconnect()
}

/** Depois que o Form.io redesenha o repetidor com a linha nova, o foco vai ao primeiro campo dela. */
function focusNewGridRow(addButton: HTMLElement) {
  const component = addButton.closest<HTMLElement>('.formio-component')
  const parent = component?.parentElement
  if (!component || !parent || component.closest('.formbuilder')) return
  const id = component.id
  // o Form.io troca o elemento do repetidor ao redesenhar (e redesenha de novo ao validar): procura de novo pelo id
  const current = () => (id ? document.getElementById(id) : component)
  const before = current()?.querySelectorAll('.tm-grid-table tbody tr').length ?? 0
  let timer: ReturnType<typeof setTimeout> | undefined
  let focused = false
  const focus = () => {
    const field = current()?.querySelector<HTMLElement>('.tm-grid-table tbody tr:last-child input:not([type=hidden]):not([disabled]), .tm-grid-table tbody tr:last-child select:not([disabled]), .tm-grid-table tbody tr:last-child textarea:not([disabled])')
    if (field) { field.focus(); focused = true }
  }
  const observer = new MutationObserver(() => {
    if ((current()?.querySelectorAll('.tm-grid-table tbody tr').length ?? 0) <= before) return
    // espera o desenho assentar e foca; se um novo redesenho tirar o foco, foca de novo
    clearTimeout(timer)
    timer = setTimeout(() => { if (!focused || !current()?.contains(document.activeElement)) focus() }, 120)
  })
  observer.observe(parent, { childList: true, subtree: true })
  setTimeout(() => observer.disconnect(), 1500)
}

/** Marca o campo selecionado (o último clicado ou em edição) na área de construção. */
export function selectBuilderComponent(el: HTMLElement | null) {
  document.querySelectorAll('.builder-component.tm-selected').forEach((x) => x.classList.remove('tm-selected'))
  el?.classList.add('tm-selected')
}

function patchBuilder() {
  const proto = (Builders as any).builders?.webform?.prototype
  if (!proto || proto.__tmPatched) return
  proto.__tmPatched = true

  // lixeira do componente no construtor (e "Remover campo" da janela, depois de confirmado): pede a confirmação do sistema
  const removeComponent = proto.removeComponent
  proto.removeComponent = function (this: unknown, component: any, parent: any, original: any, instance: any) {
    const run = () => {
      component.skipRemoveConfirm = true // sem o window.confirm nativo do Form.io
      try {
        return removeComponent.call(this, component, parent, original, instance)
      } finally {
        delete component.skipRemoveConfirm
      }
    }
    if (!confirmer || confirmedOnce) {
      confirmedOnce = false
      return run()
    }
    void confirmer({ label: labelOf(component), children: countChildren(component) }).then((ok) => ok && run())
    return false
  }

  // guarda o componente aberto (para a confirmação do rodapé), leva o foco ao Rótulo e devolve o foco ao fechar
  const editComponent = proto.editComponent
  proto.editComponent = function (this: any, component: any, ...rest: unknown[]) {
    const opener = document.activeElement as HTMLElement | null
    editing = component
    selectBuilderComponent((opener as HTMLElement | null)?.closest?.<HTMLElement>('.builder-component') ?? null)
    const result = editComponent.call(this, component, ...rest)
    const dialog: HTMLElement | undefined = this.dialog
    dialog?.addEventListener('close', () => {
      editing = null
      if (opener?.isConnected) opener.focus?.()
    })
    let observer: MutationObserver | null = null
    if (dialog) {
      enhance(dialog)
      observer = new MutationObserver(() => enhance(dialog))
      observer.observe(dialog, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] })
      dialog.addEventListener('close', () => observer?.disconnect())
    }
    setTimeout(() => dialog?.querySelector<HTMLInputElement>('input[name="data[label]"], input[name="data[title]"]')?.focus(), 80)
    return result
  }
}

let installed = false

/** Instala o modelo da janela e os comportamentos que o Form.io não tem (uma vez só). */
export function installBuilderWindow() {
  if (installed) return
  installed = true
  Object.assign((Templates as any).current ?? ((Templates as any).current = {}), {
    builderEditForm: { form: builderEditFormTemplate },
    dialog: { form: dialogTemplate },
    builderComponent: { form: builderComponentTemplate },
    datagrid: { form: datagridForm, html: datagridHtml },
  })
  patchBuilder()

  // repetidor: adicionar uma linha leva o foco ao primeiro campo da linha nova (na captura, antes do Form.io redesenhar)
  document.addEventListener('click', (e) => {
    const add = (e.target as HTMLElement | null)?.closest?.<HTMLElement>('.tm-grid-add')
    if (add) focusNewGridRow(add)
  }, true)

  document.addEventListener('click', async (e) => {
    const target = e.target as HTMLElement | null
    if (!target?.closest) return
    // "Remover campo": confirma antes; se cancelar, a janela continua aberta
    const remove = target.closest<HTMLElement>('[data-tm-remove]')
    if (remove) {
      e.preventDefault()
      const component = editing
      const ok = confirmer ? await confirmer({ label: labelOf(component), children: countChildren(component) }) : true
      if (!ok) return
      confirmedOnce = true
      remove.parentElement?.querySelector<HTMLElement>('[ref="removeButton"]')?.click()
      confirmedOnce = false
      return
    }
    // duplicar: copia e cola abaixo, com os botões do Form.io
    const duplicate = target.closest<HTMLElement>('[data-tm-duplicate]')
    if (duplicate) {
      const group = duplicate.parentElement
      group?.querySelector<HTMLElement>('[ref="copyComponent"]')?.click()
      group?.querySelector<HTMLElement>('[ref="pasteComponent"]')?.click()
      return
    }
    // seleção do campo na área de construção (contorno da marca e barra de ações)
    if (!target.closest('.tm-cmp-dialog')) {
      const area = target.closest('.formbuilder')
      const picked = area ? target.closest<HTMLElement>('.builder-component') : null
      if (area) selectBuilderComponent(picked)
    }
    // celular: a faixa "Pré-visualização" abre e fecha o cartão
    const toggle = target.closest<HTMLElement>('[data-tm-pv-toggle]')
    if (toggle) {
      const side = toggle.closest('[data-tm-preview]')
      const open = !side?.classList.contains('open')
      side?.classList.toggle('open', open)
      toggle.setAttribute('aria-expanded', String(open))
    }
  })

  // barra de ações do campo: setas, Home e End percorrem os botões
  document.addEventListener('keydown', (e) => {
    const btn = (e.target as HTMLElement | null)?.closest?.<HTMLElement>('.tm-bc-btn')
    if (!btn || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) return
    const buttons = [...(btn.parentElement?.querySelectorAll<HTMLElement>('.tm-bc-btn') ?? [])]
    const at = buttons.indexOf(btn)
    const next = e.key === 'Home' ? 0 : e.key === 'End' ? buttons.length - 1 : (at + (e.key === 'ArrowRight' ? 1 : -1) + buttons.length) % buttons.length
    e.preventDefault()
    buttons.forEach((b, i) => { b.tabIndex = i === next ? 0 : -1 })
    buttons[next]?.focus()
  })

  // barra de ações do campo: Enter e Espaço acionam o botão (são divs com role=button)
  document.addEventListener('keydown', (e) => {
    const btn = (e.target as HTMLElement | null)?.closest?.<HTMLElement>('.tm-bc-btn')
    if (!btn || (e.key !== 'Enter' && e.key !== ' ')) return
    e.preventDefault()
    btn.click()
  })

  // abas: setas, Home e End
  document.addEventListener('keydown', (e) => {
    const tab = (e.target as HTMLElement | null)?.closest?.<HTMLElement>('.tm-cmp .nav-tabs a.nav-link')
    if (!tab || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) return
    const tabs = [...(tab.closest('.nav-tabs')?.querySelectorAll<HTMLElement>('a.nav-link') ?? [])].filter((a) => a.offsetParent !== null)
    const at = tabs.indexOf(tab)
    const next = e.key === 'Home' ? 0 : e.key === 'End' ? tabs.length - 1 : (at + (e.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length
    e.preventDefault()
    tabs[next]?.click()
    tabs[next]?.focus()
  })

  document.addEventListener('keydown', (e) => {
    const dialog = (e.target as HTMLElement | null)?.closest?.('.tm-cmp-dialog') ?? document.querySelector('.tm-cmp-dialog')
    if (!dialog) return
    // a confirmação do sistema fica por cima: ela trata o próprio Esc e o Tab
    if (document.querySelector('.p-confirmdialog')) return
    if (e.key === 'Escape' && !e.defaultPrevented) {
      e.preventDefault()
      dialog.querySelector<HTMLElement>('[ref="cancelButton"]')?.click()
      return
    }
    if (e.key === 'Tab') {
      const items = [...dialog.querySelectorAll<HTMLElement>('a[href], button, input, select, textarea, [tabindex]:not([tabindex="-1"])')].filter((el) => !el.hasAttribute('disabled') && !el.hidden && el.offsetParent !== null)
      if (!items.length) return
      const first = items[0]
      const last = items[items.length - 1]
      const active = document.activeElement as HTMLElement | null
      if (e.shiftKey && (active === first || !dialog.contains(active))) { e.preventDefault(); last.focus() }
      else if (!e.shiftKey && (active === last || !dialog.contains(active))) { e.preventDefault(); first.focus() }
    }
  })
}

