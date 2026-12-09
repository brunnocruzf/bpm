<script setup lang="ts">
import { computed } from 'vue'
import type { CatalogItem } from '@/api/types'
import UserAvatar from '@/components/UserAvatar.vue'
import FlowIcon from '@/components/flowIcon/FlowIcon.vue'
import { useSession } from '@/stores/session'
import { fmtDayNum, fmtTime } from '@/composables/format'

/** Cartão de um fluxo em construção (rascunho): nunca publicado, ou publicado com nova versão em edição */
const props = defineProps<{ flow: CatalogItem; photo?: string | null; releasing?: boolean }>()
const emit = defineEmits<{ release: []; remove: [] }>()
const session = useSession()
const f = computed(() => props.flow)
const version = computed(() => f.value.draftVersion ?? f.value.latestVersion?.version ?? 1)
/** nunca publicado × publicado com nova versão em edição */
const origin = computed(() => (f.value.publishedVersion ? `Em uso: v${f.value.publishedVersion.version} publicada` : 'Nunca publicado'))
const canEdit = computed(() => session.can('design') || session.can('publish'))
const canDelete = computed(() => session.can('design') && !f.value.publishedVersion && !f.value.instances)
</script>

<template>
  <article class="di" :data-flow-key="f.key">
    <div class="di-head">
      <div class="tm-flow-icon di-ico"><FlowIcon :icon="f.icon" /></div>
      <div class="di-info">
        <div class="di-top">
          <div class="tm-flow-title ell" :title="f.name">{{ f.name }}</div>
          <span class="tm-pill amber">● v{{ version }} rascunho</span>
        </div>
        <div class="tm-flow-sub">{{ f.category }} · {{ origin }} · {{ fmtDayNum(f.updatedAt) }}</div>
      </div>
    </div>
    <div class="di-foot">
      <div v-if="f.draftEditor?.name" class="who">
        <UserAvatar :name="f.draftEditor.name" :size="26" :src="photo" />
        <div class="who-text"><b>{{ f.draftEditor.mine ? 'Você' : f.draftEditor.name }}</b><small>desde {{ fmtTime(f.draftEditor.since) }}<template v-if="f.draftEditor.mine"> · <button class="tm-link-btn release" type="button" :disabled="releasing" :aria-label="`Liberar a edição de ${f.name}`" @click="emit('release')">Liberar</button></template></small></div>
      </div>
      <span v-else class="tm-muted" title="Ninguém está editando">—</span>
      <div class="acts">
        <RouterLink v-if="canEdit" class="tm-btn small" :to="{ name: 'flow-editor', params: { flowKey: f.key } }"><i class="pi pi-pencil" /> Continuar editando</RouterLink>
        <button v-if="canDelete" v-tooltip.top="'Excluir fluxo em rascunho'" class="tm-btn small icon danger" type="button" :aria-label="`Excluir fluxo ${f.name}`" @click="emit('remove')"><i class="pi pi-trash" /></button>
      </div>
    </div>
  </article>
</template>

<style scoped>
.di { display: grid; gap: 8px; min-width: 0; padding: 12px 14px; border: 1px dashed #e3c48e; border-radius: 10px; background: #fffdf8; }
.di-head { display: flex; align-items: flex-start; gap: 10px; min-width: 0; }
/* caixa de 32 px à esquerda, no topo: ocupa a altura do título + linha de apoio e não altera o tamanho do cartão */
.di .di-ico { width: 32px; height: 32px; border-radius: 8px; }
.di-info { display: grid; gap: 8px; flex: 1; min-width: 0; }
.di-top { display: flex; align-items: center; justify-content: space-between; gap: 8px; min-width: 0; }
.di-foot { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; }
.ell { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; }
.acts { display: flex; gap: 6px; align-items: center; margin-left: auto; }
.who { display: flex; gap: 8px; align-items: center; min-width: 0; }
.who-text { min-width: 0; }
.who b, .who small { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.who b { color: #2c3e50; font-size: 12px; line-height: 1.2; }
.who small { color: #7b8896; font-size: 11px; line-height: 1.3; }
.release { font-size: 11px; }
</style>
