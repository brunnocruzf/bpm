import { ref } from 'vue'
import { api } from '@/api/http'
import { flowDocApi } from '@/api/flowDoc'

export interface LinkOption { key: string; label: string }

const documents = ref<LinkOption[]>([])
const executables = ref<LinkOption[]>([])
let loading: Promise<void> | null = null

/**
 * Opções dos campos que apontam para outro item do catálogo: documento detalhado, documento relacionado e fluxo
 * executável correspondente. O servidor recusa o rascunho inteiro (422) se a chave não existir, então a tela só deixa escolher
 * entre os que existem. Se uma lista não carregar, o campo segue com "Nenhum" e o valor já gravado.
 */
export function useDocLinkOptions() {
  function load(force = false): Promise<void> {
    if (loading && !force) return loading
    loading = (async () => {
      const [docs, flows] = await Promise.allSettled([
        flowDocApi.list(),
        api<{ data: { key: string; name: string; publishedVersion?: unknown }[] }>('/catalog/processes'),
      ])
      if (docs.status === 'fulfilled') {
        documents.value = docs.value.data.map((d) => ({ key: d.key, label: `${d.code ? `${d.code} · ` : ''}${d.name}` }))
      }
      if (flows.status === 'fulfilled') {
        executables.value = flows.value.data.map((f) => ({ key: f.key, label: f.publishedVersion ? f.name : `${f.name} (em construção)` }))
      }
    })()
    return loading
  }
  return { documents, executables, load }
}

/** só para os testes */
export function resetDocLinkOptions() { documents.value = []; executables.value = []; loading = null }

/** O rótulo de uma chave já gravada, mesmo que ela não esteja mais na lista (arquivada, sem acesso). */
export function withCurrent(options: LinkOption[], current: string | null | undefined): LinkOption[] {
  return current && !options.some((o) => o.key === current) ? [{ key: current, label: current }, ...options] : options
}
