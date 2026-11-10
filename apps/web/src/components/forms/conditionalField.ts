/**
 * Componente `tmsaconditions` do formulário de edição do construtor: troca a opção Simples e a Avançada (JavaScript)
 * da aba Condicional por ConditionalPanel.vue. O valor dele é o próprio `conditional` do componente editado
 * (key "conditional"), então o Salvar do Form.io grava o que o painel monta, sem passar por outro formato.
 */
import { Components } from '@formio/js'
import { createApp, defineComponent, h, reactive, type App } from 'vue'
import ConditionalPanel from './ConditionalPanel.vue'
import { fieldsFromSchema, type FieldInfo } from './conditions'

/** Campo da aba Condicional (entra em editFormOverrides; os painéis do Form.io ficam ocultos). */
export const CONDITIONS_FIELD = { type: 'tmsaconditions', key: 'conditional', input: true, weight: 105, label: 'Condições', tableView: false }

export function registerConditionsField() {
  const registry = (Components as any).components
  if (registry.tmsaconditions) return
  const Base = registry.component

  class TmsaConditionsComponent extends Base {
    static schema(...extend: any[]) {
      return Base.schema({ type: 'tmsaconditions', key: 'conditional', label: 'Condições', input: true, tableView: false }, ...extend)
    }

    // sem `schema`: o construtor não coloca este componente na paleta
    static get builderInfo() {
      return { title: 'Condições', icon: 'eye', weight: 0 }
    }

    get defaultSchema() {
      return TmsaConditionsComponent.schema()
    }

    get emptyValue() {
      return { show: null, when: null, eq: '' }
    }

    private vueApp: App | null = null
    private blocked = false
    private lastPublished = ''
    private context: { fields: FieldInfo[]; label: string; value: unknown } | null = null

    render() {
      return super.render('<div ref="tmsaConditions"></div>')
    }

    attach(element: HTMLElement) {
      const result = super.attach(element)
      const self = this as any
      self.loadRefs(element, { tmsaConditions: 'single' })
      const host: HTMLElement | undefined = self.refs.tmsaConditions
      this.unmountPanel()
      if (!host) return result

      const context = reactive<{ fields: FieldInfo[]; label: string; value: unknown }>({ fields: this.contextFields(), label: this.contextLabel(), value: self.dataValue })
      this.context = context
      this.vueApp = createApp(defineComponent({
        render: () => h(ConditionalPanel, { modelValue: context.value, fields: context.fields, componentLabel: context.label, onChange: (value: Record<string, unknown>, problems: number) => this.publish(value, problems) }),
      }))
      this.vueApp.mount(host)

      // campos, chave e rótulo mudam em outras abas do diálogo
      self.on('change', () => this.refreshContext(), true)
      this.applySaveState()
      return result
    }

    // o Form.io entrega o valor do componente depois de montá-lo: o painel acompanha, sem refazer o que ele mesmo publicou
    setValue(value: unknown, flags: Record<string, unknown> = {}) {
      const changed = super.setValue(value, flags)
      if (this.context && JSON.stringify(value) !== this.lastPublished) this.context.value = value
      this.refreshContext()
      return changed
    }

    detach() {
      this.unmountPanel()
      return super.detach()
    }

    destroy(...args: unknown[]) {
      this.unmountPanel()
      return super.destroy(...args)
    }

    private unmountPanel() {
      this.vueApp?.unmount()
      this.vueApp = null
      this.context = null
    }

    /** Só mexe no painel se o resultado mudou: cada mudança do painel gera um "change" do formulário. */
    private refreshContext() {
      if (!this.context) return
      const fields = this.contextFields()
      if (JSON.stringify(fields) !== JSON.stringify(this.context.fields)) this.context.fields = fields
      const label = this.contextLabel()
      if (label !== this.context.label) this.context.label = label
    }

    /** Campos do mesmo nível do componente editado, a partir do formulário que o construtor está montando. */
    private contextFields(): FieldInfo[] {
      const self = this as any
      const form = self.options?.editForm
      const key = String(self.rootValue?.key || self.options?.editComponent?.key || '')
      return fieldsFromSchema(form?.components ?? [], key)
    }

    private contextLabel(): string {
      const self = this as any
      const data = self.rootValue ?? {}
      return String(data.label ?? '').trim() || String(data.key ?? '') || 'este campo'
    }

    private publish(value: Record<string, unknown>, problems: number) {
      const self = this as any
      this.blocked = problems > 0
      this.lastPublished = JSON.stringify(value)
      if (this.lastPublished !== JSON.stringify(self.dataValue)) self.setValue(value, { modified: true })
      this.applySaveState()
    }

    /** Salvar do diálogo fica desabilitado enquanto houver erro: o componente continua como estava. */
    private applySaveState() {
      const self = this as any
      const dialog: HTMLElement | null | undefined = self.element?.closest?.('.component-edit-container')
      dialog?.querySelectorAll<HTMLButtonElement>('[ref="saveButton"], [data-ref="saveButton"]').forEach((b) => {
        b.disabled = this.blocked
      })
    }
  }

  ;(Components as any).addComponent('tmsaconditions', TmsaConditionsComponent)
}
