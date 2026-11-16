# Exemplo: alçada de aprovação por valor

Um caso completo, do começo ao fim: um **pedido de adiantamento** que só precisa da aprovação do
**Financeiro** quando o valor é alto. Serve de modelo para qualquer alçada (compra, reembolso, desconto,
viagem).

## O problema, como era no código

Antes, a regra morava dentro do sistema, escrita em código:

```php
// verifica se o valor é acima de 5000; se for, precisa da aprovação do financeiro
if (str_replace(array(',', '.'), array('.', ''), $useraprovador['valorAdto']) <= 499999) {
    alertaNovaTarefa();
    $status = '7';
} else if (str_replace(array(',', '.'), array('.', ''), $useraprovador['valorAdto']) > 499999) {
    solcitaAprovFinanceiro($id);
    $status = '1';
}
```

Como ler esse trecho:

- O `str_replace` tira os pontos e troca a vírgula, então `5.000,00` vira `500000` (**centavos**).
- `<= 499999` significa **até R$ 4.999,99**: segue direto, e o sistema avisa a próxima etapa
  (`alertaNovaTarefa`, estado `7`).
- Acima disso, ou seja, **R$ 5.000,00 ou mais**, o sistema pede a aprovação do Financeiro
  (`solcitaAprovFinanceiro`, estado `1`).

Cada mudança de faixa exigia **mexer no código e publicar o sistema**. E a conta com centavos e separadores
é fácil de errar.

## Como fica no BPM

A regra sai do código e vira uma **tabela de decisão**, editada pelo negócio. O fluxo só pergunta à tabela.

| No código | No BPM |
|---|---|
| `valorAdto` | Campo **Valor do adiantamento** (Moeda) no formulário de abertura |
| `<= 499999` / `> 499999` | Linhas da tabela: `< 5.000,00` e `>= 5.000,00` (sem conta de centavos) |
| `alertaNovaTarefa()`, estado `7` | Caminho **Direto** → etapa *Pagamento do adiantamento* |
| `solcitaAprovFinanceiro()`, estado `1` | Caminho **Financeiro** → etapa *Aprovação do Financeiro* |
| Mudar a faixa = alterar o código | Mudar a faixa = editar a tabela e **Publicar** |

## Passo 1 — Criar a regra

**Administração → Regras de decisão → Nova tabela.**

- **Nome da regra:** *Alçada do adiantamento*
- **Descrição:** *Define se o adiantamento passa pelo Financeiro, conforme o valor.*
- **Entrada 1:** nome **Valor**, tipo **Valor em R$**
- **Resultado:** **Aprovação**

| # | Valor | Aprovação |
|---|---|---|
| 1 | `< 5.000,00` | Direto |
| 2 | `>= 5.000,00` | Financeiro |
| ★ | *(linha padrão: nenhuma das anteriores)* | Financeiro |

Duas escolhas de propósito:

- A linha **2** diz com todas as letras que `5.000,00` ou mais vai ao Financeiro, em vez de deixar isso
  só por conta da linha padrão.
- A linha padrão ★ também é **Financeiro**: se, por qualquer motivo, o valor vier vazio ou fora do
  esperado, o caminho seguro é pedir a aprovação.

### Testar com os valores de fronteira

No painel **Testar a tabela**, salve o rascunho e teste:

| Valor | Linha que casa | Resultado |
|---|---|---|
| `100,00` | 1 | Direto |
| `4.999,99` | 1 | Direto |
| `5.000,00` | 2 | Financeiro |
| `120.000,00` | 2 | Financeiro |

Estes quatro testes cobrem exatamente a conta do código antigo: até 4.999,99 direto; de 5.000,00 em diante,
Financeiro. Clique em **Publicar**. Sai a **v1**.

## Passo 2 — Montar o fluxo

Crie o fluxo **Adiantamento com alçada** (ou use um existente) com estas etapas:

| Etapa | Tipo | Quem executa | O que faz |
|---|---|---|---|
| **Pedido de adiantamento** | Abertura | quem pode abrir (ex.: grupo dos solicitantes) | Formulário com **Valor do adiantamento** (Moeda, obrigatório) e **Justificativa** (texto) |
| **Precisa do Financeiro?** | Decisão | — | Decide pela regra *Alçada do adiantamento* |
| **Aprovação do Financeiro** | Etapa | grupo **FINANCEIRO** | Formulário com **Decisão** (Aprovar ou Reprovar, obrigatório) e **Parecer** |
| **Aprovado?** | Decisão | — | Decide pelas condições dos caminhos |
| **Pagamento do adiantamento** | Etapa | grupo **TESOURARIA** | Paga e registra |
| **Adiantamento pago** | Fim | — | Encerra com sucesso |
| **Adiantamento reprovado** | Fim | — | Encerra com a reprovação |

### Configurar a decisão "Precisa do Financeiro?"

