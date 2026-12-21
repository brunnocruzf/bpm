<script setup lang="ts">
/**
 * Painel "Documentação do fluxo" (lateral direita sem elemento selecionado).
 * Nome e área salvam na hora via PATCH /doc-flows/{key} (fora do rascunho e do Histórico).
 * Campos do perfil salvam no rascunho via onPatchProfile.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useSession } from '@/stores/session'
import { fmtDateOnly } from '@/composables/format'
import { focusDocField, type DocFocusAttempt, type DocFocusRequest } from './docFocus'
import PersonPicker, { type PickedPerson } from './PersonPicker.vue'
import { PROFILE_LIMITS as L } from './docLimits'
import { safeHttpUrl } from './docLinks'
import { useDocLinkOptions, withCurrent } from './useDocLinkOptions'
import type { DocItem, DocLink, DocMapping, DocProfile, DocValidation, LinkKind } from './types'

const props = defineProps<{
  item: DocItem
  profile: DocProfile
  validation: DocValidation | null
  editable: boolean
  isCurrentView: boolean
  elementCount: number
  activityCounts: { done: number; total: number }
  focusField?: DocFocusRequest | null
  embedded?: boolean
}>()

const emit = defineEmits<{
  patchMeta: [body: { name?: string; area?: string; summary?: string | null }]
  patchProfile: [patch: Partial<DocProfile>]
  changeOwner: [ownerId: string | null]
  openElements: []
  openValidation: []
  openSheet: []
  /** O pedido de foco foi atendido (ou não deu para atender): quem o fez deve zerá-lo, para valer uma vez só. */
  focusDone: []
}>()

const session = useSession()
const { documents, executables, load: loadLinkOptions } = useDocLinkOptions()
onMounted(() => void loadLinkOptions())

const areas = computed(() => {
  const list = session.meta?.categories ?? []
  return list.includes(props.item.area) ? list : [props.item.area, ...list]
})
/** Áreas que ainda cabem em "Áreas envolvidas": o servidor só aceita nomes do catálogo. */
const involvedChoices = computed(() => (session.meta?.categories ?? []).filter((a) => !props.profile.involvedAreas.includes(a)))

/** Dono: troca aqui ou em Controle de acesso (PUT /access), só pelo dono atual ou administrador. */
const canChangeOwner = computed(() => props.editable && props.item.permissions.canManageAccess)
/** Edita sem poder definir o dono: o bloco de leitura do Dono vira alvo do foco (não há campo nem botão Trocar). */
const ownerReadFocus = computed(() => props.editable && !canChangeOwner.value)
/** ...e, sem dono, a dica diz a quem pedir. */
const ownerAskAdmin = computed(() => ownerReadFocus.value && !props.item.owner)
const ownerPicked = computed<PickedPerson | null>(() => props.item.owner ? { id: props.item.owner.id, name: props.item.owner.name } : null)

const documentOptions = computed(() => documents.value.filter((d) => d.key !== props.item.key))
const executableOptions = computed(() => withCurrent(executables.value, props.profile.executableKey))
/** Em leitura mostra o NOME do fluxo executável (a chave só aparece se o fluxo não está na lista). */
const executableLabel = computed(() => executableOptions.value.find((o) => o.key === props.profile.executableKey)?.label ?? 'Nenhum')

// Campos imediatos (PATCH /doc-flows/{key})
const nameLocal = ref(props.item.name)
const areaLocal = ref(props.item.area)
const summaryLocal = ref(props.item.summary ?? '')
watch(() => props.item.name, (v) => { nameLocal.value = v })
watch(() => props.item.area, (v) => { areaLocal.value = v })
watch(() => props.item.summary, (v) => { summaryLocal.value = v ?? '' })

function saveName() {
  const trimmed = nameLocal.value.trim()
  if (trimmed.length >= 3 && trimmed !== props.item.name) emit('patchMeta', { name: trimmed })
}
function saveArea() {
  if (areaLocal.value && areaLocal.value !== props.item.area) emit('patchMeta', { area: areaLocal.value })
}
function saveSummary() {
  const next = summaryLocal.value.trim() || null
  if (next !== (props.item.summary ?? null)) emit('patchMeta', { summary: next })
}

// Estado de leitura e prontidão
/**
 * Só o rascunho tem validação. Leitor comum, visão Vigente e retratos chegam com `validation` nula, e nula NÃO é "zero
 * pendências": sem validação não há "preparo para fechar revisão" (cartão) e o que é obrigatório para fechar revisão
 * não se aplica a quem só lê (sem asterisco, sem tag, campo vazio vira "—").
 */
const hasValidation = computed(() => props.validation !== null)
const showRequired = computed(() => props.editable || hasValidation.value)
const blockersCount = computed(() => props.validation?.blockers.length ?? 0)
const warningsCount = computed(() => props.validation?.warnings.length ?? 0)
const procDone = computed(() => {
  let n = 0
  if (props.item.name.trim()) n += 1
  if (props.item.area.trim()) n += 1
  if (props.profile.objective.trim()) n += 1
  if (props.profile.scope.trim()) n += 1
  if (props.item.owner) n += 1
  return n
})
const progressPct = computed(() => {
  const done = procDone.value + props.activityCounts.done
  const total = Math.max(1, 5 + props.activityCounts.total)
  return Math.round((done / total) * 100)
})
const missingCore = computed(() => {
  const out: string[] = []
  if (!props.profile.objective.trim()) out.push('Objetivo')
  if (!props.profile.scope.trim()) out.push('Escopo')
  if (!props.item.owner) out.push('Dono')
  return out
})

