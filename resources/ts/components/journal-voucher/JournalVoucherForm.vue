<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'

import axios from '@axios'
import {
  closeAlert,
  queueToast,
  showConfirmAlert,
  showErrorToast,
  showLoadingAlert,
} from '@/utils/alert'
import { getApiErrorMessage } from '@/utils/apiHelper'
import { usePermissionStore } from '@/stores/permission'
import { formatUang } from '@/utils/numberFormatter'
import { documentStatusColor } from '@/utils/documentStatus'

/*
|--------------------------------------------------------------------------
| Formulir Journal Voucher -- dipakai halaman Buat maupun Ubah
|--------------------------------------------------------------------------
| Tiga tahap, dibuka berurutan: cabang, lalu dokumennya, lalu rincian beserta
| akun jurnalnya. Urutan itu bukan hiasan -- daftar dokumen yang ditawarkan
| memang disaring ke cabang yang dipilih, dan akun baru ada artinya setelah
| terlihat apa yang sedang dijurnal.
|
| BERBEDA DARI OTHER PAYMENT dalam dua hal, dan keduanya diminta:
|
|   1. Tidak ada pemilih department. Dokumennya sudah punya satu, dan
|      menanyakannya lagi hanya mengundang jawaban yang berbeda dari
|      dokumennya sendiri. Server menyalinnya dari dokumen sumbernya.
|
|   2. Tidak ada pemilih jenis dokumen. Untuk sekarang jenisnya baru satu --
|      Top Up Petty Cash. Jenisnya tetap ditampilkan sebagai keterangan, dan
|      begitu jenis kedua muncul kolom pemilihnya tinggal dihidupkan: server
|      sudah menerima document_type sejak sekarang.
|
| Satu voucher = SATU dokumen. Memilih dokumen lain mengganti yang sebelumnya,
| bukan menambah -- karena itulah yang diminta, dan karena basis data
| menegakkannya lewat indeks unik (document_type, source_id).
|
| AKUN DEBIT DAN KREDIT DIPILIH DARI BAGAN AKUN ACCURATE, lewat endpoint yang
| sama dengan Other Payment (/accurate/accounts). Tanpa penyaring jenis akun:
| jurnal umum bisa menyentuh akun mana pun, tidak seperti kolom Kas/Bank di
| Other Payment yang memang hanya boleh kas dan bank.
|
| Yang disimpan tetap empat kolom -- nomor dan nama, debit dan kredit. Nama
| akun di Accurate bisa diubah kapan saja, dan voucher yang sudah terbit
| harus tetap terbaca seperti saat ia dibuat.
|--------------------------------------------------------------------------
*/

const props = defineProps<{
  mode: 'create' | 'edit'
}>()

interface PilihanTeks {
  value: string
  title: string
}

interface PilihanDokumen {
  code: string
  label: string
}

interface DokumenRingkas {
  public_id: string
  number: string
  date: string | null
  subject: string | null
  total_amount: number
}

interface DokumenRincian {
  public_id: string
  document_type: string
  document_type_label: string
  number: string | null
  date: string | null
  subject: string | null
  status: string | null
  branch: string | null
  department: string | null
  ceiling_amount: number | null
  balance_before: number | null
  total_amount: number
  basis_from: string | null
  basis_to: string | null
  notes: string | null
  requester: string | null
  approved_at: string | null

  /*
  | Bukti yang menempel pada dokumen sumbernya. Hanya keterangan dan
  | tautannya -- berkasnya diunggah dan dihapus di halaman Top Up Petty
  | Cash, bukan di sini.
  */
  attachments: LampiranSumber[]
}

interface LampiranSumber {
  id: number
  name: string
  size: number | null
  url: string | null
}

const { t, te } = useI18n()

/*
| Byte menjadi angka yang bisa dibaca orang.
|
| Yang di bawah satu KB disebut byte-nya, tidak dibulatkan: dibulatkan,
| berkas 300 byte terbaca "0 KB" -- benar secara angka dan tidak
| menjelaskan apa pun.
*/
const ukuranBerkas = (byte: number | null): string => {
  if (byte === null || byte < 0)
    return ''

  if (byte >= 1024 * 1024)
    return `${(byte / (1024 * 1024)).toFixed(1)} MB`

  if (byte >= 1024)
    return `${Math.round(byte / 1024)} KB`

  return `${byte} byte`
}

/* Ikon mengikuti jenis berkasnya -- gambar dan PDF dibedakan sekilas. */
const ikonBerkas = (nama: string): string => {
  const ekstensi = nama.split('.').pop()?.toLowerCase() ?? ''

  if (['jpg', 'jpeg', 'png', 'gif', 'heic'].includes(ekstensi))
    return 'tabler-photo'

  if (ekstensi === 'pdf')
    return 'tabler-file-type-pdf'

  return 'tabler-file'
}

const router = useRouter()
const route = useRoute()
const permissionStore = usePermissionStore()

const ENDPOINT = '/general-ledger/journal-voucher'
const HALAMAN_DAFTAR = '/general_ledger/journal_voucher'

const modeUbah = computed<boolean>(() => props.mode === 'edit')

const boleh = computed<boolean>(() =>
  modeUbah.value
    ? permissionStore.can('journal_voucher.update')
    : permissionStore.can('journal_voucher.create'),
)

/*
| publicId dibaca dari QUERY, bukan dari segmen rute -- sama seperti halaman
| ubah Other Payment (`?id=...`).
|
| Dan memang harus begitu: hasil enkripsinya bisa memuat garis miring, yang
| sebagai segmen rute akan terbaca sebagai dua segmen dan tidak pernah
| mencocoki halaman mana pun. vue-router sudah mengurai query-nya, jadi
| nilainya tidak perlu di-decode lagi di sini.
*/
const publicId = computed<string>(() => String(route.query.id ?? ''))

const labelWajib = (kunci: string): string => `${t(kunci)} *`

const wajibIsi = (nilai: unknown): true | string =>
  (nilai !== null && nilai !== undefined && String(nilai).trim() !== '')
    ? true
    : t('journal_voucher.create.voucher.required')

/*
|--------------------------------------------------------------------------
| Tahap 1 -- cabang
|--------------------------------------------------------------------------
*/
const documentTypes = ref<PilihanDokumen[]>([])
const jenisBawaan = ref<string | null>(null)

const daftarCabang = ref<PilihanTeks[]>([])
const cabangSaya = ref<PilihanTeks[]>([])
const cabangDipilih = ref<string | null>(null)

const pilihanCabang = computed<PilihanTeks[]>(() =>
  cabangSaya.value.length > 0 ? cabangSaya.value : daftarCabang.value,
)

/*
| Terkunci bila cakupan akses orang ini memang hanya satu cabang. Bukan
| disembunyikan: yang membacanya tetap perlu tahu cabang mana yang sedang
| dijurnal, terutama karena nomor dokumennya sendiri tidak selalu menyebutnya.
*/
const cabangTerkunci = computed<boolean>(() => pilihanCabang.value.length === 1)

const labelJenis = computed<string>(() => {
  const kode = jenisBawaan.value

  if (!kode)
    return '-'

  return documentTypes.value.find(satu => satu.code === kode)?.label ?? kode
})

/*
|--------------------------------------------------------------------------
| Tahap 2 -- dokumen sumber
|--------------------------------------------------------------------------
*/
const dokumen = ref<DokumenRingkas[]>([])
const dokumenLoading = ref(false)
const dokumenGagal = ref(false)
const kataCari = ref('')

const dokumenDipilih = ref<DokumenRingkas | null>(null)

/*
| Rinciannya disimpan terpisah dari ringkasannya, dan sengaja: yang dipakai
| menyimpan adalah public_id dari ringkasan, sedangkan yang ditampilkan di
| tahap 3 datang dari permintaan tersendiri. Menyatukan keduanya membuat
| kegagalan memuat rincian terbaca sebagai "dokumennya belum dipilih".
*/
const rincian = ref<DokumenRincian | null>(null)
const rincianLoading = ref(false)

