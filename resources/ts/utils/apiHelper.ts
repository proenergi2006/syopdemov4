import i18n from '@/plugins/i18n'

/*
|--------------------------------------------------------------------------
| Tenggat habis, bukan koneksi putus
|--------------------------------------------------------------------------
| Keduanya sama-sama tiba tanpa `response`, sehingga selama ini keduanya
| dijawab "Tidak dapat terhubung ke server." Untuk pengiriman berlampiran
| kalimat itu menyesatkan: koneksinya baik-baik saja, yang terjadi adalah
| tenggat di sisi layar habis lebih dulu, lalu sambungannya diputus.
|
| Bedanya penting karena tindakannya berbeda. Koneksi putus cukup diulang;
| tenggat habis pada pengiriman berlampiran perlu lampirannya dikurangi,
| sebab diulang apa adanya akan habis di tenggat yang sama.
|
|--------------------------------------------------------------------------
| YANG MEMUTUS ADALAH LAYAR, BUKAN SERVER
|--------------------------------------------------------------------------
| Dan karena itu tenggat habis TIDAK PERNAH membuktikan bahwa tindakannya
| gagal. Yang diketahui layar hanya satu: jawabannya tidak sampai dalam
| tenggat. Di seberang sana permintaannya bisa saja berjalan sampai selesai
| -- approval yang tercatat, uang yang berpindah, dokumen yang tersimpan --
| beberapa detik sesudah layar berhenti menunggu.
|
| Kalimat lama menyatakan "dokumen TIDAK tersimpan". Itu tebakan yang
| disampaikan sebagai kepastian, dan tebakan yang salah di sini mahal:
| orang yang percaya tindakannya gagal akan mengulanginya, dan pengulangan
| pada tindakan yang sebenarnya berhasil menghasilkan approval ganda atau
| dokumen kembar. Maka yang disampaikan sekarang adalah apa yang
| benar-benar diketahui -- hasilnya belum pasti -- beserta cara
| memastikannya: muat ulang dan periksa dahulu.
|
| Lampirannya pun diperiksa, bukan diasumsikan. Kalimat "perkecil
| lampirannya" pada approval yang memang tidak berlampiran membuat
| pembacanya mencari-cari lampiran yang tidak ada.
|--------------------------------------------------------------------------
*/
const tenggatnyaHabis = (error: any): boolean => {
  const kode = String(error?.code ?? '')

  return kode === 'ECONNABORTED'
    || kode === 'ETIMEDOUT'
    || String(error?.message ?? '').toLowerCase().includes('timeout')
}

/*
| Permintaannya benar-benar membawa berkas.
|
| Yang diperiksa ISI badan permintaannya, bukan nama endpoint-nya: formulir
| yang sama dipakai dengan dan tanpa lampiran, dan hanya badan permintaan
| yang tahu mana yang baru saja terjadi.
|
| forEach dipakai, bukan for..of atas values(): iterasi FormData menuntut
| lib DOM.Iterable yang belum tentu dinyalakan, sementara forEach ada di
| lib.dom baku.
*/
const membawaLampiran = (error: any): boolean => {
  const badan = error?.config?.data

  if (typeof FormData === 'undefined' || !(badan instanceof FormData))
    return false

  let ada = false

  badan.forEach(nilai => {
    if (typeof Blob !== 'undefined' && nilai instanceof Blob)
      ada = true
  })

  return ada
}

/**
 * Tindakannya berakhir tanpa jawaban karena tenggat, sehingga hasilnya
 * BELUM PASTI -- bukan pasti gagal.
 *
 * Dipakai layar untuk memilih judul pemberitahuannya. Judul "Gagal" di atas
 * tindakan yang ternyata berhasil adalah pemberitahuan yang keliru, dan
 * pembacanya mengambil keputusan dari judulnya sebelum sempat membaca
 * tubuhnya.
 */
export const tenggatHabis = (error: unknown): boolean =>
  !(error as { response?: unknown })?.response && tenggatnyaHabis(error)

const pesanTanpaJawaban = (error: any): string => {
  if (!tenggatnyaHabis(error))
    return i18n.global.t('common.httpStatus.noConnection')

  return i18n.global.t(
    membawaLampiran(error)
      ? 'common.httpStatus.uploadTimeout'
      : 'common.httpStatus.requestTimeout',
  )
}

