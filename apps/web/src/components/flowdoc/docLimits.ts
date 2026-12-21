/**
 * Limites de tamanho que o servidor aplica (apps/api/app/FlowDoc/FlowDocFields.php e openapi.yaml). Passou do limite, o
 * servidor recusa o rascunho inteiro com 422 e o texto digitado se perde ao recarregar: os campos já param de aceitar.
 */
export const ITEM_LIMITS = { name: 90, summary: 240, code: 40 } as const

/** Documentação do fluxo (painel "Fluxo"). */
export const PROFILE_LIMITS = {
  objective: 600, scope: 1000, trigger: 1000, outputs: 1000, rules: 2000, kpis: 2000, code: 40,
  /** itens de lista: quantos e o tamanho de cada um */
  systems: 30, system: 80, tags: 10, tag: 30, areas: 10,
  risks: 30, risk: 300, control: 300, glossary: 100, term: 80, definition: 400, links: 30, linkTitle: 120, linkRef: 300,
} as const

/** Documentação de um elemento (painel do elemento). */
export const ELEMENT_LIMITS = {
  description: 2000, responsible: 200, inputs: 500, outputs: 500, rules: 1000, criterion: 500, risks: 500, controls: 500,
  evidence: 300, reference: 200, storage: 200, notes: 1000,
  systems: 20, system: 80, links: 20, linkTitle: 120, linkRef: 300,
} as const
