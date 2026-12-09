/**
 * Ícones dos fluxos: 74 ícones Lucide em 7 grupos, com rótulo em português (mesma ordem do board 1b).
 * Cada ícone é importado pelo nome (tree-shaking). Os ids são os da API (`icon`); ampliar a lista é aditivo e
 * nunca se remove nem renomeia um id já gravado.
 */
import type { Component } from 'vue'
import {
  Workflow,
  FileText,
  ClipboardList,
  ClipboardCheck,
  FolderOpen,
  Inbox,
  Send,
  Mail,
  CalendarDays,
  Bell,
  Star,
  Flag,
  Bookmark,
  Tag,
  Wallet,
  Banknote,
  CreditCard,
  Receipt,
  Landmark,
  PiggyBank,
  Calculator,
  HandCoins,
  ChartNoAxesCombined,
  BadgeDollarSign,
  ShoppingCart,
  Package,
  Truck,
  Warehouse,
  Boxes,
  Store,
  Container,
  Forklift,
  PackageCheck,
  Route,
  Users,
  UserPlus,
  UserCheck,
  IdCard,
  Briefcase,
  GraduationCap,
  HeartPulse,
  Plane,
  Building2,
  Umbrella,
  ShieldCheck,
  BadgeCheck,
  Siren,
  HardHat,
  FlaskConical,
  SearchCheck,
  Scale,
  Gavel,
  FilePen,
  LockKeyhole,
  Laptop,
  Server,
  Wrench,
  Settings,
  KeyRound,
  Monitor,
  Headset,
  Bug,
  Cpu,
  Database,
  Handshake,
  Megaphone,
  Target,
  Leaf,
  Factory,
  Fuel,
  Zap,
  Gauge,
  Hammer,
  Lightbulb,
} from '@lucide/vue'

export interface FlowIconEntry { id: string; label: string; component: Component }
export interface FlowIconGroup { id: string; label: string; icons: FlowIconEntry[] }

export const DEFAULT_FLOW_ICON = 'workflow'

