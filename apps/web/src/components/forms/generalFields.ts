/**
 * M06: componentes de uso geral do Form.io (CPF, CNPJ, Endereço por CEP, Pessoa ou grupo, Ciência), exibição de
 * Número/moeda/percentual e totais por coluna em Tabela. Os valores já chegam formatados do servidor, que valida
 * tudo de novo (CPF/CNPJ, CEP, pessoa ativa, ciência); aqui ficam só a máscara, a consulta pelo servidor e a tela.
 */
import { Components } from '@formio/js'
import { api } from '@/api/http'
import { lookupQuery } from './lookupContext'
import './generalFields.css'

const registry = () => (Components as any).components

interface Choice { key: string; label: string }
let options: { cepSources: Choice[]; groups: Choice[] } = { cepSources: [], groups: [] }

export function setGeneralOptions(next: { cepSources: Choice[]; groups: Choice[] }) {
  options = next
}

export const CEP_UNAVAILABLE = 'Não foi possível consultar o CEP agora. Preencha o endereço à mão.'
export const CONSENT_NOTE = 'Ao enviar, o sistema registra o seu nome, a data e a hora desta ciência. Não é assinatura digital.'

const DISPLAY: Record<string, { prefix: string; suffix: string }> = {
  currency: { prefix: 'R$ ', suffix: '' },
  percent: { prefix: '', suffix: '%' },
  number: { prefix: '', suffix: '' },
}
const MANAGED = ['', 'R$', 'R$ ', '%']

/** Moeda e percentual viram prefixo/sufixo do campo numérico; prefixo ou sufixo escolhido à mão não é tocado. */
export function applyNumberDisplay(component: any) {
  const wanted = DISPLAY[String(component?.properties?.tmsaDisplay ?? '')]
  if (!wanted || !MANAGED.includes(component.prefix ?? '') || !MANAGED.includes(component.suffix ?? '')) return
  component.prefix = wanted.prefix
  component.suffix = wanted.suffix
}

/** Texto da soma de uma coluna, no mesmo formato do campo (R$, número ou %). */
export function formatTotal(sum: number, column: any): string {
  const display = String(column?.properties?.tmsaDisplay ?? (column?.type === 'currency' ? 'currency' : 'number'))
  const places = Number.isInteger(column?.decimalLimit) ? Number(column.decimalLimit) : display === 'currency' ? 2 : undefined
  const digits = places === undefined ? { maximumFractionDigits: 10 } : { minimumFractionDigits: places, maximumFractionDigits: places }
  const text = new Intl.NumberFormat('pt-BR', digits).format(sum)
  return display === 'currency' ? `R$ ${text}` : display === 'percent' ? `${text}%` : text
}

function registerNumber() {
  const Base = registry().number
  if (!Base || Base.tmsaDisplay) return
  class TmsaNumberComponent extends Base {
    static tmsaDisplay = true

    // o installPtBr traduz só o editForm próprio de cada classe registrada
    static editForm(...extend: any[]) {
      return Base.editForm(...extend)
    }

    init() {
      applyNumberDisplay((this as any).component)
      return super.init()
    }
  }
  ;(Components as any).addComponent('number', TmsaNumberComponent)
}

function textComponent(type: string, title: string, mask: string) {
  const TextField = registry().textfield
  class GeneralText extends TextField {
    static schema(...extend: any[]) {
      return TextField.schema({ type, label: title, key: type, input: true, inputMask: mask }, ...extend)
    }

    static get builderInfo() {
      return { title, icon: type === 'cpf' ? 'person-vcard' : 'building', weight: 1, schema: GeneralText.schema() }
    }
  }
  ;(Components as any).addComponent(type, GeneralText)
}

/** Destino do preenchimento no mesmo nível do campo: raiz do formulário ou linha atual do repetidor. */
function sibling(self: any, key: string): any {
  if (self.parent?.type === 'datagrid') return self.parent.rows?.[self.rowIndex]?.[key]
  return self.root?.getComponent?.(key)
}

