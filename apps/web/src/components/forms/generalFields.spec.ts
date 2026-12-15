import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest'

let general: typeof import('./generalFields')
let lib: typeof import('@formio/js')

beforeAll(async () => {
  vi.stubGlobal('matchMedia', (q: string) => ({ matches: false, media: q, addEventListener: vi.fn(), removeEventListener: vi.fn(), addListener: vi.fn(), removeListener: vi.fn() }))
  lib = await import('@formio/js')
  general = await import('./generalFields')
}, 60_000)

afterEach(() => {
  document.body.replaceChildren()
})

describe('sensibilidade de CPF e CNPJ', () => {
  it('segue a marca do designer, como o servidor: CPF começa sensível, CNPJ não, e a chave não força', async () => {
    const { isSensitiveComponent, SENSITIVE_TRIGGER } = await import('./formio')
    expect(isSensitiveComponent({ type: 'cpf', key: 'cpf' })).toBe(true)
    expect(isSensitiveComponent({ type: 'cpf', key: 'cpf', properties: { tmsaSensitive: 'false' } })).toBe(false)
    expect(isSensitiveComponent({ type: 'cnpj', key: 'cnpj' })).toBe(false)
    expect(isSensitiveComponent({ type: 'cnpj', key: 'cnpjFornecedor', properties: { tmsaSensitive: 'true' } })).toBe(true)
    expect(isSensitiveComponent({ type: 'textfield', key: 'cpfSolicitante' })).toBe(true)
    const run = (data: unknown) => new Function('data', `var result; ${SENSITIVE_TRIGGER}; return result`)(data)
    expect(run({ type: 'cpf', key: 'cpf', properties: { tmsaSensitive: 'false' } })).toBe(false)
    expect(run({ type: 'cpf', key: 'cpf', properties: {} })).toBe(true)
    expect(run({ type: 'cnpj', key: 'cnpj', properties: {} })).toBe(false)
    expect(run({ type: 'textfield', key: 'cpf_titular', properties: {} })).toBe(true)
  })
})

describe('número, moeda e percentual', () => {
  it('moeda vira prefixo R$ e percentual vira sufixo %, sem tocar em prefixo escolhido à mão', () => {
    const currency: any = { properties: { tmsaDisplay: 'currency' } }
    general.applyNumberDisplay(currency)
    expect(currency).toMatchObject({ prefix: 'R$ ', suffix: '' })
    currency.properties.tmsaDisplay = 'percent'
    general.applyNumberDisplay(currency)
    expect(currency).toMatchObject({ prefix: '', suffix: '%' })
    const manual: any = { prefix: 'US$', properties: { tmsaDisplay: 'currency' } }
    general.applyNumberDisplay(manual)
    expect(manual.prefix).toBe('US$')
  })

  it('formata a soma da coluna como o campo: R$ 1.234,56, número com as casas e percentual', () => {
    expect(general.formatTotal(1234.5, { type: 'number', decimalLimit: 2, properties: { tmsaDisplay: 'currency' } }).replace(/\s/g, ' ')).toBe('R$ 1.234,50')
    expect(general.formatTotal(7, { type: 'currency' }).replace(/\s/g, ' ')).toBe('R$ 7,00')
    expect(general.formatTotal(1200, { type: 'number', decimalLimit: 0 })).toBe('1.200')
    expect(general.formatTotal(12.5, { type: 'number', properties: { tmsaDisplay: 'percent' } })).toBe('12,5%')
  })
})

describe('Pessoa ou grupo', () => {
  it('marca grupo e usuário inativo no rótulo', () => {
    expect(general.personLabel({ type: 'group', id: 'RH', name: 'RH aprovadores', active: true })).toBe('RH aprovadores (grupo)')
    expect(general.personLabel({ type: 'user', id: '1', name: 'Ana', area: 'Compras', active: true })).toBe('Ana · Compras')
    expect(general.personLabel({ type: 'user', id: '1', name: 'Ana', active: false })).toBe('Ana (inativo)')
  })
})

