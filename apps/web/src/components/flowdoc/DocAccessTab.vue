<script setup lang="ts">
/**
 * Aba "Controle de acesso" (Opção B, sem alternador F1/F3 do protótipo).
 * - Faixa fixa: "A área do catálogo serve só para organizar e filtrar; ela não concede nem restringe acesso."
 * - Leitor comum: renderiza DocAccessReaderSummary (isolado).
 * - 4 seções: Responsável e edição, Revisão e aprovação, Quem pode ler, Ciclo de vida + matriz.
 */
import { computed, onMounted, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import UserAvatar from '@/components/UserAvatar.vue'
import { useSession } from '@/stores/session'
import { useNotify } from '@/composables/notify'
import { errorMessage } from '@/api/http'
import { flowDocApi } from '@/api/flowDoc'
import PersonPicker, { type PickedPerson } from './PersonPicker.vue'
import DocAccessReaderSummary from './DocAccessReaderSummary.vue'
import type { DocAccess, DocItem } from './types'

const props = defineProps<{
  item: DocItem
}>()

const emit = defineEmits<{
  updated: [flow?: DocItem]
  deleted: []
}>()

const session = useSession()
const notify = useNotify()
const loading = ref(true)
const error = ref<string | null>(null)
const saving = ref(false)
const access = ref<DocAccess | null>(null)

const restrictEditors = ref(false)
const editorIds = ref<string[]>([])
const readersMode = ref<'all' | 'groups'>('all')
const readerGroupIds = ref<string[]>([])

const archiveDialog = ref(false)
const deleteDialog = ref(false)
const deleteConfirmText = ref('')

const canManage = computed(() => props.item.permissions.canManageAccess)
const canArchive = computed(() => props.item.permissions.canArchive)
const canDelete = computed(() => props.item.permissions.canDelete && !props.item.current)
const isReaderOnly = computed(() => !props.item.permissions.canSeeDraft)

const allGroups = computed(() =>
  session.meta?.groups?.map((g) => ({ id: g.key, name: g.name })) ?? [],
)

function syncLocal(a: DocAccess) {
  access.value = a
  editorIds.value = a.editors.map((e) => e.id)
  restrictEditors.value = a.editors.length > 0
  if (a.readers === 'all') {
    readersMode.value = 'all'
    readerGroupIds.value = []
  } else {
    readersMode.value = 'groups'
    readerGroupIds.value = a.readers.groups.map((g) => g.id)
  }
}

async function load() {
  loading.value = true
  error.value = null
  try {
    syncLocal(await flowDocApi.access(props.item.key))
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

async function savePatch(body: Parameters<typeof flowDocApi.saveAccess>[1], msg = 'Controle de acesso atualizado.') {
  saving.value = true
  try {
    const res = await flowDocApi.saveAccess(props.item.key, body)
    syncLocal(res.access)
    notify.success(msg)
    emit('updated', res.flow)
  } catch (e) {
    notify.error(e, 'Não foi possível salvar controle de acesso')
  } finally {
    saving.value = false
  }
}

/** Dono, editores e revisores se escolhem por busca (GET /directory/people): a lista inteira não cabe numa organização grande. */
function onOwnerPick(p: PickedPerson | null) {
  const id = p?.id ?? null
  if (id === (access.value?.ownerId ?? null)) return
  void savePatch({ ownerId: id }, 'Dono do processo atualizado.')
}

/** Quem já é editor ou revisor não volta na busca. */
const editorExclude = computed(() => editorIds.value.map((id) => `user:${id}`))
const reviewerExclude = computed(() => (access.value?.reviewers ?? []).map((r) => `${r.type}:${r.id}`))

function onToggleRestrictEditors() {
  if (!restrictEditors.value) {
    editorIds.value = []
    void savePatch({ editors: [] }, 'Edição aberta a todos os designers e administradores.')
  }
}

function onEditorPick(p: PickedPerson | null) {
  if (!p || editorIds.value.includes(p.id)) return
  void savePatch({ editors: [...editorIds.value, p.id] }, 'Editor adicionado.')
}

function removeEditor(id: string) {
  void savePatch({ editors: editorIds.value.filter((x) => x !== id) }, 'Editor removido.')
}

function onReviewerPick(p: PickedPerson | null) {
  if (!p?.type || !access.value) return
  const cur = access.value.reviewers.map((r) => ({ type: r.type, id: r.id }))
  if (cur.some((r) => r.type === p.type && r.id === p.id)) return
  void savePatch({ reviewers: [...cur, { type: p.type, id: p.id }] }, 'Revisor adicionado.')
}

function removeReviewer(type: 'user' | 'group', id: string) {
  if (!access.value) return
  const next = access.value.reviewers.filter((r) => !(r.type === type && r.id === id)).map((r) => ({ type: r.type, id: r.id }))
  void savePatch({ reviewers: next }, 'Revisor removido.')
}

function onReadersModeChange(next: 'all' | 'groups') {
  readersMode.value = next
  if (next === 'all') void savePatch({ readers: 'all' }, 'Leitura liberada a todos os usuários autenticados.')
  else void savePatch({ readers: { groupIds: readerGroupIds.value } }, 'Leitura restrita aos grupos selecionados.')
}

function toggleReaderGroup(id: string) {
  const has = readerGroupIds.value.includes(id)
  const next = has ? readerGroupIds.value.filter((g) => g !== id) : [...readerGroupIds.value, id]
  readerGroupIds.value = next
  void savePatch({ readers: { groupIds: next } }, 'Grupos leitores atualizados.')
}

async function doArchiveToggle() {
  saving.value = true
  try {
    const flow = props.item.archivedAt
      ? await flowDocApi.unarchive(props.item.key)
      : await flowDocApi.archive(props.item.key)
    archiveDialog.value = false
    notify.success(flow.archivedAt ? 'Documento arquivado.' : 'Documento desarquivado.')
    emit('updated', flow)
  } catch (e) {
    notify.error(e, 'Falha ao alterar arquivamento')
  } finally {
    saving.value = false
  }
}

async function doDelete() {
  if (deleteConfirmText.value.trim() !== props.item.key) return
  saving.value = true
  try {
    await flowDocApi.remove(props.item.key)
    deleteDialog.value = false
    notify.success('Documento excluído.')
    emit('deleted')
  } catch (e) {
    notify.error(e, 'Não foi possível excluir o documento')
  } finally {
    saving.value = false
  }
}

const MATRIX = [
  ['Leitor comum', true, false, false, false],
  ['Auditor', true, true, false, false],
  ['Designer / dono', true, true, true, false],
  ['Revisor / publicador', true, true, false, true],
  ['Administrador', true, true, true, true],
] as const

watch(() => props.item.key, () => void load())
onMounted(() => void load())
</script>

<template>
  <div class="dx-acc-wrap">
    <div class="tm-note info" style="margin:0 0 14px">
      <i class="pi pi-sitemap" aria-hidden="true" />
      <span>
        <b>A área do catálogo serve só para organizar e filtrar; ela não concede nem restringe acesso.</b>
        O acesso vem dos papéis globais e das regras deste documento.
      </span>
    </div>

    <div v-if="loading" class="tm-panel" style="padding:24px;text-align:center" role="status">Carregando controle de acesso…</div>
    <div v-else-if="error" class="tm-note err" role="alert">{{ error }}</div>

    <!-- Leitor comum: resumo isolado -->
    <DocAccessReaderSummary v-else-if="isReaderOnly" :item="item" :access="access" />

    <div v-else-if="access" class="dx-acc-grid">
      <div class="dx-acc-col">
        <!-- 1. Responsável e edição -->
        <section class="tm-panel">
          <div class="tm-panel-head">
            <div>
              <div class="tm-panel-title">1 · Responsável e edição</div>
              <div class="tm-panel-caption">Quem responde pelo documento e quem pode alterá-lo.</div>
            </div>
          </div>
          <div class="tm-panel-body dx-stack">
            <div class="tm-field">
              <label for="acc-owner">Dono do processo <span class="tm-req">*</span></label>
              <PersonPicker
                v-if="canManage"
                input-id="acc-owner"
                :model-value="access.owner"
                :clearable="false"
                :disabled="saving"
                @update:model-value="onOwnerPick"
              />
              <div v-else class="dx-fixed">
                <UserAvatar v-if="access.owner" :name="access.owner.name" :size="22" />
                <b>{{ access.owner?.name ?? 'Não definido' }}</b>
              </div>
              <div class="tm-hint">Só o dono atual ou um administrador muda o dono. A troca fica na auditoria.</div>
            </div>

            <div class="tm-field">
              <div class="dx-lbl">Quem pode editar</div>
              <div class="dx-rule">
                <i class="pi pi-users" aria-hidden="true" />
                <span><b>Designers e administradores do sistema</b><small>Regra base vinda dos papéis globais.</small></span>
              </div>
              <template v-if="canManage">
                <label class="dx-chk">
                  <input v-model="restrictEditors" type="checkbox" :disabled="saving" @change="onToggleRestrictEditors" />
                  <span><b>Restringir edição a editores específicos</b><small>A lista só estreita quem já tem papel designer ou admin.</small></span>
                </label>
                <div v-if="restrictEditors" class="dx-pick-list">
                  <div class="dx-chips">
                    <span v-for="e in access.editors" :key="e.id" class="dx-chip">
                      <UserAvatar :name="e.name" :size="18" /> {{ e.name }}
                      <button type="button" :aria-label="`Remover editor ${e.name}`" @click="removeEditor(e.id)"><i class="pi pi-times" aria-hidden="true" /></button>
                    </span>
                  </div>
                  <PersonPicker
                    input-id="acc-editor-add"
                    :model-value="null"
                    :exclude="editorExclude"
                    :disabled="saving"
                    placeholder="Buscar pessoa para adicionar como editor…"
                    @update:model-value="onEditorPick"
                  />
                </div>
              </template>
              <div v-else class="tm-hint">
                <template v-if="access.editors.length">Editores restritos a: {{ access.editors.map((e) => e.name).join(', ') }}.</template>
                <template v-else>Lista adicional de editores: <b>não restringida</b> (qualquer designer ou admin pode editar).</template>
              </div>
            </div>

            <div class="tm-field">
              <div class="dx-lbl">Quem pode assumir uma edição travada</div>
              <div class="dx-rule">
                <i class="pi pi-lock-open" aria-hidden="true" />
                <span><b>Administradores e gestores de processos</b><small>Mesma regra dos fluxos executáveis.</small></span>
              </div>
            </div>
          </div>
        </section>

        <!-- 2. Revisão e aprovação -->
        <section class="tm-panel">
          <div class="tm-panel-head">
            <div>
              <div class="tm-panel-title">2 · Revisão e aprovação</div>
              <div class="tm-panel-caption">Quem pode aprovar ou devolver uma revisão.</div>
            </div>
          </div>
          <div class="tm-panel-body dx-stack">
            <div class="tm-field">
              <div class="dx-lbl">Revisores designados</div>
              <div class="dx-chips">
                <span v-for="r in access.reviewers" :key="`${r.type}:${r.id}`" class="dx-chip">
                  <i v-if="r.type === 'group'" class="pi pi-users" aria-hidden="true" />
                  <UserAvatar v-else :name="r.name" :size="18" />
                  {{ r.name }}
                  <button v-if="canManage" type="button" :aria-label="`Remover revisor ${r.name}`" @click="removeReviewer(r.type, r.id)">
                    <i class="pi pi-times" aria-hidden="true" />
                  </button>
                </span>
                <span v-if="!access.reviewers.length" class="tm-muted" style="font-size:12px">Nenhum revisor designado ainda.</span>
              </div>
              <div v-if="canManage" style="margin-top:8px">
                <PersonPicker
                  input-id="acc-reviewer-add"
                  :model-value="null"
                  groups
                  :exclude="reviewerExclude"
                  :disabled="saving"
                  placeholder="Buscar pessoa ou grupo para adicionar como revisor…"
                  @update:model-value="onReviewerPick"
                />
              </div>
            </div>

            <div class="tm-note" style="margin:0">
              <i class="pi pi-info-circle" aria-hidden="true" />
              <span>Publicadores e administradores também podem aprovar como reserva, <b>exceto o próprio autor da revisão</b>. Quem fecha a revisão nunca a aprova.</span>
            </div>
          </div>
        </section>

        <!-- 3. Quem pode ler -->
        <section class="tm-panel">
          <div class="tm-panel-head">
            <div>
              <div class="tm-panel-title">3 · Quem pode ler</div>
              <div class="tm-panel-caption">Leitura do documento vigente e do que ainda não foi aprovado.</div>
            </div>
          </div>
          <div class="tm-panel-body dx-stack">
            <div class="tm-field">
              <div class="dx-lbl">Documento vigente</div>
              <label class="dx-opt" :class="{ sel: readersMode === 'all' }">
                <input type="radio" name="doc-readers" :checked="readersMode === 'all'" :disabled="!canManage || saving" @change="onReadersModeChange('all')" />
                <span>
                  <b>Todos os usuários autenticados</b> <span class="tm-pill brand">padrão</span>
                  <small>Como a Base de conhecimento: leitura aberta ao vigente.</small>
                </span>
              </label>
              <label class="dx-opt" :class="{ sel: readersMode === 'groups' }">
                <input type="radio" name="doc-readers" :checked="readersMode === 'groups'" :disabled="!canManage || saving" @change="onReadersModeChange('groups')" />
                <span>
                  <b>Apenas grupos selecionados</b>
                  <small>Quem não é do grupo não vê o documento no catálogo.</small>
                </span>
              </label>

              <div v-if="readersMode === 'groups'" class="dx-groups">
                <label v-for="g in allGroups" :key="g.id" class="dx-chk">
                  <input type="checkbox" :checked="readerGroupIds.includes(g.id)" :disabled="!canManage || saving" @change="toggleReaderGroup(g.id)" />
                  <span><b>{{ g.name }}</b></span>
                </label>
              </div>
            </div>

            <div class="tm-field">
              <div class="dx-lbl">Rascunho, histórico e revisões não aprovadas</div>
              <ul class="dx-whoread">
                <li><i class="pi pi-pencil" aria-hidden="true" /> <span><b>Designer</b> · edita e fecha revisões</span></li>
                <li><i class="pi pi-check-square" aria-hidden="true" /> <span><b>Publicador</b> · lê e aprova</span></li>
                <li><i class="pi pi-shield" aria-hidden="true" /> <span><b>Administrador</b> · tudo</span></li>
                <li><i class="pi pi-eye" aria-hidden="true" /> <span><b>Auditor</b> · somente leitura</span></li>
              </ul>
              <div class="tm-hint">Leitores comuns nunca veem rascunho nem histórico.</div>
            </div>
          </div>
        </section>
      </div>

      <div class="dx-acc-col">
        <!-- Matriz -->
        <section class="tm-panel">
          <div class="tm-panel-head">
            <div class="tm-panel-title">Resumo: quem faz o quê</div>
          </div>
          <div class="tm-table-wrap" style="border:0;border-radius:0">
            <table class="tm-table dx-mx">
              <thead><tr><th>Perfil</th><th>Vigente</th><th>Rascunho</th><th>Editar</th><th>Aprovar</th></tr></thead>
              <tbody>
                <tr v-for="row in MATRIX" :key="row[0]">
                  <td><b>{{ row[0] }}</b></td>
                  <td v-for="(flag, i) in row.slice(1)" :key="i">
                    <span :class="flag ? 'dx-yes' : 'dx-no'" :aria-label="flag ? 'Sim' : 'Não'">
                      <i class="pi" :class="flag ? 'pi-check' : 'pi-minus'" aria-hidden="true" />
                    </span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="tm-panel-body">
            <span class="tm-hint">Quem aprova nunca é o autor da revisão. A tela reflete; o servidor decide.</span>
          </div>
        </section>

        <!-- 4. Ciclo de vida -->
        <section class="tm-panel">
          <div class="tm-panel-head">
            <div>
              <div class="tm-panel-title">4 · Ciclo de vida</div>
              <div class="tm-panel-caption">Arquivamento e exclusão do documento.</div>
            </div>
          </div>
          <div class="tm-panel-body dx-stack">
            <template v-if="canArchive">
              <p style="margin:0;font-size:12.5px;line-height:1.5">
                Um documento arquivado sai do <strong>Catálogo</strong>, mas continua consultável por link direto e na auditoria.
              </p>
              <div>
                <button type="button" class="tm-btn" :disabled="saving" @click="archiveDialog = true">
                  <i class="pi pi-inbox" aria-hidden="true" />
                  {{ item.archivedAt ? 'Desarquivar documento' : 'Arquivar documento' }}
                </button>
              </div>
              <hr class="dx-hr" />
              <template v-if="canDelete">
                <p style="margin:0;font-size:12.5px;line-height:1.5">Este documento nunca teve revisão aprovada e pode ser <strong>excluído</strong>.</p>
                <div>
                  <button type="button" class="tm-btn danger-outline" :disabled="saving" @click="deleteConfirmText = ''; deleteDialog = true">
                    <i class="pi pi-trash" aria-hidden="true" /> Excluir documento
                  </button>
                </div>
              </template>
              <div v-else class="tm-note" style="margin:0">
                <i class="pi pi-lock" aria-hidden="true" />
                <span><b>Excluir não está disponível.</b> Documentos com revisão aprovada só podem ser arquivados.</span>
              </div>
            </template>
            <p v-else class="tm-hint" style="margin:0">
              <i class="pi pi-lock" aria-hidden="true" /> Arquivar e excluir são ações de administrador.
            </p>
          </div>
        </section>
      </div>
    </div>

    <!-- Confirmar arquivar/desarquivar -->
    <Dialog
      :visible="archiveDialog"
      modal
      :header="item.archivedAt ? 'Desarquivar este documento?' : 'Arquivar este documento?'"
      :style="{ width: 'min(480px, 96vw)' }"
      @update:visible="(v: boolean) => { archiveDialog = v }"
    >
      <p style="margin:0 0 10px;font-size:13px;line-height:1.5">
        <template v-if="item.archivedAt"><strong>{{ item.name }}</strong> voltará a aparecer no Catálogo.</template>
        <template v-else><strong>{{ item.name }}</strong> deixa de aparecer no Catálogo, mas a revisão vigente continua consultável por link direto.</template>
      </p>
      <div v-if="!item.archivedAt && item.pending" class="tm-note info" style="margin:0">
        <i class="pi pi-info-circle" aria-hidden="true" />
        <span>Há 1 pedido de revisão em andamento (Rev. {{ item.pending.number }}): ele fica parado até o documento ser desarquivado.</span>
      </div>
      <template #footer>
        <button type="button" class="tm-btn" @click="archiveDialog = false">Voltar</button>
        <button type="button" class="tm-btn primary" :disabled="saving" @click="doArchiveToggle">
          <i class="pi pi-inbox" aria-hidden="true" /> {{ item.archivedAt ? 'Desarquivar' : 'Arquivar documento' }}
        </button>
      </template>
    </Dialog>

    <!-- Confirmar excluir -->
    <Dialog
      :visible="deleteDialog"
      modal
      header="Excluir documento?"
      :style="{ width: 'min(480px, 96vw)' }"
      @update:visible="(v: boolean) => { deleteDialog = v }"
    >
      <p style="margin:0 0 10px;font-size:13px;line-height:1.5">
        Esta ação remove permanentemente o rascunho de <strong>{{ item.name }}</strong>. Digite a chave <code>{{ item.key }}</code> para confirmar.
      </p>
      <input v-model="deleteConfirmText" class="dx-confirm-in" :placeholder="item.key" aria-label="Confirmar chave do documento" />
      <template #footer>
        <button type="button" class="tm-btn" @click="deleteDialog = false">Cancelar</button>
        <button type="button" class="tm-btn danger-solid" :disabled="saving || deleteConfirmText.trim() !== item.key" @click="doDelete">
          <i class="pi pi-trash" aria-hidden="true" /> Excluir
        </button>
      </template>
    </Dialog>
  </div>
</template>

<style scoped>
.dx-acc-grid { display: grid; grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr); gap: 14px; align-items: start; }
@media (max-width: 960px) { .dx-acc-grid { grid-template-columns: 1fr; } }
.dx-acc-col { display: grid; gap: 14px; }
.dx-stack { display: grid; gap: 14px; }
.tm-field { margin: 0; }
.tm-field label, .dx-lbl { display: block; font-size: 12px; font-weight: 650; color: #344659; margin-bottom: 5px; }
.tm-field select, .dx-confirm-in { width: 100%; box-sizing: border-box; font: inherit; font-size: 13px; padding: 7px 10px; border: 1px solid #c4d1dc; border-radius: 7px; }
.dx-fixed { display: inline-flex; align-items: center; gap: 8px; font-size: 13px; color: #22313f; }
.dx-rule { display: flex; align-items: flex-start; gap: 9px; padding: 8px 10px; border-radius: 7px; background: #f6f8fa; font-size: 12.5px; color: #2d4153; }
.dx-rule small { display: block; color: #6b7a8a; font-size: 11px; }
.dx-chk { display: flex !important; align-items: flex-start; gap: 8px; margin-top: 8px; cursor: pointer; font-weight: 400 !important; }
.dx-chk small { display: block; color: #6b7a8a; font-size: 11px; }
.dx-pick-list { margin-top: 8px; padding: 8px; border: 1px solid #e4eaf0; border-radius: 8px; background: #fafcfd; display: grid; gap: 8px; }
.dx-chips { display: flex; flex-wrap: wrap; gap: 6px; }
.dx-chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 9px; border-radius: 999px; background: #eef3f6; color: #22313f; font-size: 12px; }
.dx-chip button { border: 0; background: none; padding: 0; color: #6b7a8a; cursor: pointer; font-size: 11px; }
.dx-opt { display: flex !important; align-items: flex-start; gap: 9px; padding: 9px 10px; border: 1px solid #d6e0e8; border-radius: 8px; margin-bottom: 7px; cursor: pointer; font-weight: 400 !important; }
.dx-opt.sel { border-color: var(--brand); background: var(--brand-softer); }
.dx-opt small { display: block; color: #6b7a8a; font-size: 11.5px; margin-top: 2px; }
.dx-groups { display: grid; grid-template-columns: repeat(auto-fill, minmax(160px, 1fr)); gap: 4px 10px; padding: 8px 10px; border: 1px solid #e4eaf0; border-radius: 8px; background: #fafcfd; }
.dx-whoread { list-style: none; margin: 0; padding: 0; display: grid; gap: 5px; font-size: 12.5px; color: #2d4153; }
.dx-whoread li { display: flex; align-items: center; gap: 7px; }
.dx-mx td:not(:first-child), .dx-mx th:not(:first-child) { text-align: center; }
/* O .tm-table global tem min-width de 720 px (grades largas). Esta matriz são 5 colunas curtas: sem isto, "Editar" e
   "Aprovar", as que mais importam, ficavam escondidas na rolagem interna do cartão, até no desktop. */
.dx-mx { min-width: 0; }
.dx-mx th, .dx-mx td { padding-left: 6px; padding-right: 6px; }
.dx-mx th:not(:first-child) { letter-spacing: 0.03em; }
.dx-yes { color: #1b6b47; }
.dx-no { color: #b0bcc7; }
.dx-hr { border: 0; border-top: 1px solid #edf1f4; margin: 4px 0; }
</style>
