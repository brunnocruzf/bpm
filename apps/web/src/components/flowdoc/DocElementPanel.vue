<script setup lang="ts">
/**
 * Painel lateral de um elemento selecionado no diagrama BPMN.
 * Adapta campos por tipo BPMN (atividade, gateway, evento, ligação, dado, anotação, pool/raia/grupo),
 * herda responsável da raia com opção "Sobrescrever", suporta "Documento detalhado" em subprocesso/callActivity
 * e navega em ordem de leitura (Anterior / Próximo).
 */
import { computed, onMounted, ref, watch } from 'vue'
import DocGlyph from './DocGlyph.vue'
import { glyphSpecForElement } from './docPaletteData'
import { ELEMENT_LIMITS as L } from './docLimits'
import { safeHttpUrl } from './docLinks'
import { useDocLinkOptions, withCurrent } from './useDocLinkOptions'
import type { DiagramElementInfo } from './docBpmnModule'
import type { DocElement, DocLink, DocValidation, LinkKind } from './types'

const props = defineProps<{
  info: DiagramElementInfo
  doc: DocElement
  inheritedLaneName: string | null
  validation: DocValidation | null
  editable: boolean
  prevElement: { id: string; label: string } | null
  nextElement: { id: string; label: string } | null
  /** chave do documento aberto: ele não pode ser o próprio "Documento detalhado" */
  flowKey?: string
  embedded?: boolean
}>()

const { documents, load: loadLinkOptions } = useDocLinkOptions()
onMounted(() => void loadLinkOptions())
/** O servidor só aceita a chave de um documento que existe: a tela oferece a lista. A já gravada continua aparecendo. */
const detailOptions = computed(() => withCurrent(documents.value.filter((d) => d.key !== props.flowKey), props.doc.detailKey))

const emit = defineEmits<{
  back: []
  select: [elementId: string]
  updateBpmn: [patch: { name?: string; text?: string; documentation?: string }]
  updateElement: [patch: Partial<DocElement>]
}>()

const spec = computed(() => glyphSpecForElement(props.info.element))
const title = computed(() => props.info.name || props.info.text || props.info.typeLabel)
const descriptionValue = computed(() => props.doc.description ?? props.info.documentation ?? '')

/**
 * Só o rascunho tem validação. Quem lê a vigente, um retrato ou como leitor comum recebe `validation` nula, e nula NÃO é
 * "zero pendências": o "obrigatório para fechar revisão" só vale onde há o que fechar (edição ou rascunho validado).
 */
const showRequired = computed(() => props.editable || props.validation !== null)
const linkLabel = (k: LinkKind) => (k === 'document' ? 'Documento' : k === 'knowledge' ? 'Base de conhecimento' : 'Link')

const elBlockers = computed(() =>
  (props.validation?.blockers ?? []).filter((f) => f.elementId === props.info.id),
)
const elWarnings = computed(() =>
  (props.validation?.warnings ?? []).filter((f) => f.elementId === props.info.id),
)

const isDocumented = computed(() => {
  if (elBlockers.value.length) return false
  return !!(descriptionValue.value.trim() || props.info.text.trim() || props.info.category === 'pool' || props.info.category === 'lane')
})

// Responsável herdado da raia
const overridingResp = ref(!!props.doc.responsible?.trim())
watch(() => [props.info.id, props.doc.responsible], () => {
  overridingResp.value = !!props.doc.responsible?.trim()
})

function startOverrideResp() {
  overridingResp.value = true
}
function clearOverrideResp() {
  overridingResp.value = false
  emit('updateElement', { responsible: '' })
}

// Sistemas (chips)
const sysDraft = ref('')
const systemsFull = computed(() => (props.doc.systems?.length ?? 0) >= L.systems)
function addSystem() {
  const val = sysDraft.value.trim()
  if (!val) return
  const cur = props.doc.systems ?? []
  if (!cur.includes(val) && cur.length < L.systems) emit('updateElement', { systems: [...cur, val] })
  sysDraft.value = ''
}
function removeSystem(val: string) {
  emit('updateElement', { systems: (props.doc.systems ?? []).filter((x) => x !== val) })
}