/*
| Nomor urut permintaan, supaya jawaban yang datang terlambat tidak menimpa
| jawaban permintaan yang lebih baru. Mengganti cabang dua kali dengan cepat
| membuat dua permintaan berangkat; yang pertama bisa pulang belakangan.
*/
let nomorMuatDokumen = 0
let nomorMuatRincian = 0

const muatDokumen = async (): Promise<void> => {
  const cabang = cabangDipilih.value

  if (!cabang) {
    dokumen.value = []

    return
  }

  const giliran = ++nomorMuatDokumen

  dokumenLoading.value = true
  dokumenGagal.value = false

  try {
    const { data } = await axios.get(`${ENDPOINT}/available-documents`, {
      params: {
        document_type: jenisBawaan.value || undefined,
        branch: cabang,
        search: kataCari.value || undefined,

        /*
         * Pada mode ubah, vouchernya sendiri disebutkan supaya dokumen yang
         * sedang ia pegang tetap muncul di daftar. Tanpa ini, membuka
         * halaman ubah membuat dokumennya hilang dari pilihan -- dan orang
         * yang sempat mengeluarkannya tidak akan menemukannya lagi.
         */
        journal_voucher: modeUbah.value ? publicId.value : undefined,
      },
      headers: { Accept: 'application/json' },
    })

    if (giliran !== nomorMuatDokumen)
      return

    dokumen.value = Array.isArray(data?.data) ? data.data : []
  }
  catch (error: unknown) {
    if (giliran !== nomorMuatDokumen)
      return

    dokumen.value = []
    dokumenGagal.value = true

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('journal_voucher.create.step2.loadFailed')),
    })
  }
  finally {
    if (giliran === nomorMuatDokumen)
      dokumenLoading.value = false
  }
}

const muatRincian = async (dok: DokumenRingkas): Promise<void> => {
  const giliran = ++nomorMuatRincian

  rincianLoading.value = true

  try {
    const { data } = await axios.get(`${ENDPOINT}/document-detail`, {
      params: {
        document_type: jenisBawaan.value || undefined,
        public_id: dok.public_id,
        journal_voucher: modeUbah.value ? publicId.value : undefined,
      },
      headers: { Accept: 'application/json' },
    })

    if (giliran !== nomorMuatRincian)
      return

    rincian.value = data?.data ?? null
  }
  catch (error: unknown) {
    if (giliran !== nomorMuatRincian)
      return

    /*
     * Rinciannya gagal dibaca, jadi pilihannya ikut dibatalkan.
     *
     * Membiarkan dokumennya terpilih tanpa rincian berarti menawarkan tombol
     * Simpan atas sesuatu yang isinya tidak pernah terlihat -- dan nilai
     * jurnalnya justru datang dari rincian itu.
     */
    dokumenDipilih.value = null
    rincian.value = null

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('journal_voucher.create.step2.loadFailed')),
    })
  }
  finally {
    if (giliran === nomorMuatRincian)
      rincianLoading.value = false
  }
}

/*
| Memilih dokumen MENGGANTI yang sebelumnya, bukan menambah.
|
| Kolomnya sendiri dibiarkan kosong (:model-value="null") supaya dokumen
| berikutnya bisa dicari tanpa menghapus isian lebih dulu -- pola yang sama
| dengan Other Payment, hanya hasilnya tunggal.
*/
const pilihDokumen = async (dok: DokumenRingkas | null): Promise<void> => {
  if (!dok)
    return

  kataCari.value = ''

  dokumenDipilih.value = dok
  rincian.value = null

  await muatRincian(dok)
}

const keluarkanDokumen = (): void => {
  dokumenDipilih.value = null
  rincian.value = null
}

/*
|--------------------------------------------------------------------------
| Tahap 3 -- akun jurnal dan data voucher
|--------------------------------------------------------------------------
*/

/*
| Satu akun dari bagan akun Accurate.
|
|   id   -- nomor akunnya. Dinamai "id" oleh endpointnya, bukan oleh kami.
|   text -- nama akun berindentasi, siap tampil apa adanya.
*/
interface AkunAccurate {
  id: string
  text: string
}

const form = reactive({
  voucherNumber: '',
  date: '',

  /*
  | Akunnya disimpan sebagai OBJEK UTUH, bukan nomornya saja.
  |
  | Daftar yang ditawarkan berganti isi setiap kali orangnya mengetik
  | pencarian baru -- hanya 30 baris yang turun sekali ambil. Kalau yang
  | dipegang cuma nomornya, akun yang sudah dipilih akan hilang dari layar
  | begitu ia tidak lagi ada di daftar yang sedang tampil.
  */
  debitAccount: null as AkunAccurate | null,
  creditAccount: null as AkunAccurate | null,

  notes: '',
})

/*
|--------------------------------------------------------------------------
| Bagan akun Accurate
|--------------------------------------------------------------------------
| Endpoint yang sama dengan Other Payment, TANPA parameter account_type:
| jurnal umum bisa menyentuh akun mana pun, sementara kolom Kas/Bank di
| Other Payment memang hanya boleh kas dan bank.
|
| Satu daftar dipakai bersama kolom debit dan kolom kredit. Isinya sama
| saja, dan dua daftar terpisah hanya menghabiskan jatah permintaan ke
| Accurate tanpa menambah apa pun di layar. Akibat yang disengaja: mengetik
| pencarian di kolom debit ikut mengganti isi daftar kolom kredit yang
| sedang tertutup -- tidak terlihat, dan tidak merusak apa pun karena yang
| sudah dipilih dipegang sebagai objek utuh.
|--------------------------------------------------------------------------
*/
const akunList = ref<AkunAccurate[]>([])
const akunLoading = ref(false)

/*
| Penanda bahwa pengambilan terakhir gagal, dipakai memunculkan tombol muat
| ulang di dalam kolomnya. Toast saja tidak cukup: ia lewat beberapa detik
| lalu hilang, dan yang tertinggal hanyalah kolom kosong tanpa petunjuk
| bahwa ada yang bisa dicoba lagi.
*/
const akunGagal = ref(false)

/* Kata kunci terakhir, supaya muat ulang mengulangi pencarian yang sama. */
const kataCariAkun = ref('')

let nomorPermintaanAkun = 0
let jedaCariAkun: ReturnType<typeof setTimeout> | null = null

/** Menyusun ulang satu akun dari nomor dan nama yang tersimpan. */
const akunDari = (nomor: unknown, nama: unknown): AkunAccurate | null => {
  const id = String(nomor ?? '').trim()
  const text = String(nama ?? '').trim()

  if (!id && !text)
    return null

  return { id, text: text || id }
}

const muatAkun = async (kataKunci = ''): Promise<void> => {
  const nomorPermintaan = ++nomorPermintaanAkun

  kataCariAkun.value = kataKunci
  akunLoading.value = true
  akunGagal.value = false

  try {
    const { data } = await axios.get('/accurate/accounts', {
      headers: { Accept: 'application/json' },
      params: {
        q: kataKunci || undefined,
        page: 1,
      },
    })

    if (nomorPermintaan !== nomorPermintaanAkun)
      return

    /*
    | Kegagalan dari Accurate tidak selalu datang sebagai HTTP error. Server
    | menjawab 200 dengan success:false -- misalnya ketika kuota per detik
    | sedang penuh. Tanpa pemeriksaan ini, kolomnya hanya tampak kosong
    | seolah memang tidak ada akun yang cocok.
    */
    if (data?.success === false)
      throw new Error(t('journal_voucher.create.step3.accountLoadFailed'))

    akunList.value = Array.isArray(data?.data) ? data.data : []
  }
  catch (error: unknown) {
    if (nomorPermintaan !== nomorPermintaanAkun)
      return

    akunList.value = []
    akunGagal.value = true

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('journal_voucher.create.step3.accountLoadFailed')),
    })
  }
  finally {
    if (nomorPermintaan === nomorPermintaanAkun)
      akunLoading.value = false
  }
}

