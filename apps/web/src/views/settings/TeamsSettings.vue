<script setup lang="ts">
/** Notificações no Teams (N08): canal opcional que repete, para os mesmos destinatários, os avisos que já vão por e-mail. */
import { computed, onMounted, ref, watch } from 'vue'
import { api } from '@/api/http'
import type { TeamsSettingValue } from '@/api/types'
import { useSetting } from '@/composables/useSetting'
import { useNotify } from '@/composables/notify'
import SettingHeader from '@/components/settings/SettingHeader.vue'

const emit = defineEmits<{ changed: [] }>()
const notify = useNotify()
const { setting, saving, err, load, save } = useSetting<TeamsSettingValue>('teams')
const enabled = ref(false)
const connectionId = ref<string | null>(null)
const testing = ref(false)

const value = computed(() => setting.value?.value)
const dirty = computed(() => enabled.value !== !!value.value?.enabled || (connectionId.value ?? null) !== (value.value?.connectionId ?? null))

watch(setting, () => {
  enabled.value = !!setting.value?.value?.enabled
  connectionId.value = setting.value?.value?.connectionId ?? null
})
onMounted(load)

async function submit() {
  if (await save({ enabled: enabled.value, connectionId: connectionId.value })) emit('changed')
}
async function sendTest() {
  testing.value = true
  try {
    const res = await api<{ ok: boolean; message: string }>('/admin/settings/teams/test', { method: 'POST' })
    if (res.ok) notify.success(res.message)
    else notify.error(new Error(res.message), 'Não foi possível enviar a mensagem de teste')
  } catch (e) {
    notify.error(e, 'Não foi possível enviar a mensagem de teste')
  } finally { testing.value = false }
}
</script>

<template>
  <SettingHeader :setting="setting" title="Notificações no Teams" subtitle="Canal opcional: além do e-mail e do sino, o BPM manda uma mensagem a cada pessoa no Teams, por uma conexão do catálogo de integrações." />
  <section class="tm-panel">
    <div class="tm-panel-body">
      <div class="sw-row">
        <label class="sw"><input v-model="enabled" type="checkbox" aria-label="Enviar avisos pelo Teams" /><i /></label>
        <div>
          <b>Enviar avisos também pelo Teams</b>
          <p>Os mesmos avisos que hoje vão por e-mail também vão pelo Teams, para os mesmos destinatários. Nenhum aviso novo é criado.</p>
        </div>
      </div>

      <div class="tm-field" style="margin-top:16px">
        <label for="teams-connection">Conexão do catálogo <span v-if="enabled">*</span></label>
        <select id="teams-connection" v-model="connectionId">
          <option :value="null">Nenhuma conexão escolhida</option>
          <option v-for="c in value?.eligibleConnections ?? []" :key="c.id" :value="c.id">{{ c.name }}</option>
        </select>
        <div v-if="err('connectionId')" class="tm-hint err">{{ err('connectionId') }}</div>
        <div class="tm-hint">As conexões ficam em Integrações e entregas. Para funcionar, a organização precisa instalar no Teams o aplicativo de avisos do BPM, e a conexão precisa da permissão TeamsActivity.Send. Peça a quem administra o Microsoft 365.</div>
      </div>

      <div v-if="value?.preview" class="tm-field">
        <label>Pré-visualização da mensagem</label>
        <div class="teams-preview">
          <b>{{ value.preview.title }}</b>
          <span>{{ value.preview.subtitle }}</span>
          <span>{{ value.preview.due }}</span>
          <a href="#" @click.prevent>{{ value.preview.action }}</a>
        </div>
        <div class="tm-hint">{{ value.preview.note }}</div>
      </div>

      <div class="tm-actions" style="margin-top:14px">
        <button class="tm-btn primary" type="button" :disabled="saving" @click="submit">Salvar</button>
        <button class="tm-btn" type="button" :disabled="testing || dirty || !value?.enabled" :title="dirty ? 'Salve as alterações para testar' : undefined" @click="sendTest">Enviar mensagem de teste para mim</button>
      </div>
    </div>
  </section>
</template>

<style scoped>
.sw-row { display: flex; gap: 14px; align-items: flex-start; }
.sw-row b { font-size: 13px; color: #172230; }
.sw-row p { margin: 3px 0 0; font-size: 12px; color: #53677a; max-width: 640px; }
.sw { position: relative; display: inline-block; width: 42px; height: 24px; flex: none; }
.sw input { position: absolute; opacity: 0; inset: 0; margin: 0; cursor: pointer; width: 100%; height: 100%; }
.sw i { position: absolute; inset: 0; border-radius: 999px; background: #c5d0da; pointer-events: none; transition: 0.15s; }
.sw i::after { content: ''; position: absolute; left: 3px; top: 3px; width: 18px; height: 18px; border-radius: 50%; background: #fff; transition: 0.15s; }
.sw input:checked + i { background: var(--brand); }
.sw input:checked + i::after { left: 21px; }
.sw input:focus-visible + i { outline: 2px solid var(--brand); outline-offset: 2px; }
.teams-preview { display: flex; flex-direction: column; gap: 3px; border: 1px solid var(--line); border-left: 3px solid #6264a7; border-radius: 8px; padding: 12px 14px; max-width: 420px; background: #f8f8fc; font-size: 13px; }
.teams-preview b { color: #172230; }
.teams-preview span { color: #43586a; }
.teams-preview a { color: #6264a7; font-weight: 700; margin-top: 4px; }
.err { color: var(--red); }
</style>
