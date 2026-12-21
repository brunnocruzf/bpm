<script setup lang="ts">
/** Modal "Ficha do processo": leitura focada do documento + tabela de atividades + riscos e botão PDF (texto). */
import { computed } from 'vue'
import Dialog from 'primevue/dialog'
import FlowIcon from '@/components/flowIcon/FlowIcon.vue'
import { fmtDateOnly } from '@/composables/format'
import type { DiagramElementInfo } from './docBpmnModule'
import type { DocElement, DocItem, DocProfile } from './types'

const props = defineProps<{
  visible: boolean
  item: DocItem
  profile: DocProfile
  elements: DiagramElementInfo[]
  elementDocs: Record<string, DocElement>
  versionLabel: string
  svgPreview?: string | null
}>()

const emit = defineEmits<{
  'update:visible': [v: boolean]
  exportPdf: []
}>()

const activities = computed(() => props.elements.filter((e) => e.isActivity))
const previewSrc = computed(() => (props.svgPreview ? `data:image/svg+xml;charset=utf-8,${encodeURIComponent(props.svgPreview)}` : null))
</script>

<template>
  <Dialog
    :visible="visible"
    modal
    header="Ficha do processo"
    :style="{ width: 'min(940px, 96vw)' }"
    @update:visible="(v: boolean) => emit('update:visible', v)"
  >
    <div class="dx-ficha">
      <header class="dx-ficha-head">
        <div class="tm-flow-icon"><FlowIcon :icon="item.icon" :size="20" /></div>
        <div>
          <h2>{{ item.name }}</h2>
          <div class="dx-codeline">
            <code v-if="profile.code">{{ profile.code }}</code>
            <span v-if="profile.code">·</span>
            <span>{{ item.area }}</span>
            <span>·</span>
            <span>{{ versionLabel }}</span>
          </div>
        </div>
      </header>

      <dl class="tm-kv dx-ficha-kv">
        <dt>Dono</dt>
        <dd><span v-if="item.owner">{{ item.owner.name }}</span><em v-else class="miss">Falta definir</em></dd>
        <dt>Mapeamento</dt>
        <dd>{{ profile.mapping === 'as-is' ? 'Como é hoje (as-is)' : profile.mapping === 'to-be' ? 'Como deve ser (to-be)' : '—' }}</dd>
        <dt>Próxima revisão</dt>
        <dd>{{ fmtDateOnly(profile.nextReviewOn) }}</dd>
        <dt>Áreas envolvidas</dt>
        <dd>{{ profile.involvedAreas.join(', ') || '—' }}</dd>
      </dl>

      <div class="dx-ficha-cols">
        <section>
          <h3>Objetivo</h3>
          <p v-if="profile.objective">{{ profile.objective }}</p>
          <p v-else><em class="miss">Falta preencher</em></p>

          <h3>Escopo</h3>
          <p v-if="profile.scope">{{ profile.scope }}</p>
          <p v-else><em class="miss">Falta preencher</em></p>

          <h3>Gatilho e entradas</h3>
          <p>{{ profile.trigger || '—' }}</p>

          <h3>Saídas e resultados</h3>
          <p>{{ profile.outputs || '—' }}</p>
        </section>

        <section>
          <h3>Diagrama</h3>
          <!-- O SVG tem nomes digitados por pessoas: vai como imagem, que nunca executa script (nada de v-html). -->
          <div v-if="previewSrc" class="dx-thumb"><img :src="previewSrc" alt="Desenho do diagrama BPMN" /></div>
          <div v-else class="tm-empty" style="padding:20px"><span>Sem diagrama desenhado ainda</span></div>

          <h3>Regras e normas</h3>
          <p>{{ profile.rules || '—' }}</p>

          <h3>Indicadores e metas</h3>
          <p>{{ profile.kpis || '—' }}</p>

          <h3>Sistemas</h3>
          <div v-if="profile.systems.length" class="dx-chips">
            <span v-for="s in profile.systems" :key="s" class="dx-chip">{{ s }}</span>
          </div>
          <p v-else>—</p>
        </section>
      </div>

      <template v-if="activities.length">
        <h3 class="dx-ficha-h">Atividades ({{ activities.length }})</h3>
        <div class="tm-table-wrap" style="border:1px solid var(--line);border-radius:8px">
          <table class="tm-table">
            <thead>
              <tr><th>Atividade</th><th>Responsável</th><th>Descrição</th><th>Sistemas</th></tr>
            </thead>
            <tbody>
              <tr v-for="a in activities" :key="a.id">
                <td><b>{{ a.name || a.typeLabel }}</b></td>
                <td>{{ elementDocs[a.id]?.responsible || (a.laneName ? `Raia ${a.laneName}` : '—') }}</td>
                <td>
                  <span v-if="(elementDocs[a.id]?.description ?? a.documentation).trim()">
                    {{ elementDocs[a.id]?.description ?? a.documentation }}
                  </span>
                  <em v-else class="miss">Falta preencher</em>
                </td>
                <td>{{ (elementDocs[a.id]?.systems ?? []).join(', ') || '—' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </template>

      <template v-if="profile.risks.length">
        <h3 class="dx-ficha-h">Riscos e controles</h3>
        <ul class="dx-pairs">
          <li v-for="(r, i) in profile.risks" :key="i"><b>{{ r.risk }}</b><span>{{ r.control }}</span></li>
        </ul>
      </template>

      <template v-if="profile.glossary.length">
        <h3 class="dx-ficha-h">Glossário</h3>
        <ul class="dx-pairs">
          <li v-for="(g, i) in profile.glossary" :key="i"><b>{{ g.term }}</b><span>{{ g.definition }}</span></li>
        </ul>
      </template>
    </div>

    <template #footer>
      <button type="button" class="tm-btn" @click="emit('exportPdf')">
        <i class="pi pi-file-pdf" aria-hidden="true" /> PDF (texto)
      </button>
      <button type="button" class="tm-btn primary" @click="emit('update:visible', false)">Fechar</button>
    </template>
  </Dialog>
</template>

<style scoped>
.dx-ficha { display: grid; gap: 14px; font-size: 13px; color: #2d4153; }
.dx-ficha-head { display: flex; align-items: center; gap: 12px; }
.dx-ficha-head h2 { margin: 0 0 3px; font-size: 18px; color: #1f2d3b; }
.dx-codeline { display: flex; align-items: center; gap: 6px; font-size: 12px; color: #6b7a8a; flex-wrap: wrap; }
.dx-codeline code { background: #eef3f6; color: #2d4153; padding: 1px 6px; border-radius: 4px; font-weight: 700; }
.dx-ficha-kv { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px 14px; padding: 10px 12px; border-radius: 8px; background: #fafcfd; border: 1px solid #edf1f4; }
@media (max-width: 720px) { .dx-ficha-kv { grid-template-columns: 1fr 1fr; } }
.dx-ficha-cols { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; }
@media (max-width: 720px) { .dx-ficha-cols { grid-template-columns: 1fr; } }
.dx-ficha h3 { margin: 12px 0 4px; font-size: 11px; letter-spacing: .07em; text-transform: uppercase; color: #5d6d7e; font-weight: 750; }
.dx-ficha section > h3:first-child { margin-top: 0; }
.dx-ficha p { margin: 0 0 8px; line-height: 1.5; white-space: pre-line; }
.dx-thumb { border: 1px solid #e4eaf0; border-radius: 8px; padding: 8px; background: #fbfcfd; max-height: 220px; overflow: hidden; }
.dx-thumb img { width: 100%; height: auto; max-height: 200px; object-fit: contain; display: block; }
.miss { color: #9c3d3d; font-style: italic; }
.dx-chips { display: flex; flex-wrap: wrap; gap: 5px; }
.dx-chip { padding: 2px 8px; border-radius: 999px; background: #eef3f6; font-size: 11.5px; }
.dx-ficha-h { margin: 4px 0 0; }
.dx-pairs { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; }
.dx-pairs li { padding: 8px 10px; border-radius: 7px; background: #f6f8fa; display: grid; gap: 2px; }
.dx-pairs b { color: #22313f; }
</style>