// Links do elemento
const addingLink = ref<LinkKind | null>(null)
const linkTitle = ref('')
const linkRef = ref('')
/** Documento: a chave tem de existir (lista). Link: só http e https. Base de conhecimento: referência livre e opcional. */
const linkValid = computed(() => {
  if (!addingLink.value || !linkTitle.value.trim()) return false
  if (addingLink.value === 'link') return !!safeHttpUrl(linkRef.value)
  if (addingLink.value === 'document') return !!linkRef.value
  return true
})
const linkRefInvalid = computed(() => addingLink.value === 'link' && !!linkRef.value.trim() && !safeHttpUrl(linkRef.value))
const docsFull = computed(() => (props.doc.docs?.length ?? 0) >= L.links)
watch(linkRef, (key) => {
  if (addingLink.value === 'document' && key && !linkTitle.value.trim()) linkTitle.value = documents.value.find((d) => d.key === key)?.label ?? ''
})
function confirmLink() {
  if (!linkValid.value || !addingLink.value || docsFull.value) return
  const ref = addingLink.value === 'link' ? (safeHttpUrl(linkRef.value) ?? '') : linkRef.value.trim()
  const item: DocLink = { title: linkTitle.value.trim(), kind: addingLink.value, ref }
  emit('updateElement', { docs: [...(props.doc.docs ?? []), item] })
  addingLink.value = null
  linkTitle.value = ''
  linkRef.value = ''
}
function removeLink(idx: number) {
  emit('updateElement', { docs: (props.doc.docs ?? []).filter((_, i) => i !== idx) })
}

function onDescriptionChange(val: string) {
  emit('updateBpmn', { documentation: val })
  emit('updateElement', { description: val })
}

const short = (s: string) => (s.length > 20 ? `${s.slice(0, 19)}…` : s)
</script>

