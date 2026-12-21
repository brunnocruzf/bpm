<script setup lang="ts">
/**
 * Aba "Revisões" da Documentação de processo (N37).
 * - Cartão Vigente (ou aviso "Nenhuma revisão aprovada ainda")
 * - Cartão do pedido Em revisão com ações por papel (autor: Retirar; revisor/reserva != autor: Aprovar/Devolver)
 * - Nota informativa quando não há pedido pendente (botão Fechar revisão fica apenas no cabeçalho)
 * - Linha do tempo vertical (.tm-timeline dx-tl) de todas as revisões anteriores visíveis
 * - Estado vazio com pré-requisitos da Rev. 1
 * - Visão de comparação integrada (DocCompareView)
 */
import { computed, onMounted, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import UserAvatar from '@/components/UserAvatar.vue'
import { useSession } from '@/stores/session'
import { useNotify } from '@/composables/notify'
import { fmtDateTime } from '@/composables/format'
import { errorMessage } from '@/api/http'
import { flowDocApi } from '@/api/flowDoc'
import DocCompareView from './DocCompareView.vue'
import ReturnRevisionDialog from './ReturnRevisionDialog.vue'
import type { DocItem, DocProfile, DocRevision, DocRevisionStatus, DocValidation } from './types'

const props = defineProps<{
  item: DocItem
  profile: DocProfile
  validation: DocValidation | null
  /** Por que fechar a revisão não é possível agora além do pedido aberto (ex.: outra pessoa edita o rascunho). */
  closeBlock?: string | null
  /** Por que criar rascunho a partir de uma revisão não é possível agora: o servidor exige a edição exclusiva desta aba. */
  draftBlock?: string | null
}>()

const emit = defineEmits<{
  openCloseDialog: []
  goHistory: []
  viewRevision: [number: number | 'current']
  draftCreated: []
  exportRevision: [revision: 'current' | number]
  updated: [flow?: DocItem]
}>()

const session = useSession()
const notify = useNotify()

const loading = ref(true)
const error = ref<string | null>(null)
const revisions = ref<DocRevision[]>([])
const busy = ref(false)
const comparing = ref<{ from: string; to: string } | null>(null)

const approveTarget = ref<DocRevision | null>(null)
const approveComment = ref('')
const returnTarget = ref<DocRevision | null>(null)
const returnError = ref<string | null>(null)

const meId = computed(() => session.me?.id ?? '')
const canSeeDraft = computed(() => props.item.permissions.canSeeDraft)
const canEdit = computed(() => props.item.permissions.canEdit)
const canRequestReview = computed(() => props.item.permissions.canRequestReview)

const currentRev = computed(() => revisions.value.find((r) => r.status === 'current') ?? null)
const pendingRev = computed(() => (canSeeDraft.value ? revisions.value.find((r) => r.status === 'pending') ?? null : null))
const pastRevs = computed(() =>
  revisions.value.filter((r) => r.status !== 'current' && r.status !== 'pending'),
)

const isPendingAuthor = computed(() => !!pendingRev.value && pendingRev.value.author.id === meId.value)
const canDecidePending = computed(() =>
  !!pendingRev.value && props.item.permissions.canApprove && !isPendingAuthor.value,
)

const REV_STATUS: Record<DocRevisionStatus, { label: string; tone: string; icon: string }> = {
  current: { label: 'Vigente', tone: 'green', icon: 'pi-check-circle' },
  pending: { label: 'Em revisão', tone: 'amber', icon: 'pi-clock' },
  returned: { label: 'Devolvida', tone: 'red', icon: 'pi-reply' },
  withdrawn: { label: 'Retirada', tone: 'neutral', icon: 'pi-times-circle' },
  superseded: { label: 'Substituída', tone: 'neutral', icon: 'pi-history' },
}

const prereqs = computed(() => [
  { label: 'Objetivo do processo', ok: !!props.profile.objective.trim() },
  { label: 'Escopo', ok: !!props.profile.scope.trim() },
  { label: 'Dono do processo', ok: !!props.item.owner },
  {
    label: 'Descrição e responsável em cada atividade',
    ok: !(props.validation?.blockers ?? []).some((b) => b.code.startsWith('activity_')),
  },
])

const closeDisabledReason = computed(() => {
  if (pendingRev.value) return `Já existe a Rev. ${pendingRev.value.number} aguardando aprovação. Retire o pedido ou aguarde a decisão.`
  return props.closeBlock ?? null
})

async function load() {
  loading.value = true
  error.value = null
  try {
    const res = await flowDocApi.revisions(props.item.key)
    revisions.value = res.data
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

function openCompare(from: string, to: string) {
  comparing.value = { from, to }
}

async function doApprove() {
  if (!approveTarget.value) return
  busy.value = true
  try {
    const res = await flowDocApi.approveRevision(props.item.key, approveTarget.value.number, approveComment.value)
    approveTarget.value = null
    approveComment.value = ''
    notify.success(`Rev. ${res.revision.number} aprovada e definida como vigente.`)
    emit('updated', res.flow)
    await load()
  } catch (e) {
    notify.error(e, 'Não foi possível aprovar a revisão')
  } finally {
    busy.value = false
  }
}

async function doReturn(comment: string) {
  if (!returnTarget.value) return
  busy.value = true
  returnError.value = null
  try {
    const res = await flowDocApi.returnRevision(props.item.key, returnTarget.value.number, comment)
    returnTarget.value = null
    notify.info(`Rev. ${res.revision.number} devolvida com comentário para ${res.revision.author.name}.`)
    emit('updated', res.flow)
    await load()
  } catch (e) {
    returnError.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function doWithdraw(rev: DocRevision) {
  busy.value = true
  try {
    const res = await flowDocApi.withdrawRevision(props.item.key, rev.number)
    notify.info(`Pedido da Rev. ${rev.number} retirado.`)
    emit('updated', res.flow)
    await load()
  } catch (e) {
    notify.error(e, 'Não foi possível retirar o pedido')
  } finally {
    busy.value = false
  }
}

async function doDraftFrom(rev: DocRevision) {
  busy.value = true
  try {
    await flowDocApi.draftFromRevision(props.item.key, rev.number)
    notify.success(`Rascunho atualizado a partir da Rev. ${rev.number}.`)
    emit('draftCreated')
  } catch (e) {
    notify.error(e, 'Não foi possível criar rascunho a partir desta revisão')
  } finally {
    busy.value = false
  }
}

watch(() => props.item.key, () => { comparing.value = null; void load() })
// Um pedido novo (ou a decisão dele) muda o quadro das revisões: sai da comparação para o resumo, onde o cartão novo aparece.
watch(() => props.item.pending?.number ?? null, () => { comparing.value = null })
onMounted(() => void load())
defineExpose({ reload: load })
</script>

<template>
  <DocCompareView
    v-if="comparing"
    :flow-key="item.key"
    :revisions="revisions"
    :can-see-draft="canSeeDraft"
    :initial-from="comparing.from"
    :initial-to="comparing.to"
    @back="comparing = null"
  />

  <div v-else class="dx-rev-wrap">
    <div class="dx-revtop">
      <div>
        <h2>Revisões</h2>
        <p class="tm-subtitle" style="margin:4px 0 0">
          Versões fechadas do documento, com revisor e aprovação.
          <template v-if="canSeeDraft">
            Para alterações salvas no rascunho, veja o
            <button type="button" class="tm-link-btn" @click="emit('goHistory')">Histórico</button>.
          </template>
        </p>
      </div>
    </div>

    <div v-if="loading" class="tm-panel" style="padding:24px;text-align:center" role="status">Carregando revisões…</div>
    <div v-else-if="error" class="tm-note err" role="alert">{{ error }}</div>

    <!-- Estado vazio -->
    <div v-else-if="!revisions.length" class="tm-panel">
      <div class="tm-empty">
        <div class="tm-empty-icon"><i class="pi pi-bookmark" aria-hidden="true" /></div>
        <strong>Este documento ainda não possui revisões fechadas</strong>
        <p style="max-width:480px;margin:6px auto">
          Uma <b>revisão</b> é um retrato do documento (diagrama e textos) enviado a um revisor. Quando aprovada, vira a versão <b>vigente</b> que todos leem.
        </p>
        <div class="dx-empty-how">
          <b>Pré-requisitos da Rev. 1</b>
          <ul class="dx-prereq">
            <li v-for="p in prereqs" :key="p.label" :class="p.ok ? 'ok' : 'ko'">
              <i class="pi" :class="p.ok ? 'pi-check-circle' : 'pi-circle'" aria-hidden="true" />
              {{ p.label }}
            </li>
          </ul>
        </div>
        <p v-if="canRequestReview" class="tm-hint" style="margin-top:12px">
          <template v-if="closeDisabledReason">{{ closeDisabledReason }}</template>
          <template v-else>Quando o rascunho estiver pronto, use <b>Fechar revisão e pedir aprovação</b> no cabeçalho.</template>
        </p>
      </div>
    </div>

    <template v-else>
      <div class="dx-revgrid">
        <!-- Cartão Vigente -->
        <article v-if="currentRev" class="tm-panel dx-revcard current" :aria-label="`Revisão ${currentRev.number} vigente`">
          <div class="dx-revhead">
            <span class="tm-pill green"><i class="pi pi-check-circle" aria-hidden="true" /> Vigente</span>
            <b class="dx-revn">Rev. {{ currentRev.number }}</b>
            <span class="dx-revt">{{ currentRev.title }}</span>
          </div>
          <div class="dx-revbody">
            <dl class="tm-kv dx-revmeta">
              <dt>Autor</dt><dd><UserAvatar :name="currentRev.author.name" :size="20" /> {{ currentRev.author.name }}</dd>
              <dt>Aprovador</dt><dd><UserAvatar :name="currentRev.decision?.by.name ?? currentRev.reviewer.name" :size="20" /> {{ currentRev.decision?.by.name ?? currentRev.reviewer.name }}</dd>
              <dt>Aprovada em</dt><dd>{{ fmtDateTime(currentRev.decision?.at ?? currentRev.requestedAt) }}</dd>
              <dt>Área na época</dt><dd>{{ currentRev.area }} <span class="tm-muted">(só exibição)</span></dd>
            </dl>
            <blockquote v-if="currentRev.decision?.comment" class="dx-quote">{{ currentRev.decision.comment }}</blockquote>
          </div>
          <div class="dx-revacts">
            <button type="button" class="tm-btn small" @click="emit('viewRevision', 'current')">
              <i class="pi pi-eye" aria-hidden="true" /> Ver revisão
            </button>
            <button v-if="canSeeDraft" type="button" class="tm-btn small" @click="openCompare(String(currentRev.number), 'draft')">
              <i class="pi pi-arrows-h" aria-hidden="true" /> Comparar com o rascunho
            </button>
            <button type="button" class="tm-btn small" @click="emit('exportRevision', 'current')">
              <i class="pi pi-download" aria-hidden="true" /> Exportar
            </button>
          </div>
        </article>

        <div v-else class="tm-note info" style="margin:0;align-self:start">
          <i class="pi pi-info-circle" aria-hidden="true" />
          <span><b>Nenhuma revisão aprovada ainda.</b> A primeira revisão aprovada passa a aparecer aqui como vigente.</span>
        </div>

        <!-- Cartão Em revisão (só para quem vê rascunho) -->
        <article v-if="pendingRev" class="tm-panel dx-revcard pending" :aria-label="`Revisão ${pendingRev.number} em revisão`">
          <div class="dx-revhead">
            <span class="tm-pill amber"><i class="pi pi-clock" aria-hidden="true" /> Em revisão</span>
            <b class="dx-revn">Rev. {{ pendingRev.number }}</b>
            <span class="dx-revt">{{ pendingRev.title }}</span>
          </div>
          <div class="dx-revbody">
            <dl class="tm-kv dx-revmeta">
              <dt>Autor</dt><dd><UserAvatar :name="pendingRev.author.name" :size="20" /> {{ pendingRev.author.name }}</dd>
              <dt>Revisor designado</dt><dd>{{ pendingRev.reviewer.name }}</dd>
              <dt>Pedida em</dt><dd>{{ fmtDateTime(pendingRev.requestedAt) }}</dd>
              <dt>Área na época</dt><dd>{{ pendingRev.area }}</dd>
            </dl>
            <div class="tm-note" style="margin:10px 0 0">
              <i class="pi pi-info-circle" aria-hidden="true" />
              <span>O rascunho continua editável enquanto a Rev. {{ pendingRev.number }} aguarda decisão: a revisão é um <b>retrato fechado</b>.</span>
            </div>
          </div>
          <div class="dx-revacts">
            <button
              v-if="currentRev"
              type="button"
              class="tm-btn small"
              @click="openCompare(String(currentRev.number), String(pendingRev.number))"
            >
              <i class="pi pi-arrows-h" aria-hidden="true" /> Comparar com a vigente
            </button>
            <button type="button" class="tm-btn small" @click="emit('viewRevision', pendingRev.number)">
              <i class="pi pi-eye" aria-hidden="true" /> {{ canDecidePending ? 'Abrir retrato para revisar' : 'Ver retrato' }}
            </button>
            <template v-if="canDecidePending">
              <button type="button" class="tm-btn small success" :disabled="busy" @click="approveTarget = pendingRev">
                <i class="pi pi-check" aria-hidden="true" /> Aprovar
              </button>
              <button type="button" class="tm-btn small danger-outline" :disabled="busy" @click="returnTarget = pendingRev">
                <i class="pi pi-reply" aria-hidden="true" /> Devolver com comentário
              </button>
            </template>
            <button
              v-if="isPendingAuthor && canEdit"
              type="button"
              class="tm-btn small danger-outline"
              :disabled="busy"
              @click="doWithdraw(pendingRev)"
            >
              <i class="pi pi-times" aria-hidden="true" /> Retirar pedido
            </button>
          </div>
        </article>
      </div>

      <div v-if="!pendingRev && canSeeDraft" class="tm-note" style="margin-top:12px">
        <i class="pi pi-info-circle" aria-hidden="true" />
        <span>
          Nenhum pedido de aprovação em andamento.
          <template v-if="canRequestReview">
            <template v-if="closeDisabledReason">{{ closeDisabledReason }}</template>
            <template v-else>Quando o rascunho estiver pronto, use <b>Fechar revisão e pedir aprovação</b>.</template>
          </template>
        </span>
      </div>

      <section v-if="pastRevs.length" class="tm-panel" style="margin-top:16px">
        <div class="tm-panel-head">
          <div>
            <div class="tm-panel-title">{{ canSeeDraft ? 'Revisões anteriores' : 'Histórico de aprovações' }}</div>
            <div class="tm-panel-caption">
              {{ canSeeDraft ? 'Substituídas, devolvidas e retiradas, com o comentário de quem decidiu.' : 'Revisões aprovadas anteriormente.' }}
            </div>
          </div>
        </div>
        <div class="tm-panel-body">
          <p v-if="canEdit && draftBlock" class="tm-hint" style="margin:0 0 10px">
            <i class="pi pi-info-circle" aria-hidden="true" /> {{ draftBlock }}
          </p>
          <ol class="tm-timeline dx-tl">
            <li v-for="r in pastRevs" :key="r.number" class="tm-tl-item">
              <div class="tm-tl-marker">
                <span class="tm-tl-dot" :class="r.status === 'returned' ? 'red' : 'muted'" />
              </div>
              <div class="dx-trow">
                <div class="dx-trow-head">
                  <span class="tm-pill" :class="REV_STATUS[r.status].tone">
                    <i class="pi" :class="REV_STATUS[r.status].icon" aria-hidden="true" /> {{ REV_STATUS[r.status].label }}
                  </span>
                  <b>Rev. {{ r.number }}</b>
                  <span class="dx-revt">{{ r.title }}</span>
                </div>
                <div class="dx-trow-meta">
                  <!-- quem retira é o autor (ou um administrador): "Autor → Autor" não diz nada -->
                  <template v-if="r.status === 'withdrawn'">
                    <span v-if="!r.decision || r.decision.by.id === r.author.id">Retirada por {{ r.author.name }}</span>
                    <template v-else>
                      <span>{{ r.author.name }}</span>
                      <span class="tm-muted">· retirada por {{ r.decision.by.name }}</span>
                    </template>
                  </template>
                  <template v-else>
                    <span>{{ r.author.name }}</span>
                    <span aria-hidden="true">→</span>
                    <span>{{ r.decision?.by.name ?? r.reviewer.name }}</span>
                  </template>
                  <span class="tm-muted">· {{ fmtDateTime(r.decision?.at ?? r.requestedAt) }}</span>
                </div>
                <blockquote v-if="r.decision?.comment" class="dx-quote" :class="{ red: r.status === 'returned' }">
                  {{ r.decision.comment }}
                </blockquote>
                <div class="dx-trow-acts">
                  <button type="button" class="tm-btn small" @click="emit('viewRevision', r.number)">
                    <i class="pi pi-eye" aria-hidden="true" /> Visualizar
                  </button>
                  <button
                    v-if="canSeeDraft"
                    type="button"
                    class="tm-btn small"
                    @click="openCompare(String(r.number), currentRev ? String(currentRev.number) : 'draft')"
                  >
                    <i class="pi pi-arrows-h" aria-hidden="true" /> Comparar com…
                  </button>
                  <button
                    v-if="canEdit && r.status !== 'withdrawn'"
                    type="button"
                    class="tm-btn small"
                    :disabled="busy || !!draftBlock"
                    :title="draftBlock ?? undefined"
                    @click="doDraftFrom(r)"
                  >
                    <i class="pi pi-copy" aria-hidden="true" /> Criar rascunho a partir desta
                  </button>
                </div>
              </div>
            </li>
          </ol>
        </div>
      </section>
    </template>

    <!-- Diálogo de Aprovar -->
    <Dialog
      :visible="!!approveTarget"
      modal
      header="Aprovar revisão"
      :style="{ width: 'min(480px, 96vw)' }"
      @update:visible="(v: boolean) => { if (!v) approveTarget = null }"
    >
      <p v-if="approveTarget" style="margin:0 0 12px;font-size:13px;line-height:1.5">
        Ao aprovar a <b>Rev. {{ approveTarget.number }} — {{ approveTarget.title }}</b>, ela se torna a revisão <b>vigente</b> para todos os leitores.
      </p>
      <div class="tm-field">
        <label for="ap-comment">Comentário (opcional)</label>
        <textarea id="ap-comment" v-model="approveComment" rows="3" maxlength="500" placeholder="Observação de aprovação (opcional)" />
      </div>
      <template #footer>
        <button type="button" class="tm-btn" @click="approveTarget = null">Cancelar</button>
        <button type="button" class="tm-btn success" :disabled="busy" @click="doApprove">
          <i class="pi pi-check" aria-hidden="true" /> Aprovar revisão
        </button>
      </template>
    </Dialog>

    <!-- Diálogo de Devolver -->
    <ReturnRevisionDialog
      :visible="!!returnTarget"
      :revision="returnTarget"
      :busy="busy"
      :error="returnError"
      @update:visible="(v) => { if (!v) { returnTarget = null; returnError = null } }"
      @submit="doReturn"
    />
  </div>
</template>

<style scoped>
.dx-revtop { display: flex; align-items: flex-start; justify-content: space-between; gap: 14px; margin-bottom: 14px; flex-wrap: wrap; }
.dx-revtop h2 { margin: 0; font-size: 18px; color: #1f2d3b; }
.dx-revgrid { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 14px; }
@media (max-width: 420px) { .dx-revgrid { grid-template-columns: 1fr; } }
.dx-revcard { display: flex; flex-direction: column; overflow: hidden; }
.dx-revcard.current { border-left: 3px solid var(--green, #1b6b47); }
.dx-revcard.pending { border-left: 3px solid var(--blue, #2a5e9a); }
.dx-revhead { display: flex; align-items: center; gap: 8px; padding: 12px 14px; border-bottom: 1px solid #edf1f4; flex-wrap: wrap; }
.dx-revn { font-size: 14px; color: #1f2d3b; }
.dx-revt { font-size: 13px; color: #44566a; }
.dx-revbody { padding: 12px 14px; flex: 1; }
.dx-revmeta { display: grid; grid-template-columns: 120px 1fr; gap: 6px 10px; font-size: 12.5px; margin: 0; }
.dx-revmeta dd { margin: 0; display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.dx-revacts { display: flex; gap: 8px; flex-wrap: wrap; padding: 10px 14px; border-top: 1px solid #edf1f4; background: #fafcfd; border-radius: 0 0 10px 10px; }

.dx-quote { margin: 10px 0 0; padding: 8px 10px; border-left: 3px solid #c4d1dc; background: #f6f8fa; border-radius: 0 6px 6px 0; font-size: 12.5px; color: #344659; }
.dx-quote.red { border-left-color: #b54545; background: #fff5f5; color: #7a2626; }

.dx-tl { margin: 0; list-style: none; }
.tm-tl-dot.red { background: var(--red); outline-color: var(--red); }
.dx-trow { padding-bottom: 16px; display: grid; gap: 6px; min-width: 0; }
.tm-tl-item:last-child .dx-trow { padding-bottom: 2px; }
.dx-trow-head { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; font-size: 13px; }
.dx-trow-meta { display: flex; align-items: center; gap: 6px; font-size: 11.5px; color: #4a5c6e; flex-wrap: wrap; }
.dx-trow-acts { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 2px; }

.dx-empty-how { margin: 12px auto 0; text-align: left; max-width: 360px; padding: 12px 14px; border-radius: 8px; background: #fafcfd; border: 1px solid #e4eaf0; font-size: 12.5px; }
.dx-prereq { list-style: none; margin: 8px 0 0; padding: 0; display: grid; gap: 5px; }
.dx-prereq li { display: flex; align-items: center; gap: 6px; }
.dx-prereq li.ok { color: #1b6b47; }
.dx-prereq li.ko { color: #526677; }

.tm-field label { display: block; font-size: 12px; font-weight: 650; color: #344659; margin-bottom: 4px; }
.tm-field textarea { width: 100%; box-sizing: border-box; font: inherit; font-size: 13px; padding: 7px 10px; border: 1px solid #c4d1dc; border-radius: 7px; }
</style>