/* Dipanggil tombol muat ulang: mengulangi pencarian yang terakhir dicoba. */
const muatUlangAkun = (): void => {
  muatAkun(kataCariAkun.value)
}

/*
| Pencarian ditunda 400 ms. Accurate dibatasi jumlah permintaan per detik,
| dan mengetik "petty cash" tanpa jeda ini berarti sebelas permintaan untuk
| satu pencarian.
*/
const cariAkun = (kataKunci: string): void => {
  if (jedaCariAkun)
    clearTimeout(jedaCariAkun)

  jedaCariAkun = setTimeout(() => muatAkun(kataKunci), 400)
}

/*
| Akun yang sudah dipilih ikut dimasukkan ke daftar yang ditawarkan.
|
| Tanpa ini, pilihan yang sudah ada akan tampil kosong begitu daftarnya
| berganti karena pencarian baru -- VAutocomplete hanya bisa menampilkan
| nilai yang ada di :items.
*/
const pilihanAkun = computed<AkunAccurate[]>(() => {
  const hasil = [...akunList.value]

  for (const dipilih of [form.debitAccount, form.creditAccount]) {
    if (dipilih && !hasil.some(satu => satu.id === dipilih.id))
      hasil.unshift(dipilih)
  }

  return hasil
})

/*
| Nilai jurnalnya SELALU nilai dokumen sumbernya, dan hanya ditampilkan --
| tidak ada kolom isiannya. Server pun menghitungnya sendiri: jurnal yang
| nilainya berbeda dari dokumen yang dijurnalnya adalah jurnal yang salah.
*/
const nilaiJurnal = computed<number>(() => Number(rincian.value?.total_amount ?? 0))

const tahapAktif = computed<number>(() => {
  if (!cabangDipilih.value)
    return 1

  if (!dokumenDipilih.value || !rincian.value)
    return 2

  return 3
})

/*
| Warna angka di dalam lingkaran tahap -- sama persis dengan Other Payment.
| Lingkaran yang sudah aktif berlatar primary pekat, jadi angkanya harus
| putih di kedua tema; yang belum aktif berlatar tonal tipis, dan di situ
| putih justru hilang.
*/
const kelasNomorTahap = (aktif: boolean): string[] => [
  'text-body-2',
  'font-weight-bold',
  aktif ? 'text-white' : 'text-medium-emphasis',
]

const rupiah = (nilai: number | null | undefined): string => formatUang(nilai ?? 0)

const tanggal = (nilai: string | null | undefined): string => {
  if (!nilai)
    return '-'

  /*
   * Dipotong dari teksnya, bukan lewat new Date(): nilainya tanggal murni
   * tanpa zona waktu, dan mengubahnya menjadi Date lalu kembali ke teks
   * menggesernya sehari pada zona di sebelah barat UTC.
   */
  const [tahun, bulan, hari] = String(nilai).slice(0, 10).split('-')

  return (tahun && bulan && hari) ? `${hari}/${bulan}/${tahun}` : String(nilai)
}

const isiAtauStrip = (nilai: string | null | undefined): string => {
  const bersih = String(nilai ?? '').trim()

  return bersih === '' ? '-' : bersih
}

const periodeDasar = computed<string>(() => {
  const dari = rincian.value?.basis_from
  const sampai = rincian.value?.basis_to

  if (!dari || !sampai)
    return '-'

  /*
   * Ditulis penuh di kotaknya sendiri yang selebar rincian, jadi tidak perlu
   * diringkas supaya muat.
   */
  return `${tanggal(dari)} – ${tanggal(sampai)}`
})

/*
| Status dokumen sumber dengan label terjemahan, bukan kode mentahnya.
| Diperiksa dengan te() dulu: status yang belum diterjemahkan tampil apa
| adanya, bukan sebagai kunci "journal_voucher.status.XXX".
*/
const labelStatusSumber = (status: string | null | undefined): string => {
  const kunci = String(status ?? '').trim()

  if (kunci === '')
    return '-'

  return te(`journal_voucher.status.${kunci}`) ? t(`journal_voucher.status.${kunci}`) : kunci
}

/** "2026-12-17 14:09:31" menjadi "17/12/2026 14:09". */
const waktuSingkat = (nilai: string | null | undefined): string => {
  if (!nilai)
    return '-'

  const teks = String(nilai)
  const jam = teks.slice(11, 16)

  return jam ? `${tanggal(teks)} ${jam}` : tanggal(teks)
}

/*
| Keterangan dokumen sumber di bawah kepalanya.
|
| Nomor, status, pemohon, cabang, tanggal dan nilai sudah tampil di kepala,
| jadi tidak diulang di sini. Periode dasar punya kotak sendiri selebar
| rincian di atas kisi ini (permintaan 17 Des 2026). Department sengaja tidak ditampilkan (permintaan
| 17 Des 2026): yang menentukan akun cukup tahu cabangnya.
*/
const faktaSumber = computed<Array<{ ikon: string; label: string; nilai: string }>>(() => {
  const r = rincian.value

  if (!r)
    return []

  return [
    { ikon: 'tabler-wallet', label: t('journal_voucher.source.ceilingAmount'), nilai: r.ceiling_amount === null ? '-' : rupiah(r.ceiling_amount) },
    { ikon: 'tabler-coins', label: t('journal_voucher.source.balanceBefore'), nilai: r.balance_before === null ? '-' : rupiah(r.balance_before) },
    { ikon: 'tabler-circle-check', label: t('journal_voucher.source.approvedAt'), nilai: waktuSingkat(r.approved_at) },
  ]
})

/*
|--------------------------------------------------------------------------
| Memuat isi pilihan
|--------------------------------------------------------------------------
*/
const memuat = ref(true)

const muatOptions = async (): Promise<void> => {
  const { data } = await axios.get(`${ENDPOINT}/options`, {
    headers: { Accept: 'application/json' },
  })

  const isi = data?.data ?? {}

  documentTypes.value = Array.isArray(isi.document_types) ? isi.document_types : []
  jenisBawaan.value = isi.default_document_type ?? null
  daftarCabang.value = Array.isArray(isi.branches) ? isi.branches : []
  cabangSaya.value = Array.isArray(isi.my_branches) ? isi.my_branches : []
}

/*
| Mode ubah: isi formulirnya dari vouchernya sendiri.
|
| Dokumen sumbernya tidak ikut dicari ulang dari daftar -- ia sudah ada di
| payload show() sebagai `source`, lengkap dengan public_id-nya. Mencocokkan
| lewat nomor berisiko keliru pada nomor yang mirip, dan gagal sama sekali
| bila dokumennya kebetulan di luar 30 baris pertama daftar.
*/
/** Isian formulir dari payload voucher. */
const isiFormDari = (v: Record<string, unknown>): void => {
  form.voucherNumber = String(v.voucher_number ?? '')
  form.date = String(v.date ?? '')

  /*
  | Akunnya disusun ulang dari nomor dan nama YANG TERSIMPAN, bukan dicari
  | ulang ke Accurate. Dua alasan: yang tersimpan adalah apa yang benar saat
  | voucher itu dibuat, dan satu permintaan ke Accurate untuk membuka layar
  | ubah adalah permintaan yang tidak perlu.
  */
  form.debitAccount = akunDari(v.debit_account_no, v.debit_account_name)
  form.creditAccount = akunDari(v.credit_account_no, v.credit_account_name)

  form.notes = String(v.notes ?? '')
}

