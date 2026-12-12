<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useNotifications } from '@/stores/notifications'
import { useNotify } from '@/composables/notify'
import { clockTime, dayGroup, notificationIcon } from '@/composables/notificationView'
import type { UserNotification } from '@/api/types'

const store = useNotifications()
const router = useRouter()
const notify = useNotify()
const tab = ref<'all' | 'unread'>('all')
const items = ref<UserNotification[]>([])
const page = ref(1)
const lastPage = ref(1)
const loading = ref(true)

async function load(reset = true) {
  if (reset) { page.value = 1; items.value = [] }
  loading.value = true
  try {
    const res = await store.fetchPage(tab.value === 'unread', page.value)
    items.value = reset ? res.data : [...items.value, ...res.data]
    lastPage.value = res.meta.lastPage
  } catch (e) { notify.error(e, 'Não foi possível carregar as notificações') } finally { loading.value = false }
}
async function more() { page.value += 1; await load(false) }
onMounted(() => load())
watch(tab, () => load())

const groups = computed(() => {
  const out: { title: string; items: UserNotification[] }[] = []
  for (const n of items.value) {
    const title = dayGroup(n.createdAt)
    const last = out[out.length - 1]
    if (last?.title === title) last.items.push(n)
    else out.push({ title, items: [n] })
  }
  return out
})

async function open(n: UserNotification) {
  if (!n.readAt) { try { await store.markRead([n.id]) } catch { /* abrir o destino vale mais */ } }
  void router.push(n.url)
}
async function markAll() {
  try { await store.markAllRead(); await load() } catch (e) { notify.error(e, 'Não foi possível marcar como lidas') }
}
</script>

<template>
  <div class="tm-crumbs"><RouterLink to="/">Início</RouterLink><span class="sep">›</span><span>Notificações</span></div>
  <div class="tm-heading">
    <div>
      <h1>Notificações</h1>
      <p class="tm-subtitle">Avisos de tarefas, prazos e menções. As notificações são apagadas depois de 90 dias.</p>
    </div>
    <div class="tm-actions"><button class="tm-btn" type="button" :disabled="!store.unreadCount" @click="markAll">Marcar todas como lidas</button></div>
  </div>
  <div class="tm-tabbar" role="tablist">
    <button class="tm-tab" role="tab" :aria-selected="tab === 'all'" :class="{ active: tab === 'all' }" @click="tab = 'all'">Todas</button>
    <button class="tm-tab" role="tab" :aria-selected="tab === 'unread'" :class="{ active: tab === 'unread' }" @click="tab = 'unread'">Não lidas <span v-if="store.unreadCount" class="tm-tab-count">{{ store.unreadCount }}</span></button>
  </div>
  <div v-if="loading && !items.length" class="tm-empty" role="status">Carregando as notificações...</div>
  <div v-else-if="!items.length" class="tm-empty"><strong>{{ tab === 'unread' ? 'Nenhuma notificação não lida' : 'Nada novo por aqui' }}</strong>Os avisos de tarefas, prazos e menções aparecem aqui e ficam por 90 dias.</div>
  <section v-else class="tm-panel o4-nlist">
    <template v-for="g in groups" :key="g.title">
      <div class="o4-ng">{{ g.title }}</div>
      <a v-for="n in g.items" :key="n.id" class="o4-n" :class="{ unread: !n.readAt }" :href="n.url" @click.prevent="open(n)">
        <span class="o4-n-ic"><i class="pi" :class="notificationIcon(n)" aria-hidden="true" /></span>
        <span class="o4-n-t"><b>{{ n.title }}</b><small v-if="n.subtitle">{{ n.subtitle }}</small></span>
        <span class="o4-n-w">{{ clockTime(n.createdAt) }}<i v-if="!n.readAt" class="o4-dot" aria-label="Não lida" /></span>
      </a>
    </template>
    <div v-if="page < lastPage" class="o4-more"><button class="tm-btn small" type="button" :disabled="loading" @click="more">Mostrar mais</button></div>
  </section>
</template>
