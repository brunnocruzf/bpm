<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ApiError } from '@/api/http'
import { flowDocApi } from '@/api/flowDoc'
import { useSession } from '@/stores/session'
import { useNotify } from '@/composables/notify'
import IconPicker from '@/components/flowIcon/IconPicker.vue'
import PersonPicker, { type PickedPerson } from './PersonPicker.vue'
import { ITEM_LIMITS } from './docLimits'

/**
 * Corpo do diálogo "Nova documentação de processo" (N37). Vive dentro do NewFlowDialog quando o tipo é Documentação:
 * sem agente de IA e sem "Etapa 1 + Formulário da Etapa 1". Cria e abre /doc-flows/:flowKey.
 */
const emit = defineEmits<{ cancel: []; created: [key: string] }>()
const props = defineProps<{ area?: string | null }>()
const router = useRouter()
const session = useSession()
const notify = useNotify()

const name = ref('')
const icon = ref<string | null>(null)
const category = ref('')
const owner = ref<PickedPerson | null>(null)
const summary = ref('')
const key = ref('')
const keyTouched = ref(false)
const saving = ref(false)
const errors = ref<Record<string, string[]>>({})
const keyInput = ref<HTMLInputElement | null>(null)

const categories = computed(() => session.meta?.categories ?? [])
const defaultCategory = () => (props.area && categories.value.includes(props.area) ? props.area : categories.value.find((c) => c !== 'Outros') ?? 'Outros')
const suggestedKey = computed(() => name.value.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 48))
watch(suggestedKey, (v) => { if (!keyTouched.value) key.value = v })
onMounted(() => { category.value = defaultCategory() })

/** Editar a chave tira o aviso de chave repetida: ele falava da chave anterior. */
function onKeyInput() {
  keyTouched.value = true
  if (errors.value.key) {
    const { key: _repetida, ...resto } = errors.value
    errors.value = resto
  }
}

async function create() {
  saving.value = true
  errors.value = {}
  try {
    const doc = await flowDocApi.create({
      name: name.value.trim(), area: category.value, icon: icon.value, summary: summary.value.trim() || null,
      ownerId: owner.value?.id ?? null, key: keyTouched.value ? key.value : null,
    })
    notify.success('Documentação criada. Comece pelo objetivo, escopo e dono; o diagrama pode vir depois.')
    emit('created', doc.key)
    void router.push({ name: 'doc-flow', params: { flowKey: doc.key } })
  } catch (e) {
    if (e instanceof ApiError && e.code === 'duplicate_key') {
      // O servidor responde 409 com a mensagem em `detail` e SEM o mapa `errors`: a mensagem vai para o campo da chave
      // (sem isto o diálogo ficava parado, sem dizer nada) e o foco vai para lá.
      errors.value = { key: [e.message] }
      await nextTick()
      keyInput.value?.focus()
    } else if (e instanceof ApiError && e.status === 422) errors.value = e.errors
    else notify.error(e)
  } finally { saving.value = false }
}
</script>

<template>
  <div data-new-doc>
    <p class="tm-muted" style="margin:0 0 16px;font-size:12px">Registre o desenho e a descrição oficial de um processo de trabalho. Não gera solicitações nem tarefas.</p>
    <form @submit.prevent="create">
      <div class="tm-field">
        <label for="nd-name">Nome <span class="tm-req">*</span></label>
        <input id="nd-name" v-model="name" required :maxlength="ITEM_LIMITS.name" placeholder="Ex.: Solicitação de compra de materiais" autofocus />
        <div v-if="errors.name" class="tm-hint" style="color:var(--red)">{{ errors.name[0] }}</div>
      </div>
      <IconPicker v-model="icon" variant="create" />
      <div class="tm-field">
        <label for="nd-cat">Área</label>
        <select id="nd-cat" v-model="category"><option v-for="c in categories" :key="c">{{ c }}</option></select>
        <div class="tm-hint">A área serve só para organizar e filtrar o catálogo; ela não concede nem restringe acesso.</div>
      </div>
      <div class="tm-field">
        <label for="nd-owner">Dono do processo</label>
        <PersonPicker v-model="owner" input-id="nd-owner" placeholder="Buscar pessoa pelo nome (ou definir depois)" />
        <div class="tm-hint">Opcional agora; é obrigatório para fechar a primeira revisão.</div>
      </div>
      <div class="tm-field">
        <label for="nd-summary">Resumo</label>
        <textarea id="nd-summary" v-model="summary" :maxlength="ITEM_LIMITS.summary" placeholder="Aparece no cartão do catálogo. (opcional)" />
      </div>
      <div class="tm-field">
        <label for="nd-key">Chave técnica</label>
        <input
          id="nd-key"
          ref="keyInput"
          v-model="key"
          maxlength="64"
          pattern="[a-z][a-z0-9_]{2,63}"
          :aria-invalid="errors.key ? 'true' : undefined"
          :aria-describedby="errors.key ? 'nd-key-err' : undefined"
          @input="onKeyInput"
        />
        <div class="tm-hint">Identificador do documento. Sugerida a partir do nome.</div>
        <div v-if="errors.key" id="nd-key-err" class="tm-hint" style="color:var(--red)" role="alert">{{ errors.key[0] }}</div>
      </div>
      <div class="tm-note" style="margin-top:4px"><i class="pi pi-info-circle" aria-hidden="true" /><span>Este item é só para <b>desenho e documentação</b>. Ele não recebe solicitações, não gera tarefas e não é executado pelo sistema.</span></div>
      <div class="tm-actions" style="justify-content:flex-end;margin-top:18px">
        <button type="button" class="tm-btn" @click="emit('cancel')">Cancelar</button>
        <button type="submit" class="tm-btn primary" :disabled="saving || name.trim().length < 3"><i class="pi pi-plus" aria-hidden="true" /> Criar documentação</button>
      </div>
    </form>
  </div>
</template>
