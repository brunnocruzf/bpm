<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import { api } from '@/api/http'
import type { TaskSummary } from '@/api/types'
import { runBulk, type BulkAction, type BulkItemResult } from '@/composables/bulkTasks'
import { useNotify } from '@/composables/notify'
import { useSession } from '@/stores/session'

interface UserOption { id: string; name: string; area: string | null; roles: string[] | null; groups: string[] | null; is_active: boolean | null }
interface Target { type: 'user' | 'group'; id: string; name: string; sub: string }

/**
 * M12: diálogos de Reatribuir e Concluir em lote. O servidor processa e audita item a item; aqui só se junta o que a
 * pessoa escolhe (destino e motivo, ou decisão e observação) e se entrega o resultado por item.
 */
const props = defineProps<{ action: Extract<BulkAction, 'reassign' | 'complete'> | null; tasks: TaskSummary[] }>()
const emit = defineEmits<{ close: []; done: [action: BulkAction, results: BulkItemResult[], decision?: 'approve' | 'reject'] }>()
const notify = useNotify()
const session = useSession()

const users = ref<UserOption[]>([])
const query = ref('')
const target = ref<Target | null>(null)
const reason = ref('')
const decision = ref<'approve' | 'reject'>('approve')
const note = ref('')
const busy = ref(false)
const error = ref('')
let key = ''

const title = computed(() => {
  const n = props.tasks.length
  return props.action === 'reassign' ? `Reatribuir ${n} ${n === 1 ? 'tarefa' : 'tarefas'}` : `Concluir ${n} ${n === 1 ? 'aprovação' : 'aprovações'}`
})
const targets = computed<Target[]>(() => {
  const q = query.value.trim().toLowerCase()
  if (!q) return []
  const people = users.value
    .filter((u) => u.is_active !== false && (u.roles ?? []).includes('Bpm.TaskWorker'))
    .map((u): Target => ({ type: 'user', id: u.id, name: u.name, sub: u.area ?? '' }))
  const groups = (session.meta?.groups ?? []).map((g): Target => ({ type: 'group', id: g.key, name: g.name, sub: 'Grupo' }))
  return [...groups, ...people].filter((t) => `${t.name} ${t.sub}`.toLowerCase().includes(q)).slice(0, 8)
})
const canSubmit = computed(() => !busy.value && (props.action === 'complete' || (!!target.value && reason.value.trim().length >= 10)))
const submitLabel = computed(() => {
  const n = props.tasks.length
  if (props.action === 'reassign') return `Reatribuir ${n} ${n === 1 ? 'tarefa' : 'tarefas'}`
  const verb = decision.value === 'approve' ? 'Aprovar' : 'Reprovar'
  return `${verb} ${n} ${n === 1 ? 'solicitação' : 'solicitações'}`
})
const initials = (name: string) => name.split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0]!.toUpperCase()).join('')

watch(() => props.action, async (action) => {
  if (!action) return
  query.value = ''
  target.value = null
  reason.value = ''
  decision.value = 'approve'
  note.value = ''
  error.value = ''
  key = crypto.randomUUID()
  if (action === 'reassign' && !users.value.length) {
    try {
      users.value = (await api<{ data: UserOption[] }>('/admin/users')).data
    } catch (e) {
      notify.error(e)
    }
  }
})
// mudou o que será enviado: outro pedido, outra chave (a mesma chave só vale para repetir o mesmo pedido)
watch([target, reason, decision, note], () => { key = crypto.randomUUID() })