/** Dokumen sumber beserta rinciannya, dari payload voucher. */
const pasangSumberDari = (sumber: DokumenRincian | null): void => {
  if (!sumber?.public_id)
    return

  rincian.value = sumber

  dokumenDipilih.value = {
    public_id: sumber.public_id,
    number: sumber.number ?? '',
    date: sumber.date ?? null,
    subject: sumber.subject ?? null,
    total_amount: Number(sumber.total_amount ?? 0),
  }
}

/**
 * Cabang voucher, dicocokkan dari LABELNYA.
 *
 * Payload mengirim cabang sebagai label siap baca ("HO - Kantor Pusat"),
 * bukan id yang dipakai pilihan cabang -- jadi pencocokan lewat label adalah
 * satu-satunya jalan yang ada, bukan pilihan gaya.
 */
const cabangDariLabel = (label: string): string | null => {
  const bersih = label.trim()

  if (bersih === '')
    return null

  return pilihanCabang.value.find(satu => satu.title === bersih)?.value
    ?? daftarCabang.value.find(satu => satu.title === bersih)?.value
    ?? null
}

const muatVoucher = async (): Promise<void> => {
  const { data } = await axios.get(`${ENDPOINT}/${encodeURIComponent(publicId.value)}`, {
    headers: { Accept: 'application/json' },
  })

  const v = data?.data ?? {}

  isiFormDari(v)

  if (!v.can?.update) {
    showErrorToast({
      title: t('common.alert.error'),
      text: t('journal_voucher.edit.notEditable'),
    })

    router.push(HALAMAN_DAFTAR)

    return
  }

  const sumber = (v.source ?? null) as DokumenRincian | null

  pasangSumberDari(sumber)

  cabangDipilih.value = cabangDariLabel(String(sumber?.branch ?? v.branch ?? ''))
}

/*
|--------------------------------------------------------------------------
| Menyimpan
|--------------------------------------------------------------------------
*/
const formRef = ref()
const menyimpan = ref(false)

const bisaSimpan = computed<boolean>(() =>
  !!cabangDipilih.value
  && !!dokumenDipilih.value
  && !!rincian.value
  && form.voucherNumber.trim() !== ''
  && form.date.trim() !== '',
)

/*
| Muatan yang dikirim ke server.
|
| Cabangnya TIDAK ikut, dan itu disengaja: server menyalinnya dari dokumen
| sumbernya -- beserta departmentnya dan nilainya. Mengirimkannya dari sini
| hanya membuka peluang dua jawaban berbeda untuk satu pertanyaan, dan yang
| satu pasti salah.
*/
const muatanVoucher = (): Record<string, unknown> => ({
  voucher_number: form.voucherNumber.trim(),
  date: form.date,
  document_type: jenisBawaan.value || undefined,
  source_public_id: dokumenDipilih.value?.public_id,
  debit_account_no: form.debitAccount?.id ?? null,
  debit_account_name: form.debitAccount?.text ?? null,
  credit_account_no: form.creditAccount?.id ?? null,
  credit_account_name: form.creditAccount?.text ?? null,

  notes: form.notes.trim() || null,
})

/* Dialog konfirmasi -- wajib di setiap tombol proses, sama seperti modul lain. */
const konfirmasiSimpan = async (): Promise<boolean> => {
  const jawaban = await showConfirmAlert({
    title: modeUbah.value
      ? t('journal_voucher.create.voucher.updateConfirmTitle')
      : t('journal_voucher.create.voucher.confirmTitle'),
    text: modeUbah.value
      ? t('journal_voucher.create.voucher.updateConfirmText', { number: form.voucherNumber })
      : t('journal_voucher.create.voucher.confirmText'),
    confirmButtonText: t('journal_voucher.create.voucher.confirmButton'),
    cancelButtonText: t('common.actions.cancel'),
  })

  return jawaban.isConfirmed === true
}

const simpan = async (): Promise<void> => {
  if (menyimpan.value || !bisaSimpan.value)
    return

  const hasil = await formRef.value?.validate()

  if (hasil && hasil.valid === false) {
    showErrorToast({
      title: t('common.alert.error'),
      text: t('journal_voucher.create.voucher.invalid'),
    })

    return
  }

  if (!await konfirmasiSimpan())
    return

  menyimpan.value = true

  showLoadingAlert(
    t('journal_voucher.create.voucher.saving'),
    t('common.alert.pleaseWait'),
  )

  const muatan = muatanVoucher()

  try {
    const { data } = modeUbah.value
      ? await axios.put(`${ENDPOINT}/${encodeURIComponent(publicId.value)}`, muatan, {
        headers: { Accept: 'application/json' },
      })
      : await axios.post(ENDPOINT, muatan, {
        headers: { Accept: 'application/json' },
      })

    /*
     * Ditutup SEBELUM toast apa pun muncul: penghalangnya berlapis lebih
     * tinggi daripada toast, jadi menutupnya belakangan menyembunyikan kabar
     * yang baru saja ditampilkan.
     */
    closeAlert()

    /*
     * BERHASIL SEBAGIAN: tersimpan di sini, belum sampai Accurate.
     *
     * Tetap dianggap berhasil dan tetap pindah halaman -- vouchernya memang
     * sudah masuk basis data, dan menahan orang di formulir yang isinya
     * sudah tersimpan membuatnya mengira belum tersimpan sama sekali.
     * Menekan Simpan dari halaman ubahnya mengirim ulang.
     *
     * Diperiksa dari adanya warning, bukan hanya dari accurate_sent: selama
     * ada kabar buruk yang perlu dibaca, ia tidak boleh tertutup toast hijau.
     */
    if (data?.warning || data?.accurate_sent === false) {
      queueToast('warning', {
        title: t('common.alert.warning'),
        text: data?.warning || t('journal_voucher.create.voucher.accurateFailed'),
      })

      router.push(HALAMAN_DAFTAR)

      return
    }

    /*
     * Dititipkan, bukan ditampilkan -- halamannya langsung ditinggalkan, dan
     * daftarlah yang mengeluarkan kabarnya begitu terpasang.
     */
    queueToast('success', {
      title: t('common.alert.success'),
      text: data?.message || t(modeUbah.value
        ? 'journal_voucher.create.voucher.updated'
        : 'journal_voucher.create.voucher.saved'),
    })

    router.push(HALAMAN_DAFTAR)
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('journal_voucher.create.voucher.saveFailed')),
    })
  }
  finally {
    /*
     * Penutup terakhir untuk jalur yang tidak terduga. Memanggilnya dua kali
     * tidak berakibat apa-apa; meninggalkan layar terkunci berakibat banyak.
     */
    closeAlert()

    menyimpan.value = false
  }
}

const kembali = (): void => {
  router.push(HALAMAN_DAFTAR)
}

/*
|--------------------------------------------------------------------------
| Pemicu
|--------------------------------------------------------------------------
*/

/*
| Berganti cabang membuang dokumen yang sudah dipilih.
|
| Dokumennya memang milik cabang sebelumnya; membiarkannya terpilih berarti
| menyimpan jurnal cabang A atas dokumen cabang B. Server pun akan
| menolaknya, tetapi penolakan sesudah orangnya mengisi segalanya jauh lebih
| buruk daripada kolom yang bersih sejak awal.
|
| Pada mode ubah, pembersihan ini DILEWATI untuk giliran pertama: memuat
| vouchernya sendiri mengisi cabang dan dokumennya berbarengan, dan tanpa
| penjaga ini isian cabang itu langsung membuang dokumen yang baru saja
| dipasang di sebelahnya.
*/
let cabangPertamaKali = true

watch(cabangDipilih, () => {
  if (cabangPertamaKali) {
    cabangPertamaKali = false

    if (modeUbah.value)
      return
  }

  keluarkanDokumen()
  muatDokumen()
})

