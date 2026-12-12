# Tour guiado: o que é, o que o exemplo faz e o que não faz

O tour guiado ensina o sistema fazendo. Decisões em [ADR-0031](adr/0031-tour-guiado.md).

## Progresso por pessoa
O progresso fica no servidor, por pessoa, e vale em qualquer navegador: estado (não iniciado, em andamento, concluído, dispensado), parte e passo atuais, partes concluídas e quantas vezes a oferta foi adiada (no máximo 2). O servidor guarda só o número do passo (por exemplo `2.4`), **nunca texto digitado**: o progresso não é dado sensível.

A oferta é decidida pelo servidor: quem tem a conta criada a partir de `BPM_TOUR_NEW_USER_FROM` (padrão 2026-11-30) e nunca viu o tour recebe o diálogo de primeiro acesso; quem já existia recebe só uma faixa dispensável. Ninguém recebe oferta depois de dispensar, concluir, adiar duas vezes ou durante o tour, nem em modo seguro, sessão SuperAdmin ou manutenção. Na demonstração a oferta funciona normalmente.

## O exemplo do tour
Para a pessoa agir de verdade sem tocar em dado real, o tour cria **um fluxo de exemplo só dela**: uma cópia do Homologação de fornecedor, a partir de um modelo fixo no código (mudanças no HF do catálogo, ou a falta dele, não o afetam), com a v1 já publicada. Os grupos do exemplo são Suprimentos (`SUP`) e Qualidade (`QUALIDADE`); se algum não existir na organização, o exemplo usa outro grupo cadastrado.

O exemplo **faz**:
- aparece só para o dono (qualquer outra pessoa recebe 404) e fica fora de Áreas, listas e contadores do catálogo, busca, relatórios, Desempenho e monitor;
- permite ao dono abrir solicitações pela rota normal, numeradas `HF-T0001` (sequência própria, fora da numeração oficial);
- deixa o dono agir em **todas as etapas**, inclusive de grupos que ele não integra (por exemplo Avaliar documentação, do grupo Qualidade), só nas solicitações do exemplo; a auditoria registra a ação como do tour;
- mostra as solicitações do exemplo em Minhas tarefas, Acompanhar e no detalhe, só para o dono, marcadas com `tourExample: true` (selo "Exemplo do tour");
- permite a quem tem perfil de desenho criar uma nova versão e editar pelas rotas normais do editor.

O exemplo **não faz**:
- não envia e-mail nem Teams e não chama o AX nem outras integrações; os avisos chegam só ao sino do dono;
- não publica: publicar o exemplo responde `409 tour_example_no_publish`, e a v1 usada na Parte 2 nunca muda;
- não conta em contadores, relatórios, Desempenho nem numeração oficial;
- não contém dado real (nomes e CNPJ de exemplo).

## Retenção e remoção
O exemplo e as solicitações dele são apagados quando a pessoa usa "Remover o exemplo do tour", reinicia o tour, conclui o tour inteiro ou fica `BPM_TOUR_EXAMPLE_RETENTION_DAYS` (14) dias sem usá-lo (job diário `bpm:tour-cleanup`, 03:55). As instâncias são encerradas no motor pela REST. **A auditoria (append-only) mantém os eventos**; só criar e remover o exemplo geram eventos próprios (`tour.example_created`, `tour.example_removed`), além das ações normais marcadas como tour. Se o exemplo foi apagado, o tour pede para recriar, sem erro.
