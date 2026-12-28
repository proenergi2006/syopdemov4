<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import axios from '@axios'
import {
  closeAlert,
  flushQueuedToast,
  showConfirmAlert,
  showErrorToast,
  showLoadingAlert,
  showSuccessToast,
} from '@/utils/alert'
import { getApiErrorMessage, getApiSuccessMessage, tenggatHabis } from '@/utils/apiHelper'
import { usePolling } from '@core/composable/usePolling'
import { useNotificationRefresh } from '@core/composable/useNotificationRefresh'
import { useDebouncedSearch } from '@core/composable/useDebouncedSearch'
import { useRefreshStamp } from '@core/composable/useRefreshStamp'
import type { OpsiMuat } from '@core/composable/useRefreshStamp'
import { buildPrintLoadingPage } from '@/utils/printLoadingPage'
import { usePermissionStore } from '@/stores/permission'
import { useNavigationStore } from '@/stores/navigation'
import PettyCashBalancePanel from '@/components/petty-cash/PettyCashBalancePanel.vue'
import DecisionDialog from '@/components/approval/DecisionDialog.vue'
import RevisionHistory from '@/components/fund_request/RevisionHistory.vue'
import DocumentDecisionActions from '@/components/fund_request/DocumentDecisionActions.vue'
import type { DecisionKind } from '@/components/fund_request/decision'
import type { RevisionEntry } from '@/components/fund_request/revision'
import { LOCALE_ANGKA } from '@/utils/numberFormatter'
import { approvalStatusColor } from '@/utils/approvalStatus'
import { documentStatusColor } from '@/utils/documentStatus'

/*
|--------------------------------------------------------------------------
| Petty Cash
|--------------------------------------------------------------------------
| Formulir pemohon untuk mengambil uang claim-claim miliknya sendiri dari
| kas kecil cabang.
|
| Isinya bukan rincian yang diketik, melainkan claim yang dipilih dari daftar
| -- jadi formulirnya pada dasarnya satu tabel pilihan, bukan satu tabel
| isian.
|
| Dua hal di layar ini dijaga izin yang BERBEDA dari izin melihat daftarnya:
|
|   panel saldo   petty_cash.view_balance -- pemohon tidak boleh melihat isi
|                 kas kecil cabangnya
|   terima uang   tanpa izin sama sekali, hanya dokumen milik sendiri; server
|                 yang memutuskannya lewat row.can.receive
|
| Tombol-tombolnya TIDAK diputuskan di layar ini. Setiap baris membawa objek
| `can` dari server, dan layar hanya menampilkan apa yang sudah diizinkan di
| sana. Layar yang memutuskan sendiri akan selalu menjawab berbeda dari server
| pada keadaan pinggir, dan yang terlihat pengguna adalah tombol yang ada
| tetapi menolak saat ditekan.
|--------------------------------------------------------------------------
*/

interface Kemampuan {
  update: boolean
  delete: boolean
  submit: boolean
  receive: boolean
  cancel: boolean
  approve: boolean

  /*
  | Pintunya sendiri, bukan menumpang approve. Syaratnya sama hari ini;
  | namanya yang harus berdiri sendiri -- lihat keterangan di baris().
  */
  reject: boolean

  /* Pilihan ketiga di meja approver: kembalikan untuk direvisi. */
  return: boolean
}

interface PettyCashRow {
  public_id: string
  petty_cash_number: string
  date: string | null
  subject: string
  branch: string | null
  branch_id: number
  department: string | null
  total_amount: number
  claim_count: number

  /*
  | Jumlah bukti pengeluaran pada CLAIM-CLAIMNYA, bukan pada dokumen ini.
  | Penentu perlu-tidaknya dialog pilihan saat mencetak. Lihat index() di
  | PettyCashController.
  */
  claim_attachment_count: number
  status: string
  requester: string | null

  /*
  | Berapa kali dokumennya pernah dikembalikan untuk direvisi.
  |
  | Ada di barisnya, bukan hanya di detailnya: yang paling perlu tahu adalah
  | approver berikutnya, dan ia membaca daftarnya sebelum membuka apa pun.
  */
  revision_count: number

  /* Terisi hanya bila formulirnya diwakilkan orang lain. */
  prepared_by: string | null
  received_at: string | null
  can: Kemampuan

  /*
  | Kenapa tombol Terima Uang belum ada: vouchernya belum terbit.
  |
  | Hanya true bagi pemohon claim-nya atau perwakilannya, jadi layar tidak
  | perlu memeriksa siapa yang sedang melihat -- server sudah menjawabnya.
  | Dipakai menukar lencana "Uang siap diambil" dengan "Menunggu voucher",
  | bukan untuk memutuskan tombolnya.
  */
  receive_waiting_voucher: boolean
}

interface EligibleClaim {
  id: number
  claim_number: string
  date: string | null
  subject: string
  department: string | null
  requester: string | null
  amount: number
}

interface RincianItem {
  id: number
  date: string | null
  description: string | null
  amount: number
  category: string | null
}

interface ClaimDiFormulir extends EligibleClaim {
  claim_id: number
  claim_amount_now: number
  status: string
  items: RincianItem[]

  /*
  | Sudah dilepas dari formulir ini -- yang berarti claim-nya BEBAS, bukan
  | mati. Terisi pada dokumen yang ditolak atau dibatalkan.
  */
  released: boolean
}

/*
| Bentuk utuh dokumennya, bukan Record<string, unknown>.
|
| Yang kedua memaksa setiap pembacaan di template memakai "as", dan "as"
| tidak memeriksa apa pun -- salah ketik nama kolom lolos sampai layarnya
| menampilkan kosong tanpa ada yang tahu sebabnya.
*/
interface DetailPettyCash extends PettyCashRow {
  notes: string | null
  receipt_notes: string | null
  cancellation_notes: string | null
  rejection_notes: string | null
  submitted_at: string | null
  final_approved_at: string | null
  cancelled_at: string | null
  received_by: string | null
  claims: ClaimDiFormulir[]
  approvals: BarisApproval[]

  /* Seluruh putaran revisi, terlama lebih dulu. */
  revisions: RevisionEntry[]

  /* Putaran yang belum ditutup; null bila dokumennya tidak sedang direvisi. */
  revision_open: RevisionEntry | null
  ceiling: {
    ceiling_amount: number
    claim_threshold: number
    balance: number
  } | null
}

interface BarisApproval {
  step_order: number
  label: string | null
  approver_name: string | null
  approval_mode: string
  status: string
  approved_at: string | null
  rejected_at: string | null
  notes: string | null
}

const { t, locale } = useI18n()
const router = useRouter()
const permissionStore = usePermissionStore()
const navigationStore = useNavigationStore()

/*
| Penanda wajib isi, ditempelkan ke teks labelnya. Lihat layar Other Payment: isian
| yang dibungkus AppDateTimePicker tidak meneruskan slot label, jadi hanya
| lewat teks penandanya bisa seragam di seluruh isian.
*/
const labelWajib = (kunci: string): string => `${t(kunci)} *`

const ENDPOINT = '/fund-request/petty-cash'

/* Alamat halamannya, bukan alamat API-nya. */
const LIST_PATH = '/fund_request/petty_cash'

const rows = ref<PettyCashRow[]>([])
const loading = ref(false)

/* Jam penyegaran terakhir. Keterangannya di useRefreshStamp. */
const {
  disegarkanPada,
  gagalBeruntun,
  jamSegar,
  tandaiBerhasil,
  tandaiGagal,
} = useRefreshStamp()

/*
| Cabang tempat akun ini boleh MENGAJUKAN petty cash -- bukan cabang yang kas
| kecilnya ia pegang. Sejak pemohon yang mengajukan, keduanya tidak lagi sama
| orangnya.
*/
const cabangBisaBuat = ref<number[]>([])

/*
 * Nama cabang diambil dari master, bukan dari baris daftar: formulir bisa
 * dibuka sebelum ada satu pun formulir di cabang itu, dan pilihan yang
 * berisi angka id bukan pilihan yang bisa dibaca siapa pun.
 */
const branchNames = ref<Record<number, string>>({})

/*
| Cakupan izin petty_cash.view, datang dari meta jawaban daftar. Penentu
| tampil tidaknya saringan cabang dan department -- lihat adaFilterCabang
| di bawah.
|
| Dideklarasikan di sini, bukan di sebelah kedua computed itu: fetchRows()
| yang mengisinya berada lebih atas, dan memakai sesuatu sebelum ia
| didefinisikan hanya berfungsi karena kebetulan urutan jalannya.
*/
const cakupanLihat = ref<string>('NONE')

const filter = reactive({
  search: '',
  status: null as string | null,
  branch: null as number | null,
  department: null as number | null,
  dateFrom: '' as string,
  dateTo: '' as string,

  /*
  | "Hanya yang menunggu approval saya."
  |
  | Disaring di server, bukan di sini: daftar ini berhalaman, dan saringan
  | yang bekerja pada halaman yang sudah terambil hanya menyaring 25 baris
  | yang kebetulan sedang terlihat.
  */
  onlyMyApproval: false,

  /*
  | "Hanya yang menunggu saya mengambil uangnya."
  |
  | Dipakai pemohon dan perwakilannya. Syaratnya dijawab server -- sama
  | persis dengan can.receive -- supaya barisnya tidak pernah muncul tanpa
  | tombolnya.
  */
  onlyMyReceipt: false,

  /*
  | "Belum dijadikan Other Payment."
  |
  | Dipakai PIC yang menerbitkan vouchernya: dari daftar petty cash, mana
  | saja yang masih menunggu dibuatkan.
  */
  onlyWithoutOtherPayment: false,
})

/*
| Wewenang akun ini pada modul ini, dijawab server bersama daftarnya.
|
| is_approver menentukan muncul-tidaknya saringan di atas. Bagi yang tidak
| pernah menyetujui apa pun di sini -- pemohon, Finance, GA -- saringan itu
| hanya tombol yang selalu mengosongkan daftar, dan yang menyalakannya akan
| mengira datanya hilang.
*/
const abilities = reactive({
  is_approver: false,
  is_money_receiver: false,
  can_create_other_payment: false,
})

/*
| Cabang yang plafonnya sudah hidup, dikirim server bersama daftarnya.
|
| Dipakai menjelaskan kenapa tombol "Buat" tidak ada. Tanpa ini layarnya
| hanya bisa bilang "Anda bukan pemegang", yang benar tapi tidak menolong --
| yang dicari orang berikutnya selalu "lalu cabang mana yang sudah bisa".
*/
const ceilingBranches = ref<string[]>([])

/*
| Halaman dipisahkan dari saringan: mengubah saringan harus mengembalikan
| daftar ke halaman pertama, sedangkan berpindah halaman tidak boleh
| menyentuh saringannya.
*/
const currentPage = ref(1)
const rowPerPage = ref(25)
const totalData = ref(0)
const totalPage = ref(1)

const paginationData = computed(() => {
  const pertama = totalData.value === 0
    ? 0
    : ((currentPage.value - 1) * rowPerPage.value) + 1

  const terakhir = Math.min(currentPage.value * rowPerPage.value, totalData.value)

  return `${pertama}-${terakhir} of ${totalData.value}`
})

const canView = computed(() => permissionStore.can('petty_cash.view'))

const punyaIzinBuat = computed(() => permissionStore.can('petty_cash.create'))

const canCreate = computed(
  () => punyaIzinBuat.value && cabangBisaBuat.value.length > 0,
)

const canExport = computed(() => permissionStore.can('petty_cash.export'))

/*
| Panel saldo: izinnya tersendiri.
|
| Pemohon memegang petty_cash.create dan petty_cash.view, dan tidak satu pun
| dari keduanya menjawab "boleh melihat isi kas kecil cabang". Server pun
| menolak -- /my-ceilings menjawab daftar kosong tanpa izin ini -- tetapi
| gerbangnya tetap dipasang di sini juga, supaya panelnya tidak sempat
| memasang dirinya dan bertanya lebih dulu.
*/
const bolehLihatSaldo = computed(() => permissionStore.can('petty_cash.view_balance'))

/*
| BELUM ADA JAWABANNYA SAMPAI DAFTARNYA SELESAI DIMUAT.
|
| cabangBisaBuat dan ceilingBranches sama-sama datang dari jawaban daftar.
| Sebelum jawaban itu tiba keduanya kosong -- dan kosong terbaca persis sama
| dengan "tidak memegang kas kecil mana pun". Akibatnya peringatan "belum
| bisa membuat formulir" sempat tampil pada SETIAP pemuatan halaman,
| termasuk bagi pemegang kas kecil yang sebenarnya bisa, lalu hilang sendiri
| sesaat kemudian. Yang membacanya tidak punya cara tahu mana yang benar.
|
| Ditandai penanda tersendiri, BUKAN dengan loading: pada saat halaman baru
| digambar, pengambilannya belum berjalan sehingga loading masih false --
| dan justru di celah itulah peringatannya berkedip.
|
| Penanda ini sekali hidup dan tidak pernah mati lagi: menyaring ulang atau
| berpindah halaman memang memuat ulang daftarnya, tetapi jawaban tentang
| plafon sudah ada di tangan dan tidak perlu disembunyikan lagi.
*/
/*
| Panel saldo, dipegang supaya bisa dimuat ulang.
|
| Saldo kas kecil berubah di LUAR daftar ini: pencairan memotongnya, top up
| yang disetujui menambahnya. Panelnya sendiri hanya membaca sekali saat
| dipasang, jadi tanpa pemanggilan ulang yang tertinggal di layar adalah
| angka sebelum uangnya bergerak -- dan itu dibaca orang yang sedang
| memutuskan apakah masih ada uang untuk dibayarkan.
*/
const panelSaldo = ref<InstanceType<typeof PettyCashBalancePanel> | null>(null)

/*
| Dipanggil sesudah aksi, bukan di dalam fetchRows(): fetchRows juga berjalan
| saat menyaring dan berpindah halaman, dan saldo tidak berubah karena kedua
| hal itu. Memuat ulang panel di sana hanya menambah satu permintaan ke
| server pada setiap ketikan saringan.
*/
const segarkanSaldo = async (): Promise<void> => {
  await panelSaldo.value?.muat()
}

const daftarPernahDimuat = ref(false)

/*
| Dua sebab yang berbeda, dan jalan keluarnya pun berbeda: yang satu diurus
| di Role Permission, yang satu di master plafon. Digabung jadi satu pesan
| akan mengirim orang ke tempat yang salah.
*/
const sebabTidakBisaBuat = computed<'izin' | 'plafon' | null>(() => {
  if (!daftarPernahDimuat.value)
    return null

  if (canCreate.value)
    return null

  return punyaIzinBuat.value ? 'plafon' : 'izin'
})

const STATUS_LIST = [
  'DRAFT',
  'IN PROGRESS',
  'NEED REVISION',
  'APPROVED',
  'RECEIVED',
  'REJECTED',
  'CANCELLED',
]

const statusOptions = computed(() =>
  STATUS_LIST.map(s => ({ value: s, title: t(`pettyCash.status.${s}`) })),
)

