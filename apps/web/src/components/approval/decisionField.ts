import type { FormSchema } from '@/api/types'

type Comp = Record<string, any>

const norm = (s: unknown) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').trim().toLowerCase()
const APPROVE = ['aprovar', 'aprovado', 'sim']
const REJECT = ['reprovar', 'reprovado', 'nao']

function walk(components: Comp[] | undefined, out: Comp[]) {
  for (const c of components ?? []) {
    out.push(c)
    walk(c.components, out)
    for (const col of c.columns ?? []) walk(col.components, out)
    for (const row of c.rows ?? []) if (Array.isArray(row)) for (const cell of row) walk(cell?.components, out)
  }
}

function options(c: Comp): string[] {
  const list: Comp[] = c.type === 'select' ? (c.data?.values ?? []) : (c.values ?? [])
  return list.flatMap((o) => [norm(o.value), norm(o.label)])
}

/**
 * Campo do formulário que conta como voto de uma aprovação múltipla: o configurado em decisionField ou, sem ele,
 * o primeiro campo de escolha obrigatório com as opções Aprovar e Reprovar (ou Sim e Não). É só leitura para a tela;
 * quem decide é o servidor.
 */
export function decisionFieldOf(schema: FormSchema | undefined, configured?: string | null): { key: string; label: string } | null {
  const all: Comp[] = []
  walk((schema as { components?: Comp[] } | undefined)?.components, all)
  const choice = all.filter((c) => (c.type === 'radio' || c.type === 'select') && c.key)
  const pick = configured
    ? choice.find((c) => c.key === configured)
    : choice.find((c) => c.validate?.required && options(c).some((o) => APPROVE.includes(o)) && options(c).some((o) => REJECT.includes(o)))
  return pick ? { key: pick.key, label: String(pick.label || pick.key) } : null
}
