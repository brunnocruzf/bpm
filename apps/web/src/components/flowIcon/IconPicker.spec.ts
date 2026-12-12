import { mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick, ref } from 'vue'
import IconPicker from './IconPicker.vue'

const mounted: ReturnType<typeof mount>[] = []
function make(props: Record<string, unknown> = {}) {
  const w = mount(IconPicker, { attachTo: document.body, props: { modelValue: null, variant: 'create', ...props } })
  mounted.push(w)
  return w
}
afterEach(() => { mounted.splice(0).forEach((w) => w.unmount()); document.body.innerHTML = '' })

const toggle = (w: ReturnType<typeof make>) => w.find('button[aria-controls]')
const radios = (w: ReturnType<typeof make>) => w.findAll('[role="radio"]')
async function openIt(w: ReturnType<typeof make>) { await toggle(w).trigger('click'); await nextTick() }

describe('IconPicker: campo fechado', () => {
  it('sem ícone: "Padrão", apoio do diálogo e botão "Escolher ícone"', () => {
    const w = make()
    expect(w.find('.if-name b').text()).toBe('Padrão')
    expect(w.find('.if-name span').text()).toBe('Fluxo de trabalho. Escolha outro para reconhecer o fluxo mais rápido no catálogo.')
    expect(toggle(w).text()).toBe('Escolher ícone')
    expect(toggle(w).attributes('aria-expanded')).toBe('false')
    expect(w.find('.ip').exists()).toBe(false)
  })
  it('com ícone: nome em português e apoio de cada variante; "Alterar ícone" só nas Configurações', () => {
    const c = make({ modelValue: 'truck' })
    expect(c.find('.if-name b').text()).toBe('Caminhão')
    expect(c.find('.if-name span').text()).toBe('Aparece no catálogo ao lado do nome.')
    expect(toggle(c).text()).toBe('Escolher ícone')
    const s = make({ modelValue: 'truck', variant: 'settings' })
    expect(s.find('.if-name span').text()).toBe('Aparece no catálogo ao lado do nome do fluxo.')
    expect(toggle(s).text()).toBe('Alterar ícone')
  })
  it('id que o SPA não conhece vale como padrão', () => {
    const w = make({ modelValue: 'icone-novo-da-api' })
    expect(w.find('.if-name b').text()).toBe('Padrão')
  })
  it('sem permissão: botão desabilitado e apoio próprio; o ícone atual continua visível', () => {
    const w = make({ modelValue: 'wallet', variant: 'settings', disabled: true, disabledNote: 'Só quem desenha fluxos altera o ícone.' })
    expect(toggle(w).attributes('disabled')).toBeDefined()
    expect(w.find('.if-name b').text()).toBe('Carteira')
    expect(w.find('.if-name span').text()).toBe('Só quem desenha fluxos altera o ícone.')
  })
  it('a nota de "Era …" substitui o apoio', () => {
    const w = make({ modelValue: 'wallet', variant: 'settings', note: 'Era “Adiantamento”. Falta salvar as configurações.' })
    expect(w.find('.if-name span').text()).toBe('Era “Adiantamento”. Falta salvar as configurações.')
  })
})

