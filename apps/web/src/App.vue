<script setup lang="ts">
import Toast from 'primevue/toast'
import ConfirmDialog from 'primevue/confirmdialog'
import { useRouter } from 'vue-router'
import { useNotifications } from '@/stores/notifications'
import TourHost from '@/components/tour/TourHost.vue'

const router = useRouter()
const notifications = useNotifications()

/** Aviso de notificação nova (tempo real): clicar abre o destino e marca como lida; o X só fecha o aviso. */
function onToastClick({ originalEvent, message }: { originalEvent: Event; message: { data?: { url?: string; notificationId?: string } } }) {
  const data = message.data
  if (!data?.url || (originalEvent.target as HTMLElement | null)?.closest('.p-toast-close-button')) return
  if (data.notificationId) void notifications.markRead([data.notificationId]).catch(() => undefined) // abrir o destino vale mais que o carimbo
  void router.push(data.url)
}
</script>

<template>
  <Toast position="bottom-right" :on-click="onToastClick" />
  <ConfirmDialog />
  <RouterView />
  <TourHost />
</template>
