<script lang="ts" setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

/*
|--------------------------------------------------------------------------
| Jam penyegaran terakhir sebuah daftar
|--------------------------------------------------------------------------
| Pasangan wajib dari penyegaran senyap. Lihat keterangan panjangnya di
| useRefreshStamp, yang menyediakan ketiga nilai di bawah ini.
|
| Dibuat satu komponen, bukan disalin ke sebelas halaman daftar: kalimatnya,
| ikonnya, dan aturan kapan ia berubah jadi peringatan harus sama di semua
| tempat. Sebelas salinan berarti sebelas kesempatan untuk berbeda.
|--------------------------------------------------------------------------
*/
interface Props {

  /* Kapan jawaban server terakhir masuk. Null = belum pernah. */
  at: Date | null

  /* Jamnya yang sudah berbentuk teks, dari jamSegar. */
  time: string

  /* Panjang rentetan kegagalan yang sedang berjalan; 0 berarti sehat. */
  failures?: number
}

const props = withDefaults(defineProps<Props>(), {
  failures: 0,
})

const { t } = useI18n()

const basi = computed<boolean>(() => props.failures > 0)
</script>

<template>
  <div
    v-if="props.at"
    class="lrs"
    :class="{ 'lrs--basi': basi }"
  >
    <VIcon
      size="14"
      :icon="basi ? 'tabler-cloud-off' : 'tabler-refresh-dot'"
    />

    <span>
      {{
        basi
          ? t('common.list.refreshStale', { time: props.time })
          : t('common.list.refreshedAt', { time: props.time })
      }}
    </span>
  </div>
</template>

<style scoped>
/* Sengaja redup: ia rujukan, bukan kabar. */
.lrs {
  display: flex;
  align-items: center;
  color: rgba(var(--v-theme-on-surface), 0.5);
  font-size: 0.75rem;
  gap: 4px;
}

/*
| Pengambilannya gagal, jadi jamnya berhenti. Di sini ia BUKAN rujukan lagi
| melainkan peringatan, dan warnanya ikut berpindah peran.
*/
.lrs--basi {
  color: rgb(var(--v-theme-warning));
}
</style>
