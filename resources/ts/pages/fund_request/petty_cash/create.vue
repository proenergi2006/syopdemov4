<script setup lang="ts">
import PettyCashForm from '@/components/petty-cash/PettyCashForm.vue'

/*
|--------------------------------------------------------------------------
| Buat Petty Cash
|--------------------------------------------------------------------------
| Halaman tersendiri, bukan modal. Isinya sebuah tabel pilihan yang bisa
| berisi puluhan claim, dan di dalam modal tabel itu menggulung di dalam
| kotak yang tingginya terbatas -- kolom Perihal, satu-satunya yang
| menjelaskan untuk apa uangnya keluar, ikut terpotong.
|
| Seluruh isinya ada di PettyCashForm, dipakai bersama halaman Ubah. Berkas
| ini sengaja setipis mungkin: yang membedakan Buat dari Ubah hanya satu
| kata, dan satu kata tidak pantas menjadi alasan menyalin empat ratus baris.
|--------------------------------------------------------------------------
*/
</script>

<template>
  <PettyCashForm mode="create" />
</template>
