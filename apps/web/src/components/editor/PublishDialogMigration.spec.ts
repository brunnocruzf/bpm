import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/api/http'
import type { MigrationCheck } from '@/api/types'
import PublishDialog from './PublishDialog.vue'

vi.mock('@/composables/notify', () => ({ useNotify: () => ({ error: vi.fn(), success: vi.fn(), info: vi.fn() }) }))
vi.mock('@/api/http', async (importOriginal) => ({ ...await importOriginal<typeof import('@/api/http')>(), api: vi.fn(), apiBlob: vi.fn(), saveBlob: vi.fn() }))

const Dialog = { props: ['visible', 'header'], template: '<div v-if="visible"><h2>{{ header }}</h2><slot /><slot name="footer" /></div>' }
const diff = { version: 2, against: 1, summary: { added: 0, removed: 0, changed: 0, incompatible: 0 }, sections: [] }
const check = (over: Partial<MigrationCheck> = {}): MigrationCheck => ({ fromVersion: 1, toVersion: 2, runningCount: 7, compatible: true, reasons: [], changes: [], ...over })

async function render(c: MigrationCheck | Error) {
  vi.mocked(api).mockImplementation(((path: string) => (path.endsWith('/migration-check') ? (c instanceof Error ? Promise.reject(c) : Promise.resolve(c)) : Promise.resolve(diff))) as never)
  const w = mount(PublishDialog, { props: { visible: true, base: '/definitions/irr/versions/2', flowName: 'Item Reprovado', version: 2, running: 0 }, global: { stubs: { Dialog } } })
  await flushPromises()
  return w
}
const tab = (w: Awaited<ReturnType<typeof render>>) => w.findAll('[role="tab"]').find((t) => t.text().includes('Solicitações em andamento'))
const publishBtn = (w: Awaited<ReturnType<typeof render>>) => w.findAll('button').find((b) => b.text().startsWith('Publicar'))!

describe('N14: publicar com solicitações em andamento', () => {
  beforeEach(() => vi.clearAllMocks())

  it('compatível: oferece migrar (recomendado) e o botão publica e migra as N', async () => {
    const w = await render(check({ changes: [{ kind: 'text_changed', title: '11 — Gerar RACF', detail: 'Prazo: 3 → 5 dias úteis' }] }))
    expect(tab(w)!.text()).toContain('7')
    expect(publishBtn(w).text()).toBe('Publicar v2 e migrar 7')
    await tab(w)!.trigger('click')
    expect(w.text()).toContain('Esta mudança é compatível com as 7 solicitações em andamento.')
    expect(w.text()).toContain('Prazo: 3 → 5 dias úteis')
    expect(w.text()).toContain('Aplicar também às 7 em andamento')
    await publishBtn(w).trigger('click')
    expect(w.emitted('confirm')![0]).toEqual([{ migrate: true }])
  })

  it('"Só para as novas" publica sem migrar', async () => {
    const w = await render(check())
    await tab(w)!.trigger('click')
    await w.findAll('input[name="pub-migrate"]')[1].setValue(true)
    expect(publishBtn(w).text()).toBe('Publicar v2')
    await publishBtn(w).trigger('click')
    expect(w.emitted('confirm')![0]).toEqual([{ migrate: false }])
  })

  it('incompatível: mostra cada motivo com a contagem, sem opção de migrar, e publica só para as novas', async () => {
    const w = await render(check({ compatible: false, reasons: [
      { code: 'stage_removed', text: 'Etapa removida: «Analisar»', count: 4 },
      { code: 'required_field', text: 'Campo novo obrigatório em etapa já aberta: Análise · Motivo', count: 1 },
    ] }))
    expect(publishBtn(w).text()).toBe('Publicar v2 (só novas)')
    await tab(w)!.trigger('click')
    expect(w.text()).toContain('Esta mudança não pode ser aplicada às 7 solicitações em andamento.')
    expect(w.text()).toContain('Etapa removida: «Analisar»')
    expect(w.text()).toContain('4 solicitações são afetadas.')
    expect(w.text()).toContain('1 solicitação é afetada.')
    expect(w.find('input[name="pub-migrate"]').exists()).toBe(false)
    await publishBtn(w).trigger('click')
    expect(w.emitted('confirm')![0]).toEqual([{ migrate: false }])
  })

  it('sem solicitações em andamento, primeira versão ou falha da conferência: nada é oferecido', async () => {
    for (const c of [check({ runningCount: 0 }), check({ fromVersion: null }), new Error('falhou')]) {
      const w = await render(c)
      expect(tab(w)).toBeUndefined()
      expect(publishBtn(w).text()).toBe('Publicar v2')
      await publishBtn(w).trigger('click')
      expect(w.emitted('confirm')![0]).toEqual([{ migrate: false }])
    }
  })
})