// Chips helpers
const tagDraft = ref('')
const systemDraft = ref('')

/** O servidor recusa o rascunho inteiro (422) acima destes limites, então a tela para antes. */
const CHIP_MAX = { tags: L.tags, systems: L.systems } as const
const chipFull = (field: 'tags' | 'systems') => props.profile[field].length >= CHIP_MAX[field]

function addChip(field: 'tags' | 'systems') {
  const draft = field === 'tags' ? tagDraft : systemDraft
  const val = draft.value.trim()
  if (!val) return
  const current = props.profile[field] ?? []
  if (!current.includes(val) && current.length < CHIP_MAX[field]) emit('patchProfile', { [field]: [...current, val] })
  draft.value = ''
}
function removeChip(field: 'tags' | 'involvedAreas' | 'systems', val: string) {
  emit('patchProfile', { [field]: (props.profile[field] ?? []).filter((x) => x !== val) })
}
function addArea(event: Event) {
  const select = event.target as HTMLSelectElement
  const name = select.value
  select.value = ''
  const current = props.profile.involvedAreas ?? []
  if (name && !current.includes(name) && current.length < L.areas) emit('patchProfile', { involvedAreas: [...current, name] })
}

// Riscos e Glossário
const risksFull = computed(() => props.profile.risks.length >= L.risks)
const glossaryFull = computed(() => props.profile.glossary.length >= L.glossary)
function addRisk() {
  if (risksFull.value) return
  emit('patchProfile', { risks: [...props.profile.risks, { risk: '', control: '' }] })
}
function updateRisk(idx: number, key: 'risk' | 'control', val: string) {
  const next = props.profile.risks.map((r, i) => (i === idx ? { ...r, [key]: val } : r))
  emit('patchProfile', { risks: next })
}
function removeRisk(idx: number) {
  emit('patchProfile', { risks: props.profile.risks.filter((_, i) => i !== idx) })
}

function addGlossary() {
  if (glossaryFull.value) return
  emit('patchProfile', { glossary: [...props.profile.glossary, { term: '', definition: '' }] })
}
function updateGlossary(idx: number, key: 'term' | 'definition', val: string) {
  const next = props.profile.glossary.map((g, i) => (i === idx ? { ...g, [key]: val } : g))
  emit('patchProfile', { glossary: next })
}
function removeGlossary(idx: number) {
  emit('patchProfile', { glossary: props.profile.glossary.filter((_, i) => i !== idx) })
}

// Links relacionados
const addingLink = ref<LinkKind | null>(null)
const linkTitle = ref('')
const linkRef = ref('')

function startAddLink(kind: LinkKind) {
  addingLink.value = kind
  linkTitle.value = ''
  linkRef.value = ''
}
/** Documento: a chave tem de existir (select). Link: só http e https. Base de conhecimento: referência livre e opcional. */
const linkValid = computed(() => {
  if (!addingLink.value || !linkTitle.value.trim()) return false
  if (addingLink.value === 'link') return !!safeHttpUrl(linkRef.value)
  if (addingLink.value === 'document') return !!linkRef.value
  return true
})
const linkRefInvalid = computed(() => addingLink.value === 'link' && !!linkRef.value.trim() && !safeHttpUrl(linkRef.value))
const relatedFull = computed(() => props.profile.related.length >= L.links)
watch(linkRef, (key) => {
  if (addingLink.value === 'document' && key && !linkTitle.value.trim()) linkTitle.value = documentOptions.value.find((d) => d.key === key)?.label ?? ''
})
function confirmAddLink() {
  if (!linkValid.value || !addingLink.value || relatedFull.value) return
  const ref = addingLink.value === 'link' ? (safeHttpUrl(linkRef.value) ?? '') : linkRef.value.trim()
  const next: DocLink = { title: linkTitle.value.trim(), kind: addingLink.value, ref }
  emit('patchProfile', { related: [...props.profile.related, next] })
  addingLink.value = null
}
function removeLink(idx: number) {
  emit('patchProfile', { related: props.profile.related.filter((_, i) => i !== idx) })
}

const linkIcon = (k: LinkKind) => (k === 'document' ? 'pi-file' : k === 'knowledge' ? 'pi-book' : 'pi-link')
const linkLabel = (k: LinkKind) => (k === 'document' ? 'Documento' : k === 'knowledge' ? 'Base de conhecimento' : 'Link')

// Foco pedido pela faixa de resumo ("Editar", "Falta preencher", lápis) ou pelo "Corrigir" da aba Validação.
// O painel pode montar DEPOIS do pedido (outra aba, dock recolhido, elemento selecionado) e os campos podem surgir um
// instante depois (troca de Visualizar para Editar): por isso o pedido é atendido na montagem e a cada novo pedido, com
// tentativas curtas. Vale uma vez: ao terminar o pai o zera, e voltar à aba Fluxo mais tarde não rouba o foco.
let focusing: DocFocusAttempt | null = null
function serveFocusRequest() {
  const field = props.focusField?.field
  if (!field) return
  focusing?.cancel()
  focusing = focusDocField(field, { onDone: () => { focusing = null; emit('focusDone') } })
}
onMounted(serveFocusRequest)
watch(() => props.focusField?.n, serveFocusRequest)
onBeforeUnmount(() => {
  // o painel saiu antes de atender: o pedido não pode ficar guardado para roubar o foco numa montagem futura
  if (!focusing) return
  focusing.cancel()
  focusing = null
  emit('focusDone')
})
</script>

