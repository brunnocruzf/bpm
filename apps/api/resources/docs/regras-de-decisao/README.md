# Regras de decisão — visão geral

Uma **regra de decisão** é uma tabela que responde a uma pergunta do negócio a partir de valores que a
solicitação já tem. Por exemplo:

- "Este adiantamento precisa de aprovação do Financeiro?", olhando o **valor**;
- "Quem aprova esta compra?", olhando o **valor** e a **categoria**;
- "Qual a prioridade deste chamado?", olhando o **tipo** e o **prazo**.

Quem cuida do negócio edita a tabela **sem mexer no fluxo** e sem pedir ajuda a quem desenha processos. O
fluxo só diz *qual* regra usar e de *quais campos* tirar os valores. Quando a tabela muda e é publicada, as
solicitações que ainda vão decidir passam a usar a versão nova, sem republicar o fluxo.

Tudo é configurado em **Administração → Regras de decisão** (para quem administra processos).

## Palavras que aparecem nas telas

| Na tela | O que significa |
|---|---|
| **Regra de decisão** | A tabela inteira: um nome, as colunas, as linhas e a linha padrão. |
| **Entrada** | Uma coluna que a regra **recebe**, como "Valor". Tem um tipo: texto, número, valor em R$, sim ou não, data. |
| **Resultado** | A coluna que a regra **devolve**, como "Aprovação" ou "Nível". É sempre um texto curto. |
| **Linha** | Uma combinação de condições e o resultado que ela dá. Uma condição em branco vale para **qualquer** valor. |
| **Linha padrão ★** | O resultado que vale quando nenhuma outra linha casa. É obrigatória para publicar. |
| **Rascunho** | A versão em edição. Só vale nos testes da própria regra; não afeta nenhuma solicitação. |
| **Versão publicada** | A versão que o fluxo usa. Cada publicação cria uma versão nova (v1, v2…). |
| **Usada em** | Os fluxos e as etapas que usam a regra. |

## Como a regra escolhe o resultado

1. O BPM olha as linhas **de cima para baixo**.
2. Vale a **primeira** linha em que **todas** as entradas casam.
3. Se nenhuma casa, vale a **linha padrão ★**.

Essa é a única política: não existe "a de maior prioridade" nem soma de linhas. Por isso a **ordem das
linhas importa**: coloque as mais específicas em cima.

## Por onde começar

| Você é… | Comece por | Depois |
|---|---|---|
| Quem mantém a regra (negócio, gestão de processos) | [Criar, testar e publicar uma regra](guia-criar-regra.md) | [Exemplo: alçada de aprovação por valor](exemplo-alcada-de-aprovacao.md) |
| Quem desenha fluxos | [Usar uma regra no fluxo](guia-usar-no-fluxo.md) | [Exemplo: alçada de aprovação por valor](exemplo-alcada-de-aprovacao.md) |
| Quem quer ver um caso pronto | [Exemplo: alçada de aprovação por valor](exemplo-alcada-de-aprovacao.md) | [Criar, testar e publicar uma regra](guia-criar-regra.md) |

## Resumo do caminho

1. **Crie a regra** (*Administração → Regras de decisão → Nova tabela*): nome, entradas, resultado, linhas e
   linha padrão ★.
2. **Teste** informando valores de exemplo: o BPM mostra qual linha casou.
3. **Publique** a versão. Sem versão publicada, a regra não aparece para os fluxos.
4. **No editor do fluxo**, escolha a regra e ligue cada entrada a um campo do formulário. Use-a de dois
   jeitos: num **gateway** ("Como decide?") ou em **Quem executa?** (o resultado vira o grupo da tarefa).
5. **Acompanhe** na linha do tempo da solicitação: ela mostra a regra aplicada, a versão, a linha e os
   valores de entrada.

## Cuidados que o BPM já toma por você

- **Regra sempre completa.** Não dá para publicar sem a linha padrão ★, então nenhuma solicitação fica sem
  resposta.
- **Dados sensíveis fora.** Campos marcados como sensíveis não podem alimentar uma regra, porque o valor
  aparece na linha do tempo.
- **Cada solicitação lembra a versão que decidiu.** Mudar a regra depois não altera o que já foi decidido.
- **Aviso de linhas inúteis.** Se uma linha vale para qualquer entrada, as de baixo nunca serão usadas, e o
  BPM avisa ao publicar.
- **Teste sem efeito.** Testar uma regra não cria solicitação nem envia aviso a ninguém.

## O que a regra ainda não faz

- Ela **não aplica a aprovação sozinha**: devolve um resultado, e é o fluxo que decide o que fazer com ele
  (qual caminho seguir ou qual grupo recebe a tarefa).
- O **pacote de processo** (`.bpmpkg`) e o **BPMN exportado** levam só a *identificação* da regra, não a
  tabela. Ao levar um fluxo para outro ambiente, crie a regra lá também.
- Um **gateway que vai direto a um fim** não registra a regra na linha do tempo.
- **Testar rascunho** (do fluxo) decide pela versão **publicada** da regra, não pelo rascunho dela.
