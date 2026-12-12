<script setup lang="ts">
import { ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { getCollection } from '@/docsKnowledge/api'

// /docs/:coleção abre a primeira página da documentação (o menu lateral lista as demais)
const route = useRoute()
const router = useRouter()
const state = ref<'loading' | 'empty' | 'missing'>('loading')
let request = 0

async function open() {
  const current = ++request
  state.value = 'loading'
  try {
    const data = await getCollection(route.params.collectionSlug as string)
    if (current !== request) return
    const first = data.groups.find((g) => g.pages.length > 0)?.pages[0]
    if (!first) {
      state.value = 'empty'
      document.title = `${data.collection.name} · Base de conhecimento`
      return
    }
    await router.replace({ name: 'docs-knowledge-page', params: { collectionSlug: data.collection.slug, slug: first.slug } })
  } catch {
    if (current === request) state.value = 'missing'
  }
}

watch(() => route.params.collectionSlug, open, { immediate: true })
</script>

<template>
  <div class="docs-kb-page">
    <p v-if="state === 'loading'" class="docs-kb-state">Carregando…</p>
    <div v-else class="docs-kb-state" role="alert">
      <h1 class="docs-title">{{ state === 'empty' ? 'Documentação sem páginas' : 'Documentação não encontrada' }}</h1>
      <p v-if="state === 'empty'">Esta documentação ainda não tem páginas.</p>
      <p v-else>Esta documentação não existe ou foi removida.</p>
      <RouterLink :to="{ name: 'docs-knowledge-home' }">Voltar à Base de conhecimento</RouterLink>
    </div>
  </div>
</template>