/* Pencarian diteruskan ke server, bukan disaring di layar: yang diambil
   hanya 30 dokumen teratas, jadi menyaring lokal menyembunyikan sisanya. */
watch(kataCari, () => {
  if (cabangDipilih.value)
    muatDokumen()
})

onMounted(async () => {
  await permissionStore.loadPermissions()

  if (!boleh.value) {
    memuat.value = false

    return
  }

  try {
    await muatOptions()

    if (modeUbah.value) {
      await muatVoucher()
    }
    else if (cabangTerkunci.value) {
      /*
       * Cabangnya diisi otomatis saat pilihannya memang cuma satu. Diisi,
       * bukan dibiarkan kosong: kolom yang isinya hanya satu pilihan tetap
       * menuntut satu klik yang tidak menentukan apa pun.
       */
      cabangDipilih.value = pilihanCabang.value[0]?.value ?? null
    }

    await muatDokumen()

    /*
    | Bagan akun diambil SEKALI di awal, tidak menunggu tahap 3 terbuka.
    |
    | Permintaan ke Accurate kerap memakan satu-dua detik, dan menundanya
    | sampai orangnya sampai di kolom akun berarti ia menunggu di depan
    | kolom yang kosong. Diambil sekarang, daftarnya sudah siap saat
    | kolomnya terlihat.
    |
    | TIDAK di-await: kegagalannya sudah punya tombol muat ulang sendiri di
    | dalam kolomnya, dan menahan seluruh formulir karena Accurate sedang
    | lambat akan menahan juga bagian yang tidak membutuhkannya.
    */
    muatAkun()
  }
  catch (error: unknown) {
    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t(modeUbah.value
        ? 'journal_voucher.edit.loadFailed'
        : 'journal_voucher.create.step2.loadFailed')),
    })
  }
  finally {
    memuat.value = false
  }
})
</script>

