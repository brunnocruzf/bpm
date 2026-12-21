<script setup lang="ts">
/**
 * Faixa de resumo no topo da aba Diagrama BPMN (.dx-strip).
 * Aberta por padrão (`.dx-facts` em grade 4 colunas), com selos de bloqueio/prontidão somente
 * quando há validação (visão Rascunho para quem edita/revisa) e contagem `Atividades X/Y`.
 *
 * Com `canEdit` (rascunho com a edição na mão, tela de 760 px ou mais) a faixa também leva ao campo certo do painel
 * Fluxo: botão Editar, marcadores "Falta preencher/definir" e um lápis ao lado de cada informação. Ela continua só
 * de leitura: a edição acontece no painel (um único caminho de salvamento e validação). Sem `canEdit` fica como sempre.
 */
import { computed, ref } from 'vue'
import UserAvatar from '@/components/UserAvatar.vue'
import type { DocFocusField } from './docFocus'
import type { DocItem, DocProfile, DocValidation } from './types'

const props = defineProps<{
  item: DocItem
  profile: DocProfile
  validation: DocValidation | null
  activityCounts: { done: number; total: number }
  /** Mostra os controles que levam ao painel Fluxo. Ausente é falso: a faixa é só leitura. */
  canEdit?: boolean
}>()

const emit = defineEmits<{
  openFlowPanel: [field?: DocFocusField]
  openValidation: []
  openSheet: []
}>()

const expanded = ref(true)

/**
 * Só o rascunho tem validação. Leitor comum, visão Vigente e retratos chegam com `validation` nula, e nula NÃO é "zero
 * pendências": nesses casos não há preparo para revisão a mostrar (nem selo, nem contagem, nem "Falta preencher").
 */
const hasValidation = computed(() => props.validation !== null)

const blockersCount = computed(() => props.validation?.blockers.length ?? 0)
const warningsCount = computed(() => props.validation?.warnings.length ?? 0)

const can = computed(() => props.canEdit === true)
/** Só o dono atual ou um administrador altera o dono: os demais não recebem controle nele. */
const canSetOwner = computed(() => props.item.permissions.canManageAccess)

// "Falta preencher/definir" é um botão quando a pessoa pode agir; o do dono só para quem pode defini-lo.
const objectiveBtn = computed(() => can.value && hasValidation.value && !props.profile.objective)
const scopeBtn = computed(() => can.value && hasValidation.value && !props.profile.scope)
const ownerBtn = computed(() => can.value && canSetOwner.value && hasValidation.value && !props.item.owner)
// Um controle por informação: onde há botão de "Falta…" não entra o lápis.
const objectivePen = computed(() => can.value && !objectiveBtn.value)
const scopePen = computed(() => can.value && !scopeBtn.value)
const ownerPen = computed(() => can.value && canSetOwner.value && !ownerBtn.value)
/** Sem dono e sem poder defini-lo: o texto "Falta definir" fica como está e a faixa diz a quem pedir. */
const askAdmin = computed(() => can.value && !canSetOwner.value && hasValidation.value && !props.item.owner)

/** Para onde o botão Editar do cabeçalho leva: a primeira informação que falta (Objetivo, Escopo, Dono) ou o Objetivo. */
const firstMissing = computed<DocFocusField>(() => {
  if (!props.profile.objective) return 'objective'
  if (!props.profile.scope) return 'scope'
  if (!props.item.owner && canSetOwner.value) return 'owner'
  return 'objective'
})
</script>