async function submit() {
  if (!props.action || !canSubmit.value) return
  busy.value = true
  error.value = ''
  try {
    const extra = props.action === 'reassign'
      ? { target: { type: target.value!.type, id: target.value!.id }, justification: reason.value.trim() }
      : { decision: decision.value, note: note.value.trim() || undefined }
    const results = await runBulk(props.action, props.tasks, extra, key)
    emit('done', props.action, results, props.action === 'complete' ? decision.value : undefined)
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Não foi possível concluir o lote agora. Tente de novo.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog :visible="!!action" modal :header="title" :style="{ width: 'min(520px, 96vw)' }" @update:visible="(v) => { if (!v) emit('close') }">
    <form @submit.prevent="submit">
      <div v-if="action === 'complete'" class="note">
        <i class="pi pi-info-circle" aria-hidden="true" />
        <div>Todas as selecionadas são <b>aprovação simples</b>: a etapa só pede uma decisão. Cada solicitação segue pela rota da decisão que você escolher.</div>
      </div>
      <ul class="list" aria-label="Tarefas do lote">
        <li v-for="t in tasks" :key="t.id" class="li">
          <span class="id">{{ t.instance?.number }}</span>
          <span class="m">
            <template v-if="action === 'reassign'">{{ t.name }}<small>{{ t.candidateGroupName ?? 'Responsável direto' }} · {{ t.assignee?.name ? `com ${t.assignee.name}` : 'não assumida' }}</small></template>
            <template v-else>{{ t.instance?.requesterName }}<small v-if="t.overdue">Prazo vencido</small><small v-else-if="t.assignee?.id === session.me?.id">Assumida por você</small></template>
          </span>
        </li>
      </ul>

      <template v-if="action === 'reassign'">
        <div class="tm-field">
          <label for="bulk-target">Reatribuir para <span class="tm-req">*</span></label>
          <input id="bulk-target" v-model="query" autocomplete="off" placeholder="Digite o nome da pessoa ou do grupo" :aria-expanded="targets.length > 0" @input="target = null" />
          <div v-if="targets.length" class="people" role="listbox" aria-label="Destinos">
            <button v-for="p in targets" :key="`${p.type}:${p.id}`" type="button" role="option" class="p" :class="{ sel: target?.id === p.id && target?.type === p.type }" :aria-selected="target?.id === p.id && target?.type === p.type" @click="target = p; query = p.name">
              <span class="av" :class="{ g: p.type === 'group' }"><i v-if="p.type === 'group'" class="pi pi-users" aria-hidden="true" /><template v-else>{{ initials(p.name) }}</template></span>
              <span><b>{{ p.name }}</b><br><small>{{ p.type === 'group' ? 'Grupo' : p.sub }}</small></span>
            </button>
          </div>
          <div v-else-if="query.trim() && !target" class="tm-hint">Nenhuma pessoa ou grupo encontrado.</div>
        </div>
        <div class="tm-field">
          <label for="bulk-reason">Motivo <span class="tm-req">*</span></label>
          <textarea id="bulk-reason" v-model="reason" rows="3" maxlength="1000" placeholder="Por que está reatribuindo? Aparece na linha do tempo de cada solicitação. (mínimo 10 caracteres)" />
        </div>
        <div class="note">
          <i class="pi pi-info-circle" aria-hidden="true" />
          <div>Cada tarefa é reatribuída e registrada <b>uma a uma</b>. Se alguma não puder ser reatribuída, as outras seguem e você vê o motivo de cada falha.</div>
        </div>
      </template>

      <template v-else>
        <fieldset class="tm-field decision">
          <legend>Decisão <span class="tm-req">*</span></legend>
          <label class="opt" :class="{ sel: decision === 'approve' }"><input v-model="decision" type="radio" name="bulk-decision" value="approve" /><span><b>Aprovar</b><small>Cada solicitação segue pela rota de aprovação.</small></span></label>
          <label class="opt" :class="{ sel: decision === 'reject' }"><input v-model="decision" type="radio" name="bulk-decision" value="reject" /><span><b>Reprovar</b><small>Cada solicitação segue pela rota de reprovação.</small></span></label>
        </fieldset>
        <div class="tm-field">
          <label for="bulk-note">Observação (opcional)</label>
          <textarea id="bulk-note" v-model="note" rows="3" maxlength="1000" placeholder="Fica registrada na auditoria de cada solicitação." />
        </div>
      </template>

      <div v-if="error" class="note err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><div>{{ error }}</div></div>
      <div class="tm-actions" style="justify-content:flex-end;margin-top:18px">
        <button class="tm-btn" type="button" @click="emit('close')">Cancelar</button>
        <button class="tm-btn primary" type="submit" :disabled="!canSubmit"><i :class="action === 'reassign' ? 'pi pi-users' : 'pi pi-check-circle'" aria-hidden="true" /> {{ submitLabel }}</button>
      </div>
    </form>
  </Dialog>
</template>

<style scoped>
.list { list-style: none; margin: 6px 0 12px; padding: 0; border: 1px solid var(--line, #e3e9ef); border-radius: 10px; overflow-y: auto; max-height: 28vh; }
.li { display: flex; gap: 10px; align-items: flex-start; padding: 9px 12px; border-top: 1px solid #edf1f4; font-size: 13px; }
.li:first-child { border-top: 0; }
.li small { display: block; font-size: 12px; color: var(--muted, #53677a); line-height: 1.45; margin-top: 2px; }
.id { min-width: 108px; font-weight: 700; }
.m { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.note { display: flex; gap: 10px; align-items: flex-start; padding: 11px 13px; margin: 0 0 12px; border-radius: 10px; font-size: 13px; line-height: 1.5; background: #eef5fb; border: 1px solid #c7dbee; color: #27465f; }
.note.err { background: #fff5f4; border-color: #f0c9c5; color: #6e1d18; margin-top: 12px; }
.note i { margin-top: 3px; }
.people { border: 1px solid #c9d5df; border-radius: 9px; background: #fff; padding: 6px; display: grid; gap: 2px; margin-top: 6px; }
.p { display: flex; gap: 10px; align-items: center; padding: 7px 8px; border: 0; border-radius: 7px; background: transparent; font: inherit; font-size: 13px; text-align: left; cursor: pointer; color: inherit; }
.p:hover, .p.sel { background: var(--brand-soft, #fdeee6); }
.p small { color: var(--muted, #53677a); font-size: 12px; }
.av { width: 26px; height: 26px; border-radius: 50%; background: #dfe7ee; color: #33485b; font-size: 10px; font-weight: 760; display: inline-flex; align-items: center; justify-content: center; flex: none; }
.av.g { border-radius: 8px; background: #e3effb; color: #1d4f86; }
.decision { border: 0; padding: 0; margin: 12px 0; display: grid; gap: 8px; }
.decision legend { font-size: 13px; font-weight: 600; padding: 0; margin-bottom: 6px; }
.opt { display: flex; gap: 10px; align-items: flex-start; border: 1px solid var(--line, #e3e9ef); border-radius: 10px; padding: 10px 12px; cursor: pointer; font-weight: 400; }
.opt b { display: block; font-size: 13px; }
.opt small { display: block; font-size: 12px; color: var(--muted, #53677a); line-height: 1.45; margin-top: 2px; }
.opt.sel { border-color: #e25f22; background: var(--brand-soft, #fff6f1); }
@media (max-width: 480px) { .id { min-width: 0; } .li { flex-wrap: wrap; } }
</style>
