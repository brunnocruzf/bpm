import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h, nextTick, ref } from 'vue'
import { EDITOR_GESTURE, tourBus } from '@/tour/bus'

// montar o construtor real do Form.io no jsdom é lento
vi.setConfig({ testTimeout: 60_000, hookTimeout: 60_000 })
vi.mock('@/stores/session', () => ({ useSession: () => ({ meta: null }) }))
vi.mock('primevue/useconfirm', () => ({ useConfirm: () => ({ require: vi.fn() }) }))

let FormBuilderPanel: typeof import('./FormBuilderPanel.vue').default
beforeAll(async () => {
  vi.stubGlobal('matchMedia', (q: string) => ({ matches: false, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn(), addListener: vi.fn(), removeListener: vi.fn() }))
  FormBuilderPanel = (await import('./FormBuilderPanel.vue')).default
}, 60_000)

const wrappers: { unmount: () => void }[] = []
afterEach(() => { wrappers.splice(0).forEach((w) => w.unmount()); document.body.innerHTML = '' })

const settle = async () => {
  for (let i = 0; i < 20; i++) {
    await flushPromises()
    await new Promise((r) => setTimeout(r, 10))
  }
}

/** Monta o construtor com a aba "Campo" (host) ao lado, como no editor. */
async function render() {
  const host = ref<HTMLElement | null>(null)
  const events: boolean[] = []
  const Wrapper = defineComponent({
    setup: () => () => h('div', [
      h('div', { class: 'host', ref: (el) => { host.value = el as HTMLElement } }),
      h(FormBuilderPanel, {
        schema: { display: 'form', components: [{ type: 'textfield', key: 'nf', label: 'NF', input: true }] },
        formKey: 'v1:f1:0',
        flowKey: 'ex',
        tourOpening: true,
        editHost: host.value,
        onEditing: (open: boolean) => events.push(open),
      }),
    ]),
  })
  const w = mount(Wrapper, { attachTo: document.body })
  wrappers.push(w)
  await nextTick()
  w.vm.$forceUpdate()
  await settle()
  return { w, events, host: () => w.find('.host').element as HTMLElement }
}

describe('propriedades do campo na aba "Campo"', () => {
  it('adicionar Texto pelo teclado e aplicar confirma gestos sem incluir dados no evento', async () => {
    const received: unknown[] = []
    const on = (e: Event) => received.push((e as CustomEvent).detail)
    tourBus.addEventListener(EDITOR_GESTURE, on)
    try {
      const { w, host } = await render()
      await w.find('[ref="sidebar-component"][data-key="textfield"]').trigger('keydown', { key: 'Enter', keyCode: 13 })
      await settle()
      expect(received).toContainEqual({ flowKey: 'ex', name: 'field-opened' })
      const label = host().querySelector<HTMLInputElement>('input[name="data[label]"]')!
      label.value = 'Telefone de contato'
      label.dispatchEvent(new Event('input', { bubbles: true }))
      await settle()
      host().querySelector<HTMLElement>('[ref="saveButton"]')!.click()
      await settle()
      expect(received).toContainEqual({ flowKey: 'ex', name: 'field-saved' })
      expect(JSON.stringify(received)).not.toContain('Telefone')
    } finally { tourBus.removeEventListener(EDITOR_GESTURE, on) }
  })

  async function newTextField(labelText: string) {
    const received: { flowKey: string; name: string }[] = []
    const on = (e: Event) => received.push((e as CustomEvent).detail)
    tourBus.addEventListener(EDITOR_GESTURE, on)
    try {
      const { w, host } = await render()
      await w.find('[ref="sidebar-component"][data-key="textfield"]').trigger('keydown', { key: 'Enter', keyCode: 13 })
      await settle()
      const label = host().querySelector<HTMLInputElement>('input[name="data[label]"]')!
      label.value = labelText
      label.dispatchEvent(new Event('input', { bubbles: true }))
      await settle()
      host().querySelector<HTMLElement>('[ref="saveButton"]')!.click()
      await settle()
      return received
    } finally { tourBus.removeEventListener(EDITOR_GESTURE, on) }
  }

  it('campo novo aplicado com outro nome também confirma o passo (o nome do roteiro é só exemplo)', async () => {
    expect(await newTextField('Celular do fornecedor')).toContainEqual({ flowKey: 'ex', name: 'field-saved' })
    expect(await newTextField('  telefone de contato  ')).toContainEqual({ flowKey: 'ex', name: 'field-saved' })
  })

  it('rótulo vazio ou só espaços não confirma o passo', async () => {
    expect(await newTextField('')).not.toContainEqual({ flowKey: 'ex', name: 'field-saved' })
    expect(await newTextField('   ')).not.toContainEqual({ flowKey: 'ex', name: 'field-saved' })
  })

  it('editar campo existente para "Telefone de contato" não confirma gestos de campo novo do tour', async () => {
    const received: unknown[] = []
    const on = (e: Event) => received.push((e as CustomEvent).detail)
    tourBus.addEventListener(EDITOR_GESTURE, on)
    try {
      const { w, host } = await render()
      const edit = (w.element as HTMLElement).querySelector<HTMLElement>('.builder-component [ref="editComponent"]')!
      edit.click()
      await settle()
      expect(received).not.toContainEqual({ flowKey: 'ex', name: 'field-opened' })
      const label = host().querySelector<HTMLInputElement>('input[name="data[label]"]')!
      label.value = 'Telefone de contato'
      label.dispatchEvent(new Event('input', { bubbles: true }))
      await settle()
      host().querySelector<HTMLElement>('[ref="saveButton"]')!.click()
      await settle()
      expect(received).not.toContainEqual({ flowKey: 'ex', name: 'field-saved' })
    } finally { tourBus.removeEventListener(EDITOR_GESTURE, on) }
  })

  it('abrir a edição de um campo põe a janela do Form.io no painel, não no body, e Cancelar fecha', async () => {
    const { w, events, host } = await render()
    const edit = (w.element as HTMLElement).querySelector<HTMLElement>('.builder-component [ref="editComponent"]')
    expect(edit).not.toBeNull()
    edit!.click()
    await settle()
    expect(host().querySelector('.tm-inline-edit [ref="editForm"]')).not.toBeNull()
    expect(document.body.querySelector(':scope > .formio-dialog')).toBeNull()
    expect(host().querySelector('[ref="saveButton"]')?.textContent).toContain('Aplicar ao campo')
    expect(events).toEqual([true])

    host().querySelector<HTMLElement>('[ref="cancelButton"]')!.click()
    await settle()
    expect(host().querySelector('.tm-inline-edit')).toBeNull()
    expect(events).toEqual([true, false])
  })
})
