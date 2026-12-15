import { onBeforeUnmount, onMounted } from 'vue'

/*
|--------------------------------------------------------------------------
| Jembatan notifikasi -> daftar
|--------------------------------------------------------------------------
| Lonceng notifikasi di navbar bertanya ke server tiap 30 detik. Begitu ia
| menemukan notifikasi baru, ia menembakkan satu event ke window untuk tiap
| modul yang disebut notifikasi itu -- lihat dispatchRefreshEventsByModules()
| di @core/components/Notifications.vue.
|
| Halaman daftar yang sedang terbuka mendengarkan tembakan itu dan menyegarkan
| dirinya, senyap. Jadi perubahan yang MEMANG mengabari orangnya sampai ke
| layar dalam hitungan detik, tanpa setiap halaman daftar harus ikut bertanya
| ke server sesering lonceng.
|
| NAMA EVENT TIDAK DIKETIK DI SINI, DAN ITU DISENGAJA.
|
| Yang diminta composable ini adalah KODE MODUL -- 'purchase_request',
| 'petty_cash_topup' -- persis seperti yang ditulis sisi server ke kolom
| notifications.module. Nama event-nya diturunkan dengan aturan yang sama
| dengan yang dipakai lonceng, jadi tidak ada lagi kesempatan salah ketik.
|
| Kesempatan itu nyata, bukan teoretis: halaman Purchase Request dulu
| MENDAFTAR ke 'purchase-order:refresh' dan MENCABUT 'purchase-request:refresh'
| -- dua nama berbeda di satu halaman. Akibatnya dua-duanya salah sekaligus: ia
| ikut menyegarkan diri saat ada kabar Purchase Order, tidak pernah menyegarkan
| diri saat ada kabar Purchase Request, dan pendengarnya tidak pernah tercabut
| sehingga menumpuk satu lapis setiap kali halamannya dibuka.
|
| Pemasangan dan pencabutannya juga dipasangkan di sini, bukan di halaman
| pemakainya, supaya tidak mungkin ada yang cuma memasang separuh.
|--------------------------------------------------------------------------
*/
export const useNotificationRefresh = (
  kodeModul: string,
  segarkan: () => Promise<void> | void,

  /*
  |------------------------------------------------------------------------
  | Syarat boleh menyegarkan -- sama perannya dengan canPoll di usePolling,
  | dan HARUS diisi dengan predikat yang sama bila halamannya punya.
  |------------------------------------------------------------------------
  | Jembatan ini menyegarkan daftar dari luar: bukan orang yang sedang
  | melihatnya yang memintanya. Jadi ia bisa tiba persis saat penyegaran
  | paling merugikan -- di tengah tindakan massal, atau sewaktu barisnya
  | sedang dicentang satu per satu. Beberapa fetch mengosongkan centang
  | setiap kali ia selesai, jadi tembakan yang lolos penjagaan akan
  | menghapus pilihan orangnya tanpa sebab yang terlihat.
  |
  | Giliran yang ditahan hanya dilewati. Tidak diantrekan: kabar yang sama
  | akan ditembakkan lagi oleh lonceng, dan jaring pengaman 2 menit tetap
  | berjalan di belakangnya.
  |------------------------------------------------------------------------
  */
  bolehSegarkan?: () => boolean,
): void => {
  /* Aturan yang sama dengan buildRefreshEventName() di Notifications.vue. */
  const namaEvent = `${String(kodeModul).trim().toLowerCase().replace(/_/g, '-')}:refresh`

  /*
  | Hasilnya sengaja tidak ditunggu. Pendengar event tidak boleh mengembalikan
  | Promise, dan kegagalan penyegaran sudah diurus sendiri oleh fetch-nya:
  | jamnya berhenti maju dan kepala tabelnya mengatakan datanya basi.
  */
  const tangani = (): void => {
    if (bolehSegarkan && !bolehSegarkan())
      return

    segarkan()
  }

  onMounted(() => {
    window.addEventListener(namaEvent, tangani)
  })

  onBeforeUnmount(() => {
    window.removeEventListener(namaEvent, tangani)
  })
}