function registerCep() {
  const TextField = registry().textfield
  class TmsaCepComponent extends TextField {
    static schema(...extend: any[]) {
      return TextField.schema({ type: 'cep', label: 'CEP', key: 'cep', input: true, inputMask: '99999-999', lookupSource: '', fillMap: [] }, ...extend)
    }

    static get builderInfo() {
      return { title: 'Endereço por CEP', icon: 'geo-alt', weight: 1, schema: TmsaCepComponent.schema() }
    }

    attach(element: HTMLElement) {
      const result = super.attach(element)
      const self = this as any
      const input: HTMLInputElement | undefined = self.refs?.input?.[0]
      if (!input || self.builderMode || self.options?.readOnly || !self.component?.lookupSource) return result
      if (!element.querySelector('.tmsa-cep-status')) {
        const status = document.createElement('small')
        status.className = 'tmsa-cep-status'
        status.setAttribute('role', 'status')
        input.parentNode?.appendChild(status)
      }
      self.addEventListener(input, 'blur', () => this.lookup(input.value, element.querySelector('.tmsa-cep-status') as HTMLElement))
      return result
    }

    private async lookup(raw: string, status: HTMLElement) {
      const self = this as any
      const value = raw.replace(/\D/g, '')
      const source = String(self.component?.lookupSource ?? '')
      status.className = 'tmsa-cep-status'
      status.textContent = ''
      if (value.length !== 8 || !source) return
      status.textContent = 'Consultando o CEP...'
      try {
        const res = await api<{ found: boolean; data: Record<string, unknown> }>(`/lookups/${source}`, { query: { value, ...lookupQuery(self) } })
        if (!res.found) {
          status.className = 'tmsa-cep-status warn'
          status.textContent = 'CEP não encontrado. Preencha o endereço à mão.'
          return
        }
        for (const map of self.component?.fillMap ?? []) {
          const target = sibling(self, map.to)
          const got = res.data[map.from]
          if (target && got !== undefined && got !== null && got !== '') target.setValue(got, { modified: true })
        }
        status.className = 'tmsa-cep-status ok'
        status.textContent = 'Endereço preenchido. Confira os dados e complete número e complemento.'
      } catch {
        status.className = 'tmsa-cep-status warn'
        status.textContent = CEP_UNAVAILABLE
      }
    }
  }
  ;(Components as any).addComponent('cep', TmsaCepComponent)
}

interface PersonOption { type: 'user' | 'group'; id: string; name: string; area?: string; active: boolean }

export function personLabel(item: PersonOption): string {
  return `${item.name}${item.type === 'group' ? ' (grupo)' : item.area ? ` · ${item.area}` : ''}${item.active ? '' : ' (inativo)'}`
}

