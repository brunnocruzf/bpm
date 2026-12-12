import { computed } from 'vue'
import { auth } from '@/auth'
import { useSession } from '@/stores/session'

let loading: Promise<void> | null = null

/**
 * A Base é pública, mas reconhece a sessão quando existe. `ensureSession` carrega o perfil uma vez (um 401 numa rota
 * pública não redireciona); a edição só é oferecida a quem tem o papel Bpm.Admin, e a API confere de novo em toda escrita.
 */
export function useDocsAdmin() {
  const session = useSession()

  function ensureSession(): Promise<void> {
    if (session.me || !auth.isAuthenticated()) return Promise.resolve()
    loading ??= session.load()
      .catch(() => undefined)
      .finally(() => {
        loading = null
      })
    return loading
  }

  const isAdmin = computed(() => !!session.me?.roles.includes('Bpm.Admin'))

  return { session, ensureSession, isAdmin }
}