export const FLOW_ICON_GROUPS: FlowIconGroup[] = [
  { id: 'geral', label: 'Geral', icons: [
    { id: 'workflow', label: 'Fluxo de trabalho', component: Workflow },
    { id: 'file-text', label: 'Documento', component: FileText },
    { id: 'clipboard-list', label: 'Lista de tarefas', component: ClipboardList },
    { id: 'clipboard-check', label: 'Checklist', component: ClipboardCheck },
    { id: 'folder-open', label: 'Pasta', component: FolderOpen },
    { id: 'inbox', label: 'Caixa de entrada', component: Inbox },
    { id: 'send', label: 'Envio', component: Send },
    { id: 'mail', label: 'E-mail', component: Mail },
    { id: 'calendar-days', label: 'Agenda', component: CalendarDays },
    { id: 'bell', label: 'Aviso', component: Bell },
    { id: 'star', label: 'Favorito', component: Star },
    { id: 'flag', label: 'Marco', component: Flag },
    { id: 'bookmark', label: 'Marcador', component: Bookmark },
    { id: 'tag', label: 'Etiqueta', component: Tag },
  ] },
  { id: 'financeiro', label: 'Financeiro', icons: [
    { id: 'wallet', label: 'Carteira', component: Wallet },
    { id: 'banknote', label: 'Cédula', component: Banknote },
    { id: 'credit-card', label: 'Cartão', component: CreditCard },
    { id: 'receipt', label: 'Recibo', component: Receipt },
    { id: 'landmark', label: 'Banco', component: Landmark },
    { id: 'piggy-bank', label: 'Cofrinho', component: PiggyBank },
    { id: 'calculator', label: 'Calculadora', component: Calculator },
    { id: 'hand-coins', label: 'Adiantamento', component: HandCoins },
    { id: 'chart-no-axes-combined', label: 'Indicadores', component: ChartNoAxesCombined },
    { id: 'badge-dollar-sign', label: 'Pagamento', component: BadgeDollarSign },
  ] },
  { id: 'compras-e-logistica', label: 'Compras e logística', icons: [
    { id: 'shopping-cart', label: 'Carrinho de compras', component: ShoppingCart },
    { id: 'package', label: 'Pacote', component: Package },
    { id: 'truck', label: 'Caminhão', component: Truck },
    { id: 'warehouse', label: 'Armazém', component: Warehouse },
    { id: 'boxes', label: 'Estoque', component: Boxes },
    { id: 'store', label: 'Loja', component: Store },
    { id: 'container', label: 'Contêiner', component: Container },
    { id: 'forklift', label: 'Empilhadeira', component: Forklift },
    { id: 'package-check', label: 'Recebimento', component: PackageCheck },
    { id: 'route', label: 'Rota', component: Route },
  ] },
  { id: 'pessoas-e-rh', label: 'Pessoas e RH', icons: [
    { id: 'users', label: 'Equipe', component: Users },
    { id: 'user-plus', label: 'Admissão', component: UserPlus },
    { id: 'user-check', label: 'Aprovação de colaborador', component: UserCheck },
    { id: 'id-card', label: 'Crachá', component: IdCard },
    { id: 'briefcase', label: 'Maleta', component: Briefcase },
    { id: 'graduation-cap', label: 'Treinamento', component: GraduationCap },
    { id: 'heart-pulse', label: 'Saúde', component: HeartPulse },
    { id: 'plane', label: 'Viagem', component: Plane },
    { id: 'building-2', label: 'Empresa', component: Building2 },
    { id: 'umbrella', label: 'Seguro', component: Umbrella },
  ] },
  { id: 'qualidade-e-seguranca', label: 'Qualidade e segurança', icons: [
    { id: 'shield-check', label: 'Conformidade', component: ShieldCheck },
    { id: 'badge-check', label: 'Certificação', component: BadgeCheck },
    { id: 'siren', label: 'Ocorrência', component: Siren },
    { id: 'hard-hat', label: 'Segurança do trabalho', component: HardHat },
    { id: 'flask-conical', label: 'Laboratório', component: FlaskConical },
    { id: 'search-check', label: 'Auditoria', component: SearchCheck },
    { id: 'scale', label: 'Jurídico', component: Scale },
    { id: 'gavel', label: 'Decisão', component: Gavel },
    { id: 'file-pen', label: 'Contrato', component: FilePen },
    { id: 'lock-keyhole', label: 'Acesso restrito', component: LockKeyhole },
  ] },
  { id: 'ti-e-manutencao', label: 'TI e manutenção', icons: [
    { id: 'laptop', label: 'Notebook', component: Laptop },
    { id: 'server', label: 'Servidor', component: Server },
    { id: 'wrench', label: 'Manutenção', component: Wrench },
    { id: 'settings', label: 'Configuração', component: Settings },
    { id: 'key-round', label: 'Acesso', component: KeyRound },
    { id: 'monitor', label: 'Computador', component: Monitor },
    { id: 'headset', label: 'Suporte', component: Headset },
    { id: 'bug', label: 'Defeito', component: Bug },
    { id: 'cpu', label: 'Sistema', component: Cpu },
    { id: 'database', label: 'Dados', component: Database },
  ] },
  { id: 'operacao-e-comercial', label: 'Operação e comercial', icons: [
    { id: 'handshake', label: 'Parceria', component: Handshake },
    { id: 'megaphone', label: 'Comunicado', component: Megaphone },
    { id: 'target', label: 'Meta', component: Target },
    { id: 'leaf', label: 'Meio ambiente', component: Leaf },
    { id: 'factory', label: 'Fábrica', component: Factory },
    { id: 'fuel', label: 'Combustível', component: Fuel },
    { id: 'zap', label: 'Energia', component: Zap },
    { id: 'gauge', label: 'Desempenho', component: Gauge },
    { id: 'hammer', label: 'Obra', component: Hammer },
    { id: 'lightbulb', label: 'Ideia', component: Lightbulb },
  ] },
]

export const FLOW_ICONS: FlowIconEntry[] = FLOW_ICON_GROUPS.flatMap((g) => g.icons)
const byId = new Map(FLOW_ICONS.map((i) => [i.id, i]))

/** Grupo de cada ícone, para abrir o seletor no grupo do ícone atual. */
export function flowIconGroupId(id: string | null | undefined): string | null {
  if (!id) return null
  return FLOW_ICON_GROUPS.find((g) => g.icons.some((i) => i.id === id))?.id ?? null
}

/** Componente do ícone; `null`, vazio ou id desconhecido (a API pode ganhar ícones antes do SPA) caem no padrão: nunca quebra a tela. */
export function resolveFlowIcon(id: string | null | undefined): Component {
  return (id ? byId.get(id) : undefined)?.component ?? byId.get(DEFAULT_FLOW_ICON)!.component
}

/** Rótulo em português para dicas e leitor de tela; sem ícone ou id desconhecido, o do padrão. */
export function flowIconLabel(id: string | null | undefined): string {
  return (id ? byId.get(id) : undefined)?.label ?? byId.get(DEFAULT_FLOW_ICON)!.label
}

/** O id existe no registro? */
export function isKnownFlowIcon(id: string | null | undefined): id is string {
  return !!id && byId.has(id)
}

const fold = (s: string) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()

/** Busca sem diferenciar maiúsculas e acentos, no rótulo em português e no identificador. */
export function searchFlowIcons(query: string): FlowIconEntry[] {
  const q = fold(query.trim())
  if (!q) return []
  return FLOW_ICONS.filter((i) => fold(i.label).includes(q) || i.id.includes(q))
}
