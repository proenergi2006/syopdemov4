<script setup lang="ts">
import JournalVoucherForm from '@/components/journal-voucher/JournalVoucherForm.vue'

/*
|--------------------------------------------------------------------------
| Buat Journal Voucher
|--------------------------------------------------------------------------
| Halaman tersendiri, bukan modal -- sama seperti Other Payment. Isinya tiga
| tahap beserta rincian dokumen sumbernya, dan di dalam modal rincian itu
| menggulung di dalam kotak yang tingginya terbatas.
|
| Seluruh isinya ada di JournalVoucherForm, dipakai bersama halaman Ubah.
| Berkas ini sengaja setipis mungkin: yang membedakan Buat dari Ubah hanya
| satu kata.
|--------------------------------------------------------------------------
*/
</script>

<template>
  <JournalVoucherForm mode="create" />
</template>
