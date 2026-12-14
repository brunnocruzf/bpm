/**
 * Componente `tmsafillmap` do formulário de edição da Consulta API: troca a tabela "Dado da API / Chave do campo
 * destino" por FillMapPanel.vue. O valor dele é o próprio `fillMap` do componente editado (key "fillMap"),
 * então o Salvar do Form.io grava o que o painel monta, no mesmo formato de antes.
 */
import { Components } from '@formio/js'
import { createApp, defineComponent, h, reactive, type App } from 'vue'
import { setSaveBlocked } from './builderWindow'
import { fieldsFromSchema, type FieldInfo } from './conditions'
import FillMapPanel from './FillMapPanel.vue'
import { API_SYSTEM } from './systemLabel'
import type { FillRow, SourceField } from './fillmap'

export interface LookupSourceMeta { key: string; label: string; system?: string; fields: SourceField[] }

/** Campo da aba Exibição da Consulta API (entra em editForm do axlookup no lugar do datagrid de antes). */
export const FILLMAP_FIELD = { type: 'tmsafillmap', key: 'fillMap', input: true, weight: 2, label: 'Preencher campos com o resultado', tableView: false }

export function registerFillMapField(getSources: () => LookupSourceMeta[]) {
  const registry = (Components as any).components
  if (registry.tmsafillmap) return
  const Base = registry.component

  class TmsaFillMapComponent extends Base {
    static schema(...extend: any[]) {
      return Base.schema({ type: 'tmsafillmap', key: 'fillMap', label: 'Preencher campos com o resultado', input: true, tableView: false }, ...extend)
    }

    // sem `schema`: o construtor não coloca este componente na paleta
    static get builderInfo() {
      return { title: 'Preencher campos com o resultado', icon: 'list', weight: 0 }
    }

    get defaultSchema() {
      return TmsaFillMapComponent.schema()
    }

    get emptyValue() {
      return []
    }

    private vueApp: App | null = null
    private blocked = false
    private lastPublished = ''
    private context: { sources: SourceField[]; system: string; fields: FieldInfo[]; value: unknown } | null = null

    render() {
      return super.render('<div ref="tmsaFillMap"></div>')
    }

    attach(element: HTMLElement) {
      const result = super.attach(element)
      const self = this as any
      self.loadRefs(element, { tmsaFillMap: 'single' })
      const host: HTMLElement | undefined = self.refs.tmsaFillMap
      this.unmountPanel()
      if (!host) return result

      const context = reactive<{ sources: SourceField[]; system: string; fields: FieldInfo[]; value: unknown }>({ ...this.contextData(), value: self.dataValue })
      this.context = context
      this.vueApp = createApp(defineComponent({
        render: () => h(FillMapPanel, { modelValue: context.value, sources: context.sources, fields: context.fields, system: context.system, onChange: (rows: FillRow[], problems: number) => this.publish(rows, problems) }),
      }))
      this.vueApp.mount(host)
      // fonte, chave e campos mudam em outras abas e campos do diálogo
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

    private contextData() {
      const self = this as any
      const sourceKey = String(self.rootValue?.lookupSource ?? '')
      const source = getSources().find((s) => s.key === sourceKey)
      const selfKey = String(self.rootValue?.key || self.options?.editComponent?.key || '')
      return {
        sources: source?.fields ?? [],
        system: source?.system ?? API_SYSTEM,
        fields: fieldsFromSchema(self.options?.editForm?.components ?? [], selfKey),
      }
    }

    /** Só mexe no painel se o resultado mudou: cada mudança do painel gera um "change" do formulário. */
    private refreshContext() {
      if (!this.context) return
      const next = this.contextData()
      if (JSON.stringify(next.sources) !== JSON.stringify(this.context.sources)) this.context.sources = next.sources
      if (next.system !== this.context.system) this.context.system = next.system
      if (JSON.stringify(next.fields) !== JSON.stringify(this.context.fields)) this.context.fields = next.fields
    }

    private publish(rows: FillRow[], problems: number) {
      const self = this as any
      this.blocked = problems > 0
      this.lastPublished = JSON.stringify(rows)
      if (this.lastPublished !== JSON.stringify(self.dataValue ?? [])) self.setValue(rows, { modified: true })
      this.applySaveState()
    }

    /** Salvar do diálogo fica desabilitado enquanto houver erro: o componente continua como estava. */
    private applySaveState() {
      setSaveBlocked((this as any).element, 'fillmap', this.blocked)
    }
  }

  ;(Components as any).addComponent('tmsafillmap', TmsaFillMapComponent)
}
