import { ref } from 'vue'

export type ProviderChoice = 'entra' | 'google' | 'none'

/**
 * Provedor que Configurações → Autenticação está mostrando/configurando. É só estado de tela, compartilhado entre
 * "login da aplicação" e "usuários e grupos" para que as duas páginas falem do mesmo provedor. Quem decide o provedor
 * EM USO é o servidor (identity/provider); escolher aqui não muda o login de ninguém.
 */
export const configuringProvider = ref<ProviderChoice | null>(null)

export const PROVIDER_LABEL: Record<ProviderChoice, string> = {
  entra: 'Microsoft Entra ID',
  google: 'Google Workspace',
  none: 'Nenhum (somente conta local)',
}
