<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref } from 'vue'
import { useTheme } from 'vuetify'

/*
| Teks satu baris yang dipotong elipsis bila tidak muat, dengan tooltip
| berisi teks lengkapnya.
|
| Tooltipnya hanya muncul bila teksnya BENAR-BENAR terpotong -- diperiksa
| saat kursor/fokus masuk, bukan sekali saat dipasang, karena lebar kolom
| bisa berubah ketika jendela diubah ukurannya. Teks yang utuh tidak perlu
| tooltip yang mengulang dirinya sendiri.
|
| Muncul seketika, tanpa jeda (permintaan pengguna, 16 Des 2026; sempat 3
| lalu 2 detik, terasa terlalu lama). Prop delay tetap ada bila suatu
| tempat butuh jeda.
|
| Sengaja TIDAK memakai VTooltip. Penempatan VTooltip di Vuetify 3.0.3
| meleset bila halaman sudah digulir -- tooltipnya terlempar dan terjepit di
| tepi atas layar, jauh dari teksnya. Di sini letaknya dihitung langsung dari
| getBoundingClientRect() dan dipasang position: fixed, yang memakai sistem
| koordinat yang sama (viewport), sehingga posisi gulir tidak berpengaruh.
| Tooltip ditutup begitu ada yang digulir, supaya tidak tertinggal di tempat
| lama.
|
| Karena dipindah ke <body>, tooltipnya berada di luar .v-application, tempat
| variabel warna tema (--v-theme-*) didefinisikan. Kelas tema dipasang
| langsung padanya; tanpa itu latarnya kosong dan teksnya polos.
*/

const props = withDefaults(defineProps<{
  text?: string | null
  tag?: string
  delay?: number
}>(), {
  text: '',
  tag: 'span',
  delay: 0,
})

// class dari pemanggil diteruskan ke elemen teksnya.
defineOptions({ inheritAttrs: false })

const { themeClasses } = useTheme()

const JARAK = 8
const TEPI = 8

const tampil = ref(false)
const kotak = ref<HTMLElement | null>(null)
const gaya = ref<Record<string, string>>({})

let pewaktu: number | undefined
let pemicu: HTMLElement | null = null

const tutup = () => {
  window.clearTimeout(pewaktu)
  pewaktu = undefined
  tampil.value = false
  window.removeEventListener('scroll', tutup, true)
  window.removeEventListener('resize', tutup)
}

const tempatkan = () => {
  const tip = kotak.value

  if (!pemicu || !tip)
    return

  const r = pemicu.getBoundingClientRect()
  const lebar = tip.offsetWidth
  const tinggi = tip.offsetHeight

  // Di atas teksnya; pindah ke bawah bila tidak cukup ruang di atas.
  let atas = r.top - tinggi - JARAK
  if (atas < TEPI)
    atas = r.bottom + JARAK

  // Di tengah teksnya, dijepit supaya tidak keluar layar.
  const kiri = Math.min(
    Math.max(r.left + (r.width / 2) - (lebar / 2), TEPI),
    window.innerWidth - lebar - TEPI,
  )

  gaya.value = { top: `${atas}px`, left: `${Math.max(kiri, TEPI)}px` }
}

const buka = async () => {
  if (!pemicu?.isConnected)
    return

  // Dipasang tak terlihat dulu supaya ukurannya bisa diukur.
  gaya.value = { top: '0px', left: '0px', visibility: 'hidden' }
  tampil.value = true
  await nextTick()
  tempatkan()

  window.addEventListener('scroll', tutup, { capture: true, passive: true })
  window.addEventListener('resize', tutup)
}

const masuk = (ev: Event) => {
  const el = ev.currentTarget as HTMLElement | null

  if (!el || !props.text || el.scrollWidth <= el.clientWidth)
    return

  pemicu = el
  window.clearTimeout(pewaktu)
  if (props.delay > 0)
    pewaktu = window.setTimeout(buka, props.delay)
  else
    buka()
}

onBeforeUnmount(tutup)
</script>

<template>
  <Component
    :is="props.tag"
    v-bind="$attrs"
    class="truncated-text"
    @mouseenter="masuk"
    @mouseleave="tutup"
    @focusin="masuk"
    @focusout="tutup"
  >
    <slot>{{ props.text }}</slot>
  </Component>

  <Teleport to="body">
    <div
      v-if="tampil"
      ref="kotak"
      role="tooltip"
      class="truncated-text__tip"
      :class="themeClasses"
      :style="gaya"
    >
      {{ props.text }}
    </div>
  </Teleport>
</template>

<style scoped>
.truncated-text {
  display: block;
  overflow: hidden;
  min-inline-size: 0;
  text-overflow: ellipsis;
  white-space: nowrap;
}

/*
| Rupanya meniru VTooltip (warna, sudut, ukuran huruf, bantalan), supaya
| tidak tampak berbeda dari tooltip lain di aplikasi.
*/
.truncated-text__tip {
  position: fixed;
  z-index: 3000;
  padding: 5px 16px;
  border-radius: 4px;
  animation: truncated-text-muncul 150ms cubic-bezier(0, 0, 0.2, 1);
  background: rgba(var(--v-theme-surface-variant), 0.7);
  color: rgb(var(--v-theme-on-surface-variant));
  font-size: 0.875rem;
  line-height: 1.6;
  max-inline-size: min(420px, calc(100vw - 16px));
  overflow-wrap: anywhere;
  pointer-events: none;
  white-space: normal;
}

@keyframes truncated-text-muncul {
  from { opacity: 0; }
  to { opacity: 1; }
}

@media (prefers-reduced-motion: reduce) {
  .truncated-text__tip {
    animation: none;
  }
}
</style>
