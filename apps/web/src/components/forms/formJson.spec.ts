import { describe, expect, it } from 'vitest'
import { FormJsonError, countFields, formJsonFileName, formJsonText, parseFormJson, plainTextInputs, sanitizeForBuilder, withoutRequired } from './formJson'

const text = (v: unknown) => JSON.stringify(v, null, 2)

describe('JSON do formulário', () => {
  it('conta os campos com a regra do "N campo(s) salvos": desce em layouts, não desce no repetidor, ignora conteúdo', () => {
    const components = [
      { type: 'panel', components: [{ type: 'textfield', key: 'a' }, { type: 'content', key: 'c' }] },
      { type: 'columns', columns: [{ components: [{ type: 'number', key: 'b' }] }, { components: [{ type: 'well', components: [{ type: 'select', key: 'd' }] }] }] },
      { type: 'datagrid', key: 'linhas', components: [{ type: 'textfield', key: 'x' }, { type: 'textfield', key: 'y' }] },
      { type: 'htmlelement', key: 'h' },
      { type: 'signature', key: 'assinatura' },
    ]
    expect(countFields(components)).toBe(4)
    expect(countFields(undefined)).toBe(0)
  })

  it('aceita o formato exportado, o JSON de formulário do Form.io e uma lista de componentes', () => {
    const fields = [{ type: 'number', key: 'qtd', label: 'Quantidade' }]
    expect(parseFormJson(text({ display: 'form', components: fields })).schema).toEqual({ display: 'form', components: fields })
    expect(parseFormJson(text({ title: 'Cadastro', name: 'cadastro', path: 'cadastro', type: 'form', components: fields })).schema.components).toEqual(fields)
    expect(parseFormJson(text(fields)).schema).toEqual({ display: 'form', components: fields })
  })

  it('informa linha e coluna do erro de sintaxe', () => {
    const err = (() => {
      try {
        parseFormJson('{\n  "components": [\n    { "type": "textfield", }\n  ]\n}')
      } catch (e) {
        return e
      }
    })() as FormJsonError
    expect(err).toBeInstanceOf(FormJsonError)
    expect(err.line).toBe(3)
    expect(err.message).toBe(`JSON inválido na linha 3, coluna ${err.column}. Corrija para salvar.`)
    expect(() => parseFormJson('')).toThrow('JSON inválido na linha 1, coluna 1. Corrija para salvar.')
  })

  it('recusa projeto do Form.io, componente solto e JSON sem "components"', () => {
    expect(() => parseFormJson(text({ forms: {}, resources: {} }))).toThrow('exportação de um projeto do Form.io')
    expect(() => parseFormJson(text({ type: 'textfield', key: 'nome', label: 'Nome' }))).toThrow('componente só')
    expect(() => parseFormJson(text({ title: 'x' }))).toThrow('O JSON precisa ter a lista "components"')
  })

  it('converte assistente em painéis e descarta botões, avisando', () => {
    const parsed = parseFormJson(text({ display: 'wizard', components: [{ type: 'panel', key: 'p1', components: [] }, { type: 'button', key: 'submit' }] }))
    expect(parsed.schema).toEqual({ display: 'form', components: [{ type: 'panel', key: 'p1', components: [] }] })
    expect(parsed.notes.join(' ')).toContain('as páginas viram painéis')
    expect(parsed.notes.join(' ')).toContain('Botões removidos')
  })

  it('remove do JSON importado o que executaria código no construtor', () => {
    const parsed = parseFormJson(text({
      components: [{
        type: 'panel', key: 'p', title: 'Dados {{ data.cliente }}',
        components: [
          { type: 'textfield', key: 'a', customConditional: 'show = true', calculateValue: 'value = 1', attributes: { onfocus: 'x()' }, validate: { required: true, custom: 'valid = false' }, conditional: { show: true, when: 'b', eq: '1', json: { '==': [1, 1] } }, widget: { type: 'calendar' }, addons: [{ name: 'passwordStrength' }], errors: { required: '{{ x }}' } },
          { type: 'datetime', key: 'd', defaultDate: 'fetch`/api/v1/me`', datePicker: { minDate: "moment().add(1, 'day')", maxDate: '2030-01-01', disableFunction: 'date.getDay() === 0' }, shortcutButtons: [{ label: 'Hoje', onClick: 'date = new Date()' }] },
          { type: 'content', key: 'c', html: '<p>{{ data.x }} {{ fetch("/api") }} {% alert(1) %}</p>' },
          { type: 'textarea', key: 't', editor: 'ckeditor', wysiwyg: { toolbar: [] }, uploadUrl: 'https://exemplo.com', as: 'json', inputFormat: 'html' },
        ],
      }],
    }))
    const [panel] = parsed.schema.components
    const [a, d, c, t] = panel.components
    expect(panel.title).toBe('Dados')
    expect(a).toEqual({ type: 'textfield', key: 'a', validate: { required: true }, conditional: { show: true, when: 'b', eq: '1' }, inputFormat: 'plain' })
    expect(d).toEqual({ type: 'datetime', key: 'd', datePicker: { maxDate: '2030-01-01' } })
    expect(c.html).toBe('<p>  </p>')
    expect(t).toEqual({ type: 'textarea', key: 't', inputFormat: 'plain' })
    expect(parsed.notes.join(' ')).toContain('customConditional')
  })

  it('remove todo template, também escrito como entidade, inclusive "caminho simples" que lê a sessão', () => {
    const [f] = parseFormJson(text([{
      type: 'textfield', key: 'f', label: 'Nome {{ localStorage.token }}', tooltip: '&#123;&#123; document.cookie }}', description: '&lbrace;&lbrace;{ x }}}',
      placeholder: 'Ex.: {% print(1) %}', errorLabel: '{{ a }}', prefix: 'R$',
    }])).schema.components
    expect(f).toMatchObject({ label: 'Nome', tooltip: '', description: '', placeholder: 'Ex.:', errorLabel: '', prefix: 'R$' })
    const [g] = parseFormJson(text([{ type: 'textfield', key: 'g', tooltip: '&#123&#123 fetch("/api/v1/me") }}', description: '&#x7B&#x7b x }}', label: 'Nº &#1234; ok' }])).schema.components
    expect(g).toMatchObject({ tooltip: '', description: '', label: 'Nº &#1234; ok' })
    const [r] = parseFormJson(text([{ type: 'radio', key: 'r', values: [{ label: 'Sim {{ x }}', value: 'sim' }] }])).schema.components
    expect(r.values).toEqual([{ label: 'Sim', value: 'sim' }])
  })

  it('listas só com valores fixos, tamanho de arquivo literal e "Valores múltiplos" só na Lista e no Arquivo', () => {
    const parsed = parseFormJson(text([
      { type: 'select', key: 's', dataSrc: 'custom', data: { custom: 'values = [1]', url: 'https://x', values: [{ label: 'A', value: 'a' }] }, multiple: true },
      { type: 'radio', key: 'r', dataSrc: 'url', data: { url: 'https://x', headers: [{ key: 'a', value: '{{ x }}' }] }, values: [] },
      { type: 'file', key: 'arq', multiple: true, fileMaxSize: '20MB', fileMinSize: '{{ data.x }}' },
      { type: 'textfield', key: 't1', multiple: true },
      { type: 'number', key: 'n1', multiple: true },
    ]))
    const [s, r, arq, t1, n1] = parsed.schema.components
    expect(s).toMatchObject({ dataSrc: 'values', data: { values: [{ label: 'A', value: 'a' }] }, multiple: true })
    expect(Object.keys(s.data)).toEqual(['values'])
    expect(r.dataSrc).toBe('values')
    expect(r).not.toHaveProperty('data')
    expect(arq).toEqual({ type: 'file', key: 'arq', multiple: true, fileMaxSize: '20MB' })
    expect(t1).not.toHaveProperty('multiple')
    expect(n1).not.toHaveProperty('multiple')
    expect(parsed.notes).toContain('"Valores múltiplos" desligado em 2 campos: só a Lista e o Arquivo aceitam vários valores. Para várias respostas, use um Repetidor.')
  })

  it('widget padrão sai sem aviso; a Lista fica com o Choices.js', () => {
    const parsed = parseFormJson(text([
      { type: 'select', key: 's', widget: 'choicesjs', data: { values: [] } },
      { type: 'textfield', key: 't', widget: { type: 'input' } },
    ]))
    expect(parsed.schema.components[0].widget).toBe('choicesjs')
    expect(parsed.schema.components[1]).not.toHaveProperty('widget')
    expect(parsed.notes).toEqual([])
  })

  it('sanitizeForBuilder não altera o schema original e desce em colunas', () => {
    const original = [{ type: 'columns', columns: [{ width: 6, components: [{ type: 'textfield', key: 'a', logic: [{ name: 'x' }] }] }] }]
    const copy = JSON.parse(JSON.stringify(original))
    const out = sanitizeForBuilder(original)
    expect(out.components[0].columns[0]).toEqual({ width: 6, components: [{ type: 'textfield', key: 'a', inputFormat: 'plain' }] })
    expect(out.removed).toEqual(['logic'])
    expect(original).toEqual(copy)
  })

  it('no renderer de execução, só força texto puro nos campos de texto', () => {
    const out = plainTextInputs([{ type: 'panel', components: [{ type: 'textarea', key: 't', inputFormat: 'html' }, { type: 'content', key: 'c', html: '{{ data.x }}' }] }])
    expect(out[0].components).toEqual([{ type: 'textarea', key: 't', inputFormat: 'plain' }, { type: 'content', key: 'c', html: '{{ data.x }}' }])
  })

  it('exporta no formato de formulário do Form.io, com o nome do arquivo no padrão do BPMN', () => {
    const exported = JSON.parse(formJsonText({ display: 'form', components: [{ type: 'number', key: 'qtd' }] }, 'Abertura', 'f_abertura'))
    expect(exported).toEqual({ title: 'Abertura', name: 'f_abertura', display: 'form', components: [{ type: 'number', key: 'qtd' }] })
    expect(parseFormJson(JSON.stringify(exported)).schema.components).toEqual(exported.components)
    expect(formJsonFileName('f_abertura', 3)).toBe('f_abertura-v3.json')
  })
})

describe('withoutRequired', () => {
  it('tira o obrigatório em qualquer nível (colunas, tabela, grade) sem alterar o schema original', () => {
    const schema = {
      components: [
        { type: 'textfield', key: 'a', validate: { required: true, maxLength: 10 } },
        { type: 'columns', columns: [{ components: [{ type: 'select', key: 'b', validate: { required: true } }] }] },
        { type: 'table', rows: [[{ components: [{ type: 'number', key: 'c', validate: { required: true } }] }]] },
        { type: 'datagrid', key: 'g', components: [{ type: 'textfield', key: 'd', validate: { required: true } }] },
      ],
    }

    const out = withoutRequired(schema)

    expect(JSON.stringify(out)).not.toContain('"required":true')
    expect(out.components[0]!.validate).toEqual({ required: false, maxLength: 10 })
    expect(schema.components[0]!.validate!.required).toBe(true)
  })
})
