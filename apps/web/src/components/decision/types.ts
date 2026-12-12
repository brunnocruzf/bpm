/**
 * Contratos do N13: Regras de decisão editáveis (/api/v1/admin/decision-tables).
 */

export type DecisionColumnType = 'number' | 'currency' | 'string' | 'boolean' | 'date'

export interface DecisionTableInputColumn {
  key: string
  label: string
  type: DecisionColumnType
  hint?: string
}

export interface DecisionTableOutputColumn {
  key: string
  label: string
  type: 'string'
  hint?: string
}

export interface DecisionTableRow {
  /** gerado pelo servidor se faltar; reenviar nos PUTs (o diff e o destaque usam) */
  id?: string
  conditions: Record<string, string | null>
  result: string
}

export interface DecisionTableDefaultRow {
  result: string
}

export interface DecisionTableSummary {
  id: string
  name: string
  description: string | null
  columnsSummary: string
  publishedVersion: number | null
  draftVersion: number | null
  hasDraft: boolean
  usedInFlowsCount: number
  updatedAt: string
}

export interface DecisionTableVersionInfo {
  version: number
  publishedAt: string
  publishedBy: { name: string }
}

export interface DecisionTableUsage {
  flowKey: string
  flowName: string
  stageKey: string
  stageName: string
  stageType: string
}

export interface DecisionTableDetail {
  id: string
  name: string
  description: string | null
  inputs: DecisionTableInputColumn[]
  output: DecisionTableOutputColumn
  rows: DecisionTableRow[]
  defaultRow: DecisionTableDefaultRow
  publishedVersion: number | null
  draftVersion: number | null
  hasDraft: boolean
  usedInFlowsCount: number
  updatedAt: string
  /** resultados distintos, linha padrão por último: base do mapa resultado → grupo */
  results?: string[]
  usedIn?: DecisionTableUsage[]
  versions?: number[]
  published?: {
    version: number
    inputs: DecisionTableInputColumn[]
    output: DecisionTableOutputColumn
    rows: DecisionTableRow[]
    defaultRow: DecisionTableDefaultRow
    results?: string[]
    publishedAt: string
    publishedBy?: { name: string }
  } | null
  draft?: {
    version: number
    name: string
    description: string | null
    inputs: DecisionTableInputColumn[]
    output: DecisionTableOutputColumn
    rows: DecisionTableRow[]
    defaultRow: DecisionTableDefaultRow
    updatedAt: string
  } | null
}

export interface DecisionTableTestRequest {
  inputs: Record<string, any>
  useDraft?: boolean
}

export interface DecisionTableTestResult {
  matchedRow: number | 'default'
  matchedRowId?: string | null
  result: string
  alsoMatchedRows?: number[]
  alsoMatchedRowIds?: string[]
  message: string
  matchedConditions?: string
  usedDraft?: boolean
}

export interface DecisionTableDiffChange {
  type: 'added' | 'modified' | 'removed'
  /** número da linha, ou "name" | "column" | "default" */
  row: number | string
  description: string
}

export interface DecisionTablePublishDiff {
  fromVersion: number | null
  toVersion: number
  changes: DecisionTableDiffChange[]
  usedInFlowsCount: number
  usedInFlowsNotice: string
  isValid: boolean
  validationMessage: string
  problems?: string[]
  warnings?: string[]
}
