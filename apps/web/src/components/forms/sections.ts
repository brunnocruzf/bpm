/**
 * Seções (títulos) dentro das abas do formulário de edição do construtor. O Form.io ordena os campos por `weight` e
 * não agrupa nada: aqui cada título entra logo antes do primeiro campo que o ancora, com peso um pouco menor que o dele.
 * O título só entra quando a aba do tipo tem algum dos campos âncora (e não está oculto), então a mesma tabela serve
 * a todos os tipos de componente.
 */

export interface Section { title: string; anchors: string[] }

/** Tabela final de títulos por aba (a aba Condicional tem o próprio título, em ConditionalPanel.vue). */
export const SECTIONS: Record<string, Section[]> = {
  display: [
    { title: 'Identificação', anchors: ['label', 'title'] },
    { title: 'Como o campo aparece', anchors: ['labelPosition', 'placeholder', 'description'] },
    { title: 'Formato', anchors: ['prefix', 'inputMask', 'displayMask'] },
    { title: 'Comportamento', anchors: ['customClass', 'tabindex', 'hidden'] },
  ],
  data: [
    { title: 'Valor inicial', anchors: ['defaultValue'] },
    { title: 'Opções', anchors: ['data.values', 'values'] },
    { title: 'Comportamento', anchors: ['clearOnHide'] },
  ],
  validation: [
    { title: 'Obrigatoriedade', anchors: ['validate.required'] },
    { title: 'Tamanho do texto', anchors: ['validate.minLength', 'validate.minWords'] },
    { title: 'Valores', anchors: ['validate.min'] },
    { title: 'Formato do texto', anchors: ['validate.pattern'] },
    { title: 'Mensagem de erro', anchors: ['errorLabel'] },
  ],
  api: [
    { title: 'Identificação', anchors: ['key'] },
    { title: 'Dados sensíveis', anchors: ['properties.tmsaSensitive'] },
    { title: 'Busca global', anchors: ['properties.tmsaSearchable'] },
    { title: 'Propriedades', anchors: ['properties'] },
  ],
}

const SECTION_PREFIX = 'tm-sec-'

export const isSection = (node: any) => typeof node?.key === 'string' && node.key.startsWith(SECTION_PREFIX)

/** Acrescenta os títulos às abas do formulário de edição (uma vez por formulário). */
export function addSections(form: any): any {
  const visit = (node: any) => {
    if (!node || typeof node !== 'object') return
    if (Array.isArray(node)) return node.forEach(visit)
    const sections = node.type === 'tabs' ? undefined : SECTIONS[node.key]
    if (sections && Array.isArray(node.components) && !node.components.some(isSection)) {
      const inserts: { at: number; section: any }[] = []
      sections.forEach((s, i) => {
        // o título entra antes do primeiro campo âncora que aparece (a lista já vem ordenada por peso)
        const at = node.components.findIndex((c: any) => c && !c.ignore && typeof c.key === 'string' && s.anchors.includes(c.key))
        if (at === -1 || inserts.some((x) => x.at === at)) return
        inserts.push({ at, section: { type: 'htmlelement', tag: 'h3', className: 'tm-sec', content: s.title, key: `${SECTION_PREFIX}${node.key}-${i}`, input: false } })
      })
      inserts.sort((x, y) => y.at - x.at).forEach((x) => node.components.splice(x.at, 0, x.section))
    }
    visit(node.components)
  }
  visit(form?.components)
  return form
}
