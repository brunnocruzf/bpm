# Instruções para agentes — BPM TMSA

Este arquivo vale para o repositório inteiro. Instruções mais próximas do arquivo em que você trabalha também valem e são mais específicas:

- `apps/api/AGENTS.md` — API Laravel: comandos de teste, análise e lint.
- `.github/agents/BPM.agent.md` — regras técnicas do projeto (arquitetura, regras não negociáveis, Git, verificação antes de concluir). Siga-o em toda tarefa de código.
- `QA_PROJECT_CONTEXT.md` — contexto de QA: mapa de testes, comandos, ambientes, lacunas e riscos (veja a seção de QA abaixo).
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

## Tarefas de QA, testes e qualidade

Em tarefas de QA, testes, correção de bugs, refatoração que mude comportamento ou mudança em verificações/pipelines:

1. **Leia `QA_PROJECT_CONTEXT.md` antes de planejar.** Ele mapeia testes, comandos, ambientes, lacunas e riscos, com fonte e confiança. Valide-o contra o código, os testes, as configurações e a documentação atuais, sobretudo na área tocada; a fonte atual prevalece.
2. Siga os comandos e convenções existentes (`BPM.agent.md`, "Verificação antes de concluir"). Não introduza ferramenta, framework ou padrão novo sem justificativa e compatibilidade com o projeto.
3. Teste em proporção ao risco e ao escopo. Distinga testes criados, executados, aprovados, falhos, bloqueados e não executados; não alegue cobertura, aprovação ou ausência de defeitos sem evidência mensurável.
4. Nada de testes destrutivos ou contra produção, homologação, demo ou dados compartilhados sem autorização explícita e salvaguardas. A suíte Integration usa só Flowable dedicado.
5. Reporte resultados reproduzíveis: comando, escopo, ambiente quando relevante, resultado e limitações. Diferencie defeito confirmado, risco, hipótese e melhoria recomendada.
6. Atualize `QA_PROJECT_CONTEXT.md` só com mudança duradoura confirmada (ferramentas, estratégia, comandos, arquitetura de testes, critérios), com evidência e data na seção "Histórico". Se a mudança cobrir requisito, atualize também `docs/po159/matriz-requisitos-testes.md`.
7. Respeite instruções locais (`apps/api/AGENTS.md` e outras em subpastas) e aponte conflitos explicitamente.

Não copie segredos, credenciais ou dados pessoais para documentos; referencie onde estão.
