<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import Dialog from 'primevue/dialog'
import { api, errorMessage } from '@/api/http'
import type { AttachmentInfo, CommentPerson, InstanceComment, InstanceCommentsResponse } from '@/api/types'
import { fmtDateTime } from '@/composables/format'
import { useNotify } from '@/composables/notify'
import AttachmentList from './AttachmentList.vue'

const props = defineProps<{ instanceId: string }>()
const emit = defineEmits<{ loaded: [count: number] }>()
const notify = useNotify()
const comments = ref<InstanceComment[]>([])
const people = ref<CommentPerson[]>([])
const body = ref('')
const files = ref<File[]>([])
const uploaded = ref<{ id: string; name: string }[]>([])
const loading = ref(false)
const sending = ref(false)
const error = ref('')
const hideTarget = ref<InstanceComment | null>(null)
const hideReason = ref('')
const hiding = ref(false)
const mentionedIds = ref<string[]>([])

const mentionQuery = computed(() => /(?:^|\s)@([^\s@]*)$/.exec(body.value)?.[1]?.toLocaleLowerCase() ?? null)
const mentionSuggestions = computed(() => mentionQuery.value === null
  ? [] : people.value.filter((p) => p.name.toLocaleLowerCase().includes(mentionQuery.value!)).slice(0, 6))

function chooseMention(person: CommentPerson) {
  const match = /(?:^|\s)@[^\s@]*$/.exec(body.value)
  if (!match) return
  body.value = `${body.value.slice(0, match.index + (match[0].startsWith(' ') ? 1 : 0))}@${person.name} `
  if (!mentionedIds.value.includes(person.id)) mentionedIds.value.push(person.id)
}

async function load() {
  loading.value = true
  try {
    const result = await api<InstanceCommentsResponse>(`/process-instances/${props.instanceId}/comments`)
    comments.value = result.data
    people.value = result.people
    emit('loaded', comments.value.length)
  } catch (e) {
    notify.error(e)
  } finally {
    loading.value = false
  }
}

async function upload() {
  for (const file of files.value) {
    const fd = new FormData()
    fd.append('file', file, file.name)
    fd.append('processInstanceId', props.instanceId)
    const result = await api<AttachmentInfo>('/attachments', { method: 'POST', body: fd })
    uploaded.value.push({ id: result.id, name: result.name })
  }
  files.value = []
}

async function submit() {
  if (!body.value.trim() || sending.value) return
  sending.value = true
  error.value = ''
  try {
    if (files.value.length) await upload()
    const result = await api<{ comment: InstanceComment }>(`/process-instances/${props.instanceId}/comments`, {
      method: 'POST',
      body: { body: body.value.trim(), mentionedUserIds: mentionedIds.value, attachmentIds: uploaded.value.map((a) => a.id) },
    })
    comments.value.push(result.comment)
    body.value = ''
    mentionedIds.value = []
    uploaded.value = []
    emit('loaded', comments.value.length)
    notify.success('Comentário adicionado.')
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    sending.value = false
  }
}

async function hide() {
  if (!hideTarget.value || hideReason.value.trim().length < 3 || hiding.value) return
  hiding.value = true
  try {
    const result = await api<{ comment: InstanceComment }>(`/process-instances/${props.instanceId}/comments/${hideTarget.value.id}/hide`, {
      method: 'POST', body: { reason: hideReason.value.trim() },
    })
    const index = comments.value.findIndex((c) => c.id === result.comment.id)
    if (index >= 0) comments.value[index] = result.comment
    hideTarget.value = null
    notify.success('Comentário ocultado.')
  } catch (e) {
    notify.error(e)
  } finally {
    hiding.value = false
  }
}

onMounted(load)
</script>

<template>
  <div class="instance-comments">
    <div v-if="loading && !comments.length" class="tm-muted">Carregando comentários…</div>
    <div v-for="comment in comments" :key="comment.id" class="comment">
      <div class="comment-head">
        <strong>{{ comment.author.name }}</strong>
        <span class="tm-muted">{{ fmtDateTime(comment.createdAt) }}</span>
        <button v-if="comment.canHide" class="tm-link-btn comment-hide" type="button" @click="hideTarget = comment; hideReason = ''">Ocultar</button>
      </div>
      <p class="comment-body">{{ comment.body }}</p>
      <AttachmentList v-if="comment.attachments.length" :items="comment.attachments" />
    </div>
    <div v-if="!loading && !comments.length" class="tm-muted">Nenhum comentário.</div>

    <div class="comment-composer">
      <div class="tm-field">
        <label for="instance-comment">Adicionar comentário</label>
        <textarea id="instance-comment" v-model="body" maxlength="5000" rows="4" placeholder="Escreva uma atualização… Use @ para mencionar alguém." @keydown.enter.ctrl="submit" />
        <div v-if="mentionSuggestions.length" class="mention-suggestions">
          <button v-for="person in mentionSuggestions" :key="person.id" type="button" @click="chooseMention(person)">@{{ person.name }}<small>{{ person.area || 'Usuário ativo' }}</small></button>
        </div>
      </div>
      <div v-if="uploaded.length" class="tm-hint">Anexos prontos: {{ uploaded.map((a) => a.name).join(', ') }}</div>
      <div v-if="error" class="tm-note err" role="alert"><i class="pi pi-times-circle" />{{ error }}</div>
      <div class="comment-actions">
        <label class="tm-btn small" for="comment-files"><i class="pi pi-paperclip" /> Anexar</label>
        <input id="comment-files" class="tm-sr-only" type="file" multiple @change="files = Array.from(($event.target as HTMLInputElement).files ?? [])" />
        <button class="tm-btn primary" type="button" :disabled="sending || !body.trim()" @click="submit"><span v-if="sending" class="tm-spinner small" /><i v-else class="pi pi-send" /> Enviar</button>
      </div>
    </div>
  </div>

  <Dialog :visible="!!hideTarget" modal header="Ocultar comentário" :style="{ width: 'min(480px, 96vw)' }" @update:visible="(visible: boolean) => { if (!visible) hideTarget = null }">
    <div class="tm-field"><label for="hide-comment-reason">Motivo *</label><textarea id="hide-comment-reason" v-model="hideReason" maxlength="500" rows="3" /></div>
    <template #footer>
      <button class="tm-btn" type="button" @click="hideTarget = null">Cancelar</button>
      <button class="tm-btn danger-solid" type="button" :disabled="hiding || hideReason.trim().length < 3" @click="hide">Ocultar</button>
    </template>
  </Dialog>
</template>

<style scoped>
.comment { padding: 12px 0; border-bottom: 1px solid var(--border); }
.comment-head { display: flex; align-items: center; gap: 8px; font-size: 13px; }
.comment-hide { margin-left: auto; font-size: 11px; }
.comment-body { white-space: pre-wrap; margin: 7px 0 0; line-height: 1.5; }
.comment-composer { margin-top: 18px; padding-top: 14px; border-top: 1px solid var(--border); }
.comment-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 10px; }
.mention-suggestions { display: flex; flex-direction: column; border: 1px solid var(--border); background: var(--surface); }
.mention-suggestions button { display: flex; justify-content: space-between; padding: 7px 10px; border: 0; background: transparent; text-align: left; cursor: pointer; }
.mention-suggestions button:hover { background: var(--surface-hover); }
.mention-suggestions small { color: var(--text-muted); }
</style>