const rupiah = (nilai: number | null | undefined): string =>
  new Intl.NumberFormat(LOCALE_ANGKA, { maximumFractionDigits: 0 }).format(Number(nilai ?? 0))

const tanggal = (nilai: string | null): string => {
  if (!nilai)
    return '-'

  return new Date(nilai).toLocaleDateString('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
  })
}

const tanggalJam = (nilai: string | null): string => {
  if (!nilai)
    return '-'

  return new Date(nilai).toLocaleString('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
}

/*
| Warna status: Petty Cash dan claim di dalamnya memakai SATU peta,
| documentStatusColor(). Dahulu masing-masing punya peta sendiri dan
| keduanya tidak sepakat -- "Disetujui" biru di kepala dialog, hijau di
| tabel claim di bawahnya. Lihat utils/documentStatus.ts.
*/
const warnaStatus = documentStatusColor
const warnaStatusClaim = documentStatusColor

/*
| Label status claim yang tertaut.
|
| Sengaja menunjuk ke claim.status.*, bukan pettyCash.status.*: yang
| ditampilkan memang dokumen Claim, dan hanya daftar itu yang punya
| PAID. Kalau diambil dari pettyCash, PAID jatuh ke teks mentah.
*/
const labelStatusClaim = (status: string | null | undefined): string => {
  const peta: Record<string, string> = {
    'DRAFT': t('claim.status.draft'),
    'IN PROGRESS': t('claim.status.inProgress'),
    'APPROVED': t('claim.status.approved'),
    'REJECTED': t('claim.status.rejected'),
    'NEED REVISION': t('claim.status.needRevision'),
    'CANCELLED': t('claim.status.cancelled'),
    'RECEIVED': t('claim.status.received'),
    'PAID': t('claim.status.paid'),
  }

  return peta[String(status || '').trim().toUpperCase()] ?? (status || '-')
}

const labelStatus = (status: string): string => {
  const kunci = `pettyCash.status.${status}`
  const hasil = t(kunci)

  return hasil === kunci ? status : hasil
}

/*
|--------------------------------------------------------------------------
| Penyegaran yang tidak mengumumkan dirinya
|--------------------------------------------------------------------------
| `diam` mematikan PENGUMUMANNYA saja, bukan pengambilan datanya: permintaan
| tetap berangkat dan rows tetap diganti jawaban server yang baru. Yang tidak
| muncul hanya bilah biru di atas tabel.
|
| Dipakai pada dua keadaan, keduanya dengan alasan yang sama -- yang di depan
| layar tidak sedang menunggu daftarnya:
|
|   1. Penyegaran otomatis tiap 30 detik. Tidak ada yang memintanya, jadi
|      tidak ada yang perlu diberi tahu bahwa ia sedang berjalan.
|   2. Sesudah sebuah tindakan. Toast-nya sudah mengabarkan hasilnya, dan
|      bilah pemuatan sesudah itu hanya mengulang kabar yang sama dengan cara
|      yang lebih mengganggu.
|
| Yang TETAP BERSUARA adalah kegagalan. Penyegaran senyap yang gagal
| meninggalkan angka lama di layar tanpa satu pun tanda -- itu lebih buruk
| daripada berkedip. Toast galatnya tetap dilempar, tetapi hanya pada
| kegagalan PERTAMA dari satu rentetan, supaya jaringan yang putus tidak
| melemparkan toast tiap setengah menit. Sesudah itu yang berbicara adalah
| jam "diperbarui" di kepala tabel, yang berhenti maju.
|
| Pemuatan yang DIMINTA orang -- membuka halaman, mengubah saringan, pindah
| halaman -- tetap memasang bilahnya. Di situ orangnya memang menunggu, dan
| menunggu tanpa tanda apa pun terbaca seperti layar yang menggantung.
|--------------------------------------------------------------------------
*/
/* Keterangan yang menyertai daftar, di luar baris-barisnya. */
interface MetaDaftar {
  scope?: string
  create_branch_ids?: number[]
  ceiling_branches?: string[]
  abilities?: {
    is_approver?: boolean
    is_money_receiver?: boolean
    can_create_other_payment?: boolean
  }
}

/*
| Saringan yang sedang aktif, dirangkai jadi parameter permintaan.
|
| Dipisahkan dari fetchRows() bukan sekadar demi kerapian: tujuh nilai
| bakunya menumpuk di dalam satu fungsi yang sudah mengurus permintaan,
| penguraian halaman, penanganan galat, dan penyenyapan sekaligus.
*/
const penyaringDaftar = (): Record<string, unknown> => ({
  search: filter.search || undefined,
  status: filter.status || undefined,
  branch: filter.branch || undefined,
  department: filter.department || undefined,
  date_from: filter.dateFrom || undefined,
  date_to: filter.dateTo || undefined,
  waiting_my_approval: filter.onlyMyApproval ? 1 : undefined,
  waiting_my_receipt: filter.onlyMyReceipt ? 1 : undefined,
  without_other_payment: filter.onlyWithoutOtherPayment ? 1 : undefined,
})

/*
| Penyaring DITAMBAH halamannya. Dipisah dari penyaringDaftar() supaya
| export memakai penyaring yang sama tanpa ikut membawa nomor halaman --
| berkasnya memuat seluruh baris yang lolos, bukan satu halaman saja.
*/
const paramDaftar = (): Record<string, unknown> => ({
  ...penyaringDaftar(),
  page: currentPage.value,
  per_page: rowPerPage.value,
})

/*
|--------------------------------------------------------------------------
| Export Excel
|--------------------------------------------------------------------------
| Penyaring yang dikirim SAMA PERSIS dengan yang sedang dipakai daftarnya --
| penyaringDaftar() itu juga, bukan salinannya. Halamannya sengaja tidak
| ikut: berkasnya memuat seluruh baris yang lolos penyaring, bukan satu
| halaman saja.
|--------------------------------------------------------------------------
*/
const sedangExport = ref(false)

const exportExcel = async (): Promise<void> => {
  if (sedangExport.value)
    return

  sedangExport.value = true

  try {
    showLoadingAlert(
      t('pettyCash.list.export.loading'),
      t('common.alert.pleaseWait'),
    )

    const response = await axios.get('/fund-request/petty-cash/export-excel', {
      params: {
        lang: locale.value === 'en' ? 'en' : 'id',
        ...penyaringDaftar(),
      },
      responseType: 'blob',
    })

    /*
    | Nama berkas diambil dari header Content-Disposition supaya mengikuti
    | penamaan server, termasuk cap waktunya.
    */
    const disposition = String(response.headers?.['content-disposition'] ?? '')
    const cocok = disposition.match(/filename="?([^";]+)"?/i)

    const namaBerkas = cocok?.[1]
      ? decodeURIComponent(cocok[1].trim())
      : 'Petty_Cash.xlsx'

    const urlBlob = window.URL.createObjectURL(new Blob([response.data]))
    const tautan = document.createElement('a')

    tautan.href = urlBlob
    tautan.setAttribute('download', namaBerkas)
    document.body.appendChild(tautan)
    tautan.click()
    tautan.remove()

    window.URL.revokeObjectURL(urlBlob)

    closeAlert()

    showSuccessToast({
      title: t('common.alert.success'),
      text: t('pettyCash.list.export.success'),
    })
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: t('pettyCash.list.export.failed'),
    })
  }
  finally {
    sedangExport.value = false
  }
}

/* Sama alasannya dengan paramDaftar(): nilai bakunya yang menumpuk. */
const bacaMeta = (meta?: MetaDaftar): void => {
  cabangBisaBuat.value = meta?.create_branch_ids ?? []
  cakupanLihat.value = String(meta?.scope ?? 'NONE')
  ceilingBranches.value = meta?.ceiling_branches ?? []
  abilities.is_approver = meta?.abilities?.is_approver === true
  abilities.is_money_receiver = meta?.abilities?.is_money_receiver === true
  abilities.can_create_other_payment = meta?.abilities?.can_create_other_payment === true
}

/*
| Nomor urut permintaan daftar.
|
| Penyaring yang berubah berturut-turut -- terutama kolom cari yang menyaring
| sambil diketik -- melahirkan beberapa permintaan sekaligus, dan yang
| berangkat lebih dulu tidak selalu tiba lebih dulu. Tanpa nomor ini, jawaban
| atas kata kunci lama bisa menimpa jawaban atas kata kunci yang baru, dan
| tabelnya menampilkan hasil yang tidak cocok dengan isi kolom carinya.
*/
let nomorPermintaanDaftar = 0

const fetchRows = async (opsi: OpsiMuat = {}): Promise<void> => {
  const diam = opsi.diam === true

  const nomorPermintaan = ++nomorPermintaanDaftar

  if (!diam)
    loading.value = true

  try {
    const response = await axios.get(ENDPOINT, {
      headers: { Accept: 'application/json' },
      params: paramDaftar(),
    })

    /* Hanya jawaban permintaan TERAKHIR yang boleh dipakai. */
    if (nomorPermintaan !== nomorPermintaanDaftar)
      return

    const halaman = response.data?.data ?? {}

    rows.value = halaman.data ?? []
    totalData.value = Number(halaman.total ?? 0)
    totalPage.value = Number(halaman.last_page ?? 1)

    bacaMeta(response.data?.meta)

    /* Jawaban server sudah masuk -- barulah jamnya boleh maju. */
    tandaiBerhasil()
  }
  catch (error: unknown) {
    if (nomorPermintaan !== nomorPermintaanDaftar)
      return

    if (tandaiGagal(diam)) {
      showErrorToast({
        title: t('common.alert.error'),
        text: getApiErrorMessage(error, t('pettyCash.list.loadFailed')),
      })
    }
  }
  finally {
    if (nomorPermintaan === nomorPermintaanDaftar && !diam)
      loading.value = false

    /*
     * Ditandai di finally, bukan di jalur berhasil: permintaan yang GAGAL
     * pun sudah menjawab pertanyaannya sejauh yang bisa dijawab. Kalau
     * hanya ditandai saat berhasil, kegagalan jaringan menyembunyikan
     * peringatannya selamanya -- dan halaman yang diam tanpa sebab lebih
     * membingungkan daripada peringatan yang keliru.
     */
    daftarPernahDimuat.value = true
  }
}

/*
|--------------------------------------------------------------------------
| Satu baris diganti, bukan seluruh daftar dimuat ulang
|--------------------------------------------------------------------------
| Dahulu setiap tindakan diikuti fetchRows(). Yang terlihat pengguna adalah
| seluruh tabel digambar ulang: bilah pemuatan muncul, baris-barisnya
| berkedip, dan gulungan halaman kembali ke tempat lain. Bagi yang menyetujui
| satu dokumen itu tidak terasa; bagi yang menyetujui sepuluh berturut-turut,
| tabelnya berganti tepat ketika tangannya sudah bergerak ke baris berikutnya.
|
| Server mengirimkan baris yang sudah diperbarui bersama jawaban tindakannya
| (lihat barisTerbaru() di PettyCashController), dan yang diganti di sini
| hanya baris itu. Bentuknya sama persis dengan baris dari daftar -- memang
| dibuat oleh kueri yang sama -- jadi tidak ada kolom yang diam-diam hilang.
|
| Yang TIDAK ikut diperbarui: jumlah total dan susunan halaman. Keduanya
| memang tidak berubah oleh menyetujui -- dokumennya tetap ada, hanya
| statusnya yang berganti. Satu pengecualian: ketika saringan "hanya yang
| menunggu approval saya" menyala, baris yang baru disetujui sebenarnya sudah
| tidak termasuk lagi. Ia sengaja DIBIARKAN TAMPIL sampai penyegaran
| berikutnya: barisnya berubah menjadi "Disetujui" tanpa tombol, dan itu
| tanda selesai yang dicari orang sesudah menekan tombolnya -- jauh lebih
| menenangkan daripada baris yang lenyap seketika.
|--------------------------------------------------------------------------
*/
const perbaruiBaris = (baru: unknown): boolean => {
  const baris = baru as PettyCashRow | null

  if (!baris?.petty_cash_number)
    return false

  /*
  | Dicari lewat NOMORNYA. public_id tidak bisa dipakai membandingkan dua
  | jawaban: ia hasil enkripsi ber-IV acak, sehingga dokumen yang sama
  | menghasilkan teks berbeda setiap kali dikirim.
  */
  const posisi = rows.value.findIndex(
    r => r.petty_cash_number === baris.petty_cash_number,
  )

  if (posisi === -1)
    return false

  rows.value.splice(posisi, 1, baris)

  return true
}

/*
| Setiap perubahan saringan mengembalikan daftar ke halaman pertama. Tanpa
| ini, menyaring sewaktu berada di halaman 3 bisa menghasilkan daftar kosong
| yang terbaca seperti "tidak ada datanya", padahal datanya ada di halaman 1.
*/
const terapkanFilter = async (): Promise<void> => {
  currentPage.value = 1
  await fetchRows()
}

/*
| Kolom cari menyaring sambil diketik, ditunda 400 md supaya tidak menembakkan
| satu permintaan per ketukan huruf. Dulu ia hanya menyaring saat Enter
| ditekan, sementara kelima kolom penyaring di sebelahnya menyaring seketika --
| jadi yang mengetik kata kunci lalu melihat tabelnya tidak berubah wajar
| menyimpulkan penyaringnya rusak.
|
| terapkanSegera dipasang di Enter dan tombol silang: keduanya pernyataan
| tegas, jadi penundaannya dibatalkan dan permintaannya berangkat sekarang.
*/
const { terapkanSegera: cariSekarang } = useDebouncedSearch(
  () => filter.search,
  terapkanFilter,
)

const resetFilters = async (): Promise<void> => {
  filter.search = ''
  filter.status = null
  filter.branch = null
  filter.department = null
  filter.dateFrom = ''
  filter.dateTo = ''
  filter.onlyMyApproval = false
  filter.onlyMyReceipt = false
  filter.onlyWithoutOtherPayment = false

  await terapkanFilter()
}

const fetchBranchNames = async (): Promise<void> => {
  try {
    const response = await axios.get('/master/cabang/dropdown-select', {
      headers: { Accept: 'application/json' },
    })

    const peta: Record<number, string> = {}

    for (const x of (response.data?.data ?? []) as Record<string, unknown>[])
      peta[Number(x.id)] = String(x.nama_cabang ?? x.nama ?? x.title ?? x.id)

    branchNames.value = peta
  }
  catch {
    branchNames.value = {}
  }
}

/*
| Saringan cabang memakai seluruh cabang yang dikenal, bukan hanya cabang
| pegangan sendiri: orang yang melihat daftar lintas cabang (HO) perlu bisa
| mempersempitnya, dan yang hanya melihat satu cabang tidak dirugikan oleh
| pilihan yang hasilnya kosong.
*/
const branchFilterOptions = computed(() =>
  Object.entries(branchNames.value)
    .map(([id, nama]) => ({ value: Number(id), title: nama }))
    .sort((a, b) => a.title.localeCompare(b.title)),
)

