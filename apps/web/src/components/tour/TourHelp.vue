<script setup lang="ts">
/** Item "Tour guiado" do bloco Ajuda (todos os perfis), com "Continuar de onde parei" quando há progresso. */
import { useTour } from '@/tour/useTour'

const tour = useTour()
</script>

<template>
  <template v-if="tour.eligible && tour.server">
    <button class="tm-side-item" type="button" data-tour="menu-tour" @click="tour.begin()"><i class="pi pi-compass" aria-hidden="true" />Tour guiado</button>
    <div v-if="tour.resume" class="tr-help-sub">
      <button type="button" @click="tour.resumeTour()">
        <b>Continuar de onde parei</b>
        <span>Parte {{ tour.resume.part }} · passo {{ tour.resume.n }} de {{ tour.resume.total }}</span>
        <span class="tr-pbar" role="progressbar" :aria-valuenow="tour.resume.pct" aria-valuemin="0" aria-valuemax="100" aria-label="Andamento do tour"><i :style="{ width: `${tour.resume.pct}%` }" /></span>
      </button>
    </div>
  </template>
</template>
