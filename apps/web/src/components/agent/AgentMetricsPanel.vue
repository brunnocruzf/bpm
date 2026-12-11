<script setup lang="ts">
/**
 * "Medição do agente" (F01, boards 01a e 01b): resultado dos pedidos num período, só números.
 * F07 (boards 19 e 19b): cache e contexto, ferramentas e autocorreção e aplicação automática, abaixo das tabelas.
 * Só aparece para quem abre as Configurações do agente (settings.manage). Nenhum texto de pedido ou de resposta chega aqui.
 */
import { computed, onMounted, ref, watch } from 'vue'
import { ApiError, errorMessage } from '@/api/http'
import type { AiAgentMetrics, AiApplyMode } from '@/api/types'
import { agentApi, PROVIDER_LABEL } from '@/composables/aiAgent'
import {
  cachePriceMissing, dayBr, dayShort, extendedMetrics, fillDays, fmtDuration, fmtInt, fmtMoney, fmtPct, fmtTokens, hasExtendedMetrics, isoDay, MAX_RANGE_DAYS, modelLabel, PRESETS,
  presetRange, rangeError, toolLabel,
} from '@/composables/aiMetrics'

/** applyMode e os preços de cache vêm da configuração salva: mudam o texto da aplicação automática e o aviso de custo do cache */
const props = defineProps<{ demo?: boolean; refreshKey?: number; applyMode?: AiApplyMode; cacheReadPrice?: number | null; cacheWritePrice?: number | null }>()
const emit = defineEmits<{ price: []; cachePrice: [] }>()

type Mode = 7 | 30 | 90 | 'custom'
const mode = ref<Mode>(30)
const customFrom = ref('')
const customTo = ref('')
const customError = ref('')
const range = ref(presetRange(30))
const data = ref<AiAgentMetrics | null>(null)
const loading = ref(false)
const failed = ref('')
const asTable = ref(false)
let seq = 0

const empty = computed(() => !!data.value && data.value.totals.requests === 0)
const noPrice = computed(() => !!data.value && !data.value.cost)
const days = computed(() => (data.value ? fillDays(data.value) : []))
const maxDay = computed(() => Math.max(1, ...days.value.map((d) => d.requests)))
const maxReason = computed(() => Math.max(1, ...(data.value?.topRejections.map((r) => r.count) ?? [1])))
const t = computed(() => data.value?.totals)
const axis = computed(() => {
  const list = days.value
  if (list.length < 2) return list.map((d) => dayShort(d.date))
  const idx = [0, Math.round((list.length - 1) / 3), Math.round(((list.length - 1) * 2) / 3), list.length - 1]
  return [...new Set(idx)].map((i) => dayShort(list[i].date))
})
const periodText = computed(() => `${dayBr(range.value.from)} a ${dayBr(range.value.to)} · no máximo ${MAX_RANGE_DAYS} dias`)
const chartLabel = computed(() => `Pedidos por dia, de ${dayBr(range.value.from)} a ${dayBr(range.value.to)}, com a parte aplicada em destaque`)
const customLive = computed(() => rangeError(customFrom.value, customTo.value))
const hasDemo = computed(() => !!props.demo)
const ext = computed(() => (data.value && hasExtendedMetrics(data.value) ? extendedMetrics(data.value) : null))
const cacheNoPrice = computed(() => !!ext.value && cachePriceMissing(ext.value, { read: props.cacheReadPrice, write: props.cacheWritePrice }))
const maxTool = computed(() => Math.max(1, ...(ext.value?.topTools.map((x) => x.count) ?? [1])))
const plural = (n: number, one: string, many: string) => `${fmtInt(n)} ${n === 1 ? one : many}`
const autoCaption = computed(() => {
  if (props.applyMode !== 'confirm') return 'só texto'
  return ext.value?.autoApplied ? 'o modo agora é Confirmar sempre' : 'o modo é Confirmar sempre'
})

async function load() {
  if (props.demo) return
  const mine = ++seq
  loading.value = true
  failed.value = ''
  try {
    const result = await agentApi.metrics(range.value)
    if (mine === seq) data.value = result
  } catch (e) {
    if (mine !== seq) return
    data.value = null
    // 422 do período (mais de 400 dias): a mensagem do servidor fica ao lado das datas
    if (e instanceof ApiError && e.status === 422 && mode.value === 'custom') customError.value = e.errors.from?.[0] ?? e.errors.to?.[0] ?? e.message
    else failed.value = errorMessage(e)
  } finally { if (mine === seq) loading.value = false }
}

