export interface SettingsSection { name: string; slug: string; label: string; icon: string; description: string }

export const SETTINGS_SECTIONS: SettingsSection[] = [
  { name: 'settings-api-access', slug: 'api-access', label: 'API e webhooks', icon: 'pi-key', description: 'Contas de serviço, assinaturas e histórico de entregas.' },
  { name: 'settings-branding', slug: 'branding', label: 'Organização e identidade visual', icon: 'pi-palette', description: 'Nome, logos, favicon e cores com contraste acessível.' },
  { name: 'settings-auth-login', slug: 'identity/provider', label: 'Autenticação — login da aplicação', icon: 'pi-sign-in', description: 'Escolha o provedor de identidade (Microsoft Entra ID ou Google Workspace) e configure o login.' },
  { name: 'settings-auth-directory', slug: 'entra/directory-sync', label: 'Autenticação — usuários e grupos', icon: 'pi-users', description: 'De onde vêm as pessoas e os grupos: importação do provedor escolhido.' },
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
