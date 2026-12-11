<script setup lang="ts">
/**
 * B14 (boards 08 a 10): o que a proposta muda na configuração de uma etapa. Subprocesso (fluxo chamado, se espera terminar e os dados
 * que vão e voltam), e-mail ao responsável (antes e depois, assunto e texto de exemplo), devolução e aprovação por várias pessoas.
 * Textos e estruturas vêm do `preview` do servidor; a tela só rotula. No cartão da conversa (`card`) aparece só o que a frase do
 * servidor (`item.description`) ainda não diz; no painel abaixo do diagrama aparece tudo.
 */
import { computed } from 'vue'
import type { AiMultiApprovalPreview, AiPropValues, AiProposalItem } from '@/api/types'

const props = defineProps<{ item: AiProposalItem; card?: boolean }>()
const p = computed(() => props.item.preview)
const isStage = computed(() => props.item.type === 'stage')
const side = (key: 'before' | 'after'): AiPropValues | null => {
  const v = p.value[key]
  return v && typeof v === 'object' && !Array.isArray(v) ? (v as AiPropValues) : null
}
const changes = computed(() => (isStage.value && props.item.change === 'changed' ? p.value.changes ?? [] : []))

const call = computed(() => (isStage.value && props.item.change === 'new' ? p.value.config?.callFlow ?? null : null))
const approval = computed(() => (isStage.value && props.item.change === 'new' ? p.value.config?.multiApproval ?? null : null))
const notification = computed(() => {
  const after = changes.value.includes('notification') ? side('after')?.notification : null
  return after ? { before: side('before')?.notification ?? null, after } : null
})
const allowReturn = computed(() => (changes.value.includes('return') ? { before: !!side('before')?.return?.allowReturn, after: !!side('after')?.return?.allowReturn } : null))
const approvalChange = computed(() => {
  const after = changes.value.includes('multiApproval') ? side('after')?.multiApproval : null
  return after ? { before: side('before')?.multiApproval ?? null, after } : null
})
const visible = computed(() => !!(call.value || approval.value || notification.value || allowReturn.value || approvalChange.value))

const norm = (t: string) => t.trim().replace(/[.\s]+$/, '').toLocaleLowerCase('pt-BR')
const said = (t: string | null | undefined) => !!t && norm(props.item.description ?? '').includes(norm(t))

// rótulos dos valores do servidor (os mesmos termos do editor e do board 10); a frase da regra é sempre `text`, do servidor
const MODE: Record<string, string> = { parallel: 'Em paralelo', sequential: 'Em sequência' }
const RULE: Record<string, string> = { all: 'Todos precisam aprovar', majority: 'Maioria', first: 'O primeiro que responder' }
function ruleText(rule: AiMultiApprovalPreview['rule']): string {
  if (rule.type !== 'min') return RULE[rule.type] ?? rule.type
  const n = rule.min ?? 1
  return `Mínimo de ${n} ${n === 1 ? 'aprovação' : 'aprovações'}`
}
function approversText(a: AiMultiApprovalPreview['approvers']): string {
  if (a.kind === 'field') return a.name ? `Pessoas do campo “${a.name}”` : 'Campo de pessoa ainda não escolhido'
  if (a.kind === 'list') return 'Lista fixa de pessoas'
  return a.name ? `Grupo ${a.name}` : 'Grupo ainda não escolhido'
}
const approvalRows = (a: AiMultiApprovalPreview) => [
  { dt: 'Texto', dd: a.text, missing: false },
  { dt: 'Aprovadores', dd: approversText(a.approvers), missing: a.approvers.kind !== 'list' && !a.approvers.name },
  { dt: 'Modo', dd: MODE[a.mode] ?? a.mode, missing: false },
  { dt: 'Regra', dd: ruleText(a.rule), missing: false },
  ...(a.rejectEndsNow ? [{ dt: 'Uma reprovação', dd: 'Encerra na hora', missing: false }] : []),
]