<template>
  <div>
    <VCard v-if="permissionStore.isLoaded && !boleh">
      <VCardText class="text-center py-12">
        <VIcon
          icon="tabler-lock"
          size="48"
          class="text-disabled mb-3"
        />

        <div class="text-body-1">
          {{ t('journal_voucher.noAccess') }}
        </div>
      </VCardText>
    </VCard>

    <template v-else>
      <!-- ================= JUDUL ================= -->
      <VCard class="mb-6">
        <VCardText class="pa-5">
          <div class="d-flex align-center justify-space-between flex-wrap gap-3">
            <div class="d-flex align-center gap-3">
              <VAvatar
                size="44"
                color="primary"
                variant="tonal"
              >
                <VIcon
                  icon="tabler-notebook"
                  size="24"
                />
              </VAvatar>

              <div>
                <div class="text-h5 font-weight-bold">
                  {{ modeUbah ? t('journal_voucher.edit.title') : t('journal_voucher.create.title') }}
                </div>

                <div class="text-body-2 text-medium-emphasis mt-1">
                  {{ modeUbah ? t('journal_voucher.edit.subtitle') : t('journal_voucher.create.subtitle') }}
                </div>
              </div>
            </div>

            <VBtn
              color="secondary"
              variant="tonal"
              prepend-icon="tabler-arrow-left"
              class="text-none"
              @click="kembali"
            >
              {{ t('journal_voucher.create.back') }}
            </VBtn>
          </div>
        </VCardText>
      </VCard>

      <VCard>
        <VCardText class="pa-5">
          <!-- ============ TAHAP 1: CABANG ============ -->
          <div class="d-flex gap-4">
            <VAvatar
              size="32"
              color="primary"
              variant="flat"
              class="flex-shrink-0 mt-1"
            >
              <span :class="kelasNomorTahap(true)">1</span>
            </VAvatar>

            <div class="flex-grow-1">
              <div class="text-h6">
                {{ t('journal_voucher.create.step1.title') }}
              </div>

              <div class="text-body-2 text-medium-emphasis mb-4">
                {{ t('journal_voucher.create.step1.subtitle') }}
              </div>

              <VRow>
                <VCol
                  cols="12"
                  md="5"
                >
                  <VAutocomplete
                    v-model="cabangDipilih"
                    :menu-props="{ maxHeight: 300, location: 'bottom', offset: 4 }"
                    :items="pilihanCabang"
                    :label="labelWajib('journal_voucher.create.step1.branch')"
                    :disabled="cabangTerkunci || memuat"
                    :loading="memuat"
                    density="comfortable"
                    prepend-inner-icon="tabler-building"
                    :hint="cabangTerkunci ? t('journal_voucher.create.step1.autoFilled') : undefined"
                    :persistent-hint="cabangTerkunci"
                    :hide-details="!cabangTerkunci"
                  />
                </VCol>

                <!--
                  JENIS DOKUMEN hanya keterangan, bukan pilihan.

                  Untuk sekarang jenisnya baru satu, dan kolom pilihan yang
                  isinya satu baris hanya menuntut satu klik yang tidak
                  menentukan apa pun. Tetap ditampilkan supaya yang membacanya
                  tahu dokumen apa yang sedang ditawarkan di bawah -- dan
                  begitu jenis kedua muncul, kolom ini tinggal diganti
                  VSelect: servernya sudah menerima document_type sejak
                  sekarang.
                -->
                <VCol
                  cols="12"
                  md="5"
                >
                  <VTextField
                    :model-value="labelJenis"
                    :label="t('journal_voucher.create.step1.documentType')"
                    readonly
                    density="comfortable"
                    prepend-inner-icon="tabler-file-text"
                    hide-details
                  />
                </VCol>
              </VRow>

              <div class="text-caption text-medium-emphasis mt-2">
                {{ t('journal_voucher.create.step1.filterHint') }}
              </div>
            </div>
          </div>

          <VDivider class="my-6" />

          <!-- ============ TAHAP 2: DOKUMEN ============ -->
          <div class="d-flex gap-4">
            <VAvatar
              size="32"
              :color="tahapAktif >= 2 ? 'primary' : 'secondary'"
              :variant="tahapAktif >= 2 ? 'flat' : 'tonal'"
              class="flex-shrink-0 mt-1"
            >
              <span :class="kelasNomorTahap(tahapAktif >= 2)">2</span>
            </VAvatar>

            <div class="flex-grow-1">
              <div class="text-h6">
                {{ t('journal_voucher.create.step2.title') }}
              </div>

              <div class="text-body-2 text-medium-emphasis mb-4">
                {{ t('journal_voucher.create.step2.subtitle') }}
              </div>

              <div
                v-if="!cabangDipilih"
                class="text-body-2 text-disabled"
              >
                {{ t('journal_voucher.create.step2.waitingBranch') }}
              </div>

              <template v-else>
                <VRow>
                  <VCol
                    cols="12"
                    md="8"
                  >
                    <!--
                      Memilih TIDAK mengisi kolom ini melainkan mengganti
                      dokumen di bawahnya, lalu kolomnya kosong lagi. Satu
                      voucher memang hanya untuk satu dokumen.
                    -->
                    <VAutocomplete
                      v-model:search="kataCari"
                      :model-value="null"
                      :items="dokumen"
                      item-title="number"
                      item-value="public_id"
                      return-object
                      :menu-props="{ maxHeight: 260, location: 'bottom', offset: 4 }"
                      :loading="dokumenLoading || rincianLoading"
                      :label="t('journal_voucher.create.step2.label')"
                      :hint="t('journal_voucher.create.step2.hint')"
                      persistent-hint
                      density="comfortable"
                      prepend-inner-icon="tabler-hash"
                      no-filter
                      :no-data-text="kataCari
                        ? t('journal_voucher.create.step2.emptySearch')
                        : t('journal_voucher.create.step2.empty')"
                      @update:model-value="pilihDokumen"
                    />
                  </VCol>
                </VRow>

                <div
                  v-if="dokumenDipilih"
                  class="jv-terpilih mt-4"
                >
                  <div class="d-flex align-center justify-space-between flex-wrap gap-2">
                    <div class="d-flex align-center gap-3">
                      <VIcon
                        icon="tabler-file-check"
                        size="20"
                        color="primary"
                      />

                      <div>
                        <div class="text-body-1 font-weight-medium">
                          {{ dokumenDipilih.number }}
                        </div>

                        <div class="text-caption text-medium-emphasis">
                          {{ tanggal(dokumenDipilih.date) }} &middot; {{ rupiah(dokumenDipilih.total_amount) }}
                        </div>
                      </div>
                    </div>

                    <VBtn
                      icon="tabler-x"
                      size="small"
                      variant="text"
                      color="error"
                      :title="t('journal_voucher.create.step2.remove')"
                      @click="keluarkanDokumen"
                    />
                  </div>
                </div>
              </template>
            </div>
          </div>

          <VDivider class="my-6" />

          <!-- ============ TAHAP 3: RINCIAN & AKUN ============ -->
          <div class="d-flex gap-4">
            <VAvatar
              size="32"
              :color="tahapAktif >= 3 ? 'primary' : 'secondary'"
              :variant="tahapAktif >= 3 ? 'flat' : 'tonal'"
              class="flex-shrink-0 mt-1"
            >
              <span :class="kelasNomorTahap(tahapAktif >= 3)">3</span>
            </VAvatar>

            <div class="flex-grow-1">
              <div class="text-h6">
                {{ t('journal_voucher.create.step3.title') }}
              </div>

              <div class="text-body-2 text-medium-emphasis mb-4">
                {{ t('journal_voucher.create.step3.subtitle') }}
              </div>

              <!--
                Kerangka selagi rincian dokumen diambil. Ikut tampil saat
                berganti dokumen, supaya rincian dokumen lama tidak terbaca
                sebagai milik dokumen yang baru dipilih.
              -->
              <section
                v-if="rincianLoading"
                class="jv-sumber jv-muat mb-6"
                role="status"
                aria-live="polite"
                aria-busy="true"
              >
                <div class="jv-sumber__kepala">
                  <div class="jv-sumber__identitas">
                    <div class="jv-muat__pesan">
                      <VProgressCircular
                        indeterminate
                        size="16"
                        width="2"
                        color="primary"
                      />
                      {{ t('journal_voucher.create.step3.loadingDetail') }}
                    </div>

                    <div class="jv-muat__bilah jv-muat__bilah--nomor" />
                    <div class="jv-muat__bilah jv-muat__bilah--meta" />
                  </div>

                  <div class="jv-muat__bilah jv-muat__bilah--nilai" />
                </div>

                <div class="jv-sumber__badan">
                  <div class="jv-muat__bilah jv-muat__bilah--kotak" />

                  <div class="jv-sumber__kisi">
                    <div
                      v-for="n in 3"
                      :key="n"
                      class="jv-muat__bilah jv-muat__bilah--kotak"
                    />
                  </div>

                  <div class="jv-muat__bilah jv-muat__bilah--catatan" />
                </div>
              </section>

              <div
                v-else-if="!rincian"
                class="text-body-2 text-disabled"
              >
                {{ t('journal_voucher.create.step3.waitingDocument') }}
              </div>

              <template v-else>
                <!-- ---- Rincian dokumen sumber ---- -->
                <section class="jv-sumber mb-6">
                  <!--
                    Kepala: siapa, di mana, kapan, dan berapa -- yang dibaca
                    pertama kali sebelum menentukan akun.
                  -->
                  <div class="jv-sumber__kepala">
                    <div class="jv-sumber__identitas">
                      <div class="jv-sumber__eyebrow">
                        {{ t('journal_voucher.create.step3.sourceTitle') }}
                      </div>

                      <div class="jv-sumber__nomor-baris">
                        <span class="jv-sumber__nomor">{{ isiAtauStrip(rincian.number) }}</span>

                        <VChip
                          size="small"
                          label
                          variant="tonal"
                          :color="documentStatusColor(rincian.status)"
                        >
                          {{ labelStatusSumber(rincian.status) }}
                        </VChip>
                      </div>

                      <div class="jv-sumber__meta">
                        <span>
                          <VIcon
                            icon="tabler-user"
                            size="16"
                          />
                          {{ isiAtauStrip(rincian.requester) }}
                        </span>

                        <span>
                          <VIcon
                            icon="tabler-building"
                            size="16"
                          />
                          {{ isiAtauStrip(rincian.branch) }}
                        </span>

                        <span>
                          <VIcon
                            icon="tabler-calendar"
                            size="16"
                          />
                          {{ tanggal(rincian.date) }}
                        </span>
                      </div>
                    </div>

                    <div class="jv-sumber__nilai">
                      <div class="jv-sumber__nilai-label">
                        {{ t('journal_voucher.source.totalAmount') }}
                      </div>

                      <div class="jv-sumber__nilai-angka">
                        {{ rupiah(rincian.total_amount) }}
                      </div>
                    </div>
                  </div>

                  <div class="jv-sumber__badan">
                    <div class="jv-sumber__medan">
                      <VIcon
                        icon="tabler-calendar-event"
                        size="18"
                      />

                      <div class="jv-sumber__medan-isi">
                        <div class="jv-sumber__label">
                          {{ t('journal_voucher.source.basisPeriod') }}
                        </div>

                        <div class="jv-sumber__isi">
                          {{ periodeDasar }}
                        </div>
                      </div>
                    </div>

                    <div class="jv-sumber__kisi">
                      <div
                        v-for="satu in faktaSumber"
                        :key="satu.label"
                        class="jv-sumber__medan"
                      >
                        <VIcon
                          :icon="satu.ikon"
                          size="18"
                        />

                        <div class="jv-sumber__medan-isi">
                          <div class="jv-sumber__label">
                            {{ satu.label }}
                          </div>

                          <div class="jv-sumber__isi">
                            {{ satu.nilai }}
                          </div>
                        </div>
                      </div>
                    </div>

                    <div
                      v-if="rincian.subject || rincian.notes"
                      class="jv-sumber__catatan"
                    >
                      <div v-if="rincian.subject">
                        <div class="jv-sumber__label">
                          {{ t('journal_voucher.source.subject') }}
                        </div>

                        <div class="jv-sumber__catatan-teks">
                          {{ rincian.subject }}
                        </div>
                      </div>

                      <div
                        v-if="rincian.notes"
                        :class="{ 'mt-2': rincian.subject }"
                      >
                        <div class="jv-sumber__label">
                          {{ t('journal_voucher.source.notes') }}
                        </div>

                        <div class="jv-sumber__catatan-teks">
                          {{ rincian.notes }}
                        </div>
                      </div>
                    </div>

                    <!--
                      Bukti dari dokumen sumbernya.
                      Tautan, bukan sekadar nama: yang menentukan akun perlu
                      BISA membukanya, bukan cuma tahu berkasnya ada.
                    -->
                    <div class="jv-sumber__bagian">
                      <div class="d-flex align-center gap-2 mb-2">
                        <VIcon
                          icon="tabler-paperclip"
                          size="18"
                          class="text-medium-emphasis"
                        />

                        <span class="jv-sumber__judul">
                          {{ t('journal_voucher.create.step3.attachments') }}
                        </span>

                        <VChip
                          v-if="(rincian.attachments || []).length"
                          size="x-small"
                          label
                        >
                          {{ (rincian.attachments || []).length }}
                        </VChip>
                      </div>

                      <div
                        v-if="!(rincian.attachments || []).length"
                        class="text-body-2 text-medium-emphasis"
                      >
                        {{ t('journal_voucher.create.step3.attachmentsEmpty') }}
                      </div>

                      <div
                        v-else
                        class="jv-lampiran"
                      >
                        <a
                          v-for="berkas in rincian.attachments"
                          :key="berkas.id"
                          class="jv-lampiran__baris"
                          :href="berkas.url || '#'"
                          target="_blank"
                          rel="noopener noreferrer"
                        >
                          <VIcon
                            :icon="ikonBerkas(berkas.name)"
                            size="18"
                          />

                          <span class="jv-lampiran__nama">{{ berkas.name }}</span>

                          <span
                            v-if="berkas.size !== null"
                            class="jv-lampiran__ukuran"
                          >
                            {{ ukuranBerkas(berkas.size) }}
                          </span>

                          <VIcon
                            icon="tabler-external-link"
                            size="15"
                          />
                        </a>
                      </div>
                    </div>
                  </div>
                </section>

                <VForm ref="formRef">
                  <!-- ---- Akun jurnal ---- -->
                  <div class="text-subtitle-1 font-weight-medium mb-1">
                    {{ t('journal_voucher.create.step3.journalTitle') }}
                  </div>

                  <VRow>
                    <VCol
                      cols="12"
                      md="6"
                    >
                      <div class="text-body-2 font-weight-medium mb-2">
                        <VIcon
                          icon="tabler-arrow-down-left"
                          size="16"
                          class="me-1"
                        />
                        {{ t('journal_voucher.create.step3.debit') }}
                      </div>

                      <VAutocomplete
                        v-model="form.debitAccount"
                        :items="pilihanAkun"
                        :loading="akunLoading"
                        no-filter
                        item-title="text"
                        item-value="id"
                        return-object
                        clearable
                        density="comfortable"
                        :label="labelWajib('journal_voucher.create.step3.debitAccount')"
                        :rules="[wajibIsi]"
                        :menu-props="{ maxHeight: 300, attach: 'body', location: 'bottom', offset: 4 }"
                        @update:search="cariAkun"
                      >
                        <!--
                          Muncul hanya ketika pengambilan terakhir gagal.
                          Ditaruh di dalam kolomnya, bukan di luar, supaya
                          tombolnya berada tepat di tempat masalahnya
                          terlihat.
                        -->
                        <template #append-inner>
                          <VBtn
                            v-if="akunGagal"
                            icon
                            size="x-small"
                            variant="text"
                            color="error"
                            :loading="akunLoading"
                            :title="t('journal_voucher.create.step3.accountReload')"
                            @click.stop="muatUlangAkun"
                          >
                            <VIcon icon="tabler-refresh" />
                          </VBtn>
                        </template>

                        <template #prepend-item>
                          <div
                            v-if="akunLoading"
                            class="pa-2"
                          >
                            <VProgressLinear
                              indeterminate
                              color="primary"
                            />

                            <div class="text-caption mt-1 text-center">
                              {{ t('journal_voucher.create.step3.accountLoading') }}
                            </div>
                          </div>
                        </template>

                        <template #no-data>
                          <div class="pa-3 text-center text-body-2">
                            <span v-if="akunLoading">
                              {{ t('journal_voucher.create.step3.accountLoading') }}
                            </span>

                            <span v-else>
                              {{ t('journal_voucher.create.step3.accountEmpty') }}
                            </span>
                          </div>
                        </template>

                        <!--
                          Nomor akunnya ikut ditampilkan di bawah namanya.
                          Nama akun di Accurate banyak yang mirip -- beberapa
                          "Petty Cash" hanya dibedakan kotanya -- dan nomor
                          akun itulah yang benar-benar membedakan.
                        -->
                        <template #item="{ props: itemProps, item }">
                          <VListItem v-bind="itemProps">
                            <template #subtitle>
                              {{ item.raw?.id ?? '-' }}
                            </template>
                          </VListItem>
                        </template>
                      </VAutocomplete>
                    </VCol>

                    <VCol
                      cols="12"
                      md="6"
                    >
                      <div class="text-body-2 font-weight-medium mb-2">
                        <VIcon
                          icon="tabler-arrow-up-right"
                          size="16"
                          class="me-1"
                        />
                        {{ t('journal_voucher.create.step3.credit') }}
                      </div>

                      <VAutocomplete
                        v-model="form.creditAccount"
                        :items="pilihanAkun"
                        :loading="akunLoading"
                        no-filter
                        item-title="text"
                        item-value="id"
                        return-object
                        clearable
                        density="comfortable"
                        :label="labelWajib('journal_voucher.create.step3.creditAccount')"
                        :rules="[wajibIsi]"
                        :menu-props="{ maxHeight: 300, attach: 'body', location: 'bottom', offset: 4 }"
                        @update:search="cariAkun"
                      >
                        <!--
                          Muncul hanya ketika pengambilan terakhir gagal.
                          Ditaruh di dalam kolomnya, bukan di luar, supaya
                          tombolnya berada tepat di tempat masalahnya
                          terlihat.
                        -->
                        <template #append-inner>
                          <VBtn
                            v-if="akunGagal"
                            icon
                            size="x-small"
                            variant="text"
                            color="error"
                            :loading="akunLoading"
                            :title="t('journal_voucher.create.step3.accountReload')"
                            @click.stop="muatUlangAkun"
                          >
                            <VIcon icon="tabler-refresh" />
                          </VBtn>
                        </template>

                        <template #prepend-item>
                          <div
                            v-if="akunLoading"
                            class="pa-2"
                          >
                            <VProgressLinear
                              indeterminate
                              color="primary"
                            />

                            <div class="text-caption mt-1 text-center">
                              {{ t('journal_voucher.create.step3.accountLoading') }}
                            </div>
                          </div>
                        </template>

                        <template #no-data>
                          <div class="pa-3 text-center text-body-2">
                            <span v-if="akunLoading">
                              {{ t('journal_voucher.create.step3.accountLoading') }}
                            </span>

                            <span v-else>
                              {{ t('journal_voucher.create.step3.accountEmpty') }}
                            </span>
                          </div>
                        </template>

                        <!--
                          Nomor akunnya ikut ditampilkan di bawah namanya.
                          Nama akun di Accurate banyak yang mirip -- beberapa
                          "Petty Cash" hanya dibedakan kotanya -- dan nomor
                          akun itulah yang benar-benar membedakan.
                        -->
                        <template #item="{ props: itemProps, item }">
                          <VListItem v-bind="itemProps">
                            <template #subtitle>
                              {{ item.raw?.id ?? '-' }}
                            </template>
                          </VListItem>
                        </template>
                      </VAutocomplete>
                    </VCol>
                  </VRow>

                  <VDivider class="my-5" />

                  <!-- ---- Data voucher ---- -->
                  <div class="text-subtitle-1 font-weight-medium mb-4">
                    {{ t('journal_voucher.create.voucher.title') }}
                  </div>

                  <VRow>
                    <VCol
                      cols="12"
                      md="4"
                    >
                      <VTextField
                        v-model="form.voucherNumber"
                        :label="labelWajib('journal_voucher.create.voucher.number')"
                        :rules="[wajibIsi]"
                        density="comfortable"
                        prepend-inner-icon="tabler-hash"
                      />
                    </VCol>

                    <VCol
                      cols="12"
                      md="4"
                    >
                      <AppDateTimePicker
                        v-model="form.date"
                        :label="labelWajib('journal_voucher.create.voucher.date')"
                        :rules="[wajibIsi]"
                        :config="{ dateFormat: 'Y-m-d', position: 'below' }"
                      />
                    </VCol>

                    <VCol
                      cols="12"
                      md="4"
                    >
                      <!--
                        Nilainya DITAMPILKAN, tidak diisi. Ia selalu sama
                        dengan nilai dokumen sumbernya, dan server pun
                        menghitungnya sendiri -- jurnal yang nilainya berbeda
                        dari dokumen yang dijurnalnya adalah jurnal yang
                        salah.
                      -->
                      <VTextField
                        :model-value="rupiah(nilaiJurnal)"
                        :label="t('journal_voucher.create.step3.amount')"
                        readonly
                        density="comfortable"
                      />
                    </VCol>

                    <!--
                      Nama cabang untuk Accurate TIDAK ditanyakan di sini.
                      Server mengisinya dari cabang dokumennya sendiri --
                      lihat JournalVoucherController::isianVoucher().
                    -->
                    <VCol cols="12">
                      <VTextarea
                        v-model="form.notes"
                        :label="t('journal_voucher.create.voucher.notes')"
                        rows="2"
                        auto-grow
                        density="comfortable"
                        hide-details
                      />
                    </VCol>
                  </VRow>
                </VForm>
              </template>
            </div>
          </div>
        </VCardText>

        <VDivider />

        <VCardText class="pa-5 d-flex justify-end gap-3">
          <VBtn
            color="secondary"
            variant="tonal"
            class="text-none"
            :disabled="menyimpan"
            @click="kembali"
          >
            {{ t('common.actions.cancel') }}
          </VBtn>

          <VBtn
            color="primary"
            class="text-none"
            prepend-icon="tabler-device-floppy"
            :loading="menyimpan"
            :disabled="!bisaSimpan || menyimpan"
            @click="simpan"
          >
            {{ t('journal_voucher.create.voucher.saveButton') }}
          </VBtn>
        </VCardText>
      </VCard>
    </template>
  </div>
