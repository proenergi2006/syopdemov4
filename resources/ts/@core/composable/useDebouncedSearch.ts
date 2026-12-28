import { onScopeDispose, watch } from 'vue'

/*
|------------------------------------------------------------------------------
| Kolom cari yang menyaring sambil diketik
|------------------------------------------------------------------------------
| Semua kolom penyaring LAIN (status, cabang, department, tanggal) menyaring
| seketika lewat @update:model-value. Kolom cari tidak bisa begitu: ia
| menembakkan satu permintaan per ketukan huruf, dan mengetik satu nomor
| dokumen berarti belasan permintaan yang sembilan per sepuluhnya sudah basi
| sebelum jawabannya tiba.
|
| Jadi kolom cari ditunda: permintaannya baru berangkat setelah orangnya
| berhenti mengetik. Di luar itu perilakunya sama dengan kolom lain -- tidak
| ada tombol yang harus ditekan, dan tidak ada yang perlu ditunggu.
|
| Tiga hal yang harus dijaga, dan ketiganya pernah jadi cacat nyata:
|
| 1. ENTER TIDAK BOLEH MENEMBAK DUA KALI. Menekan Enter saat timer masih
|    berjalan harus MEMBATALKAN timernya, bukan menembak berdampingan
|    dengannya. Itulah gunanya terapkanSegera().
|
| 2. NILAI YANG TIDAK BERUBAH TIDAK MENEMBAK. Reset penyaring mengosongkan
|    kolomnya LALU memanggil fetch-nya sendiri; tanpa penjaga ini permintaan
|    kedua menyusul 400 md kemudian dengan penyaring yang sama persis.
|
| 3. CLEARABLE MENGIRIM null, BUKAN STRING KOSONG. Tombol silang Vuetify
|    menyetel v-model ke null. Dibandingkan apa adanya dengan '', nilainya
|    terbaca berubah setiap kali layar dibuka dan ditutup.
|------------------------------------------------------------------------------
*/

/*
| terapkanSegera: terapkan sekarang juga, dan batalkan penundaan yang sedang
| berjalan. Dipasang di @keyup.enter dan @click:clear -- keduanya pernyataan
| tegas dari orangnya, jadi tidak ada alasan menunggu lagi.
*/
export interface PencarianTertunda {
  terapkanSegera: () => void
}

export function useDebouncedSearch(
  sumber: () => string | null | undefined,
  terapkan: () => void | Promise<void>,
  jedaMs = 400,
): PencarianTertunda {
  let timer: ReturnType<typeof setTimeout> | null = null

  const rapikan = (nilai: string | null | undefined): string =>
    String(nilai ?? '').trim()

  /*
  | Nilai yang TERAKHIR benar-benar dikirim, bukan nilai terakhir yang
  | diketik. Keduanya berbeda selama timer masih berjalan, dan yang menentukan
  | perlu-tidaknya menembak adalah yang pertama.
  */
  let nilaiTerkirim = rapikan(sumber())

  const batalkan = (): void => {
    if (timer !== null) {
      clearTimeout(timer)
      timer = null
    }
  }

  const jalankan = (): void => {
    batalkan()
    nilaiTerkirim = rapikan(sumber())

    /*
    | Jawabannya sengaja tidak ditunggu: pemanggilnya sudah mengurus bilah
    | pemuatan dan penanganan galatnya sendiri, dan menunggunya di sini hanya
    | menahan timer berikutnya tanpa gunanya.
    */
    Promise.resolve(terapkan()).catch(() => undefined)
  }

  watch(sumber, nilai => {
    batalkan()

    if (rapikan(nilai) === nilaiTerkirim)
      return

    timer = setTimeout(jalankan, jedaMs)
  })

  /*
  | Timer yang masih menggantung saat halaman ditutup akan memanggil fetch
  | milik halaman yang sudah tidak ada, dan galatnya muncul di konsol tanpa
  | menyebut asalnya.
  |
  | onScopeDispose, BUKAN onBeforeUnmount: yang kedua menuntut instance
  | komponen dan diam-diam tidak terdaftar di luar <script setup> -- termasuk
  | di dalam effectScope, yang dipakai pengujiannya. Yang pertama jalan di
  | keduanya, karena setup() sebuah komponen sendiri berjalan di dalam scope.
  */
  onScopeDispose(batalkan)

  return {
    terapkanSegera: (): void => {
      /*
      | Penjaga "nilai tidak berubah" sengaja TIDAK berlaku di sini. Enter
      | pada kata kunci yang sama adalah permintaan memuat ulang, dan
      | menolaknya membuat tombolnya terasa mati.
      */
      jalankan()
    },
  }
}