const POLICY: Record<string, string> = { members: 'Membros ativos do grupo responsável', group_mailbox: 'Caixa de e-mail do grupo' }
const TO: Record<string, string> = { members: 'quem for responsável pela etapa', group_mailbox: 'quem for responsável pela etapa; em tarefa de grupo, a caixa de e-mail do grupo' }
const onOff = (n: { enabled: boolean } | null) => (n?.enabled ? 'Ligado' : 'Desligado')
const policyChanged = computed(() => !!notification.value?.before && notification.value.before.groupPolicy !== notification.value.after.groupPolicy)
/** o servidor manda assunto e corpo de exemplo só quando o texto muda (ou quando a etapa ainda não tinha e-mail: vale o texto padrão) */
const example = computed(() => {
  const n = notification.value?.after
  return n && (n.subjectExample || n.bodyExample) ? n : null
})
</script>

<template>
  <!-- "as-card" e não "card": a classe literal herda o .card do Bootstrap (formio.scss) e põe linha/caixa indevida nos cartões -->
  <div v-if="visible" class="cfg" :class="{ 'as-card': card }">
    <!-- subprocesso (board 08) -->
    <template v-if="call">
      <p v-if="!card || (call.flowName && !said(call.flowName))" class="cfg-line" :class="{ missing: !call.flowName }">
        <i class="pi pi-sitemap" aria-hidden="true" />
        <span v-if="call.flowName">Chama o fluxo <b>{{ call.flowName }}</b> e <b>{{ call.wait ? 'espera terminar' : 'segue sem esperar' }}</b>{{ call.wait ? ' antes de seguir' : '' }}.</span>
        <span v-else>Fluxo chamado ainda não escolhido.</span>
      </p>
      <section v-if="!card && call.flowName" class="cfg-card" aria-label="Mapeamento de dados">
        <h4>Mapeamento de dados</h4>
        <table v-if="call.inputs.length">
          <thead><tr><th scope="col">Entrada: este fluxo</th><th scope="col">Entrada: fluxo chamado</th></tr></thead>
          <tbody><tr v-for="m in call.inputs" :key="`${m.from}>${m.to}`"><td>{{ m.fromLabel }}</td><td>{{ m.toLabel }}</td></tr></tbody>
        </table>
        <table v-if="call.outputs.length">
          <thead><tr><th scope="col">Saída: fluxo chamado</th><th scope="col">Saída: este fluxo</th></tr></thead>
          <tbody><tr v-for="m in call.outputs" :key="`${m.from}>${m.to}`"><td>{{ m.fromLabel }}</td><td>{{ m.toLabel }}</td></tr></tbody>
        </table>
        <p v-if="!call.inputs.length && !call.outputs.length" class="cfg-muted">Nenhum campo vai nem volta entre os dois fluxos.</p>
      </section>
    </template>

    <!-- aprovação por várias pessoas numa etapa nova (board 10) -->
    <template v-if="approval">
      <section v-if="!card" class="cfg-card" aria-label="Regra da aprovação">
        <h4>Regra da aprovação</h4>
        <dl class="cfg-kv"><template v-for="r in approvalRows(approval)" :key="r.dt"><dt>{{ r.dt }}</dt><dd :class="{ missing: r.missing }">{{ r.dd }}</dd></template></dl>
      </section>
      <p v-else-if="!said(approval.text)" class="cfg-line">{{ approval.text }}</p>
    </template>

    <!-- e-mail da etapa (board 09) -->
    <template v-if="notification">
      <p v-if="card && notification.after.subjectExample" class="cfg-line"><i class="pi pi-envelope" aria-hidden="true" /><span>Assunto: “{{ notification.after.subjectExample }}”</span><span class="cfg-ex">Exemplo</span></p>
      <template v-if="!card">
        <div class="cfg-ba" role="group" aria-label="E-mail ao responsável: antes e depois">
          <section class="cfg-side before">
            <h4>Antes</h4>
            <dl class="cfg-kv">
              <dt>E-mail ao responsável</dt><dd>{{ onOff(notification.before) }}</dd>
              <template v-if="policyChanged"><dt>Destinatários</dt><dd>{{ POLICY[notification.before?.groupPolicy ?? 'members'] }}</dd></template>
            </dl>
          </section>
          <i class="pi pi-arrow-right cfg-arrow" aria-hidden="true" />
          <section class="cfg-side after">
            <h4>Depois</h4>
            <dl class="cfg-kv">
              <dt>E-mail ao responsável</dt><dd><b>{{ onOff(notification.after) }}</b></dd>
              <template v-if="policyChanged"><dt>Destinatários</dt><dd><b>{{ POLICY[notification.after.groupPolicy] ?? notification.after.groupPolicy }}</b></dd></template>
            </dl>
          </section>
        </div>
        <template v-if="example">
          <p class="cfg-banner" role="note"><i class="pi pi-info-circle" aria-hidden="true" /><span><b>O e-mail nunca leva dado do formulário.</b> O texto abaixo é um exemplo do modelo: só aparece o link da tarefa. O agente também não vê o texto atual do e-mail.</span></p>
          <div class="cfg-mail-head"><span class="cap">Modelo do e-mail</span><span class="cfg-ex">Exemplo</span></div>
          <div class="cfg-mail" role="group" aria-label="Modelo do e-mail (exemplo)">
            <div class="h">
              <span :class="{ kept: !example.subjectExample }"><b>Assunto:</b> {{ example.subjectExample ?? 'o assunto atual fica como está' }}</span>
              <span class="to">Para: {{ TO[example.groupPolicy] ?? TO.members }}</span>
            </div>
            <div class="b" :class="{ kept: !example.bodyExample }">{{ example.bodyExample ?? 'O texto atual do e-mail fica como está.' }}</div>
          </div>
        </template>
        <p v-else-if="notification.after.enabled" class="cfg-muted">O texto atual do e-mail fica como está.</p>
      </template>
    </template>

    <!-- devolução (board 10) -->
    <div v-if="allowReturn && !card" class="cfg-ba" role="group" aria-label="Devolução: antes e depois">
      <section class="cfg-side before">
        <h4>Antes</h4>
        <p class="cfg-kind"><span class="cap">Devolução</span> <b>{{ allowReturn.before ? 'Permitida' : 'Não permitida' }}</b></p>
      </section>
      <i class="pi pi-arrow-right cfg-arrow" aria-hidden="true" />
      <section class="cfg-side after">
        <h4>Depois</h4>
        <p class="cfg-kind"><span class="cap">Devolução</span> <b>{{ allowReturn.after ? 'Permitida' : 'Não permitida' }}</b></p>
        <p v-if="item.description">{{ item.description }}</p>
      </section>
    </div>

    <!-- aprovação por várias pessoas numa etapa que já existe (board 10) -->
    <div v-if="approvalChange && !card" class="cfg-ba" role="group" aria-label="Aprovação: antes e depois">
      <section class="cfg-side before">
        <h4>Antes</h4>
        <p class="cfg-kind"><span class="cap">Aprovação</span> <b>{{ approvalChange.before ? 'Por várias pessoas' : 'Simples' }}</b></p>
        <dl v-if="approvalChange.before" class="cfg-kv"><template v-for="r in approvalRows(approvalChange.before)" :key="r.dt"><dt>{{ r.dt }}</dt><dd>{{ r.dd }}</dd></template></dl>
      </section>
      <i class="pi pi-arrow-right cfg-arrow" aria-hidden="true" />
      <section class="cfg-side after">
        <h4>Depois</h4>
        <p class="cfg-kind"><span class="cap">Aprovação</span> <b>Por várias pessoas</b></p>
        <dl class="cfg-kv"><template v-for="r in approvalRows(approvalChange.after)" :key="r.dt"><dt>{{ r.dt }}</dt><dd :class="{ missing: r.missing }">{{ r.dd }}</dd></template></dl>
      </section>
    </div>
  </div>
