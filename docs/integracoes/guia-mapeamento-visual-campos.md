# Mapeamento Visual de Campos em Etapas de Integração

Este guia mostra como mapear os campos de um formulário para os parâmetros de entrada de uma API em uma etapa de integração de fluxo, incluindo a proposta de uma funcionalidade visual de **de/para por arrastar e soltar** (drag-and-drop).

## Situação atual

Hoje, o mapeamento de campos de entrada e saída em uma etapa de integração é feito através do **assistente de mapeamento** em 5 etapas, onde o administrador:

1. Define a identificação (nome, chave, tipo)
2. Escolhe o endpoint (serviço externo)
3. Mapeia manualmente a **entrada**: para cada parâmetro do endpoint, seleciona de onde vem o valor
4. Mapeia manualmente a **saída**: para cada campo da resposta, define a chave e rótulo no BPM
5. Revisa e ativa o mapeamento

### Como funciona o mapeamento de entrada hoje

Na **etapa 3 — Entrada**, o administrador vê uma tabela com três colunas:

| Informação no endpoint | Origem | Chave do dado / valor fixo |
|---|---|---|
| `CPF_CNPJ` (corpo · string · obrigatório) | ☑ Dado do processo | `cnpjCliente` |
| `lines[].itemId` (corpo · string) | ☑ Dado do processo | `codigoItem` |
| `lines[].transferQty` (corpo · number) | ☑ Valor fixo | `1` |

Para cada parâmetro do endpoint, o administrador:

1. **Escolhe a origem** no dropdown:
   - **— não enviar —** (omite o parâmetro)
   - **Dado do processo** (para etapas automáticas) ou **Valor digitado no formulário** (para consultas)
   - **Valor fixo** (constante)

2. **Preenche o valor** no campo de texto:
   - Se "Dado do processo": digita a **chave do campo** preenchido em alguma etapa anterior (ex.: `cnpjCliente`)
   - Se "Valor fixo": digita um texto constante (ex.: `1`)

**Problemas desta abordagem:**

- ⚠️ Exige que o administrador **conheça de memória** as chaves dos campos do formulário
- ⚠️ Não há validação se a chave digitada existe ou se foi preenchida antes
- ⚠️ Propensa a erros de digitação (`cnpjCliente` vs `cnpjcliente` vs `cnpj_cliente`)
- ⚠️ Não visualiza a estrutura do formulário, só os parâmetros do endpoint

## Proposta: Mapeamento visual com drag-and-drop

### Visão geral

Ao invés de digitar manualmente as chaves, o administrador vê **lado a lado**:

```
┌─────────────────────────────┬─────────────────────────────┐
│  Campos do Formulário       │  Parâmetros da API          │
│  (origem)                    │  (destino)                  │
├─────────────────────────────┼─────────────────────────────┤
│  📄 Dados de abertura       │  🔵 CPF_CNPJ (obrigatório)  │
│    • cnpjCliente ────────────┼──→ conectado               │
│    • numeroPedido           │                             │
│    • descricao              │  🔵 lines[].itemId          │
│                             │     ← não conectado         │
│  📄 Etapa anterior          │                             │
│    • codigoItem ─────────────┼──→ conectado               │
│    • quantidade             │                             │
│                             │  ⚫ lines[].transferQty      │
│                             │     (valor fixo: "1")       │
└─────────────────────────────┴─────────────────────────────┘
```

### Como funciona

1. **Visualização dos campos disponíveis** (lado esquerdo):
   - Lista os campos do formulário da etapa de integração e das etapas anteriores
   - Agrupa por etapa/contexto (abertura, etapas anteriores)
   - Mostra: nome do campo, chave (ex: `cnpjCliente`), tipo de dado
   - **Filtro de busca** para localizar campos rapidamente

2. **Visualização dos parâmetros da API** (lado direito):
   - Lista os parâmetros de entrada do endpoint escolhido
   - Mostra: nome do parâmetro, tipo, se é obrigatório, onde vai (query, body, header)
   - Destaca visualmente parâmetros obrigatórios ainda não mapeados

3. **Conexão por arrastar e soltar**:
   - O administrador **arrasta** um campo do formulário
   - **Solta** sobre um parâmetro da API
   - Uma **linha visual** conecta origem → destino
   - Um badge mostra o nome do campo conectado

