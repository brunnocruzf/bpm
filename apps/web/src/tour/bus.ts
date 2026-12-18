/** Canal entre o tour e as telas: só pedidos explícitos e fictícios (hoje, "Preencher com exemplo" do passo 2.4). */
export const tourBus = new EventTarget()
export const FILL_EXAMPLE = 'tour:fill-example'
/** Pedido fictício da Parte 3 (agente de IA): sem marcador, para valer tanto com o provedor de teste quanto com um real. */
export const TOUR_AGENT_PROMPT = 'Depois da etapa Avaliar documentação, adicione uma etapa de revisão do gestor com um campo Parecer.'
/** a tarefa do exemplo nasce alguns segundos depois do envio (a projeção do motor é assíncrona): a lista é recarregada enquanto o tour procura o alvo */
export const REFRESH = 'tour:refresh'
/** em janela média o menu lateral fica recolhido: o tour pede para abri-lo quando o alvo é um item do menu */
export const OPEN_MENU = 'tour:open-menu'
/** diálogo central aberto: o menu lateral recolhível não fica aberto atrás dele */
export const CLOSE_MENU = 'tour:close-menu'
/** As telas confirmam gestos sem enviar valores de formulário ao motor/progresso. */
export const EDITOR_GESTURE = 'tour:editor-gesture'
export function editorGesture(flowKey: string, name: string) {
  tourBus.dispatchEvent(new CustomEvent(EDITOR_GESTURE, { detail: { flowKey, name } }))
}
