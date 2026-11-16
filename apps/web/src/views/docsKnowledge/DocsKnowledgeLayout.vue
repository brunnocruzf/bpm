<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, RouterView, useRoute } from 'vue-router'
import { auth } from '@/auth'
import { useDocsAdmin } from '@/docsKnowledge/useDocsAdmin'
import { useBranding } from '@/stores/branding'
import Button from 'primevue/button'
import KnowledgeSidebar from '@/components/docsKnowledge/KnowledgeSidebar.vue'
import '@/styles/docs.scss'
import '@/styles/docsKnowledge.scss'
import '@/styles/docsKnowledgeEditor.scss'

const brand = useBranding()
const { session, ensureSession, isAdmin } = useDocsAdmin()
const route = useRoute()

const THEME_KEY = 'bpm-docs-theme'
const dark = ref(localStorage.getItem(THEME_KEY) === 'dark')
watch(dark, (value) => localStorage.setItem(THEME_KEY, value ? 'dark' : 'light'))

// o portal é público: reconhece a sessão quando existe, sem exigir login
onMounted(() => {
  void ensureSession()
})

// só quem edita a documentação (Bpm.Admin) recebe a etiqueta "Admin"
const loginTarget = computed(() => ({ name: auth.loginRoute(), query: { redirect: route.fullPath } }))

// a barra lateral é da coleção aberta; a home e a busca ocupam a largura toda
const hasMenu = computed(() => typeof route.params.collectionSlug === 'string' && !route.meta.editor)

// em telas estreitas o menu vira gaveta; fecha ao navegar
const menuOpen = ref(false)
watch(() => route.fullPath, () => { menuOpen.value = false })
</script>

<template>
  <div class="docs-root docs-kb-root" :class="{ 'docs-root--dark': dark, 'docs-kb-root--menu': menuOpen }">
    <a class="docs-kb-skip" href="#docs-kb-content">Pular para o conteúdo</a>
    <header class="docs-header">
      <div class="docs-kb-header__left">
        <Button
          v-if="hasMenu"
          class="docs-kb-menu-button"
          icon="pi pi-bars"
          text
          rounded
          :aria-label="menuOpen ? 'Fechar o menu' : 'Abrir o menu'"
          :aria-expanded="menuOpen"
          @click="menuOpen = !menuOpen"
        />
        <RouterLink class="docs-brand" :to="{ name: 'docs-knowledge-home' }">
          <i class="pi pi-book" aria-hidden="true" />
          <span>{{ brand.branding.appName }} <span class="docs-kb-brand__sub">— Base de conhecimento</span></span>
        </RouterLink>
      </div>
      <div class="docs-header__actions">
        <RouterLink class="docs-header__link docs-kb-open-bpm" to="/">Abrir o BPM</RouterLink>
        <span v-if="session.me" class="docs-kb-user">
          <span class="docs-kb-user__name">{{ session.me.name }}</span>
          <span v-if="isAdmin" class="docs-kb-badge">Admin</span>
        </span>
        <RouterLink v-else class="docs-kb-login" :to="loginTarget">
          <i class="pi pi-sign-in" aria-hidden="true" />
          <span>Entrar<span class="docs-kb-login__long"> para editar</span></span>
        </RouterLink>
        <Button
          :icon="dark ? 'pi pi-sun' : 'pi pi-moon'"
          text
          rounded
          :aria-label="dark ? 'Usar tema claro' : 'Usar tema escuro'"
          @click="dark = !dark"
        />
      </div>
    </header>
    <!-- celular: o cabeçalho só comporta o nome, "Entrar" e o tema; "Abrir o BPM" desce para uma segunda linha -->
    <div class="docs-kb-subbar">
      <RouterLink to="/">Abrir o BPM <i class="pi pi-arrow-right" aria-hidden="true" /></RouterLink>
    </div>
    <div class="docs-body" :class="{ 'docs-kb-body--bare': !hasMenu }">
      <KnowledgeSidebar v-if="hasMenu" />
      <div v-if="hasMenu && menuOpen" class="docs-kb-backdrop" @click="menuOpen = false" />
      <main id="docs-kb-content" class="docs-main docs-kb-main" :class="{ 'docs-kb-main--editor': !!route.meta.editor }" tabindex="-1">
        <RouterView />
      </main>
    </div>
  </div>
</template>