function registerPerson() {
  const TextField = registry().textfield
  class TmsaPersonComponent extends TextField {
    static schema(...extend: any[]) {
      return TextField.schema({ type: 'person', label: 'Pessoa ou grupo', key: 'pessoaOuGrupo', input: true, allowGroups: true, limitGroup: '' }, ...extend)
    }

    static get builderInfo() {
      return { title: 'Pessoa ou grupo', icon: 'people', weight: 2, schema: TmsaPersonComponent.schema() }
    }

    private view: HTMLInputElement | null = null
    private list: HTMLElement | null = null
    private labels = new Map<string, string>()
    private seq = 0
    private timer: number | undefined

    attach(element: HTMLElement) {
      const result = super.attach(element)
      const self = this as any
      const input: HTMLInputElement | undefined = self.refs?.input?.[0]
      if (!input || self.builderMode || element.querySelector('.tmsa-person-search')) return result
      const view = document.createElement('input')
      view.type = 'text'
      view.id = input.id
      input.id = `${input.id}-valor`
      view.className = `${input.className} tmsa-person-search`
      view.autocomplete = 'off'
      view.disabled = input.disabled || !!self.options?.readOnly
      view.placeholder = self.component?.allowGroups === false || self.component?.limitGroup ? 'Digite o nome da pessoa' : 'Digite o nome da pessoa ou do grupo'
      view.setAttribute('role', 'combobox')
      view.setAttribute('aria-autocomplete', 'list')
      view.setAttribute('aria-expanded', 'false')
      const list = document.createElement('div')
      list.className = 'tmsa-person-suggestions'
      list.setAttribute('role', 'listbox')
      list.hidden = true
      input.style.display = 'none'
      input.setAttribute('aria-hidden', 'true')
      input.parentNode?.insertBefore(view, input)
      view.after(list)
      this.view = view
      this.list = list
      self.addEventListener(view, 'focus', () => this.search(''))
      self.addEventListener(view, 'input', () => {
        if (view.value.trim() === '') this.choose(null)
        window.clearTimeout(this.timer)
        this.timer = window.setTimeout(() => this.search(view.value), 250)
      })
      self.addEventListener(view, 'keydown', (event: KeyboardEvent) => {
        if (event.key === 'ArrowDown') {
          event.preventDefault()
          ;(list.querySelector('button:not(:disabled)') as HTMLElement | null)?.focus()
        } else if (event.key === 'Escape') {
          this.close()
        }
      })
      self.addEventListener(list, 'keydown', (event: KeyboardEvent) => this.navigate(event))
      self.addEventListener(document, 'click', (event: Event) => {
        if (!element.contains(event.target as Node)) this.close()
      })
      this.showValue()
      return result
    }

    setValue(value: any, flags?: any) {
      const changed = super.setValue(value, flags)
      this.showValue()
      return changed
    }

    private navigate(event: KeyboardEvent) {
      const buttons = Array.from(this.list?.querySelectorAll('button:not(:disabled)') ?? []) as HTMLElement[]
      const index = buttons.indexOf(document.activeElement as HTMLElement)
      if (event.key === 'ArrowDown') buttons[Math.min(index + 1, buttons.length - 1)]?.focus()
      else if (event.key === 'ArrowUp') (index <= 0 ? this.view : buttons[index - 1])?.focus()
      else if (event.key === 'Escape') {
        this.close()
        this.view?.focus()
      } else return
      event.preventDefault()
    }

    private close() {
      if (this.list) this.list.hidden = true
      this.view?.setAttribute('aria-expanded', 'false')
    }

    private choose(item: PersonOption | null) {
      const self = this as any
      if (item) this.labels.set(item.id, personLabel(item))
      self.setValue(item?.id ?? '', { modified: true })
      if (item && this.view) this.view.value = this.labels.get(item.id) ?? ''
      this.close()
    }

    /** Mostra o nome (e "(inativo)") do valor gravado, que é o UUID do usuário ou a chave do grupo. */
    private async showValue() {
      const view = this.view
      if (!view) return
      const id = String((this as any).dataValue ?? '')
      if (!id) {
        if (document.activeElement !== view) view.value = ''
        return
      }
      const known = this.labels.get(id)
      if (known) {
        view.value = known
        return
      }
      try {
        const res = await api<{ data: PersonOption[] }>('/form-people', { query: { field: String((this as any).component.key), ids: id, ...lookupQuery(this as any) } })
        const item = res.data.find((entry) => entry.id === id)
        if (item) this.labels.set(id, personLabel(item))
      } catch {
        // sem rótulo: o campo mostra o próprio valor até a consulta voltar
      }
      if (String((this as any).dataValue ?? '') === id) view.value = this.labels.get(id) ?? id
    }

    private async search(query: string) {
      const list = this.list
      const view = this.view
      if (!list || !view || view.disabled) return
      const mine = ++this.seq
      let items: PersonOption[]
      try {
        const res = await api<{ data: PersonOption[] }>('/form-people', { query: { field: String((this as any).component.key), q: query.trim(), ...lookupQuery(this as any) } })
        items = res.data
      } catch {
        if (mine !== this.seq) return
        const note = document.createElement('p')
        note.className = 'tmsa-person-empty'
        note.textContent = 'Não foi possível carregar as pessoas agora. Tente de novo.'
        list.replaceChildren(note)
        list.hidden = false
        return
      }
      if (mine !== this.seq) return
      if (!items.length) {
        const note = document.createElement('p')
        note.className = 'tmsa-person-empty'
        note.textContent = 'Nenhuma pessoa ou grupo encontrado.'
        list.replaceChildren(note)
      } else {
        list.replaceChildren(...items.map((item) => {
          const button = document.createElement('button')
          button.type = 'button'
          button.className = 'tmsa-person-option'
          button.setAttribute('role', 'option')
          button.textContent = personLabel(item)
          button.disabled = !item.active
          button.addEventListener('click', () => this.choose(item))
          return button
        }))
      }
      list.hidden = false
      view.setAttribute('aria-expanded', 'true')
    }

    detach() {
      window.clearTimeout(this.timer)
      this.view = null
      this.list = null
      return super.detach()
    }
  }
  ;(Components as any).addComponent('person', TmsaPersonComponent)
}