<template>
  <component
    :is="embedded ? 'div' : 'aside'"
    :class="embedded ? 'dx-panel-slot' : 'dg-inspector dx-side'"
    :aria-label="embedded ? undefined : 'Documentação do fluxo'"
  >
    <div class="dx-sidehead">
      <div class="ins-kind">
        <span class="ins-chip doc"><i class="pi pi-file-edit" aria-hidden="true" /> Documentação do fluxo</span>
        <button type="button" class="tm-btn small" @click="emit('openSheet')">
          <i class="pi pi-id-card" aria-hidden="true" /> Ficha
        </button>
      </div>
      <h3 class="ins-title">{{ item.name }}</h3>

      <div v-if="hasValidation" class="dx-prog" role="group" aria-label="Preparo para fechar revisão">
        <div class="dx-prog-top">
          <span>Para fechar revisão</span>
          <button type="button" class="dx-prog-link" :class="blockersCount ? 'bad' : 'good'" @click="emit('openValidation')">
            {{ blockersCount ? `${blockersCount} ${blockersCount === 1 ? 'bloqueio' : 'bloqueios'}` : 'Pronto' }}
          </button>
        </div>
        <div class="dx-bar"><i :style="{ width: `${progressPct}%` }" /></div>
        <div class="dx-prog-nums">
          <span>Processo <b>{{ procDone }}/5</b></span>
          <span>Atividades <b>{{ activityCounts.done }}/{{ activityCounts.total }}</b></span>
          <span>Avisos <b>{{ warningsCount }}</b></span>
        </div>
      </div>

      <div v-if="!editable" class="dx-roflag">
        <i class="pi pi-lock" aria-hidden="true" />
        {{ isCurrentView ? 'Revisão vigente · somente leitura' : 'Somente leitura' }}
      </div>
    </div>

    <div class="ins-body dx-sections">
      <div v-if="missingCore.length && editable" class="dx-callout" role="status">
        <i class="pi pi-flag" aria-hidden="true" />
        <div>
          <b>Para fechar a revisão faltam: {{ missingCore.join(' · ') }}.</b>
          <span>Preencha os campos obrigatórios destacados; o diagrama pode evoluir em paralelo.</span>
        </div>
      </div>

      <!-- 1. Identificação -->
      <details class="dx-sec" open>
        <summary>
          <span :class="item.name && item.area ? 'dx-ok' : 'dx-ko'">
            <i class="pi" :class="item.name && item.area ? 'pi-check-circle' : 'pi-exclamation-circle'" aria-hidden="true" />
          </span>
          <span>Identificação</span>
          <i class="pi pi-chevron-down chev" aria-hidden="true" />
        </summary>
        <div class="dx-sec-body">
          <div class="tm-field">
            <label for="doc-fld-name">Nome <span v-if="showRequired" class="tm-req">*</span></label>
            <input
              v-if="editable"
              id="doc-fld-name"
              v-model="nameLocal"
              maxlength="90"
              @blur="saveName"
              @keydown.enter="saveName"
            />
            <div v-else class="dx-ro-val">{{ item.name }}</div>
            <div v-if="editable" class="tm-hint">
              Nome e área mudam no catálogo na hora, como no fluxo executável. Não entram no rascunho nem no Histórico.
            </div>
          </div>

          <div class="tm-field">
            <label for="doc-fld-area">Área <span v-if="showRequired" class="tm-req">*</span></label>
            <select v-if="editable" id="doc-fld-area" v-model="areaLocal" @change="saveArea">
              <option v-for="a in areas" :key="a" :value="a">{{ a }}</option>
            </select>
            <div v-else class="dx-ro-val">{{ item.area }}</div>
            <div class="tm-hint">A área organiza e filtra; não concede acesso.</div>
          </div>

          <div class="tm-field">
            <label for="doc-fld-code">Código do documento</label>
            <input
              v-if="editable"
              id="doc-fld-code"
              :value="profile.code ?? ''"
              maxlength="40"
              placeholder="Ex.: POP-COM-001"
              @change="emit('patchProfile', { code: ($event.target as HTMLInputElement).value.trim() || null })"
            />
            <div v-else class="dx-ro-val">{{ profile.code || '—' }}</div>
          </div>

          <div class="tm-field">
            <label for="doc-fld-mapping">Situação do mapeamento</label>
            <select
              v-if="editable"
              id="doc-fld-mapping"
              :value="profile.mapping ?? ''"
              @change="emit('patchProfile', { mapping: (($event.target as HTMLSelectElement).value || null) as DocMapping | null })"
            >
              <option value="">Não informado</option>
              <option value="as-is">Como é hoje (as-is)</option>
              <option value="to-be">Como deve ser (to-be)</option>
            </select>
            <div v-else class="dx-ro-val">
              {{ profile.mapping === 'as-is' ? 'Como é hoje (as-is)' : profile.mapping === 'to-be' ? 'Como deve ser (to-be)' : '—' }}
            </div>
          </div>

          <div class="tm-field">
            <label for="doc-fld-nextrev">Próxima revisão em</label>
            <input
              v-if="editable"
              id="doc-fld-nextrev"
              type="date"
              :value="profile.nextReviewOn ?? ''"
              @change="emit('patchProfile', { nextReviewOn: ($event.target as HTMLInputElement).value || null })"
            />
            <div v-else class="dx-ro-val">{{ fmtDateOnly(profile.nextReviewOn) }}</div>
            <div class="tm-hint">Sem lembrete automático nesta versão.</div>
          </div>

          <div class="tm-field">
            <label>Etiquetas</label>
            <div v-if="editable" class="dx-chipbox">
              <span v-for="t in profile.tags" :key="t" class="dx-chip">
                {{ t }}
                <button type="button" :aria-label="`Remover etiqueta ${t}`" @click="removeChip('tags', t)">
                  <i class="pi pi-times" aria-hidden="true" />
                </button>
              </span>
              <input
                v-model="tagDraft"
                :maxlength="L.tag"
                :disabled="chipFull('tags')"
                :placeholder="chipFull('tags') ? `Limite de ${L.tags} etiquetas` : 'Adicionar etiqueta e Enter…'"
                aria-label="Adicionar etiqueta"
                @keydown.enter.prevent="addChip('tags')"
              />
            </div>
            <div v-else class="dx-chips">
              <span v-for="t in profile.tags" :key="t" class="dx-chip">{{ t }}</span>
              <span v-if="!profile.tags.length" class="dx-none">—</span>
            </div>
          </div>
        </div>
      </details>

      <!-- 2. Objetivo e escopo -->
      <details class="dx-sec" open>
        <summary>
          <span :class="profile.objective && profile.scope ? 'dx-ok' : 'dx-ko'">
            <i class="pi" :class="profile.objective && profile.scope ? 'pi-check-circle' : 'pi-exclamation-circle'" aria-hidden="true" />
          </span>
          <span>Objetivo e escopo</span>
          <i class="pi pi-chevron-down chev" aria-hidden="true" />
        </summary>
        <div class="dx-sec-body">
          <div class="tm-field" :class="{ invalid: editable && !profile.objective.trim() }">
            <label for="doc-fld-objective">
              Objetivo do processo
              <template v-if="showRequired">
                <span class="tm-req">*</span>
                <span class="dx-reqtag">obrigatório para fechar revisão</span>
              </template>
            </label>
            <textarea
              v-if="editable"
              id="doc-fld-objective"
              rows="3"
              maxlength="600"
              :value="profile.objective"
              placeholder="Em 1 a 3 frases, por que este processo existe?"
              @change="emit('patchProfile', { objective: ($event.target as HTMLTextAreaElement).value })"
            />
            <div v-else class="dx-ro-val" :class="{ miss: showRequired && !profile.objective }">
              {{ profile.objective || (showRequired ? 'Não informado (obrigatório para fechar revisão)' : '—') }}
            </div>
            <div v-if="editable" class="tm-hint counter">
              <span>Em 1 a 3 frases.</span>
              <span>{{ profile.objective.length }} / 600</span>
            </div>
          </div>

          <div class="tm-field" :class="{ invalid: editable && !profile.scope.trim() }">
            <label for="doc-fld-scope">
              Escopo
              <template v-if="showRequired">
                <span class="tm-req">*</span>
                <span class="dx-reqtag">obrigatório para fechar revisão</span>
              </template>
            </label>
            <textarea
              v-if="editable"
              id="doc-fld-scope"
              rows="4"
              maxlength="1000"
              :value="profile.scope"
              placeholder="Onde começa, onde termina e o que fica de fora."
              @change="emit('patchProfile', { scope: ($event.target as HTMLTextAreaElement).value })"
            />
            <div v-else class="dx-ro-val" :class="{ miss: showRequired && !profile.scope }">
              {{ profile.scope || (showRequired ? 'Não informado (obrigatório para fechar revisão)' : '—') }}
            </div>
            <div v-if="editable" class="tm-hint counter">
              <span>Onde começa, onde termina e o que fica de fora.</span>
              <span>{{ profile.scope.length }} / 1000</span>
            </div>
          </div>

          <div v-if="editable" class="tm-hint dx-lgpd">
            <i class="pi pi-shield" aria-hidden="true" />
            Descreva papéis e sistemas, não dados pessoais (nomes, CPF, e-mails).
          </div>
        </div>
      </details>

      <!-- 3. Responsáveis -->
      <details class="dx-sec" :open="!item.owner">
        <summary>
          <span :class="item.owner ? 'dx-ok' : 'dx-ko'">
            <i class="pi" :class="item.owner ? 'pi-check-circle' : 'pi-exclamation-circle'" aria-hidden="true" />
          </span>
          <span>Responsáveis</span>
          <i class="pi pi-chevron-down chev" aria-hidden="true" />
        </summary>
        <div class="dx-sec-body">
          <div class="tm-field" :class="{ invalid: editable && !item.owner }">
            <label id="doc-fld-owner-label" for="doc-fld-owner">
              Dono do processo
              <template v-if="showRequired">
                <span class="tm-req">*</span>
                <span class="dx-reqtag">obrigatório para fechar revisão</span>
              </template>
            </label>
            <PersonPicker
              v-if="canChangeOwner"
              input-id="doc-fld-owner"
              :model-value="ownerPicked"
              :clearable="false"
              @update:model-value="(p) => emit('changeOwner', p?.id ?? null)"
            />
            <!-- Quem edita mas não pode definir o dono não tem campo nem botão Trocar: este bloco é o alvo do foco do "Corrigir" e da
                 faixa, com nome (o rótulo) e descrição (a dica) para o leitor de tela ler os dois. -->
            <div
              v-else
              :id="ownerReadFocus ? 'doc-fld-owner-ro' : undefined"
              class="dx-ro-val"
              :class="{ miss: showRequired && !item.owner }"
              :tabindex="ownerReadFocus ? -1 : undefined"
              :role="ownerReadFocus ? 'group' : undefined"
              :aria-labelledby="ownerReadFocus ? 'doc-fld-owner-label' : undefined"
              :aria-describedby="ownerAskAdmin ? 'doc-fld-owner-ask' : undefined"
            >
              {{ item.owner?.name ?? (showRequired ? 'Não definido (obrigatório para fechar revisão)' : '—') }}
            </div>
            <!-- só o dono atual ou um administrador define o dono; sem dono não há dono atual, então quem edita e não é administrador precisa pedir -->
            <div v-if="ownerAskAdmin" id="doc-fld-owner-ask" class="tm-hint">Peça a um administrador para definir.</div>
          </div>

          <div class="tm-field">
            <label>Áreas envolvidas</label>
            <div v-if="editable" class="dx-chipbox">
              <span v-for="a in profile.involvedAreas" :key="a" class="dx-chip">
                {{ a }}
                <button type="button" :aria-label="`Remover área ${a}`" @click="removeChip('involvedAreas', a)">
                  <i class="pi pi-times" aria-hidden="true" />
                </button>
              </span>
              <select
                v-if="involvedChoices.length && profile.involvedAreas.length < L.areas"
                class="dx-chip-select"
                aria-label="Adicionar área envolvida"
                @change="addArea"
              >
                <option value="">Adicionar área…</option>
                <option v-for="a in involvedChoices" :key="a" :value="a">{{ a }}</option>
              </select>
            </div>
            <div v-else class="dx-chips">
              <span v-for="a in profile.involvedAreas" :key="a" class="dx-chip">{{ a }}</span>
              <span v-if="!profile.involvedAreas.length" class="dx-none">—</span>
            </div>
          </div>
        </div>
      </details>

      <!-- 4. Entradas, saídas e sistemas -->
      <details class="dx-sec">
        <summary>
          <span>Entradas, saídas e sistemas</span>
          <i class="pi pi-chevron-down chev" aria-hidden="true" />
        </summary>
        <div class="dx-sec-body">
          <div class="tm-field">
            <label for="doc-fld-trigger">Gatilho e entradas</label>
            <textarea
              v-if="editable"
              id="doc-fld-trigger"
              rows="2"
              :maxlength="L.trigger"
              :value="profile.trigger"
              @change="emit('patchProfile', { trigger: ($event.target as HTMLTextAreaElement).value })"
            />
            <div v-else class="dx-ro-val">{{ profile.trigger || '—' }}</div>
          </div>

          <div class="tm-field">
            <label for="doc-fld-outputs">Saídas e resultados</label>
            <textarea
              v-if="editable"
              id="doc-fld-outputs"
              rows="2"
              :maxlength="L.outputs"
              :value="profile.outputs"
              @change="emit('patchProfile', { outputs: ($event.target as HTMLTextAreaElement).value })"
            />
            <div v-else class="dx-ro-val">{{ profile.outputs || '—' }}</div>
          </div>

          <div class="tm-field">
            <label>Sistemas utilizados</label>
            <div v-if="editable" class="dx-chipbox">
              <span v-for="s in profile.systems" :key="s" class="dx-chip">
                {{ s }}
                <button type="button" :aria-label="`Remover sistema ${s}`" @click="removeChip('systems', s)">
                  <i class="pi pi-times" aria-hidden="true" />
                </button>
              </span>
              <input
                v-model="systemDraft"
                :maxlength="L.system"
                :disabled="chipFull('systems')"
                :placeholder="chipFull('systems') ? `Limite de ${L.systems} sistemas` : 'Adicionar sistema e Enter…'"
                aria-label="Adicionar sistema"
                @keydown.enter.prevent="addChip('systems')"
              />
            </div>
            <div v-else class="dx-chips">
              <span v-for="s in profile.systems" :key="s" class="dx-chip">{{ s }}</span>
              <span v-if="!profile.systems.length" class="dx-none">—</span>
            </div>
          </div>
        </div>
      </details>

      <!-- 5. Regras, indicadores e riscos -->
      <details class="dx-sec">
        <summary>
          <span>Regras, indicadores e riscos</span>
          <i class="pi pi-chevron-down chev" aria-hidden="true" />
        </summary>
        <div class="dx-sec-body">
          <div class="tm-field">
            <label for="doc-fld-rules">Regras de negócio e normas</label>
            <textarea
              v-if="editable"
              id="doc-fld-rules"
              rows="2"
              :maxlength="L.rules"
              :value="profile.rules"
              placeholder="Políticas, POPs, leis aplicáveis."
              @change="emit('patchProfile', { rules: ($event.target as HTMLTextAreaElement).value })"
            />
            <div v-else class="dx-ro-val">{{ profile.rules || '—' }}</div>
          </div>

          <div class="tm-field">
            <label for="doc-fld-kpis">Indicadores e metas</label>
            <textarea
              v-if="editable"
              id="doc-fld-kpis"
              rows="2"
              :maxlength="L.kpis"
              :value="profile.kpis"
              @change="emit('patchProfile', { kpis: ($event.target as HTMLTextAreaElement).value })"
            />
            <div v-else class="dx-ro-val">{{ profile.kpis || '—' }}</div>
          </div>

          <div class="tm-field">
            <label>Riscos e controles gerais</label>
            <template v-if="editable">
              <div class="dx-pairs-ed">
                <div v-for="(r, idx) in profile.risks" :key="idx" class="dx-pr">
                  <input :value="r.risk" :maxlength="L.risk" placeholder="Risco" aria-label="Risco" @change="updateRisk(idx, 'risk', ($event.target as HTMLInputElement).value)" />
                  <input :value="r.control" :maxlength="L.control" placeholder="Controle" aria-label="Controle" @change="updateRisk(idx, 'control', ($event.target as HTMLInputElement).value)" />
                  <button type="button" class="dx-icon-btn" aria-label="Remover risco" @click="removeRisk(idx)">
                    <i class="pi pi-trash" aria-hidden="true" />
                  </button>
                </div>
                <button type="button" class="tm-btn small" :disabled="risksFull" @click="addRisk">
                  <i class="pi pi-plus" aria-hidden="true" /> Adicionar risco
                </button>
              </div>
            </template>
            <ul v-else-if="profile.risks.length" class="dx-pairs-ro">
              <li v-for="(r, idx) in profile.risks" :key="idx"><b>{{ r.risk }}</b><span>{{ r.control }}</span></li>
            </ul>
            <div v-else class="dx-none">—</div>
          </div>

          <div class="tm-field">
            <label>Glossário</label>
            <template v-if="editable">
              <div class="dx-pairs-ed">
                <div v-for="(g, idx) in profile.glossary" :key="idx" class="dx-pr">
                  <input :value="g.term" :maxlength="L.term" placeholder="Termo" aria-label="Termo" @change="updateGlossary(idx, 'term', ($event.target as HTMLInputElement).value)" />
                  <input :value="g.definition" :maxlength="L.definition" placeholder="Definição" aria-label="Definição" @change="updateGlossary(idx, 'definition', ($event.target as HTMLInputElement).value)" />
                  <button type="button" class="dx-icon-btn" aria-label="Remover termo" @click="removeGlossary(idx)">
                    <i class="pi pi-trash" aria-hidden="true" />
                  </button>
                </div>
                <button type="button" class="tm-btn small" :disabled="glossaryFull" @click="addGlossary">
                  <i class="pi pi-plus" aria-hidden="true" /> Adicionar termo
                </button>
              </div>
            </template>
            <ul v-else-if="profile.glossary.length" class="dx-pairs-ro">
              <li v-for="(g, idx) in profile.glossary" :key="idx"><b>{{ g.term }}</b><span>{{ g.definition }}</span></li>
            </ul>
            <div v-else class="dx-none">—</div>
          </div>
        </div>
      </details>

      <!-- 6. Relacionados e cartão -->
      <details class="dx-sec">
        <summary>
          <span>Relacionados e cartão</span>
          <i class="pi pi-chevron-down chev" aria-hidden="true" />
        </summary>
        <div class="dx-sec-body">
          <div class="tm-field">
            <label>Documentos e links</label>
            <ul v-if="profile.related.length" class="dx-links">
              <li v-for="(l, idx) in profile.related" :key="idx">
                <i class="pi" :class="linkIcon(l.kind)" aria-hidden="true" />
                <a v-if="l.kind === 'link' && safeHttpUrl(l.ref)" :href="safeHttpUrl(l.ref)!" target="_blank" rel="noopener noreferrer">{{ l.title }}</a>
                <router-link v-else-if="l.kind === 'document' && l.ref" :to="{ name: 'doc-flow', params: { flowKey: l.ref } }">{{ l.title }}</router-link>
                <span v-else>{{ l.title }}</span>
                <small>{{ linkLabel(l.kind) }}</small>
                <button v-if="editable" type="button" class="dx-icon-btn" aria-label="Remover link" @click="removeLink(idx)">
                  <i class="pi pi-times" aria-hidden="true" />
                </button>
              </li>
            </ul>
            <div v-else-if="!editable" class="dx-none">—</div>

            <div v-if="editable && addingLink" class="dx-link-form">
              <input v-model="linkTitle" :maxlength="L.linkTitle" placeholder="Título do documento ou link" aria-label="Título do link" />
              <select v-if="addingLink === 'document'" v-model="linkRef" aria-label="Documento de processo">
                <option value="">Escolha o documento…</option>
                <option v-for="d in documentOptions" :key="d.key" :value="d.key">{{ d.label }}</option>
              </select>
              <input
                v-else
                v-model="linkRef"
                :maxlength="L.linkRef"
                :inputmode="addingLink === 'link' ? 'url' : undefined"
                :aria-invalid="linkRefInvalid || undefined"
                :placeholder="addingLink === 'link' ? 'https://…' : 'Referência (opcional)'"
                aria-label="Referência do link"
              />
              <div v-if="linkRefInvalid" class="tm-hint" style="color:var(--red)">Use um endereço que comece com http:// ou https://.</div>
              <div class="dx-link-acts">
                <button type="button" class="tm-btn small primary" :disabled="!linkValid || relatedFull" @click="confirmAddLink">Incluir</button>
                <button type="button" class="tm-btn small" @click="addingLink = null">Cancelar</button>
              </div>
            </div>
            <div v-else-if="editable" class="dx-link-btns">
              <button type="button" class="tm-btn small" @click="startAddLink('link')"><i class="pi pi-link" aria-hidden="true" /> Link</button>
              <button type="button" class="tm-btn small" @click="startAddLink('knowledge')"><i class="pi pi-book" aria-hidden="true" /> Base</button>
              <button type="button" class="tm-btn small" @click="startAddLink('document')"><i class="pi pi-file" aria-hidden="true" /> Documento</button>
            </div>
          </div>

          <div class="tm-field">
            <label for="doc-fld-exec">Fluxo executável correspondente</label>
            <select
              v-if="editable"
              id="doc-fld-exec"
              :value="profile.executableKey ?? ''"
              @change="emit('patchProfile', { executableKey: ($event.target as HTMLSelectElement).value || null })"
            >
              <option value="">Nenhum</option>
              <option v-for="f in executableOptions" :key="f.key" :value="f.key">{{ f.label }}</option>
            </select>
            <div v-else class="dx-ro-val">{{ executableLabel }}</div>
            <div class="tm-hint">Só vínculo informativo; não executa nada.</div>
          </div>

          <div class="tm-field">
            <label for="doc-fld-summary">Resumo do cartão</label>
            <textarea
              v-if="editable"
              id="doc-fld-summary"
              v-model="summaryLocal"
              rows="2"
              maxlength="240"
              placeholder="Aparece no catálogo."
              @blur="saveSummary"
            />
            <div v-else class="dx-ro-val">{{ item.summary || '—' }}</div>
            <div v-if="editable" class="tm-hint counter">
              <span>Aparece no catálogo.</span>
              <span>{{ summaryLocal.length }} / 240</span>
            </div>
          </div>
        </div>
      </details>
    </div>

    <div class="ins-foot dx-foot">
      <button type="button" class="tm-btn" @click="emit('openElements')">
        <i class="pi pi-list" aria-hidden="true" /> Lista de elementos ({{ elementCount }})
      </button>
    </div>
  </component>
