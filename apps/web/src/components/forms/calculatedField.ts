import { Components } from '@formio/js'
import { createApp, defineComponent, h, reactive, type App } from 'vue'
import { fieldsFromSchema, type FieldInfo } from './conditions'
import CalculatedPanel from './CalculatedPanel.vue'
import { setSaveBlocked } from './builderWindow'
import './calculatedField.css'

export type Calculation =
  | { field: string }
  | { number: number }
  | { op: 'add' | 'subtract' | 'multiply' | 'divide'; args: Calculation[] }
  | { op: 'sumColumn'; field: string; column: string }
  | { op: 'dateDiffDays'; from: string; to: string }
  | { op: 'min' | 'max'; args: Calculation[] }
  | { op: 'round'; args: [Calculation]; decimals: number }

export const CALCULATED_FIELD = {
  type: 'tmsacalculated',
  key: 'calculation',
  input: true,
  tableView: false,
}

export function registerCalculatedField() {
  const registry = (Components as any).components
  if (registry.tmsacalculated) return
  const Base = registry.component

  class TmsaCalculatedComponent extends Base {
    static schema(...extend: any[]) {
      return Base.schema({
        type: 'tmsacalculated',
        label: 'Campo calculado',
        key: 'campoCalculado',
        input: true,
        tableView: false,
        properties: { tmsaCalculated: 'true', tmsaCalculatedFormat: 'number', tmsaCalculatedDecimals: 2 },
        calculation: null,
      }, ...extend)
    }

    static get builderInfo() {
      return { title: 'Campo calculado', group: 'basic', icon: 'calculator', weight: 8, schema: TmsaCalculatedComponent.schema() }
    }

    static editForm(...extend: any[][]) {
      const form = Base.editForm(...extend)
      const findDataTab = (node: any): any => {
        if (Array.isArray(node)) {
          for (const item of node) {
            const found = findDataTab(item)
            if (found) return found
          }
          return null
        }
        if (!node || typeof node !== 'object') return null
        if (node.key === 'data' && Array.isArray(node.components)) return node
        return findDataTab(node.components)
      }
      const data = findDataTab(form)
      if (!data) return form
      const formula = { type: 'tmsacalculated', key: 'calculation', label: 'Fórmula', input: true, tableView: false }
      const stripCalculation = (node: any): any => {
        if (Array.isArray(node)) return node.filter((item) => item?.key !== 'calculation').map(stripCalculation)
        if (!node || typeof node !== 'object') return node
        return { ...node, components: node.components ? stripCalculation(node.components) : node.components }
      }
      form.components = stripCalculation(form.components)
      const formulaTab = { key: 'formula', label: 'Fórmula', components: [formula] }
      return { ...form, components: [formulaTab, ...(form.components ?? [])] }
    }

    get defaultSchema() {
      return TmsaCalculatedComponent.schema()
    }

    private app: App | null = null
    private state: { fields: FieldInfo[]; label: string; calculation: Calculation | null; format: string; decimals: number; problems: string[] } | null = null

    render() {
      return super.render('<div ref="calculated" class="tmsa-calculated-display"></div>')
    }

    attach(element: HTMLElement) {
      const result = super.attach(element)
      const self = this as any
      if (!self.options?.editComponent) {
        const value = self.dataValue
        const formula = formatCalculation(self.component?.calculation, self.options?.editForm?.components ?? [])
        const format = String(self.component?.properties?.tmsaCalculatedFormat ?? 'number')
        const decimals = Math.max(0, Math.min(6, Number(self.component?.properties?.tmsaCalculatedDecimals ?? 2)))
        const text = value === null || value === undefined || value === '' ? '—' : format === 'currency'
          ? new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL', minimumFractionDigits: decimals, maximumFractionDigits: decimals }).format(Number(value))
          : format === 'integer' ? new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 0 }).format(Number(value))
            : new Intl.NumberFormat('pt-BR', { minimumFractionDigits: decimals, maximumFractionDigits: decimals }).format(Number(value))
        const host = element.querySelector('[ref="calculated"]') as HTMLElement | null
        if (host) {
          host.innerHTML = `<span class="tmsa-calculated-label"><i class="pi pi-calculator" aria-hidden="true"></i> ${escapeHtml(String(self.component?.label ?? 'Campo calculado'))}</span><span class="tmsa-calculated-formula">${escapeHtml(formula)}</span><span class="tmsa-calculated-value" aria-label="${escapeHtml(String(self.component?.label ?? 'Campo calculado'))}, calculado, somente leitura">${escapeHtml(text)}</span><span class="tmsa-calculated-badge">calculado</span>`
        }
        return result
      }
      self.loadRefs(element, { calculated: 'single' })
      const host: HTMLElement | undefined = self.refs.calculated
      if (!host) return result
      this.unmount()
      const data = self.rootValue ?? self.options?.editComponent ?? {}
      const state = reactive<{ fields: FieldInfo[]; label: string; calculation: Calculation | null; format: string; decimals: number; problems: string[] }>({
        fields: this.contextFields(),
        label: String(data.label ?? data.key ?? 'Campo calculado'),
        calculation: data.calculation ?? null,
        format: String(data.properties?.tmsaCalculatedFormat ?? 'number'),
        decimals: Number(data.properties?.tmsaCalculatedDecimals ?? 2),
        problems: [],
      })
      this.state = state
      this.app = createApp(defineComponent({
        render: () => h(CalculatedPanel, {
          modelValue: state.calculation,
          fields: state.fields,
          format: state.format,
          decimals: state.decimals,
          onChange: (calculation: Calculation | null, problems: string[]) => {
            state.calculation = calculation
            state.problems = problems
            this.publish()
          },
          'onUpdate:format': (format: string) => { state.format = format; this.publish() },
          'onUpdate:decimals': (decimals: number) => { state.decimals = decimals; this.publish() },
        }),
      }))
      this.app.mount(host)
      self.on('change', () => this.refresh())
      this.applySaveState()
      return result
    }

    setValue(value: unknown, flags: Record<string, unknown> = {}) {
      const changed = super.setValue(value, flags)
      this.refresh()
      return changed
    }

    detach() {
      this.unmount()
      return super.detach()
    }

    destroy(...args: unknown[]) {
      this.unmount()
      return super.destroy(...args)
    }

    private contextFields(): FieldInfo[] {
      const self = this as any
      const form = self.options?.editForm
      const key = String(self.rootValue?.key || self.options?.editComponent?.key || '')
      return fieldsFromSchema(form?.components ?? [], key, { tables: true })
    }

    private refresh() {
      if (!this.state) return
      this.state.fields = this.contextFields()
      this.state.label = String((this as any).rootValue?.label ?? 'Campo calculado')
      this.applySaveState()
    }

    private publish() {
      const self = this as any
      const current = self.options?.editComponent ?? self.rootValue ?? {}
      const next = {
        ...current,
        calculation: this.state?.calculation ?? null,
        properties: {
          ...(current.properties ?? {}),
          tmsaCalculated: 'true',
          tmsaCalculatedFormat: this.state?.format ?? 'number',
          tmsaCalculatedDecimals: this.state?.decimals ?? 2,
        },
      }
      this.setValue(self.options?.editComponent ? (this.state?.calculation ?? null) : next, { modified: true })
      if (self.options?.editComponent) {
        self.options.editComponent.calculation = this.state?.calculation ?? null
        self.options.editComponent.properties = next.properties
      }
      this.applySaveState()
    }

    private applySaveState() {
      setSaveBlocked((this as any).element, 'calculation', !!this.state?.problems.length || !this.state?.calculation)
    }

    private unmount() {
      this.app?.unmount()
      this.app = null
      this.state = null
    }
  }

  ;(Components as any).addComponent('tmsacalculated', TmsaCalculatedComponent)
}