function registerConsent() {
  const Checkbox = registry().checkbox
  class TmsaConsentComponent extends Checkbox {
    static schema(...extend: any[]) {
      return Checkbox.schema({ type: 'consent', label: 'Li e concordo com os termos do contrato.', key: 'ciencia', input: true, description: CONSENT_NOTE }, ...extend)
    }

    static get builderInfo() {
      return { title: 'Ciência (li e concordo)', icon: 'check2-square', weight: 3, schema: TmsaConsentComponent.schema() }
    }

    private record: { userName?: string; at?: string } | null = null
    private element: HTMLElement | null = null

    attach(element: HTMLElement) {
      this.element = element
      const result = super.attach(element)
      this.showRecord()
      return result
    }

    /** O servidor devolve `{accepted, userId, userName, at}`; a caixa só trabalha com verdadeiro/falso. */
    setValue(value: any, flags?: any) {
      if (value && typeof value === 'object') {
        this.record = value.accepted ? value : null
        const changed = super.setValue(!!value.accepted, flags)
        // o dado da solicitação passa a ser só verdadeiro/falso; a caixa não manda o objeto de volta
        ;(this as any).dataValue = !!value.accepted
        this.showRecord()
        return changed
      }
      if (!value) this.record = null
      return super.setValue(value, flags)
    }

    private showRecord() {
      const element = this.element
      if (!element) return
      const when = this.record?.at ? new Date(this.record.at) : null
      const text = this.record?.userName && when && !Number.isNaN(when.getTime())
        ? `Ciência dada por ${this.record.userName} em ${new Intl.DateTimeFormat('pt-BR', { dateStyle: 'short', timeStyle: 'short' }).format(when)}.`
        : String((this as any).component?.description ?? '')
      let note = element.querySelector('.form-text')
      if (!note && text) {
        note = document.createElement('div')
        note.className = 'form-text text-muted tmsa-consent-note'
        element.appendChild(note)
      }
      if (note) note.textContent = text
    }
  }
  ;(Components as any).addComponent('consent', TmsaConsentComponent)
}

/** Tabela com totais: o rodapé soma no navegador (o servidor recalcula em `metadata.totals`) as colunas de `totals`. */
function registerTotals() {
  const Base = registry().datagrid
  if (!Base || Base.tmsaTotals) return
  class TmsaTotalsComponent extends Base {
    static tmsaTotals = true

    static editForm(...extend: any[]) {
      return Base.editForm(...extend)
    }

    attach(element: HTMLElement) {
      const result = super.attach(element)
      if (Array.isArray((this as any).component?.totals) && (this as any).component.totals.length) {
        this.updateTotals(element)
        ;(this as any).on('change', () => this.updateTotals(element), true)
      }
      return result
    }

    private updateTotals(element: HTMLElement) {
      const self = this as any
      const totals: { column: string; label?: string }[] = self.component.totals
      let footer = element.querySelector('.tmsa-totals-footer')
      if (!footer) {
        footer = document.createElement('div')
        footer.className = 'tmsa-totals-footer'
        footer.setAttribute('role', 'status')
        element.appendChild(footer)
      }
      const rows: any[] = Array.isArray(self.dataValue) ? self.dataValue : []
      footer.replaceChildren(...totals.map((total) => {
        const column = (self.component.components ?? []).find((c: any) => c.key === total.column)
        const sum = rows.reduce((acc, row) => acc + (Number(row?.[total.column]) || 0), 0)
        const item = document.createElement('span')
        item.className = 'tmsa-totals-item'
        const name = document.createElement('span')
        name.textContent = `${total.label || 'Total'}${column?.label ? ` (${column.label})` : ''}`
        const value = document.createElement('strong')
        value.textContent = formatTotal(sum, column)
        item.append(name, value)
        return item
      }))
    }
  }
  ;(Components as any).addComponent('datagrid', TmsaTotalsComponent)
}

export function registerGeneralFields() {
  const r = registry()
  registerNumber()
  registerTotals()
  if (!r.cpf) textComponent('cpf', 'CPF', '999.999.999-99')
  if (!r.cnpj) textComponent('cnpj', 'CNPJ', '99.999.999/9999-99')
  if (!r.cep) registerCep()
  if (!r.person) registerPerson()
  if (!r.consent) registerConsent()
}