/*
|--------------------------------------------------------------------------
| Saringan yang tampil mengikuti cakupan izin petty_cash.view
|--------------------------------------------------------------------------
| Isian saringan hanya berguna bila cakupannya memang memuat lebih dari satu
| nilai pada dimensi itu. Menyaring cabang pada akun yang cakupannya hanya
| satu cabang bukan sekadar mubazir -- ia memberi kesan ada data lain di
| balik isian itu, lalu memulangkan daftar kosong yang terbaca seperti
| kerusakan.
|
|   OWN_DATA        dokumen sendiri saja     -> tanpa keduanya
|   OWN_CABANG      satu cabang, satu dept   -> tanpa keduanya
|   OWN_DEPARTMENT  satu dept, SEMUA cabang  -> cabang saja
|   ALL             seluruhnya               -> keduanya
|
| Ini PENAMPILAN, bukan penjagaan. Yang menjaga adalah cakupan di server;
| mengirim department secara paksa dari luar layar tetap hanya mempersempit
| apa yang sudah boleh dilihat.
|--------------------------------------------------------------------------
*/
const adaFilterCabang = computed(() => cakupanLihat.value === 'OWN_DEPARTMENT'
  || cakupanLihat.value === 'ALL')

const adaFilterDepartment = computed(() => cakupanLihat.value === 'ALL')

const departmentOptions = ref<{ value: number; title: string }[]>([])

/*
| Hanya diambil bila isiannya memang akan tampil. Akun bercakupan sempit
| tidak perlu membayar satu permintaan untuk daftar yang tidak ia lihat.
*/
const fetchDepartments = async (): Promise<void> => {
  if (!adaFilterDepartment.value || departmentOptions.value.length > 0)
    return

  try {
    const response = await axios.get('/master/department/dropdown-select', {
      headers: { Accept: 'application/json' },
    })

    departmentOptions.value = ((response.data?.data ?? []) as Record<string, unknown>[])
      .map(x => ({
        value: Number(x.id),
        title: String(x.nama ?? x.title ?? x.id),
      }))
      .sort((a, b) => a.title.localeCompare(b.title))
  }
  catch {
    departmentOptions.value = []
  }
}

/*
| Cakupannya baru diketahui sesudah daftar pertama tiba, jadi pengambilan
| daftar department menunggu angka itu -- bukan dipasang di onMounted, saat
| jawabannya belum ada.
*/
watch(adaFilterDepartment, (tampil: boolean) => {
  if (tampil)
    fetchDepartments()
})

/*
| Pilihan cabang pegangan sendiri sudah TIDAK dibentuk di sini.
|
| Dahulu ia mengisi kolom Cabang pada modal formulir. Formulirnya kini
| halaman tersendiri dan bertanya langsung ke /my-ceilings -- yang sekaligus
| membawa saldo dan ambang nominal tiap cabang, dua hal yang daftar ini
| tidak punya. cabangBisaBuat di layar ini tinggal dipakai menjawab satu
| pertanyaan: boleh tidaknya tombol Buat muncul.
*/

/*
|--------------------------------------------------------------------------
| Formulir
|--------------------------------------------------------------------------
| Buat dan Ubah TIDAK lagi di halaman ini.
|
| Keduanya dahulu sebuah modal, dan isinya sebuah tabel pilihan yang bisa
| berisi puluhan claim. Di dalam modal tabel itu menggulung di dalam kotak
| yang tingginya terbatas: kolom Perihal -- satu-satunya yang menjelaskan
| untuk apa uangnya keluar -- terpotong, dan tombol Simpan berada di balik
| gulungan yang berbeda dari daftar claimnya.
|
| Sekarang keduanya halaman tersendiri yang memakai PettyCashForm. Yang
| tertinggal di sini hanya perpindahannya.
|--------------------------------------------------------------------------
*/
const bukaBuat = (): void => {
  router.push(`${LIST_PATH}/create`)
}

const bukaUbah = (row: PettyCashRow): void => {
  router.push(`${LIST_PATH}/edit?id=${encodeURIComponent(row.public_id)}`)
}

/*
|--------------------------------------------------------------------------
| Detail
|--------------------------------------------------------------------------
*/
const detailDialog = ref(false)
const detailLoading = ref(false)
const detail = ref<DetailPettyCash | null>(null)

const rincianDibuka = ref<number[]>([])

const rincianTerbuka = (claimId: number): boolean =>
  rincianDibuka.value.includes(claimId)

const alihkanRincian = (c: ClaimDiFormulir): void => {
  /* Claim tanpa item tidak punya apa pun untuk dibentangkan. */
  if (!c.items?.length)
    return

  rincianDibuka.value = rincianTerbuka(c.claim_id)
    ? rincianDibuka.value.filter(satu => satu !== c.claim_id)
    : [...rincianDibuka.value, c.claim_id]
}

const openDetail = async (row: PettyCashRow): Promise<void> => {
  detail.value = null
  detailDialog.value = true
  detailLoading.value = true

  /*
  | Bentangan dokumen sebelumnya ditutup. Id claim dari dokumen lain tidak
  | berarti apa-apa di sini, dan yang tertinggal adalah baris yang
  | terbentang tanpa ada yang membukanya.
  */
  rincianDibuka.value = []

  try {
    const response = await axios.get(`${ENDPOINT}/${row.public_id}`, {
      headers: { Accept: 'application/json' },
    })

    detail.value = (response.data?.data as DetailPettyCash) ?? null
  }
  catch (error: unknown) {
    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('pettyCash.detail.loadFailed')),
    })
  }
  finally {
    detailLoading.value = false
  }
}

const detailClaims = computed<ClaimDiFormulir[]>(
  () => detail.value?.claims ?? [],
)

const detailApprovals = computed<BarisApproval[]>(
  () => detail.value?.approvals ?? [],
)

const claimSudahDilepas = computed(
  (): boolean => detailClaims.value.some(c => c.released),
)

const adaSelisihNominal = computed<boolean>(
  () => detailClaims.value.some(c => Number(c.amount) !== Number(c.claim_amount_now)),
)

/*
| Hanya claim yang PUNYA item yang dihitung. Tombol "Buka semua" yang
| mengaku membuka sesuatu lalu tidak mengubah apa pun membuat orang mengira
| layarnya rusak.
*/
const claimBerincian = computed<ClaimDiFormulir[]>(
  () => detailClaims.value.filter(c => (c.items?.length ?? 0) > 0),
)

const semuaRincianTerbuka = computed<boolean>(
  () => claimBerincian.value.length > 0
    && claimBerincian.value.every(c => rincianTerbuka(c.claim_id)),
)

const alihkanSemuaRincian = (): void => {
  rincianDibuka.value = semuaRincianTerbuka.value
    ? []
    : claimBerincian.value.map(c => c.claim_id)
}

/*
| Perjalanan dokumen ditulis dari peristiwa yang BENAR-BENAR terjadi, bukan
| sebagai empat langkah tetap yang sebagiannya diredupkan.
|
| Langkah tetap akan berbohong pada dokumen yang dibatalkan atau ditolak: ia
| memperlihatkan "Uang diterima" sebagai sesuatu yang masih akan datang,
| padahal dokumennya sudah tertutup dan langkah itu tidak akan pernah ada.
*/
interface Tonggak {
  label: string
  at: string
  by: string | null
  icon: string
}

const detailTimeline = computed<Tonggak[]>(() => {
  const d = detail.value

  if (!d)
    return []

  const daftar: Tonggak[] = []

  if (d.submitted_at) {
    daftar.push({
      label: t('pettyCash.detail.submittedAt'),
      at: d.submitted_at,
      by: null,
      icon: 'tabler-send',
    })
  }

  if (d.final_approved_at) {
    daftar.push({
      label: t('pettyCash.detail.approvedAt'),
      at: d.final_approved_at,
      by: null,
      icon: 'tabler-circle-check',
    })
  }

  if (d.received_at) {
    daftar.push({
      label: t('pettyCash.detail.receivedAt'),
      at: d.received_at,
      by: d.received_by,
      icon: 'tabler-cash-banknote',
    })
  }

  if (d.cancelled_at) {
    daftar.push({
      label: t('pettyCash.detail.cancelledAt'),
      at: d.cancelled_at,
      by: null,
      icon: 'tabler-ban',
    })
  }

  return daftar
})

/*
| Warna kepala dialog. Diambil dari status dokumennya, bukan dipatok primary:
| dokumen yang ditolak dan dokumen yang uangnya sudah diterima tidak boleh
| menyambut pembacanya dengan warna yang sama.
*/
const detailAccent = computed<string>(
  () => warnaStatus(String(detail.value?.status ?? '')),
)

/*
| Ikon titik pada garis waktu approval, sepasang dengan approvalStatusColor().
| Petanya sama persis dengan daftar FPU -- status yang sama harus berikon
| sama di mana pun ia muncul.
*/
const ikonStatusApproval = (status?: string | null): string => {
  const peta: Record<string, string> = {
    'PENDING': 'tabler-dots',
    'WAITING': 'tabler-clock',
    'WAITING APPROVAL': 'tabler-clock',
    'APPROVED': 'tabler-check',
    'REJECTED': 'tabler-x',
    'CANCELLED': 'tabler-ban',
    'SKIPPED': 'tabler-arrow-forward',
  }

  return peta[String(status ?? '').trim().toUpperCase()] ?? 'tabler-point'
}

/** Waktu keputusan approval, mana pun yang terisi. */
const waktuApproval = (a: BarisApproval): string | null =>
  a.approved_at || a.rejected_at || null

/*
| Catatan-catatan dokumennya, ditulis sebagai daftar supaya yang kosong
| hilang sendiri. Empat blok ber-v-if di template akan menyisakan jarak
| kosong pada dokumen yang catatannya memang tidak ada.
*/
const detailCatatan = computed<{ label: string; text: string }[]>(() => {
  const d = detail.value

  if (!d)
    return []

  return ([
    ['pettyCash.detail.notes', d.notes],
    ['pettyCash.detail.receiptNotes', d.receipt_notes],
    ['pettyCash.detail.cancellationNotes', d.cancellation_notes],
    ['pettyCash.detail.rejectionNotes', d.rejection_notes],
  ] as [string, string | null][])
    .filter(([, isi]) => String(isi ?? '').trim() !== '')
    .map(([kunci, isi]) => ({ label: t(kunci), text: String(isi) }))
})

/*
|--------------------------------------------------------------------------
| Aksi berkeputusan
|--------------------------------------------------------------------------
| Satu dialog untuk empat aksi yang bentuknya sama: satu catatan, satu
| tombol. Empat dialog terpisah hanya akan menjadi empat tempat yang harus
| diperbaiki bersama setiap kali salah satunya berubah.
|--------------------------------------------------------------------------
*/
const aksiDialog = ref(false)
const aksiLoading = ref(false)
const aksiCatatan = ref('')

const aksiAktif = ref<{
  row: PettyCashRow
  jenis: 'approve' | 'reject' | 'receive' | 'cancel'
} | null>(null)

const aksiWajibCatatan = computed(
  () => aksiAktif.value?.jenis === 'reject' || aksiAktif.value?.jenis === 'cancel',
)

const aksiValid = computed(
  () => !aksiWajibCatatan.value || aksiCatatan.value.trim().length >= 3,
)

const aksiJudul = computed(() => {
  const peta: Record<string, string> = {
    approve: 'pettyCash.action.approveTitle',
    reject: 'pettyCash.action.rejectTitle',
    receive: 'pettyCash.action.receiveTitle',
    cancel: 'pettyCash.action.cancelTitle',
  }

  return aksiAktif.value ? t(peta[aksiAktif.value.jenis]) : ''
})

const bukaAksi = async (
  row: PettyCashRow,
  jenis: 'approve' | 'reject' | 'receive' | 'cancel',
): Promise<void> => {
  /*
  | Membuka dialognya tidak ditanyai apa-apa.
  |
  | Pertanyaannya ada di tombol yang MENGERJAKAN -- lihat jalankanAksi().
  | Bertanya di sini berarti bertanya sebelum orangnya selesai memutuskan:
  | sesudah menjawab Ya ia masih harus mengetik catatan dan menekan satu
  | tombol lagi, dan tombol itulah yang benar-benar mengubah dokumennya.
  */
  aksiAktif.value = { row, jenis }
  aksiCatatan.value = ''
  aksiDialog.value = true
}

const jalankanAksi = async (): Promise<void> => {
  if (!aksiAktif.value || !aksiValid.value)
    return

  /*
  | Dibaca SEKALI, sebelum dialog pertanyaannya dibuka.
  |
  | Di antara pertanyaan dan pengerjaannya ada await; membaca aksiAktif lagi
  | sesudahnya berarti mengerjakan apa pun yang ada di sana saat itu, bukan
  | dokumen yang disebut pertanyaannya.
  */
  const { row, jenis } = aksiAktif.value

  const konfirmasi = await showConfirmAlert({
    title: t(`pettyCash.action.${jenis}Confirm.title`),

    /*
    | Nominalnya ikut dikirim untuk semua aksi, walau tidak semua kalimat
    | memakainya. Laravel maupun vue-i18n mengabaikan parameter yang tidak
    | disebut, dan mengirimkannya selalu jauh lebih aman daripada mengingat
    | kalimat mana yang memerlukannya -- yang terlupa akan tampil sebagai
    | "{nominal}" mentah di hadapan orang.
    */
    text: t(`pettyCash.action.${jenis}Confirm.text`, {
      nomor: row.petty_cash_number,
      nominal: rupiah(row.total_amount),
    }),
    confirmButtonText: t(`pettyCash.action.${jenis}Confirm.button`),
    cancelButtonText: t('common.actions.cancel'),
  })

  if (!konfirmasi?.isConfirmed)
    return

  aksiLoading.value = true

  try {
    showLoadingAlert(
      t('common.alert.processing'),
      t('common.alert.pleaseWait'),
    )

    const response = await axios.patch(`${ENDPOINT}/${row.public_id}/${jenis}`, {
      notes: aksiCatatan.value || null,
    })

    closeAlert()

    aksiDialog.value = false
    detailDialog.value = false

    showSuccessToast({
      title: t('common.alert.success'),
      text: getApiSuccessMessage(response, t(`pettyCash.action.success.${jenis}`)),
    })

    /*
     * Hanya barisnya yang diganti. Memuat ulang seluruh daftar dijadikan
     * CADANGAN, untuk keadaan yang memang menuntutnya: barisnya tidak ada
     * di halaman yang sedang terbuka, atau server tidak mengirimkannya.
     */
    if (!perbaruiBaris(response.data?.data?.row))
      await fetchRows({ diam: true })

    /*
     * Saldonya ikut dibaca ulang. Approve, tolak, terima uang, dan batalkan
     * semuanya lewat pintu ini, dan di antaranya ada yang menggerakkan uang
     * seketika -- penerimaan uang memotong kas kecil. Tanpa baris ini panel
     * saldo di atas tetap memperlihatkan angka sebelum uangnya bergerak.
     *
     * Tidak apa-apa dipanggil oleh akun yang panelnya tidak ada: ref-nya
     * kosong, dan pemanggilannya berhenti di situ.
     */
    await segarkanSaldo()

    /* Angka di sidebar ikut turun -- angka basi merusak kepercayaan pada semuanya. */
    await navigationStore.refreshBadges()
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: tenggatHabis(error)
        ? t('common.alert.uncertain')
        : t('common.alert.error'),
      text: getApiErrorMessage(
        error,
        t(`pettyCash.action.failedOn.${aksiAktif.value?.jenis ?? 'approve'}`),
      ),
    })
  }
  finally {
    aksiLoading.value = false
  }
}