function pick(next: Mode) {
  mode.value = next
  customError.value = ''
  if (next === 'custom') {
    if (!customFrom.value) { customFrom.value = range.value.from; customTo.value = range.value.to }
    return
  }
  range.value = presetRange(next)
  void load()
}
function applyCustom() {
  const err = rangeError(customFrom.value, customTo.value)
  customError.value = err
  if (err) return
  range.value = { from: customFrom.value, to: customTo.value }
  void load()
}
watch([customFrom, customTo], () => { customError.value = '' })
watch(() => props.refreshKey, () => { void load() })
onMounted(load)
const today = isoDay(new Date())
</script>

<template>
  <section class="tm-panel" aria-labelledby="mp-title">
    <div class="tm-panel-head">
      <div>
        <div id="mp-title" class="tm-panel-title">Medição do agente</div>
        <div class="tm-panel-caption">Resultado dos pedidos no período. Só números: nenhum texto de pedido ou de resposta entra aqui, e a medição continua depois de as conversas serem apagadas.</div>
      </div>
    </div>
    <div class="tm-panel-body mp-body">
      <div v-if="hasDemo" class="tm-note info" role="status">
        <i class="pi pi-info-circle" aria-hidden="true" />
        <div><b>Na demonstração o agente não responde.</b><br />A medição fica vazia, como o uso do dia. Para medir, use o ambiente com provedor ligado.</div>
      </div>
      <template v-else>
        <div class="mp-toolbar">
          <div class="mp-seg" role="group" aria-label="Período">
            <button v-for="d in PRESETS" :key="d" type="button" :class="{ on: mode === d }" :aria-pressed="mode === d" @click="pick(d)">{{ d }} dias</button>
            <button type="button" :class="{ on: mode === 'custom' }" :aria-pressed="mode === 'custom'" @click="pick('custom')">Personalizado</button>
          </div>
          <span class="mp-muted">{{ periodText }}</span>
          <span class="mp-grow" />
          <button class="tm-btn small" type="button" :disabled="loading" @click="load"><i :class="loading ? 'pi pi-spin pi-spinner' : 'pi pi-refresh'" aria-hidden="true" /> Atualizar</button>
        </div>

        <div v-if="mode === 'custom'" class="mp-custom">
          <div class="tm-field"><label for="mp-from">De</label><input id="mp-from" v-model="customFrom" type="date" :max="today" /></div>
          <div class="tm-field"><label for="mp-to">Até</label><input id="mp-to" v-model="customTo" type="date" :max="today" :aria-invalid="!!(customError || customLive)" aria-describedby="mp-range-err" /></div>
          <button class="tm-btn small" type="button" :disabled="!!customLive" @click="applyCustom">Aplicar</button>
          <div id="mp-range-err" class="tm-hint mp-err" role="alert">{{ customError || customLive }}</div>
        </div>

        <div v-if="loading && !data" role="status" aria-live="polite">
          <span class="mp-muted">Carregando a medição…</span>
          <div class="mp-kpis mp-kpis-sk" aria-hidden="true">
            <div v-for="n in 4" :key="n" class="mp-kpi"><span class="mp-sk" style="width:70%" /><span class="mp-sk" style="height:22px;width:50%;margin-top:6px" /></div>
          </div>
        </div>

        <div v-else-if="failed" class="tm-note err" role="alert">
          <i class="pi pi-times-circle" aria-hidden="true" />
          <div><b>Não foi possível carregar a medição.</b><br />Nada foi alterado. Tente de novo em instantes.<div style="margin-top:8px"><button class="tm-btn small" type="button" @click="load"><i class="pi pi-refresh" aria-hidden="true" /> Tentar de novo</button></div></div>
        </div>

        <div v-else-if="empty" class="mp-empty">
          <h3><i class="pi pi-chart-bar" aria-hidden="true" /> Ainda não há pedidos neste período</h3>
          <p>Escolha um período maior ou espere os primeiros pedidos ao agente. A medição conta pedidos feitos depois de o agente ser ligado.</p>
        </div>

        <template v-else-if="data && t">
          <div class="mp-kpis" :aria-busy="loading">
            <div class="mp-kpi"><span>Pedidos ao agente</span><b>{{ fmtInt(t.requests) }}</b><small>{{ fmtInt(t.answered) }} respondidos pelo provedor</small></div>
            <div class="mp-kpi"><span>Propostas aplicadas</span><b>{{ fmtPct(data.rates.applyRate) }}</b><small>{{ fmtInt(t.applied) }} de {{ fmtInt(t.proposals) }} propostas</small></div>
            <div class="mp-kpi"><span>Desfeitas logo depois</span><b>{{ fmtPct(data.rates.undoRate) }}</b><small>{{ fmtInt(t.undone) }} de {{ fmtInt(t.applied) }} aplicadas</small></div>
            <div class="mp-kpi"><span>Recusadas pelo validador</span><b>{{ fmtPct(data.rates.invalidRate) }}</b><small>{{ fmtInt(t.invalid) }} de {{ fmtInt(t.answered) }} respondidos</small></div>
            <div class="mp-kpi"><span>Tempo de resposta (p50)</span><b>{{ fmtDuration(data.latencyMs.p50) }}</b><small>p95: {{ fmtDuration(data.latencyMs.p95) }} · estimativa por faixa</small></div>
            <div class="mp-kpi"><span>Tokens de entrada</span><b>{{ fmtTokens(data.tokens.input) }}</b><small>saída: {{ fmtTokens(data.tokens.output) }}</small></div>
            <div class="mp-kpi" :class="{ dash: noPrice }"><span>Custo estimado</span><b>{{ fmtMoney(data.cost) }}</b><small>{{ noPrice ? 'Sem preço informado' : 'com o preço informado abaixo' }}</small></div>
          </div>
          <div v-if="noPrice" class="tm-note info" role="status">
            <i class="pi pi-info-circle" aria-hidden="true" />
            <div>O custo só é calculado com o preço do provedor. <button class="tm-link-btn" type="button" @click="emit('price')">Informar preço</button> leva ao campo em “Limites, guarda das conversas e preços”.</div>
          </div>

          <div>
            <div class="mp-cap">Pedidos por dia</div>
            <template v-if="!asTable">
              <div class="mp-bars" :class="{ dense: days.length > 120 }" role="img" :aria-label="chartLabel">
                <i v-for="d in days" :key="d.date" :style="{ height: `${Math.max(d.requests ? 4 : 0, Math.round((d.requests / maxDay) * 100))}%` }" :title="`${dayBr(d.date)}: ${d.requests} ${d.requests === 1 ? 'pedido' : 'pedidos'}`">
                  <b :style="{ height: `${d.requests ? Math.round((d.applied / d.requests) * 100) : 0}%` }" />
                </i>
              </div>
              <div class="mp-axis" aria-hidden="true"><span v-for="a in axis" :key="a">{{ a }}</span></div>
            </template>
            <div v-else class="mp-scroll">
              <table class="mp-tbl">
                <caption class="tm-sr-only">{{ chartLabel }}</caption>
                <thead><tr><th scope="col">Dia</th><th scope="col" class="n">Pedidos</th><th scope="col" class="n">Com proposta aplicada</th></tr></thead>
                <tbody><tr v-for="d in days.filter((x) => x.requests)" :key="d.date"><td>{{ dayBr(d.date) }}</td><td class="n">{{ fmtInt(d.requests) }}</td><td class="n">{{ fmtInt(d.applied) }}</td></tr></tbody>
              </table>
            </div>
            <div class="mp-leg">
              <span v-if="!asTable"><i class="mp-sw base" />Pedidos</span>
              <span v-if="!asTable"><i class="mp-sw brand" />Com proposta aplicada</span>
              <button class="tm-link-btn" type="button" :aria-pressed="asTable" @click="asTable = !asTable">{{ asTable ? 'Ver como gráfico' : 'Ver como tabela' }}</button>
            </div>
          </div>

          <div class="mp-cols">
            <div>
              <div class="mp-cap">Por modelo</div>
              <div class="mp-scroll">
                <table class="mp-tbl">
                  <thead><tr><th scope="col">Provedor · modelo</th><th scope="col" class="n">Pedidos</th><th scope="col" class="n">Aplicadas</th><th scope="col" class="n">Recusadas</th><th scope="col" class="n">Tempo médio</th><th scope="col" class="n">Custo</th></tr></thead>
                  <tbody>
                    <tr v-for="(m, i) in data.byModel" :key="`${m.provider}-${m.model}-${i}`">
                      <td>{{ modelLabel(m.provider, m.model, PROVIDER_LABEL) }}</td>
                      <td class="n">{{ fmtInt(m.requests) }}</td><td class="n">{{ fmtPct(m.applyRate) }}</td><td class="n">{{ fmtPct(m.invalidRate) }}</td>
                      <td class="n">{{ fmtDuration(m.avgLatencyMs) }}</td><td class="n">{{ fmtMoney(m.cost) }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
            <div>
              <div class="mp-cap">Por versão do prompt</div>
              <div class="mp-scroll">
                <table class="mp-tbl">
                  <thead><tr><th scope="col">Versão</th><th scope="col" class="n">Pedidos</th><th scope="col" class="n">Aplicadas</th><th scope="col" class="n">Recusadas</th></tr></thead>
                  <tbody>
                    <tr v-for="(v, i) in data.byPromptVersion" :key="`${v.promptVersion}-${i}`">
                      <td><code v-if="v.promptVersion">{{ v.promptVersion }}</code><span v-else class="mp-muted">Antes da medição</span></td>
                      <td class="n">{{ fmtInt(v.requests) }}</td><td class="n">{{ fmtPct(v.applyRate) }}</td><td class="n">{{ fmtPct(v.invalidRate) }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
              <p class="mp-muted mp-note">Use esta tabela para comparar uma mudança de prompt: a versão nova entra na linha de cima.</p>
            </div>
          </div>

          <div>
            <div class="mp-cap">Motivos de recusa mais frequentes</div>
            <p v-if="!data.topRejections.length" class="mp-muted">Nenhuma proposta foi recusada pelo validador neste período.</p>
            <template v-else>
              <ul class="mp-reasons">
                <li v-for="(r, i) in data.topRejections" :key="i">
                  <div>{{ r.message }}<div class="bar"><i :style="{ width: `${Math.round((r.count / maxReason) * 100)}%` }" /></div></div>
                  <b>{{ fmtInt(r.count) }}</b>
                </li>
              </ul>
              <p class="mp-muted mp-note">Os nomes entre aspas são trocados por “…” antes de agrupar.</p>
            </template>
          </div>

          <template v-if="ext">
            <div v-if="ext.quiet" class="mp-empty">
              <h3><i class="pi pi-chart-bar" aria-hidden="true" /> Sem chamadas de ferramenta nem correções</h3>
              <p>Nenhum pedido do período usou cache, compactação do contexto, ferramenta ou autocorreção. Quando houver, os blocos aparecem aqui.</p>
            </div>
            <template v-else>
              <div>
                <div class="mp-cap">Cache e tamanho do contexto</div>
                <div class="mp-kpis">
                  <div class="mp-kpi" :class="{ dash: ext.cacheHitRate == null }"><span>Acerto do cache</span><b>{{ fmtPct(ext.cacheHitRate) }}</b><small>{{ ext.cacheHitRate == null ? 'sem uso de cache' : 'leituras de cache ÷ entrada' }}</small></div>
                  <div class="mp-kpi"><span>Tokens lidos do cache</span><b>{{ fmtTokens(ext.cacheRead) }}</b><small>escritos: {{ fmtTokens(ext.cacheWrite) }}</small></div>
                  <div class="mp-kpi" :class="{ dash: ext.contextAvg == null }"><span>Contexto médio (tokens)</span><b>{{ ext.contextAvg == null ? '—' : fmtTokens(ext.contextAvg) }}</b><small>{{ ext.contextMax == null ? 'sem medição' : `máximo: ${fmtTokens(ext.contextMax)}` }}</small></div>
                  <div class="mp-kpi"><span>Pedidos compactados</span><b>{{ fmtInt(ext.compacted) }}</b><small>de {{ plural(t.requests, 'pedido', 'pedidos') }}</small></div>
                  <div v-if="cacheNoPrice" class="mp-kpi dash"><span>Custo do cache</span><b>—</b><small>sem preço de cache</small></div>
                </div>
                <!-- sem nenhum preço, o aviso de cima ("Informar preço") já leva aos mesmos campos -->
                <div v-if="cacheNoPrice && !noPrice" class="tm-note info mp-gap" role="status">
                  <i class="pi pi-info-circle" aria-hidden="true" />
                  <div>O custo do cache só é calculado com o preço de leitura e de escrita. <button class="tm-link-btn" type="button" @click="emit('cachePrice')">Informar preço de cache</button></div>
                </div>
              </div>

              <div>
                <div class="mp-cap">Ferramentas e autocorreção</div>
                <div class="mp-cols even">
                  <div class="mp-pair">
                    <div class="mp-kpi"><span>Chamadas de ferramenta</span><b>{{ fmtInt(ext.toolCalls) }}</b><small>em {{ plural(t.requests, 'pedido', 'pedidos') }} no período</small></div>
                    <div class="mp-kpi" :class="{ dash: ext.correctionRate == null }">
                      <span>Correções que deram certo</span><b>{{ fmtPct(ext.correctionRate) }}</b>
                      <small>{{ ext.correctionRate == null ? 'sem autocorreção' : plural(ext.selfCorrected, 'resposta corrigida', 'respostas corrigidas') }}</small>
                    </div>
                  </div>
                  <div>
                    <div class="mp-cap">Ferramentas mais usadas</div>
                    <p v-if="!ext.topTools.length" class="mp-muted">Nenhuma ferramenta foi chamada neste período.</p>
                    <ul v-else class="mp-reasons">
                      <li v-for="x in ext.topTools" :key="x.name">
                        <div>{{ toolLabel(x.name) }} <code v-if="toolLabel(x.name) !== x.name">{{ x.name }}</code><div class="bar"><i :style="{ width: `${Math.round((x.count / maxTool) * 100)}%` }" /></div></div>
                        <b>{{ fmtInt(x.count) }}</b>
                      </li>
                    </ul>
                  </div>
                </div>
              </div>
            </template>

            <div>
              <div class="mp-cap">Aplicação automática</div>
              <div class="mp-kpis">
                <div class="mp-kpi"><span>Aplicadas sozinhas</span><b>{{ fmtInt(ext.autoApplied) }}</b><small>{{ autoCaption }}</small></div>
                <div class="mp-kpi" :class="{ dash: ext.autoUndoRate == null }"><span>Desfeitas (automáticas)</span><b>{{ fmtPct(ext.autoUndoRate) }}</b><small>{{ ext.autoUndoRate == null ? 'sem aplicações' : `${fmtInt(ext.autoUndone)} de ${fmtInt(ext.autoApplied)}` }}</small></div>
                <div class="mp-kpi" :class="{ dash: ext.manualUndoRate == null }"><span>Desfeitas (manuais)</span><b>{{ fmtPct(ext.manualUndoRate) }}</b><small>{{ ext.manualUndoRate == null ? 'sem aplicações manuais' : `${fmtInt(ext.manualUndone)} de ${fmtInt(ext.manualApplied)}` }}</small></div>
                <div v-if="ext.autoApplied || applyMode === 'auto_low_risk'" class="tm-note info">
                  <i class="pi pi-info-circle" aria-hidden="true" />
                  <div>A taxa de desfeito das automáticas é o principal sinal de que o modo é arriscado. Está separada da das manuais de propósito.</div>
                </div>
              </div>
            </div>
          </template>
        </template>
      </template>
    </div>
  </section>
</template>

<style scoped>
.mp-body { display: grid; grid-template-columns: minmax(0, 1fr); gap: 16px; }
.mp-body > *, .mp-cols > * { min-width: 0; }
.tm-note { margin-top: 0; }
.tm-note.info { background: #eef5fb; color: #27465f; }
.mp-toolbar { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
.mp-grow { flex: 1; }
.mp-muted { color: #5f6f80; font-size: 12px; line-height: 1.5; }
.mp-note { margin: 8px 0 0; }
.mp-seg { display: inline-flex; border: 1px solid var(--line-strong); border-radius: 8px; overflow: hidden; width: max-content; max-width: 100%; }
.mp-seg button { border: 0; background: #fff; padding: 7px 14px; font: inherit; font-size: 12px; color: #344455; cursor: pointer; min-height: 32px; }
.mp-seg button + button { border-left: 1px solid var(--line); }
.mp-seg button.on { background: var(--brand-soft); color: var(--brand-text); font-weight: 700; }
.mp-custom { display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; }
.mp-custom .tm-field { margin: 0; }
.mp-custom input { width: 150px; }
.mp-err { color: var(--red); flex-basis: 100%; margin: 0; }
.mp-err:empty { display: none; }
.mp-cap { font-size: 11px; letter-spacing: 0.04em; text-transform: uppercase; color: #43566a; font-weight: 700; margin-bottom: 6px; }
.mp-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
.mp-kpi { padding: 12px 14px; border: 1px solid var(--line); border-radius: 10px; background: #fff; display: grid; gap: 2px; min-width: 0; align-content: start; }
.mp-kpi b { font-size: 22px; line-height: 1.2; color: #1d2b3a; }
.mp-kpi span { font-size: 11.5px; color: #43566a; }
.mp-kpi small { font-size: 11px; color: #5f6f80; }
.mp-kpi.dash b { color: #5f6f80; }
.mp-kpis-sk { margin-top: 10px; grid-template-columns: repeat(4, minmax(0, 1fr)); }
.mp-sk { display: block; height: 12px; border-radius: 6px; background: linear-gradient(90deg, #e8eef3, #f4f7f9, #e8eef3); background-size: 200% 100%; animation: mp-sk 1.4s linear infinite; }
@keyframes mp-sk { 0% { background-position: 200% 0; } 100% { background-position: -200% 0; } }
@media (prefers-reduced-motion: reduce) { .mp-sk { animation: none; } }
.mp-bars { display: flex; align-items: flex-end; gap: 5px; height: 150px; padding: 6px 4px 0; border-bottom: 1px solid #c9d4de; }
.mp-bars.dense { gap: 1px; }
.mp-bars i { flex: 1; background: #c9d9e6; border-radius: 3px 3px 0 0; position: relative; min-width: 2px; }
.mp-bars i b { position: absolute; left: 0; right: 0; bottom: 0; background: var(--brand); border-radius: 3px 3px 0 0; display: block; }
.mp-axis { display: flex; justify-content: space-between; font-size: 11px; color: #5f6f80; padding-top: 4px; }
.mp-leg { display: flex; gap: 16px; font-size: 11.5px; color: #43566a; flex-wrap: wrap; margin-top: 8px; align-items: center; }
.mp-sw { display: inline-block; width: 12px; height: 12px; border-radius: 3px; margin-right: 6px; vertical-align: -2px; }
.mp-sw.base { background: #c9d9e6; }
.mp-sw.brand { background: var(--brand); }
.mp-cols { display: grid; grid-template-columns: 1.6fr 1fr; gap: 16px; align-items: start; }
.mp-scroll { overflow-x: auto; }
.mp-tbl { width: 100%; border-collapse: collapse; font-size: 12.5px; }
.mp-tbl th { text-align: left; padding: 7px 10px; background: #fafcfd; border-bottom: 1px solid var(--line); font-size: 11px; color: #526677; white-space: nowrap; }
.mp-tbl td { padding: 8px 10px; border-bottom: 1px solid #edf1f4; vertical-align: top; }
.mp-tbl td.n, .mp-tbl th.n { text-align: right; font-variant-numeric: tabular-nums; }
.mp-tbl code { font-size: 11px; background: rgba(0, 0, 0, 0.06); padding: 1px 5px; border-radius: 4px; }
.mp-reasons { display: grid; gap: 8px; margin: 0; padding: 0; list-style: none; }
.mp-reasons li { display: grid; grid-template-columns: minmax(0, 1fr) 40px; gap: 10px; align-items: center; font-size: 12.5px; }
.mp-reasons .bar { height: 5px; border-radius: 99px; background: #e6ecf1; margin-top: 4px; overflow: hidden; }
.mp-reasons .bar i { display: block; height: 100%; background: #8aa0b2; }
.mp-reasons b { text-align: right; font-variant-numeric: tabular-nums; }
.mp-empty { padding: 18px; border: 1px dashed #c9d4de; border-radius: 10px; background: #fafcfd; }
.mp-empty h3 { margin: 0 0 4px; font-size: 14px; color: #1d2b3a; }
.mp-empty p { margin: 0; font-size: 12.5px; color: #43566a; line-height: 1.5; }
.mp-gap { margin-top: 12px; }
.mp-cols.even { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.mp-pair { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; align-content: start; }
.mp-reasons code { font-size: 11px; background: rgba(0, 0, 0, 0.06); padding: 1px 5px; border-radius: 4px; color: #43566a; }
@media (max-width: 900px) { .mp-kpis, .mp-kpis-sk { grid-template-columns: repeat(2, minmax(0, 1fr)); } .mp-cols, .mp-cols.even { grid-template-columns: 1fr; } }
@media (max-width: 480px) { .mp-kpis, .mp-kpis-sk, .mp-pair { grid-template-columns: 1fr; } .mp-seg { width: 100%; } .mp-seg button { flex: 1; padding: 7px 6px; } .mp-custom input { width: 100%; } .mp-custom .tm-field { flex: 1 1 130px; } }
</style>
