# Instruções para agentes — BPM TMSA

Este arquivo vale para o repositório inteiro. Instruções mais próximas do arquivo em que você trabalha também valem e são mais específicas:

- `apps/api/AGENTS.md` — API Laravel: comandos de teste, análise e lint.
- `.github/agents/BPM.agent.md` — regras técnicas do projeto (arquitetura, regras não negociáveis, Git, verificação antes de concluir). Siga-o em toda tarefa de código.
- `CLAUDE.md` — uso do grafo `graphify-out/` para perguntas sobre o código.

Se duas instruções conflitarem, a mais próxima do arquivo alterado prevalece no seu escopo. Regras não negociáveis do `README.md` e do `BPM.agent.md` (segurança, Flowable privado, AX sem contrato inventado, segredos fora do Git) não são relaxadas por nenhuma instrução local. Na dúvida, pergunte.

## Tarefas de produto, negócio, requisitos ou BPM

Em **toda nova tarefa de produto, negócio, requisitos ou BPM**:

1. **Leia `BPM_PROJECT_CONTEXT.md` antes de planejar ou responder.** Ele resume produto, processos, regras, requisitos, riscos e pendências, com a fonte e a confiança de cada afirmação.
2. **Confira as fontes originais citadas** sempre que a tarefa afetar regra, requisito, processo ou arquitetura. As principais: `docs/po159/modelo-po159.md`, `docs/pendencias-validacao.md`, `docs/po159/matriz-requisitos-testes.md`, `docs/adr/`, os seeds em `apps/api/database/seeders/Blueprints/` e o plano local em `.github/copilot/references/` (fora do Git).
3. **Examine mudanças recentes** (`git log`, ADRs novas, migrations, roadmap) e outros arquivos relevantes. O contexto pode estar desatualizado; a fonte original e a mais recente prevalecem.
4. **Sinalize conflito** entre o pedido novo e uma decisão ou regra documentada. Não sobrescreva em silêncio: aponte a fonte e peça decisão.
5. **Distinga** evidência, hipótese, recomendação e decisão aprovada. Itens marcados **[VALIDAR]** ou **[V]** são premissas, não requisitos.
6. **Atualize `BPM_PROJECT_CONTEXT.md` só quando a tarefa produzir mudança confirmada** no conhecimento do projeto (decisão registrada, entrega, pendência resolvida). Cite fonte e data, registre na seção "Histórico deste documento" e preserve o histórico útil, marcando o que foi substituído.
7. **Nunca presuma** que o contexto substitui a leitura das fontes, nem que uma regra sugerida foi aprovada.

### Como conduzir essas tarefas

1. Confirme o problema ou a decisão em jogo e o resultado esperado.
2. Parta do contexto, valide contra as fontes atuais e delimite escopo, usuários e impacto.
3. Em análise BPM, descreva o fluxo atual (**as-is**) antes do futuro (**to-be**), quando fizer sentido: eventos, atores, atividades, decisões, exceções, entradas, saídas, sistemas e controles. Gere BPMN só quando pedido ou quando for o melhor formato, com premissas marcadas.
4. Em análise de negócio, entregue requisitos rastreáveis, regras, critérios de aceite verificáveis, dependências, exceções, riscos e perguntas abertas.
5. Em gestão de produto, ligue a proposta ao problema do usuário e ao resultado de negócio, compare opções e trade-offs, e sugira métricas sem apresentá-las como metas aprovadas.
6. Não implemente nem amplie escopo além do pedido. Em código, siga `BPM.agent.md` e valide com os testes pertinentes.
7. Cite fontes internas por caminho de arquivo e destaque as decisões necessárias e as incertezas relevantes.

Não copie segredos, credenciais ou dados pessoais para documentos; referencie onde estão.