<template>
  <section class="tm-panel dx-strip" :class="{ closed: !expanded }" aria-label="Resumo da Documentação do fluxo">
    <div class="dx-strip-head">
      <div class="dx-strip-t">
        <i class="pi pi-file-edit" aria-hidden="true" />
        <div>
          <b>Documentação do fluxo</b>
          <span>{{ !profile.objective && hasValidation ? 'Comece por aqui: o diagrama pode vir depois.' : 'Ficha do processo: objetivo, escopo, dono e detalhamento.' }}</span>
        </div>
      </div>

      <div v-if="hasValidation" class="dx-strip-prog">
        <button
          type="button"
          class="dx-mini"
          :class="blockersCount ? 'bad' : 'good'"
          @click="emit('openValidation')"
        >
          <i class="pi" :class="blockersCount ? 'pi-exclamation-circle' : warningsCount ? 'pi-exclamation-triangle' : 'pi-check-circle'" aria-hidden="true" />
          <template v-if="blockersCount">{{ blockersCount }} {{ blockersCount === 1 ? 'bloqueio' : 'bloqueios' }}</template>
          <template v-else-if="warningsCount">Pronto · {{ warningsCount }} {{ warningsCount === 1 ? 'aviso' : 'avisos' }}</template>
          <template v-else>Pronto para revisão</template>
        </button>
        <span class="dx-mini">Atividades {{ activityCounts.done }}/{{ activityCounts.total }}</span>
      </div>

      <div class="acts">
        <button
          v-if="can"
          type="button"
          class="tm-btn small"
          aria-label="Editar a documentação do fluxo"
          @click="emit('openFlowPanel', firstMissing)"
        >
          <i class="pi pi-pencil" aria-hidden="true" /> Editar
        </button>
        <button type="button" class="tm-btn small primary" @click="emit('openSheet')">
          <i class="pi pi-id-card" aria-hidden="true" /> Ficha do processo
        </button>
        <button
          type="button"
          class="tm-btn small icon"
          :aria-expanded="expanded"
          :aria-label="expanded ? 'Recolher resumo' : 'Expandir resumo'"
          @click="expanded = !expanded"
        >
          <i class="pi" :class="expanded ? 'pi-chevron-up' : 'pi-chevron-down'" aria-hidden="true" />
        </button>
      </div>
    </div>

    <div v-if="expanded" class="dx-facts">
      <div class="dx-fact wide">
        <span :class="objectivePen ? 'has-pen' : undefined">
          Objetivo
          <button v-if="objectivePen" type="button" class="dx-pen" aria-label="Editar objetivo" title="Editar objetivo" @click="emit('openFlowPanel', 'objective')">
            <i class="pi pi-pencil" aria-hidden="true" />
          </button>
        </span>
        <p>
          <template v-if="profile.objective">{{ profile.objective }}</template>
          <button
            v-else-if="objectiveBtn"
            type="button"
            class="miss-btn"
            aria-label="Falta preencher o objetivo. Abre o campo no painel do documento."
            @click="emit('openFlowPanel', 'objective')"
          ><span>Falta preencher</span><i class="pi pi-pencil" aria-hidden="true" /></button>
          <em v-else-if="hasValidation" class="miss">Falta preencher</em>
          <em v-else class="none">—</em>
        </p>
      </div>
      <div class="dx-fact wide">
        <span :class="scopePen ? 'has-pen' : undefined">
          Escopo
          <button v-if="scopePen" type="button" class="dx-pen" aria-label="Editar escopo" title="Editar escopo" @click="emit('openFlowPanel', 'scope')">
            <i class="pi pi-pencil" aria-hidden="true" />
          </button>
        </span>
        <p>
          <template v-if="profile.scope">{{ profile.scope }}</template>
          <button
            v-else-if="scopeBtn"
            type="button"
            class="miss-btn"
            aria-label="Falta preencher o escopo. Abre o campo no painel do documento."
            @click="emit('openFlowPanel', 'scope')"
          ><span>Falta preencher</span><i class="pi pi-pencil" aria-hidden="true" /></button>
          <em v-else-if="hasValidation" class="miss">Falta preencher</em>
          <em v-else class="none">—</em>
        </p>
      </div>
      <div class="dx-fact">
        <span :class="ownerPen ? 'has-pen' : undefined">
          Dono
          <button v-if="ownerPen" type="button" class="dx-pen" aria-label="Editar dono" title="Editar dono" @click="emit('openFlowPanel', 'owner')">
            <i class="pi pi-pencil" aria-hidden="true" />
          </button>
        </span>
        <p>
          <template v-if="item.owner">
            <UserAvatar :name="item.owner.name" :size="22" />
            <span>{{ item.owner.name }}</span>
          </template>
          <button
            v-else-if="ownerBtn"
            type="button"
            class="miss-btn"
            aria-label="Falta definir o dono. Abre o campo no painel do documento."
            @click="emit('openFlowPanel', 'owner')"
          ><span>Falta definir</span><i class="pi pi-pencil" aria-hidden="true" /></button>
          <template v-else-if="hasValidation">
            <em class="miss">Falta definir</em>
            <small v-if="askAdmin" class="dx-ask">Peça a um administrador para definir.</small>
          </template>
          <em v-else class="none">—</em>
        </p>
      </div>
      <div class="dx-fact">
        <span :class="can ? 'has-pen' : undefined">
          Código · mapeamento
          <button v-if="can" type="button" class="dx-pen" aria-label="Editar código e mapeamento" title="Editar código e mapeamento" @click="emit('openFlowPanel', 'code')">
            <i class="pi pi-pencil" aria-hidden="true" />
          </button>
        </span>
        <p>
          <code v-if="item.code">{{ item.code }}</code>
          <em v-else class="none">sem código</em>
          <span>·</span>
          <template v-if="item.mapping === 'as-is'">Como é hoje</template>
          <template v-else-if="item.mapping === 'to-be'">Como deve ser</template>
          <em v-else class="none">não definido</em>
        </p>
      </div>
    </div>
  </section>
