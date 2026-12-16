<script setup lang="ts">
/** Diálogos do tour (boards e01, e02, e03, e06, e07, e08, b05, b06, b07, n01). Foco entra no diálogo e volta ao botão que abriu. */
import { computed, nextTick, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { CLOSE_MENU, tourBus } from '@/tour/bus'
import { useTour } from '@/tour/useTour'
import { PARTS } from '@/tour/script'
import type { PartId } from '@/tour/types'

const tour = useTour()
const router = useRouter()
const route = useRoute()
const inKnowledge = computed(() => String(route.name ?? '').startsWith('docs-knowledge'))
const root = ref<HTMLElement | null>(null)
let opener: HTMLElement | null = null

const key = computed(() => tour.dialog)
const withDesign = computed(() => tour.canDesign)
const withAdmin = computed(() => tour.canAdmin)
const where = computed(() => (tour.part && tour.step ? `Parte ${tour.part.id} · passo ${tour.number} de ${tour.total}` : ''))
const exampleReady = computed(() => tour.example?.status === 'ready')
const finishedPart = computed(() => (tour.part ? tour.part : null))

const bubbleHeader = (n: number) => `Passo ${n} de 3 · Boas-vindas`
function stepsOf(id: PartId) {
  const p = PARTS.find((x) => x.id === id)!
  return p.steps.length ? tour.stepsFor(id).length : p.count ?? 0
}
const recommended = computed<PartId>(() => {
  const done = tour.server?.completedParts ?? []
  const order: PartId[] = withDesign.value
    ? (withAdmin.value ? [1, 2, 3, 4] : [1, 2, 3])
    : (withAdmin.value ? [2, 4] : [2])
  return order.find((id) => !done.includes(id) && tour.partStatus(id) !== 'soon' && tour.partStatus(id) !== 'agent_off' && tour.partStatus(id) !== 'locked') ?? 2
})

watch(key, async (now, before) => {
  if (now && !before) opener = document.activeElement as HTMLElement | null
  if (now && window.innerWidth <= 960) tourBus.dispatchEvent(new Event(CLOSE_MENU))
  if (now) {
    await nextTick()
    root.value?.querySelector<HTMLElement>('[data-autofocus]')?.focus({ preventScroll: true })
  } else if (before && opener && opener.isConnected && !tour.running) {
    opener.focus({ preventScroll: true })
    opener = null
  }
})

function esc(e: KeyboardEvent) {
  if (e.key !== 'Escape' || !key.value) return
  e.stopPropagation()
  if (key.value === 'pause') void tour.continueTour()
  else if (key.value === 'impossible') tour.exit()
  else if (key.value === 'preparing') tour.cancelPrepare()
  else if (key.value === 'welcome1' || key.value === 'welcome2') tour.exit()
  else tour.closeDialog()
}
async function go(to: { name: string }) {
  tour.exit()
  await router.push(to)
}
const startNext = (id: PartId) => tour.startPart(id)
</script>

<template>
  <div v-if="key" ref="root" @keydown="esc">
    <div class="tr-scrim" />

    <!-- primeiro acesso -->
    <section v-if="key === 'offer'" class="tr-dialog" role="dialog" aria-modal="true" aria-labelledby="tr-h">
      <div class="tr-d-ico"><i class="pi pi-compass" aria-hidden="true" /></div>
      <h2 id="tr-h">Quer conhecer o sistema em 25 minutos?</h2>
      <p>Um passeio dentro do próprio sistema: você abre uma solicitação, executa uma tarefa, acompanha o andamento e, se desenha fluxos, altera um. <b>Você faz os cliques; nós mostramos onde.</b></p>
      <div class="tr-assure">
        <div><i class="pi pi-shield" aria-hidden="true" /><span>Tudo acontece num exemplo só seu. Nada do que você fizer aqui afeta processos reais.</span></div>
        <div><i class="pi pi-pause-circle" aria-hidden="true" /><span>Dá para pausar e voltar depois: Ajuda › Tour guiado › Continuar de onde parei.</span></div>
      </div>
      <div class="tr-b-foot">
        <button data-autofocus class="tm-btn primary" type="button" @click="tour.begin()">Começar o tour</button>
        <button class="tm-btn" type="button" @click="tour.snooze()">Agora não</button>
        <span class="sp" />
        <button class="tm-link-btn" type="button" @click="tour.dismiss()">Não mostrar de novo</button>
      </div>
    </section>

    <!-- 0.1 e 0.2 -->
    <section v-else-if="key === 'welcome1'" class="tr-bubble center" data-side="none" role="dialog" aria-modal="true" aria-label="Passo 1 de 3">
      <div class="tr-b-top"><span class="tr-kind explicar">Explicar</span><span class="tr-prog-txt">{{ bubbleHeader(1) }}</span></div>
      <div class="tr-bar" role="progressbar" aria-valuenow="1" aria-valuemin="1" aria-valuemax="3" :aria-label="bubbleHeader(1)"><i style="width:33%" /></div>
      <h3>Bem-vindo ao BPM</h3>
      <p>O BPM organiza trabalhos que se repetem em <b>fluxos</b>: etapas em ordem, um formulário em cada tarefa humana e um registro de tudo o que acontece. Cada vez que alguém executa um fluxo, nasce uma <b>solicitação</b>, com número próprio.</p>
      <p>O tour mostra isso na prática com o fluxo <b>Homologação de fornecedor</b>, de ponta a ponta.</p>
      <div class="tr-why"><b>Sobre o exemplo</b>O exemplo é uma cópia só sua, marcada com <span class="tr-seal"><i class="pi pi-compass" aria-hidden="true" /> Exemplo do tour</span>. Nada do que você fizer afeta processos reais.</div>
      <div class="tr-b-foot"><span class="sp" /><button class="tm-btn" type="button" @click="tour.exit()">Sair do tour</button><button data-autofocus class="tm-btn primary" type="button" @click="tour.dialog = 'welcome2'">Próximo</button></div>
    </section>
    <section v-else-if="key === 'welcome2'" class="tr-bubble center" data-side="none" role="dialog" aria-modal="true" aria-label="Passo 2 de 3">
      <div class="tr-b-top"><span class="tr-kind explicar">Explicar</span><span class="tr-prog-txt">{{ bubbleHeader(2) }}</span></div>
      <div class="tr-bar" role="progressbar" aria-valuenow="2" aria-valuemin="1" aria-valuemax="3" :aria-label="bubbleHeader(2)"><i style="width:66%" /></div>
      <h3>Como o tour funciona</h3>
      <div class="tr-assure" style="margin-top:4px">
        <div><i class="pi pi-bullseye" aria-hidden="true" /><span><b>Clique onde brilha.</b> O elemento destacado, com um contorno laranja, é o que você deve usar. O resto da tela escurece para ajudar a achar.</span></div>
        <div><i class="pi pi-hand-pointer" aria-hidden="true" /><span><b>Você faz, nós guiamos.</b> Nos passos de ação, o tour espera o seu clique. Se a tela não reagir, use <b>Já fiz</b> ou <b>Pular passo</b>.</span></div>
        <div><i class="pi pi-pause-circle" aria-hidden="true" /><span><b>Pause quando quiser.</b> Sair do tour guarda o ponto. Volte por Ajuda › Tour guiado › Continuar de onde parei.</span></div>
      </div>
      <p class="tr-hint">Teclado: Enter avança nos passos de explicar, Esc pausa e as setas voltam e avançam.</p>
      <div class="tr-b-foot"><button class="tm-btn" type="button" @click="tour.dialog = 'welcome1'"><i class="pi pi-angle-left" aria-hidden="true" /> Voltar</button><span class="sp" /><button class="tm-btn" type="button" @click="tour.exit()">Sair do tour</button><button data-autofocus class="tm-btn primary" type="button" @click="tour.prepareExample(null)">Próximo</button></div>
    </section>

    <!-- 0.3 preparando o exemplo -->
    <section v-else-if="key === 'preparing'" class="tr-bubble center" data-side="none" role="dialog" aria-modal="true" aria-label="Passo 3 de 3">
      <div class="tr-b-top"><span class="tr-kind observar">Observar</span><span class="tr-prog-txt">{{ bubbleHeader(3) }}</span></div>
      <div class="tr-bar" role="progressbar" aria-valuenow="3" aria-valuemin="1" aria-valuemax="3" :aria-label="bubbleHeader(3)"><i style="width:100%" /></div>
      <h3>Preparando o seu exemplo</h3>
      <p>Estamos criando uma cópia de <b>Homologação de fornecedor</b> só para você. Leva poucos segundos.</p>
      <ul class="tr-prep" role="status">
        <li><i class="pi" :class="tour.prepare.created ? 'pi-check-circle' : 'pi-spinner pi-spin'" aria-hidden="true" /> Cópia criada e marcada como exemplo</li>
        <li><i class="pi" :class="tour.prepare.published ? 'pi-check-circle' : tour.prepare.created ? 'pi-spinner pi-spin' : 'pi-circle'" aria-hidden="true" /> Publicando o exemplo (v1)</li>
        <li><i class="pi" :class="tour.prepare.ready ? 'pi-check-circle' : tour.prepare.published ? 'pi-spinner pi-spin' : 'pi-circle'" aria-hidden="true" /> Levando você à tela inicial da parte</li>
      </ul>
      <div v-if="tour.prepare.failed" class="tm-note err" role="alert"><i class="pi pi-times-circle" aria-hidden="true" /><span>{{ tour.prepare.failed }}</span></div>
      <div class="tr-b-foot"><span class="sp" /><button v-if="tour.prepare.failed" class="tm-btn" type="button" @click="tour.prepareExample(tour.partId ?? null)">Tentar de novo</button><button data-autofocus class="tm-btn" type="button" @click="tour.cancelPrepare()">Cancelar</button></div>
    </section>

    <!-- escolha das partes -->
    <section v-else-if="key === 'parts'" class="tr-dialog w920" role="dialog" aria-modal="true" aria-labelledby="tr-h">
      <h2 id="tr-h">Escolha por onde começar</h2>
      <p>Cada parte dura de 6 a 12 minutos e pode ser pausada. {{ withDesign ? (withAdmin ? 'A ordem sugerida é 1, 2, 3 e 4.' : 'A ordem sugerida é 1, 2 e 3.') : (withAdmin ? 'Para o seu perfil, a melhor ordem é 2 e 4.' : 'Para o seu perfil, a melhor parte é a 2.') }}</p>
      <div class="tr-parts">
        <article v-for="p in PARTS" :key="p.id" class="tr-part" :class="{ rec: recommended === p.id && tour.partStatus(p.id) !== 'locked' && tour.partStatus(p.id) !== 'soon' && tour.partStatus(p.id) !== 'agent_off', off: tour.partStatus(p.id) === 'locked' || tour.partStatus(p.id) === 'soon' || tour.partStatus(p.id) === 'agent_off' }" :aria-labelledby="`tr-part-${p.id}`">
          <span class="n" aria-hidden="true">{{ p.id }}</span>
          <h3 :id="`tr-part-${p.id}`">{{ p.title }}</h3>
          <span class="meta">≈ {{ p.minutes }} min · {{ stepsOf(p.id) }} passos</span>
          <p v-if="tour.partStatus(p.id) === 'locked' && p.needsAdmin">Somente usuários com o papel de administrador podem acessar esta parte.</p>
          <p v-else-if="tour.partStatus(p.id) === 'locked'">Para quem desenha fluxos. Você não tem esse perfil, então esta parte não aparece para você. Se precisar, peça ao administrador.</p>
          <p v-else-if="tour.partStatus(p.id) === 'agent_off'">O agente de IA está desligado nesta organização. Peça ao administrador para ligá-lo em Configurações.</p>
          <p v-else-if="p.id === 3 && !withDesign && !tour.stepsFor(3).some((s) => s.id === '3.1')">Mostra só o que o seu perfil pode abrir. Existe uma área só para administradores, explicada em uma frase.</p>
          <p v-else>{{ p.summary }}</p>
          <template v-if="tour.partStatus(p.id) === 'soon'">
            <span class="st"><i class="pi pi-clock" aria-hidden="true" /> Em breve</span>
          </template>
          <template v-else-if="tour.partStatus(p.id) === 'agent_off'">
            <span class="st"><i class="pi pi-lock" aria-hidden="true" /> Agente desligado</span>
          </template>
          <template v-else-if="tour.partStatus(p.id) === 'locked'">
            <span v-if="p.needsAdmin" class="st"><i class="pi pi-lock" aria-hidden="true" /> Somente administradores</span>
            <span v-else class="st"><i class="pi pi-lock" aria-hidden="true" /> Para quem desenha fluxos</span>
          </template>
          <template v-else-if="tour.partStatus(p.id) === 'in_progress'">
            <span class="st">Em andamento · passo {{ tour.resumeInfo(p.id)?.n }} de {{ tour.resumeInfo(p.id)?.total }}</span>
            <span class="tr-pbar" role="progressbar" :aria-valuenow="tour.resumeInfo(p.id)?.pct ?? 0" aria-valuemin="0" aria-valuemax="100" :aria-label="`Parte ${p.id}: andamento`"><i :style="{ width: `${tour.resumeInfo(p.id)?.pct ?? 0}%` }" /></span>
            <button :data-autofocus="recommended === p.id ? '' : undefined" class="tm-btn primary" type="button" @click="tour.resumeTour()">Continuar</button>
          </template>
          <template v-else-if="tour.partStatus(p.id) === 'completed'">
            <span class="st"><i class="pi pi-check-circle" style="color:#2e7d5b" aria-hidden="true" /> Concluída</span>
            <button class="tm-btn" type="button" @click="tour.redoPart(p.id)">Refazer</button>
          </template>
          <template v-else>
            <span class="st">{{ recommended === p.id ? 'Comece por aqui' : 'Não iniciada' }}</span>
            <button :data-autofocus="recommended === p.id ? '' : undefined" class="tm-btn" :class="{ primary: recommended === p.id }" type="button" @click="startNext(p.id)">Começar</button>
          </template>
        </article>
      </div>
      <div class="tr-b-foot"><button class="tm-btn" type="button" @click="tour.closeDialog()">Sair</button><span class="sp" /><button v-if="exampleReady" class="tm-link-btn" type="button" @click="tour.removeExample()">{{ tour.confirmRemove ? 'Confirmar: remover o exemplo do tour' : 'Remover o exemplo do tour' }}</button></div>
    </section>

    <!-- fim de parte -->
    <section v-else-if="key === 'partEnd' && finishedPart" class="tr-dialog w720" role="dialog" aria-modal="true" aria-labelledby="tr-h">
      <div class="tr-d-ico"><i class="pi pi-check-circle" aria-hidden="true" /></div>
      <h2 id="tr-h">Parte {{ finishedPart.id }} concluída: {{ finishedPart.title.toLowerCase() }}</h2>
      <p><b>O que você viu:</b></p>
      <ul class="tr-seen"><li v-for="s in finishedPart.seen" :key="s"><i class="pi pi-check" aria-hidden="true" /><span>{{ s }}</span></li></ul>
      <p><b>Para continuar:</b></p>
      <div class="tr-b-foot" style="margin-top:4px">
        <button v-if="finishedPart.id === 1" data-autofocus class="tm-btn primary" type="button" @click="startNext(2)">Fazer a Parte 2</button>
        <button v-if="finishedPart.id === 2 && tour.partStatus(3) === 'not_started'" data-autofocus class="tm-btn primary" type="button" @click="startNext(3)">Fazer a Parte 3 (recursos de IA)</button>
        <button v-else-if="finishedPart.id === 2 && tour.partStatus(4) === 'not_started'" data-autofocus class="tm-btn primary" type="button" @click="startNext(4)">Fazer a Parte 4 (administração)</button>
        <button v-if="finishedPart.id === 3 && tour.partStatus(4) === 'not_started'" class="tm-btn primary" type="button" @click="startNext(4)">Fazer a Parte 4 (administração)</button>
        <button class="tm-btn" :class="{ primary: finishedPart.id !== 2 }" :data-autofocus="finishedPart.id !== 2 ? '' : undefined" type="button" @click="go({ name: 'catalog' })">Ir ao Catálogo</button>
        <button v-if="!inKnowledge" class="tm-btn" type="button" @click="go({ name: 'docs-knowledge-home' })">Abrir a Base de conhecimento</button>
      </div>
      <div class="tr-b-foot">
        <button class="tm-link-btn" type="button" @click="tour.redoPart(finishedPart.id)">Refazer esta parte</button>
        <button v-if="exampleReady" class="tm-link-btn" type="button" :disabled="tour.busy" @click="tour.removeExample()">{{ tour.confirmRemove ? 'Confirmar: remover o exemplo do tour' : 'Remover o exemplo do tour' }}</button>
        <span class="sp" /><button class="tm-btn" type="button" @click="tour.exit()">Fechar</button>
      </div>
      <p v-if="exampleReady" class="tr-meta" style="margin-top:12px">O exemplo some sozinho 14 dias depois do último uso. Remover apaga o fluxo e as solicitações do exemplo; o registro de auditoria permanece.</p>
      <p v-else class="tr-meta" style="margin-top:12px">Seu exemplo foi removido. Para repetir o tour, use Refazer esta parte; as partes que usam o exemplo o recriam.</p>
    </section>

    <!-- pausa -->
    <section v-else-if="key === 'pause'" class="tr-dialog w460" role="dialog" aria-modal="true" aria-labelledby="tr-h">
      <h2 id="tr-h">Quer continuar o tour?</h2>
      <p>Pausamos o tour. Seu ponto está guardado: <b>{{ where }}</b>.</p>
      <div class="tr-b-foot"><button data-autofocus class="tm-btn primary" type="button" @click="tour.continueTour()">Continuar o tour</button><button class="tm-btn" type="button" @click="tour.exit()">Sair do tour</button></div>
      <p class="tr-meta" style="margin-top:12px">Para voltar depois: Ajuda › Tour guiado › Continuar de onde parei.</p>
    </section>

    <!-- passo impossível -->
    <section v-else-if="key === 'impossible'" class="tr-dialog w460" role="alertdialog" aria-modal="true" aria-labelledby="tr-h">
      <h2 id="tr-h">Não conseguimos continuar daqui</h2>
      <p>O botão deste passo não está nesta tela. Pode ser que a tela tenha mudado ou que o seu perfil não permita esta ação. O tour não pede nada que você não possa fazer.</p>
      <div class="tr-b-foot"><button data-autofocus class="tm-btn primary" type="button" @click="tour.closeDialog(); tour.back()">Voltar ao passo anterior</button><button class="tm-btn" type="button" @click="tour.skipStep()">Pular passo</button><button class="tm-btn" type="button" @click="tour.exit()">Sair do tour</button></div>
    </section>

    <!-- tela estreita -->
    <section v-else-if="key === 'narrow'" class="tr-dialog w460" role="dialog" aria-modal="true" aria-labelledby="tr-h">
      <h2 id="tr-h">Para o tour completo, use uma tela maior</h2>
      <p>O tour mostra o menu e o editor lado a lado, e isso não cabe numa tela estreita. <span v-if="withAdmin">Somente administradores podem ver a Parte 4, a visão da administração, em modo de leitura.</span></p>
      <div class="tr-b-foot"><button v-if="withAdmin" data-autofocus class="tm-btn primary" type="button" @click="tour.startReading()">Ver só a Parte 4 (leitura)</button><button class="tm-btn" type="button" @click="tour.closeDialog()">Sair</button></div>
    </section>
  </div>
</template>