function escapeHtml(value: string) {
  return value.replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]!)
}

function formatCalculation(value: Calculation | null | undefined, components: any[]): string {
  if (!value) return 'Fórmula não definida'
  const labels = new Map<string, string>()
  const visit = (list: any[]) => list?.forEach((component) => {
    if (component?.key) labels.set(component.key, String(component.label ?? component.key))
    visit(component?.components ?? [])
  })
  visit(components)
  const label = (key: string) => labels.get(key) ?? key
  if ('field' in value && !('op' in value)) return label(value.field)
  if ('number' in value) return String(value.number)
  if (value.op === 'sumColumn') return `Soma de ${label(value.column)} (${label(value.field)})`
  if (value.op === 'dateDiffDays') return `Diferença em dias (${label(value.from)} – ${label(value.to)})`
  if (value.op === 'round') return `Arredondar (${formatCalculation(value.args[0], components)}, ${value.decimals} casas)`
  if (value.op === 'min' || value.op === 'max') return `${value.op === 'min' ? 'Mínimo' : 'Máximo'} (${value.args.map((arg) => formatCalculation(arg, components)).join(', ')})`
  const symbol = ({ add: ' + ', subtract: ' − ', multiply: ' × ', divide: ' ÷ ' } as Record<string, string>)[value.op]
  return `${formatCalculation(value.args[0], components)}${symbol}${formatCalculation(value.args[1], components)}`
}

registerCalculatedField()