const kembaliDialog = ref(false)
const kembaliLoading = ref(false)
const kembaliRow = ref<PettyCashRow | null>(null)

const bukaKembalikan = (row: PettyCashRow): void => {
  kembaliRow.value = row
  kembaliDialog.value = true
}

/*
| Alasannya datang dari dialognya, sudah lolos pemeriksaan panjang minimal di
| sana. Diperiksa lagi di sini bukan karena tidak percaya, melainkan karena
| servernya pun memeriksanya: tiga penjaga yang sama persis, dan yang
| terdalam tetap servernya.
*/
const kembalikanUntukRevisi = async (alasan: string | null): Promise<void> => {
  if (!kembaliRow.value || kembaliLoading.value)
    return

  const row = kembaliRow.value
  const isi = String(alasan ?? '').trim()

  if (isi.length < 3)
    return

  const konfirmasi = await showConfirmAlert({
    title: t('pettyCash.action.returnConfirm.title'),
    text: t('pettyCash.action.returnConfirm.text', { nomor: row.petty_cash_number }),
    confirmButtonText: t('pettyCash.action.returnConfirm.button'),
    cancelButtonText: t('common.actions.cancel'),
  })

  if (!konfirmasi?.isConfirmed)
    return

  kembaliLoading.value = true

  try {
    showLoadingAlert(
      t('common.alert.processing'),
      t('common.alert.pleaseWait'),
    )

    const response = await axios.patch(
      `${ENDPOINT}/${row.public_id}/return-for-revision`,
      { reason: isi },
    )

    closeAlert()

    kembaliDialog.value = false
    detailDialog.value = false

    showSuccessToast({
      title: t('common.alert.success'),
      text: getApiSuccessMessage(response, t('common.revision.successFallback')),
    })

    /* Pilihan ketiga di meja yang sama dengan Setujui dan Tolak. */
    if (!perbaruiBaris(response.data?.data?.row))
      await fetchRows({ diam: true })

    await navigationStore.refreshBadges()
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: tenggatHabis(error)
        ? t('common.alert.uncertain')
        : t('common.alert.error'),
      text: getApiErrorMessage(error, t('common.revision.failedFallback')),
    })
  }
  finally {
    kembaliLoading.value = false
  }
}

const putuskanDariDetail = (jenis: DecisionKind): void => {
  const dokumen = detail.value

  if (!dokumen)
    return

  if (jenis === 'return') {
    bukaKembalikan(dokumen)

    return
  }

  bukaAksi(dokumen, jenis)
}

const submit = async (row: PettyCashRow): Promise<void> => {
  const konfirmasi = await showConfirmAlert({
    title: t('pettyCash.action.submitConfirm.title'),
    text: t('pettyCash.action.submitConfirm.text', { nomor: row.petty_cash_number }),
    confirmButtonText: t('pettyCash.action.submitConfirm.button'),
    cancelButtonText: t('common.actions.cancel'),
  })

  if (!konfirmasi?.isConfirmed)
    return

  try {
    showLoadingAlert(
      t('common.alert.processing'),
      t('common.alert.pleaseWait'),
    )

    const response = await axios.patch(`${ENDPOINT}/${row.public_id}/submit`)

    closeAlert()

    showSuccessToast({
      title: t('common.alert.success'),
      text: getApiSuccessMessage(response, t('pettyCash.action.success.submit')),
    })

    await fetchRows({ diam: true })
    await navigationStore.refreshBadges()
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: tenggatHabis(error)
        ? t('common.alert.uncertain')
        : t('common.alert.error'),
      text: getApiErrorMessage(error, t('pettyCash.action.failedOn.submit')),
    })
  }
}

const remove = async (row: PettyCashRow): Promise<void> => {
  const konfirmasi = await showConfirmAlert({
    title: t('pettyCash.action.deleteConfirm.title'),
    text: t('pettyCash.action.deleteConfirm.text', { nomor: row.petty_cash_number }),
    confirmButtonText: t('pettyCash.action.deleteConfirm.button'),
    cancelButtonText: t('common.actions.cancel'),
  })

  if (!konfirmasi?.isConfirmed)
    return

  try {
    showLoadingAlert(
      t('common.alert.processing'),
      t('common.alert.pleaseWait'),
    )

    const response = await axios.delete(`${ENDPOINT}/${row.public_id}`)

    closeAlert()

    showSuccessToast({
      title: t('common.alert.success'),
      text: getApiSuccessMessage(response, t('pettyCash.action.success.delete')),
    })

    await fetchRows({ diam: true })
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: tenggatHabis(error)
        ? t('common.alert.uncertain')
        : t('common.alert.error'),
      text: getApiErrorMessage(error, t('pettyCash.action.failedOn.delete')),
    })
  }
}

watch(currentPage, () => {
  fetchRows()
})

watch(rowPerPage, () => {
  currentPage.value = 1
  fetchRows()
})

/*
|--------------------------------------------------------------------------
| Cetakan PDF
|--------------------------------------------------------------------------
| Polanya sama dengan FPU: layar meminta URL bertanda tangan, membuka tab
| baru berisi halaman tunggu, lalu memindahkan tab itu ke URL cetaknya.
| Peramban sendiri yang merender PDF-nya -- bukan Axios yang menahan
| layarnya sampai unduhan selesai.
|
| Satu bahasa saja, Indonesia, tanpa dialog pilihan bahasa.
|--------------------------------------------------------------------------
*/
const cetakLoadingId = ref<string | null>(null)

/*
| Hanya dokumen yang sudah disetujui penuh.
|
| APPROVED dan RECEIVED, keduanya. RECEIVED berada SESUDAH disetujui penuh --
| uangnya sudah diambil -- dan di sanalah kertasnya justru paling sering
| dibutuhkan: untuk ditandatangani basah sebagai bukti serah terima.
|
| Servernya menolak status lain juga. Yang di sini semata agar menu yang
| mustahil dipakai tidak ditawarkan.
*/
const bolehCetak = (row: PettyCashRow): boolean =>
  row.status === 'APPROVED' || row.status === 'RECEIVED'

const cetakDialog = ref(false)
const cetakTarget = ref<PettyCashRow | null>(null)
const cetakDenganLampiran = ref(false)
const cetakDenganClaim = ref(false)

/*
| Muatan permintaan URL cetak.
|
| Hanya yang dicentang yang dikirim. Mengirim 0 pun sebetulnya aman --
| server membacanya lewat boolean() -- tetapi URL bertanda tangan yang
| membawa parameter bernilai nol tetap menandatanganinya, dan tautan yang
| menyebut pilihan yang tidak dipilih menyulitkan pembacaan log.
|
| Berdiri di luar jalankanCetak() supaya fungsi itu tetap satu alur: buka
| tab, minta tautan, pindahkan tabnya.
*/
const muatanCetak = (denganLampiran: boolean, denganClaim: boolean): Record<string, number> => ({
  ...(denganLampiran ? { with_attachments: 1 } : {}),
  ...(denganClaim ? { with_claims: 1 } : {}),
})

const jalankanCetak = async (
  row: PettyCashRow,
  denganLampiran: boolean,
  denganClaim: boolean,
): Promise<void> => {
  if (!row.public_id || cetakLoadingId.value)
    return

  cetakLoadingId.value = row.public_id

  let jendela: Window | null = null

  try {
    /*
    | Tabnya dibuka SEBELUM permintaannya berangkat, bukan sesudah.
    | window.open yang dipanggil setelah await bukan lagi akibat langsung
    | dari klik orangnya, dan peramban memblokirnya sebagai popup.
    */
    jendela = window.open('', '_blank')

    if (!jendela)
      throw new Error(t('pettyCash.list.print.popupBlocked'))

    jendela.document.open()
    jendela.document.write(buildPrintLoadingPage(
      t('pettyCash.list.print.loading'),
      t('common.alert.pleaseWait'),
    ))
    jendela.document.close()

    const response = await axios.post(
      `${ENDPOINT}/${encodeURIComponent(row.public_id)}/print-url`,
      muatanCetak(denganLampiran, denganClaim),
      { headers: { Accept: 'application/json' } },
    )

    const url = response.data?.url

    if (response.data?.success === false || typeof url !== 'string' || !url.trim())
      throw new Error(response.data?.message || t('pettyCash.list.print.urlFailed'))

    if (jendela.closed)
      throw new Error(t('pettyCash.list.print.windowClosed'))

    jendela.location.replace(new URL(url, window.location.origin).toString())
  }
  catch (error: unknown) {
    if (jendela && !jendela.closed)
      jendela.close()

    showErrorToast({
      title: t('common.alert.error'),
      text: error instanceof Error && error.message
        ? error.message
        : getApiErrorMessage(error, t('pettyCash.list.print.failed')),
    })
  }
  finally {
    cetakLoadingId.value = null
  }
}

const cetak = async (row: PettyCashRow): Promise<void> => {
  if (!row.public_id || cetakLoadingId.value)
    return

  /*
  | Ditanyakan hanya bila ada yang bisa dipilih.
  |
  | Dahulu syaratnya lampiran saja, dan dokumen tanpa lampiran langsung
  | tercetak: pertanyaan yang jawabannya cuma satu bukan pilihan -- ia
  | hambatan, pada aksi yang paling sering diulang orang.
  |
  | Sejak dokumen claim-nya sendiri bisa ikut digabung, petty cash yang
  | merangkum claim SELALU punya sesuatu untuk ditanyakan, berlampiran atau
  | tidak. Syaratnya tetap ditulis lengkap, bukan dibuat selalu benar:
  | dokumen yang kehilangan seluruh claim-nya memang tidak punya pilihan apa
  | pun, dan langsung mencetaknya lebih baik daripada dialog kosong.
  */
  if ((row.claim_count ?? 0) > 0 || (row.claim_attachment_count ?? 0) > 0) {
    cetakTarget.value = row
    cetakDenganLampiran.value = false
    cetakDenganClaim.value = false
    cetakDialog.value = true

    return
  }

  await jalankanCetak(row, false, false)
}

const konfirmasiCetak = async (): Promise<void> => {
  const row = cetakTarget.value

  if (!row)
    return

  cetakDialog.value = false

  await jalankanCetak(row, cetakDenganLampiran.value, cetakDenganClaim.value)
}

/*
| Jalur cepat: lonceng notifikasi yang menyegarkan daftar ini.
|
| Begitu ada kabar baru untuk modul ini, daftarnya ikut disegarkan -- senyap,
| dalam hitungan detik, tanpa halaman ini ikut bertanya ke server sesering
| loncengnya. Kode modulnya yang diminta, bukan nama event-nya; lihat
| useNotificationRefresh untuk alasannya.
*/
const bolehSegarkanDaftar = (): boolean =>
  canView.value
  && !detailDialog.value
  && !aksiDialog.value
  && !kembaliDialog.value
  && !cetakDialog.value
  && !aksiLoading.value
  && !kembaliLoading.value

useNotificationRefresh(
  'petty_cash',
  () => fetchRows({ diam: true }),
  bolehSegarkanDaftar,
)

/*
| Jaring pengaman: 2 menit, bukan 30 detik.
|
| Tidak setiap perubahan mengirimi orang ini notifikasi, dan lonceng hanya
| menembak saat jumlah yang BELUM DIBACA naik -- kabar yang sudah terbaca
| duluan tidak menembakkan apa pun. Polling menutup celah itu; ia tidak perlu
| cepat karena bukan dia lagi jalur utamanya.
*/
usePolling(() => fetchRows({ diam: true }), {
  interval: 120000,

  /*
  | Pemuatan pertama sudah dikerjakan onMounted, dan di sana ia bersyarat:
  | pembaca tanpa izin lihat tidak meminta apa-apa. Dibiarkan segera di
  | sini, permintaannya berangkat dua kali pada setiap pembukaan halaman --
  | dan tetap berangkat sekali bagi yang tidak boleh melihatnya.
  */
  immediate: false,

  /*
  | Giliran yang ditahan hanya dilewati; jadwalnya terus berjalan.
  |
  | Ditahan saat ada dialog berkeputusan terbuka atau tindakan sedang
  | berjalan: aksiAktif dan kembaliRow memegang baris dari muatan yang
  | lama, dan mengganti daftarnya di bawah tangan orang yang sedang
  | memutuskan membuat pertanyaan konfirmasi menyebut satu dokumen
  | sementara barisnya sudah bukan itu lagi.
  |
  | Dialog DETAIL ikut ditahan, walau isinya dibaca dari salinannya sendiri
  | lewat show() dan tidak akan berubah oleh daftar di belakangnya. Yang
  | ditahan bukan isinya, melainkan tabel di belakangnya: dari dialog itulah
  | tombol Setujui ditekan, dan sesudah menutupnya yang dituju orangnya
  | adalah baris berikutnya di tabel yang sama. Tabel yang baru saja
  | menggambar ulang dirinya sendiri membuat baris itu berpindah tepat
  | sebelum diklik.
  */
  canPoll: bolehSegarkanDaftar,
})

onMounted(async () => {
  if (!canView.value)
    return

  await Promise.all([fetchRows(), fetchBranchNames()])

  /*
   * Titipan toast dari halaman Buat/Ubah. Dibaca SESUDAH daftarnya dimuat
   * supaya kalimat "tersimpan" muncul berbarengan dengan barisnya, bukan
   * mendahului daftar yang masih kosong.
   */
  flushQueuedToast()
})
</script>

