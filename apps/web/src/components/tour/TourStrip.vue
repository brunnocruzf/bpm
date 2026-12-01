<script setup lang="ts">
/** Faixa dispensável para quem já usava o sistema antes do tour (sem diálogo). Aparece no Catálogo. */
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { useTour } from '@/tour/useTour'

const tour = useTour()
const route = useRoute()
const show = computed(() => tour.stripOpen && tour.eligible && route.name === 'catalog' && !tour.running && !tour.dialog)
</script>

<template>
  <div v-if="show" class="tr-strip" role="region" aria-label="Tour guiado">
    <i class="pi pi-compass" aria-hidden="true" />
    <span><b>Novo por aqui?</b> Faça o tour guiado de 25 minutos e veja o sistema funcionando num exemplo só seu.</span>
    <span class="sp" />
    <button class="tm-btn small primary" type="button" @click="tour.begin()">Conhecer o tour</button>
    <button class="tm-btn small" type="button" @click="tour.dismiss()">Dispensar</button>
  </div>
</template>