</template>

<style scoped>
.dx-panel-slot { display: flex; flex-direction: column; flex: 1 1 auto; min-height: 0; }
.dx-sidehead { padding: 12px 14px; border-bottom: 1px solid #edf1f4; flex: none; }
.ins-chip.doc { background: var(--brand-soft); color: var(--brand-ink); }
.dx-prog { margin-top: 8px; padding: 8px 10px; border: 1px solid var(--line); border-radius: 8px; background: #fafcfd; }
.dx-prog-top { display: flex; align-items: center; justify-content: space-between; font-size: 11px; color: #526476; }
.dx-prog-link { border: 0; background: none; padding: 0; font-family: inherit; font-weight: 700; font-size: 11px; cursor: pointer; text-decoration: underline; }
.dx-prog-link.bad { color: var(--red); }
.dx-prog-link.good { color: var(--green); }
.dx-bar { height: 6px; border-radius: 999px; background: #e6ecf1; overflow: hidden; margin: 5px 0; }
.dx-bar i { display: block; height: 100%; background: var(--brand); border-radius: 999px; transition: width .2s; }
.dx-prog-nums { display: flex; justify-content: space-between; font-size: 10.5px; color: var(--muted); }
.dx-prog-nums b { color: #2d4153; }
.dx-roflag { margin-top: 8px; display: inline-flex; align-items: center; gap: 5px; font-size: 11px; color: #5e6f80; }

.dx-callout { display: flex; gap: 9px; align-items: flex-start; padding: 10px 11px; border: 1px solid #f0c7c4; border-radius: 9px; background: var(--red-soft); color: #7e332e; font-size: 11.5px; line-height: 1.4; }
.dx-callout b { display: block; color: #69231f; margin-bottom: 2px; }

/* .ins-body é uma grade com overflow:auto. max-content dá a cada seção a altura do próprio conteúdo para nunca esmagar o campo aberto. */
.dx-sections { padding: 10px 14px; gap: 10px; grid-auto-rows: max-content; }
.dx-sec { border: 1px solid var(--line); border-radius: 9px; overflow: hidden; background: #fff; }
.dx-sec > summary { list-style: none; display: flex; align-items: center; gap: 7px; padding: 9px 11px; font-size: 12px; font-weight: 700; color: #26384a; background: #fafcfd; cursor: pointer; }
.dx-sec > summary::-webkit-details-marker { display: none; }
.dx-sec > summary .chev { margin-left: auto; font-size: 11px; color: var(--muted); transition: transform .15s; }
.dx-sec[open] > summary { border-bottom: 1px solid #edf1f4; }
.dx-sec[open] > summary .chev { transform: rotate(180deg); }
.dx-ok { color: var(--green); font-size: 13px; }
.dx-ko { color: var(--red); font-size: 13px; }
.dx-sec-body { padding: 11px; display: grid; gap: 10px; }

.tm-field { margin: 0; }
.tm-field label { display: flex; align-items: center; gap: 4px; flex-wrap: wrap; font-size: 11.5px; font-weight: 650; color: #344659; margin-bottom: 4px; }
.tm-field input, .tm-field select, .tm-field textarea { width: 100%; box-sizing: border-box; font: inherit; font-size: 12.5px; padding: 6px 9px; border: 1px solid var(--line-strong); border-radius: 7px; color: #22313f; background: #fff; }
.tm-field textarea { resize: vertical; line-height: 1.45; }
.tm-field.invalid input, .tm-field.invalid select, .tm-field.invalid textarea { border-color: #d9827e; background: #fffafa; }
/* Foco visível (WCAG 1.4.11, mínimo 3:1). O app.scss tira o contorno dos campos e deixa só um brilho de 3 px a 13% da marca
   (cerca de 1,2:1). A faixa e o "Corrigir" mandam o foco justamente para campos vazios e obrigatórios, então aqui, e só neste
   painel, o foco ganha o contorno padrão do app. O editor de fluxos executáveis (app.scss) não muda. */
.dx-sections .tm-field > input:focus-visible,
.dx-sections .tm-field > textarea:focus-visible,
.dx-sections .tm-field > select:focus-visible,
.dx-sections .tm-field :deep(.pp-box input:focus-visible) { outline: 2px solid var(--focus-ring); outline-offset: 1px; }
.dx-reqtag { margin-left: auto; font-size: 9.5px; font-weight: 700; padding: 1px 6px; border-radius: 999px; background: #f5f7f9; color: #6a7b8c; }
.tm-hint.counter { display: flex; justify-content: space-between; gap: 8px; }
.dx-lgpd { display: flex; align-items: flex-start; gap: 6px; padding: 7px 9px; border-radius: 7px; background: #f4f7fa; color: #44566a; }
.dx-ro-val { font-size: 12.5px; color: #22313f; line-height: 1.45; white-space: pre-line; }
.dx-ro-val.miss { color: var(--red); font-weight: 600; }
/* Bloco de leitura do Dono: recebe o foco por script (o "Corrigir" e a faixa). Vindo de um clique, o navegador não aplica
   :focus-visible a um bloco de texto e o foco ficaria sem anel; aqui o :focus basta. */
.dx-ro-val[tabindex='-1']:focus { outline: 2px solid var(--focus-ring); outline-offset: 3px; border-radius: 4px; }
.dx-none { font-size: 12px; color: #82909c; }

.dx-chipbox { display: flex; flex-wrap: wrap; gap: 5px; padding: 5px 7px; border: 1px solid var(--line-strong); border-radius: 7px; background: #fff; }
.dx-chipbox input { border: 0; padding: 2px 4px; min-width: 110px; flex: 1; font-size: 12px; outline: none; }
.dx-chipbox .dx-chip-select { border: 0; padding: 2px 4px; min-width: 130px; flex: 1; font-size: 12px; background: transparent; outline: none; }
.dx-chipbox:focus-within { outline: 2px solid var(--focus-ring, #2b6cb0); outline-offset: 1px; }
.dx-chips { display: flex; flex-wrap: wrap; gap: 5px; }
.dx-chip { display: inline-flex; align-items: center; gap: 4px; padding: 2px 8px; border-radius: 999px; background: #eef3f7; color: #2d4154; font-size: 11px; font-weight: 650; }
.dx-chip button { border: 0; background: none; padding: 0; color: #6c7d8e; cursor: pointer; font-size: 10px; }

.dx-pairs-ed { display: grid; gap: 6px; }
.dx-pr { display: grid; grid-template-columns: 1fr 1fr 26px; gap: 5px; align-items: center; }
.dx-icon-btn { width: 26px; height: 26px; border: 0; border-radius: 6px; background: transparent; color: #6b7a8a; cursor: pointer; }
.dx-icon-btn:hover { background: #eef3f6; color: #b54545; }
.dx-pairs-ro { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; font-size: 11.5px; }
.dx-pairs-ro li { padding: 6px 8px; border: 1px solid var(--line); border-radius: 7px; background: #fafcfd; display: grid; gap: 2px; }
.dx-pairs-ro b { display: block; color: #22313f; }
.dx-pairs-ro span { color: #526677; }

.dx-links { list-style: none; margin: 0 0 6px; padding: 0; display: grid; gap: 5px; }
.dx-links li { display: flex; align-items: center; gap: 6px; font-size: 11.5px; padding: 5px 8px; border-radius: 7px; border: 1px solid var(--line); }
.dx-links li a { color: var(--blue, #2b6cb0); text-decoration: none; font-weight: 500; }
.dx-links li small { margin-left: auto; color: var(--muted); font-size: 10.5px; }
.dx-link-btns { display: flex; gap: 5px; flex-wrap: wrap; }
.dx-link-form { display: grid; gap: 6px; padding: 8px; border: 1px solid #d6e0e8; border-radius: 7px; background: #fafcfd; }
.dx-link-acts { display: flex; gap: 6px; }
.dx-foot { flex: none; background: #fafcfd; align-items: center; }
</style>
