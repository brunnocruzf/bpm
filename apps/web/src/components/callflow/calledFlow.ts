import { ref } from 'vue'
import { api } from '@/api/http'
import type { CatalogItem, FieldInfo, FormSchema, Version } from '@/api/types'

/** Fluxos publicados (GET /catalog/processes), compartilhado pelo editor para não buscar a cada etapa. */
const flows = ref<CatalogItem[]>([])
let loading: Promise<void> | null = null

export function usePublishedFlows() {
  async function load(force = false) {
    if (loading && !force) return loading
    loading = api<{ data: CatalogItem[] }>('/catalog/processes')
      .then((res) => { flows.value = res.data })
      .catch(() => { flows.value = [] })
    return loading
  }
  return { flows, load }
}

/** Campo do fluxo chamado, com a marca de obrigatório no formulário em que ele aparece. */
export interface CalledField extends FieldInfo { required: boolean }

export interface CalledFlow {
  flowKey: string
  version: number
  openingFields: CalledField[]
  allFields: CalledField[]
}

type Comp = Record<string, any>

function walk(components: Comp[] | undefined, out: Comp[]) {
  for (const c of components ?? []) {
    out.push(c)
    walk(c.components, out)
    for (const col of c.columns ?? []) walk(col.components, out)
    for (const row of c.rows ?? []) if (Array.isArray(row)) for (const cell of row) walk(cell?.components, out)
  }
}

/**
 * Campo obrigatório da abertura que precisa de entrada: a mesma regra que o servidor aplica ao validar
 * (ignora condicional, calculado, automático e desabilitado). O servidor continua sendo quem decide.
 */
export function requiredOpeningKeys(schema: FormSchema | undefined): Set<string> {
  const all: Comp[] = []
  walk((schema as { components?: Comp[] } | undefined)?.components, all)
  return new Set(all
    .filter((c) => c.key && c.input !== false && c.validate?.required && !c.disabled && !c.calculateValue && !c.conditional?.show && !c.customConditional && !c.tmsaAuto && !c.tmsaCalculated)
    .map((c) => String(c.key)))
}

/** Lê a versão do fluxo chamado (campos e formulário de abertura). Lança erro se a versão não puder ser lida. */
export async function loadCalledFlow(flowKey: string, version: number): Promise<CalledFlow> {
  const base = `/definitions/${encodeURIComponent(flowKey)}/versions/${version}`
  const v = await api<Version>(base)
  const opening = v.stages.find((s) => s.key === v.openingStageKey)
  let required = new Set<string>()
  if (opening?.form) {
    const form = await api<{ schema: FormSchema }>(`${base}/forms/${encodeURIComponent(opening.form.formKey)}`)
    required = requiredOpeningKeys(form.schema)
  }
  const withFlag = (f: FieldInfo): CalledField => ({ ...f, required: required.has(f.key) })
  const all = v.fields.map(withFlag)
  return {
    flowKey,
    version,
    allFields: all,
    openingFields: all.filter((f) => !!v.openingStageKey && f.stages.includes(v.openingStageKey)),
  }
}

/** Obrigatórios do fluxo chamado que ainda não recebem nenhum campo desta solicitação. */
export function missingRequired(called: CalledFlow | null, inputs: { from: string; to: string }[]): CalledField[] {
  if (!called) return []
  return called.openingFields.filter((f) => f.required && !inputs.some((i) => i.to === f.key && i.from))
}
