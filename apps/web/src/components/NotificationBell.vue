<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useNotifications } from '@/stores/notifications'
import { useNotify } from '@/composables/notify'
import { notificationIcon, relativeTime } from '@/composables/notificationView'
import type { UserNotification } from '@/api/types'

const store = useNotifications()
const router = useRouter()
const route = useRoute()
const notify = useNotify()
const open = ref(false)
const loading = ref(false)
const root = ref<HTMLElement | null>(null)
const button = ref<HTMLButtonElement | null>(null)

const label = computed(() => (store.unreadCount ? `Notificações, ${store.unreadCount} não lidas` : 'Notificações'))

async function toggle() {
  open.value = !open.value
  if (!open.value) return
  loading.value = true
  try { await store.refreshList() } catch (e) { notify.error(e, 'Não foi possível carregar as notificações') } finally { loading.value = false }
}
function close(returnFocus = true) {
  if (!open.value) return
  open.value = false
  if (returnFocus) void nextTick(() => button.value?.focus())
}
function onDocClick(e: MouseEvent) {
  if (root.value && !root.value.contains(e.target as Node)) close(false)
}
function onKey(e: KeyboardEvent) {
  if (e.key === 'Escape') close()
}
watch(open, (v) => {
  if (v) { document.addEventListener('click', onDocClick); document.addEventListener('keydown', onKey) }
  else { document.removeEventListener('click', onDocClick); document.removeEventListener('keydown', onKey) }
})
watch(() => route.fullPath, () => close(false))
onBeforeUnmount(() => { document.removeEventListener('click', onDocClick); document.removeEventListener('keydown', onKey) })

async function go(n: UserNotification) {
  close(false)
  if (!n.readAt) { try { await store.markRead([n.id]) } catch { /* abrir o destino vale mais que o carimbo de leitura */ } }
  void router.push(n.url)
}
async function markAll() {
  try { await store.markAllRead() } catch (e) { notify.error(e, 'Não foi possível marcar como lidas') }
}
</script>

<template>
  <div ref="root" class="o4-bellwrap">
    <button ref="button" type="button" class="tm-btn icon o4-bell" :class="{ open }" :aria-label="label" aria-haspopup="dialog" :aria-expanded="open" @click="toggle">
      <i class="pi pi-bell" aria-hidden="true" />
      <span v-if="store.unreadCount" class="o4-badge" aria-hidden="true">{{ store.badge }}</span>
    </button>
    <div v-if="open" class="o4-npanel" role="dialog" aria-label="Notificações">
      <div class="o4-nhead">
        <strong>Notificações</strong>
        <button v-if="store.unreadCount" type="button" class="tm-link-btn" @click="markAll">Marcar todas como lidas</button>
      </div>
      <div v-if="loading && !store.items.length" class="o4-sempty" role="status">Carregando…</div>
      <div v-else-if="!store.items.length" class="o4-sempty"><i class="pi pi-bell" aria-hidden="true" /><span>Nada novo por aqui. Os avisos de tarefas, prazos e menções aparecem aqui e ficam por 90 dias.</span></div>
      <a v-for="n in store.items" v-else :key="n.id" class="o4-n" :class="{ unread: !n.readAt }" :href="n.url" @click.prevent="go(n)">
        <span class="o4-n-ic"><i class="pi" :class="notificationIcon(n)" aria-hidden="true" /></span>
        <span class="o4-n-t"><b>{{ n.title }}</b><small v-if="n.subtitle">{{ n.subtitle }}</small></span>
        <span class="o4-n-w">{{ relativeTime(n.createdAt) }}<i v-if="!n.readAt" class="o4-dot" aria-label="Não lida" /></span>
      </a>
      <div class="o4-nfoot"><RouterLink :to="{ name: 'notifications' }">Ver todas as notificações</RouterLink></div>
    </div>
  </div>
</template>
