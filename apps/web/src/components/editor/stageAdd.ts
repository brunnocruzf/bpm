import type { StageType } from '@/api/types'

/** Botões "Adicionar …" do editor de etapas (lista e popover do trilho recolhido). */
export const STAGE_ADD: { type: StageType; label: string; icon: string }[] = [
  { type: 'user_task', label: 'Adicionar etapa', icon: 'pi-plus' },
  { type: 'exclusive_gateway', label: 'Adicionar decisão', icon: 'pi-question' },
  { type: 'parallel_gateway', label: 'Adicionar caminhos paralelos', icon: 'pi-clone' },
  { type: 'service_task', label: 'Adicionar integração', icon: 'pi-cog' },
  { type: 'timer', label: 'Adicionar timer', icon: 'pi-clock' },
  { type: 'end', label: 'Adicionar fim', icon: 'pi-stop' },
]