</template>

<style scoped lang="scss">
/*
| Dokumen yang sedang terpilih. Berbingkai, bukan hanya baris teks: ia
| satu-satunya dokumen voucher ini, dan harus terbaca sebagai sesuatu yang
| berdiri sendiri -- bukan sebagai keterangan kolom pencarian di atasnya.
*/
.jv-terpilih {
  padding: 0.75rem 1rem;
  border: 1px solid rgba(var(--v-theme-primary), 0.3);
  border-radius: 6px;
  background: rgba(var(--v-theme-primary), 0.04);
}

/*
| Rincian dokumen sumber. Polanya sama dengan dialog detail Jurnal Umum:
| kepala berisi identitas dan nilai, lalu kotak keterangan bergaris tipis
| tanpa latar berwarna -- warna hanya untuk status.
*/
.jv-sumber {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
}

.jv-sumber__kepala {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  gap: 1rem;
  padding-block: 1rem;
  padding-inline: 1.25rem;
}

.jv-sumber__identitas {
  flex: 1 1 18rem;
  min-inline-size: 0;
}

.jv-sumber__eyebrow,
.jv-sumber__label,
.jv-sumber__nilai-label {
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
  font-size: 0.75rem;
}

.jv-sumber__eyebrow {
  margin-block-end: 0.25rem;
}

