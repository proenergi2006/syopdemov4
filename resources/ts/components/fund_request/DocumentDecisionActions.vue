<script setup lang="ts">

/*
|--------------------------------------------------------------------------
| Kaki dialog detail: keputusan yang bisa diambil atas dokumennya
|--------------------------------------------------------------------------
| Dibuat supaya modul berdokumen berikutnya TIDAK perlu menulis deretan
| tombol ini lagi. Yang perlu disediakan modulnya tinggal dua hal:
|
|   1. detail.can dari servernya -- pintu mana yang terbuka bagi pembacanya;
|   2. satu penangan @act, yang sudah dipunyai setiap modul karena menu di
|      daftarnya memanggil aksi yang sama persis.
|
| MENGAPA BUKAN SEKADAR MENYALIN TOMBOLNYA.
|
| Yang disalin akan berbeda. Urutannya bergeser, warnanya ikut selera yang
| menulis, satu modul lupa memasang Kembalikan, dan Tutup berpindah tempat
| mengikuti ada-tidaknya tombol lain. Pada deretan ini perbedaan itu bukan
| soal rapi: Setujui dan Tolak bersebelahan, dan yang tertukar tidak bisa
| ditarik kembali.
|
| YANG SENGAJA TIDAK DIKERJAKAN DI SINI.
|
| Komponen ini tidak bertanya "yakin?", tidak memanggil API, dan tidak tahu
| apa-apa tentang dokumennya. Ia hanya mengumumkan keputusan apa yang dipilih
| orang. Pertanyaan konfirmasinya ada di tombol yang MENGERJAKAN, yaitu di
| dalam dialog catatan masing-masing modul -- menaruhnya di sini berarti
| bertanya sebelum orangnya selesai memutuskan.
|--------------------------------------------------------------------------
*/

import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { DecisionAbility, DecisionKind } from '@/components/fund_request/decision'
import {
  DECISION_LABEL_KEY,
  DECISION_ORDER,
  DECISION_STYLE,
} from '@/components/fund_request/decision'

const props = withDefaults(
  defineProps<{

    /** Pintu yang terbuka, dari server. Null/undefined berarti belum dimuat. */
    can?: DecisionAbility | null

    /*
    | Nama tombol per keputusan, bila modulnya memakai istilah sendiri.
    | "Terima Uang" di Petty Cash tidak sama artinya dengan "Terima Berkas"
    | di Realisasi, dan menyamakannya demi keseragaman justru menyesatkan.
    |
    | Yang tidak diisi memakai kalimat bawaan di common.
    */
    labels?: Partial<Record<DecisionKind, string>>

    /*
    | Penanda sibuk. Boleh satu untuk semuanya, atau per keputusan bila
    | modulnya memang memisahkan penandanya.
    */
    loading?: boolean | Partial<Record<DecisionKind, boolean>>

    /** Tombol Tutup, paling kanan. Dimatikan bila kakinya dipakai lain. */
    showClose?: boolean
    closeLabel?: string
  }>(),
  {
    can: null,
    labels: () => ({}),
    loading: false,
    showClose: true,
    closeLabel: '',
  },
)

const emit = defineEmits<{
  (e: 'act', jenis: DecisionKind): void
  (e: 'close'): void
}>()

const { t } = useI18n()

/*
| Tombol yang benar-benar tampil, sudah berurutan.
|
| Dihitung di sini, bukan lima v-if di template: lima v-if berarti lima
| tempat yang bisa salah urutan, dan urutannya justru yang hendak dijaga
| berkas ini.
*/
const tombol = computed(() =>
  DECISION_ORDER
    .filter(jenis => props.can?.[jenis] === true)
    .map(jenis => ({
      jenis,
      ...DECISION_STYLE[jenis],
      label: props.labels?.[jenis] || t(DECISION_LABEL_KEY[jenis]),
    })),
)

const sibuk = (jenis: DecisionKind): boolean => {
  if (typeof props.loading === 'boolean')
    return props.loading

  return props.loading?.[jenis] === true
}
</script>

<template>
  <VCardActions class="fr-decision justify-end flex-wrap gap-2">
    <!--
      Slot kiri: tombol khas modulnya yang BUKAN keputusan atas dokumen --
      Cetak, Unduh, Lihat Perdin. Ditaruh sebelum deretan keputusan supaya
      keputusannya tetap bertetangga dengan Tutup di kanan, di tempat yang
      sama pada setiap modul.
    -->
    <slot name="awal" />

    <VSpacer />

    <VBtn
      v-for="b in tombol"
      :key="b.jenis"
      :color="b.color"
      :prepend-icon="b.icon"
      variant="tonal"
      class="text-none"
      :disabled="sibuk(b.jenis)"
      @click="emit('act', b.jenis)"
    >
      {{ b.label }}
    </VBtn>

    <VBtn
      v-if="props.showClose"
      variant="tonal"
      color="secondary"
      class="text-none"
      @click="emit('close')"
    >
      {{ props.closeLabel || t('common.actions.close') }}
    </VBtn>
  </VCardActions>
</template>

<style scoped>
/*
| Pada modal sempit deretannya turun ke baris berikutnya; tanpa jarak atas,
| baris keduanya menempel pada baris pertama dan terbaca seperti satu blok
| tombol yang berantakan.
*/
.fr-decision {
  row-gap: 0.5rem;
}
</style>
