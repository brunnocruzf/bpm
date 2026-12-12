<script setup lang="ts">
/** Publicação de fluxos (M24): segregação entre quem altera o rascunho e quem o publica. */
import { onMounted, ref, watch } from 'vue'
import { useSetting } from '@/composables/useSetting'
import SettingHeader from '@/components/settings/SettingHeader.vue'

const emit = defineEmits<{ changed: [] }>()
const { setting, saving, err, load, save } = useSetting<{ requireDistinctPublisher: boolean }>('publishing')
const requireDistinct = ref(false)

watch(setting, () => {
  requireDistinct.value = !!setting.value?.value?.requireDistinctPublisher
})
onMounted(load)

async function submit() {
  if (await save({ requireDistinctPublisher: requireDistinct.value })) emit('changed')
}
</script>

<template>
  <SettingHeader :setting="setting" title="Publicação de fluxos" subtitle="Quem pode colocar no ar uma versão nova de um fluxo." />
  <section class="tm-panel">
    <div class="tm-panel-body">
      <label class="check">
        <input v-model="requireDistinct" type="checkbox" />
        <span>
          <strong>Exigir que outra pessoa publique</strong>
          <span class="tm-hint">Quem alterou qualquer coisa no rascunho desde a última publicação não consegue publicá-lo; outra pessoa com permissão de publicar precisa fazer isso. Vale na hora, inclusive para rascunhos em andamento.</span>
        </span>
      </label>
      <div v-if="err('requireDistinctPublisher')" class="tm-hint err">{{ err('requireDistinctPublisher') }}</div>
      <p class="tm-hint">A mudança desta regra fica registrada na auditoria.</p>
      <div class="tm-actions"><button class="tm-btn primary" :disabled="saving" @click="submit">Salvar</button></div>
    </div>
  </section>
</template>

<style scoped>
.check { display: flex; gap: 10px; align-items: flex-start; font-size: 13px; margin-bottom: 10px; color: #2c3e50; }
.check input { margin-top: 3px; }
.check .tm-hint { display: block; margin-top: 4px; max-width: 640px; }
.err { color: var(--red); }
</style>
