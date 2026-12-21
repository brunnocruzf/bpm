import { ref } from 'vue'
import { api } from '@/api/http'

export interface PersonOption { id: string; name: string; area: string | null; type: 'user' | 'group'; is_active: boolean | null }

interface DirectoryRow { type: 'user' | 'group'; id: string; name: string; area?: string | null; active?: boolean }

const toOption = (r: DirectoryRow): PersonOption => ({ id: r.id, name: r.name, area: r.area ?? null, type: r.type, is_active: r.active ?? null })

/**
 * Busca no diretório do editor de fluxos (GET /directory/people): até 20 grupos e 20 usuários ativos por consulta, por nome.
 * É a rota de quem edita fluxos; /admin/users exige administração e o designer recebe 403. Grupos só quando pedidos.
 */
export async function searchPeople(q: string, opts: { groups?: boolean } = {}): Promise<PersonOption[]> {
  const res = await api<{ data: DirectoryRow[] }>('/directory/people', { query: { q: q.trim() || undefined } })
  return res.data.filter((r) => r.active !== false && (opts.groups || r.type === 'user')).map(toOption)
}

const cache = ref<PersonOption[] | null>(null)
let pending: Promise<void> | null = null

/**
 * Pessoas para escolher sem busca (as 20 primeiras do diretório): atalho do diálogo de fechar revisão, que ainda tem a
 * busca ao lado (`PersonPicker`) para quem não está entre elas. É da rota de quem edita (leitor comum leva 403): chame só
 * quando a tela for usada, nunca ao montar. Se falhar, a lista segue vazia.
 */
export function usePeople() {
  const people = cache
  const failed = ref(false)
  async function load() {
    if (cache.value) return
    pending ??= searchPeople('')
      .then((r) => { cache.value = r })
      .catch(() => { failed.value = true; cache.value = [] })
      .finally(() => { pending = null })
    await pending
  }
  return { people, failed, load }
}

/** só para os testes */
export function resetPeople() { cache.value = null; pending = null }
