<script setup lang="ts">
import type { DecisionTableDiffChange } from '@/components/decision/types'

defineProps<{
  visible: boolean
  fromVersion: number | null
  toVersion: number
  changes: DecisionTableDiffChange[]
  usedInFlowsCount: number
  usedInFlowsNotice: string
  isValid: boolean
  validationMessage: string
  problems?: string[]
  warnings?: string[]
  busy?: boolean
}>()

const emit = defineEmits<{
  'update:visible': [boolean]
  confirm: []
}>()
</script>

<template>
  <div v-if="visible" class="p-dialog-mask p-overlay-mask p-overlay-mask-enter-active" style="position:fixed;height:100%;width:100%;left:0;top:0;display:flex;justify-content:center;align-items:flex-start;padding-top:70px;box-sizing:border-box;pointer-events:auto;z-index:1101;background:rgba(23,34,48,0.45)">
    <div class="p-dialog p-component" role="dialog" aria-modal="true" style="display:flex;flex-direction:column;pointer-events:auto;width:min(660px,96vw);background:#fff;border-radius:12px;box-shadow:0 12px 32px rgba(0,0,0,0.18)">
      <div class="p-dialog-header" style="display:flex;justify-content:space-between;align-items:center;padding:16px 20px;border-bottom:1px solid #e2e8f0">
        <span class="p-dialog-title" style="font-weight:700;font-size:16px">Publicar a versão {{ toVersion }}</span>
        <button type="button" class="tm-btn icon small ghost" aria-label="Fechar" @click="emit('update:visible', false)">
          <i class="pi pi-times" aria-hidden="true" />
        </button>
      </div>

      <div class="p-dialog-content" style="padding:20px">
        <div class="o5-sec">
          <h2 style="font-size:14px;margin:0 0 10px">O que mudou em relação à v{{ fromVersion ?? 'anterior' }}</h2>
          <div v-if="changes.length" class="o5-list" style="margin:0 0 14px">
            <div v-for="(c, idx) in changes" :key="idx" class="o5-li">
              <span class="tm-pill" :class="c.type === 'added' ? 'green' : c.type === 'modified' ? 'amber' : 'neutral'">
                {{ c.type === 'added' ? 'Nova' : c.type === 'modified' ? 'Alterada' : 'Removida' }}
              </span>
              <span class="o5-m">
                <b>Linha {{ c.row }}</b>
                <small style="color:var(--muted)">{{ c.description }}</small>
              </span>
            </div>
          </div>
          <div v-else class="tm-muted" style="font-size:13px;margin-bottom:14px">Nenhuma linha alterada.</div>
        </div>

        <div class="tm-note warn" style="margin-bottom:10px">
          <i class="pi pi-info-circle" aria-hidden="true" />
          <div>
            {{ usedInFlowsNotice }}
          </div>
        </div>

        <div v-if="isValid" class="tm-note" style="background:#f0fdf4;border-color:#bbf7d0;color:#166534">
          <i class="pi pi-check-circle" aria-hidden="true" />
          <div>{{ validationMessage }}</div>
        </div>
        <div v-else class="tm-note warn dt-bad">
          <i class="pi pi-exclamation-triangle" aria-hidden="true" />
          <div>{{ validationMessage }}</div>
        </div>

        <ul v-if="problems?.length" class="dt-list dt-probs">
          <li v-for="(p, i) in problems" :key="i">{{ p }}</li>
        </ul>
        <ul v-if="warnings?.length" class="dt-list">
          <li v-for="(w, i) in warnings" :key="i">{{ w }}</li>
        </ul>

        <div class="tm-actions" style="justify-content:flex-end;margin-top:18px;display:flex;gap:8px">
          <button type="button" class="tm-btn" :disabled="busy" @click="emit('update:visible', false)">Cancelar</button>
          <button type="button" class="tm-btn primary" :disabled="busy || !isValid" @click="emit('confirm')">
            <i class="pi pi-send" aria-hidden="true" /> Publicar v{{ toVersion }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
@import './decisionTable.css';
.dt-bad { background: var(--red-soft); color: var(--red); }
.dt-list { margin: 10px 0 0; padding-left: 18px; font-size: 13px; }
.dt-probs { color: var(--red); }
</style>