describe('IconPicker: painel', () => {
  it('abre dentro do formulário, foca a busca e o botão vira "Fechar"', async () => {
    const w = make()
    await openIt(w)
    expect(w.find('.ip').exists()).toBe(true)
    expect(toggle(w).text()).toBe('Fechar')
    expect(toggle(w).attributes('aria-expanded')).toBe('true')
    expect(toggle(w).attributes('aria-controls')).toBe(w.find('.ip').attributes('id'))
    expect(document.activeElement).toBe(w.find('input[type="search"]').element)
    expect(w.find('input[type="search"]').attributes('aria-label')).toBe('Buscar ícone')
    expect(w.find('input[type="search"]').attributes('placeholder')).toBe('Buscar ícone (ex.: caminhão, contrato)')
    await toggle(w).trigger('click')
    expect(w.find('.ip').exists()).toBe(false)
  })
  it('mostra 7 grupos em radiogroup, "Geral" primeiro sem ícone atual', async () => {
    const w = make()
    await openIt(w)
    expect(w.findAll('.ip h4').map((h) => h.text())).toEqual(['Geral', 'Financeiro', 'Compras e logística', 'Pessoas e RH', 'Qualidade e segurança', 'TI e manutenção', 'Operação e comercial', 'Comunicação', 'Documentos', 'Saúde e bem-estar', 'Educação e ciência', 'Viagens e eventos', 'Ambiente e utilidades', 'Processo e estrutura', 'Símbolos'])
    expect(w.findAll('[role="radiogroup"]')).toHaveLength(15)
    expect(radios(w)).toHaveLength(329)
    const first = radios(w)[0]
    expect(first.attributes('aria-label')).toBe('Fluxo de trabalho')
    expect(first.attributes('title')).toBe('Fluxo de trabalho')
  })
  it('o grupo do ícone atual vai para o topo', async () => {
    const w = make({ modelValue: 'truck' })
    await openIt(w)
    expect(w.findAll('.ip h4')[0].text()).toBe('Compras e logística')
    expect(w.findAll('.ip h4')[1].text()).toBe('Geral')
  })
  it('escolher grava o id, marca aria-checked e não fecha o painel', async () => {
    const w = make()
    await openIt(w)
    await w.find('[aria-label="Caminhão"]').trigger('click')
    expect(w.emitted('update:modelValue')?.[0]).toEqual(['truck'])
    expect(w.find('.ip').exists()).toBe(true)
    await w.setProps({ modelValue: 'truck' })
    expect(w.find('[aria-label="Caminhão"]').attributes('aria-checked')).toBe('true')
    expect(radios(w).filter((r) => r.attributes('aria-checked') === 'true')).toHaveLength(1)
    expect(w.find('.ip-foot').text()).toContain('Selecionado: Caminhão')
  })
  it('"Usar ícone padrão" grava null e fica desabilitado sem ícone', async () => {
    const w = make()
    await openIt(w)
    const reset = () => w.findAll('.ip-foot button')[0]
    expect(w.find('.ip-foot').text()).toContain('Nenhum escolhido: vale o ícone padrão.')
    expect(reset().attributes('disabled')).toBeDefined()
    await w.setProps({ modelValue: 'wallet' })
    expect(reset().attributes('disabled')).toBeUndefined()
    await reset().trigger('click')
    expect(w.emitted('update:modelValue')?.[0]).toEqual([null])
  })
})

describe('IconPicker: busca', () => {
  it('"caminhao" acha Caminhão, sem títulos de grupo e com linha de status', async () => {
    const w = make()
    await openIt(w)
    await w.find('input[type="search"]').setValue('caminhao')
    expect(radios(w).map((r) => r.attributes('aria-label'))).toEqual(['Caminhão'])
    expect(w.findAll('.ip h4')).toHaveLength(0)
    expect(w.find('[role="status"]').text()).toBe('1 ícone para “caminhao”')
    expect(w.find('[role="radiogroup"]').attributes('aria-label')).toBe('Resultado da busca')
  })
  it('vários resultados: "{n} ícones para “texto”"', async () => {
    const w = make()
    await openIt(w)
    await w.find('input[type="search"]').setValue('car')
    expect(radios(w).length).toBeGreaterThan(1)
    expect(w.find('[role="status"]').text()).toBe(`${radios(w).length} ícones para “car”`)
  })
  it('sem resultado: mensagem, dica e "Limpar busca" que volta aos grupos', async () => {
    const w = make()
    await openIt(w)
    await w.find('input[type="search"]').setValue('foguete')
    expect(w.find('.ip-empty').text()).toContain('Nenhum ícone encontrado.')
    expect(w.find('.ip-empty').text()).toContain('Tente outra palavra, como o nome do setor ou do objeto do processo.')
    // uma só mensagem (o bloco é a região de status); sem grupo ativo, o texto de sempre e sem "Ver todos os grupos"
    expect(w.findAll('[role="status"]')).toHaveLength(1)
    expect(w.find('.ip-empty b').text()).toBe('Nenhum ícone encontrado.')
    expect(w.findAll('.ip-empty button').map((b) => b.text())).toEqual(['Limpar busca'])
    await w.find('.ip-empty button').trigger('click')
    expect((w.find('input[type="search"]').element as HTMLInputElement).value).toBe('')
    expect(w.findAll('.ip h4')).toHaveLength(15)
  })
})

