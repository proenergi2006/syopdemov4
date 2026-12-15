import { computed, ref } from 'vue'

/*
|--------------------------------------------------------------------------
| Bukti bahwa penyegaran senyap benar-benar menyegarkan
|--------------------------------------------------------------------------
| Daftar di aplikasi ini disegarkan TANPA mengumumkan dirinya: sesudah sebuah
| tindakan, dan setiap giliran penyegaran otomatis, bilah pemuatan di atas
| tabel sengaja tidak dipasang. Yang disenyapkan hanya pengumumannya --
| permintaannya tetap berangkat dan barisnya tetap diganti jawaban yang baru.
|
| Tetapi diam punya satu bahaya yang nyata: tidak ada lagi cara membedakan
| "angkanya memang tidak berubah" dari "angkanya tidak pernah diambil ulang".
| Yang kedua itulah yang ditakutkan orang pada penyegaran yang tidak terlihat,
| dan ketakutan itu beralasan.
|
| Dua penjagaan di sini menjawabnya, dan keduanya wajib ikut dipasang:
|
|   1. JAMNYA MAJU HANYA PADA JALUR BERHASIL. Bukan di finally -- penyegaran
|      yang gagal tidak memperbarui apa pun, dan jam yang tetap maju sesudahnya
|      adalah kebohongan yang paling sulit dikenali. Jam yang tertinggal jauh
|      adalah tanda bahwa yang terbaca di bawahnya sudah tidak bisa dipercaya,
|      tanpa perlu satu peringatan pun.
|
|   2. KEGAGALAN TETAP BERSUARA, tetapi hanya yang PERTAMA dari satu rentetan.
|      Jaringan yang putus akan menggagalkan setiap giliran penyegaran; tanpa
|      pembatas ini layarnya dibanjiri toast yang sama tiap setengah menit,
|      dan toast yang terlalu sering dilempar berhenti dibaca orang.
|
| Dipakai bersama komponen ListRefreshStamp, yang menampilkan keduanya.
|--------------------------------------------------------------------------
*/
/**
 * Opsi pemuatan daftar, dipakai seluruh halaman daftar.
 *
 * Dinyatakan di sini, bukan di masing-masing halaman: bentuknya harus sama di
 * semua tempat supaya `{ diam: true }` berarti hal yang sama di mana pun ia
 * ditulis.
 */
export interface OpsiMuat {

  /**
   * Jangan pasang bilah pemuatan, dan jangan kosongkan tabelnya bila gagal.
   *
   * Hanya PENGUMUMANNYA yang disenyapkan. Permintaannya tetap berangkat dan
   * barisnya tetap diganti jawaban yang baru.
   */
  diam?: boolean
}

export const useRefreshStamp = () => {
  const disegarkanPada = ref<Date | null>(null)

  /* Panjang rentetan kegagalan yang sedang berjalan; 0 berarti sehat. */
  const gagalBeruntun = ref(0)

  /*
  | Jam saja, 24 jam, tanpa tanggal: penyegaran terakhir yang ditanyakan orang
  | selalu terjadi di sesi yang sedang berjalan, dan tanggal di sebelahnya hanya
  | memanjangkan sesuatu yang dibaca sekilas.
  */
  const jamSegar = computed<string>(() => {
    const waktu = disegarkanPada.value

    if (!waktu)
      return '-'

    const dua = (angka: number): string => String(angka).padStart(2, '0')

    return `${dua(waktu.getHours())}:${dua(waktu.getMinutes())}:${dua(waktu.getSeconds())}`
  })

  /**
   * Satu jawaban server benar-benar masuk. Dipanggil di jalur berhasil, sesudah
   * barisnya diganti -- bukan sebelum, dan bukan di finally.
   */
  const tandaiBerhasil = (): void => {
    disegarkanPada.value = new Date()
    gagalBeruntun.value = 0
  }

  /**
   * Pengambilannya gagal.
   *
   * Memulangkan true bila kegagalan ini masih perlu diberitahukan lewat toast.
   * Pemuatan yang DIMINTA orang (buka halaman, ubah saringan, pindah halaman)
   * selalu perlu -- di situ ia sedang menunggu jawaban. Penyegaran senyap hanya
   * pada kegagalan pertamanya.
   */
  const tandaiGagal = (diam = false): boolean => {
    const pertama = gagalBeruntun.value === 0

    gagalBeruntun.value++

    return !diam || pertama
  }

  return {
    disegarkanPada,
    gagalBeruntun,
    jamSegar,
    tandaiBerhasil,
    tandaiGagal,
  }
}
