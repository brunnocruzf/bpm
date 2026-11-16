<script setup lang="ts">
import { reactive, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import { ApiError } from '@/api/http'
import { createCollection, deleteCollection, updateCollection, type KnowledgeBaseCollectionInput } from '@/docsKnowledge/api'
import { slugify } from '@/docs/markdown'

// Nova documentação / editar documentação: nome, endereço (só ao criar), descrição curta e ícone (um de 8).
// O endereço não muda depois de criado: links antigos quebrariam. Apagar fica aqui, no rodapé de "Editar" (só vale sem páginas).
const props = defineProps<{ visible: boolean; collection?: KnowledgeBaseCollectionInput | null }>()
const emit = defineEmits<{ 'update:visible': [boolean]; saved: [collection: KnowledgeBaseCollectionInput, created: boolean]; deleted: [name: string] }>()

const ICONS: { value: string; label: string }[] = [
  { value: 'pi-book', label: 'Livro' },
  { value: 'pi-sitemap', label: 'Integrações' },
  { value: 'pi-table', label: 'Tabela' },
  { value: 'pi-cog', label: 'Configuração' },
  { value: 'pi-users', label: 'Pessoas' },
  { value: 'pi-shield', label: 'Segurança' },
  { value: 'pi-file', label: 'Arquivo' },
  { value: 'pi-chart-bar', label: 'Gráfico' },
]
// o servidor reserva estes endereços (a Base usa /docs/search e /docs/assets)
const RESERVED = ['search', 'assets', 'collections', 'shortcuts']

const form = reactive({ name: '', slug: '', description: '', icon: 'pi-book' })
const slugTouched = ref(false)
const errors = reactive<Record<string, string>>({})
const general = ref('')
const busy = ref(false)
const confirmingDelete = ref(false)
const editing = () => !!props.collection

watch(
  () => props.visible,
  (open) => {
    if (!open) return
    Object.keys(errors).forEach((k) => delete errors[k])
    general.value = ''
    confirmingDelete.value = false
    slugTouched.value = false
    const c = props.collection
    Object.assign(form, c ? { name: c.name, slug: c.slug, description: c.description, icon: c.icon } : { name: '', slug: '', description: '', icon: 'pi-book' })
  },
)

watch(() => form.name, (name) => {
  if (!editing() && !slugTouched.value) form.slug = slugify(name).slice(0, 60)
})

function validate(): boolean {
  Object.keys(errors).forEach((k) => delete errors[k])
  if (!form.name.trim()) errors.name = 'Dê um nome à documentação.'
  else if (form.name.trim().length > 80) errors.name = 'O nome tem no máximo 80 caracteres.'
  if (!editing()) {
    if (!/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(form.slug) || form.slug.length > 60) errors.slug = 'Use só letras minúsculas, números e hífen (até 60 caracteres).'
    else if (RESERVED.includes(form.slug)) errors.slug = 'Este endereço é reservado. Escolha outro.'
  }
  if (form.description.trim().length > 200) errors.description = 'A descrição tem no máximo 200 caracteres.'
  return Object.keys(errors).length === 0
}

// a API só apaga documentação sem páginas: quando recusa, a mensagem dela aparece aqui
async function confirmDelete() {
  const c = props.collection
  if (!c) return
  busy.value = true
  general.value = ''
  try {
    await deleteCollection(c.slug)
    emit('deleted', c.name)
    emit('update:visible', false)
  } catch (e) {
    general.value = e instanceof ApiError ? e.message : 'Não foi possível apagar agora. Tente de novo.'
  } finally {
    busy.value = false
  }
}

async function submit() {
  general.value = ''
  if (!validate()) return
  busy.value = true
  const body: KnowledgeBaseCollectionInput = { slug: form.slug, name: form.name.trim(), description: form.description.trim(), icon: form.icon }
  try {
    if (editing()) await updateCollection(props.collection!.slug, body)
    else await createCollection(body)
    emit('saved', body, !editing())
    emit('update:visible', false)
  } catch (e) {
    if (e instanceof ApiError) {
      const fields = e.errors as Record<string, string[]>
      for (const key of ['name', 'slug', 'description', 'icon']) if (fields[key]?.[0]) errors[key] = fields[key][0]
      if (!Object.keys(errors).length) general.value = e.message
    } else {
      general.value = 'Não foi possível salvar agora. Tente de novo.'
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog
    append-to="self"
    :visible="visible"
    modal
    :header="editing() ? 'Editar documentação' : 'Novo documento'"
    :style="{ width: 'min(520px, 94vw)' }"
    @update:visible="emit('update:visible', $event)"
  >
    <div v-if="confirmingDelete">
      <p class="docs-kb-dialog__lead">“{{ collection?.name }}” e o endereço /docs/{{ collection?.slug }} deixam de existir. Só é possível apagar uma documentação sem páginas.</p>
      <p v-if="general" class="docs-kb-dialog__error" role="alert">{{ general }}</p>
      <div class="docs-kb-dialog__actions">
        <button type="button" class="docs-kb-btn" autofocus @click="confirmingDelete = false; general = ''">Voltar</button>
        <button type="button" class="docs-kb-btn docs-kb-btn--danger" :disabled="busy" @click="confirmDelete">{{ busy ? 'Apagando…' : 'Apagar documentação' }}</button>
      </div>
    </div>

    <form v-else @submit.prevent="submit">
      <label class="docs-kb-field" for="docs-kb-col-name">Nome</label>
      <input id="docs-kb-col-name" v-model="form.name" class="docs-kb-input" type="text" maxlength="80" placeholder="Ex.: Formulários" autofocus :aria-invalid="!!errors.name" />
      <p v-if="errors.name" class="docs-kb-dialog__error" role="alert">{{ errors.name }}</p>

      <label v-if="!editing()" class="docs-kb-field" for="docs-kb-col-slug">Endereço</label>
      <div v-if="!editing()" class="docs-kb-slug">
        <span aria-hidden="true">/docs/</span>
        <input id="docs-kb-col-slug" v-model="form.slug" class="docs-kb-input" type="text" maxlength="60" :aria-invalid="!!errors.slug" @input="slugTouched = true" />
      </div>
      <p v-if="errors.slug" class="docs-kb-dialog__error" role="alert">{{ errors.slug }}</p>
      <p v-else-if="!editing()" class="docs-kb-hint">Gerado do nome. Depois de criado, o endereço não muda.</p>

      <label class="docs-kb-field" for="docs-kb-col-desc">Descrição curta</label>
      <textarea id="docs-kb-col-desc" v-model="form.description" class="docs-kb-input" rows="2" maxlength="200" placeholder="Uma frase que aparece no cartão da página inicial" :aria-invalid="!!errors.description" />
      <p v-if="errors.description" class="docs-kb-dialog__error" role="alert">{{ errors.description }}</p>

      <fieldset class="docs-kb-icons">
        <legend class="docs-kb-field">Ícone</legend>
        <label v-for="icon in ICONS" :key="icon.value" class="docs-kb-icons__item" :class="{ 'is-on': form.icon === icon.value }" :title="icon.label">
          <input v-model="form.icon" type="radio" name="docs-kb-col-icon" :value="icon.value" />
          <i :class="['pi', icon.value]" aria-hidden="true" />
          <span class="docs-kb-visually-hidden">{{ icon.label }}</span>
        </label>
      </fieldset>
      <p v-if="errors.icon" class="docs-kb-dialog__error" role="alert">{{ errors.icon }}</p>

      <p v-if="general" class="docs-kb-dialog__error" role="alert">{{ general }}</p>
      <div class="docs-kb-dialog__actions" :class="{ 'docs-kb-dialog__actions--split': editing() }">
        <button v-if="editing()" type="button" class="docs-kb-btn docs-kb-btn--danger" @click="confirmingDelete = true">
          <i class="pi pi-trash" aria-hidden="true" /> Apagar documentação
        </button>
        <button type="button" class="docs-kb-btn docs-kb-dialog__cancel" @click="emit('update:visible', false)">Cancelar</button>
        <button type="submit" class="docs-kb-btn docs-kb-btn--primary" :disabled="busy">{{ busy ? 'Salvando…' : editing() ? 'Salvar' : 'Criar documento' }}</button>
      </div>
    </form>
  </Dialog>
</template>