</template>

<style scoped>
.dx-strip { margin-bottom: 14px; border-left: 3px solid var(--brand); }
.dx-strip-head { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 14px; padding: 11px 14px; }
.dx-strip:not(.closed) .dx-strip-head { border-bottom: 1px solid #edf1f4; }
.dx-strip-t { display: flex; align-items: center; gap: 10px; min-width: 0; flex: 1 1 220px; }
.dx-strip-t > i { width: 32px; height: 32px; border-radius: 8px; background: var(--brand-softer); color: var(--brand-text); display: grid; place-items: center; font-size: 14px; flex: none; }
.dx-strip-t b { display: block; font-size: 13px; color: #223344; }
.dx-strip-t span { display: block; font-size: 11.5px; color: var(--muted); }
.dx-strip-prog { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
.dx-mini { display: inline-flex; align-items: center; gap: 5px; padding: 3px 9px; border-radius: 999px; font-size: 11px; font-weight: 700; background: #eef2f5; color: #4f6274; border: 0; font-family: inherit; }
button.dx-mini { cursor: pointer; }
.dx-mini.bad { background: var(--red-soft); color: var(--red); }
.dx-mini.good { background: var(--green-soft); color: var(--green); }
.acts { display: flex; align-items: center; gap: 6px; }
.dx-facts {
  display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px 14px;
  padding: 12px 14px; background: #fbfcfd; border-radius: 0 0 10px 10px;
}
.dx-fact.wide { grid-column: span 2; }
@media (max-width: 900px) { .dx-facts { grid-template-columns: 1fr 1fr; } .dx-fact.wide { grid-column: 1 / -1; } }
@media (max-width: 560px) { .dx-facts { grid-template-columns: 1fr; } }
.dx-fact > span { display: block; font-size: 10px; font-weight: 750; text-transform: uppercase; letter-spacing: .08em; color: #6b7b8c; margin-bottom: 3px; }
.dx-fact > p { margin: 0; font-size: 12px; color: #283a4c; line-height: 1.45; display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.dx-fact code { font-size: 11px; padding: 1px 6px; border-radius: 5px; background: #eef3f6; color: #344659; font-weight: 700; }
em.miss { font-style: normal; color: var(--red); font-weight: 650; }
em.none { font-style: normal; color: var(--muted); }

/* Lápis ao lado do rótulo (só com canEdit): 22 x 22, e a margem vertical negativa mantém a altura da linha do rótulo. */
.dx-fact > span.has-pen { display: flex; align-items: center; gap: 2px; }
.dx-pen {
  flex: none; display: inline-grid; place-items: center; width: 22px; height: 22px; margin: -6px 0; padding: 0;
  border: 0; border-radius: 6px; background: transparent; color: var(--muted); font-size: 11px; cursor: pointer;
}
.dx-pen > i { font-size: 11px; } /* o .pi do PrimeIcons fixa 1rem no próprio ícone: o tamanho do botão não chega nele */
.dx-pen:hover, .dx-pen:focus-visible { background: var(--brand-softer); color: var(--brand-text); }

/* "Falta preencher/definir" como botão: mesmo texto, cor e peso do `em.miss`, com sublinhado pontilhado e um lápis de 10 px. */
.miss-btn { display: inline-flex; align-items: center; gap: 4px; padding: 0; border: 0; background: none; cursor: pointer; font: inherit; font-weight: 650; color: var(--red); }
.miss-btn > span { text-decoration: underline dotted; text-underline-offset: 3px; }
.miss-btn:hover > span { text-decoration-style: solid; }
.miss-btn > i { font-size: 10px; }
.dx-ask { font-size: 11px; color: var(--muted); }
</style>
