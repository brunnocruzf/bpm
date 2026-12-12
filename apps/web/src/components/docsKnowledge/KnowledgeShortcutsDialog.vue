<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import { ApiError } from '@/api/http'
import { getCollection, saveShortcuts } from '@/docsKnowledge/api'
import type { KnowledgeBaseCollectionView, KnowledgeBaseHome } from '@/docsKnowledge/catalog'

// Editar os atalhos da home ("Comece pelo que você faz"): linhas [quem sou] [página] com subir, descer e remover.
// A API grava a lista inteira de uma vez e aceita até 12.
const MAX = 12
const props = defineProps<{ visible: boolean; home: KnowledgeBaseHome | null }>()
const emit = defineEmits<{ 'update:visible': [boolean]; saved: [] }>()

type Row = { key: number; label: string; target: string }
const rows = ref<Row[]>([])
const trees = reactive<Record<string, KnowledgeBaseCollectionView>>({})
const rowErrors = reactive<Record<number, string>>({})
const general = ref('')
const loading = ref(false)
const busy = ref(false)
let counter = 0

const options = computed(() =>
  (props.home?.collections ?? []).map((c) => ({
    name: c.name,
    pages: (trees[c.slug]?.groups ?? []).flatMap((g) => g.pages.map((p) => ({ value: `${c.slug}/${p.slug}`, title: p.title }))),
  })),
)

const newRow = (label = '', target = ''): Row => ({ key: ++counter, label, target })

watch(
  () => props.visible,
  async (open) => {
    if (!open) return
    general.value = ''
    Object.keys(rowErrors).forEach((k) => delete rowErrors[Number(k)])
    rows.value = (props.home?.shortcuts ?? []).map((s) => newRow(s.label, `${s.collection}/${s.slug}`))
    loading.value = true
    try {
      await Promise.all(
        (props.home?.collections ?? []).map(async (c) => {
          trees[c.slug] = await getCollection(c.slug)
        }),
      )
    } catch {
      general.value = 'Não foi possível carregar a lista de páginas. Feche e abra de novo.'
    } finally {
      loading.value = false
    }
  },
)

function add() {
  if (rows.value.length < MAX) rows.value.push(newRow())
}

function move(i: number, by: -1 | 1) {
  const j = i + by
  if (j < 0 || j >= rows.value.length) return
  ;[rows.value[i], rows.value[j]] = [rows.value[j], rows.value[i]]
}

function remove(i: number) {
  rows.value.splice(i, 1)
}

async function submit() {
  general.value = ''
  Object.keys(rowErrors).forEach((k) => delete rowErrors[Number(k)])
  let invalid = false
  rows.value.forEach((r) => {
    if (!r.label.trim()) { rowErrors[r.key] = 'Escreva o texto do atalho (até 80 caracteres).'; invalid = true }
    else if (r.label.trim().length > 80) { rowErrors[r.key] = 'O texto tem no máximo 80 caracteres.'; invalid = true }
    else if (!r.target) { rowErrors[r.key] = 'Escolha a página do atalho.'; invalid = true }
  })
  if (invalid) return
  busy.value = true
  try {
    await saveShortcuts(rows.value.map((r) => {
      const [collection, slug] = r.target.split('/')
      return { label: r.label.trim(), collection, slug }
    }))
    emit('saved')
    emit('update:visible', false)
  } catch (e) {
    if (e instanceof ApiError) {
      // erros por linha vêm como "items.N"
      let placed = false
      for (const [key, list] of Object.entries(e.errors as Record<string, string[]>)) {
        const m = /^items\.(\d+)$/.exec(key)
        const row = m ? rows.value[Number(m[1])] : undefined
        if (row && list[0]) { rowErrors[row.key] = list[0]; placed = true }
      }
      if (!placed) general.value = (Object.values(e.errors as Record<string, string[]>)[0]?.[0]) ?? e.message
    } else {
      general.value = 'Não foi possível salvar os atalhos agora. Tente de novo.'
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog append-to="self" :visible="visible" modal header="Editar atalhos" :style="{ width: 'min(680px, 94vw)' }" @update:visible="emit('update:visible', $event)">
    <p class="docs-kb-dialog__lead">Cada atalho aparece na página inicial como “Comece pelo que você faz”. Use o texto de quem está lendo: “Configuro integrações”.</p>
    <p v-if="loading" class="docs-kb-state">Carregando…</p>

    <form v-else @submit.prevent="submit">
      <ul class="docs-kb-shortcut-rows">
        <li v-for="(row, i) in rows" :key="row.key">
          <div class="docs-kb-shortcut-row">
            <input v-model="row.label" class="docs-kb-input" type="text" maxlength="80" :aria-label="`Quem sou (atalho ${i + 1})`" placeholder="Quem sou. Ex.: Configuro integrações" />
            <select v-model="row.target" class="docs-kb-input" :aria-label="`Página (atalho ${i + 1})`">
              <option value="" disabled>Escolha a página</option>
              <optgroup v-for="group in options" :key="group.name" :label="group.name">
                <option v-for="p in group.pages" :key="p.value" :value="p.value">{{ p.title }}</option>
              </optgroup>
            </select>
            <div class="docs-kb-shortcut-row__buttons">
              <button type="button" class="docs-kb-btn" :disabled="i === 0" :aria-label="`Subir o atalho ${i + 1}`" title="Subir" @click="move(i, -1)"><i class="pi pi-arrow-up" aria-hidden="true" /></button>
              <button type="button" class="docs-kb-btn" :disabled="i === rows.length - 1" :aria-label="`Descer o atalho ${i + 1}`" title="Descer" @click="move(i, 1)"><i class="pi pi-arrow-down" aria-hidden="true" /></button>
              <button type="button" class="docs-kb-btn docs-kb-btn--danger" :aria-label="`Remover o atalho ${i + 1}`" title="Remover" @click="remove(i)"><i class="pi pi-trash" aria-hidden="true" /></button>
            </div>
          </div>
          <p v-if="rowErrors[row.key]" class="docs-kb-dialog__error" role="alert">{{ rowErrors[row.key] }}</p>
        </li>
      </ul>
      <p v-if="rows.length === 0" class="docs-kb-hint">Nenhum atalho. A seção “Comece pelo que você faz” fica escondida para quem lê.</p>

      <button type="button" class="docs-kb-btn" :disabled="rows.length >= MAX" @click="add"><i class="pi pi-plus" aria-hidden="true" /> Adicionar atalho</button>
      <span class="docs-kb-hint docs-kb-shortcut-count">{{ rows.length }} de {{ MAX }}</span>

      <p v-if="general" class="docs-kb-dialog__error" role="alert">{{ general }}</p>
      <div class="docs-kb-dialog__actions">
        <button type="button" class="docs-kb-btn" @click="emit('update:visible', false)">Cancelar</button>
        <button type="submit" class="docs-kb-btn docs-kb-btn--primary" :disabled="busy">{{ busy ? 'Salvando…' : 'Salvar' }}</button>
      </div>
    </form>
  </Dialog>
</template>
