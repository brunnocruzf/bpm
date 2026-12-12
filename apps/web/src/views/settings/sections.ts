export interface SettingsSection {
  name: string; slug: string; label: string; icon: string; description: string
  /** Só existe quando este é o provedor de identidade da instância (BPM_IDENTITY_PROVIDER; ADR-0033). */
  provider?: 'entra'
}

/**
 * Seções do provedor inativo somem do menu. Isto é só conveniência: o servidor também fecha essas rotas (404),
 * porque o SPA nunca é a autoridade.
 */
export function visibleSettingsSections(provider: string): SettingsSection[] {
  return SETTINGS_SECTIONS.filter((s) => !s.provider || s.provider === provider)
}

export const SETTINGS_SECTIONS: SettingsSection[] = [
  { name: 'settings-branding', slug: 'branding', label: 'Organização e identidade visual', icon: 'pi-palette', description: 'Nome, logos, favicon e cores com contraste acessível.' },
  { name: 'settings-entra-auth', slug: 'entra/auth', label: 'Entra ID — login da aplicação', icon: 'pi-sign-in', provider: 'entra', description: 'SPA (MSAL + PKCE) e validação do access token na API.' },
  { name: 'settings-entra-directory', slug: 'entra/directory-sync', label: 'Entra ID — usuários e grupos', icon: 'pi-users', provider: 'entra', description: 'Importação via Microsoft Graph (app-only, somente leitura).' },
  { name: 'settings-email', slug: 'email', label: 'E-mail e notificações', icon: 'pi-envelope', description: 'Provedor, remetente, teste de conexão e envio de teste.' },
  { name: 'settings-audit', slug: 'audit-retention', label: 'Auditoria e retenção', icon: 'pi-shield', description: 'Prazo aprovado, arquivamento e expurgo controlado.' },
  { name: 'settings-reports', slug: 'reports', label: 'Relatórios e modelos', icon: 'pi-file-pdf', description: 'Renderer, confidencialidade e modelos versionados.' },
  { name: 'settings-backups', slug: 'backups', label: 'Backup e recuperação', icon: 'pi-database', description: 'Agendamentos, restauração, envio ao Azure e preparo para recuperação de desastre.' },
  { name: 'settings-attachments-storage', slug: 'attachments-storage', label: 'Armazenamento de anexos', icon: 'pi-cloud-upload', description: 'Onde os arquivos dos formulários são gravados: plataforma ou Azure Blob Storage.' },
  { name: 'settings-publishing', slug: 'publishing', label: 'Publicação de fluxos', icon: 'pi-send', description: 'Se quem alterou o rascunho pode publicá-lo ou se outra pessoa precisa fazer isso.' },
  { name: 'settings-form-packages', slug: 'form-packages', label: 'Pacotes de formulário', icon: 'pi-box', description: 'Quais conjuntos de componentes aparecem na paleta do editor de formulários.' },
  { name: 'settings-teams', slug: 'teams', label: 'Notificações no Teams', icon: 'pi-comments', description: 'Os avisos por e-mail também vão pelo Teams, por uma conexão do catálogo.' },
  { name: 'settings-ai-agent', slug: 'ai-agent', label: 'Agente de BPMN (IA)', icon: 'pi-sparkles', description: 'Ajuda quem desenha fluxos a montar etapas, rotas e formulários a partir de um pedido em texto.' },
  { name: 'settings-calendars', slug: 'calendars', label: 'Calendários úteis', icon: 'pi-calendar', description: 'Expediente, feriados e fuso usados nos prazos de novas tarefas.' },
]
