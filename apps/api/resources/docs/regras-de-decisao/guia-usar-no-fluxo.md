# Usar uma regra de decisão no fluxo

Para quem desenha fluxos. A regra precisa estar **publicada** (veja
[Criar, testar e publicar uma regra](guia-criar-regra.md)): só regras com versão publicada aparecem nas
listas do editor.

Há **dois jeitos** de usar o resultado de uma regra:

| Jeito | Quando usar | O resultado vira… |
|---|---|---|
| **Decisão (gateway)** | O processo segue por **caminhos diferentes** conforme o resultado. | O caminho escolhido. |
| **Quem executa?** | O caminho é o mesmo, mas **quem faz a tarefa** muda conforme o resultado. | O grupo da tarefa. |

Nos dois, o fluxo diz **de quais campos do formulário** vêm os valores das entradas. Os campos precisam
estar num formulário de uma etapa **anterior**; um campo calculado também serve.

## Antes: o campo do valor

A entrada da regra precisa de um campo no formulário. Para um valor em reais, adicione ao formulário da
etapa de abertura um campo **Moeda** (por exemplo, *Valor do adiantamento*). Para a regra, o tipo da
entrada deve combinar com o do campo: **Valor em R$** com Moeda, **Número** com Número, e assim por diante.

> **Campo sensível não serve.** Um campo marcado como sensível não pode alimentar uma regra, porque o valor
> aparece na linha do tempo da solicitação.

## Jeito 1 — numa decisão (gateway)

1. No editor do fluxo, use **Adicionar decisão** e dê um nome à etapa, como *Precisa do Financeiro?*.
2. Selecione a decisão. Em **Como decide?**, escolha **Pelo resultado de uma regra de decisão**.
3. Em **Regra de decisão**, escolha a regra. Aparece "Usa sempre a versão publicada. Hoje: vN".
4. Para cada entrada, escolha **de qual campo** vem o valor (*Valor — de qual campo*).
5. Em **O que ocorre depois?**, crie um **caminho** para cada resultado da regra:
   - **Vai para**: a etapa que segue;
   - em **Se todas das regras**, escolha o campo **Resultado da regra «nome da regra»**, o operador
     **é igual a** e o resultado (a lista traz os resultados da regra);
   - marque **Caso contrário (caminho padrão)** no caminho que vale para o que não tiver caminho próprio.
6. Clique em **Salvar caminhos**.

Dois cuidados:

- Cada **resultado** da regra precisa de um caminho (ou do **Caso contrário**). Se sobrar um resultado sem
  caminho, o editor avisa: *"o resultado "X" da regra não tem caminho; use "caso contrário" ou crie uma saída
  para ele."*
- O resultado da regra só pode ser comparado com **é igual a** ou **é diferente de**.

## Jeito 2 — em "Quem executa?"

1. Selecione a etapa (tarefa) cujo responsável depende da regra.
2. Em **Quem executa?**, escolha **Resultado de uma regra de decisão**.
3. Escolha a **Regra de decisão** e, para cada entrada, **de qual campo** vem o valor.
4. Em **O resultado «nome» vira o grupo**, escolha o **grupo** de cada resultado (*Diretoria → grupo
   DIRETORIA*, por exemplo). Inclui o resultado da linha padrão ★.

A tarefa continua sendo **de grupo**: o primeiro do grupo que a assumir fica com ela. A regra só escolhe
**qual** grupo recebe.

## O que a solicitação mostra

Na **linha do tempo**, o evento **Regra de decisão aplicada** mostra a regra, a **versão**, a **linha** que
casou e os **valores de entrada** usados. Quem for investigar "por que foi para o Financeiro?" encontra a
resposta ali, e vale mesmo que a regra tenha mudado depois.

## Testar antes de publicar o fluxo

Em **Testar rascunho**, a decisão por regra é avaliada e a linha do tempo do teste mostra o evento da regra,
com um ícone de tabela.

> **Atenção.** O teste do rascunho usa a **versão publicada** da regra, não o rascunho dela. Para testar
> uma mudança na tabela, use o painel **Testar a tabela** da própria regra.

## Mudou a regra, preciso publicar o fluxo de novo?

**Não.** O fluxo guarda só *qual* regra usar e de *quais campos* tirar as entradas. Publicar uma versão nova
da regra basta: as solicitações que ainda vão decidir passam a usar a versão nova.

Precisa publicar o fluxo de novo quando você **troca a regra**, **muda um campo de entrada** ou **cria um
resultado novo** (um resultado novo precisa de caminho ou de grupo no fluxo).

## Limites

- Um gateway que vai **direto a um fim** não registra a regra na linha do tempo.
- O **pacote de processo** (`.bpmpkg`) e o **BPMN exportado** levam só a identificação da regra. Ao levar o
  fluxo a outro ambiente, crie e publique a mesma regra lá e escolha-a de novo no fluxo.
- Em **Quem executa?**, a regra define o **grupo**; para definir uma **pessoa**, use os outros modos
  (campo do formulário, solicitante ou gestor do solicitante).

## Mensagens do editor

O editor escreve o **nome da etapa** na frente de cada mensagem (por exemplo, *"Pagamento": escolha a regra de
decisão.*). Na tabela, o nome da etapa foi omitido.

| Mensagem | O que fazer |
|---|---|
| Escolha a regra de decisão. | Selecione uma regra na etapa. |
| A regra de decisão escolhida não existe mais. | Escolha outra regra. |
| A regra "X" ainda não tem versão publicada. Publique a regra antes de usá-la. | Publique a regra e volte ao fluxo. |
| Escolha de qual campo vem "Valor" na regra "X". | Ligue cada entrada a um campo do formulário. |
| O campo escolhido para "Valor" não existe em nenhum formulário. | Escolha um campo que exista nas etapas anteriores. |
| "Campo" é um campo sensível e não pode alimentar uma regra de decisão. | Use outro campo. |
| Escolha o grupo do resultado "R" da regra "X". | Defina o grupo de cada resultado. |
| O grupo "G" do resultado "R" não existe. | Escolha um grupo que exista. |
| Decisão "Nome": o resultado da regra só pode ser comparado com "é igual a" ou "é diferente de". | Troque o operador. |

O resultado de uma regra que **não tem grupo** escolhido em **Quem executa?** cai na **contingência da etapa**.