describe('IconPicker: teclado', () => {
  async function keyed(model: string | null = null) {
    const w = make({ modelValue: model })
    await openIt(w)
    return w
  }
  it('um só tabindex=0 por grupo: o selecionado, senão o primeiro', async () => {
    const w = await keyed('truck')
    for (const g of w.findAll('[role="radiogroup"]')) {
      expect(g.findAll('[role="radio"][tabindex="0"]')).toHaveLength(1)
    }
    expect(w.find('[aria-label="Caminhão"]').attributes('tabindex')).toBe('0')
    expect(w.find('[aria-label="Carrinho de compras"]').attributes('tabindex')).toBe('-1')
  })
  it('setas movem e selecionam; Home e End vão ao primeiro e ao último do grupo (com volta)', async () => {
    const w = await keyed()
    const grupo = () => w.findAll('[role="radiogroup"]')[1].findAll('[role="radio"]') // Financeiro
    await grupo()[0].trigger('keydown', { key: 'ArrowRight' })
    expect(w.emitted('update:modelValue')?.at(-1)).toEqual(['banknote'])
    expect(document.activeElement).toBe(grupo()[1].element)
    await grupo()[1].trigger('keydown', { key: 'End' })
    expect(w.emitted('update:modelValue')?.at(-1)).toEqual(['dollar-sign'])
    await grupo()[23].trigger('keydown', { key: 'ArrowRight' })
    expect(w.emitted('update:modelValue')?.at(-1)).toEqual(['wallet'])
    await grupo()[0].trigger('keydown', { key: 'ArrowLeft' })
    expect(w.emitted('update:modelValue')?.at(-1)).toEqual(['dollar-sign'])
    await grupo()[23].trigger('keydown', { key: 'Home' })
    expect(w.emitted('update:modelValue')?.at(-1)).toEqual(['wallet'])
  })
})

describe('IconPicker: Esc', () => {
  it('Esc dentro do painel fecha só o painel, devolve o foco ao botão e não chega ao diálogo', async () => {
    const onDocKey = vi.fn()
    document.addEventListener('keydown', onDocKey)
    const w = make()
    await openIt(w)
    await w.find('input[type="search"]').trigger('keydown', { key: 'Escape' })
    await nextTick()
    expect(w.find('.ip').exists()).toBe(false)
    expect(document.activeElement).toBe(toggle(w).element)
    expect(onDocKey).not.toHaveBeenCalled()
    // Esc fora do painel continua chegando ao diálogo
    await toggle(w).trigger('keydown', { key: 'Escape' })
    expect(onDocKey).toHaveBeenCalledTimes(1)
    document.removeEventListener('keydown', onDocKey)
  })
  it('Esc num ícone da grade também fecha só o painel', async () => {
    const onDocKey = vi.fn()
    document.addEventListener('keydown', onDocKey)
    const w = make()
    await openIt(w)
    await radios(w)[0].trigger('keydown', { key: 'Escape' })
    await nextTick()
    expect(w.find('.ip').exists()).toBe(false)
    expect(onDocKey).not.toHaveBeenCalled()
    document.removeEventListener('keydown', onDocKey)
  })
  it('com v-model de um pai, escolher e reabrir mantém a escolha', async () => {
    const Host = defineComponent({
      components: { IconPicker },
      setup: () => ({ v: ref<string | null>(null) }),
      template: '<IconPicker v-model="v" variant="settings" /><i id="out">{{ v }}</i>',
    })
    const w = mount(Host, { attachTo: document.body })
    await w.find('button[aria-controls]').trigger('click')
    await w.find('[aria-label="Servidor"]').trigger('click')
    expect(w.find('#out').text()).toBe('server')
    expect(w.find('.if-name b').text()).toBe('Servidor')
    w.unmount()
  })
})