/*
|--------------------------------------------------------------------------
| Jawaban 2xx BELUM TENTU berarti tersimpan
|--------------------------------------------------------------------------
| Selama ini layar menyimpulkan "berhasil" dari satu hal saja: axios tidak
| melempar. Itu lebih longgar daripada kelihatannya.
|
| Pengalihan 302 diikuti browser sampai mendarat di halaman yang menjawab
| 200, dan yang sampai ke axios adalah 200 itu -- bukan 302-nya. Gateway dan
| WAF pun lazim menjawab 200 berisi halaman HTML. Dua-duanya resolve, dan
| dua-duanya tidak menyimpan apa pun.
|
| Maka yang diperiksa bukan statusnya, melainkan JANJI YANG DIBUAT SERVER:
| success bernilai true, dan ada public_id dokumen yang benar-benar lahir.
| Jawaban yang tidak memuat keduanya diperlakukan sebagai kegagalan --
| menebak "mungkin tersimpan" lalu memindahkan halaman adalah cara terburuk
| untuk salah, sebab isian beserta lampirannya ikut hilang.
|--------------------------------------------------------------------------
*/
export class SimpanTidakTerbukti extends Error {
  constructor(pesan: string) {
    super(pesan)
    this.name = 'SimpanTidakTerbukti'
  }
}

/**
 * Memastikan jawaban server benar-benar menyatakan dokumennya tersimpan.
 *
 * Dipanggil SEBELUM halaman berpindah -- sesudah berpindah, formulirnya
 * sudah kosong dan pengisinya harus menyusun ulang seluruh lampirannya.
 *
 * @returns public_id dokumen yang tersimpan
 * @throws SimpanTidakTerbukti bila jawabannya tidak menyatakan itu
 */
export const pastikanDokumenTersimpan = (response: any): string => {
  const data = response?.data

  if (data?.success === true) {
    const publicId = data?.data?.public_id

    if (typeof publicId === 'string' && publicId !== '')
      return publicId
  }

  throw new SimpanTidakTerbukti(
    i18n.global.t('common.httpStatus.saveUnconfirmed'),
  )
}

/**
 * Kalimat keberhasilan dari server, dengan cadangan bila ia tidak berkata.
 *
 * Yang diutamakan jawaban server: ia tahu CABANG MANA yang baru saja
 * terjadi -- persetujuan terakhir atau bukan, uang yang terpotong atau
 * belum -- sementara layar hanya tahu tombol apa yang ditekan.
 *
 * String kosong dan yang hanya berisi spasi dianggap tidak berkata: toast
 * bertubuh kosong terlihat seperti toast yang gagal memuat teksnya.
 */
export const getApiSuccessMessage = (
  response: { data?: { message?: unknown } } | null | undefined,
  fallback = '',
): string => {
  const pesan = String(response?.data?.message ?? '').trim()

  return pesan !== '' ? pesan : fallback
}

export const getApiErrorMessage = (
  error: any,
  fallback?: string,
): string => {
  /*
  | Kegagalan yang disimpulkan layar sendiri, bukan dijawab server. Ia tidak
  | punya response, jadi tanpa cabang ini ia akan jatuh ke "Tidak dapat
  | terhubung ke server." -- kalimat yang justru menyesatkan, sebab
  | servernya menjawab dengan baik.
  */
  if (error instanceof SimpanTidakTerbukti)
    return error.message

  const status = error?.response?.status
  const data = error?.response?.data

  if (!status)
    return pesanTanpaJawaban(error)

  /*
  |--------------------------------------------------------------------------
  | Laravel ValidationException
  |--------------------------------------------------------------------------
  | `message` selalu generik ("The given data was invalid."), pesan
  | spesifiknya ada di `errors`. Utamakan pesan field pertama supaya
  | ValidationException::withMessages([...]) di backend benar-benar
  | tersampaikan ke user.
  |--------------------------------------------------------------------------
  */
  const errors = data?.errors

  if (errors && typeof errors === 'object') {
    const firstField = Object.keys(errors)[0]
    const firstMessage = firstField ? errors[firstField]?.[0] : null

    if (firstMessage && typeof firstMessage === 'string')
      return firstMessage
  }

  const message = data?.message

  if (message && typeof message === 'string')
    return message

  switch (status) {
    case 400:
      return i18n.global.t('common.httpStatus.badRequest')
    case 401:
      return i18n.global.t('common.httpStatus.sessionExpired')
    case 403:
      return i18n.global.t('common.httpStatus.forbidden')
    case 404:
      return i18n.global.t('common.httpStatus.notFound')
    case 422:
      return i18n.global.t('common.httpStatus.validationError')
    case 500:
      return i18n.global.t('common.httpStatus.serverError')
    default:
      return fallback ?? i18n.global.t('common.httpStatus.serverError')
  }
}