.jv-sumber__nomor-baris {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem 0.75rem;
}

.jv-sumber__nomor {
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
  font-size: 1.125rem;
  font-weight: 600;
  overflow-wrap: anywhere;
}

.jv-sumber__meta {
  display: flex;
  flex-wrap: wrap;
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
  font-size: 0.875rem;
  gap: 0.25rem 1.25rem;
  margin-block-start: 0.5rem;
}

.jv-sumber__meta span {
  display: inline-flex;
  align-items: center;
  gap: 0.375rem;
}

.jv-sumber__nilai {
  flex: 0 0 auto;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  padding-block: 0.5rem;
  padding-inline: 1rem;
  text-align: end;
}

.jv-sumber__nilai-angka {
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
  font-size: 1.25rem;
  font-variant-numeric: tabular-nums;
  font-weight: 600;
  white-space: nowrap;
}

.jv-sumber__badan {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  padding-block: 1rem 1.25rem;
  padding-inline: 1.25rem;
}

.jv-sumber__kisi {
  display: grid;
  gap: 0.75rem;
  grid-template-columns: repeat(auto-fit, minmax(11.5rem, 1fr));
}

.jv-sumber__medan {
  display: flex;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  gap: 0.625rem;
  padding-block: 0.625rem;
  padding-inline: 0.75rem;
}

.jv-sumber__medan .v-icon {
  flex: 0 0 auto;
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
  margin-block-start: 0.125rem;
}

.jv-sumber__medan-isi {
  min-inline-size: 0;
}

.jv-sumber__isi {
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
  font-size: 0.875rem;
  font-variant-numeric: tabular-nums;
  font-weight: 500;
  overflow-wrap: anywhere;
}

.jv-sumber__catatan {
  border-radius: 6px;
  background: rgba(var(--v-theme-on-surface), 0.04);
  padding-block: 0.625rem;
  padding-inline: 0.875rem;
}

.jv-sumber__catatan-teks {
  font-size: 0.875rem;
  overflow-wrap: anywhere;
  white-space: pre-line;
}

.jv-sumber__judul {
  font-size: 0.875rem;
  font-weight: 500;
}

.jv-lampiran {
  display: grid;
  gap: 0.5rem;
  grid-template-columns: repeat(auto-fill, minmax(15rem, 1fr));
}

.jv-lampiran__baris {
  display: flex;
  align-items: center;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  color: inherit;
  gap: 0.5rem;
  padding-block: 0.5rem;
  padding-inline: 0.75rem;
  text-decoration: none;
  transition: background-color 0.15s ease, border-color 0.15s ease;
}

.jv-lampiran__baris:hover,
.jv-lampiran__baris:focus-visible {
  border-color: rgba(var(--v-theme-primary), 0.5);
  background: rgba(var(--v-theme-primary), 0.04);
}

.jv-lampiran__nama {
  flex: 1 1 auto;
  font-size: 0.8125rem;
  font-weight: 500;
  overflow-wrap: anywhere;
}

.jv-lampiran__ukuran {
  flex: 0 0 auto;
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
  font-size: 0.75rem;
  white-space: nowrap;
}

@media (max-width: 599.98px) {
  .jv-sumber__kepala,
  .jv-sumber__badan {
    padding-inline: 1rem;
  }

  .jv-sumber__nilai {
    flex: 1 1 100%;
    text-align: start;
  }

  .jv-sumber__kisi {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  /* Tiga kotak dalam dua kolom: yang terakhir mengisi baris sendiri. */
  .jv-sumber__kisi > :last-child:nth-child(odd) {
    grid-column: 1 / -1;
  }
}

@media (max-width: 379.98px) {
  .jv-sumber__kisi {
    grid-template-columns: minmax(0, 1fr);
  }
}

/* Kerangka pemuatan rincian dokumen */
.jv-muat__pesan {
  display: flex;
  align-items: center;
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
  font-size: 0.8125rem;
  gap: 0.5rem;
  margin-block-end: 0.75rem;
}

.jv-muat__bilah {
  border-radius: 6px;
  animation: jv-denyut 1.2s ease-in-out infinite;
  background: rgba(var(--v-theme-on-surface), 0.08);
}

.jv-muat__bilah--nomor {
  block-size: 1.375rem;
  inline-size: min(16rem, 70%);
}

.jv-muat__bilah--meta {
  block-size: 0.875rem;
  inline-size: min(22rem, 90%);
  margin-block-start: 0.75rem;
}

.jv-muat__bilah--nilai {
  flex: 0 0 auto;
  block-size: 3.75rem;
  inline-size: 11rem;
}

.jv-muat__bilah--kotak {
  block-size: 3.75rem;
}

.jv-muat__bilah--catatan {
  block-size: 3rem;
}

@keyframes jv-denyut {
  0%,
  100% {
    opacity: 1;
  }

  50% {
    opacity: 0.45;
  }
}

@media (prefers-reduced-motion: reduce) {
  .jv-muat__bilah {
    animation: none;
  }
}

@media (max-width: 599.98px) {
  .jv-muat__bilah--nilai {
    flex: 1 1 100%;
  }
}
</style>
