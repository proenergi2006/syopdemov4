<script setup lang="ts">

/*
|--------------------------------------------------------------------------
| Kerangka dialog yang dipakai seluruh modul
|--------------------------------------------------------------------------
| KABURNYA LATAR BUKAN URUSAN KOMPONEN INI.
|
| Kaburnya dipasang sekali untuk seluruh aplikasi di
| resources/styles/_overlay-blur.scss, menempel pada lapisan gelap yang
| dibuat Vuetify sendiri. Jadi dialog mana pun -- yang memakai komponen ini
| maupun yang masih menulis VDialog langsung -- sudah kabur latarnya, dan
| tidak ada modul yang bisa lupa.
|
| Yang disediakan komponen ini adalah BENTUKNYA: kepala, pemisah, isi, dan
| kaki tombol pada tempat yang sama di setiap modul.
|
| KENAPA ITU PERLU DISATUKAN.
|
| Dialog yang disalin akan berbeda pelan-pelan. Satu modul memberi judulnya
| VCardTitle, satu lagi menulisnya di dalam VCardText; pemisahnya ada di satu
| tempat dan hilang di tempat lain; tombol Tutup berpindah sisi mengikuti
| selera yang menulis; lebarnya 520 di sini dan 600 di sana tanpa sebab.
| Tidak ada satu pun yang salah, tapi gabungannya membuat aplikasinya terasa
| dikerjakan banyak orang yang tidak saling bicara.
|
| KENAPA persistent SEJAK AWAL MENYALA.
|
| Hampir seluruh dialog di aplikasi ini memuat isian -- catatan penolakan,
| nominal, alasan. Menutupnya karena tangan tergeser ke luar dialog berarti
| isian itu hilang tanpa pernah ditanya. Yang ingin ditutup masih punya dua
| jalan yang jelas: tanda silang di kanan atas dan tombol di kakinya. Dialog
| yang memang hanya memperlihatkan sesuatu boleh mematikannya sendiri lewat
| :persistent="false".
|
| YANG SENGAJA TIDAK DIKERJAKAN DI SINI.
|
| Komponen ini tidak bertanya "yakin?". Pertanyaan itu tetap milik tombol
| yang MENGERJAKAN, lewat showConfirmAlert, supaya satu aksi ditanyakan tepat
| sekali -- bukan sekali saat dialognya dibuka dan sekali lagi saat tombolnya
| ditekan.
|--------------------------------------------------------------------------
*/

import { computed, useSlots } from 'vue'
import { useI18n } from 'vue-i18n'

const props = withDefaults(
  defineProps<{

    /** Terbuka atau tidak. Dipakai dengan v-model. */
    modelValue: boolean

    /** Judul di kepala dialog. Boleh diganti slot #title bila perlu tag lain. */
    title?: string

    /** Keterangan kecil di bawah judul -- nomor dokumen, nominal, dan sejenisnya. */
    subtitle?: string

    /** Ikon bulat di sisi kiri judul. Kosong berarti tanpa ikon. */
    icon?: string
    iconColor?: string

    /** Lebar maksimalnya. 600 dipilih sebagai angka baku supaya seragam. */
    maxWidth?: number | string

    /** Selayar penuh -- untuk isi yang memang tidak bisa dipersempit. */
    fullscreen?: boolean

    /** Lihat alasannya di keterangan atas. */
    persistent?: boolean

    /** Isinya yang bergulir, bukan seluruh dialognya. */
    scrollable?: boolean

    /** Garis pemuatan di tepi atas kartu. */
    loading?: boolean

    /** Menyembunyikan tanda silang di kanan atas. */
    hideClose?: boolean

    /** Pemisah di atas dan di bawah isinya. */
    dividers?: boolean
  }>(),
  {
    title: '',
    subtitle: '',
    icon: '',
    iconColor: 'primary',
    maxWidth: 600,
    fullscreen: false,
    persistent: true,
    scrollable: true,
    loading: false,
    hideClose: false,
    dividers: true,
  },
)

const emit = defineEmits<{
  (e: 'update:modelValue', nilai: boolean): void
  (e: 'close'): void
}>()

const { t } = useI18n()
const slots = useSlots()

/*
| Kepalanya hanya dibuat bila ada yang mengisinya. Dialog tanpa judul tidak
| boleh menyisakan ruang kosong di atas isinya.
*/
const adaKepala = computed(
  () => Boolean(props.title || props.subtitle || slots.title || slots.subtitle),
)

const tutup = (): void => {
  emit('update:modelValue', false)
  emit('close')
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    :max-width="fullscreen ? undefined : maxWidth"
    :fullscreen="fullscreen"
    :persistent="persistent"
    :scrollable="scrollable"
    @update:model-value="(nilai: boolean) => emit('update:modelValue', nilai)"
  >
    <VCard :loading="loading">
      <VCardItem v-if="adaKepala">
        <template
          v-if="icon"
          #prepend
        >
          <VAvatar
            :color="iconColor"
            variant="tonal"
            size="40"
          >
            <VIcon :icon="icon" />
          </VAvatar>
        </template>

        <VCardTitle>
          <slot name="title">
            {{ title }}
          </slot>
        </VCardTitle>

        <VCardSubtitle v-if="subtitle || slots.subtitle">
          <slot name="subtitle">
            {{ subtitle }}
          </slot>
        </VCardSubtitle>

        <template
          v-if="!hideClose"
          #append
        >
          <VBtn
            icon="tabler-x"
            variant="text"
            color="default"
            density="comfortable"
            :aria-label="t('common.actions.close')"
            @click="tutup"
          />
        </template>
      </VCardItem>

      <VDivider v-if="dividers && adaKepala" />

      <VCardText>
        <slot :tutup="tutup" />
      </VCardText>

      <template v-if="slots.actions || slots.actionsStart">
        <VDivider v-if="dividers" />

        <VCardActions>
          <slot
            name="actionsStart"
            :tutup="tutup"
          />

          <VSpacer />

          <slot
            name="actions"
            :tutup="tutup"
          />
        </VCardActions>
      </template>
    </VCard>
  </VDialog>
</template>
