import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import DocSheetDialog from './DocSheetDialog.vue'
import type { DocItem, DocProfile } from './types'

const DialogStub = {
  props: ['visible', 'header'],
  template: '<div v-if="visible" class="dlg-stub"><slot /><slot name="footer" /></div>',
}

const item = (): DocItem => ({
  key: 'compra_doc', name: 'Compra de materiais', summary: null, area: 'Compras', icon: null, code: 'POP-COM-001', mapping: 'as-is',
  owner: { id: 'u1', name: 'Carlos Lima' }, tags: [], states: ['current'], current: null, pending: null, returned: null, draftChanged: false,
  editing: null, pinned: false, archivedAt: null, updatedAt: '2026-10-02T10:00:00Z',
  permissions: { canSeeDraft: true, canEdit: true, canRequestReview: true, canReview: false, canApprove: false, canManageAccess: true, canArchive: false, canDelete: false },
})
const profile = (nextReviewOn: string | null): DocProfile => ({
  objective: 'Padronizar compras.', scope: 'Da requisição ao recebimento.', trigger: '', outputs: '', involvedAreas: [], systems: [], rules: '', kpis: '',
  risks: [], glossary: [], related: [], executableKey: null, mapping: 'as-is', code: 'POP-COM-001', nextReviewOn, tags: [],
})

const mountSheet = (nextReviewOn: string | null) =>
  mount(DocSheetDialog, {
    props: { visible: true, item: item(), profile: profile(nextReviewOn), elements: [], elementDocs: {}, versionLabel: 'Rev. 2 · vigente' },
    global: { stubs: { Dialog: DialogStub, FlowIcon: true } },
  })

const nextReview = (w: ReturnType<typeof mountSheet>) => {
  const dt = w.findAll('dt').find((d) => d.text() === 'Próxima revisão')!
  return dt.element.nextElementSibling!.textContent!.trim()
}

describe('Ficha do processo: próxima revisão em data legível', () => {
  it('mostra dd/mm/aaaa, não o AAAA-MM-DD cru do servidor, e não desloca o dia pelo fuso', () => {
    expect(nextReview(mountSheet('2027-01-15'))).toBe('15/01/2027')
    expect(nextReview(mountSheet('2027-01-01'))).toBe('01/01/2027') // meia-noite UTC viraria 31/12 no Brasil
  })

  it('sem data, traço', () => {
    expect(nextReview(mountSheet(null))).toBe('—')
  })
})
