import type { FormSchema } from '@/api/types'

/**
 * Cópia local do que ainda não chegou ao servidor no editor (XML do diagrama em edição e formulários pendentes),
 * para recuperar depois de recarregar ou fechar a aba. IndexedDB (o XML pode ser grande), chave por
 * usuário + rascunho, com a `lockVersion` da época. Validade de 7 dias; tudo é apagado no logout.
 */
export interface LocalDraft {
  key: string
  lockVersion: number
  at: number
  xml: string | null
  forms: Record<string, { title: string; schema: FormSchema }>
}

const DB = 'bpm-editor'
const STORE = 'drafts'
export const LOCAL_DRAFT_TTL_MS = 7 * 86_400_000

export const localDraftKey = (userId: string, flowKey: string, version: number) => `${userId}:${flowKey}:${version}`

function open(): Promise<IDBDatabase | null> {
  if (typeof indexedDB === 'undefined') return Promise.resolve(null)
  return new Promise((resolve) => {
    try {
      const req = indexedDB.open(DB, 1)
      req.onupgradeneeded = () => req.result.createObjectStore(STORE, { keyPath: 'key' })
      req.onsuccess = () => resolve(req.result)
      req.onerror = () => resolve(null)
    } catch {
      resolve(null)
    }
  })
}

async function run<T>(mode: IDBTransactionMode, fn: (s: IDBObjectStore) => IDBRequest<T>): Promise<T | null> {
  const db = await open()
  if (!db) return null
  return new Promise((resolve) => {
    try {
      const req = fn(db.transaction(STORE, mode).objectStore(STORE))
      req.onsuccess = () => resolve(req.result)
      req.onerror = () => resolve(null)
    } catch {
      resolve(null)
    } finally {
      db.close()
    }
  })
}

export async function saveLocalDraft(d: LocalDraft) {
  await run('readwrite', (s) => s.put(JSON.parse(JSON.stringify(d))))
}

/** A cópia, se existir e não tiver vencido (a vencida é apagada). */
export async function readLocalDraft(key: string, now = Date.now()): Promise<LocalDraft | null> {
  const d = (await run<LocalDraft | undefined>('readonly', (s) => s.get(key))) ?? null
  if (d && now - d.at > LOCAL_DRAFT_TTL_MS) {
    await deleteLocalDraft(key)
    return null
  }
  return d
}

export async function deleteLocalDraft(key: string) {
  await run('readwrite', (s) => s.delete(key))
}

export async function clearLocalDrafts() {
  await run('readwrite', (s) => s.clear())
}
