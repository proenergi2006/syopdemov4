<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'

import PettyCashForm from '@/components/petty-cash/PettyCashForm.vue'

/*
|--------------------------------------------------------------------------
| Ubah Petty Cash
|--------------------------------------------------------------------------
| Id dokumennya datang lewat query ?id=, bukan sebagai bagian path. Pola yang
| sama dipakai halaman ubah BDV: id yang beredar adalah public_id terenkripsi
| -- deretan panjang berisi karakter yang harus di-encode -- dan menaruhnya di
| path membuat rute cocok-tidak-cocok tergantung isi enkripsinya.
|--------------------------------------------------------------------------
*/

const route = useRoute()

const publicId = computed<string>(() => String(route.query.id || ''))
</script>

<template>
  <PettyCashForm
    mode="edit"
    :public-id="publicId"
  />
</template>
