<script setup lang="ts">
import { computed } from 'vue'
import { RETRY_CODES, RETRY_WAITS, type RetryPolicy } from './retryPolicy'

/**
 * M18: "Idempotência e repetição" do endpoint. Leitura (GET) repete nos códigos escolhidos nas etapas automáticas;
 * escrita só repete com o cabeçalho de idempotência preenchido (a chave é derivada da execução e é a mesma em todas as tentativas).
 */
const props = defineProps<{ method: string; header: string; policy: RetryPolicy; errors?: Record<string, string[] | undefined> }>()
const emit = defineEmits<{ 'update:header': [string]; 'update:policy': [RetryPolicy] }>()

const isWrite = computed(() => props.method !== 'GET')
const retryOff = computed(() => isWrite.value && !props.header.trim())
const err = (k: string) => props.errors?.[k]?.[0]

function patch(change: Partial<RetryPolicy>) {
  emit('update:policy', { ...props.policy, ...change })
}
function toggleCode(code: number) {
  const next = props.policy.statuses.includes(code) ? props.policy.statuses.filter((c) => c !== code) : [...props.policy.statuses, code].sort((a, b) => a - b)
  patch({ statuses: next })
}
</script>

<template>
  <section class="sec" aria-labelledby="m18-title">
    <h2 id="m18-title">Idempotência e repetição</h2>
    <div v-if="isWrite" class="tm-field">
      <label for="m18-header">Cabeçalho de idempotência (opcional)</label>
      <input id="m18-header" class="mono" :value="header" placeholder="Idempotency-Key" autocomplete="off" @input="emit('update:header', ($event.target as HTMLInputElement).value)" />
      <div class="tm-hint">Nome do cabeçalho que a API usa para reconhecer a mesma chamada de novo. O valor é gerado pelo BPM a partir da execução e é o mesmo em todas as tentativas. Deixe em branco se a API não aceita chave.</div>
      <div v-if="err('idempotencyHeader')" class="tm-hint err">{{ err('idempotencyHeader') }}</div>
    </div>
    <fieldset class="tm-field retry" :disabled="retryOff">
      <legend>Repetir quando falhar</legend>
      <div class="grid">
        <label for="m18-attempts" class="muted">Tentativas extras</label>
        <div class="narrow"><input id="m18-attempts" type="number" min="0" max="5" :value="policy.attempts" @input="patch({ attempts: Number(($event.target as HTMLInputElement).value) })" /></div>
        <label for="m18-wait" class="muted">Esperar entre elas</label>
        <div class="narrow">
          <select id="m18-wait" :value="policy.waitSeconds" @change="patch({ waitSeconds: Number(($event.target as HTMLSelectElement).value) })">
            <option v-for="w in RETRY_WAITS" :key="w.seconds" :value="w.seconds">{{ w.label }}</option>
          </select>
        </div>
        <span class="muted" id="m18-codes">Repetir nestes códigos</span>
        <div class="chips" role="group" aria-labelledby="m18-codes">
          <label v-for="c in RETRY_CODES" :key="c" class="chip" :class="{ on: policy.statuses.includes(c) }"><input type="checkbox" :checked="policy.statuses.includes(c)" @change="toggleCode(c)" />{{ c }}</label>
          <label class="chip" :class="{ on: policy.onNoResponse }"><input type="checkbox" :checked="policy.onNoResponse" @change="patch({ onNoResponse: !policy.onNoResponse })" />sem resposta</label>
        </div>
      </div>
      <div class="tm-hint">Tempo esgotado e queda de conexão contam como «sem resposta». A repetição vale para as etapas automáticas; a consulta de um formulário não repete, para não segurar a tela.</div>
      <template v-for="k in ['retryAttempts', 'retryWaitSeconds', 'retryStatuses']" :key="k"><div v-if="err(k)" class="tm-hint err">{{ err(k) }}</div></template>
    </fieldset>
    <div class="note" :class="{ warn: isWrite }">
      <i :class="isWrite ? 'pi pi-shield' : 'pi pi-info-circle'" aria-hidden="true" />
      <div v-if="isWrite"><b>Esta é uma escrita ({{ method }}).</b> Com o cabeçalho preenchido, uma resposta perdida seguida de nova tentativa não duplica o efeito. <b>Sem o cabeçalho, escritas nunca são repetidas automaticamente</b>: ficam para conferência manual em Execuções.</div>
      <div v-else>Leituras (GET) repetem nos códigos escolhidos acima, nas etapas automáticas.</div>
    </div>
  </section>
</template>

<style scoped>
.sec { margin-top: 6px; }
.sec h2 { font-size: 15px; margin: 14px 0 10px; }
.mono { font-family: ui-monospace, Menlo, Consolas, monospace; }
.retry { border: 0; padding: 0; margin: 0 0 12px; min-width: 0; }
.retry legend { font-size: 13px; font-weight: 600; padding: 0; margin-bottom: 6px; }
.retry:disabled { opacity: .55; }
.grid { display: grid; grid-template-columns: 140px 1fr; gap: 10px 14px; align-items: center; }
.muted { color: var(--muted, #53677a); font-size: 13px; }
.narrow { max-width: 160px; }
.chips { display: flex; gap: 6px; flex-wrap: wrap; }
.chip { display: inline-flex; align-items: center; border: 1px solid #c9d5df; border-radius: 999px; padding: 4px 10px; font: 12px ui-monospace, Menlo, Consolas, monospace; cursor: pointer; background: #fff; }
.chip input { position: absolute; opacity: 0; pointer-events: none; }
.chip.on { background: var(--brand-soft, #fdeee6); border-color: #e25f22; color: #8a3a14; font-weight: 700; }
.chip:focus-within { outline: 2px solid #e25f22; outline-offset: 2px; }
.note { display: flex; gap: 10px; align-items: flex-start; padding: 11px 13px; border-radius: 10px; font-size: 13px; line-height: 1.5; background: #eef5fb; border: 1px solid #c7dbee; color: #27465f; }
.note.warn { background: #fff8e8; border-color: #f0d9a0; color: #5c4300; }
.note i { margin-top: 3px; }
@media (max-width: 520px) { .grid { grid-template-columns: 1fr; } }
</style>
