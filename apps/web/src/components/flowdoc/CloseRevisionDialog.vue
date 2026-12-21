<script setup lang="ts">
/**
 * Diálogo "Fechar revisão e pedir aprovação".
 * Exige título curto e revisor diferente do autor logado; lista bloqueios com link para corrigir
 * e permite continuar quando há apenas avisos.
 */
import { computed, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import { useSession } from '@/stores/session'
import { usePeople } from './usePeople'
import PersonPicker, { type PickedPerson } from './PersonPicker.vue'
import { findingText } from './docFindings'
import type { DocAccess, DocValidation, Finding } from './types'

const props = defineProps<{
  visible: boolean
  validation: DocValidation | null
  access: DocAccess | null
  busy?: boolean
  error?: string | null
}>()

const emit = defineEmits<{
  'update:visible': [v: boolean]
  submit: [payload: { title: string; reviewer: { type: 'user' | 'group'; id: string } }]
  fix: [finding: Finding]
}>()

const session = useSession()
// O diálogo é montado junto da tela para todo mundo, mas /directory/people é só de quem edita: carregar ao ABRIR (só quem
// pode fechar revisão chega aqui). No setup, todo leitor comum levava um 403 no console.
const { people, load: loadPeople } = usePeople()

const title = ref('')
const reviewerValue = ref('')
/** Quem foi achado pela busca e não está na lista (que traz só as 20 primeiras pessoas do diretório). */
const found = ref<PickedPerson | null>(null)

const meId = computed(() => session.me?.id ?? '')
const searchExclude = computed(() => [`user:${meId.value}`])
const blockers = computed(() => props.validation?.blockers ?? [])
const warnings = computed(() => props.validation?.warnings ?? [])
const blocked = computed(() => blockers.value.length > 0)

interface ReviewerOption {
  value: string
  type: 'user' | 'group'
  id: string
  label: string
  disabled: boolean
}

const reviewerOptions = computed<ReviewerOption[]>(() => {
  const seen = new Set<string>()
  const opts: ReviewerOption[] = []

  for (const r of props.access?.reviewers ?? []) {
    const key = `${r.type}:${r.id}`
    if (seen.has(key)) continue
    seen.add(key)
    const isSelf = r.type === 'user' && r.id === meId.value
    opts.push({
      value: key,
      type: r.type,
      id: r.id,
      label: isSelf
        ? `${r.name} (você é o autor — não pode aprovar)`
        : `${r.name} (${r.type === 'group' ? 'grupo designado' : 'revisor designado'})`,
      disabled: isSelf,
    })
  }

  if (found.value) {
    const type = found.value.type ?? 'user'
    const key = `${type}:${found.value.id}`
    if (!seen.has(key)) {
      seen.add(key)
      opts.push({ value: key, type, id: found.value.id, label: type === 'group' ? `${found.value.name} (grupo)` : found.value.name, disabled: false })
    }
  }

  for (const p of people.value ?? []) {
    const key = `user:${p.id}`
    if (seen.has(key)) continue
    seen.add(key)
    const isSelf = p.id === meId.value
    opts.push({
      value: key,
      type: 'user',
      id: p.id,
      label: isSelf ? `${p.name} (você é o autor)` : p.name,
      disabled: isSelf,
    })
  }

  const groups = session.meta?.groups?.map((g) => ({ id: g.key, name: g.name })) ?? []
  for (const g of groups) {
    const key = `group:${g.id}`
    if (seen.has(key)) continue
    seen.add(key)
    opts.push({ value: key, type: 'group', id: g.id, label: `${g.name} (grupo)`, disabled: false })
  }

  return opts
})

function onFound(p: PickedPerson | null) {
  if (!p) return
  found.value = p
  reviewerValue.value = `${p.type ?? 'user'}:${p.id}`
}

watch(() => props.visible, (open) => {
  if (!open) return
  void loadPeople()
  title.value = ''
  found.value = null
  const firstValid = reviewerOptions.value.find((o) => !o.disabled)
  reviewerValue.value = firstValid?.value ?? ''
}, { immediate: true })

const canSubmit = computed(() => !blocked.value && !props.busy && title.value.trim().length >= 3 && !!reviewerValue.value)

const disabledReason = computed(() => {
  if (blocked.value) return blockers.value.length === 1 ? 'Corrija o bloqueio antes de pedir aprovação.' : `Corrija os ${blockers.value.length} bloqueios antes de pedir aprovação.`
  if (title.value.trim().length < 3) return 'Informe um título curto (mínimo 3 caracteres) explicando o que mudou.'
  if (!reviewerValue.value) return 'Escolha um revisor diferente de você.'
  return null
})

function onSubmit() {
  if (!canSubmit.value) return
  const [type, ...rest] = reviewerValue.value.split(':')
  const id = rest.join(':')
  if ((type !== 'user' && type !== 'group') || !id) return
  emit('submit', { title: title.value.trim(), reviewer: { type, id } })
}
</script>

<template>
  <Dialog
    :visible="visible"
    modal
    header="Fechar revisão e pedir aprovação"
    :style="{ width: 'min(580px, 96vw)' }"
    @update:visible="(v: boolean) => emit('update:visible', v)"
  >
    <p class="tm-muted" style="margin:0 0 12px;font-size:12.5px;line-height:1.5">
      A revisão é um <b>retrato fechado</b> do diagrama e dos textos agora. Você continua podendo editar o rascunho enquanto ela aguarda decisão.
    </p>

    <div v-if="error" class="tm-note err" role="alert" style="margin:0 0 12px">
      <i class="pi pi-exclamation-triangle" aria-hidden="true" />
      <span>{{ error }}</span>
    </div>

    <div class="tm-field">
      <label for="rv-title">O que mudou nesta revisão? <span class="tm-req">*</span></label>
      <input
        id="rv-title"
        v-model="title"
        maxlength="120"
        placeholder="Ex.: Inclui alçada de aprovação por valor e conferência da nota"
      />
      <div class="tm-hint counter">
        <span>Título curto que aparece na lista de revisões.</span>
        <span>{{ title.length }} / 120</span>
      </div>
    </div>

    <div class="tm-field">
      <label for="rv-reviewer">Revisor <span class="tm-req">*</span></label>
      <select id="rv-reviewer" v-model="reviewerValue">
        <option value="">Escolher revisor…</option>
        <option v-for="o in reviewerOptions" :key="o.value" :value="o.value" :disabled="o.disabled">
          {{ o.label }}
        </option>
      </select>
      <div class="tm-hint">Você não pode escolher a si mesmo. Quem aprova é sempre outra pessoa.</div>
    </div>

    <div class="tm-field rv-found">
      <label for="rv-found">Não está na lista? Busque pelo nome</label>
      <PersonPicker
        input-id="rv-found"
        :model-value="null"
        groups
        :exclude="searchExclude"
        placeholder="Buscar pessoa ou grupo…"
        @update:model-value="onFound"
      />
    </div>

    <div class="rv-val" :class="blocked ? 'bad' : 'ok'">
      <div class="rv-val-h">
        <i class="pi" :class="blocked ? 'pi-ban' : 'pi-check-circle'" aria-hidden="true" />
        {{ blocked ? (blockers.length === 1 ? '1 bloqueio impede o pedido' : `${blockers.length} bloqueios impedem o pedido`) : 'Sem bloqueios. Pode pedir a aprovação.' }}
      </div>
      <ul v-if="blocked" class="rv-val-list">
        <li v-for="(b, idx) in blockers" :key="`${b.code}-${idx}`">
          <span>{{ findingText(b) }}</span>
          <button type="button" class="tm-link-btn" @click="emit('fix', b)">Corrigir</button>
        </li>
      </ul>
      <div v-if="warnings.length" class="rv-val-w">
        <i class="pi pi-exclamation-triangle" aria-hidden="true" />
        {{ warnings.length === 1 ? '1 aviso que não bloqueia:' : `${warnings.length} avisos que não bloqueiam:` }}
        <ul>
          <li v-for="(w, idx) in warnings" :key="`${w.code}-${idx}`">{{ findingText(w) }}</li>
        </ul>
      </div>
    </div>

    <p v-if="disabledReason" class="tm-hint" style="margin:10px 0 0">{{ disabledReason }}</p>

    <template #footer>
      <button type="button" class="tm-btn" @click="emit('update:visible', false)">Cancelar</button>
      <button type="button" class="tm-btn primary" :disabled="!canSubmit" @click="onSubmit">
        <i class="pi pi-send" aria-hidden="true" /> Pedir aprovação
      </button>
    </template>
  </Dialog>
</template>

<style scoped>
.tm-field { margin-bottom: 12px; }
.tm-field label { display: block; font-size: 12px; font-weight: 650; color: #344659; margin-bottom: 4px; }
.tm-field input, .tm-field select { width: 100%; box-sizing: border-box; font: inherit; font-size: 13px; padding: 7px 10px; border: 1px solid #c4d1dc; border-radius: 7px; }
.tm-hint.counter { display: flex; justify-content: space-between; }
/* A busca fica perto do fim do modal, que rola por dentro: uma lista flutuante era cortada na base. Enquanto aberta, ela
   ocupa espaço no fluxo do diálogo (empurra o quadro de validação para baixo) e nada fica escondido. */
.rv-found :deep(.pp-list) { position: static; margin-top: 6px; max-height: 200px; box-shadow: none; }
.rv-val { padding: 11px 12px; border-radius: 8px; font-size: 12.5px; }
.rv-val.bad { background: #fdecec; border: 1px solid #f2c6c6; color: #7a2626; }
.rv-val.ok { background: #edf8f2; border: 1px solid #bfe6d0; color: #1b6b47; }
.rv-val-h { display: flex; align-items: center; gap: 7px; font-weight: 700; }
.rv-val-list { margin: 8px 0 0; padding-left: 18px; display: grid; gap: 5px; }
.rv-val-list li { display: flex; justify-content: space-between; gap: 8px; align-items: baseline; }
.rv-val-w { margin-top: 8px; padding-top: 8px; border-top: 1px dashed rgba(0, 0, 0, .12); color: #6b4512; font-size: 12px; }
.rv-val-w ul { margin: 4px 0 0; padding-left: 18px; }
</style>
