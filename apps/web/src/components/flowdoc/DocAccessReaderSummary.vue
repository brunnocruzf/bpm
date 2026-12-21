<script setup lang="ts">
/**
 * Resumo somente leitura de acesso para leitor comum.
 * Componente isolado conforme pedido no ticket FE2 para facilitar troca/ocultação se decisão mudar.
 */
import UserAvatar from '@/components/UserAvatar.vue'
import type { DocAccess, DocItem } from './types'

defineProps<{
  item: DocItem
  access: DocAccess | null
}>()
</script>

<template>
  <section class="tm-panel">
    <div class="tm-panel-head">
      <div class="tm-panel-title">Resumo de acesso</div>
    </div>
    <div class="tm-panel-body">
      <dl class="tm-kv">
        <dt>Dono do processo</dt>
        <dd class="dx-owner">
          <template v-if="access?.owner || item.owner">
            <UserAvatar :name="(access?.owner ?? item.owner)!.name" :size="20" />
            {{ (access?.owner ?? item.owner)!.name }}
          </template>
          <span v-else class="tm-muted">Não definido</span>
        </dd>
        <dt>Quem pode ler</dt>
        <dd>
          <template v-if="!access || access.readers === 'all'">Todos os usuários autenticados</template>
          <template v-else>Grupos: {{ access.readers.groups.map((g) => g.name).join(', ') || 'Restrito' }}</template>
        </dd>
        <dt>Sua permissão</dt>
        <dd>Leitura da revisão vigente</dd>
      </dl>
      <p class="tm-hint" style="margin:10px 0 0">Para sugerir uma mudança neste documento, fale com o dono do processo.</p>
    </div>
  </section>
</template>

<style scoped>
.dx-owner { display: inline-flex; align-items: center; gap: 6px; }
</style>