<template>
  <component
    :is="embedded ? 'div' : 'aside'"
    :class="embedded ? 'dx-panel-slot' : 'dg-inspector dx-side'"
    :aria-label="embedded ? undefined : 'Detalhes do elemento selecionado'"
  >
    <div class="ins-head">
      <div class="ins-kind">
        <span class="ins-chip">
          <DocGlyph :spec="spec" />
          {{ info.typeLabel }}
        </span>
        <button
          type="button"
          class="ins-close"
          aria-label="Fechar e voltar à Documentação do fluxo"
          title="Fechar"
          @click="emit('back')"
        >
          <i class="pi pi-times" aria-hidden="true" />
        </button>
      </div>

      <h3 id="dx-el-title" class="ins-title" tabindex="-1">{{ title }}</h3>

      <div class="ins-sub">
        <template v-if="info.collapsedPool">Participante externo · pool recolhido (caixa-preta)</template>
        <template v-else>
          <span v-if="info.poolName">Pool <strong>{{ info.poolName }}</strong></span>
          <span v-if="info.laneName"> · Raia <strong>{{ info.laneName }}</strong></span>
        </template>
      </div>

      <button type="button" class="dx-back" @click="emit('back')">
        <i class="pi pi-arrow-left" aria-hidden="true" /> Documentação do fluxo
      </button>

      <div v-if="elBlockers.length" class="dx-estatus bad" role="status">
        <i class="pi pi-exclamation-circle" aria-hidden="true" />
        Falta preencher {{ elBlockers.length }} {{ elBlockers.length === 1 ? 'campo obrigatório' : 'campos obrigatórios' }} para fechar a revisão
      </div>
      <div v-else-if="elWarnings.length" class="dx-estatus warn" role="status">
        <i class="pi pi-exclamation-triangle" aria-hidden="true" />
        {{ elWarnings.map((w) => w.message).join(' · ') }}
      </div>
      <div v-else-if="isDocumented" class="dx-estatus ok" role="status">
        <i class="pi pi-check-circle" aria-hidden="true" /> Documentado
      </div>
    </div>

    <div class="ins-body dx-elbody">
      <!-- ANOTAÇÃO DE TEXTO: texto vive só no diagrama (bpmn:text) -->
      <template v-if="info.category === 'annotation'">
        <div class="tm-field">
          <label for="dx-el-annot">Texto da anotação</label>
          <textarea
            v-if="editable"
            id="dx-el-annot"
            rows="4"
            :value="info.text"
            placeholder="Escreva a observação exibida no diagrama…"
            @change="emit('updateBpmn', { text: ($event.target as HTMLTextAreaElement).value })"
          />
          <div v-else class="dx-ro">{{ info.text || '—' }}</div>
          <div class="tm-hint">Salvo no próprio diagrama.</div>
        </div>
      </template>

      <template v-else>
        <!-- Nome no diagrama -->
        <div class="tm-field">
          <label for="dx-el-name">Nome no diagrama</label>
          <input
            v-if="editable"
            id="dx-el-name"
            :value="info.name"
            placeholder="Ex.: Conferir nota fiscal"
            @change="emit('updateBpmn', { name: ($event.target as HTMLInputElement).value })"
          />
          <div v-else class="dx-ro">{{ info.name || 'Sem nome' }}</div>
        </div>

        <!-- Fluxo: origem -> destino -->
        <div v-if="info.category === 'flow' && (info.sourceName || info.targetName)" class="dx-flow-ends">
          <span><b>De:</b> {{ info.sourceName ?? '—' }}</span>
          <i class="pi pi-arrow-right" aria-hidden="true" />
          <span><b>Para:</b> {{ info.targetName ?? '—' }}</span>
        </div>

        <!-- Descrição (obrigatória em atividades; opcional nos demais) -->
        <div class="tm-field" :class="{ invalid: editable && info.isActivity && !descriptionValue.trim() }">
          <label for="dx-el-desc">
            Descrição
            <template v-if="info.isActivity && showRequired">
              <span class="tm-req">*</span>
              <span class="dx-reqtag">obrigatório para fechar revisão</span>
            </template>
          </label>
          <textarea
            v-if="editable"
            id="dx-el-desc"
            rows="3"
            :maxlength="L.description"
            :value="descriptionValue"
            :placeholder="info.isActivity ? 'Descreva o que é feito nesta atividade e qual o resultado esperado.' : 'Descrição opcional deste elemento.'"
            @change="onDescriptionChange(($event.target as HTMLTextAreaElement).value)"
          />
          <div v-else class="dx-ro" :class="{ miss: info.isActivity && showRequired && !descriptionValue.trim() }">
            {{ descriptionValue || (info.isActivity && showRequired ? 'Não informado (obrigatório para fechar revisão)' : '—') }}
          </div>
          <div v-if="editable" class="tm-hint dx-lgpd">
            <span><i class="pi pi-shield" aria-hidden="true" /> Descreva papéis e sistemas, não dados pessoais (nomes, CPF, e-mails).</span>
            <span class="dx-count">{{ descriptionValue.length }} / {{ L.description }}</span>
          </div>
        </div>

        <!-- ATIVIDADES: responsável herdado da raia + entradas/saídas/sistemas/regras/riscos/evidência -->
        <template v-if="info.isActivity">
          <div class="tm-field" :class="{ invalid: editable && !doc.responsible?.trim() && !inheritedLaneName }">
            <label for="dx-el-resp">
              Responsável
              <template v-if="showRequired">
                <span class="tm-req">*</span>
                <span class="dx-reqtag">obrigatório para fechar revisão</span>
              </template>
            </label>

            <template v-if="!editable">
              <div class="dx-ro" :class="{ miss: showRequired && !doc.responsible?.trim() && !inheritedLaneName }">
                {{ doc.responsible?.trim() || (inheritedLaneName ? `Herdado da raia: ${inheritedLaneName}` : (showRequired ? 'Não informado (obrigatório)' : '—')) }}
              </div>
            </template>

            <template v-else-if="inheritedLaneName && !overridingResp">
              <div class="dx-inherit">
                <i class="pi pi-link" aria-hidden="true" />
                <span>Herdado da raia: <b>{{ inheritedLaneName }}</b></span>
                <button type="button" class="tm-link-btn" @click="startOverrideResp">Sobrescrever</button>
              </div>
              <div class="tm-hint">A raia vale como responsável. Sobrescreva se for um cargo ou grupo específico.</div>
            </template>

            <template v-else>
              <input
                id="dx-el-resp"
                :maxlength="L.responsible"
                :value="doc.responsible ?? ''"
                placeholder="Cargo, área ou grupo responsável"
                @change="emit('updateElement', { responsible: ($event.target as HTMLInputElement).value })"
              />
              <button v-if="inheritedLaneName" type="button" class="tm-link-btn" style="margin-top:4px" @click="clearOverrideResp">
                Voltar a herdar da raia ({{ inheritedLaneName }})
              </button>
            </template>
          </div>

          <!-- Documento detalhado para subprocesso / atividade chamada -->
          <div v-if="info.isSubprocessOrCall" class="tm-field">
            <label for="dx-el-detail">Documento detalhado</label>
            <select
              v-if="editable"
              id="dx-el-detail"
              :value="doc.detailKey ?? ''"
              @change="emit('updateElement', { detailKey: ($event.target as HTMLSelectElement).value || null })"
            >
              <option value="">Nenhum</option>
              <option v-for="d in detailOptions" :key="d.key" :value="d.key">{{ d.label }}</option>
            </select>
            <div v-else class="dx-ro">
              <router-link v-if="doc.detailKey" :to="{ name: 'doc-flow', params: { flowKey: doc.detailKey } }">{{ detailOptions.find((d) => d.key === doc.detailKey)?.label ?? doc.detailKey }}</router-link>
              <span v-else>—</span>
            </div>
            <div class="tm-hint">Vincula este subprocesso ou atividade chamada a outra documentação detalhada.</div>
          </div>

          <div class="tm-field">
            <label for="dx-el-in">Entradas</label>
            <input v-if="editable" id="dx-el-in" :maxlength="L.inputs" :value="doc.inputs ?? ''" @change="emit('updateElement', { inputs: ($event.target as HTMLInputElement).value })" />
            <div v-else class="dx-ro">{{ doc.inputs || '—' }}</div>
          </div>

          <div class="tm-field">
            <label for="dx-el-out">Saídas</label>
            <input v-if="editable" id="dx-el-out" :maxlength="L.outputs" :value="doc.outputs ?? ''" @change="emit('updateElement', { outputs: ($event.target as HTMLInputElement).value })" />
            <div v-else class="dx-ro">{{ doc.outputs || '—' }}</div>
          </div>

          <div class="tm-field">
            <label>Sistemas</label>
            <div v-if="editable" class="dx-chipbox">
              <span v-for="s in doc.systems ?? []" :key="s" class="dx-chip">
                {{ s }}
                <button type="button" :aria-label="`Remover ${s}`" @click="removeSystem(s)"><i class="pi pi-times" aria-hidden="true" /></button>
              </span>
              <input
                v-model="sysDraft"
                :maxlength="L.system"
                :disabled="systemsFull"
                :placeholder="systemsFull ? `Limite de ${L.systems} sistemas` : 'Adicionar sistema e Enter…'"
                aria-label="Adicionar sistema"
                @keydown.enter.prevent="addSystem"
              />
            </div>
            <div v-else class="dx-chips">
              <span v-for="s in doc.systems ?? []" :key="s" class="dx-chip">{{ s }}</span>
              <span v-if="!(doc.systems?.length)" class="dx-ro">—</span>
            </div>
          </div>

          <div class="tm-field">
            <label for="dx-el-rules">Regras de negócio</label>
            <textarea v-if="editable" id="dx-el-rules" rows="2" :maxlength="L.rules" :value="doc.rules ?? ''" @change="emit('updateElement', { rules: ($event.target as HTMLTextAreaElement).value })" />
            <div v-else class="dx-ro">{{ doc.rules || '—' }}</div>
          </div>

          <div class="tm-field">
            <label for="dx-el-ref">Prazo ou frequência de referência</label>
            <input v-if="editable" id="dx-el-ref" :maxlength="L.reference" :value="doc.reference ?? ''" placeholder="Ex.: até 2 dias úteis" aria-describedby="dx-el-ref-hint" @change="emit('updateElement', { reference: ($event.target as HTMLInputElement).value })" />
            <div v-else class="dx-ro">{{ doc.reference || '—' }}</div>
            <div id="dx-el-ref-hint" class="tm-hint">Só referência; não é prazo de execução nem SLA.</div>
          </div>

          <div class="tm-field">
            <label for="dx-el-risks">Riscos</label>
            <input v-if="editable" id="dx-el-risks" :maxlength="L.risks" :value="doc.risks ?? ''" @change="emit('updateElement', { risks: ($event.target as HTMLInputElement).value })" />
            <div v-else class="dx-ro">{{ doc.risks || '—' }}</div>
          </div>

          <div class="tm-field">
            <label for="dx-el-ctrl">Controles</label>
            <input v-if="editable" id="dx-el-ctrl" :maxlength="L.controls" :value="doc.controls ?? ''" @change="emit('updateElement', { controls: ($event.target as HTMLInputElement).value })" />
            <div v-else class="dx-ro">{{ doc.controls || '—' }}</div>
          </div>

          <div class="tm-field">
            <label for="dx-el-evid">Evidência</label>
            <input v-if="editable" id="dx-el-evid" :maxlength="L.evidence" :value="doc.evidence ?? ''" @change="emit('updateElement', { evidence: ($event.target as HTMLInputElement).value })" />
            <div v-else class="dx-ro">{{ doc.evidence || '—' }}</div>
          </div>

          <div class="tm-field">
            <label>Documentos e links</label>
            <ul v-if="doc.docs?.length" class="dx-links">
              <li v-for="(l, idx) in doc.docs" :key="idx">
                <i class="pi" :class="l.kind === 'document' ? 'pi-file' : l.kind === 'knowledge' ? 'pi-book' : 'pi-link'" aria-hidden="true" />
                <a v-if="l.kind === 'link' && safeHttpUrl(l.ref)" :href="safeHttpUrl(l.ref)!" target="_blank" rel="noopener noreferrer">{{ l.title }}</a>
                <router-link v-else-if="l.kind === 'document' && l.ref" :to="{ name: 'doc-flow', params: { flowKey: l.ref } }">{{ l.title }}</router-link>
                <span v-else>{{ l.title }}</span>
                <small>{{ linkLabel(l.kind) }}</small>
                <button v-if="editable" type="button" class="dx-icon-btn" aria-label="Remover documento" @click="removeLink(idx)"><i class="pi pi-times" aria-hidden="true" /></button>
              </li>
            </ul>
            <div v-if="editable && addingLink" class="dx-link-form">
              <input v-model="linkTitle" :maxlength="L.linkTitle" placeholder="Título" aria-label="Título" />
              <select v-if="addingLink === 'document'" v-model="linkRef" aria-label="Documento de processo">
                <option value="">Escolha o documento…</option>
                <option v-for="d in detailOptions" :key="d.key" :value="d.key">{{ d.label }}</option>
              </select>
              <input
                v-else
                v-model="linkRef"
                :maxlength="L.linkRef"
                :inputmode="addingLink === 'link' ? 'url' : undefined"
                :aria-invalid="linkRefInvalid || undefined"
                :placeholder="addingLink === 'link' ? 'https://…' : 'Referência (opcional)'"
                aria-label="Referência"
              />
              <div v-if="linkRefInvalid" class="tm-hint" style="color:var(--red)">Use um endereço que comece com http:// ou https://.</div>
              <div class="dx-link-acts">
                <button type="button" class="tm-btn small primary" :disabled="!linkValid || docsFull" @click="confirmLink">Incluir</button>
                <button type="button" class="tm-btn small" @click="addingLink = null">Cancelar</button>
              </div>
            </div>
            <div v-else-if="editable" class="dx-link-btns">
              <button type="button" class="tm-btn small" @click="addingLink = 'link'"><i class="pi pi-link" aria-hidden="true" /> Link</button>
              <button type="button" class="tm-btn small" @click="addingLink = 'knowledge'"><i class="pi pi-book" aria-hidden="true" /> Base</button>
              <button type="button" class="tm-btn small" @click="addingLink = 'document'"><i class="pi pi-file" aria-hidden="true" /> Documento</button>
            </div>
          </div>
        </template>

        <!-- GATEWAY: critério da decisão (recomendado) + caminhos de saída -->
        <template v-else-if="info.isGateway">
          <div class="tm-field">
            <label for="dx-el-crit">
              Critério da decisão
              <span class="dx-reqtag">recomendado</span>
            </label>
            <textarea
              v-if="editable"
              id="dx-el-crit"
              rows="3"
              :maxlength="L.criterion"
              :value="doc.criterion ?? ''"
              placeholder="Qual regra ou faixa define qual saída seguir?"
              @change="emit('updateElement', { criterion: ($event.target as HTMLTextAreaElement).value })"
            />
            <div v-else class="dx-ro">{{ doc.criterion || 'Não informado' }}</div>
          </div>

          <div v-if="info.outgoing.length" class="tm-field">
            <label>Caminhos de saída</label>
            <div class="ins-paths">
              <div v-for="o in info.outgoing" :key="o.flowId" class="ins-path">
                <span class="dot" :class="o.isDefault ? 'ret' : 'pos'" />
                <div>
                  <b>{{ o.label || 'Sem rótulo' }}</b>
                  <span v-if="o.isDefault" class="tm-muted"> (padrão)</span>
                  <small>→ {{ o.targetName }}</small>
                </div>
              </div>
            </div>
          </div>
        </template>

        <!-- DADOS (Objeto de dados / Depósito de dados): armazenamento + LGPD -->
        <template v-else-if="info.category === 'data'">
          <div class="tm-field">
            <label for="dx-el-storage">Sistema ou local de guarda</label>
            <input
              v-if="editable"
              id="dx-el-storage"
              :maxlength="L.storage"
              :value="doc.storage ?? ''"
              placeholder="Ex.: ERP TMSA, pasta compartilhada, banco fiscal"
              @change="emit('updateElement', { storage: ($event.target as HTMLInputElement).value })"
            />
            <div v-else class="dx-ro">{{ doc.storage || '—' }}</div>
          </div>

          <div class="tm-field">
            <label class="dx-chk">
              <input
                type="checkbox"
                :checked="!!doc.personalData"
                :disabled="!editable"
                @change="emit('updateElement', { personalData: ($event.target as HTMLInputElement).checked })"
              />
              <span><b>Contém dado pessoal (LGPD)</b><small class="tm-hint">Marque se este repositório guarda dados de pessoas.</small></span>
            </label>
          </div>
        </template>

        <!-- RAIA -->
        <div v-else-if="info.category === 'lane'" class="tm-note info" style="margin:0">
          <i class="pi pi-info-circle" aria-hidden="true" />
          <span>Atividades colocadas nesta raia herdam <b>{{ info.name || 'esta raia' }}</b> como responsável padrão.</span>
        </div>

        <!-- Observações gerais (todos menos anotação) -->
        <div class="tm-field">
          <label for="dx-el-notes">Observações</label>
          <textarea
            v-if="editable"
            id="dx-el-notes"
            rows="2"
            :maxlength="L.notes"
            :value="doc.notes ?? ''"
            @change="emit('updateElement', { notes: ($event.target as HTMLTextAreaElement).value })"
          />
          <div v-else class="dx-ro">{{ doc.notes || '—' }}</div>
        </div>
      </template>
    </div>

    <div class="ins-foot dx-foot has-nav">
      <div class="dx-elnav">
        <button
          type="button"
          class="tm-btn small"
          :disabled="!prevElement"
          :title="prevElement ? `Anterior: ${prevElement.label}` : 'Primeiro elemento'"
          @click="prevElement && emit('select', prevElement.id)"
        >
          <i class="pi pi-angle-left" aria-hidden="true" />
          <span>{{ prevElement ? short(prevElement.label) : 'Anterior' }}</span>
        </button>
        <button
          type="button"
          class="tm-btn small"
          :disabled="!nextElement"
          :title="nextElement ? `Próximo: ${nextElement.label}` : 'Último elemento'"
          @click="nextElement && emit('select', nextElement.id)"
        >
          <span>{{ nextElement ? short(nextElement.label) : 'Próximo' }}</span>
          <i class="pi pi-angle-right" aria-hidden="true" />
        </button>
      </div>
      <span class="tm-hint">
        <i class="pi" :class="editable ? 'pi-check-circle' : 'pi-lock'" aria-hidden="true" />
        {{ editable ? 'Salvo no rascunho automaticamente.' : 'Somente leitura' }}
      </span>
    </div>
  </component>
