<script setup lang="ts">
import { nextTick, onMounted, ref, watch } from 'vue'
import { STAGE_TYPE_LABELS } from '@/composables/format'
import DiagramGlyph from './DiagramGlyph.vue'
import type { StageDetails } from './interactions'
import { lastInputWasKeyboard } from './useDiagramView'

const props = defineProps<{ details: StageDetails; /** F05 (board 04a): estado da ação "Perguntar ao agente sobre isto"; ausente não mostra o botão */ ask?: { visible: boolean; disabled: boolean; tip: string } | null }>()
const emit = defineEmits<{ close: []; openStage: []; openForm: []; askAgent: [] }>()

const TYPE_ICONS: Record<string, string> = {
  user_task: 'pi-user', service_task: 'pi-cog', exclusive_gateway: 'pi-code', parallel_gateway: 'pi-plus-circle', timer: 'pi-clock', start: 'pi-play-circle', end: 'pi-stop-circle',
}
const title = ref<HTMLElement>()
const keyboard = ref(false)

// ao abrir, o foco vai para o título; o anel só aparece se a abertura veio do teclado
function focusTitle() {
  keyboard.value = lastInputWasKeyboard()
  void nextTick(() => title.value?.focus({ preventScroll: true }))
}
onMounted(focusTitle)
watch(() => props.details.key, focusTitle)
</script>

<template>
  <aside class="dg-inspector" role="complementary" aria-labelledby="dg-ins-title" @keydown.esc.stop="emit('close')">
    <div class="ins-head">
      <div class="ins-kind">
        <span class="ins-chip"><i class="pi" :class="TYPE_ICONS[details.type]" aria-hidden="true" /><span>{{ STAGE_TYPE_LABELS[details.type] ?? details.type }}<span class="chip-lane"> · {{ details.laneName }}</span></span></span>
        <button class="ins-close" type="button" aria-label="Fechar detalhes" title="Fechar detalhes" @click="emit('close')"><i class="pi pi-times" aria-hidden="true" /></button>
      </div>
      <h3 id="dg-ins-title" ref="title" class="ins-title" :class="{ kbd: keyboard }" tabindex="-1">{{ details.title }}</h3>
      <div v-if="details.number" class="ins-sub">Etapa {{ details.number }} da lista<span class="sub-lane"> · raia <strong>{{ details.laneName }}</strong></span></div>
      <div v-else class="ins-sub sub-lane">Raia <strong>{{ details.laneName }}</strong></div>
      <!-- F05 (board 04a, revisão do Designer): no topo do painel, acima dos detalhes -->
      <button
        v-if="ask?.visible" class="tm-btn ins-ask" :class="{ 'is-disabled': ask.disabled }" type="button" :aria-disabled="ask.disabled ? 'true' : undefined"
        :aria-describedby="ask.tip ? 'dg-ins-ask-tip' : undefined" @click="!ask.disabled && emit('askAgent')"
      ><i class="pi pi-sparkles" aria-hidden="true" /> Perguntar ao agente sobre isto</button>
      <span v-if="ask?.tip" id="dg-ins-ask-tip" class="tm-sr-only">{{ ask.tip }}</span>
    </div>
    <div class="ins-body">
      <section v-if="details.who.length" class="ins-sec">
        <h4>Quem e quando</h4>
        <dl class="ins-kv"><template v-for="row in details.who" :key="row.label"><dt>{{ row.label }}</dt><dd>{{ row.value }}</dd></template></dl>
      </section>
      <section v-if="details.extra" class="ins-sec">
        <h4>{{ details.extra.heading }}</h4>
        <dl class="ins-kv"><template v-for="row in details.extra.rows" :key="row.label"><dt>{{ row.label }}</dt><dd>{{ row.value }}</dd></template></dl>
      </section>
      <section v-if="details.origins.length" class="ins-sec">
        <h4>Chega de</h4>
        <ul class="ins-list">
          <li v-for="(origin, i) in details.origins" :key="i">
            <span class="ic"><DiagramGlyph :kind="origin.glyph" /></span>
            <span>{{ origin.name }}<small v-if="origin.support">{{ origin.support }}</small></span>
          </li>
        </ul>
      </section>
      <section v-if="details.after.length" class="ins-sec">
        <h4>{{ details.afterTitle }}</h4>
        <div class="ins-paths">
          <div v-for="(path, i) in details.after" :key="i" class="ins-path">
            <span class="dot" :class="path.tone" />
            <span>
              <template v-if="path.label"><b>{{ path.label }}</b> → {{ path.destination }}</template>
              <b v-else>{{ path.destination }}</b>
              <small v-if="path.condition">{{ path.condition }}</small>
            </span>
          </div>
        </div>
      </section>
    </div>
    <div class="ins-foot">
      <button class="tm-btn primary" type="button" @click="emit('openStage')"><i class="pi pi-sliders-h" aria-hidden="true" /> Abrir etapa</button>
      <button v-if="details.canOpenForm" class="tm-btn" type="button" @click="emit('openForm')"><i class="pi pi-file-edit" aria-hidden="true" /> Abrir formulário</button>
    </div>
  </aside>
</template>

<style scoped>
.ins-head .tm-btn.ins-ask { margin-top: 10px; width: 100%; justify-content: center; }
.ins-head .tm-btn.ins-ask.is-disabled, .ins-head .tm-btn.ins-ask[aria-disabled='true'] { opacity: 0.55; cursor: not-allowed; }
</style>
