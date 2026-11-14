<script setup lang="ts">
import { computed } from 'vue'
import type { FormSchema, VirtualField } from '@/api/types'
import { decisionFieldOf } from './decisionField'

const props = defineProps<{ stageKey: string; virtualFields: VirtualField[]; schema?: FormSchema; decisionField?: string | null }>()

const mine = computed(() => props.virtualFields.filter((f) => f.kind === 'approval' && f.stageKey === props.stageKey))
const decision = computed(() => decisionFieldOf(props.schema, props.decisionField))
</script>

<template>
  <div class="o5-sec ma-result">
    <h2>Todos aprovadores preenchem o mesmo formulário</h2>
    <p v-if="decision" class="o5-muted ma-lead">A decisão vem do campo «{{ decision.label }}».</p>
    <p v-else class="o5-muted ma-lead">
      O formulário precisa de um campo de escolha obrigatório com as opções «Aprovar» e «Reprovar» (ou «Sim» e «Não»): é ele que conta como voto.
    </p>
    <template v-if="mine.length">
      <p class="o5-muted ma-lead">Uma decisão (gateway) depois desta etapa pode usar:</p>
      <div class="o5-codechips">
        <span v-for="f in mine" :key="f.key" class="o5-tok" :title="f.key">
          {{ f.label }}<template v-if="f.values.length">: {{ f.values.map((v) => v.label).join(' | ') }}</template>
        </span>
      </div>
    </template>
  </div>
</template>

<style scoped>
@import './approval.css';
</style>