/** Grupo "Uso geral" da paleta do construtor. */
export function generalPalette() {
  const email = registry().email?.builderInfo
  return {
    generalNumber: { title: 'Número e moeda', key: 'generalNumber', icon: '123', schema: { type: 'number', label: 'Número e moeda', key: 'numero', input: true, decimalLimit: 2, properties: { tmsaDisplay: 'number' } } },
    generalCpf: { title: 'CPF', key: 'generalCpf', icon: 'person-vcard', schema: { type: 'cpf', label: 'CPF', key: 'cpf', input: true, inputMask: '999.999.999-99', description: 'Informe os 11 números do CPF.', properties: { tmsaSensitive: 'true' } } },
    generalCnpj: { title: 'CNPJ', key: 'generalCnpj', icon: 'building', schema: { type: 'cnpj', label: 'CNPJ', key: 'cnpj', input: true, inputMask: '99.999.999/9999-99', description: 'Informe os 14 números do CNPJ.' } },
    email: email ? { ...email, title: 'E-mail' } : true,
    phoneNumber: { title: 'Telefone', key: 'phoneNumber', icon: 'telephone', schema: { type: 'phoneNumber', label: 'Telefone', key: 'telefone', input: true, inputMask: '(99) 99999-9999' } },
    generalCep: { title: 'Endereço por CEP', key: 'generalCep', icon: 'geo-alt', schema: { type: 'cep', label: 'CEP', key: 'cep', input: true, inputMask: '99999-999', lookupSource: '', fillMap: [] } },
    generalPerson: { title: 'Pessoa ou grupo', key: 'generalPerson', icon: 'people', schema: { type: 'person', label: 'Pessoa ou grupo', key: 'pessoaOuGrupo', input: true, allowGroups: true, limitGroup: '' } },
    generalConsent: { title: 'Ciência (li e concordo)', key: 'generalConsent', icon: 'check2-square', schema: { type: 'consent', label: 'Li e concordo com os termos do contrato.', key: 'ciencia', input: true, description: CONSENT_NOTE } },
    generalTotals: {
      title: 'Tabela com totais', key: 'generalTotals', icon: 'table',
      schema: {
        type: 'datagrid', label: 'Tabela com totais', key: 'tabela', input: true,
        components: [
          { type: 'textfield', label: 'Item', key: 'item', input: true },
          { type: 'number', label: 'Valor', key: 'valor', input: true, decimalLimit: 2, prefix: 'R$ ', properties: { tmsaDisplay: 'currency' } },
        ],
        totals: [{ column: 'valor', label: 'Total' }],
      },
    },
  }
}

/** Campos de edição próprios de cada tipo, na aba Exibição do diálogo de edição do componente. */
export function generalEditFields(type: string, fillMapField: Record<string, unknown>): any[] {
  if (type === 'number') {
    return [{
      type: 'select', key: 'properties.tmsaDisplay', label: 'Mostrar como', weight: 1, input: true, dataSrc: 'values', defaultValue: 'number',
      tooltip: 'Moeda mostra R$ 1.234,56; Percentual mostra 12,5%. O valor é gravado como número.',
      data: { values: [{ label: 'Número', value: 'number' }, { label: 'Moeda (R$)', value: 'currency' }, { label: 'Percentual', value: 'percent' }] },
    }]
  }
  if (type === 'cep') {
    return [{
      type: 'select', key: 'lookupSource', label: 'Conexão de consulta de CEP', weight: 1, input: true, dataSrc: 'values',
      description: 'A consulta é feita pelo servidor, nunca direto do navegador. Sem conexão, o campo só tem máscara e validação.',
      data: { values: options.cepSources.map((s) => ({ label: s.label, value: s.key })) },
    }, fillMapField]
  }
  if (type === 'person') {
    return [
      { type: 'checkbox', key: 'allowGroups', label: 'Pessoas e grupos (desmarque para “Só pessoas”)', weight: 1, input: true, defaultValue: true },
      {
        type: 'select', key: 'limitGroup', label: 'Limitar a um grupo (opcional)', weight: 2, input: true, dataSrc: 'values',
        description: 'Com um grupo escolhido, só as pessoas dele aparecem. Para usar o campo em “Quem executa? › Campo do formulário”, escolha só pessoas.',
        data: { values: [{ label: 'Sem limite', value: '' }, ...options.groups.map((g) => ({ label: g.label, value: g.key }))] },
      },
    ]
  }
  if (type === 'datagrid') {
    return [{
      type: 'datagrid', key: 'totals', label: 'Totais por coluna', weight: 3, input: true, addAnother: 'Adicionar total', tableView: false,
      initEmpty: true,
      description: 'Mostra no rodapé da tabela a soma de uma coluna de número ou moeda.',
      components: [
        {
          type: 'select', key: 'column', label: 'Coluna', input: true, dataSrc: 'custom', validate: { required: true },
          data: { custom: "values = (data.components || []).filter(function (c) { return c.type === 'number' || c.type === 'currency' }).map(function (c) { return { label: c.label || c.key, value: c.key } })" },
        },
        { type: 'textfield', key: 'label', label: 'Texto do total', input: true, defaultValue: 'Total' },
      ],
    }]
  }
  return []
}

registerGeneralFields()