4. **Opções adicionais por parâmetro**:
   - Botão **[×]** para remover mapeamento
   - Botão **[Fixo]** para definir valor constante (abre input inline)
   - Validação visual: parâmetros obrigatórios aparecem em vermelho se não mapeados

5. **Validação em tempo real**:
   - Alerta se um parâmetro obrigatório não foi mapeado
   - Alerta se o tipo do campo não é compatível (string → number)
   - Alerta se a chave digitada não existe no formulário

### Benefícios

✅ **Visibilidade**: o administrador vê todos os campos disponíveis  
✅ **Prevenção de erros**: não precisa digitar chaves manualmente  
✅ **Validação**: incompatibilidades de tipo são detectadas na hora  
✅ **Rastreabilidade**: vê claramente quais campos ainda não foram mapeados  
✅ **Usabilidade**: interface visual moderna e intuitiva  
✅ **Produtividade**: economiza tempo em fluxos com muitos parâmetros

## Implementação técnica

### Backend (Laravel)

**Nenhuma mudança necessária** no backend atual:

- O modelo `IntegrationBinding` já persiste os mapeamentos em `input_map` (JSON)
- Formato atual: `{"CPF_CNPJ": "input:cnpjCliente", "lines[].itemId": "input:codigoItem"}`
- O formato é o mesmo, só a **interface de edição** muda

**Nova rota opcional** (para validação em tempo real):

```php
// GET /api/v1/admin/integrations/flows/{flowId}/available-fields
// Retorna os campos disponíveis para mapeamento numa etapa de integração
{
  "fields": [
    {
      "key": "cnpjCliente",
      "label": "CNPJ do Cliente",
      "type": "textfield",
      "source": "opening",
      "stageName": "Abertura"
    },
    {
      "key": "codigoItem",
      "label": "Código do Item",
      "type": "textfield",
      "source": "stage",
      "stageId": "stage-123",
      "stageName": "Dados do Item"
    }
  ]
}
```

### Frontend (Vue 3)

**Componente novo**: `MappingVisualEditor.vue`

```typescript
// Estrutura de dados
interface FieldSource {
  key: string          // ex: "cnpjCliente"
  label: string        // ex: "CNPJ do Cliente"
  type: string         // ex: "textfield"
  source: 'opening' | 'stage'
  stageName: string
  stageId?: string
}

interface ApiParameter {
  name: string         // ex: "CPF_CNPJ"
  in: 'body' | 'query' | 'header'
  type: string         // ex: "string"
  required: boolean
  path: string         // ex: "body:CPF_CNPJ"
}

interface Mapping {
  target: string       // ex: "body:CPF_CNPJ"
  source: 'field' | 'const'
  value: string        // ex: "cnpjCliente" ou "1"
}
```

**Bibliotecas candidatas para drag-and-drop:**

1. **Vue Draggable Plus** (MIT, mantido, Vue 3)
   - `npm install vue-draggable-plus`
   - Baseado em SortableJS (usado em muitos projetos)
   - Suporte a grupos de drag-and-drop

2. **@vueuse/gesture** (MIT, parte do VueUse)
   - `npm install @vueuse/gesture`
   - Composables para gestos, incluindo drag

3. **Native HTML Drag & Drop API**
   - Sem dependência externa
   - Mais trabalhoso, mas total controle

**Recomendação**: Vue Draggable Plus, pela simplicidade e maturidade.

### Fluxo de integração no MappingWizard

**Etapa 3 — Entrada** teria dois modos:

```vue
<template>
  <div class="mapping-mode-toggle">
    <button @click="mode = 'manual'" :class="{ active: mode === 'manual' }">
      ✏️ Manual
    </button>
    <button @click="mode = 'visual'" :class="{ active: mode === 'visual' }">
      🔗 Visual (arrastar e soltar)
    </button>
  </div>

  <!-- Modo manual: tabela atual -->
  <table v-if="mode === 'manual'" class="tm-table">
    <!-- ... UI atual ... -->
  </table>

  <!-- Modo visual: novo componente -->
  <MappingVisualEditor
    v-else
    :flow-id="flowId"
    :stage-id="stageId"
    :endpoint="detail"
    :initial-mappings="form.inputMap"
    @update="form.inputMap = $event"
  />
</template>
```