1. Selecione a decisão. Em **Como decide?**, escolha **Pelo resultado de uma regra de decisão**.
2. **Regra de decisão:** *Alçada do adiantamento*. Aparece "Usa sempre a versão publicada. Hoje: v1".
3. **Valor — de qual campo:** *Valor do adiantamento*.
4. Em **O que ocorre depois?**, crie dois caminhos:

| Caminho | Vai para | Condição |
|---|---|---|
| 1 | **Aprovação do Financeiro** | Se todas das regras: **Resultado da regra «Alçada do adiantamento»** · **é igual a** · **Financeiro** |
| 2 | **Pagamento do adiantamento** | **Caso contrário (caminho padrão)** (é o resultado **Direto**) |

5. **Salvar caminhos.**

### Configurar o restante

- **Aprovação do Financeiro** → próximo passo: a decisão **Aprovado?**.
- **Aprovado?**: caminho 1, **Decisão** *é igual a* **Aprovar**, vai para **Pagamento do adiantamento**;
  caminho 2, **Caso contrário**, vai para o fim **Adiantamento reprovado**.
- **Pagamento do adiantamento** → próximo passo: o fim **Adiantamento pago**.

Publique o fluxo.

## Passo 3 — Conferir

Abra uma solicitação de adiantamento de **R$ 800,00** e outra de **R$ 12.000,00** (de preferência em
homologação ou em um fluxo de teste, para não enviar avisos a quem não deve).

| Solicitação | Caminho esperado | Na linha do tempo |
|---|---|---|
| R$ 800,00 | vai direto para **Pagamento do adiantamento** | *Regra de decisão aplicada: Direto*, com a regra *Alçada do adiantamento*, a v1, a linha 1 e o valor informado |
| R$ 12.000,00 | vai para **Aprovação do Financeiro** | *Regra de decisão aplicada: Financeiro*, com a v1, a linha 2 e o valor informado |

## Passo 4 — Mudar a faixa sem mexer no fluxo

O Financeiro decide que a alçada sobe para **R$ 10.000,00**:

1. Abra a regra *Alçada do adiantamento* e troque as linhas para `< 10.000,00` e `>= 10.000,00`.
2. Teste `9.999,99` e `10.000,00`.
3. **Publicar** (sai a v2). O diálogo avisa que o fluxo usa a regra e **não precisa ser publicado de novo**.

A partir daí, quem ainda vai decidir usa a v2. Solicitações já decididas continuam mostrando a v1 na linha
do tempo.

## Variante: alçada com três níveis, por grupo

Quando a alçada tem mais de duas faixas, e a **mesma etapa de aprovação** muda de dono conforme o valor,
use o segundo jeito, em **Quem executa?**.

Regra *Alçada de aprovação por valor*, com entrada **Valor** (Valor em R$) e resultado **Nível**:

| # | Valor | Nível |
|---|---|---|
| 1 | `< 5.000,00` | Gestor |
| 2 | `>= 5.000,00 e <= 100.000,00` | Financeiro |
| ★ | *(padrão)* | Diretoria |

Na etapa **Aprovação**, em **Quem executa?**, escolha **Resultado de uma regra de decisão**, a regra, o
campo *Valor do adiantamento* e, em **O resultado «Nível» vira o grupo**:

| Resultado | Grupo |
|---|---|
| Gestor | GESTOR |
| Financeiro | FINANCEIRO |
| Diretoria | DIRETORIA |

A etapa é a mesma para todos os valores; só o **grupo que recebe a tarefa** muda. Valores **acima de R$ 100.000,00** (e valores fora do esperado) caem na linha padrão ★ e vão para a **Diretoria**.

> **Parecido com o FOR-1264.** O formulário de adiantamento a fornecedores tem faixas parecidas (acima de
> R$ 4.999,99 passa pelo Gestor Financeiro; acima de R$ 100.000,00 passa **também** pela Diretoria), mas lá o
> gestor imediato aprova sempre, e as faixas são **duas decisões seguidas com condição direta** no campo
> *Valor do adiantamento*, sem regra de decisão. Quando a aprovação é **em sequência** (primeiro o Financeiro,
> depois a Diretoria), use **duas decisões seguidas**, cada uma com a sua condição sobre o valor ou com a sua
> regra. O "Gestor" da variante acima, por grupo, não é o gestor imediato do FOR-1264.

## Boas práticas para alçadas

- **Teste sempre a fronteira**: o valor exato de cada faixa (`4.999,99`, `5.000,00`) e um valor vazio.
- **Escolha uma linha padrão ★ segura**: a que exige **mais** aprovação, não a que libera.
- **Escreva os centavos**: `5.000,00`, não `5.000` (que seria lido como 5).
- **Ordem das linhas importa**: vale a primeira que casa. Use `e` para faixas fechadas
  (`>= 5.000,00 e <= 100.000,00`) e fica claro o que cada linha cobre.
- **Documente a origem das faixas** na descrição da regra (quem aprovou, em que data).
- **Não coloque dados sensíveis** como entrada: o valor aparece na linha do tempo.
