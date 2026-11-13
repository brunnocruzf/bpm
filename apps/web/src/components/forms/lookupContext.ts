/**
 * Onde o formulário está aberto (M19): a API só responde a consulta (GET /lookups/{source}) com contexto —
 * taskId na tarefa (inclusive a de teste), flowKey na abertura publicada, flowKey + version no editor e na
 * abertura do teste de rascunho. Vai como opção `bpmContext` do createForm, por formulário, e vale também
 * dentro de grades (o campo da linha enxerga a raiz).
 */
export interface LookupContext { taskId?: string; flowKey?: string; version?: number }

export function lookupQuery(component: any): Record<string, string | number> {
  const ctx: LookupContext = component?.root?.options?.bpmContext ?? component?.options?.bpmContext ?? {}
  if (ctx.taskId) return { taskId: ctx.taskId }
  if (ctx.flowKey) return ctx.version ? { flowKey: ctx.flowKey, version: ctx.version } : { flowKey: ctx.flowKey }
  return {}
}
