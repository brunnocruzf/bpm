/** Tour guiado (N30): tipos do roteiro, do motor e da API. O roteiro é dado tipado, nunca JSX. */
import type { Permission } from '@/permissions'

export type StepKind = 'explicar' | 'agir' | 'observar'
export type Side = 'right' | 'left' | 'bottom' | 'top'
export type PartId = 1 | 2 | 3 | 4

/** O que a pessoa faz para concluir um passo de ação. O tour nunca clica por ela. */
export interface Gesture {
  /** evento confirmado pela tela, restrito à chave do exemplo da pessoa */
  event?: string
  /** clique num elemento com este `data-tour` (fase de captura: o clique segue para a tela) */
  click?: string
  /** a tela passa a ser esta rota (e, se houver, estes parâmetros de consulta) */
  route?: { name: string; query?: Record<string, string> }
}

export interface TourStep {
  /** permite trabalhar em toda a área do construtor/desenho sem bloquear arrastar e soltar */
  workspace?: boolean
  /** id do roteiro ("2.4"): é o que o servidor guarda, nunca texto digitado */
  id: string
  kind: StepKind
  title: string
  /** `**negrito**` é o único recurso de formatação */
  text: string
  /** `data-tour` do elemento; vale o primeiro que existir. Sem alvo: balão no centro da tela */
  target?: string | string[]
  side?: Side
  term?: { name: string; text: string }
  why?: string
  gesture?: Gesture
  /** depois do gesto, o tour espera o sistema (passo Observar) */
  afterClick?: { route: string; title: string; text: string }
  /** botão do balão que faz algo fictício e explícito (o único preenchimento permitido) */
  action?: { id: 'fill-example'; label: string }
  /** só aparece se a pessoa puder abrir ao menos uma destas telas (mesma regra do menu) */
  routes?: string[]
  /** só aparece se a pessoa tiver ao menos uma destas permissões */
  can?: Permission[]
  /** só para quem NÃO abre nenhuma destas telas */
  withoutRoutes?: string[]
  /** o alvo pode demorar a existir (dados do motor): espera até 30 s e pede à tela que recarregue a cada 4 s */
  slow?: boolean
  /** texto do balão Observar enquanto o alvo não existe (só para passo lento) */
  wait?: { title: string; text: string }
  /** último passo da parte: abre o diálogo de fim de parte em vez de um balão */
  end?: boolean
  /** dica curta abaixo do texto */
  hint?: string
}

export interface TourPart {
  id: PartId
  title: string
  minutes: number
  summary: string
  /** o que a pessoa viu (diálogo de fim de parte) */
  seen: string[]
  /** a parte ainda não foi entregue (Fase 2) */
  soon?: boolean
  /** quantidade de passos quando o roteiro ainda não está no código (Parte 1) */
  count?: number
  /** só pessoas com perfil de desenho */
  needsDesign?: boolean
  /** só pessoas com o papel de administrador */
  needsAdmin?: boolean
  /** só se o agente de IA estiver ligado na organização (disponibilidade devolvida pelo servidor) */
  needsAgent?: boolean
  steps: TourStep[]
}

export type TourOffer = 'dialog' | 'strip' | 'none'
export type TourStatus = 'not_started' | 'in_progress' | 'completed' | 'dismissed'
export interface TourExample {
  status: 'ready' | 'preparing' | 'missing'
  /** o exemplo não aparece no Catálogo: é alcançado por esta chave (null quando foi apagado) */
  flowKey: string | null
  flowName?: string | null
  instanceId?: string | null
  instanceNumber?: string | null
  canDesign?: boolean
}
export interface TourState {
  offer: TourOffer
  state: TourStatus
  part: number | null
  step: string | null
  completedParts: number[]
  snoozeCount: number
  example: TourExample | null
  updatedAt?: string | null
}
export interface TourProgressBody { part: number | null; step: string | null; completedParts: number[]; /** último passo do tour: o servidor conclui o tour e apaga o exemplo */ finished?: boolean }