describe('IconPicker: filtro "Grupo de ícones"', () => {
  const groupSelect = (w: ReturnType<typeof make>) => w.find('select[aria-label="Grupo de ícones"]')
  it('select ao lado da busca: "Todos os grupos" e os 15 grupos na ordem do registro', async () => {
    const w = make()
    await openIt(w)
    const opts = groupSelect(w).findAll('option').map((o) => o.text())
    expect(opts).toHaveLength(16)
    expect(opts.slice(0, 3)).toEqual(['Todos os grupos', 'Geral', 'Financeiro'])
    expect(opts.at(-1)).toBe('Símbolos')
    expect((groupSelect(w).element as HTMLSelectElement).value).toBe('')
    expect(w.find('.ip-search input[type="search"]').exists()).toBe(true)
  })
  it('escolher um grupo mostra só aquele grupo e não muda o ícone escolhido', async () => {
    const w = make({ modelValue: 'truck' })
    await openIt(w)
    await groupSelect(w).setValue('saude-e-bem-estar')
    expect(w.findAll('.ip h4').map((h) => h.text())).toEqual(['Saúde e bem-estar'])
    expect(radios(w)).toHaveLength(18)
    expect(w.emitted('update:modelValue')).toBeUndefined()
    expect(w.find('.ip-foot').text()).toContain('Selecionado: Caminhão')
    expect(w.find('.if-name b').text()).toBe('Caminhão')
  })
  it('combina com a busca: a busca vale dentro do grupo', async () => {
    const w = make()
    await openIt(w)
    await w.find('input[type="search"]').setValue('car')
    const todos = radios(w).length
    await groupSelect(w).setValue('financeiro')
    expect(radios(w).length).toBeGreaterThan(0)
    expect(radios(w).length).toBeLessThan(todos)
    expect(w.find('[role="status"]').text()).toBe(`${radios(w).length} ${radios(w).length === 1 ? 'ícone' : 'ícones'} para “car” no grupo Financeiro`)
    expect(w.findAll('.ip h4')).toHaveLength(0)
    await w.find('input[type="search"]').setValue('caminhao')
    expect(w.find('.ip-empty').exists()).toBe(true)
    expect(w.findAll('[role="status"]')).toHaveLength(1)
    expect(w.find('.ip-empty b').text()).toBe('Nenhum ícone para “caminhao” no grupo Financeiro.')
    expect(w.findAll('.ip-empty button').map((b) => b.text())).toEqual(['Ver todos os grupos', 'Limpar busca'])
    await groupSelect(w).setValue('')
    expect(radios(w).map((r) => r.attributes('aria-label'))).toEqual(['Caminhão'])
  })
  it('voltar a "Todos os grupos" mostra os 15 grupos; fechar o painel zera o filtro', async () => {
    const w = make()
    await openIt(w)
    await groupSelect(w).setValue('simbolos')
    expect(radios(w)).toHaveLength(17)
    await groupSelect(w).setValue('')
    expect(w.findAll('.ip h4')).toHaveLength(15)
    await groupSelect(w).setValue('simbolos')
    await toggle(w).trigger('click')
    await openIt(w)
    expect((groupSelect(w).element as HTMLSelectElement).value).toBe('')
    expect(w.findAll('.ip h4')).toHaveLength(15)
  })
  it('busca sem resultado com grupo ativo: "Ver todos os grupos" zera só o filtro e mantém a busca', async () => {
    const w = make()
    await openIt(w)
    await w.find('input[type="search"]').setValue('foguete')
    await groupSelect(w).setValue('saude-e-bem-estar')
    expect(w.find('.ip-empty b').text()).toBe('Nenhum ícone para “foguete” no grupo Saúde e bem-estar.')
    await w.findAll('.ip-empty button')[0].trigger('click')
    expect((groupSelect(w).element as HTMLSelectElement).value).toBe('')
    expect((w.find('input[type="search"]').element as HTMLInputElement).value).toBe('foguete')
    expect(w.find('.ip-empty b').text()).toBe('Nenhum ícone encontrado.')
  })
  it('"Limpar busca" com grupo ativo mantém o grupo', async () => {
    const w = make()
    await openIt(w)
    await groupSelect(w).setValue('saude-e-bem-estar')
    await w.find('input[type="search"]').setValue('foguete')
    await w.findAll('.ip-empty button')[1].trigger('click')
    expect((w.find('input[type="search"]').element as HTMLInputElement).value).toBe('')
    expect((groupSelect(w).element as HTMLSelectElement).value).toBe('saude-e-bem-estar')
    expect(radios(w)).toHaveLength(18)
  })
  it('só o filtro de grupo: o leitor de tela ouve o total do grupo (região de status invisível)', async () => {
    const w = make()
    await openIt(w)
    expect(w.find('[role="status"]').exists()).toBe(false)
    await groupSelect(w).setValue('saude-e-bem-estar')
    const st = w.find('[role="status"]')
    expect(st.text()).toBe('18 ícones no grupo Saúde e bem-estar')
    expect(st.classes()).toContain('tm-sr-only')
    expect(groupSelect(w).attributes('aria-label')).toBe('Grupo de ícones')
  })

  it('Esc no filtro também fecha só o painel', async () => {
    const onDocKey = vi.fn()
    document.addEventListener('keydown', onDocKey)
    const w = make()
    await openIt(w)
    await groupSelect(w).trigger('keydown', { key: 'Escape' })
    await nextTick()
    expect(w.find('.ip').exists()).toBe(false)
    expect(onDocKey).not.toHaveBeenCalled()
    document.removeEventListener('keydown', onDocKey)
  })
})
