/** Redação das mensagens da consulta externa: "a API" (feminino) e "o <sistema>" para os demais (ex.: "o cadastro de usuários"). */
export const API_SYSTEM = 'API'

export const systemThe = (system: string) => (system === API_SYSTEM ? 'a API' : `o ${system}`)
export const systemIn = (system: string) => (system === API_SYSTEM ? 'na API' : `no ${system}`)
/** "Dados da API carregados" / "Dados do AX2012 carregados" */
export const systemDataOf = (system: string) => (system === API_SYSTEM ? 'Dados da API' : `Dados do ${system}`)
