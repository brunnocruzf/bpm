# Criar, testar e publicar uma regra de decisão

Para quem mantém as regras do negócio. É preciso poder **administrar processos**. A tela fica em
**Administração → Regras de decisão**.

A lista mostra, para cada regra: o nome, o resumo "entradas → resultado", a versão **publicada**, o
**rascunho** em edição, em quantos fluxos ela é **usada** e quando foi atualizada. Regras sem versão
publicada aparecem como "Sem versão publicada".

## 1. Criar a regra

Clique em **Nova tabela** e preencha:

| Campo | O que colocar |
|---|---|
| **Nome da regra** | O que ela decide, em poucas palavras. Ex.: *Alçada de aprovação do adiantamento*. O nome é único. |
| **Descrição** (opcional) | Para quem vai ler depois: de onde vêm as faixas, quem as definiu. |

### Colunas

Em **Colunas**, use **Adicionar entrada** para cada informação que a regra recebe (até 8). Cada entrada tem
um **nome** e um **tipo**:

| Tipo | Use para | Condições que aceita |
|---|---|---|
| **Texto** | Categoria, tipo, setor | igual ou diferente |
| **Número** | Quantidade, dias | igual, diferente, maior, menor |
| **Valor em R$** | Valores em reais | igual, diferente, maior, menor |
| **Sim ou não** | Urgente? Tem anexo? | igual ou diferente |
| **Data** | Prazo, data de abertura | igual, diferente, maior, menor |

A coluna **Resultado** é o que a regra devolve. Dê um nome claro, como *Aprovação* ou *Nível*. O resultado
é sempre um texto curto (até 120 caracteres).

### Linhas

Em **Linhas**, use **Adicionar linha**. Cada linha tem uma condição por entrada e o resultado. A regra é
lida **de cima para baixo**, e vale a primeira linha em que **todas** as entradas casam.

- Deixe a condição **em branco** (aparece "qualquer") para valer para qualquer valor daquela entrada.
- Coloque as linhas **mais específicas em cima**.
- Use o botão de remover para tirar uma linha.

### Linha padrão ★

A **linha padrão ★** é obrigatória: vale quando nenhuma das outras casa. Preencha o resultado dela.

## 2. Como escrever as condições

| Para dizer | Escreva | Exemplo |
|---|---|---|
| Igual a | o valor, ou `=` | `Importação` ou `= Importação` |
| Diferente de | `!=` ou `≠` | `!= Nacional` |
| Menor que | `<` | `< 5.000,00` |
| Menor ou igual | `<=` ou `≤` | `<= 4.999,99` |
| Maior que | `>` | `> 20.000,00` |
| Maior ou igual | `>=` ou `≥` | `>= 5.000,00` |
| Duas condições ao mesmo tempo | `e` | `>= 5.000,00 e < 50.000,00` |
| Uma ou outra | `ou` | `Importação ou Exportação` |

- O **`e` vale antes do `ou`**. `A ou B e C` significa "A, ou (B e C)".
- **Números e valores** aceitam `1234.5` ou `1.234,50`. **Datas** aceitam `dd/mm/aaaa` ou `aaaa-mm-dd`.
- **Ponto de milhar sem vírgula não vale.** `20.000` poderia ser vinte mil ou vinte, então o BPM **recusa** ao
  salvar e ao publicar: *"Linha 1, Valor: Número ambíguo: "20.000". Para o valor inteiro, escreva 20.000,00 ou 20000."*
  Escreva **sempre os centavos** (`20.000,00`) ou **sem ponto** (`20000`). Continuam valendo `5.000,00`, `5000`,
  `1234.5`, `1.234,5` e `0.5`.
- A condição não diferencia maiúsculas de minúsculas, e o valor vazio cai na **linha padrão ★**.
- Texto que contém a palavra **e** ou **ou** vai **entre aspas**: `"Ferro e aço"`.
- **Maior e menor** só valem para número, valor em R$ e data.
- **Limites:** até 8 entradas, 200 linhas, 300 caracteres por condição, 80 no nome de cada coluna e 120 no resultado.

## 3. Testar

O painel **Testar a tabela** (à direita) tem um campo para cada entrada. Preencha e clique em **Testar**.
O resultado mostra:

- o **resultado** da regra;
- a **linha que casou**, com a condição escrita por extenso, e a linha fica destacada na grade;
- se outra linha também casaria: *"A linha 2 casou: … A linha 3 também casaria, mas vale a de cima."*;
- se nenhuma casou: *"Nenhuma linha casou: vale a linha padrão ★, com o resultado «X»."*

O teste usa o **rascunho** (salve antes). Não cria solicitação nem avisa ninguém. **Teste sempre o valor de
fronteira** de cada faixa (por exemplo, 4.999,99 e 5.000,00).

## 4. Salvar e publicar

- **Salvar rascunho** guarda o que você fez. O rascunho não afeta nenhuma solicitação.
- **Publicar** abre um diálogo com o que **mudou** em relação à versão anterior (linhas novas, alteradas e
  removidas) e os **problemas** e **avisos** da publicação.
- A publicação cria a **versão seguinte** (v1, v2…). O diálogo avisa quantos fluxos usam a regra e o que
  acontece com as solicitações em andamento: *quem ainda vai decidir passa a usar a versão nova; quem já
  decidiu guarda a versão antiga na linha do tempo*. **Os fluxos não precisam ser publicados de novo.**

### Problemas que impedem a publicação

Cada erro de condição aparece como *"Linha N, Coluna: mensagem"*, para você achar a célula.

| Mensagem | O que fazer |
|---|---|
| Preencha o resultado da linha padrão ★: ela vale quando nenhuma das outras casa. | Dê um resultado à linha padrão. |
| Inclua ao menos uma coluna de entrada. | Adicione uma entrada. |
| Linha N: preencha o resultado. | Preencha o resultado daquela linha. |
| «Maior que» e «menor que» só valem para número, moeda e data. | Troque o operador, ou o tipo da entrada. |
| "x" não é um número válido. / não é Sim nem Não. / não é uma data válida (use dd/mm/aaaa). | Corrija o valor da condição. |
| Falta o valor depois do operador. / Falta um valor antes ou depois de "e" / "ou". | Complete a condição; texto com essas palavras vai entre aspas. |
| Aspas sem fechar na condição. | Feche as aspas. |
| Número ambíguo: "20.000". … | Escreva os centavos (`20.000,00`) ou tire o ponto (`20000`). |
| Já existe uma regra com este nome. | Escolha outro nome. |

### Avisos (não impedem)

- *A linha N vale para qualquer entrada: as linhas depois dela nunca serão usadas.* Suba as linhas
  específicas ou remova a que sobra.

## 5. Mudar uma regra que já está em uso

1. Abra a regra e edite: ela vira **rascunho** (nada muda para os fluxos).
2. Teste os valores de fronteira.
3. **Publique.** O painel **Usada em** mostra quais fluxos e etapas serão afetados, e **Versões** guarda o
   histórico.
4. Quem decidiu antes continua com a versão antiga na linha do tempo da solicitação.
