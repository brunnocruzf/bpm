<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import KnowledgeDiff from './KnowledgeDiff.vue'
import { ApiError } from '@/api/http'
import { getVersion, listVersions, restoreVersion } from '@/docsKnowledge/api'
import type { KnowledgeBaseSavedPage, KnowledgeBaseVersion } from '@/docsKnowledge/catalog'
import { changedHunks, hasChanges, lineDiff } from '@/docsKnowledge/lineDiff'

// Histórico de versões (tela 09): quem, quando e a nota de cada versão; Ver mostra a diferença para a versão em uso;
// Restaurar cria uma versão nova com o texto antigo (nada é apagado).
const props = defineProps<{ visible: boolean; collectionSlug: string; slug: string; title: string }>()
const emit = defineEmits<{ 'update:visible': [boolean]; restored: [KnowledgeBaseSavedPage] }>()

const versions = ref<KnowledgeBaseVersion[]>([])
const current = ref(0)
const loading = ref(false)
const error = ref('')
const viewing = ref<KnowledgeBaseVersion | null>(null)
const currentText = ref('')
const restoring = ref(false)

const fullDiff = computed(() => (viewing.value ? lineDiff(viewing.value.markdown ?? '', currentText.value) : []))
const diff = computed(() => changedHunks(fullDiff.value, 2))

async function load() {
  loading.value = true
  error.value = ''
  viewing.value = null
  try {
    const data = await listVersions(props.collectionSlug, props.slug)
    versions.value = data.data
    current.value = data.currentVersion
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'Não foi possível carregar o histórico.'
  } finally {
    loading.value = false
  }
}

async function view(v: KnowledgeBaseVersion) {
  error.value = ''
  try {
    const [old, now] = await Promise.all([getVersion(props.collectionSlug, props.slug, v.version), getVersion(props.collectionSlug, props.slug, current.value)])
    viewing.value = old
    currentText.value = now.markdown ?? ''
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'Não foi possível abrir esta versão.'
  }
}

async function restore(v: KnowledgeBaseVersion) {
  restoring.value = true
  error.value = ''
  try {
    const page = await restoreVersion(props.collectionSlug, props.slug, v.version, current.value)
    emit('restored', page)
    emit('update:visible', false)
  } catch (e) {
    error.value = e instanceof ApiError && e.code === 'docs_conflict'
      ? 'Outra pessoa publicou esta página agora. Atualize o histórico e tente de novo.'
      : e instanceof ApiError ? e.message : 'Não foi possível restaurar.'
    if (e instanceof ApiError && e.code === 'docs_conflict') await load()
  } finally {
    restoring.value = false
  }
}

function when(iso: string): string {
  return new Date(iso).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' })
}

function label(v: KnowledgeBaseVersion): string {
  if (v.imported) return 'original'
  return v.version === current.value ? 'publicada' : ''
}

watch(() => props.visible, (open) => { if (open) void load() })
</script>

<template>
  <Dialog append-to="self"
    :visible="visible"
    modal
    :style="{ width: 'min(560px, 94vw)' }"
    @update:visible="emit('update:visible', $event)"
  >
    <template #header>
      <h2 class="p-dialog-title docs-kb-dialog__title" tabindex="-1" autofocus>Histórico de {{ title }}</h2>
    </template>
    <p v-if="loading" class="docs-kb-state">Carregando…</p>
    <p v-if="error" class="docs-kb-dialog__error" role="alert">{{ error }}</p>

    <template v-if="viewing">
      <p class="docs-kb-dialog__lead">
        Versão {{ viewing.version }} comparada com a versão em uso (v{{ current }}):
      </p>
      <KnowledgeDiff v-if="hasChanges(fullDiff)" :lines="diff" />
      <p v-else class="docs-kb-dialog__lead">É igual à versão em uso.</p>
      <div class="docs-kb-dialog__actions">
        <button type="button" class="docs-kb-btn" @click="viewing = null">Voltar à lista</button>
        <button v-if="viewing.version !== current" type="button" class="docs-kb-btn docs-kb-btn--primary" :disabled="restoring" @click="restore(viewing)">
          Restaurar a versão {{ viewing.version }}
        </button>
      </div>
    </template>

    <template v-else-if="!loading">
      <ul class="docs-kb-versions">
        <li v-for="v in versions" :key="v.version">
          <div>
            <strong>Versão {{ v.version }}<template v-if="label(v)"> · {{ label(v) }}</template></strong>
            <small v-if="v.imported">Importada do repositório</small>
            <small v-else>
              {{ v.author?.name ?? 'Autor desconhecido' }}, {{ when(v.createdAt) }}<template v-if="v.note"> · “{{ v.note }}”</template>
            </small>
          </div>
          <span v-if="v.version === current" class="docs-kb-versions__current">Em uso</span>
          <div v-else class="docs-kb-versions__actions">
            <button type="button" class="docs-kb-btn" @click="view(v)">Ver</button>
            <button type="button" class="docs-kb-btn" :disabled="restoring" @click="restore(v)">Restaurar</button>
          </div>
        </li>
      </ul>
      <p class="docs-kb-dialog__lead">Restaurar cria uma versão nova com o texto antigo: nada é apagado.</p>
      <div class="docs-kb-dialog__actions">
        <button type="button" class="docs-kb-btn" @click="emit('update:visible', false)">Fechar</button>
      </div>
    </template>
  </Dialog>
</template>