describe('paleta de uso geral e campos de edição', () => {
  it('lista os nove componentes na ordem aprovada e usa só tipos que o servidor conhece', () => {
    const palette = general.generalPalette() as Record<string, any>
    expect(Object.values(palette).map((p) => p.title)).toEqual(['Número e moeda', 'CPF', 'CNPJ', 'E-mail', 'Telefone', 'Endereço por CEP', 'Pessoa ou grupo', 'Ciência (li e concordo)', 'Tabela com totais'])
    expect(palette.generalTotals.schema.type).toBe('datagrid')
  })

  it('oferece só conexões api: no CEP e os grupos existentes em Pessoa ou grupo', () => {
    general.setGeneralOptions({ cepSources: [{ key: 'api:viacep', label: 'ViaCEP' }], groups: [{ key: 'RH', label: 'RH' }] })
    const cep = general.generalEditFields('cep', { key: 'fillMap' })
    expect(cep[0].data.values).toEqual([{ label: 'ViaCEP', value: 'api:viacep' }])
    expect(cep[1]).toEqual({ key: 'fillMap' })
    const person = general.generalEditFields('person', {})
    expect(person.map((c) => c.key)).toEqual(['allowGroups', 'limitGroup'])
    expect(person[1].data.values.map((v: any) => v.value)).toEqual(['', 'RH'])
  })
})

describe('componentes renderizados', () => {
  it('exige coluna só enquanto houver uma linha de total no Repetidor', async () => {
    const el = document.body.appendChild(document.createElement('div'))
    const form = await (lib.Formio as any).createForm(el, {
      components: general.generalEditFields('datagrid', {}),
    })
    try {
      const totals = form.getComponent('totals')
      expect(totals.getValue()).toEqual([])
      expect(form.checkValidity(form.data, true)).toBe(true)
      const redraw = vi.spyOn(totals, 'redraw')
      totals.addRow()
      await redraw.mock.results.at(-1)?.value
      expect(form.checkValidity(form.data, true)).toBe(false)
      totals.removeRow(0)
      await redraw.mock.results.at(-1)?.value
      expect(totals.getValue()).toEqual([])
      expect(form.checkValidity(form.data, true)).toBe(true)
    } finally {
      form.destroy()
    }
  })

  it('a tabela soma as colunas de `totals` no rodapé e atualiza ao digitar', async () => {
    const el = document.createElement('div')
    document.body.appendChild(el)
    const form: any = await (lib.Formio as any).createForm(el, {
      components: [{
        type: 'datagrid', key: 'itens', label: 'Itens', input: true,
        components: [{ type: 'number', key: 'valor', label: 'Valor', input: true, decimalLimit: 2, properties: { tmsaDisplay: 'currency' } }],
        totals: [{ column: 'valor', label: 'Total' }],
      }],
    }, { language: 'pt' })
    form.setSubmission({ data: { itens: [{ valor: 10 }, { valor: 5.5 }, {}] } })
    await new Promise((r) => setTimeout(r, 50))
    expect(el.querySelector('.tmsa-totals-footer')?.textContent?.replace(/\s/g, ' ')).toContain('R$ 15,50')
  })

  it('a ciência marca a caixa e mostra quem deu e quando', async () => {
    const el = document.createElement('div')
    document.body.appendChild(el)
    const form: any = await (lib.Formio as any).createForm(el, { components: [{ type: 'consent', key: 'ciencia', label: 'Li e concordo com os termos do contrato.', input: true, description: general.CONSENT_NOTE }] }, { language: 'pt' })
    expect(el.textContent).toContain('Não é assinatura digital.')
    await form.setSubmission({ data: { ciencia: { accepted: true, userId: '1', userName: 'Ana Souza', at: '2026-11-13T14:30:00Z' } } })
    await new Promise((r) => setTimeout(r, 50))
    expect((el.querySelector('input[type=checkbox]') as HTMLInputElement).checked).toBe(true)
    expect(el.textContent).toContain('Ciência dada por Ana Souza em')
  })
})