<template>
  <div>
    <VCard v-if="permissionStore.isLoaded && !canView">
      <VCardText class="text-center py-12">
        <VIcon
          icon="tabler-lock"
          size="48"
          class="text-disabled mb-3"
        />

        <div class="text-body-1">
          {{ t('pettyCash.noAccess') }}
        </div>
      </VCardText>
    </VCard>

    <template v-else>
      <!--
        Panel saldo di atas daftar: inilah yang memperlihatkan peringatan
        saldo menipis kepada pemegang kas kecil tanpa bisa terlewat.

        Hanya bagi yang boleh melihat angkanya. Pemohon membuka halaman yang
        sama untuk mengajukan dan menerima uangnya sendiri, dan isi kas kecil
        cabang bukan bagian dari urusannya.
      -->
      <PettyCashBalancePanel
        v-if="bolehLihatSaldo"
        ref="panelSaldo"
        class="mb-6"
      />

      <!-- FILTER -->
      <VCard class="mb-6">
        <VCardText class="pa-5">
          <div class="d-flex align-center justify-space-between flex-wrap gap-3 mb-5">
            <div class="d-flex align-center gap-3">
              <VAvatar
                size="44"
                color="primary"
                variant="tonal"
              >
                <VIcon
                  icon="tabler-filter"
                  size="24"
                />
              </VAvatar>

              <div>
                <div class="text-h5 font-weight-bold">
                  {{ t('pettyCash.list.filtersTitle') }}
                </div>

                <div class="text-body-2 text-medium-emphasis mt-1">
                  {{ t('pettyCash.list.filtersSubtitle') }}
                </div>
              </div>
            </div>

            <VBtn
              color="secondary"
              variant="tonal"
              prepend-icon="tabler-refresh"
              class="text-none"
              :disabled="loading"
              @click="resetFilters"
            >
              {{ t('pettyCash.list.resetButton') }}
            </VBtn>
          </div>

          <VRow>
            <VCol
              cols="12"
              md="4"
            >
              <VTextField
                v-model="filter.search"
                density="compact"
                clearable
                hide-details
                prepend-inner-icon="tabler-search"
                :label="t('pettyCash.list.search')"
                @keyup.enter="cariSekarang"
                @click:clear="cariSekarang"
              />
            </VCol>

            <VCol
              cols="12"
              md="4"
            >
              <VSelect
                v-model="filter.status"
                density="compact"
                clearable
                hide-details
                prepend-inner-icon="tabler-flag"
                :items="statusOptions"
                :label="t('pettyCash.list.status')"
                @update:model-value="terapkanFilter"
              />
            </VCol>

            <!--
              Cabang dan department hanya tampil bila cakupan izin
              petty_cash.view memang memuat lebih dari satu. Lihat keterangan
              adaFilterCabang.
            -->
            <VCol
              v-if="adaFilterCabang"
              cols="12"
              md="4"
            >
              <VAutocomplete
                v-model="filter.branch"
                density="compact"
                clearable
                hide-details
                prepend-inner-icon="tabler-building"
                :items="branchFilterOptions"
                :label="t('pettyCash.list.branch')"
                @update:model-value="terapkanFilter"
              />
            </VCol>

            <VCol
              v-if="adaFilterDepartment"
              cols="12"
              md="4"
            >
              <VAutocomplete
                v-model="filter.department"
                density="compact"
                clearable
                hide-details
                prepend-inner-icon="tabler-users-group"
                :items="departmentOptions"
                :label="t('pettyCash.list.department')"
                @update:model-value="terapkanFilter"
              />
            </VCol>

            <VCol
              cols="12"
              md="4"
            >
              <AppDateTimePicker
                v-model="filter.dateFrom"
                density="compact"
                hide-details
                :label="t('pettyCash.list.dateFrom')"
                :config="{ dateFormat: 'Y-m-d', position: 'below' }"
                @update:model-value="terapkanFilter"
              />
            </VCol>

            <VCol
              cols="12"
              md="4"
            >
              <AppDateTimePicker
                v-model="filter.dateTo"
                density="compact"
                hide-details
                :label="t('pettyCash.list.dateTo')"
                :config="{ dateFormat: 'Y-m-d', position: 'below' }"
                @update:model-value="terapkanFilter"
              />
            </VCol>

            <!--
              Hanya bagi yang memang berdiri di rantai approval modul ini.
              Lihat ModuleApproverCheck di server: jawabannya diambil dari
              baris approval yang sudah terbit, bukan dari matriks flow.
            -->
            <VCol
              v-if="abilities.is_approver"
              cols="12"
              md="4"
            >
              <div class="pc-approval-filter">
                <div class="d-flex align-center gap-3 min-w-0">
                  <VAvatar
                    size="34"
                    :color="filter.onlyMyApproval ? 'warning' : 'secondary'"
                    variant="tonal"
                  >
                    <VIcon
                      icon="tabler-user-check"
                      size="19"
                    />
                  </VAvatar>

                  <div class="text-caption text-medium-emphasis">
                    {{ t('pettyCash.list.onlyMyApproval') }}
                  </div>
                </div>

                <VSwitch
                  v-model="filter.onlyMyApproval"
                  color="warning"
                  inset
                  hide-details
                  @update:model-value="terapkanFilter"
                />
              </div>
            </VCol>

            <!--
              Hanya bagi yang pernah berdiri sebagai pemilik uang di modul
              ini. Jawabannya dari dokumen yang sudah ada, bukan dari izin --
              mengambil uang petty cash memang tidak punya izin tersendiri.
            -->
            <VCol
              v-if="abilities.is_money_receiver"
              cols="12"
              md="4"
            >
              <div class="pc-approval-filter">
                <div class="d-flex align-center gap-3 min-w-0">
                  <VAvatar
                    size="34"
                    :color="filter.onlyMyReceipt ? 'primary' : 'secondary'"
                    variant="tonal"
                  >
                    <VIcon
                      icon="tabler-cash-banknote"
                      size="19"
                    />
                  </VAvatar>

                  <div class="text-caption text-medium-emphasis">
                    {{ t('pettyCash.list.onlyMyReceipt') }}
                  </div>
                </div>

                <VSwitch
                  v-model="filter.onlyMyReceipt"
                  color="primary"
                  inset
                  hide-details
                  @update:model-value="terapkanFilter"
                />
              </div>
            </VCol>

            <!--
              Hanya bagi yang boleh menerbitkan vouchernya. Gerbangnya izin,
              bukan jejak dokumen: pada hari pertama PIC belum pernah membuat
              satu pun, dan gerbang berbasis jejak akan menyembunyikan
              saringan justru dari orang yang paling membutuhkannya.
            -->
            <VCol
              v-if="abilities.can_create_other_payment"
              cols="12"
              md="4"
            >
              <div class="pc-approval-filter">
                <div class="d-flex align-center gap-3 min-w-0">
                  <VAvatar
                    size="34"
                    :color="filter.onlyWithoutOtherPayment ? 'info' : 'secondary'"
                    variant="tonal"
                  >
                    <VIcon
                      icon="tabler-file-invoice"
                      size="19"
                    />
                  </VAvatar>

                  <div class="text-caption text-medium-emphasis">
                    {{ t('pettyCash.list.onlyWithoutOtherPayment') }}
                  </div>
                </div>

                <VSwitch
                  v-model="filter.onlyWithoutOtherPayment"
                  color="info"
                  inset
                  hide-details
                  @update:model-value="terapkanFilter"
                />
              </div>
            </VCol>
          </VRow>
        </VCardText>
      </VCard>

      <!--
        KENAPA TOMBOL BUAT TIDAK ADA

        Tombol yang hilang tanpa sebab terbaca seperti fitur yang rusak.
        Sebabnya dua dan jalan keluarnya berbeda -- yang satu diurus di Role
        Permission, yang satu di master plafon -- jadi keduanya disebut
        terpisah, lengkap dengan cabang mana yang sudah siap.
      -->
      <VAlert
        v-if="sebabTidakBisaBuat"
        type="info"
        variant="tonal"
        class="mb-6"
        icon="tabler-info-circle"
      >
        <div class="font-weight-medium mb-1">
          {{ t('pettyCash.list.cannotCreate.title') }}
        </div>

        <div class="text-body-2">
          {{
            sebabTidakBisaBuat === 'izin'
              ? t('pettyCash.list.cannotCreate.noPermission')
              : t('pettyCash.list.cannotCreate.noCeiling')
          }}
        </div>

        <div
          v-if="sebabTidakBisaBuat === 'plafon'"
          class="text-body-2 mt-1"
        >
          {{
            ceilingBranches.length
              ? t('pettyCash.list.cannotCreate.ceilingList', { branches: ceilingBranches.join(', ') })
              : t('pettyCash.list.cannotCreate.noCeilingAtAll')
          }}
        </div>
      </VAlert>

      <!-- TABEL -->
      <VCard>
        <VCardText class="d-flex flex-wrap gap-4 align-center">
          <VBtn
            v-if="canCreate"
            color="primary"
            prepend-icon="tabler-plus"
            class="text-none"
            @click="bukaBuat"
          >
            {{ t('pettyCash.list.addButton') }}
          </VBtn>

          <!--
            Tombol mengikuti izin export tersendiri. Isi berkasnya selalu sama
            dengan daftar yang sedang tampil, termasuk penyaringnya.
          -->
          <VBtn
            v-if="canExport"
            color="success"
            variant="tonal"
            prepend-icon="tabler-file-spreadsheet"
            class="text-none"
            :loading="sedangExport"
            :disabled="sedangExport"
            @click="exportExcel"
          >
            {{ t('pettyCash.list.export.button') }}
          </VBtn>

          <VSpacer />

          <!-- Pasangan wajib dari penyegaran senyap; lihat useRefreshStamp. -->
          <ListRefreshStamp
            :at="disegarkanPada"
            :time="jamSegar"
            :failures="gagalBeruntun"
          />
        </VCardText>

        <VDivider />

        <!--
          Tempatnya disediakan walau bilahnya belum ada.

          Dahulu bilah ini v-if: ia menyisipkan dan mencabut empat piksel di
          atas tabel, sehingga seluruh tabel melompat turun lalu naik lagi
          pada SETIAP penyegaran -- termasuk penyegaran otomatis tiap 30
          detik, yang tidak diminta siapa pun dan karena itu paling
          mengagetkan.
        -->
        <div class="pc-bilah-muat">
          <VProgressLinear
            v-if="loading"
            indeterminate
            color="primary"
            height="4"
          />
        </div>

        <!--
          Enam kolom, bukan sembilan, dan selebar layarnya -- tanpa gulir ke
          kanan.

          Dahulu sembilan kolom ber-text-no-wrap berjajar: tidak satu sel pun
          boleh turun baris, jadi perihal yang panjang mendorong Total dan
          Status keluar layar. Tidak ada data yang dibuang: tanggal dan cabang
          pindah menjadi keterangan di bawah perihal, jumlah claim di bawah
          total. Kolom "No" urut sengaja dipertahankan (permintaan pengguna).

          Di bawah 600px barisnya ditumpuk menjadi kartu ringkas (lihat
          .pc-tabel di gaya bawah), sebab enam kolom pun tidak muat di ponsel.
        -->
        <VTable class="pc-tabel">
          <thead>
            <tr>
              <th class="pc-kol-no">
                {{ t('pettyCash.list.columns.no') }}
              </th>
              <th>{{ t('pettyCash.list.columns.number') }}</th>
              <th>{{ t('pettyCash.list.columns.subject') }}</th>
              <th>{{ t('pettyCash.list.columns.requester') }}</th>
              <th class="text-end">
                {{ t('pettyCash.list.columns.total') }}
              </th>
              <th>{{ t('pettyCash.list.columns.status') }}</th>
            </tr>
          </thead>

          <tbody>
            <!--
              KUNCI BARISNYA NOMOR DOKUMEN, BUKAN public_id.

              public_id adalah hasil enkripsi, dan enkripsi Laravel memakai IV
              acak: id yang sama menghasilkan teks yang BERBEDA pada setiap
              jawaban. Dipakai sebagai :key, ia membuat Vue menganggap seluruh
              baris sebagai baris baru pada setiap pemuatan -- semuanya
              dibongkar dan dipasang ulang, menu baris yang sedang terbuka
              tertutup sendiri, dan tabelnya berkedip. Itulah yang terasa
              seperti "halamannya refresh" pada setiap penyegaran, termasuk
              penyegaran otomatis tiap 30 detik yang tidak diminta siapa pun.

              Nomor dokumen unik di basis data (indeks unik pada
              petty_cash_number), tetap sepanjang hidup dokumennya, dan sudah
              tampil di layar -- jadi memakainya sebagai kunci tidak membuka
              apa pun yang belum terlihat.
            -->
            <tr
              v-for="(row, index) in rows"
              :key="row.petty_cash_number"
              :class="{
                'pc-row-need-approval': row.can.approve,
                'pc-row-need-receive': row.can.receive,
              }"
            >
              <td class="pc-sel-no pc-kol-no text-medium-emphasis">
                {{ ((currentPage - 1) * rowPerPage) + Number(index) + 1 }}
              </td>

              <td class="pc-sel-nomor text-no-wrap font-weight-medium">
                <VMenu location="bottom start">
                  <!--
                    Pemicunya <button>, bukan <div>.

                    Menu ini satu-satunya jalan ke Detail dan ke semua aksi
                    baris. Sebagai <div> ia tidak bisa dicapai dengan Tab dan
                    tidak terbuka dengan Enter, jadi pengguna keyboard dan
                    pembaca layar tidak bisa membuka dokumen apa pun. Nama
                    yang dibacakan berasal dari isinya sendiri: nomor
                    dokumen, lalu lencana "Menunggu approval Anda" bila ada.
                  -->
                  <template #activator="{ props: propsMenu }">
                    <button
                      type="button"
                      v-bind="propsMenu"
                      class="pc-number-action d-inline-flex flex-column gap-1"
                    >
                      <span class="d-flex align-center gap-1 text-primary">
                        <span>{{ row.petty_cash_number }}</span>

                        <VIcon
                          icon="tabler-chevron-down"
                          size="16"
                        />
                      </span>

                      <VChip
                        v-if="row.can.approve"
                        size="x-small"
                        color="warning"
                        variant="tonal"
                      >
                        <VIcon
                          icon="tabler-alert-circle"
                          size="14"
                          start
                        />

                        {{ t('pettyCash.list.menu.waitingMyApprovalBadge') }}
                      </VChip>

                      <VChip
                        v-if="row.can.receive"
                        size="x-small"
                        color="primary"
                        variant="tonal"
                      >
                        <VIcon
                          icon="tabler-cash-banknote"
                          size="14"
                          start
                        />

                        {{ t('pettyCash.list.menu.readyToReceiveBadge') }}
                      </VChip>

                      <!--
                        Uangnya belum bisa diambil: PIC belum menerbitkan
                        Other Payment atas dokumen ini.

                        Berdiri di tempat lencana "Uang siap diambil", dan
                        keduanya tidak pernah tampil bersamaan -- server
                        menjamin itu, sebab syaratnya saling meniadakan.
                        Tanpa lencana ini pemohon hanya melihat dokumennya
                        disetujui lalu tidak menemukan tombol apa pun.
                      -->
                      <VChip
                        v-if="row.receive_waiting_voucher"
                        size="x-small"
                        color="secondary"
                        variant="tonal"
                      >
                        <VIcon
                          icon="tabler-clock"
                          size="14"
                          start
                        />

                        {{ t('pettyCash.list.menu.waitingVoucherBadge') }}
                      </VChip>
                    </button>
                  </template>

                  <VList>
                    <VListItem
                      href="javascript:void(0)"
                      @click="openDetail(row)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-eye"
                          :size="20"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle>
                        {{ t('pettyCash.action.detail') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="bolehCetak(row)"
                      href="javascript:void(0)"
                      :disabled="cetakLoadingId === row.public_id"
                      @click="cetak(row)"
                    >
                      <template #prepend>
                        <VProgressCircular
                          v-if="cetakLoadingId === row.public_id"
                          indeterminate
                          size="18"
                          width="2"
                          class="me-3"
                        />

                        <VIcon
                          v-else
                          icon="tabler-printer"
                          :size="20"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle>
                        {{ t('pettyCash.list.menu.print') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="row.can.update"
                      href="javascript:void(0)"
                      @click="bukaUbah(row)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-pencil"
                          :size="20"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle>
                        {{ t('pettyCash.action.edit') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="row.can.submit"
                      href="javascript:void(0)"
                      @click="submit(row)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-send"
                          :size="20"
                          class="me-3 text-primary"
                        />
                      </template>

                      <VListItemTitle class="text-primary">
                        {{ t('pettyCash.action.submit') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="row.can.approve"
                      href="javascript:void(0)"
                      @click="bukaAksi(row, 'approve')"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-check"
                          :size="20"
                          class="me-3 text-success"
                        />
                      </template>

                      <VListItemTitle class="text-success">
                        {{ t('pettyCash.action.approve') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="row.can.reject"
                      href="javascript:void(0)"
                      @click="bukaAksi(row, 'reject')"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-x"
                          :size="20"
                          class="me-3 text-error"
                        />
                      </template>

                      <VListItemTitle class="text-error">
                        {{ t('pettyCash.action.reject') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="row.can.return"
                      href="javascript:void(0)"
                      @click="bukaKembalikan(row)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="mdi-undo-variant"
                          :size="20"
                          class="me-3 text-warning"
                        />
                      </template>

                      <VListItemTitle class="text-warning">
                        {{ t('common.revision.menuReturn') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="row.can.receive"
                      href="javascript:void(0)"
                      @click="bukaAksi(row, 'receive')"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-cash-banknote"
                          :size="20"
                          class="me-3 text-success"
                        />
                      </template>

                      <VListItemTitle class="text-success">
                        {{ t('pettyCash.action.receive') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="row.can.cancel"
                      href="javascript:void(0)"
                      @click="bukaAksi(row, 'cancel')"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-ban"
                          :size="20"
                          class="me-3 text-error"
                        />
                      </template>

                      <VListItemTitle class="text-error">
                        {{ t('pettyCash.action.cancel') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="row.can.delete"
                      href="javascript:void(0)"
                      @click="remove(row)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-trash"
                          :size="20"
                          class="me-3 text-error"
                        />
                      </template>

                      <VListItemTitle class="text-error">
                        {{ t('pettyCash.action.delete') }}
                      </VListItemTitle>
                    </VListItem>
                  </VList>
                </VMenu>
              </td>

              <td class="pc-sel-perihal pc-subject">
                {{ row.subject }}

                <div class="text-caption text-medium-emphasis">
                  {{ tanggal(row.date) }}<template v-if="row.branch">
                    · {{ row.branch }}
                  </template>
                </div>
              </td>

              <!--
                Pemohonnya pemilik claim-nya, bukan yang mengetikkan. Nama
                yang mengetikkan disebut di bawahnya, dan HANYA bila memang
                berbeda orang -- "diwakilkan oleh dirinya sendiri" tidak
                menjelaskan apa pun.
              -->
              <td class="pc-sel-pemohon">
                {{ row.requester ?? '-' }}

                <div
                  v-if="row.prepared_by"
                  class="text-caption text-medium-emphasis"
                >
                  {{ t('pettyCash.list.preparedBy', { name: row.prepared_by }) }}
                </div>
              </td>

              <td class="pc-sel-total text-end text-no-wrap">
                <div class="font-weight-medium">
                  {{ rupiah(row.total_amount) }}
                </div>

                <div class="text-caption text-medium-emphasis">
                  {{ t('pettyCash.list.claimCount', { count: row.claim_count }) }}
                </div>
              </td>

              <td class="pc-sel-status">
                <div class="d-flex flex-wrap align-center gap-1">
                  <VChip
                    size="small"
                    variant="tonal"
                    :color="warnaStatus(row.status)"
                  >
                    {{ labelStatus(row.status) }}
                  </VChip>

                  <!--
                    Lencana revisi, pada dokumen yang pernah dikembalikan.

                    Tetap tampil walau dokumennya sudah berjalan lagi: inilah
                    yang memberi tahu approver berikutnya bahwa yang akan ia
                    setujui pernah dikembalikan dan isinya sudah berubah.
                  -->
                  <VChip
                    v-if="(row.revision_count || 0) > 0"
                    size="x-small"
                    color="warning"
                    variant="outlined"
                  >
                    {{ t('common.revision.badge', { n: row.revision_count }) }}
                  </VChip>
                </div>
              </td>
            </tr>

            <tr
              v-if="daftarPernahDimuat && !loading && rows.length === 0"
              class="pc-baris-kosong"
            >
              <td
                colspan="6"
                class="text-center py-8"
              >
                <div class="text-body-1 font-weight-medium">
                  {{ t('pettyCash.list.emptyTitle') }}
                </div>

                <div class="text-caption text-medium-emphasis">
                  {{ t('pettyCash.list.emptySubtitle') }}
                </div>
              </td>
            </tr>
          </tbody>
        </VTable>

        <VDivider />

        <VCardText class="d-flex align-center flex-wrap justify-space-between gap-4 py-3">
          <div class="d-flex align-center gap-3">
            <span class="text-body-2">{{ paginationData }}</span>

            <VSelect
              v-model="rowPerPage"
              :items="[10, 25, 50, 100]"
              density="compact"
              variant="outlined"
              hide-details
              style="inline-size: 6rem;"
            />
          </div>

          <VPagination
            v-model="currentPage"
            :length="totalPage"
            :total-visible="5"
          />
        </VCardText>
      </VCard>

      <!-- FORMULIR -->

      <!-- DETAIL -->
      <VDialog
        v-model="detailDialog"
        max-width="1100"
        scrollable
      >
        <VCard class="pc-detail">
          <!--
            Kepala dialog: identitas dokumen dan nominalnya dijadikan satu
            blok, supaya dua hal yang paling sering dicari langsung terbaca
            tanpa menggulung.
          -->
          <div
            class="pc-detail__header"
            :class="[`pc-detail__header--${detailAccent}`]"
          >
            <div class="d-flex align-center justify-space-between gap-3">
              <div class="pc-detail__eyebrow">
                <VIcon
                  icon="tabler-cash"
                  size="16"
                />

                {{ t('pettyCash.detail.title') }}
              </div>

              <VBtn
                icon
                variant="text"
                size="small"
                @click="detailDialog = false"
              >
                <VIcon icon="tabler-x" />
              </VBtn>
            </div>

            <div class="d-flex align-end justify-space-between flex-wrap gap-4 mt-2">
              <div>
                <div class="pc-detail__number">
                  {{ detail?.petty_cash_number || '—' }}
                </div>

                <div class="d-flex align-center flex-wrap gap-2 mt-2">
                  <VChip
                    v-if="detail"
                    size="small"
                    variant="flat"
                    :color="warnaStatus(detail.status)"
                  >
                    {{ labelStatus(detail.status) }}
                  </VChip>

                  <VChip
                    v-if="(detail?.revision_count || 0) > 0"
                    size="small"
                    color="warning"
                    variant="outlined"
                  >
                    {{ t('common.revision.badge', { n: detail?.revision_count }) }}
                  </VChip>

                  <VChip
                    v-if="detail?.branch"
                    size="small"
                    variant="tonal"
                    color="primary"
                    prepend-icon="tabler-building"
                  >
                    {{ detail.branch }}
                  </VChip>

                  <VChip
                    v-if="detail"
                    size="small"
                    variant="tonal"
                    color="secondary"
                    prepend-icon="tabler-files"
                  >
                    {{ t('pettyCash.list.claimCount', { count: detail.claim_count }) }}
                  </VChip>
                </div>
              </div>

              <div
                v-if="detail"
                class="pc-detail__amount"
              >
                <div class="pc-detail__amount-label">
                  {{ t('pettyCash.list.columns.total') }}
                </div>

                <div class="pc-detail__amount-value">
                  Rp {{ rupiah(detail.total_amount) }}
                </div>
              </div>
            </div>
          </div>

          <VDivider />

          <VCardText class="pc-detail__body">
            <!--
              Menunggu muatan. Lingkaran di tengah, bukan bilah di atas:
              dialognya kosong selama itu, dan bilah tipis di tepi atas kotak
              kosong terbaca sebagai layar yang rusak, bukan yang sedang
              bekerja.
            -->
            <div
              v-if="detailLoading"
              class="d-flex flex-column align-center justify-center py-12 gap-3"
            >
              <VProgressCircular
                indeterminate
                color="primary"
              />

              <span class="text-body-2 text-medium-emphasis">
                {{ t('common.alert.pleaseWait') }}
              </span>
            </div>

            <template v-else-if="detail">
              <!--
                Revisi yang SEDANG berjalan.

                Hanya peringatannya; riwayat lengkapnya ada di bawah, sesudah
                dokumennya terbaca. Pemohon yang membuka halaman ini mencari
                satu hal saja, yaitu apa yang harus diperbaiki, dan itu tidak
                boleh dicari di antara putaran-putaran sebelumnya.
              -->
              <RevisionHistory
                :open-revision="detail.revision_open"
                :revisions="[]"
              />

              <!-- KETERANGAN FORMULIR -->
              <div class="pc-detail__grid">
                <div class="pc-detail__field">
                  <VIcon
                    icon="tabler-calendar-event"
                    size="18"
                  />

                  <div class="pc-detail__field-body">
                    <div class="pc-detail__label">
                      {{ t('pettyCash.list.columns.date') }}
                    </div>

                    <div class="pc-detail__value">
                      {{ tanggal(detail.date) }}
                    </div>
                  </div>
                </div>

                <!--
                  Pemohonnya pemilik claim-nya. Nama yang mengetikkan disebut
                  di bawahnya, dan HANYA bila memang berbeda orang --
                  "diwakilkan oleh dirinya sendiri" tidak menjelaskan apa pun.
                -->
                <div class="pc-detail__field">
                  <VIcon
                    icon="tabler-user"
                    size="18"
                  />

                  <div class="pc-detail__field-body">
                    <div class="pc-detail__label">
                      {{ t('pettyCash.list.columns.requester') }}
                    </div>

                    <div class="pc-detail__value">
                      {{ detail.requester ?? '-' }}
                    </div>

                    <div
                      v-if="detail.prepared_by"
                      class="pc-detail__meta"
                    >
                      {{ t('pettyCash.detail.createdBy') }}: {{ detail.prepared_by }}
                    </div>
                  </div>
                </div>

                <!--
                  SALDO KAS KECIL TIDAK DISEBUT DI SINI, dan itu disengaja.

                  Dokumen ini satu pengeluaran; saldo kas kecil keadaan
                  cabangnya. Menempelkan keduanya berdampingan membuat orang
                  mengira yang satu baru saja memotong yang lain -- padahal
                  dokumen yang masih DRAFT belum menyentuh saldo sama sekali.
                  Tempatnya di panel saldo di atas daftar, yang memang
                  bercerita tentang kas kecilnya beserta dokumen yang
                  menahannya.

                  Servernya masih mengirimkan ceiling (lihat antarmuka
                  DetailPettyCash) dan izinnya tetap disaring di sana; yang
                  dicabut hanya penampilannya.
                -->

                <!--
                  Perihal mengambil seluruh lebar: panjangnya tidak tentu, dan
                  dipaksa sekolom dengan yang lain ia membungkus menjadi lima
                  baris sementara kolom di sebelahnya kosong.
                -->
                <div class="pc-detail__field pc-detail__field--lebar">
                  <VIcon
                    icon="tabler-notes"
                    size="18"
                  />

                  <div class="pc-detail__field-body">
                    <div class="pc-detail__label">
                      {{ t('pettyCash.list.columns.subject') }}
                    </div>

                    <div class="pc-detail__value">
                      {{ detail.subject || '-' }}
                    </div>
                  </div>
                </div>
              </div>

              <!-- CATATAN. Yang kosong hilang sendiri -- lihat detailCatatan(). -->
              <div
                v-if="detailCatatan.length"
                class="d-flex flex-column gap-3 mt-4"
              >
                <div
                  v-for="catatan in detailCatatan"
                  :key="catatan.label"
                  class="pc-detail__note"
                >
                  <div class="pc-detail__label mb-1">
                    {{ catatan.label }}
                  </div>

                  <div class="pc-detail__note-text">
                    {{ catatan.text }}
                  </div>
                </div>
              </div>

              <!-- CLAIM DI DALAMNYA -->
              <div class="pc-detail__section-title">
                <VIcon
                  icon="tabler-files"
                  size="18"
                />

                {{ t('pettyCash.detail.claims') }}

                <VSpacer />

                <!--
                  Penanda KETIGA bahwa rinciannya bisa dibuka, dan satu-satunya
                  yang terlihat tanpa mengarahkan tetikus ke mana pun.
                -->
                <VBtn
                  v-if="claimBerincian.length"
                  variant="text"
                  size="small"
                  class="text-none"
                  :prepend-icon="semuaRincianTerbuka ? 'tabler-chevrons-up' : 'tabler-chevrons-down'"
                  @click="alihkanSemuaRincian"
                >
                  {{
                    semuaRincianTerbuka
                      ? t('pettyCash.detail.collapseAll')
                      : t('pettyCash.detail.expandAll')
                  }}
                </VBtn>
              </div>

              <!--
                Penanda PERTAMA. Rincian yang tersembunyi di balik klik tidak
                akan ditemukan siapa pun kalau tidak dikatakan: baris tabel
                bukan sesuatu yang orang duga bisa ditekan.
              -->
              <div
                v-if="claimBerincian.length"
                class="pc-detail__hint"
              >
                <VIcon
                  icon="tabler-info-circle"
                  size="14"
                />

                {{ t('pettyCash.detail.itemsHint') }}
              </div>

              <div class="pc-detail__table">
                <VTable density="compact">
                  <thead>
                    <tr>
                      <th class="pc-detail__col-open" />
                      <th>{{ t('pettyCash.form.claimColumns.number') }}</th>
                      <th class="pc-detail__col-subject">
                        {{ t('pettyCash.form.claimColumns.subject') }}
                      </th>
                      <th>{{ t('pettyCash.list.columns.status') }}</th>
                      <th class="text-end">
                        {{ t('pettyCash.form.claimColumns.amount') }}
                      </th>
                    </tr>
                  </thead>

                  <tbody>
                    <template
                      v-for="c in detailClaims"
                      :key="c.claim_id"
                    >
                      <tr
                        :class="{
                          'pc-detail__row': c.items && c.items.length > 0,
                          'pc-detail__row--open': rincianTerbuka(c.claim_id),
                        }"
                        @click="alihkanRincian(c)"
                      >
                        <!--
                          Penanda KEDUA: chevron bertooltip. Berputar saat
                          terbuka, jadi keadaannya terbaca tanpa harus melihat
                          ada-tidaknya baris di bawahnya.
                        -->
                        <td class="pc-detail__col-open">
                          <template v-if="c.items && c.items.length > 0">
                            <VIcon
                              icon="tabler-chevron-right"
                              size="18"
                              class="pc-detail__chevron"
                              :class="{ 'pc-detail__chevron--open': rincianTerbuka(c.claim_id) }"
                            />

                            <VTooltip
                              activator="parent"
                              location="top start"
                            >
                              {{
                                rincianTerbuka(c.claim_id)
                                  ? t('pettyCash.detail.itemsHide')
                                  : t('pettyCash.detail.itemsShow')
                              }}
                            </VTooltip>
                          </template>
                        </td>

                        <td class="text-no-wrap">
                          <div class="font-weight-medium">
                            {{ c.claim_number }}
                          </div>

                          <div class="pc-detail__meta">
                            {{ tanggal(c.date) }}

                            <template v-if="c.department">
                              · {{ c.department }}
                            </template>
                          </div>
                        </td>

                        <td class="pc-detail__col-subject">
                          {{ c.subject || '-' }}
                        </td>

                        <td>
                          <VChip
                            size="small"
                            variant="tonal"
                            :color="warnaStatusClaim(c.status)"
                          >
                            {{ labelStatusClaim(c.status) }}
                          </VChip>
                        </td>

                        <!--
                          SATU kolom nominal: yang tercatat di formulir ini,
                          dan karena itu yang jumlahnya sama dengan Total di
                          kepala dialog.
                        -->
                        <td class="text-end pc-detail__amount-cell">
                          <div class="d-inline-flex align-center gap-1">
                            <!--
                              Claim yang nilainya sudah berubah sesudah masuk
                              formulir. Dahulu terbaca dari dua kolom
                              berdampingan; sekarang dari satu ikon, sebab dua
                              kolom yang pada dokumen normal selalu kembar
                              hanya mengajari orang mengabaikan keduanya.
                            -->
                            <template v-if="Number(c.amount) !== Number(c.claim_amount_now)">
                              <VIcon
                                icon="tabler-alert-triangle"
                                size="16"
                                color="warning"
                              />

                              <VTooltip
                                activator="parent"
                                location="top end"
                                max-width="320"
                              >
                                {{ t('pettyCash.detail.amountChanged', {
                                  now: rupiah(c.claim_amount_now),
                                  form: rupiah(c.amount),
                                }) }}
                              </VTooltip>
                            </template>

                            <span class="font-weight-medium">
                              {{ rupiah(c.amount) }}
                            </span>
                          </div>
                        </td>
                      </tr>

                      <!--
                        RINCIAN ITEM, satu baris tabel yang membentang penuh.
                        Dibuang dari DOM saat tertutup, bukan sekadar
                        disembunyikan: baris kosong yang selalu ada menyisakan
                        garis tipis di bawah setiap claim, dan sepuluh garis
                        tipis membuat tabelnya terbaca seperti dua tabel.
                      -->
                      <tr
                        v-if="rincianTerbuka(c.claim_id)"
                        class="pc-detail__items"
                      >
                        <td
                          colspan="5"
                          class="pc-detail__items-cell"
                        >
                          <div class="pc-detail__items-box">
                            <div class="pc-detail__label mb-2">
                              {{ t('pettyCash.detail.items') }}
                            </div>

                            <div
                              v-for="r in c.items"
                              :key="r.id"
                              class="pc-detail__item"
                            >
                              <span class="pc-detail__item-date">
                                {{ tanggal(r.date) }}
                              </span>

                              <span class="pc-detail__item-name">
                                {{ r.description || '-' }}
                              </span>

                              <span
                                v-if="r.category"
                                class="pc-detail__item-cat"
                              >
                                {{ r.category }}
                              </span>

                              <span class="pc-detail__item-amount">
                                {{ rupiah(r.amount) }}
                              </span>
                            </div>

                            <!--
                              Jumlah rinciannya diperlihatkan supaya bisa
                              dicocokkan dengan nominal claim di baris atasnya
                              tanpa menjumlahkan sendiri.
                            -->
                            <div class="pc-detail__item pc-detail__item--total">
                              <span class="pc-detail__item-name">
                                {{ t('pettyCash.detail.claimTotal') }}
                              </span>

                              <span class="pc-detail__item-amount">
                                {{ rupiah(c.amount) }}
                              </span>
                            </div>
                          </div>
                        </td>
                      </tr>
                    </template>

                    <tr v-if="!detailClaims.length">
                      <td
                        colspan="5"
                        class="text-center text-medium-emphasis py-6"
                      >
                        {{ t('pettyCash.detail.noClaims') }}
                      </td>
                    </tr>
                  </tbody>
                </VTable>
              </div>

              <VAlert
                v-if="adaSelisihNominal"
                type="warning"
                variant="tonal"
                density="compact"
                class="mt-3"
              >
                {{ t('pettyCash.detail.amountMismatch') }}
              </VAlert>

              <VAlert
                v-if="claimSudahDilepas"
                type="info"
                variant="tonal"
                density="compact"
                class="mt-3"
              >
                {{ t('pettyCash.detail.claimsReleased') }}
              </VAlert>

              <!-- PERJALANAN DOKUMEN -->
              <template v-if="detailTimeline.length">
                <div class="pc-detail__section-title">
                  <VIcon
                    icon="tabler-route"
                    size="18"
                  />

                  {{ t('pettyCash.detail.sectionTimeline') }}
                </div>

                <div class="pc-detail__grid">
                  <div
                    v-for="jejak in detailTimeline"
                    :key="jejak.label"
                    class="pc-detail__field"
                  >
                    <VIcon
                      :icon="jejak.icon"
                      size="18"
                    />

                    <div class="pc-detail__field-body">
                      <div class="pc-detail__label">
                        {{ jejak.label }}
                      </div>

                      <div class="pc-detail__value">
                        {{ tanggalJam(jejak.at) }}
                      </div>

                      <div
                        v-if="jejak.by"
                        class="pc-detail__meta"
                      >
                        {{ jejak.by }}
                      </div>
                    </div>
                  </div>
                </div>
              </template>

              <!-- RIWAYAT APPROVAL -->
              <div class="pc-detail__section-title">
                <VIcon
                  icon="tabler-checklist"
                  size="18"
                />

                {{ t('pettyCash.detail.approvals') }}
              </div>

              <VAlert
                v-if="!detailApprovals.length"
                type="info"
                variant="tonal"
                density="compact"
              >
                {{ t('pettyCash.detail.approvalsEmpty') }}
              </VAlert>

              <VTimeline
                v-else
                side="end"
                align="start"
                density="compact"
                truncate-line="both"
                class="pc-detail__timeline"
              >
                <VTimelineItem
                  v-for="(a, i) in detailApprovals"
                  :key="i"
                  :dot-color="approvalStatusColor(a.status)"
                  :icon="ikonStatusApproval(a.status)"
                  size="x-small"
                  fill-dot
                >
                  <div class="d-flex align-center flex-wrap gap-2">
                    <span class="font-weight-medium">
                      {{ a.step_order }}. {{ a.label ?? '-' }}
                    </span>

                    <!--
                      Warnanya dari approvalStatusColor(), bukan dari peta
                      warna status dokumen: PENDING dan SKIPPED pada baris
                      approval tidak berarti sama dengan status dokumen
                      bernama serupa.
                    -->
                    <VChip
                      size="x-small"
                      variant="tonal"
                      :color="approvalStatusColor(a.status)"
                    >
                      {{ a.status }}
                    </VChip>

                    <span
                      v-if="waktuApproval(a)"
                      class="pc-detail__meta d-inline-flex align-center gap-1"
                    >
                      <VIcon
                        icon="tabler-clock"
                        size="14"
                      />

                      {{ tanggalJam(waktuApproval(a)) }}
                    </span>
                  </div>

                  <div class="d-inline-flex align-center gap-1 text-body-2 mt-1">
                    <VIcon
                      icon="tabler-user"
                      size="14"
                    />

                    {{ a.approver_name ?? '-' }}
                  </div>

                  <div
                    v-if="a.notes"
                    class="pc-detail__quote mt-2"
                  >
                    {{ a.notes }}
                  </div>
                </VTimelineItem>
              </VTimeline>

              <!--
                Riwayat revisi: putaran pertama apa, kedua apa, seterusnya.

                Panelnya hilang sendiri pada dokumen yang belum pernah
                dikembalikan -- judul "Riwayat revisi" di atas daftar kosong
                hanya menimbulkan pertanyaan yang tidak ada jawabannya.
              -->
              <div
                v-if="detail.revisions.length"
                class="mt-6"
              >
                <RevisionHistory
                  :revisions="detail.revisions"
                  :open-revision="null"
                />
              </div>
            </template>
          </VCardText>

          <!--
            Kenapa tombol Terima Uang tidak ada di bawah.

            Berdiri tepat di atas kaki keputusan, bukan di kepala dialog:
            yang membacanya sedang mencari tombolnya, dan jawabannya harus
            ada di tempat tombol itu seharusnya berada.

            Hanya muncul bagi orang yang memang akan memegang uangnya --
            server yang memutuskannya lewat receive_waiting_voucher, jadi
            yang lain tidak melihat keterangan atas tombol yang memang bukan
            miliknya.
          -->
          <VAlert
            v-if="detail?.receive_waiting_voucher"
            type="info"
            variant="tonal"
            density="compact"
            class="pc-detail__notice mx-6 mb-4"
          >
            {{ t('pettyCash.detail.waitingVoucherNotice') }}
          </VAlert>

          <VDivider />

          <!--
            Pintunya dari detail.can, yaitu kemampuan yang SAMA dengan yang
            dipakai menu nomor di daftar. Disimpulkan ulang di sini, tombolnya
            akan berbeda dari menunya pada hari salah satunya diperbaiki.

            Namanya ditimpa karena Petty Cash memakai istilahnya sendiri:
            yang diterima di sini uang tunai, bukan berkas.
          -->
          <DocumentDecisionActions
            :can="detail?.can"
            :labels="{
              approve: t('pettyCash.action.approve'),
              reject: t('pettyCash.action.reject'),
              receive: t('pettyCash.action.receive'),
              cancel: t('pettyCash.action.cancel'),
            }"
            :loading="{
              approve: aksiLoading,
              reject: aksiLoading,
              receive: aksiLoading,
              cancel: aksiLoading,
              return: kembaliLoading,
            }"
            :close-label="t('pettyCash.action.close')"
            @act="putuskanDariDetail"
            @close="detailDialog = false"
          />
        </VCard>
      </VDialog>

      <!-- KEMBALIKAN UNTUK REVISI -->
      <DecisionDialog
        v-model="kembaliDialog"
        :title="t('common.revision.dialogTitle', { number: kembaliRow?.petty_cash_number || '-' })"
        :subtitle="t('common.revision.dialogSubtitle')"
        :notes-label="t('common.revision.reasonLabel')"
        :notes-placeholder="t('common.revision.reasonPlaceholder')"
        :confirm-text="t('common.revision.confirmButton')"
        confirm-color="warning"
        :min-length="3"
        :required-message="t('common.revision.reasonRequired')"
        :loading="kembaliLoading"
        @confirm="kembalikanUntukRevisi"
      />

      <!-- AKSI BERKEPUTUSAN -->
      <VDialog
        v-model="aksiDialog"
        max-width="520"
      >
        <VCard>
          <VCardItem>
            <VCardTitle>{{ aksiJudul }}</VCardTitle>

            <VCardSubtitle v-if="aksiAktif">
              {{ aksiAktif.row.petty_cash_number }} — {{ rupiah(aksiAktif.row.total_amount) }}
            </VCardSubtitle>
          </VCardItem>

          <VDivider />

          <VCardText>
            <VTextarea
              v-model="aksiCatatan"
              rows="3"
              :label="aksiWajibCatatan
                ? labelWajib('pettyCash.action.notesRequired')
                : t('pettyCash.action.notes')"
            />
          </VCardText>

          <VDivider />

          <VCardActions>
            <VSpacer />

            <VBtn
              variant="text"
              class="text-none"
              @click="aksiDialog = false"
            >
              {{ t('pettyCash.action.close') }}
            </VBtn>

            <VBtn
              color="primary"
              class="text-none"
              :loading="aksiLoading"
              :disabled="!aksiValid"
              @click="jalankanAksi"
            >
              {{ t('pettyCash.action.confirm') }}
            </VBtn>
          </VCardActions>
        </VCard>
      </VDialog>
    </template>

    <!--
      Pilihan cetak. Hanya satu: menggabungkan bukti pengeluaran claim-claimnya.

      Tanpa pilihan bahasa -- cetakan ini berbahasa Indonesia saja, seperti
      cetakan FPU. Dan buktinya memang milik CLAIM, bukan milik dokumen ini:
      nota serta kuitansinya menempel di claim masing-masing, karena di
      sanalah uangnya dibelanjakan.

      Keterangan soal berkas PDF disebutkan di muka, bukan disembunyikan
      sampai cetakannya jadi: yang mengira seluruh buktinya ikut tercetak
      akan berhenti memeriksa.
    -->
    <AppDialog
      v-model="cetakDialog"
      :title="t('pettyCash.list.print.attachmentTitle')"
      :subtitle="cetakTarget?.petty_cash_number"
      icon="tabler-printer"
      max-width="480"
    >
      <div class="text-body-2 mb-3">
        {{ t('pettyCash.list.print.claimCount', {
          count: cetakTarget?.claim_count ?? 0,
        }) }}

        <template v-if="(cetakTarget?.claim_attachment_count ?? 0) > 0">
          {{ t('pettyCash.list.print.attachmentCount', {
            count: cetakTarget?.claim_attachment_count ?? 0,
          }) }}
        </template>
      </div>

      <!--
        Dokumen claim-nya didahulukan: itu yang paling sering diminta orang
        yang memeriksa, dan buktinya menempel padanya.
      -->
      <VCheckbox
        v-model="cetakDenganClaim"
        :label="t('pettyCash.list.print.claimInclude')"
        density="comfortable"
        hide-details
      />

      <VCheckbox
        v-if="(cetakTarget?.claim_attachment_count ?? 0) > 0"
        v-model="cetakDenganLampiran"
        :label="t('pettyCash.list.print.attachmentInclude')"
        density="comfortable"
        hide-details
        class="mt-1"
      />

      <VAlert
        v-if="cetakDenganClaim"
        type="info"
        variant="tonal"
        density="compact"
        class="mt-3"
      >
        {{ t('pettyCash.list.print.claimNotice') }}
      </VAlert>

      <VAlert
        v-if="cetakDenganLampiran"
        type="info"
        variant="tonal"
        density="compact"
        class="mt-3"
      >
        {{ cetakDenganClaim
          ? t('pettyCash.list.print.bothNotice')
          : t('pettyCash.list.print.attachmentPdfNotice') }}
      </VAlert>

      <template #actions>
        <VBtn
          variant="tonal"
          color="secondary"
          class="text-none"
          @click="cetakDialog = false"
        >
          {{ t('common.actions.cancel') }}
        </VBtn>

        <VBtn
          color="primary"
          class="text-none"
          prepend-icon="tabler-printer"
          @click="konfirmasiCetak"
        >
          {{ t('pettyCash.list.print.attachmentConfirm') }}
        </VBtn>
      </template>
    </AppDialog>
  </div>
</template>

<style scoped>
/*
|--------------------------------------------------------------------------
| Baris yang menunggu tindakan ORANG YANG SEDANG MELIHAT
|--------------------------------------------------------------------------
| Warnanya disamakan dengan daftar FPU: kuning untuk yang menunggu keputusan
| approval, ungu (primary) untuk yang menunggu diterima -- sama dengan
| .ca-row-need-receipt di FPU dan dengan lencana "Uang siap diambil" di sel
| nomor. Biru di FPU milik "menunggu dicairkan", keadaan yang tidak ada di
| Petty Cash. Satu keadaan harus berwarna sama di mana pun ia muncul.
|
| Tidak ada selektor gabungan seperti di FPU: kedua keadaan ini tidak mungkin
| menempel pada baris yang sama, sebab statusnya saling meniadakan.
*/
.pc-row-need-approval {
  background: rgba(var(--v-theme-warning), 0.06);
}

.pc-row-need-receive {
  background: rgba(var(--v-theme-primary), 0.06);
}

.pc-bilah-muat {
  block-size: 4px;
}

/*
| Kotak saringan "hanya yang menunggu approval saya".
|
| Ukurannya disamakan dengan kolom saringan di sebelahnya supaya barisnya
| rata, dan bentuknya disalin dari FPU: satu keadaan yang sama harus terlihat
| sama di mana pun ia muncul.
*/
.pc-approval-filter {
  display: flex;
  align-items: center;
  justify-content: space-between;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 8px;
  gap: 1rem;
  block-size: 100%;
  padding-block: 0.25rem;
  padding-inline: 1rem;
}

/*
|--------------------------------------------------------------------------
| Detail: kepala dialog
|--------------------------------------------------------------------------
| Gradien tipis yang warnanya mengikuti status dokumennya, lalu memudar ke
| tembus pandang pada 70%. Dokumen yang ditolak dan dokumen yang uangnya
| sudah diterima tidak boleh menyambut pembacanya dengan warna yang sama.
*/
.pc-detail__header {
  padding-block: 1.25rem;
  padding-inline: 1.5rem;
}

.pc-detail__header--success {
  background: linear-gradient(135deg, rgba(var(--v-theme-success), 0.14), transparent 70%);
}

.pc-detail__header--warning {
  background: linear-gradient(135deg, rgba(var(--v-theme-warning), 0.14), transparent 70%);
}

.pc-detail__header--error {
  background: linear-gradient(135deg, rgba(var(--v-theme-error), 0.14), transparent 70%);
}

.pc-detail__header--info {
  background: linear-gradient(135deg, rgba(var(--v-theme-info), 0.14), transparent 70%);
}

.pc-detail__header--secondary {
  background: linear-gradient(135deg, rgba(var(--v-theme-secondary), 0.12), transparent 70%);
}

.pc-detail__eyebrow {
  display: inline-flex;
  align-items: center;
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-size: 0.75rem;
  font-weight: 600;
  gap: 0.375rem;
  letter-spacing: 0.06em;
  text-transform: uppercase;
}

.pc-detail__number {
  font-size: 1.375rem;
  font-weight: 700;
  line-height: 1.25;
}

/*
| Kartu nominal melayang di atas gradiennya: berlatar permukaan polos dan
| berbayang tipis, jadi ia terbaca sebagai sesuatu yang diletakkan di sana,
| bukan sebagai bagian dari kepalanya.
*/
.pc-detail__amount {
  border-radius: 10px;
  background: rgb(var(--v-theme-surface));
  box-shadow: 0 2px 8px rgba(var(--v-theme-on-surface), 0.08);
  padding-block: 0.5rem;
  padding-inline: 1rem;
  text-align: end;
}

.pc-detail__amount-label {
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-size: 0.7rem;
  letter-spacing: 0.04em;
  text-transform: uppercase;
}

.pc-detail__amount-value {
  color: rgb(var(--v-theme-primary));
  font-size: 1.25rem;
  font-weight: 700;
  line-height: 1.3;
  white-space: nowrap;
}

/*
|--------------------------------------------------------------------------
| Detail: badan
|--------------------------------------------------------------------------
| Kartu berikon, bukan pasangan label-nilai telanjang. Grid-nya melar
| sendiri: ubin saldo kas kecil hanya ada bagi sebagian orang, dan dengan
| kolom yang dipatok hilangnya ubin itu menyisakan lubang di kanan.
*/
.pc-detail__body {
  padding-block: 1.25rem 1.5rem;
}

/*
| Keterangan di atas kaki keputusan tidak boleh ikut menyusut.
|
| VDialog "scrollable" menjadikan kartunya kolom flex ber-max-height, dan
| setiap anaknya boleh menyusut (flex-shrink bawaannya 1). Ketika isinya
| lebih tinggi daripada layar, peramban membagi penyusutannya ke SEMUA anak
| -- jadi keterangannya ikut dipepat sampai setengah baris dan terpotong,
| bukan hanya badan dialog yang memang punya penggulung sendiri.
|
| Dengan flex: 0 0 auto, yang menyusut tinggal badannya, dan keterangan ini
| selalu terbaca utuh tepat di atas tombol yang sedang dicari pembacanya.
*/
.pc-detail__notice {
  flex: 0 0 auto;
}

.pc-detail__grid {
  display: grid;
  gap: 0.75rem;
  grid-template-columns: repeat(auto-fit, minmax(13.5rem, 1fr));
}

.pc-detail__field {
  display: flex;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 10px;
  gap: 0.625rem;
  padding-block: 0.625rem;
  padding-inline: 0.75rem;
}

.pc-detail__field .v-icon {
  color: rgba(var(--v-theme-primary), 0.75);
  margin-block-start: 0.125rem;
}

.pc-detail__field--lebar {
  grid-column: 1 / -1;
}

.pc-detail__field-body {
  min-inline-size: 0;
}

.pc-detail__label {
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-size: 0.7rem;
  font-weight: 600;
  letter-spacing: 0.04em;
  text-transform: uppercase;
}

.pc-detail__value {
  font-size: 0.9rem;
  font-weight: 500;
  overflow-wrap: anywhere;
}

.pc-detail__meta {
  color: rgba(var(--v-theme-on-surface), 0.55);
  font-size: 0.75rem;
}

.pc-detail__note {
  border-radius: 10px;
  background: rgba(var(--v-theme-on-surface), 0.04);
  padding-block: 0.75rem;
  padding-inline: 1rem;
}

.pc-detail__note-text {
  font-size: 0.9rem;
  overflow-wrap: anywhere;
  white-space: pre-line;
}

.pc-detail__section-title {
  display: flex;
  align-items: center;
  color: rgba(var(--v-theme-on-surface), 0.85);
  font-size: 0.95rem;
  font-weight: 700;
  gap: 0.5rem;
  margin-block: 1.5rem 0.75rem;
}

.pc-detail__section-title .v-icon {
  color: rgba(var(--v-theme-primary), 0.8);
}

/*
| Petunjuk klik. Diberi jarak bawah sendiri, bukan menumpang jarak judul
| bagian di atasnya: judulnya kini memuat tombol Buka semua, dan jarak yang
| dibagi dua membuat petunjuknya menempel pada tombol itu.
*/
.pc-detail__hint {
  display: flex;
  align-items: center;
  color: rgba(var(--v-theme-on-surface), 0.55);
  font-size: 0.75rem;
  gap: 0.25rem;
  margin-block-end: 0.5rem;
}

/*
|--------------------------------------------------------------------------
| Detail: tabel claim
|--------------------------------------------------------------------------
*/
.pc-detail__table {
  overflow-x: auto;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 10px;
}

.pc-detail__col-open {
  inline-size: 2.5rem;
}

.pc-detail__col-subject {
  min-inline-size: 12.5rem;
  max-inline-size: 22.5rem;
  white-space: normal;
}

.pc-detail__amount-cell {
  font-variant-numeric: tabular-nums;
}

/*
| HANYA claim yang punya rincian yang berperilaku seperti tombol. Kursor
| penunjuk pada baris yang tidak melakukan apa-apa saat ditekan adalah janji
| yang tidak ditepati.
*/
.pc-detail__row {
  cursor: pointer;
}

.pc-detail__row:hover {
  background: rgba(var(--v-theme-on-surface), 0.04);
}

/*
| Baris claim yang rinciannya terbuka tidak diberi garis bawah: garisnya akan
| memisahkan claim dari isinya sendiri, dan yang terbaca lalu dua baris yang
| tidak berhubungan.
*/
.pc-detail__row--open > td {
  border-block-end: none !important;
}

.pc-detail__chevron {
  opacity: 0.6;
  transition: transform 0.2s ease;
}

.pc-detail__chevron--open {
  opacity: 1;
  transform: rotate(90deg);
}

/*
|--------------------------------------------------------------------------
| Detail: rincian item
|--------------------------------------------------------------------------
| Kotaknya sama dengan pc-detail__quote -- berlatar redup, bergaris tepi
| kiri. Bentuknya sengaja sama dengan rincian di PettyCashForm: orang yang
| baru saja memilih claim di formulir membaca kembali hal yang sama di sini,
| dan dua bentuk berbeda untuk isi yang sama membuatnya mengira isinya
| berbeda.
*/
.pc-detail__items > td {
  block-size: auto !important;
}

.pc-detail__items-cell {
  padding-block: 0 0.75rem !important;
}

.pc-detail__items-box {
  border-inline-start: 3px solid rgba(var(--v-theme-primary), 0.35);
  border-radius: 0 6px 6px 0;
  background: rgba(var(--v-theme-on-surface), 0.04);
  padding-block: 0.5rem;
  padding-inline: 0.75rem;
}

.pc-detail__item {
  display: flex;
  align-items: baseline;
  gap: 0.75rem;
  font-size: 0.8rem;
  line-height: 1.6;
}

.pc-detail__item-date {
  flex: 0 0 auto;
  color: rgba(var(--v-theme-on-surface), 0.55);
  min-inline-size: 5.75rem;
}

/*
| Satu-satunya yang boleh membungkus, dan satu-satunya yang melar. Nominal di
| ujung kanan dengan begitu berhenti tepat di bawah total claimnya -- jumlah
| dan rinciannya bisa dicocokkan tanpa memindahkan mata.
*/
.pc-detail__item-name {
  flex: 1 1 auto;
  min-inline-size: 0;
  white-space: normal;
}

/*
| Kategori diberi latar sendiri, bukan hanya warna teks yang lain: ia duduk
| di antara dua keterangan yang sama-sama teks biasa, dan tanpa batas yang
| terlihat ketiganya terbaca sebagai satu kalimat yang terputus-putus.
*/
.pc-detail__item-cat {
  flex: 0 1 auto;
  border-radius: 4px;
  background: rgba(var(--v-theme-on-surface), 0.08);
  color: rgba(var(--v-theme-on-surface), 0.75);
  font-size: 0.72rem;
  padding-block: 0.0625rem;
  padding-inline: 0.375rem;
  white-space: nowrap;
}

.pc-detail__item-amount {
  flex: 0 0 auto;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.pc-detail__item--total {
  margin-block-start: 0.25rem;
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  font-weight: 600;
  padding-block-start: 0.25rem;
}

/*
|--------------------------------------------------------------------------
| Detail: garis waktu approval
|--------------------------------------------------------------------------
*/
.pc-detail__timeline {
  justify-content: start;
  padding-block-start: 0.25rem;
}

.pc-detail__quote {
  border-inline-start: 3px solid rgba(var(--v-theme-primary), 0.35);
  background: rgba(var(--v-theme-on-surface), 0.04);
  font-size: 0.85rem;
  padding-block: 0.375rem;
  padding-inline: 0.625rem;
  white-space: pre-line;
}

/* Nomor dokumen kini pembuka menu aksi, bukan sekadar tulisan. */
.pc-number-action {
  align-items: flex-start;
  padding: 2px 4px;
  border: 0;
  border-radius: 5px;
  margin-inline: -4px;
  background: none;
  color: inherit;
  cursor: pointer;
  font: inherit;
  text-align: start;
}

/* Cincin fokus hanya untuk keyboard; klik tetap tanpa bingkai. */
.pc-number-action:focus-visible {
  outline: 2px solid rgb(var(--v-theme-primary));
  outline-offset: 2px;
}

/*
 * Perihal bisa panjang. Dibiarkan turun ke bawah, bukan mendorong kolom lain
 * keluar layar -- pelajaran dari nama item Goods Receipt.
 */
.pc-subject {
  inline-size: 100%;
  min-inline-size: 180px;
  overflow-wrap: anywhere;
  white-space: normal;
}

/*
| Tabel daftar: selebar layar, tanpa gulir ke kanan.
|
| Sel kini dua baris (isi + keterangan kecil), jadi tinggi baku 48px Vuetify
| diganti bantalan atas-bawah supaya keterangannya tidak menempel ke garis.
*/
.pc-tabel.v-table > .v-table__wrapper > table > tbody > tr > td {
  block-size: auto;
  padding-block: 10px;
}

.pc-tabel .pc-sel-pemohon {
  min-inline-size: 200px;
}

.pc-tabel .pc-kol-no {
  inline-size: 3rem;
}

/*
| Ponsel: enam kolom pun tidak muat di 390px, jadi barisnya ditumpuk.
|
|   No  Nomor ............ Status
|       Perihal (selebar kartu)
|       Pemohon ........... Total
|
| Kepala tabel disembunyikan; setiap sel sudah membawa keterangannya sendiri
| (tanggal · cabang di bawah perihal, "n claim" di bawah total).
*/
@media (max-width: 599.98px) {
  .pc-tabel thead {
    display: none;
  }

  .pc-tabel.v-table > .v-table__wrapper > table > tbody > tr {
    display: grid;
    align-items: start;
    gap: 6px 12px;
    grid-template-areas:
      "no nomor status"
      "no perihal perihal"
      "no pemohon total";
    grid-template-columns: auto minmax(0, 1fr) auto;
    padding-block: 12px;
    padding-inline: 16px;
  }

  .pc-tabel.v-table > .v-table__wrapper > table > tbody > tr:not(:last-child) {
    border-block-end: thin solid rgba(var(--v-border-color), var(--v-border-opacity));
  }

  .pc-tabel.v-table > .v-table__wrapper > table > tbody > tr > td {
    display: block;
    padding: 0;
    border-block-end: none;
  }

  .pc-tabel .pc-sel-no {
    grid-area: no;
    inline-size: auto;
    min-inline-size: 1.5rem;
  }

  .pc-tabel .pc-sel-nomor { grid-area: nomor; }
  .pc-tabel .pc-sel-perihal { grid-area: perihal; min-inline-size: 0; }
  .pc-tabel .pc-sel-pemohon { grid-area: pemohon; min-inline-size: 0; }
  .pc-tabel .pc-sel-total { grid-area: total; }

  .pc-tabel .pc-sel-status {
    grid-area: status;
    justify-self: end;
  }

  .pc-tabel .pc-sel-status > div {
    justify-content: flex-end;
  }

  .pc-tabel.v-table > .v-table__wrapper > table > tbody > tr.pc-baris-kosong {
    display: block;
  }
}

/* Subtitle halaman boleh membungkus, bukan dipotong elipsis. */
.pc-header :deep(.v-card-subtitle) {
  overflow: visible;
  line-height: 1.5;
  text-overflow: clip;
  white-space: normal;
}

.pc-header__text {
  flex: 1 1 320px;
  min-inline-size: 0;
  max-inline-size: 760px;
}
</style>