## Passo a passo: como usar o mapeamento visual (futuro)

### 1. Entre no editor do fluxo

**Administração → Catálogo de fluxos → ✏️ Editar → Etapas**

### 2. Adicione ou edite uma etapa de Integração

- Clique em **Adicionar integração** ou selecione uma etapa de integração existente
- Escolha a **Integração executada** (um mapeamento já criado)

### 3. Abra o mapeamento para edição

- Na aba **Mapeamentos**, clique em **Editar** no mapeamento desejado
- Ou crie um **Novo mapeamento** do tipo **Etapa automática do fluxo**

### 4. Na etapa de Entrada, escolha o modo Visual

- Clique no botão **🔗 Visual (arrastar e soltar)**
- O sistema carrega os campos disponíveis do fluxo

### 5. Mapeie os campos

**Arraste** um campo do lado esquerdo e **solte** no parâmetro correspondente do lado direito:

```
Arrastar:  cnpjCliente (da lista de campos)
           ↓
Soltar em: CPF_CNPJ (parâmetro obrigatório)
```

**Para valor fixo**:

- Clique no botão **[Fixo]** ao lado do parâmetro
- Digite o valor constante (ex.: `1`)
- Confirme

### 6. Valide o mapeamento

O sistema destaca em **vermelho** parâmetros obrigatórios ainda não mapeados:

```
⚠️ O parâmetro obrigatório "CPF_CNPJ" precisa ser mapeado
```

### 7. Continue com as outras etapas

- **Etapa 4 — Saída**: mapeia o que volta da API (mantém a UI atual, pois a saída não vem do formulário)
- **Etapa 5 — Resumo**: revisa tudo e ativa

### 8. Teste o fluxo

- Publique o fluxo
- Abra uma solicitação de teste
- Verifique na aba **Integrações e entregas → Execuções** se os dados foram enviados corretamente

## Comparação: Antes × Depois

### Antes (manual)

1. Abrir o editor de formulários em outra aba
2. Localizar o campo desejado
3. Verificar qual é a **chave** na aba API do campo
4. Voltar ao mapeamento
5. Digitar a chave manualmente
6. Torcer para não ter errado

### Depois (visual)

1. Ver os campos disponíveis na mesma tela
2. Arrastar e soltar
3. Pronto

## Limitações e cuidados

### O que a funcionalidade não resolve

- **Transformações complexas**: o mapeamento é 1:1, sem transformações (ex.: concatenar dois campos, calcular valores)
- **Lógica condicional**: não há como mapear "se X então use campo A, senão campo B"
- **Tipos incompatíveis**: alerta, mas não converte automaticamente (ex.: string → number)

Nesses casos, o administrador pode:

- Criar um **campo calculado** numa etapa anterior do fluxo
- Usar um **valor fixo** para transformações simples
- Criar uma **etapa intermediária** para preparar os dados

### Compatibilidade com mapeamentos existentes

✅ **Totalmente compatível**: os mapeamentos criados manualmente continuam funcionando  
✅ **Editáveis visualmente**: mapeamentos antigos podem ser abertos no modo visual  
✅ **Sem migração necessária**: o formato do banco (`input_map`) não muda

## Próximos passos

### Para o time de desenvolvimento

1. ✅ Criar nova rota de API para listar campos disponíveis do fluxo
2. ✅ Criar componente `MappingVisualEditor.vue`
3. ✅ Integrar ao `MappingWizard.vue` existente (toggle de modo)
4. ✅ Adicionar validação de tipos em tempo real
5. ✅ Testar com fluxos reais (PO 159 como baseline)
6. ✅ Documentar no guia de integrações

### Para o time de produto

1. Validar a proposta com usuários reais (Ana Administradora, Gisele — Gestão de processos)
2. Priorizar casos de uso mais comuns (fluxos com muitos parâmetros)
3. Definir se será um **toggle** (manual × visual) ou substitui totalmente
4. Revisar fluxo de onboarding (tutorial in-app?)

## Referências

- [Etapa do tipo Integração](guia-etapa-integracao.md)
- [Mapeamentos e modo simulado](guia-mapeamentos-e-mock.md)
- [Criar uma integração](guia-criar-integracao.md)
- Código: `apps/api/app/Models/IntegrationBinding.php`
- Código: `apps/web/src/components/integrations/MappingWizard.vue`