</template>

<style scoped>
.dx-panel-slot { display: flex; flex-direction: column; flex: 1 1 auto; min-height: 0; }
.dx-back { margin-top: 8px; border: 0; background: none; padding: 0; color: var(--brand-text); font-family: inherit; font-size: 11.5px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; }
.dx-estatus { margin-top: 8px; display: flex; align-items: flex-start; gap: 6px; padding: 6px 9px; border-radius: 7px; font-size: 11px; font-weight: 650; line-height: 1.35; }
.dx-estatus.ok { background: var(--green-soft); color: var(--green); }
.dx-estatus.warn { background: var(--amber-soft); color: var(--amber); }
.dx-estatus.bad { background: var(--red-soft); color: var(--red); }
.dx-elbody { gap: 11px; grid-auto-rows: max-content; }

.tm-field { margin: 0; }
.tm-field label { display: flex; align-items: center; gap: 4px; flex-wrap: wrap; font-size: 11.5px; font-weight: 650; color: #344659; margin-bottom: 4px; }
.tm-field input:not([type="checkbox"]), .tm-field textarea, .tm-field select { width: 100%; box-sizing: border-box; font: inherit; font-size: 12.5px; padding: 6px 9px; border: 1px solid var(--line-strong); border-radius: 7px; color: #22313f; background: #fff; }
.tm-field textarea { resize: vertical; line-height: 1.45; }
.tm-field.invalid input, .tm-field.invalid textarea { border-color: #d9827e; background: #fffafa; }
.dx-reqtag { margin-left: auto; font-size: 9.5px; font-weight: 700; padding: 1px 6px; border-radius: 999px; background: #f5f7f9; color: #6a7b8c; }
.dx-lgpd { display: flex; justify-content: space-between; align-items: flex-start; gap: 8px; margin-top: 4px; color: #44566a; }
.dx-count { flex: none; font-variant-numeric: tabular-nums; }
.dx-ro { font-size: 12.5px; color: #22313f; line-height: 1.45; white-space: pre-line; }
.dx-ro.miss { color: var(--red); font-weight: 600; }

.dx-inherit { display: flex; align-items: center; gap: 7px; padding: 7px 9px; border: 1px solid var(--brand-line); border-radius: 7px; background: var(--brand-softer); font-size: 12px; color: #24384a; }
.dx-inherit .tm-link-btn { margin-left: auto; font-size: 11px; }
.dx-flow-ends { display: flex; align-items: center; gap: 8px; padding: 7px 9px; border-radius: 7px; background: #f6f8fa; font-size: 12px; color: #344659; flex-wrap: wrap; }
.dx-chk { display: flex !important; align-items: center; gap: 8px; cursor: pointer; font-weight: 500 !important; }
.dx-chipbox { display: flex; flex-wrap: wrap; gap: 5px; padding: 5px 7px; border: 1px solid var(--line-strong); border-radius: 7px; background: #fff; }
.dx-chipbox input { border: 0; padding: 2px 4px; min-width: 110px; flex: 1; font-size: 12px; outline: none; }
.dx-chipbox:focus-within { outline: 2px solid var(--focus-ring, #2b6cb0); outline-offset: 1px; }
.dx-chips { display: flex; flex-wrap: wrap; gap: 5px; }
.dx-chip { display: inline-flex; align-items: center; gap: 4px; padding: 2px 8px; border-radius: 999px; background: #eef3f7; color: #2d4154; font-size: 11px; font-weight: 650; }
.dx-chip button { border: 0; background: none; padding: 0; color: #6c7d8e; cursor: pointer; font-size: 10px; }
.dx-links { list-style: none; margin: 0 0 6px; padding: 0; display: grid; gap: 5px; }
.dx-links li { display: flex; align-items: center; gap: 6px; font-size: 11.5px; padding: 5px 8px; border-radius: 7px; border: 1px solid var(--line); }
.dx-links li a { color: var(--blue, #2b6cb0); text-decoration: none; font-weight: 500; }
.dx-links li a:hover { text-decoration: underline; }
.dx-links li small { margin-left: auto; color: var(--muted); font-size: 10.5px; }
.dx-icon-btn { margin-left: auto; width: 24px; height: 24px; border: 0; border-radius: 5px; background: transparent; color: #6b7a8a; cursor: pointer; }
.dx-link-btns { display: flex; gap: 5px; flex-wrap: wrap; }
.dx-link-form { display: grid; gap: 6px; padding: 8px; border: 1px solid #d6e0e8; border-radius: 7px; background: #fafcfd; }
.dx-link-acts { display: flex; gap: 6px; }
.dx-foot { flex: none; background: #fafcfd; }
.dx-foot.has-nav { flex-direction: column; align-items: stretch; gap: 8px; }
.dx-elnav { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
.dx-elnav .tm-btn { min-width: 0; height: 32px; justify-content: center; gap: 4px; }
.dx-elnav .tm-btn span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
</style>