</template>

<style scoped>
.cfg { display: grid; gap: 8px; margin-top: 8px; font-size: 12px; line-height: 1.45; color: #43566a; overflow-wrap: anywhere; }
.cfg.as-card { gap: 4px; margin-top: 4px; }
.cfg p { margin: 0; }
h4 { margin: 0; font-size: 10.5px; letter-spacing: .04em; text-transform: uppercase; color: #43566a; }
/* linha com ícone no começo do texto: fluxo inline — o ícone acompanha a primeira linha e o texto quebra dentro do span
   (em flex, o span com base max-content ia inteiro para a linha de baixo e o ícone ficava sozinho) */
.cfg-line i { margin-right: 6px; }
.cfg-line b { color: #1d2b3a; }
.missing { color: #7a5200; font-weight: 700; }
.cfg-muted { color: #5f6f80; }
.cfg-card { display: grid; gap: 8px; min-width: 0; padding: 10px 12px; border: 1px solid var(--line); border-radius: 10px; background: #fff; }
table { width: 100%; border-collapse: collapse; table-layout: fixed; }
th { padding: 6px 8px; text-align: left; font-size: 11px; font-weight: 600; color: #526677; background: #fafcfd; border-bottom: 1px solid var(--line); }
td { padding: 6px 8px; color: #1d2b3a; border-bottom: 1px solid #edf1f4; vertical-align: top; overflow-wrap: anywhere; }
.cfg-kv { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 4px 12px; margin: 0; color: #344455; }
.cfg-kv dt { color: #5f6f80; }
.cfg-kv dd { margin: 0; color: #1d2b3a; }
.cfg-kv dd.missing { color: #7a5200; }
.cfg-ba { display: grid; grid-template-columns: minmax(0, 1fr) 20px minmax(0, 1fr); gap: 8px; align-items: stretch; }
.cfg-arrow { align-self: center; justify-self: center; color: #5f6f80; }
.cfg-side { display: grid; gap: 6px; align-content: start; min-width: 0; padding: 10px 12px; border: 1px solid var(--line); border-radius: 10px; background: #fafbfc; }
.cfg-side.after { border-color: #1f8a4c; background: #f6fcf8; }
.cfg-kind { display: flex; gap: 8px; align-items: baseline; flex-wrap: wrap; font-size: 13px; color: #1d2b3a; }
.cap { font-size: 10.5px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: #43566a; }
.cfg-ex { display: inline-block; height: fit-content; padding: 1px 8px; border: 1px dashed #8aa0b2; border-radius: 99px; background: #fff; color: #43566a; font-size: 10.5px; font-weight: 700; white-space: nowrap; }
.cfg-banner { display: flex; gap: 8px; align-items: flex-start; padding: 8px 10px; border: 1px solid #c7dbee; border-radius: 10px; background: #eef5fb; color: #27465f; }
.cfg-banner i { flex: none; margin-top: 2px; }
.cfg-mail-head { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.cfg-mail { overflow: hidden; border: 1px solid #c9d4de; border-radius: 10px; background: #fff; }
.cfg-mail .h { display: grid; gap: 2px; padding: 8px 12px; color: #43566a; background: #f4f7f9; border-bottom: 1px solid #dde5ec; }
.cfg-mail .to { font-size: 11px; }
.cfg-mail .b { padding: 10px 12px; color: #1d2b3a; font-size: 12.5px; line-height: 1.6; white-space: pre-line; }
.cfg-mail .kept { color: #5f6f80; font-style: italic; }
@media (max-width: 560px) {
  .cfg-ba { grid-template-columns: minmax(0, 1fr); }
  .cfg-arrow { transform: rotate(90deg); }
}
</style>
