# ADR-0032 — Agente de IA ligado na demonstração, só com o provedor de teste

- **Status:** aceito (2026-12-14)
- **Relaciona:** ADR-0030 (agente de BPMN), ADR-0022 (demonstração), ADR-0031 (tour guiado)
- **Emenda:** substitui a regra da ADR-0030 "o agente é sempre indisponível na instância de demonstração"

## Contexto

A ADR-0030 proibiu o agente na demonstração porque o visitante entra como administrador: uma chave de API real configurada ali ficaria exposta a qualquer visitante. Na prática isso deixou a demonstração sem como mostrar o recurso que mais precisa ser visto, e o provedor de teste (mock) já existia, é determinístico, não usa rede e não usa chave.

Pedido do usuário em 2026-12-14: habilitar os recursos de IA na demonstração (`bpm.tmsa.net.br`) com mock, documentar as telas e processos que usam o agente, criar documentação que explore todos os recursos e acrescentar uma etapa ao tour guiado.

## Decisão

1. **Na instância de demonstração o agente fica ligado, e só com o provedor mock.** `AiAgentService::config()` devolve, nessa instância, o valor salvo sobreposto por `enabled=true`, `provider=mock`, `model=mock`, `applyMode=confirm`, sem `baseUrl`, sem `secretRef` e com a reserva desligada. Nada disso é gravado: é só o valor efetivo.
2. **A configuração continua travada.** Salvar e testar conexão seguem respondendo `409 ai_demo_unavailable` (mensagem nova: o agente usa só o provedor de teste). Uma configuração real salva antes de a base virar demonstração é **ignorada**.
3. **A tela de configuração mostra o valor efetivo** ("Ligado (provedor de teste)"), em leitura, com Uso de hoje e Medição ativos.
4. **O motivo de disponibilidade `demo_unavailable` deixa de ser emitido.** O valor permanece no contrato (OpenAPI e tipos) por compatibilidade.
5. **Aplicação automática continua desligada na demonstração**: toda proposta exige revisão.
6. **Tour guiado, Parte 4 "Recursos de IA"**: 16 passos no exemplo do tour (ver `docs/tour-guiado.md`). A parte exige perfil de desenho e o agente ligado. O tour passa a concluir na última parte que a pessoa pode fazer.
7. **Documentação**: nova coleção "Agente de IA" na Base de conhecimento (`apps/api/resources/docs/agente-ia/`).

## Alternativas descartadas

- **Manter o agente indisponível e só mostrar capturas de tela.** Não deixa a pessoa experimentar o ciclo pedido, revisão e Desfazer.
- **Permitir chave real na demonstração.** Reabre o risco que motivou a ADR-0030.
- **Gravar o mock na configuração salva da demonstração (seed).** Dependeria do seed e de um teste de conexão manual, e uma edição indevida desligaria o recurso. O valor efetivo sobreposto é imune a isso.

## Consequências

- Qualquer código novo que leia a configuração do agente deve usar `AiAgentService::config()` (valor efetivo) e não `SettingsRepository` diretamente.
- O visitante da demonstração consome a cota diária do agente como qualquer pessoa (padrão 30 pedidos), sem custo, porque o mock não chama nada.
- Os marcadores `#mock:...` documentados são a forma de exibir cada capacidade; vários exigem que o rascunho tenha o que o recurso usa.
- Quem usa `bpm.tmsa.net.br` precisa de worker da fila `ai` rodando para as propostas chegarem.
