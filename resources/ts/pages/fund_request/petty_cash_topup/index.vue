<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import axios from '@axios'
import {
  closeAlert,
  showConfirmAlert,
  showErrorToast,
  showLoadingAlert,
  showSuccessToast,
} from '@/utils/alert'
import { getApiErrorMessage, getApiSuccessMessage } from '@/utils/apiHelper'
import { approvalStatusColor } from '@/utils/approvalStatus'
import { documentStatusColor } from '@/utils/documentStatus'
import { usePolling } from '@core/composable/usePolling'
import { useNotificationRefresh } from '@core/composable/useNotificationRefresh'
import { useDebouncedSearch } from '@core/composable/useDebouncedSearch'
import { useRefreshStamp } from '@core/composable/useRefreshStamp'
import type { OpsiMuat } from '@core/composable/useRefreshStamp'
import { usePermissionStore } from '@/stores/permission'
import { useNavigationStore } from '@/stores/navigation'
import PettyCashBalancePanel from '@/components/petty-cash/PettyCashBalancePanel.vue'
import DecisionDialog from '@/components/approval/DecisionDialog.vue'
import RevisionHistory from '@/components/fund_request/RevisionHistory.vue'
import DocumentDecisionActions from '@/components/fund_request/DocumentDecisionActions.vue'
import type { DecisionKind } from '@/components/fund_request/decision'
import type { RevisionEntry } from '@/components/fund_request/revision'
import { LOCALE_ANGKA } from '@/utils/numberFormatter'
import { useDialogDatePicker } from '@core/composable/useDialogDatePicker'

/*
|--------------------------------------------------------------------------
| Top Up Petty Cash
|--------------------------------------------------------------------------
| Formulirnya hanya menanyakan cabang, tanggal, dan keterangan. NOMINALNYA
| TIDAK DIISI PEMOHON -- ia dihitung sistem dari plafon dikurangi saldo, dan
| diperlihatkan sebelum tombol disimpan ditekan.
|
| Angka yang baru muncul sesudah menyimpan adalah angka yang tidak pernah
| disetujui siapa pun dengan sadar, jadi ia diperlihatkan lebih dulu.
|--------------------------------------------------------------------------
*/

interface Kemampuan {
  update: boolean
  delete: boolean
  submit: boolean
  cancel: boolean

  /*
  | Tiga pintu di MEJA APPROVER, masing-masing dengan kuncinya sendiri.
  |
  | Syaratnya kebetulan sama persis hari ini, tetapi masing-masing tetap
  | disebut server tersendiri: tombol yang menumpang kunci tetangganya
  | akan hilang tanpa galat apa pun pada hari syaratnya berubah.
  */
  approve: boolean
  reject: boolean
  return: boolean
}

interface TopupRow {
  public_id: string
  topup_number: string
  date: string | null

  /*
  | Rentang tanggal yang jadi DASAR pengajuannya: petty cash yang uangnya
  | diterima di antara keduanya. Null pada dokumen yang dibuat sebelum
  | rentangnya mulai direkam -- itu berarti "tidak pernah dicatat", bukan
  | "rentangnya kosong", dan layar membedakan keduanya.
  */
  basis_from: string | null
  basis_to: string | null

  /* Kapan dokumennya DIBUAT, bukan kapan diajukan. */
  created_at: string | null

  subject: string | null
  branch: string | null
  branch_id: number
  ceiling_amount: number
  balance_before: number
  amount: number
  status: string

  /* Berapa kali dokumennya pernah dikembalikan untuk direvisi. */
  revision_count: number

  requester: string | null
  final_approved_by: string | null

  /*
  | Jurnal Umum yang sudah menarik dokumen ini, bila ada.
  |
  | null berarti belum pernah ditarik, ATAU jurnalnya sudah ditolak/dibatalkan
  | -- server sudah menyaringnya, jadi layar tidak perlu memeriksa statusnya
  | lagi. Keberadaannya saja sudah berarti "dokumen ini sedang dipegang
  | pembukuan".
  */
  journal_voucher: PenandaJurnal | null

  /* Ada atau tidak ada bukti. Nama berkasnya hanya di detail. */
  attachment_count: number

  can: Kemampuan
}

/*
| Sekadar nomor dan statusnya.
|
| Kalimatnya disusun layar, bukan server: ia berbeda menurut bahasa, dan
| yang diputuskan server adalah faktanya.
*/
interface PenandaJurnal {
  number: string | null
  status: string | null
}

interface LampiranTopup {
  id: number
  filename: string
  original_filename: string | null
  mime_type: string | null
  file_size: number
  url: string | null
  uploaded_by_name: string | null
  uploaded_at: string | null
}

interface BarisApproval {
  step_order: number
  label: string | null
  approver_type: string | null
  approver_name: string | null
  approval_mode: string | null
  status: string
  approved_at: string | null
  rejected_at: string | null
  notes: string | null
}

/*
| Satu petty cash yang jatuh di dalam rentang dasarnya.
|
| DISUSUN ULANG oleh server dari rentang yang tersimpan, bukan salinan beku
| -- lihat keterangan basis_documents di show(). Karena itu layar menyebutnya
| keterangan, bukan rincian.
*/
interface DokumenDasar {
  id: number
  public_id: string
  petty_cash_number: string
  date: string | null
  received_at: string | null
  department: string
  department_name: string
  department_id: number | null
  requester: string
  received_by_name: string
  total_amount: number
  claim_count: number
}

interface DetailTopup extends TopupRow {
  department: string | null
  notes: string | null
  rejection_notes: string | null
  cancellation_notes: string | null

  /*
  | Saldo SEKARANG, berdampingan dengan saldo saat diajukan. Kalau keduanya
  | berbeda, ada pencairan di antaranya -- dan uang yang dikirim nanti tidak
  | akan mengembalikan saldo tepat ke plafon. Penyetujunya harus melihat itu
  | sebelum menekan Setujui, bukan menemukannya belakangan.
  */
  balance_now: number | null

  submitted_at: string | null
  final_approved_at: string | null

  /*
  | Kapan saldo plafon benar-benar diisi dari dokumen ini. NULL pada dokumen
  | APPROVED berarti Jurnal Umum atasnya belum disetujui, jadi uangnya belum
  | masuk kas kecil.
  */
  credited_at: string | null

  approvals: BarisApproval[]

  /* Seluruh putaran revisi, terbaru lebih dulu. */
  revisions: RevisionEntry[]

  /* Putaran yang belum ditutup; null bila dokumennya tidak sedang direvisi. */
  revision_open: RevisionEntry | null

  /*
  | Nama di balik setiap peristiwa. Hanya show() yang membawanya -- di daftar
  | ketiganya relasi, dan daftar 100 baris tidak membayar kueri untuk kolom
  | yang tidak ditampilkan.
  */
  submitted_by_name: string | null
  rejected_at: string | null
  rejected_by_name: string | null
  cancelled_at: string | null
  cancelled_by_name: string | null

  /*
  | Petty cash yang jatuh di dalam rentangnya.
  |
  | null berarti rentangnya memang tidak pernah direkam; [] berarti
  | rentangnya ada tetapi tidak satu dokumen pun jatuh di dalamnya. Dua
  | keadaan yang berbeda, dan layar mengatakannya dengan kalimat berbeda.
  */
  basis_documents: DokumenDasar[] | null

  /* Daftar namanya; di daftar hanya ada angkanya. */
  attachments: LampiranTopup[]
}

interface KeadaanKas {
  ceiling_amount: number
  balance: number
  amount: number | null
  warning_percentage: number
  warning_threshold: number
  below_warning: boolean
  running_topup: { public_id: string; topup_number: string; status: string } | null
}

const { t, locale } = useI18n()
const permissionStore = usePermissionStore()

/*
| Penanda wajib isi, ditempelkan ke teks labelnya. Lihat layar Other Payment: isian
| yang dibungkus AppDateTimePicker tidak meneruskan slot label, jadi hanya
| lewat teks penandanya bisa seragam di seluruh isian.
*/
const labelWajib = (kunci: string): string => `${t(kunci)} *`

/*
| Kalender untuk isian tanggal YANG BERADA DI DALAM DIALOG.
|
| position: 'below' bawaan flatpickr tidak cukup di sini. flatpickr
| menempelkan kalendernya ke <body> lalu memposisikannya dengan koordinat
| DOKUMEN, sedangkan Vuetify mengunci gulir halaman dengan membuat <html>
| position:fixed dan menggesernya sejauh halaman sudah tergulir. Titik nol
| dokumen ikut bergeser; kalendernya mendarat sejauh itu dari tempatnya --
| menimpa isi dialog, dan pada halaman yang tergulir jauh terdorong keluar
| layar.
|
| useDialogDatePicker memasangnya dengan koordinat LAYAR. Sudah dipakai
| Perdin, FPU, dan Realisasi untuk persoalan yang sama persis.
*/
const { dialogDateConfig } = useDialogDatePicker()

const konfigTanggalDialog = dialogDateConfig()

const ENDPOINT = '/fund-request/petty-cash-topup'

const navigationStore = useNavigationStore()

const rows = ref<TopupRow[]>([])
const loading = ref(false)

/*
|--------------------------------------------------------------------------
| Jam penyegaran daftar
|--------------------------------------------------------------------------
| Penyegaran senyap tidak memasang bilah pemuatan, jadi tanpa penanda apa pun
| pembacanya tidak punya cara tahu angka di layar itu per kapan. Jamnya hanya
| maju bila jawaban server benar-benar masuk; gagal menyegarkan membekukannya
| dan kepala tabel langsung mengatakan datanya sudah basi.
|--------------------------------------------------------------------------
*/
const { disegarkanPada, gagalBeruntun, jamSegar, tandaiBerhasil, tandaiGagal } = useRefreshStamp()
const holderBranchIds = ref<number[]>([])
const branchNames = ref<Record<number, string>>({})

/*
| Cabang pegangan akun ini, BESERTA ada tidaknya plafon.
|
| Berbeda dari holderBranchIds yang hanya memuat cabang berplafon: yang ini
| memuat seluruhnya. Cabang yang plafonnya belum diatur tetap tampil sebagai
| pilihan, ditandai, lalu diterangkan -- karena menghilangkannya membuat
| pemegang kas kecil beberapa cabang tidak bisa membedakan "plafonnya belum
| diatur" dari "cabang itu memang bukan pegangan saya".
*/
interface CabangPemegang {
  id: number
  name: string
  has_ceiling: boolean
}

/* Keterangan yang menyertai daftar, di luar baris-barisnya. */
interface MetaDaftar {
  scope?: string
  from?: number
  holder_branch_ids?: number[]
  holder_branches?: CabangPemegang[]
  ceiling_branches?: string[]
}

const holderBranches = ref<CabangPemegang[]>([])

const filter = reactive({
  search: '',
  status: null as string | null,
  branch: null as number | null,
  dateFrom: '' as string,
  dateTo: '' as string,
})

/*
|--------------------------------------------------------------------------
| Saringan yang tampil mengikuti cakupan permission view
|--------------------------------------------------------------------------
| Isian saringan hanya berguna bila cakupannya memang memuat lebih dari satu
| nilai pada dimensi itu. Menyaring cabang pada akun yang cakupannya hanya
| satu cabang bukan sekadar mubazir -- ia memberi kesan ada data lain di
| balik isian itu, lalu memulangkan daftar kosong yang terbaca seperti
| kerusakan.
|
|   OWN_DATA        dokumen sendiri saja   -> tanpa saringan cabang
|   OWN_CABANG      satu cabang, satu dept -> tanpa saringan cabang
|   OWN_DEPARTMENT  satu dept, SEMUA cabang-> dengan saringan cabang
|   ALL             seluruhnya             -> dengan saringan cabang
|
| CABANG SAJA. Modul ini tidak punya saringan department: satu cabang hanya
| punya satu plafon kas kecil dan plafon itu selalu Finance, jadi isiannya
| hanya pernah punya satu nilai untuk dipilih.
|
| Ini penampilan, BUKAN penjagaan. Yang menjaga adalah cakupan di server;
| mengirim cabang secara paksa dari luar layar tetap hanya mempersempit
| apa yang sudah boleh dilihat.
|--------------------------------------------------------------------------
*/
const cakupanLihat = ref<string>('NONE')

const adaFilterCabang = computed(() => cakupanLihat.value === 'OWN_DEPARTMENT'
  || cakupanLihat.value === 'ALL')

/*
| Nomor baris pertama halaman ini, datang dari server. Tidak dihitung
| sendiri dari currentPage x rowPerPage: kedua angka itu berubah lebih dulu
| daripada daftarnya, jadi sekejap sesudah berpindah halaman nomornya akan
| menunjuk halaman yang belum tiba.
*/
const nomorAwal = ref(0)

/* Cabang berplafon hidup; dipakai menjelaskan tombol yang tidak ada. */
const ceilingBranches = ref<string[]>([])

/*
| Halaman dipisahkan dari saringan: mengubah saringan mengembalikan daftar ke
| halaman pertama, berpindah halaman tidak menyentuh saringannya.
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

const canView = computed(() => permissionStore.can('petty_cash_topup.view'))

/*
| Panel saldo: izinnya petty_cash.view_balance, bukan izin melihat daftar ini.
| Lihat keterangan di daftar Petty Cash.
*/
const bolehLihatSaldo = computed(() => permissionStore.can('petty_cash.view_balance'))

const punyaIzinBuat = computed(() => permissionStore.can('petty_cash_topup.create'))

const canExport = computed(() => permissionStore.can('petty_cash_topup.export'))

const canCreate = computed(
  () => punyaIzinBuat.value && holderBranchIds.value.length > 0,
)

/*
| BELUM ADA JAWABANNYA SAMPAI DAFTARNYA SELESAI DIMUAT.
|
| holderBranchIds dan ceilingBranches sama-sama datang dari jawaban daftar.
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
| Dua sebab berbeda dengan jalan keluar yang berbeda: izinnya diurus di Role
| Permission, plafonnya di master plafon.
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
  'REJECTED',
  'CANCELLED',
]

const statusOptions = computed(() =>
  STATUS_LIST.map(s => ({ value: s, title: t(`pettyCash.status.${s}`) })),
)

const rupiah = (nilai: number | null | undefined): string =>
  new Intl.NumberFormat(LOCALE_ANGKA, { maximumFractionDigits: 0 }).format(Number(nilai ?? 0))

/*
| Tanggal hari ini menurut jam SETEMPAT.
|
| toISOString() memberi tanggal UTC. Di WIB, sebelum pukul 07:00 ia memberi
| tanggal KEMARIN -- formulir yang dibuka pagi-pagi terisi tanggal kemarin,
| dan tidak ada yang akan mencurigainya sampai dokumennya sudah jadi.
*/
const tanggalHariIni = (): string => {
  const kini = new Date()
  const bulan = String(kini.getMonth() + 1).padStart(2, '0')
  const hari = String(kini.getDate()).padStart(2, '0')

  return `${kini.getFullYear()}-${bulan}-${hari}`
}

const tanggal = (nilai: string | null): string => {
  if (!nilai)
    return '-'

  return new Date(nilai).toLocaleDateString('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
  })
}

/* Peta warna status dokumen bersama -- lihat utils/documentStatus.ts. */
const warnaStatus = documentStatusColor

const labelStatus = (status: string): string => {
  const kunci = `pettyCash.status.${status}`
  const hasil = t(kunci)

  return hasil === kunci ? status : hasil
}

/*
| Keterangan di luar baris: cakupan, cabang pegangan, cabang berplafon, dan
| nomor baris pertama halaman ini.
|
| Dipisahkan dari fetchRows() bukan sekadar demi kerapian. Setiap penampung di
| sini punya nilai bakunya sendiri untuk dipakai bila kuncinya tidak ada, dan
| deretan nilai baku itu menumpuk di dalam satu fungsi yang sudah mengurus
| permintaan, penguraian halaman, dan penanganan galat sekaligus -- sampai
| pemeriksa kerumitan menolaknya.
*/
const bacaMeta = (meta?: MetaDaftar): void => {
  holderBranchIds.value = meta?.holder_branch_ids ?? []
  holderBranches.value = meta?.holder_branches ?? []
  ceilingBranches.value = meta?.ceiling_branches ?? []
  cakupanLihat.value = String(meta?.scope ?? 'NONE')
  nomorAwal.value = Number(meta?.from ?? 0)
}

/*
| Saringan yang sedang aktif, dirangkai jadi parameter permintaan.
|
| Diangkat dari fetchRows() supaya export memakai penyaring yang SAMA, bukan
| salinannya: dua salinan akan berpisah jalan pada suntingan berikutnya, dan
| selisihnya muncul sebagai berkas yang isinya tidak sama dengan yang
| terlihat di layar -- tanpa galat apa pun yang menunjukkannya.
|
| Halamannya sengaja TIDAK di sini: export tidak berhalaman.
*/
const penyaringDaftar = (): Record<string, unknown> => ({
  search: filter.search || undefined,
  status: filter.status || undefined,
  branch: filter.branch || undefined,
  date_from: filter.dateFrom || undefined,
  date_to: filter.dateTo || undefined,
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
      t('pettyCash.topup.export.loading'),
      t('common.alert.pleaseWait'),
    )

    const response = await axios.get('/fund-request/petty-cash-topup/export-excel', {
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
      : 'Top_Up_Petty_Cash.xlsx'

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
      text: t('pettyCash.topup.export.success'),
    })
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: t('pettyCash.topup.export.failed'),
    })
  }
  finally {
    sedangExport.value = false
  }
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
      params: {
        ...penyaringDaftar(),
        page: currentPage.value,
        per_page: rowPerPage.value,
      },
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
    /*
    | Senyap hanya berlaku untuk pengumumannya, bukan untuk kegagalannya:
    | kegagalan pertama dalam satu rentetan tetap diberitahukan, sisanya
    | ditahan supaya tab yang ditinggal berjam-jam tidak menumpuk toast.
    |
    | Daftarnya sendiri TIDAK dikosongkan: data yang masih terbaca lebih
    | berguna daripada tabel yang mendadak kosong, dan basinya sudah ditandai
    | jam penyegaran di kepala tabel.
    */
    if (nomorPermintaan !== nomorPermintaanDaftar)
      return

    if (tandaiGagal(diam)) {
      showErrorToast({
        title: t('common.alert.error'),
        text: getApiErrorMessage(error, t('pettyCash.topup.loadFailed')),
      })
    }
  }
  finally {
    if (nomorPermintaan === nomorPermintaanDaftar && !diam)
      loading.value = false

    /* Lihat keterangan daftarPernahDimuat di halaman Petty Cash. */
    daftarPernahDimuat.value = true
  }
}

/*
| Penyegaran berkala, senyap.
|
| Pemuatan pertama sudah dikerjakan onMounted, dan di sana ia bersyarat --
| pembaca tanpa izin lihat tidak meminta apa-apa. Dibiarkan segera di sini,
| permintaannya berangkat dua kali setiap halaman dibuka.
*/
/*
| Jalur cepat: lonceng notifikasi yang menyegarkan daftar ini.
|
| Begitu ada kabar baru untuk modul ini, daftarnya ikut disegarkan -- senyap,
| dalam hitungan detik, tanpa halaman ini ikut bertanya ke server sesering
| loncengnya. Kode modulnya yang diminta, bukan nama event-nya; lihat
| useNotificationRefresh untuk alasannya.
*/
useNotificationRefresh('petty_cash_topup', () => fetchRows({ diam: true }))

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
  immediate: false,
})

/*
| Menyaring sewaktu berada di halaman 3 bisa menghasilkan daftar kosong yang
| terbaca seperti "tidak ada datanya", padahal datanya ada di halaman 1.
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
  filter.dateFrom = ''
  filter.dateTo = ''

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

const branchFilterOptions = computed(() =>
  Object.entries(branchNames.value)
    .map(([id, nama]) => ({ value: Number(id), title: nama }))
    .sort((a, b) => a.title.localeCompare(b.title)),
)

/*
| Namanya diambil dari jawaban server lebih dulu, baru dari daftar cabang.
| Keduanya disebut karena yang kedua datang dari permintaan terpisah yang bisa
| saja gagal -- dan isian cabang tidak boleh berubah jadi deretan angka hanya
| karena satu permintaan pelengkap tidak sampai.
*/
const holderBranchOptions = computed(() =>
  holderBranches.value.map(cabang => ({
    value: cabang.id,
    title: cabang.name || branchNames.value[cabang.id] || String(cabang.id),
    has_ceiling: cabang.has_ceiling,
  })),
)

/*
|--------------------------------------------------------------------------
| Detail
|--------------------------------------------------------------------------
| show() SUDAH ADA sejak awal dan sudah membawa rantai approval, catatan,
| serta saldo sekarang -- tetapi tidak ada satu pun layar yang memanggilnya.
| Dua kunci bahasa topup.detail.balanceNow dan balanceDrift bahkan sudah
| tertulis dan tidak pernah terpakai: layarnya memang direncanakan, lalu
| tidak jadi dibuat.
|
| Akibatnya penyetuju menekan Setujui tanpa pernah melihat rantai approval
| maupun peringatan saldo yang disiapkan khusus untuknya.
|--------------------------------------------------------------------------
*/
const detailDialog = ref(false)
const detailLoading = ref(false)
const detail = ref<DetailTopup | null>(null)

const openDetail = async (publicId: string): Promise<void> => {
  detail.value = null
  detailDialog.value = true
  detailLoading.value = true

  try {
    const jawaban = await axios.get(`${ENDPOINT}/${publicId}`, {
      headers: { Accept: 'application/json' },
    })

    detail.value = (jawaban.data?.data ?? null) as DetailTopup | null
  }
  catch (error: unknown) {
    detailDialog.value = false

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('pettyCash.topup.loadFailed')),
    })
  }
  finally {
    detailLoading.value = false
  }
}

/*
| Saldo sudah turun lagi sejak pengajuannya dibuat. Dihitung di sini, bukan
| ditanyakan ke server: keduanya sudah ada di tangan, dan selisih yang
| dihitung dua kali di dua tempat adalah selisih yang bisa menjawab berbeda.
*/
/*
|--------------------------------------------------------------------------
| Bilah plafon di dialog detail
|--------------------------------------------------------------------------
| Bahasa yang SAMA dengan papan di formulir pengajuan, dan itu disengaja:
| orang yang pernah mengajukan sudah membaca gambar ini sekali, dan tidak
| perlu mempelajarinya lagi saat memeriksa dokumennya.
|
| Landasannya plafon. Ruas hijau saldo saat diajukan, ruas bergaris nominal
| yang akan ditambahkan -- dan keduanya PERSIS memenuhi landasannya, karena
| memang begitulah nominalnya dihitung server. Aturan pokok modul ini
| terbaca dari gambarnya, tanpa seorang pun harus menjumlahkan dua angka.
*/
const detailPersenSaldo = computed<number>(() => {
  const plafon = Number(detail.value?.ceiling_amount) || 0

  if (plafon <= 0)
    return 0

  const saldo = Number(detail.value?.balance_before) || 0

  return Math.min(100, Math.max(0, (saldo / plafon) * 100))
})

const detailPersenTopup = computed<number>(() => {
  const plafon = Number(detail.value?.ceiling_amount) || 0

  if (plafon <= 0)
    return 0

  const nominal = Number(detail.value?.amount) || 0

  /* Tidak boleh menonjol keluar landasannya walau angkanya dibulatkan. */
  return Math.min(100 - detailPersenSaldo.value, Math.max(0, (nominal / plafon) * 100))
})

const saldoTurun = computed<boolean>(() => {
  const d = detail.value

  if (!d || d.balance_now === null)
    return false

  return Number(d.balance_now) < Number(d.balance_before)
})

/*
|--------------------------------------------------------------------------
| Periode dasar di modal detail
|--------------------------------------------------------------------------
| TIGA keadaan, bukan dua, dan membedakannya adalah seluruh gunanya:
|
|   null      -> rentangnya tidak pernah dicatat (dokumen lama)
|   []        -> rentangnya ada, tidak satu dokumen pun jatuh di dalamnya
|   berisi    -> rentangnya ada dan ada isinya
|
| Dua yang pertama sama-sama "daftarnya kosong" bila diperlakukan apa adanya,
| dan menyatukannya membuat dokumen lama terbaca seolah periodenya memang
| tidak berisi apa-apa -- tuduhan yang tidak pernah dibuat siapa pun.
*/
const adaRentangDasar = computed<boolean>(
  () => !!detail.value?.basis_from && !!detail.value?.basis_to,
)

const dokumenDasar = computed<DokumenDasar[]>(
  () => detail.value?.basis_documents ?? [],
)

const jumlahDasar = computed<number>(
  () => dokumenDasar.value.reduce(
    (jumlah, baris) => jumlah + Number(baris.total_amount || 0),
    0,
  ),
)

/*
| Apakah jumlah daftarnya sama dengan nominal yang tersimpan.
|
| Keduanya memang tidak dijamin sama: nominalnya dihitung dari plafon
| dikurangi saldo, daftarnya dari rentang yang dipilih. Sama berarti
| rentangnya memang menutup persis belanja yang belum diganti; berbeda
| berarti ada pencairan di luar rentangnya, atau ada dokumen yang masuk
| sesudah pengajuannya dibuat.
|
| Yang mana pun, itu harus TERBACA -- bukan disimpulkan sendiri oleh yang
| menyetujui dengan menjumlah kolom di kepalanya.
*/
const dasarCocok = computed<boolean>(
  () => Math.abs(jumlahDasar.value - Number(detail.value?.amount || 0)) < 1,
)

/*
| Saldonya BERGESER sejak dokumennya diajukan -- ke arah mana pun.
|
| Dibedakan dari saldoTurun, yang khusus memicu peringatan "uangnya tidak
| akan mengembalikan saldo tepat ke plafon". Yang ini lebih luas, dan
| sengaja: saldo yang NAIK sejak pengajuan dibuat justru membuat nominal
| yang sudah dibekukan MELEBIHI kekurangannya, dan kiriman sebesar itu
| akan melewati plafon. Jarang -- hanya lewat penyesuaian saldo manual --
| tetapi menyembunyikannya berarti angka yang ditampilkan memilih-milih
| kapan mau jujur.
*/
/*
| Label ruas bergaris di bilahnya, mengikuti NASIB dokumennya.
|
| Penentunya credited_at, BUKAN statusnya. Sejak pengisian saldo dipindahkan
| ke Jurnal Umum, "disetujui penuh" tidak lagi berarti uangnya sudah masuk:
| dokumen APPROVED yang jurnalnya belum terbit masih menunggu, persis seperti
| dokumen yang approvalnya belum tuntas. Membaca status saja akan menuliskan
| "sudah ditambah" di atas saldo yang belum bergerak.
|
| Yang ditolak atau dibatalkan tidak akan pernah terisi, dan itu tetap
| dijawab oleh statusnya -- keduanya memang tidak punya credited_at.
*/
const labelRuasTopup = computed<string>(() => {
  const status = detail.value?.status

  if (detail.value?.credited_at)
    return t('pettyCash.topup.detail.added')

  if (status === 'REJECTED' || status === 'CANCELLED')
    return t('pettyCash.topup.detail.notAdded')

  return t('pettyCash.topup.form.willAdd')
})

const saldoBergeser = computed<boolean>(() => {
  const d = detail.value

  if (!d || d.balance_now === null)
    return false

  return Number(d.balance_now) !== Number(d.balance_before)
})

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

/* Sepasang dengan approvalStatusColor(): warna dan ikonnya satu bahasa. */
const ikonStatusApproval = (status?: string | null): string => {
  const peta: Record<string, string> = {
    APPROVED: 'tabler-check',
    REJECTED: 'tabler-x',
    WAITING: 'tabler-clock',
    PENDING: 'tabler-dots',
    SKIPPED: 'tabler-arrow-right',
  }

  return peta[String(status ?? '').toUpperCase()] ?? 'tabler-point'
}

const waktuApproval = (a: BarisApproval): string | null =>
  a.approved_at ?? a.rejected_at ?? null

/*
|--------------------------------------------------------------------------
| Formulir
|--------------------------------------------------------------------------
*/
const dialog = ref(false)
const saving = ref(false)
const editingId = ref<string | null>(null)

/*
| Nomor dokumen yang sedang diubah, dipakai kalimat dialog konfirmasinya.
| Disimpan saat dialognya dibuka, bukan dicari ulang dari daftarnya -- baris
| yang sedang diubah bisa saja sudah tergeser oleh muat ulang.
*/
const nomorDiubah = ref<string>('')
const keadaanLoading = ref(false)
const keadaan = ref<KeadaanKas | null>(null)

/*
| Dipakai saat layar ubah sedang membaca dokumennya dari server. Dibedakan
| dari keadaanLoading: yang itu membaca keadaan kas kecil, yang ini membaca
| isi dokumennya sendiri -- dan selama yang ini berjalan, isiannya belum
| boleh ditekan Simpan. Lihat keterangan di openEdit().
*/
const memuatFormulir = ref(false)

/*
| Batas yang sama dengan yang dijaga server (max:500 dan max:2000 di
| store/update). Ditulis di sini supaya kelebihannya tertahan di layar,
| bukan dijawab 422 sesudah tombolnya ditekan.
*/
const BATAS_PERIHAL = 500
const BATAS_CATATAN = 2000

const form = reactive({
  branch: null as number | null,
  date: tanggalHariIni(),
  subject: '',
  notes: '',
})

/*
|--------------------------------------------------------------------------
| Lampiran
|--------------------------------------------------------------------------
| Batasnya ditulis di sini DAN di server. Yang menolak sungguhan adalah
| server -- layar hanya menolak lebih awal, supaya orang tidak menunggu
| unggahan 3 MB selesai hanya untuk dikabari bahwa jenisnya salah.
|
| Angkanya sengaja sama persis dengan konstanta di PettyCashTopupController.
| Kalau salah satunya berubah, yang satunya harus ikut -- dan itulah sebabnya
| keduanya disebut dengan angka yang sama, bukan satu 3 dan satu 3072.
*/
const LAMPIRAN_MAKS_KB = 3000
const LAMPIRAN_EKSTENSI = ['jpg', 'jpeg', 'png', 'pdf']

/*
| Nilai accept untuk pemilih berkas.
|
| Disusun sekali di sini, bukan di dalam templat: ia tidak pernah berubah,
| dan menghitungnya di templat berarti menghitungnya ulang setiap render.
|
| accept hanya MENYARING TAMPILAN pemilih berkas -- orang tetap bisa memilih
| "semua berkas" di dialog sistem. Yang menolak sungguhan tetap terimaLampiran()
| di layar dan aturan mimes di server.
*/
const terimaEkstensi = LAMPIRAN_EKSTENSI.map(satu => `.${satu}`).join(',')

/* Berkas BARU yang dipilih di formulir, belum terkirim. */
const lampiranBaru = ref<File[]>([])

/* Lampiran yang SUDAH ada di server, hanya terisi pada halaman Ubah. */
const lampiranLama = ref<LampiranTopup[]>([])

/* Id lampiran lama yang diminta dibuang saat Simpan. */
const lampiranDibuang = ref<number[]>([])

/*
| Berkas yang ditolak layar, beserta sebabnya.
|
| Ditahan di sini alih-alih ditampilkan lewat toast: orang yang memilih lima
| berkas sekaligus perlu melihat yang mana saja yang bermasalah, dan toast
| yang bertumpuk lima hanya menutupi formulirnya.
*/
const lampiranDitolak = ref<string[]>([])

const ekstensiDari = (nama: string): string => (nama.split('.').pop() || '').toLowerCase()

/*
| Menerima berkas yang baru dipilih.
|
| Yang lolos DITAMBAHKAN ke pilihan sebelumnya, bukan menggantikannya --
| orang yang memilih buktinya satu per satu dari dua folder berbeda tidak
| kehilangan pilihan pertamanya.
*/
const terimaLampiran = (dipilih: File[] | File | null): void => {
  const daftar = Array.isArray(dipilih) ? dipilih : (dipilih ? [dipilih] : [])

  lampiranDitolak.value = []

  for (const berkas of daftar) {
    const ekst = ekstensiDari(berkas.name)

    if (!LAMPIRAN_EKSTENSI.includes(ekst)) {
      lampiranDitolak.value.push(
        t('pettyCash.topup.form.attachments.rejectedType', { file: berkas.name }),
      )
      continue
    }

    if (berkas.size > LAMPIRAN_MAKS_KB * 1024) {
      lampiranDitolak.value.push(
        t('pettyCash.topup.form.attachments.rejectedSize', {
          file: berkas.name,
          max: LAMPIRAN_MAKS_KB,
        }),
      )
      continue
    }

    /*
    | Berkas bernama sama tidak ditambahkan dua kali. Pemilih berkas
    | mengembalikan seluruh pilihan setiap kali dibuka, jadi tanpa penjagaan
    | ini membuka pemilihnya dua kali menggandakan semuanya.
    */
    if (lampiranBaru.value.some(ada => ada.name === berkas.name && ada.size === berkas.size))
      continue

    lampiranBaru.value.push(berkas)
  }
}

const buangLampiranBaru = (urut: number): void => {
  lampiranBaru.value.splice(urut, 1)
}

const buangLampiranLama = (id: number): void => {
  if (!lampiranDibuang.value.includes(id))
    lampiranDibuang.value.push(id)
}

const kembalikanLampiranLama = (id: number): void => {
  lampiranDibuang.value = lampiranDibuang.value.filter(satu => satu !== id)
}

const resetLampiran = (): void => {
  lampiranBaru.value = []
  lampiranLama.value = []
  lampiranDibuang.value = []
  lampiranDitolak.value = []
}

/* Ukuran berkas dalam satuan yang terbaca orang. */
const ukuranBerkas = (bita: number): string => {
  if (bita >= 1024 * 1024)
    return `${(bita / (1024 * 1024)).toFixed(1)} MB`

  return `${Math.max(1, Math.round(bita / 1024))} KB`
}

const ikonBerkas = (mime: string | null | undefined, nama?: string): string => {
  const petunjuk = String(mime || '').toLowerCase()

  if (petunjuk.includes('pdf') || ekstensiDari(nama || '') === 'pdf')
    return 'tabler-file-type-pdf'

  if (petunjuk.startsWith('image/'))
    return 'tabler-photo'

  return 'tabler-file'
}

/*
| Cabang yang sedang dipilih, beserta keadaan plafonnya.
|
| Dicari dari daftar pilihan, bukan ditanyakan ulang ke server: jawabannya
| sudah ikut datang bersama daftar, dan isian yang menunggu satu permintaan
| untuk tahu bahwa ia tidak bisa dipakai sempat terlihat seperti bisa.
*/
const cabangTerpilih = computed(
  () => holderBranchOptions.value.find(x => x.value === form.branch) ?? null,
)

/*
| Cabangnya memang pegangan akun ini, tetapi plafon petty cash-nya belum
| diatur. Seluruh angka top up berpangkal pada plafon itu, jadi tanpa plafonnya
| tidak ada yang bisa dihitung maupun disimpan.
|
| Sengaja TIDAK disimpulkan dari "keadaan tidak terbaca": cabang yang belum
| berplafon dan cabang yang permintaannya gagal sama-sama berakhir tanpa
| keadaan, sementara jalan keluarnya berbeda -- yang pertama diurus ke Master
| Plafon Petty Cash, yang kedua dicoba lagi.
*/
const plafonBelumDiatur = computed<boolean>(
  () => !!form.branch && cabangTerpilih.value?.has_ceiling === false,
)

const sudahPenuh = computed(
  () => !!keadaan.value && (keadaan.value.amount === null || keadaan.value.amount <= 0),
)

const adaYangBerjalan = computed(() => !!keadaan.value?.running_topup)

/*
| Keadaan kas kecilnya belum terbaca. Dibedakan dari "sudah penuh": yang ini
| berarti pertanyaannya belum terjawab, dan nominalnya belum bisa
| diperlihatkan kepada siapa pun.
*/
const keadaanBelumTerbaca = computed(
  () => !!form.branch
    && !keadaanLoading.value
    && !keadaan.value
    && !plafonBelumDiatur.value,
)

/*
|--------------------------------------------------------------------------
| Dua tingkat yang berbeda, dan dulu tercampur jadi satu
|--------------------------------------------------------------------------
| wajibTerisi -- cabang dan tanggal terisi, panjang teksnya masih di dalam
| batas. Berlaku pada pembuatan MAUPUN perubahan.
|
| Dulu seluruh pemeriksaan dilewati begitu editingId terisi (`!editingId &&
| !formValid`), jadi layar ubah mengizinkan tanggal dikosongkan lalu Simpan
| ditekan -- dan server menolaknya dengan 422 yang tidak menunjuk isian mana
| pun. Yang menekannya hanya melihat "gagal disimpan".
|
| penahanPlafon -- saldo sudah penuh, atau ada top up lain yang berjalan.
| Ini hanya menahan PEMBUATAN; dokumen yang sudah ada tetap boleh dirapikan
| perihal dan catatannya.
|--------------------------------------------------------------------------
*/
const wajibTerisi = computed(
  () => !!form.branch
    && !!form.date
    && form.subject.length <= BATAS_PERIHAL
    && form.notes.length <= BATAS_CATATAN,
)

const penahanPlafon = computed(
  () => plafonBelumDiatur.value
    || sudahPenuh.value
    || adaYangBerjalan.value
    || keadaanBelumTerbaca.value,
)

const bisaSimpan = computed(
  () => wajibTerisi.value
    && !memuatFormulir.value
    && (!!editingId.value || !penahanPlafon.value),
)

/*
|--------------------------------------------------------------------------
| Bilah plafon
|--------------------------------------------------------------------------
| Inilah aturannya yang digambar: landasannya adalah PLAFON, dan di
| dalamnya saldo sekarang berjejer dengan nominal yang akan ditambahkan.
| Keduanya bersama-sama mengisi landasan itu sampai penuh -- dan tidak
| pernah bisa melewatinya, karena nominalnya memang plafon dikurangi saldo.
|
| Angka saja tidak memperlihatkan hubungan itu. Bilahnya memperlihatkannya
| tanpa perlu dibaca.
*/
const persenSaldo = computed<number>(() => {
  const plafon = Number(keadaan.value?.ceiling_amount) || 0

  if (plafon <= 0)
    return 0

  const saldo = Number(keadaan.value?.balance) || 0

  return Math.min(100, Math.max(0, (saldo / plafon) * 100))
})

const persenTopup = computed<number>(() => {
  const plafon = Number(keadaan.value?.ceiling_amount) || 0

  if (plafon <= 0)
    return 0

  const nominal = Number(keadaan.value?.amount ?? 0) || 0

  /* Tidak boleh menonjol keluar landasannya walau angkanya dibulatkan. */
  return Math.min(100 - persenSaldo.value, Math.max(0, (nominal / plafon) * 100))
})

/* Garis ambang peringatan, supaya batas "mulai perlu diisi" ikut terlihat. */
const persenAmbang = computed<number>(() => {
  const plafon = Number(keadaan.value?.ceiling_amount) || 0

  if (plafon <= 0)
    return 0

  const ambang = Number(keadaan.value?.warning_threshold) || 0

  return Math.min(100, Math.max(0, (ambang / plafon) * 100))
})

/*
|--------------------------------------------------------------------------
| Dasar top up: petty cash yang uangnya sudah keluar
|--------------------------------------------------------------------------
| Nominal top up bukan selisih plafon dan saldo, melainkan jumlah formulir
| petty cash yang uangnya sudah DITERIMA pemohonnya dalam sebuah rentang
| tanggal. Rentang itulah satu-satunya yang diisi orang; sisanya dihitung.
|
| Rentangnya diukur dari tanggal uangnya diterima, bukan tanggal dokumennya
| dibuat -- yang mengosongkan laci adalah yang pertama.
|--------------------------------------------------------------------------
*/
interface BarisDasar {
  id: number
  public_id: string
  petty_cash_number: string
  date: string | null
  received_at: string | null
  department: string
  department_name: string
  requester: string
  received_by_name: string
  total_amount: number
  claim_count: number
}

interface MetaDasar {
  count: number
  total_amount: number
  from: string
  to: string
}

const rentang = reactive({
  from: '' as string,
  to: '' as string,
})

const dasarLoading = ref(false)
const dasarRows = ref<BarisDasar[]>([])
const dasarMeta = ref<MetaDasar | null>(null)

/* Rentangnya belum lengkap: belum ada yang bisa dicari. */
const rentangLengkap = computed<boolean>(
  () => !!form.branch && !!rentang.from && !!rentang.to,
)

const totalDasar = computed<number>(() => Number(dasarMeta.value?.total_amount ?? 0))

const muatDasar = async (): Promise<void> => {
  dasarRows.value = []
  dasarMeta.value = null

  /*
  | Plafonnya belum diatur: servernya akan menolak dengan 422, dan penolakan
  | itu tampil sebagai galat merah -- padahal yang memilih cabangnya tidak
  | melakukan kesalahan apa pun. Sebabnya sudah diterangkan di layar.
  */
  if (!rentangLengkap.value || plafonBelumDiatur.value)
    return

  dasarLoading.value = true

  try {
    const response = await axios.get(`${ENDPOINT}/eligible-petty-cash`, {
      headers: { Accept: 'application/json' },

      /*
      | editingId dikirim supaya petty cash yang sudah dipegang dokumen ini
      | sendiri tidak ikut tersaring -- tanpa ia, membuka halaman Ubah
      | menghasilkan daftar kosong.
      */
      params: {
        branch: form.branch,
        from: rentang.from,
        to: rentang.to,
        exclude: editingId.value || undefined,
      },
    })

    dasarRows.value = response.data?.data ?? []
    dasarMeta.value = response.data?.meta ?? null
  }
  catch (error: unknown) {
    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('pettyCash.topup.form.basisFailed')),
    })
  }
  finally {
    dasarLoading.value = false
  }
}

/*
| Kedua ujungnya dipantau terpisah, bukan lewat satu watcher atas objeknya.
| Yang mengubah hanya satu ujung tetap harus memicu pencarian ulang, dan
| AppDateTimePicker menulis nilainya satu per satu.
*/
watch(() => [form.branch, rentang.from, rentang.to], muatDasar)

const loadKeadaan = async (): Promise<void> => {
  keadaan.value = null

  if (!form.branch)
    return

  /* Lihat keterangan yang sama di muatDasar(). */
  if (plafonBelumDiatur.value)
    return

  keadaanLoading.value = true

  try {
    const response = await axios.get(`${ENDPOINT}/ceiling-state`, {
      headers: { Accept: 'application/json' },

      /*
      | editingId dikirim supaya dokumen yang sedang diubah tidak dilaporkan
      | server sebagai "top up berjalan" yang menghalangi dirinya sendiri.
      */
      params: {
        branch: form.branch,
        exclude: editingId.value || undefined,
      },
    })

    keadaan.value = response.data?.data ?? null
  }
  catch (error: unknown) {
    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('pettyCash.topup.loadFailed')),
    })
  }
  finally {
    keadaanLoading.value = false
  }
}

watch(() => form.branch, loadKeadaan)

const openCreate = (): void => {
  editingId.value = null
  nomorDiubah.value = ''

  /*
  | Yang dipilihkan adalah cabang BERPLAFON pertama, bukan pegangan pertama:
  | formulir yang terbuka langsung dengan peringatan "plafon belum diatur"
  | terbaca seperti modulnya yang rusak. Cabang tanpa plafon tetap bisa
  | dipilih sendiri, dan di situ barulah peringatannya pada tempatnya.
  */
  form.branch = holderBranchIds.value[0] ?? holderBranchOptions.value[0]?.value ?? null
  form.date = tanggalHariIni()
  form.subject = ''
  form.notes = ''

  /*
  | Rentangnya sengaja dibiarkan kosong, tidak diisi "bulan ini".
  |
  | Rentang yang terisi sendiri akan langsung memunculkan daftar, dan daftar
  | yang muncul tanpa diminta mudah dikira sebagai seluruh dokumen yang
  | tersedia. Yang mengajukan harus menyatakan periodenya, bukan menerima
  | tebakan layar.
  */
  rentang.from = ''
  rentang.to = ''
  dasarRows.value = []
  dasarMeta.value = null

  /* Lihat alasannya di openEdit(): yang tidak dikosongkan akan diwarisi. */
  resetLampiran()

  dialog.value = true

  loadKeadaan()
}

/*
| Layar ubah membaca dokumennya dari server lebih dulu.
|
| CATATANNYA TIDAK ADA DI BARIS DAFTAR -- hanya show() yang membawanya. Dulu
| isian catatan karena itu selalu dibuka KOSONG, sementara update() menulis
| apa pun yang ada di isian itu ke kolom notes. Akibatnya sekadar membuka
| layar ubah lalu menekan Simpan MENGHAPUS catatan yang sudah tertulis --
| tanpa ada yang menyentuh isiannya, dan tanpa satu pun pesan. Perihalnya
| lolos karena update() mempertahankan yang lama bila kosong; catatannya
| tidak.
*/
const openEdit = async (row: TopupRow): Promise<void> => {
  editingId.value = row.public_id
  nomorDiubah.value = row.topup_number

  form.branch = row.branch_id
  form.date = String(row.date ?? '').slice(0, 10)
  form.subject = String(row.subject ?? '')
  form.notes = ''

  /*
  | DIKOSONGKAN LEBIH DULU, sebelum jawabannya tiba.
  |
  | Tanpa ini rentangnya diwarisi dari layar sebelumnya -- membuat satu
  | pengajuan, menutupnya, lalu membuka layar ubah dokumen lain akan
  | memperlihatkan rentang milik yang pertama. Dulu itu hanya salah tampil,
  | karena rentangnya tidak pernah dikirim ke server; sejak ia ikut tersimpan,
  | menekan Simpan akan MENULIS rentang yang keliru itu ke dokumennya.
  */
  rentang.from = ''
  rentang.to = ''
  dasarRows.value = []
  dasarMeta.value = null

  /*
  | DIKOSONGKAN LEBIH DULU, dengan alasan yang sama persis seperti rentangnya
  | di atas: tanpa ini, berkas yang sempat dipilih di layar sebelumnya ikut
  | terkirim ke dokumen yang sedang dibuka sekarang.
  */
  resetLampiran()

  dialog.value = true
  memuatFormulir.value = true

  try {
    const jawaban = await axios.get(`${ENDPOINT}/${row.public_id}`, {
      headers: { Accept: 'application/json' },
    })

    const isi = (jawaban.data?.data ?? {}) as Record<string, unknown>

    form.date = String(isi.date ?? form.date).slice(0, 10)
    form.subject = String(isi.subject ?? '')
    form.notes = String(isi.notes ?? '')

    /*
    | Rentang yang pernah dipilih dikembalikan apa adanya, termasuk ketika
    | dokumennya tidak punya -- dan di situ isiannya tetap kosong, bukan diisi
    | tebakan.
    */
    rentang.from = isi.basis_from ? String(isi.basis_from).slice(0, 10) : ''
    rentang.to = isi.basis_to ? String(isi.basis_to).slice(0, 10) : ''

    /* Bukti yang sudah ada di server, supaya bisa dilihat dan dibuang. */
    lampiranLama.value = Array.isArray(isi.attachments)
      ? (isi.attachments as LampiranTopup[])
      : []
  }
  catch (error: unknown) {
    /*
    | Gagal membacanya MENUTUP layarnya kembali. Membiarkannya terbuka dengan
    | catatan kosong adalah persis keadaan yang menghapus catatan tadi.
    */
    dialog.value = false

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('pettyCash.topup.loadFailed')),
    })
  }
  finally {
    memuatFormulir.value = false
  }

  if (dialog.value)
    await loadKeadaan()
}

/*
|--------------------------------------------------------------------------
| Muatan formulir: FormData, bukan JSON
|--------------------------------------------------------------------------
| Sejak lampiran ikut, muatannya tidak bisa lagi dikirim sebagai JSON. Dan
| FormData tidak bisa lewat PUT -- PHP tidak mengurai badan multipart pada
| metode itu, jadi $request->file() akan kosong TANPA SATU PUN GALAT. Jalan
| keluarnya method spoofing: POST membawa _method=PUT, pola yang sama dengan
| formulir Claim dan FPU.
|
| Nilai null dikirim sebagai string kosong, karena FormData hanya mengenal
| teks. Server sudah memperlakukan keduanya sama -- bersihkan() mengubah
| string kosong jadi null.
|
| Dipisah dari save() supaya yang membacanya bisa memeriksa apa yang dikirim
| tanpa menelusuri seluruh urusan konfirmasi, toast, dan penyegaran.
*/
const susunMuatan = (): FormData => {
  const muatan = new FormData()

  if (editingId.value)
    muatan.append('_method', 'PUT')
  else
    muatan.append('branch', String(form.branch ?? ''))

  muatan.append('date', String(form.date ?? ''))
  muatan.append('subject', form.subject || '')
  muatan.append('notes', form.notes || '')

  /*
  | Keduanya dikirim bersama atau tidak sama sekali -- server menolak separuh
  | rentang, dan isian yang satu tanpa yang lain memang tidak pernah dipakai
  | memanggil daftarnya.
  */
  muatan.append('basis_from', rentang.from || '')
  muatan.append('basis_to', rentang.to || '')

  for (const berkas of lampiranBaru.value)
    muatan.append('attachments[]', berkas)

  /*
  | Hanya dikirim bila memang ada yang hendak dibuang. Mengirim '[]' pada
  | setiap penyimpanan menyatakan maksud yang tidak pernah ada.
  */
  if (lampiranDibuang.value.length)
    muatan.append('deleted_attachment_ids', JSON.stringify(lampiranDibuang.value))

  return muatan
}

const save = async (): Promise<void> => {
  /*
  | Satu penjaga untuk kedua jalur. Lihat keterangan bisaSimpan.
  */
  if (!bisaSimpan.value)
    return

  /*
  | Nominalnya ikut disebut di pertanyaannya, bukan hanya diperlihatkan di
  | papan di atas. Inilah satu-satunya angka pada dokumen ini yang tidak
  | diketik siapa pun -- jadi ia harus lewat sekali lagi di depan mata yang
  | menekan Ya, bukan hanya di layar yang sudah dilewati.
  */
  const nominalRp = `Rp ${rupiah(keadaan.value?.amount ?? 0)}`

  const konfirmasi = await showConfirmAlert({
    title: editingId.value
      ? t('pettyCash.topup.form.updateConfirm.title')
      : t('pettyCash.topup.form.saveConfirm.title'),
    text: editingId.value
      ? t('pettyCash.topup.form.updateConfirm.text', {
        nomor: nomorDiubah.value,
        nominal: nominalRp,
      })
      : t('pettyCash.topup.form.saveConfirm.text', { nominal: nominalRp }),
    confirmButtonText: editingId.value
      ? t('pettyCash.topup.form.updateConfirm.button')
      : t('pettyCash.topup.form.saveConfirm.button'),
    cancelButtonText: t('common.actions.cancel'),
  })

  if (!konfirmasi?.isConfirmed)
    return

  saving.value = true

  try {
    showLoadingAlert(
      t('common.alert.processing'),
      t('common.alert.pleaseWait'),
    )

    const muatan = susunMuatan()

    const jawaban = editingId.value
      ? await axios.post(`${ENDPOINT}/${editingId.value}`, muatan)
      : await axios.post(ENDPOINT, muatan)

    closeAlert()

    dialog.value = false
    resetLampiran()

    showSuccessToast({
      title: t('common.alert.success'),
      text: getApiSuccessMessage(
        jawaban,
        editingId.value
          ? t('pettyCash.topup.form.updated')
          : t('pettyCash.topup.form.saved'),
      ),
    })

    await fetchRows({ diam: true })
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(
        error,
        editingId.value
          ? t('pettyCash.topup.form.updateFailed')
          : t('pettyCash.topup.form.saveFailed'),
      ),
    })
  }
  finally {
    saving.value = false
  }
}

/*
|--------------------------------------------------------------------------
| Kembalikan untuk revisi
|--------------------------------------------------------------------------
| Pilihan KETIGA di meja approver, di samping Setujui dan Tolak. Berdiri
| terpisah dari dialog aksi di atas karena kirimannya memang lain --
| `reason`, bukan `notes` -- dan alasannya WAJIB, bukan pilihan.
|
| Bedanya dengan Tolak, dan ini yang perlu dipahami approver sebelum
| memilih: menolak menutup dokumennya untuk selamanya, mengembalikan
| menyerahkannya kembali ke pemohon untuk diperbaiki lalu diajukan ulang
| dari tahap pertama. Nomornya tidak berubah.
|--------------------------------------------------------------------------
*/
const kembaliDialog = ref(false)
const kembaliLoading = ref(false)
const kembaliRow = ref<TopupRow | null>(null)

const bukaKembalikan = (row: TopupRow): void => {
  kembaliRow.value = row
  kembaliDialog.value = true
}

/*
| Alasannya datang dari dialognya, sudah lolos pemeriksaan panjang minimal
| di sana. Diperiksa lagi di sini bukan karena tidak percaya, melainkan
| karena servernya pun memeriksanya: tiga penjaga yang sama persis, dan
| yang terdalam tetap servernya.
*/
const kembalikanUntukRevisi = async (alasan: string | null): Promise<void> => {
  if (!kembaliRow.value || kembaliLoading.value)
    return

  const row = kembaliRow.value
  const isi = String(alasan ?? '').trim()

  if (isi.length < 3)
    return

  const konfirmasi = await showConfirmAlert({
    title: t('pettyCash.topup.action.returnConfirm.title'),
    text: t('pettyCash.topup.action.returnConfirm.text', { nomor: row.topup_number }),
    confirmButtonText: t('pettyCash.topup.action.returnConfirm.button'),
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

    await fetchRows({ diam: true })
    await navigationStore.refreshBadges()
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('common.revision.failedFallback')),
    })
  }
  finally {
    kembaliLoading.value = false
  }
}

/*
|--------------------------------------------------------------------------
| Aksi berkeputusan
|--------------------------------------------------------------------------
*/
const aksiDialog = ref(false)
const aksiLoading = ref(false)
const aksiCatatan = ref('')

const aksiAktif = ref<{
  row: TopupRow
  jenis: 'approve' | 'reject' | 'cancel'
} | null>(null)

const aksiWajibCatatan = computed(
  () => aksiAktif.value?.jenis === 'reject' || aksiAktif.value?.jenis === 'cancel',
)

const aksiValid = computed(
  () => !aksiWajibCatatan.value || aksiCatatan.value.trim().length >= 3,
)

const aksiJudul = computed(() => {
  const peta: Record<string, string> = {
    approve: 'pettyCash.topup.action.approveTitle',
    reject: 'pettyCash.topup.action.rejectTitle',
    cancel: 'pettyCash.topup.action.cancelTitle',
  }

  return aksiAktif.value ? t(peta[aksiAktif.value.jenis]) : ''
})

const bukaAksi = async (
  row: TopupRow,
  jenis: 'approve' | 'reject' | 'cancel',
): Promise<void> => {
  /*
  | Membuka dialognya tidak ditanyai apa-apa -- pertanyaannya ada di tombol
  | yang mengerjakan. Lihat jalankanAksi(), dan keterangan yang sama di
  | daftar Petty Cash.
  */
  aksiAktif.value = { row, jenis }
  aksiCatatan.value = ''
  aksiDialog.value = true
}

/*
| Dari kaki dialog detail ke pintu yang sudah ada.
|
| Tidak ada jalur baru di sini: keempatnya memakai dialog yang sama persis
| dengan yang dipanggil menu nomor di daftar. Yang berbeda hanya dari mana
| orangnya menekan.
*/
const putuskanDariDetail = (jenis: DecisionKind): void => {
  const dokumen = detail.value

  if (!dokumen)
    return

  if (jenis === 'return') {
    bukaKembalikan(dokumen)

    return
  }

  /*
  | 'receive' tidak dikenal modul ini -- tidak ada tahap terima uang di
  | top up -- dan servernya memang tidak pernah mengirimkannya, jadi
  | tombolnya tidak pernah ada. Penjagaan ini untuk pemanggil yang keliru.
  */
  if (jenis === 'receive')
    return

  bukaAksi(dokumen, jenis)
}

const jalankanAksi = async (): Promise<void> => {
  if (!aksiAktif.value || !aksiValid.value)
    return

  /* Dibaca sekali -- lihat keterangan yang sama di daftar Petty Cash. */
  const { row, jenis } = aksiAktif.value

  const konfirmasi = await showConfirmAlert({
    title: t(`pettyCash.topup.action.${jenis}Confirm.title`),
    text: t(`pettyCash.topup.action.${jenis}Confirm.text`, {
      nomor: row.topup_number,
    }),
    confirmButtonText: t(`pettyCash.topup.action.${jenis}Confirm.button`),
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

    /*
    | Dialog detailnya ikut ditutup, kalau aksinya memang dimulai dari
    | sana. Isinya sudah basi begitu statusnya berpindah -- status, rantai
    | approval, dan daftar tombolnya semua berubah -- dan dialog yang
    | tertinggal terbuka memperlihatkan keadaan yang sudah tidak ada lagi.
    */
    detailDialog.value = false

    showSuccessToast({
      title: t('common.alert.success'),
      text: getApiSuccessMessage(
        response,
        t(`pettyCash.topup.action.success.${jenis}`),
      ),
    })

    await fetchRows({ diam: true })
    await navigationStore.refreshBadges()

    /*
     * Saldonya ikut dibaca ulang. Approve, tolak, cairkan, dan batalkan
     * semuanya lewat pintu ini, dan di antaranya ada yang menggerakkan uang
     * seketika -- pencairan memotong kas kecil, top up yang disetujui
     * menambahnya. Tanpa baris ini panel saldo di atas tetap memperlihatkan
     * angka sebelum uangnya bergerak.
     */
    await segarkanSaldo()
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(
        error,
        t(`pettyCash.topup.action.failedOn.${aksiAktif.value?.jenis ?? 'approve'}`),
      ),
    })
  }
  finally {
    aksiLoading.value = false
  }
}

const submit = async (row: TopupRow): Promise<void> => {
  const konfirmasi = await showConfirmAlert({
    title: t('pettyCash.topup.action.submitConfirm.title'),
    text: t('pettyCash.topup.action.submitConfirm.text', { nomor: row.topup_number }),
    confirmButtonText: t('pettyCash.topup.action.submitConfirm.button'),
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
      text: getApiSuccessMessage(response, t('pettyCash.topup.action.success.submit')),
    })

    await fetchRows({ diam: true })
    await navigationStore.refreshBadges()
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('pettyCash.topup.action.failedOn.submit')),
    })
  }
}

const remove = async (row: TopupRow): Promise<void> => {
  const konfirmasi = await showConfirmAlert({
    title: t('pettyCash.topup.action.deleteConfirm.title'),
    text: t('pettyCash.topup.action.deleteConfirm.text', { nomor: row.topup_number }),
    confirmButtonText: t('pettyCash.topup.action.deleteConfirm.button'),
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
      text: getApiSuccessMessage(response, t('pettyCash.topup.action.success.delete')),
    })

    await fetchRows({ diam: true })
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('pettyCash.topup.action.failedOn.delete')),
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

onMounted(async () => {
  if (!canView.value)
    return

  await Promise.all([fetchRows(), fetchBranchNames()])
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
                  {{ t('pettyCash.topup.filtersTitle') }}
                </div>

                <div class="text-body-2 text-medium-emphasis mt-1">
                  {{ t('pettyCash.topup.filtersSubtitle') }}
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
              {{ t('pettyCash.topup.resetButton') }}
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
              Cabang hanya tampil bila cakupan permission view memang memuat
              lebih dari satu. Lihat keterangan adaFilterCabang.

              Saringan department DICABUT: satu cabang hanya punya satu plafon
              kas kecil dan plafon itu selalu Finance, jadi isian ini hanya
              pernah punya satu nilai untuk dipilih. Menyaring daftar dengan
              nilai yang selalu sama tidak pernah membuang satu baris pun.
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
          </VRow>
        </VCardText>
      </VCard>

      <!-- KENAPA TOMBOL AJUKAN TIDAK ADA: lihat keterangan di halaman Petty Cash. -->
      <VAlert
        v-if="sebabTidakBisaBuat"
        type="info"
        variant="tonal"
        class="mb-6"
        icon="tabler-info-circle"
      >
        <div class="font-weight-medium mb-1">
          {{ t('pettyCash.topup.cannotCreate.title') }}
        </div>

        <div class="text-body-2">
          {{
            sebabTidakBisaBuat === 'izin'
              ? t('pettyCash.topup.cannotCreate.noPermission')
              : t('pettyCash.topup.cannotCreate.noCeiling')
          }}
        </div>

        <div
          v-if="sebabTidakBisaBuat === 'plafon'"
          class="text-body-2 mt-1"
        >
          {{
            ceilingBranches.length
              ? t('pettyCash.topup.cannotCreate.ceilingList', { branches: ceilingBranches.join(', ') })
              : t('pettyCash.topup.cannotCreate.noCeilingAtAll')
          }}
        </div>
      </VAlert>

      <!-- TABEL -->
      <VCard>
        <VCardText class="d-flex flex-wrap gap-4 align-center">
          <VBtn
            v-if="canCreate"
            color="primary"
            prepend-icon="tabler-cash-banknote"
            class="text-none"
            @click="openCreate"
          >
            {{ t('pettyCash.topup.addButton') }}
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
            {{ t('pettyCash.topup.export.button') }}
          </VBtn>

          <VSpacer />

          <ListRefreshStamp
            :at="disegarkanPada"
            :time="jamSegar"
            :failures="gagalBeruntun"
          />
        </VCardText>

        <VDivider />

        <!--
          Tempat bilah pemuatan disediakan walau bilahnya belum ada. Sebagai
          v-if di luar wadah, ia menyisipkan lalu mencabut empat piksel di
          atas tabel, dan seluruh tabel melompat turun-naik pada setiap
          penyegaran -- sama seperti yang sudah dibereskan di daftar Petty Cash.
        -->
        <div class="tp-bilah-muat">
          <VProgressLinear
            v-if="loading"
            indeterminate
            color="primary"
            height="4"
          />
        </div>

        <!--
          Enam kolom, bukan sembilan, dan selebar layarnya -- tanpa gulir ke
          kanan. Pola yang sama dengan daftar Petty Cash.

          Tidak ada data yang dibuang: tanggal menjadi keterangan di bawah
          cabang, plafon dan saldo saat diajukan menjadi satu keterangan di
          bawah nominal ("Saldo x dari plafon y") -- dua angka itulah yang
          menjelaskan nominalnya, jadi tempatnya memang di sana.

          Di bawah 600px barisnya ditumpuk menjadi kartu ringkas (lihat
          .tp-tabel di gaya bawah).
        -->
        <VTable class="tp-tabel">
          <thead>
            <tr>
              <th class="tp-urut">
                {{ t('pettyCash.topup.columns.index') }}
              </th>
              <th>{{ t('pettyCash.topup.columns.number') }}</th>
              <th>{{ t('pettyCash.topup.columns.branch') }}</th>
              <th>{{ t('pettyCash.topup.columns.requester') }}</th>
              <th class="text-end">
                {{ t('pettyCash.topup.columns.amount') }}
              </th>
              <th>{{ t('pettyCash.topup.columns.status') }}</th>
            </tr>
          </thead>

          <tbody>
            <!--
              Dikunci dengan topup_number, BUKAN public_id. public_id adalah
              hasil Crypt::encryptString yang memakai IV acak, jadi dokumen
              yang sama memberi teks berbeda pada setiap jawaban server --
              dan Vue lalu membongkar-pasang SELURUH baris pada setiap muat
              ulang. topup_number unik di database dan tidak berubah.
            -->
            <tr
              v-for="(row, i) in rows"
              :key="row.topup_number"
              :class="{ 'tp-row-need-approval': row.can.approve }"
            >
              <td class="tp-sel-no tp-urut text-medium-emphasis">
                {{ nomorAwal + i }}
              </td>

              <!--
                NOMORNYA ADALAH TOMBOLNYA, seperti FPU, Claim, dan Realisasi.
                Satu pintu masuk per baris, bukan deretan ikon yang muncul
                dan hilang -- deretan itu menggeser lebar kolom tiap baris,
                dan pada baris tanpa aksi menyisakan kolom kosong yang
                terbaca seperti ada yang belum dimuat.

                Syarat tampilnya SAMA PERSIS dengan can_* dari server. Tidak
                ada satu pun syarat yang dihitung ulang di sini: syarat yang
                ditulis dua kali adalah dua tempat yang bisa menjauh, dan
                tombol yang muncul tanpa haknya hanya memindahkan penolakan
                ke sesudah orangnya mengetik alasan.
              -->
              <td class="tp-sel-nomor text-no-wrap">
                <VMenu location="bottom start">
                  <!--
                    Pemicunya <button>, bukan <div>: menu ini satu-satunya
                    jalan ke Detail dan semua aksi baris, jadi harus bisa
                    dicapai dengan Tab dan dibuka dengan Enter. Nama yang
                    dibacakan berasal dari isinya -- nomor dan lencananya.
                  -->
                  <template #activator="{ props }">
                    <button
                      type="button"
                      v-bind="props"
                      class="tp-nomor d-inline-flex flex-column gap-1"
                    >
                      <span class="d-flex align-center gap-1 font-weight-medium text-primary">
                        <span class="tp-nomor__teks">{{ row.topup_number }}</span>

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

                      <!--
                        Lencana revisi, pada dokumen yang pernah dikembalikan.

                        Dipasang di baris daftar, bukan hanya di dalam detail:
                        approver yang membuka satu per satu untuk mencari mana
                        yang pernah berputar sedang mengerjakan pekerjaan yang
                        seharusnya dikerjakan layar.
                      -->
                      <VChip
                        v-if="(row.revision_count || 0) > 0"
                        size="x-small"
                        color="warning"
                        variant="outlined"
                      >
                        {{ t('common.revision.badge', { n: row.revision_count }) }}
                      </VChip>
                    </button>
                  </template>

                  <VList>
                    <VListItem
                      href="javascript:void(0)"
                      @click="openDetail(row.public_id)"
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
                          icon="tabler-circle-check"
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
                          icon="tabler-circle-x"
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
                          icon="tabler-arrow-back-up"
                          :size="20"
                          class="me-3 text-warning"
                        />
                      </template>

                      <VListItemTitle class="text-warning">
                        {{ t('common.revision.menuReturn') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="row.can.update"
                      href="javascript:void(0)"
                      @click="openEdit(row)"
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

              <td class="tp-sel-cabang">
                {{ row.branch ?? '-' }}

                <div class="text-caption text-medium-emphasis text-no-wrap">
                  {{ tanggal(row.date) }}
                </div>
              </td>

              <td class="tp-sel-pemohon">
                {{ row.requester ?? '-' }}
              </td>

              <td class="tp-sel-nominal text-end">
                <div class="font-weight-medium text-no-wrap">
                  {{ rupiah(row.amount) }}
                </div>

                <div class="text-caption text-medium-emphasis">
                  {{ t('pettyCash.topup.balanceOfCeiling', {
                    balance: rupiah(row.balance_before),
                    ceiling: rupiah(row.ceiling_amount),
                  }) }}
                </div>
              </td>

              <td class="tp-sel-status">
                <VChip
                  size="small"
                  variant="tonal"
                  :color="warnaStatus(row.status)"
                >
                  {{ labelStatus(row.status) }}
                </VChip>

                <!--
                  Sudah ditarik ke Jurnal Umum.

                  TEKS BIASA, bukan chip kedua. Dua chip bertumpuk terbaca
                  seperti dua status yang setara, padahal yang satu status
                  dokumennya dan yang satu lagi keterangan tentang apa yang
                  sudah terjadi padanya.

                  Ia juga menerangkan sendiri kenapa tombol Batalkan hilang --
                  tanpa itu, yang kehilangan tombolnya hanya tahu bahwa
                  tombolnya tidak ada.
                -->
                <div
                  v-if="row.journal_voucher"
                  class="tp-penanda-jurnal"
                  :title="t('pettyCash.topup.journal.cancelBlocked', {
                    number: row.journal_voucher.number,
                  })"
                >
                  {{ t('pettyCash.topup.journal.tag', {
                    number: row.journal_voucher.number,
                    status: labelStatus(row.journal_voucher.status ?? ''),
                  }) }}
                </div>
              </td>
            </tr>
            <tr
              v-if="daftarPernahDimuat && !loading && rows.length === 0"
              class="tp-baris-kosong"
            >
              <td
                colspan="6"
                class="text-center py-8"
              >
                <div class="text-body-1 font-weight-medium">
                  {{ t('pettyCash.topup.emptyTitle') }}
                </div>

                <div class="text-caption text-medium-emphasis">
                  {{ t('pettyCash.topup.emptySubtitle') }}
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
      <!--
        DETAIL
        ================================================================
        Dibuka dari nomor dokumennya. Yang dibawanya bukan pengulangan
        kolom-kolom daftar: rantai approval dan SALDO SEKARANG hanya ada
        di sini, dan keduanya justru yang dibutuhkan penyetuju sebelum ia
        menekan Setujui.
      -->
      <VDialog
        v-model="detailDialog"
        max-width="860"
        scrollable
      >
        <VCard>
          <VCardItem>
            <template #prepend>
              <VAvatar
                rounded
                size="42"
                variant="tonal"
                color="primary"
              >
                <VIcon
                  size="24"
                  icon="tabler-file-text"
                />
              </VAvatar>
            </template>

            <VCardTitle>
              {{ detail?.topup_number ?? t('pettyCash.topup.detail.title') }}
            </VCardTitle>

            <VCardSubtitle v-if="detail">
              <div class="d-flex flex-wrap align-center gap-2 mt-1">
                <VChip
                  size="small"
                  variant="tonal"
                  :color="warnaStatus(detail.status)"
                >
                  {{ labelStatus(detail.status) }}
                </VChip>

                <VChip
                  v-if="(detail.revision_count || 0) > 0"
                  size="small"
                  color="warning"
                  variant="outlined"
                >
                  {{ t('common.revision.badge', { n: detail.revision_count }) }}
                </VChip>

                <!--
                  Cabangnya saja.

                  Department SENGAJA tidak ditampilkan di sini. Ia memang ada
                  -- ikut menyusun nomor TUPC dan menentukan plafon mana yang
                  diisi -- tetapi di dialog ini ia tidak menjawab pertanyaan
                  siapa pun: satu cabang hanya punya satu plafon kas kecil,
                  jadi department-nya selalu department plafon itu, selalu
                  sama, dan tidak pernah jadi pilihan pemohon. Keterangan
                  yang tidak pernah berubah bukan keterangan; ia hanya
                  menumpuk di samping yang benar-benar perlu dibaca.
                -->
                <VChip
                  v-if="detail.branch"
                  size="small"
                  variant="tonal"
                  color="primary"
                  prepend-icon="tabler-building"
                >
                  {{ detail.branch }}
                </VChip>
              </div>

              <!-- Teks biasa, satu baris, di bawah deretan chip. -->
              <div
                v-if="detail.journal_voucher"
                class="tp-penanda-jurnal mt-1"
              >
                {{ t('pettyCash.topup.journal.tag', {
                  number: detail.journal_voucher.number,
                  status: labelStatus(detail.journal_voucher.status ?? ''),
                }) }}
              </div>
            </VCardSubtitle>

            <template #append>
              <VBtn
                icon
                size="small"
                variant="text"
                color="default"
                @click="detailDialog = false"
              >
                <VIcon icon="tabler-x" />
              </VBtn>
            </template>
          </VCardItem>

          <VDivider />

          <VCardText>
            <VProgressLinear
              v-if="detailLoading"
              indeterminate
              rounded
              color="primary"
              class="mb-5"
            />

            <template v-if="detail">
              <!--
                Revisi yang SEDANG berjalan.

                Hanya peringatannya; riwayat lengkapnya ada di bawah, sesudah
                dokumennya terbaca. Pemohon yang membuka layar ini mencari
                satu hal saja, yaitu apa yang harus diperbaiki, dan itu tidak
                boleh dicari di antara putaran-putaran sebelumnya.
              -->
              <RevisionHistory
                :open-revision="detail.revision_open"
                :revisions="[]"
              />

              <!--
                ANGKANYA

                Dulu empat kolom datar berdampingan, dan dua di antaranya --
                saldo saat diajukan dan saldo sekarang -- hampir selalu
                memuat angka yang PERSIS SAMA. Seperempat papannya habis
                untuk mengulang satu angka, sementara hubungan antarangkanya
                sendiri tidak terbaca di mana pun.

                Sekarang bahasanya sama dengan papan di formulir pengajuan:
                landasannya plafon, dan kedua ruas mengisinya sampai penuh.
                Saldo sekarang hanya muncul KETIKA BERBEDA -- yaitu satu-
                satunya saat ia berarti apa-apa.
              -->
              <div class="tp-papan mb-5">
                <div class="tp-papan__atas">
                  <div class="tp-papan__sisi">
                    <div class="tp-papan__label">
                      {{ t('pettyCash.topup.columns.ceiling') }}
                    </div>

                    <div class="tp-papan__plafon">
                      Rp {{ rupiah(detail.ceiling_amount) }}
                    </div>
                  </div>

                  <div class="tp-papan__sisi tp-papan__sisi--kanan">
                    <div class="tp-papan__label">
                      {{ t('pettyCash.topup.columns.amount') }}
                    </div>

                    <div class="tp-papan__angka">
                      Rp {{ rupiah(detail.amount) }}
                    </div>
                  </div>
                </div>

                <div class="tp-bilah">
                  <div
                    class="tp-bilah__isi tp-bilah__isi--saldo"
                    :style="{ inlineSize: `${detailPersenSaldo}%` }"
                  />

                  <div
                    class="tp-bilah__isi tp-bilah__isi--topup"
                    :style="{ inlineSize: `${detailPersenTopup}%` }"
                  />
                </div>

                <div class="tp-kaki">
                  <span class="tp-kaki__butir">
                    <i class="tp-titik tp-titik--saldo" />

                    {{ t('pettyCash.topup.columns.balanceBefore') }}

                    <strong>Rp {{ rupiah(detail.balance_before) }}</strong>
                  </span>

                  <span class="tp-kaki__butir">
                    <i class="tp-titik tp-titik--topup" />

                    {{ labelRuasTopup }}
                  </span>

                  <!--
                    Hanya ketika saldonya BERGESER sejak dokumennya diajukan.
                    Sama dengan saldo saat diajukan, ia cuma mengulang angka
                    yang sudah terbaca sebaris di sebelahnya.
                  -->
                  <span
                    v-if="saldoBergeser"
                    class="tp-kaki__butir text-warning"
                  >
                    <VIcon
                      icon="tabler-alert-triangle"
                      size="14"
                    />

                    {{ t('pettyCash.topup.detail.balanceNow') }}

                    <strong>Rp {{ rupiah(detail.balance_now) }}</strong>
                  </span>
                </div>
              </div>

              <!--
                Peringatan yang kunci bahasanya sudah ditulis sejak dulu dan
                tidak pernah tampil di mana pun, karena layar ini belum ada.
              -->
              <VAlert
                v-if="saldoTurun"
                type="warning"
                variant="tonal"
                density="compact"
                class="mb-5"
              >
                {{ t('pettyCash.topup.detail.balanceDrift') }}
              </VAlert>

              <!--
                KETERANGAN FORMULIR, lalu PERJALANAN DOKUMEN -- dua seksi,
                bukan satu kisi datar.

                Sebelumnya keduanya bercampur dalam satu kisi tanpa batas:
                tanggal dokumen berdampingan dengan jam pengajuan, periodenya
                berdampingan dengan nama penyetuju. Dua jenis keterangan yang
                berbeda sifatnya -- yang pertama milik DOKUMENNYA, yang kedua
                milik PERJALANANNYA -- dan mata membacanya sebagai satu
                kalimat panjang begitu ada nilai yang turun dua baris.

                Tiap isian kini berdiri sebagai kartunya sendiri: kotak
                berbingkai, ikon, label kecil, lalu isinya. Bentuknya DISALIN
                dari modal detail Petty Cash (.pc-detail__field) -- dua modul
                bersaudara yang menampilkan keterangan yang sama tidak boleh
                berbeda bentuk.
              -->
              <div class="tp-seksi">
                <VIcon
                  size="16"
                  icon="tabler-file-text"
                />

                <span>{{ t('pettyCash.detail.sectionDocument') }}</span>
              </div>

              <div class="tp-kisi mb-2">
                <div class="tp-kartu">
                  <VIcon
                    size="18"
                    icon="tabler-calendar"
                  />

                  <div class="tp-kartu__isi">
                    <div class="tp-kartu__label">
                      {{ t('pettyCash.topup.columns.date') }}
                    </div>

                    <div class="tp-kartu__nilai">
                      {{ tanggal(detail.date) }}
                    </div>
                  </div>
                </div>

                <!--
                  PERIODE DASARNYA.

                  Kartunya SELALU ada, juga pada dokumen yang tidak pernah
                  mencatatnya -- dan di situ ia berbunyi "Tidak dicatat",
                  bukan menghilang. Kartu yang hilang terbaca seperti layar
                  yang gagal memuat; kalimat itu terbaca seperti apa adanya.
                -->
                <div class="tp-kartu">
                  <VIcon
                    size="18"
                    icon="tabler-calendar-stats"
                  />

                  <div class="tp-kartu__isi">
                    <div class="tp-kartu__label">
                      {{ t('pettyCash.topup.detail.basisPeriod') }}
                    </div>

                    <div
                      class="tp-kartu__nilai"
                      :class="adaRentangDasar ? '' : 'text-medium-emphasis'"
                    >
                      <template v-if="adaRentangDasar">
                        {{ tanggal(detail.basis_from) }} &ndash; {{ tanggal(detail.basis_to) }}
                      </template>

                      <template v-else>
                        {{ t('pettyCash.topup.detail.basisNotRecorded') }}
                      </template>
                    </div>
                  </div>
                </div>

                <!-- Perihal dan catatan: selebar kisinya, karena isinya kalimat. -->
                <div class="tp-kartu tp-kartu--lebar">
                  <VIcon
                    size="18"
                    icon="tabler-file-description"
                  />

                  <div class="tp-kartu__isi">
                    <div class="tp-kartu__label">
                      {{ t('pettyCash.topup.form.subject') }}
                    </div>

                    <div class="tp-kartu__nilai">
                      {{ detail.subject ?? '-' }}
                    </div>
                  </div>
                </div>

                <div class="tp-kartu tp-kartu--lebar">
                  <VIcon
                    size="18"
                    icon="tabler-notes"
                  />

                  <div class="tp-kartu__isi">
                    <div class="tp-kartu__label">
                      {{ t('pettyCash.detail.notes') }}
                    </div>

                    <div
                      class="tp-kartu__nilai"
                      :class="detail.notes ? '' : 'text-medium-emphasis'"
                    >
                      {{ detail.notes ?? t('pettyCash.detail.noNotes') }}
                    </div>
                  </div>
                </div>
              </div>

              <!--
                PERJALANAN DOKUMEN

                Kartunya TIDAK TETAP -- tiap peristiwa baru muncul setelah ia
                benar-benar terjadi, dan kisi yang mengatur lebarnya sendiri
                merapatkan sisanya tanpa meninggalkan kolom kosong di tengah.

                Penamaannya sama dengan Petty Cash: "Perjalanan Dokumen",
                bukan "Riwayat" atau "Linimasa", supaya orang yang berpindah
                antar kedua layar tidak perlu menerka keduanya hal yang sama.
              -->
              <div class="tp-seksi mt-5">
                <VIcon
                  size="16"
                  icon="tabler-route"
                />

                <span>{{ t('pettyCash.detail.sectionTimeline') }}</span>
              </div>

              <div class="tp-kisi mb-2">
                <div class="tp-kartu">
                  <VIcon
                    size="18"
                    icon="tabler-user-edit"
                  />

                  <div class="tp-kartu__isi">
                    <div class="tp-kartu__label">
                      {{ t('pettyCash.detail.createdBy') }}
                    </div>

                    <div class="tp-kartu__nilai">
                      {{ detail.requester ?? '-' }}
                    </div>

                    <div
                      v-if="detail.created_at"
                      class="tp-kartu__meta"
                    >
                      {{ tanggalJam(detail.created_at) }}
                    </div>
                  </div>
                </div>

                <div
                  v-if="detail.submitted_at"
                  class="tp-kartu"
                >
                  <VIcon
                    size="18"
                    icon="tabler-send"
                  />

                  <div class="tp-kartu__isi">
                    <div class="tp-kartu__label">
                      {{ t('pettyCash.detail.submittedAt') }}
                    </div>

                    <div class="tp-kartu__nilai">
                      {{ detail.submitted_by_name ?? '-' }}
                    </div>

                    <div class="tp-kartu__meta">
                      {{ tanggalJam(detail.submitted_at) }}
                    </div>
                  </div>
                </div>

                <!--
                  Kapan approvalnya tuntas. Sejak pengisian saldo dipindahkan
                  ke Jurnal Umum, tanggal ini TIDAK lagi menjawab "sejak kapan
                  uangnya ada" -- yang menjawab itu kartu di bawahnya.
                -->
                <div
                  v-if="detail.final_approved_at"
                  class="tp-kartu"
                >
                  <VIcon
                    size="18"
                    icon="tabler-circle-check"
                  />

                  <div class="tp-kartu__isi">
                    <div class="tp-kartu__label">
                      {{ t('pettyCash.detail.approvedAt') }}
                    </div>

                    <div class="tp-kartu__nilai">
                      {{ detail.final_approved_by ?? '-' }}
                    </div>

                    <div class="tp-kartu__meta">
                      {{ tanggalJam(detail.final_approved_at) }}
                    </div>
                  </div>
                </div>

                <!--
                  Sejak kapan uangnya benar-benar ada di kas kecil.

                  Ditampilkan juga saat BELUM terisi, selama dokumennya sudah
                  disetujui: justru keadaan itu yang perlu dijawab di layar,
                  sebab dokumen yang tertulis "Disetujui" di atas tetapi
                  saldonya tidak bergerak akan terbaca sebagai kesalahan
                  sistem kalau tidak ada yang menerangkannya.
                -->
                <div
                  v-if="detail.credited_at || detail.final_approved_at"
                  class="tp-kartu"
                >
                  <VIcon
                    size="18"
                    :icon="detail.credited_at ? 'tabler-wallet' : 'tabler-clock'"
                  />

                  <div class="tp-kartu__isi">
                    <div class="tp-kartu__label">
                      {{ t('pettyCash.topup.detail.creditedAt') }}
                    </div>

                    <div class="tp-kartu__nilai">
                      {{ detail.credited_at ? tanggalJam(detail.credited_at) : t('pettyCash.topup.detail.creditedPending') }}
                    </div>
                  </div>
                </div>

                <div
                  v-if="detail.rejected_at"
                  class="tp-kartu"
                >
                  <VIcon
                    size="18"
                    icon="tabler-circle-x"
                  />

                  <div class="tp-kartu__isi">
                    <div class="tp-kartu__label">
                      {{ t('pettyCash.topup.detail.rejectedAt') }}
                    </div>

                    <div class="tp-kartu__nilai">
                      {{ detail.rejected_by_name ?? '-' }}
                    </div>

                    <div class="tp-kartu__meta">
                      {{ tanggalJam(detail.rejected_at) }}
                    </div>
                  </div>
                </div>

                <div
                  v-if="detail.cancelled_at"
                  class="tp-kartu"
                >
                  <VIcon
                    size="18"
                    icon="tabler-ban"
                  />

                  <div class="tp-kartu__isi">
                    <div class="tp-kartu__label">
                      {{ t('pettyCash.topup.detail.cancelledAt') }}
                    </div>

                    <div class="tp-kartu__nilai">
                      {{ detail.cancelled_by_name ?? '-' }}
                    </div>

                    <div class="tp-kartu__meta">
                      {{ tanggalJam(detail.cancelled_at) }}
                    </div>
                  </div>
                </div>
              </div>

              <VAlert
                v-if="detail.rejection_notes"
                type="error"
                variant="tonal"
                density="compact"
                class="mb-3"
              >
                <strong>{{ t('pettyCash.detail.rejectionNotes') }}:</strong>
                {{ detail.rejection_notes }}
              </VAlert>

              <VAlert
                v-if="detail.cancellation_notes"
                type="warning"
                variant="tonal"
                density="compact"
                class="mb-3"
              >
                <strong>{{ t('pettyCash.detail.cancellationNotes') }}:</strong>
                {{ detail.cancellation_notes }}
              </VAlert>

              <!--
                PETTY CASH PADA PERIODE ITU

                Seksinya SELALU ada, juga ketika daftarnya tidak bisa
                disusun. Yang berubah hanya kalimatnya, dan ketiga kalimatnya
                menjawab pertanyaan yang berbeda:

                Rentang tak tercatat berbunyi "dokumen ini memang tidak pernah
                menyebut periodenya"; periode tanpa isi berbunyi "periodenya
                disebut, isinya kosong"; dan yang ada isinya menampilkan
                daftarnya.

                Tabelnya dibuat SAMA dengan yang di formulir pengajuan -- kolom
                yang sama, urutan yang sama, gaya yang sama. Orang yang
                memeriksa dokumen ini sebagian besar adalah orang yang pernah
                mengisinya; tabel yang berbeda bentuk memaksa mereka membaca
                ulang sesuatu yang sudah mereka kenal.
              -->
              <div class="tp-seksi mt-5">
                <VIcon
                  size="16"
                  icon="tabler-receipt"
                />

                <span>{{ t('pettyCash.topup.detail.basisSection') }}</span>
              </div>

              <VAlert
                v-if="!adaRentangDasar"
                type="info"
                variant="tonal"
                density="compact"
                class="mb-3"
              >
                {{ t('pettyCash.topup.detail.basisRangeMissing') }}
              </VAlert>

              <VAlert
                v-else-if="!dokumenDasar.length"
                type="warning"
                variant="tonal"
                density="compact"
                class="mb-3"
              >
                {{ t('pettyCash.topup.detail.basisNoneInRange') }}
              </VAlert>

              <template v-else>
                <div class="tp-dasar mb-2">
                  <VTable density="compact">
                    <thead>
                      <tr>
                        <th scope="col">
                          {{ t('pettyCash.topup.form.basisColNumber') }}
                        </th>
                        <th scope="col">
                          {{ t('pettyCash.topup.form.basisColReceived') }}
                        </th>
                        <th scope="col">
                          {{ t('pettyCash.topup.form.basisColRequester') }}
                        </th>
                        <th
                          scope="col"
                          class="text-end"
                        >
                          {{ t('pettyCash.topup.form.basisColAmount') }}
                        </th>
                      </tr>
                    </thead>

                    <tbody>
                      <tr
                        v-for="pc in dokumenDasar"
                        :key="pc.id"
                      >
                        <td>
                          <div class="font-weight-medium">
                            {{ pc.petty_cash_number }}
                          </div>

                          <div class="text-caption text-disabled">
                            {{ pc.department }} &middot;
                            {{ t('pettyCash.topup.form.basisClaimCount', { n: pc.claim_count }) }}
                          </div>
                        </td>

                        <td class="text-no-wrap">
                          {{ tanggalJam(pc.received_at) }}
                        </td>

                        <td>
                          {{ pc.requester }}

                          <!--
                            Yang MENERIMA uangnya, bila bukan pemohonnya
                            sendiri. Pada petty cash yang diwakilkan keduanya
                            berbeda orang, dan yang menandatangani pengisian
                            ini berhak tahu uangnya diambil siapa.
                          -->
                          <div
                            v-if="pc.received_by_name && pc.received_by_name !== pc.requester"
                            class="text-caption text-disabled"
                          >
                            {{ t('pettyCash.topup.detail.basisCollectedBy') }}:
                            {{ pc.received_by_name }}
                          </div>
                        </td>

                        <td class="text-end text-no-wrap">
                          Rp {{ rupiah(pc.total_amount) }}
                        </td>
                      </tr>
                    </tbody>
                  </VTable>
                </div>

                <div class="tp-dasar__jumlah mb-2">
                  <span class="text-medium-emphasis">
                    {{ t('pettyCash.topup.form.basisCount', { n: dokumenDasar.length }) }}
                  </span>

                  <span>
                    {{ t('pettyCash.topup.form.basisTotal') }}

                    <strong class="tp-dasar__angka">Rp {{ rupiah(jumlahDasar) }}</strong>
                  </span>
                </div>

                <!--
                  Cocok atau tidaknya dengan nominal yang tersimpan, dikatakan
                  TERUS TERANG -- bukan dibiarkan disimpulkan sendiri oleh yang
                  menyetujui dengan menjumlah kolom kanan di kepalanya.
                -->
                <VAlert
                  :type="dasarCocok ? 'success' : 'warning'"
                  variant="tonal"
                  density="compact"
                  class="mb-3"
                >
                  <template v-if="dasarCocok">
                    {{ t('pettyCash.topup.detail.basisSumMatches') }}
                  </template>

                  <template v-else>
                    {{
                      t('pettyCash.topup.detail.basisSumDiffers', {
                        dasar: rupiah(jumlahDasar),
                        nominal: rupiah(detail.amount),
                      })
                    }}
                  </template>
                </VAlert>
              </template>

              <!--
                LAMPIRAN

                Seksinya SELALU ada, juga ketika kosong. Dokumen tanpa bukti
                dan dokumen yang buktinya gagal dimuat terlihat sama persis
                kalau seksinya hilang begitu saja -- dan yang pertama adalah
                keterangan yang dibutuhkan penyetuju.
              -->
              <div class="tp-seksi mt-5">
                <VIcon
                  size="16"
                  icon="tabler-paperclip"
                />

                <span>{{ t('pettyCash.topup.detail.attachmentSection') }}</span>
              </div>

              <VAlert
                v-if="!detail.attachments || detail.attachments.length === 0"
                type="info"
                variant="tonal"
                density="compact"
                class="mb-3"
              >
                {{ t('pettyCash.topup.detail.attachmentEmpty') }}
              </VAlert>

              <div
                v-else
                class="tp-lampiran mb-3"
              >
                <a
                  v-for="satu in detail.attachments"
                  :key="`detail-lampiran-${satu.id}`"
                  class="tp-lampiran__baris tp-lampiran__baris--tautan"
                  :href="satu.url || undefined"
                  target="_blank"
                  rel="noopener noreferrer"
                >
                  <VIcon
                    size="18"
                    :icon="ikonBerkas(satu.mime_type, satu.original_filename || satu.filename)"
                  />

                  <span class="tp-lampiran__nama">
                    {{ satu.original_filename || satu.filename }}
                  </span>

                  <span class="tp-lampiran__ukuran">
                    {{ ukuranBerkas(satu.file_size) }}
                  </span>

                  <!--
                    Siapa yang menaruhnya. Bukan sekadar hiasan: bukti top up
                    boleh disusulkan lewat Ubah oleh siapa pun yang berhak
                    mengubah dokumennya, jadi pengunggahnya belum tentu
                    pemohonnya.
                  -->
                  <span
                    v-if="satu.uploaded_by_name"
                    class="tp-lampiran__oleh"
                  >
                    {{ satu.uploaded_by_name }}
                  </span>
                </a>
              </div>

              <!--
                RANTAI APPROVAL

                Seksinya selalu ada, dan kalimat kosongnya SAMA dengan FPU,
                Claim, Realisasi, dan Petty Cash.

                Sempat dua kali dibuat lain di sini -- mula-mula seksinya
                disembunyikan pada draft, lalu kalimatnya ditulis sendiri --
                dan dua-duanya dikembalikan. Satu layar yang berbunyi lain
                dari saudara-saudaranya membuat orang mengira ia bekerja
                dengan cara yang lain pula.
              -->
              <div class="tp-seksi mt-5">
                <VIcon
                  size="16"
                  icon="tabler-checklist"
                />

                <span>{{ t('pettyCash.detail.approvals') }}</span>
              </div>

              <VAlert
                v-if="!detail.approvals || detail.approvals.length === 0"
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
              >
                <VTimelineItem
                  v-for="(a, i) in detail.approvals"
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
                      class="text-caption text-medium-emphasis d-inline-flex align-center gap-1"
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
                    class="tp-kutipan mt-2"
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

          <VDivider />

          <!--
            KAKI KEPUTUSAN

            Approver yang membuka dialog ini untuk MEMBACA dokumennya tidak
            perlu menutupnya lagi hanya untuk menekan tombol di daftar.
            Membaca dan memutuskan adalah satu pekerjaan, jadi tempatnya
            satu layar -- sama seperti FPU, Claim, Realisasi, dan Petty Cash.

            Pintunya dari detail.can, kemampuan yang SAMA PERSIS dengan yang
            dipakai menu nomor di daftar. Disimpulkan ulang di sini, tombol
            di dialog akan berbeda dari menu di daftar pada hari salah
            satunya diperbaiki.

            Menu di daftar TETAP ADA. Yang satu untuk memutuskan cepat tanpa
            membuka apa-apa, yang satu untuk memutuskan sesudah membaca.
          -->
          <DocumentDecisionActions
            :can="detail?.can"
            :labels="{
              approve: t('pettyCash.action.approve'),
              reject: t('pettyCash.action.reject'),
              cancel: t('pettyCash.action.cancel'),
            }"
            :loading="{
              approve: aksiLoading,
              reject: aksiLoading,
              cancel: aksiLoading,
              return: kembaliLoading,
            }"
            :close-label="t('pettyCash.action.close')"
            @act="putuskanDariDetail"
            @close="detailDialog = false"
          />
        </VCard>
      </VDialog>

      <!--
        FORMULIR PENGAJUAN
        ================================================================
        Satu hal yang dijaga layar ini: NOMINALNYA TIDAK DIISI SIAPA PUN.
        Ia plafon dikurangi saldo, dihitung server, dan karena itu tidak
        pernah bisa melebihi plafon.

        Aturan itu dulu hanya ditulis sebagai kalimat di bawah angkanya.
        Sekarang ia DIGAMBAR: landasan bilahnya adalah plafon, dan saldo
        sekarang berjejer dengan nominal yang akan ditambahkan sampai
        landasan itu penuh. Yang membacanya tidak perlu memperkalikan apa
        pun untuk tahu bahwa keduanya berhenti tepat di plafon.
      -->
      <!--
        Kalender flatpickr dipasang ke <body>, DI LUAR DOM dialog ini. Tiga
        bawaan VDialog karenanya harus dimatikan -- pola yang sama sudah
        dipakai modal rincian Claim dan Perdin:

        - persistent: tanpa ini, klik pada tanggalnya terbaca sebagai klik
        di luar dialog, dan modalnya tertutup tepat saat tanggalnya dipilih.
        - retain-focus: jebakan fokus menarik fokus kembali ke dialog dan
        menutup kalendernya sebelum tanggalnya sempat terpilih.
        - no-click-animation: klik kalender tetap terhitung klik-luar, dan
        pada dialog persistent itu memicu animasi denyut yang membuatnya
        tampak seperti menolak.

        Penutupannya tetap ada lewat tombol X di kanan atas dan tombol Tutup
        di kaki dialog.
      -->
      <VDialog
        v-model="dialog"
        max-width="920"
        scrollable
        persistent
        no-click-animation
        :retain-focus="false"
      >
        <VCard>
          <VCardItem class="tp-kepala">
            <template #prepend>
              <VAvatar
                rounded
                size="42"
                variant="tonal"
                color="primary"
              >
                <VIcon
                  size="24"
                  :icon="editingId ? 'tabler-edit' : 'tabler-wallet'"
                />
              </VAvatar>
            </template>

            <VCardTitle>
              {{ editingId ? t('pettyCash.topup.form.editTitle') : t('pettyCash.topup.form.createTitle') }}
            </VCardTitle>

            <VCardSubtitle>
              {{ editingId ? nomorDiubah : t('pettyCash.topup.form.createSubtitle') }}
            </VCardSubtitle>

            <template #append>
              <VBtn
                icon
                size="small"
                variant="text"
                color="default"
                @click="dialog = false"
              >
                <VIcon icon="tabler-x" />
              </VBtn>
            </template>
          </VCardItem>

          <VDivider />

          <VCardText>
            <!--
              Satu bilah untuk dua pembacaan yang berbeda: dokumennya sedang
              diambil, atau keadaan kas kecilnya sedang dihitung. Keduanya
              berarti sama bagi yang menunggu, jadi tidak dipisah.
            -->
            <VProgressLinear
              v-if="memuatFormulir || keadaanLoading"
              indeterminate
              rounded
              color="primary"
              class="mb-5"
            />

            <!--
              CABANG KAS KECIL
              ============================================================
              Paling atas, karena ia yang menentukan seluruh sisanya: plafon
              yang terbaca, dokumen yang muncul, dan angka yang diajukan.
              Dulu isian ini berada di BAWAH daftar dokumen -- urutan yang
              meminta orang memilih rentang tanggal sebelum menyebut kas
              kecil mana yang sedang ia isi.

              Pilihannya seluruh cabang pegangan akun ini, bukan yang
              berplafon saja. Yang plafonnya belum diatur tetap muncul,
              ditandai pada daftarnya, lalu diterangkan di bawah isiannya --
              lihat keterangan plafonBelumDiatur.
            -->
            <div class="tp-seksi">
              <VIcon
                size="16"
                icon="tabler-building-bank"
              />

              <span>{{ t('pettyCash.topup.form.sectionBranch') }}</span>
            </div>

            <div class="mb-6">
              <VRow>
                <VCol
                  cols="12"
                  md="6"
                >
                  <VSelect
                    v-model="form.branch"
                    :items="holderBranchOptions"
                    :label="labelWajib('pettyCash.topup.form.branch')"
                    :disabled="!!editingId"
                    prepend-inner-icon="tabler-building"
                    :hint="editingId ? t('pettyCash.topup.form.branchLocked') : ''"
                    :persistent-hint="!!editingId"
                  >
                    <!--
                      Penandanya ada di DAFTARNYA, bukan hanya sesudah
                      dipilih: yang memegang beberapa cabang perlu tahu mana
                      yang sudah bisa dipakai sebelum ia memilih.
                    -->
                    <template #item="{ props: itemProps, item }">
                      <VListItem v-bind="itemProps">
                        <template
                          v-if="!item.raw.has_ceiling"
                          #subtitle
                        >
                          {{ t('pettyCash.topup.form.branchNoCeilingItem') }}
                        </template>
                      </VListItem>
                    </template>
                  </VSelect>
                </VCol>
              </VRow>

              <!--
                Cabangnya memang pegangannya, tetapi plafonnya belum diatur.
                Diterangkan BESERTA jalan keluarnya: tanpa menyebut Master
                Plafon Petty Cash, yang membacanya hanya tahu bahwa ia mentok
                dan tidak tahu kepada siapa hal itu diurus.
              -->
              <VAlert
                v-if="plafonBelumDiatur"
                type="warning"
                variant="tonal"
                density="compact"
                class="mt-4"
              >
                {{ t('pettyCash.topup.form.branchNoCeiling') }}
              </VAlert>
            </div>

            <!-- PAPAN PLAFON -->
            <div
              v-if="keadaan"
              class="tp-papan mb-6"
            >
              <div class="tp-papan__atas">
                <div class="tp-papan__sisi">
                  <div class="tp-papan__label">
                    {{ t('pettyCash.topup.form.ceiling') }}
                  </div>

                  <div class="tp-papan__plafon">
                    Rp {{ rupiah(keadaan.ceiling_amount) }}
                  </div>
                </div>

                <div class="tp-papan__sisi tp-papan__sisi--kanan">
                  <div class="tp-papan__label">
                    {{ t('pettyCash.topup.form.computed') }}
                  </div>

                  <div class="tp-papan__angka">
                    Rp {{ rupiah(keadaan.amount ?? 0) }}
                  </div>
                </div>
              </div>

              <!--
                Landasannya PLAFON, bukan 100% yang abstrak. Dibingkai supaya
                batas mentoknya tetap terlihat walau kedua ruasnya pendek --
                keluhan yang sama sudah muncul di panel saldo kas kecil.
              -->
              <div class="tp-bilah">
                <div
                  class="tp-bilah__isi tp-bilah__isi--saldo"
                  :style="{ inlineSize: `${persenSaldo}%` }"
                />

                <div
                  class="tp-bilah__isi tp-bilah__isi--topup"
                  :style="{ inlineSize: `${persenTopup}%` }"
                />

                <div
                  v-if="persenAmbang > 0 && persenAmbang < 100"
                  class="tp-bilah__ambang"
                  :style="{ insetInlineStart: `${persenAmbang}%` }"
                />
              </div>

              <div class="tp-kaki">
                <span class="tp-kaki__butir">
                  <i class="tp-titik tp-titik--saldo" />

                  {{ t('pettyCash.topup.form.balance') }}

                  <strong :class="keadaan.below_warning ? 'text-error' : ''">
                    Rp {{ rupiah(keadaan.balance) }}
                  </strong>
                </span>

                <span class="tp-kaki__butir">
                  <i class="tp-titik tp-titik--topup" />

                  {{ t('pettyCash.topup.form.willAdd') }}
                </span>

                <span
                  v-if="persenAmbang > 0 && persenAmbang < 100"
                  class="tp-kaki__butir text-disabled"
                >
                  <i class="tp-titik tp-titik--ambang" />

                  {{ t('pettyCash.topup.form.threshold', { percentage: keadaan.warning_percentage }) }}
                </span>
              </div>

              <div class="tp-papan__catatan">
                <VIcon
                  size="15"
                  icon="tabler-lock"
                />

                <span>{{ t('pettyCash.topup.form.fillsCeiling') }}</span>
              </div>
            </div>

            <!--
              DASAR TOP UP

              Rentang tanggalnya diisi orang; daftar dan jumlahnya dihitung
              server. Ditaruh SEBELUM keterangan dokumen karena inilah yang
              menentukan angkanya -- perihal dan catatan hanya melengkapi.
            -->
            <div class="tp-seksi">
              <VIcon
                size="16"
                icon="tabler-calendar-stats"
              />

              <span>{{ t('pettyCash.topup.form.sectionBasis') }}</span>
            </div>

            <VRow>
              <VCol
                cols="12"
                md="6"
              >
                <AppDateTimePicker
                  v-model="rentang.from"
                  :label="t('pettyCash.topup.form.rangeFrom')"
                  :config="konfigTanggalDialog"
                />
              </VCol>

              <VCol
                cols="12"
                md="6"
              >
                <AppDateTimePicker
                  v-model="rentang.to"
                  :label="t('pettyCash.topup.form.rangeTo')"
                  :config="konfigTanggalDialog"
                />
              </VCol>
            </VRow>

            <p class="text-caption text-medium-emphasis mt-1 mb-4">
              {{ t('pettyCash.topup.form.rangeHint') }}
            </p>

            <VProgressLinear
              v-if="dasarLoading"
              indeterminate
              rounded
              color="primary"
              class="mb-4"
            />

            <!-- Plafonnya belum diatur: tidak ada yang bisa dicari. -->
            <VAlert
              v-else-if="plafonBelumDiatur"
              type="warning"
              variant="tonal"
              density="compact"
              class="mb-4"
            >
              {{ t('pettyCash.topup.form.branchNoCeilingBasis') }}
            </VAlert>

            <!-- Rentangnya belum lengkap: belum ada yang bisa diperlihatkan. -->
            <VAlert
              v-else-if="!rentangLengkap"
              type="info"
              variant="tonal"
              density="compact"
              class="mb-4"
            >
              {{ t('pettyCash.topup.form.basisPickRange') }}
            </VAlert>

            <!-- Rentangnya lengkap tetapi tidak ada satu dokumen pun. -->
            <VAlert
              v-else-if="!dasarRows.length"
              type="warning"
              variant="tonal"
              density="compact"
              class="mb-4"
            >
              {{ t('pettyCash.topup.form.basisEmpty') }}
            </VAlert>

            <template v-else>
              <div class="tp-dasar mb-2">
                <VTable density="compact">
                  <thead>
                    <tr>
                      <th scope="col">
                        {{ t('pettyCash.topup.form.basisColNumber') }}
                      </th>
                      <th scope="col">
                        {{ t('pettyCash.topup.form.basisColReceived') }}
                      </th>
                      <th scope="col">
                        {{ t('pettyCash.topup.form.basisColRequester') }}
                      </th>
                      <th
                        scope="col"
                        class="text-end"
                      >
                        {{ t('pettyCash.topup.form.basisColAmount') }}
                      </th>
                    </tr>
                  </thead>

                  <tbody>
                    <tr
                      v-for="baris in dasarRows"
                      :key="baris.id"
                    >
                      <td>
                        <div class="font-weight-medium">
                          {{ baris.petty_cash_number }}
                        </div>

                        <div class="text-caption text-disabled">
                          {{ baris.department }} &middot;
                          {{ t('pettyCash.topup.form.basisClaimCount', { n: baris.claim_count }) }}
                        </div>
                      </td>

                      <td class="text-no-wrap">
                        {{ tanggalJam(baris.received_at) }}
                      </td>

                      <td>{{ baris.requester }}</td>

                      <td class="text-end text-no-wrap">
                        Rp {{ rupiah(baris.total_amount) }}
                      </td>
                    </tr>
                  </tbody>
                </VTable>
              </div>

              <div class="tp-dasar__jumlah mb-2">
                <span class="text-medium-emphasis">
                  {{ t('pettyCash.topup.form.basisCount', { n: dasarRows.length }) }}
                </span>

                <span>
                  {{ t('pettyCash.topup.form.basisTotal') }}

                  <strong class="tp-dasar__angka">Rp {{ rupiah(totalDasar) }}</strong>
                </span>
              </div>

              <p class="text-caption text-disabled mb-5">
                {{ t('pettyCash.topup.form.basisPreviewNote') }}
              </p>
            </template>

            <div class="tp-seksi">
              <VIcon
                size="16"
                icon="tabler-file-text"
              />

              <span>{{ t('pettyCash.topup.form.sectionDoc') }}</span>
            </div>

            <VRow>
              <VCol
                cols="12"
                md="6"
              >
                <AppDateTimePicker
                  v-model="form.date"
                  :label="labelWajib('pettyCash.topup.form.date')"
                  :config="konfigTanggalDialog"
                />
              </VCol>

              <VCol cols="12">
                <!--
                  Dikosongkan, server mengisinya "Pengisian kembali kas kecil".
                  Itu ditulis sebagai placeholder, bukan disembunyikan: perihal
                  yang muncul sendiri tanpa diketik juga harus bisa diduga
                  sebelum dokumennya jadi.
                -->
                <VTextField
                  v-model="form.subject"
                  :label="t('pettyCash.topup.form.subject')"
                  :placeholder="t('pettyCash.topup.form.subjectPlaceholder')"
                  :maxlength="BATAS_PERIHAL"
                  prepend-inner-icon="tabler-text-caption"
                  persistent-placeholder
                  counter
                />
              </VCol>

              <VCol cols="12">
                <VTextarea
                  v-model="form.notes"
                  rows="3"
                  auto-grow
                  :label="t('pettyCash.topup.form.notes')"
                  :placeholder="t('pettyCash.topup.form.notesPlaceholder')"
                  :maxlength="BATAS_CATATAN"
                  counter
                />
              </VCol>

              <!--
                LAMPIRAN

                Dipilih lewat VFileInput, tetapi daftarnya TIDAK ditampilkan
                oleh VFileInput itu sendiri. Chip bawaannya tidak bisa dibuang
                satu per satu, dan tidak memperlihatkan ukuran berkasnya --
                padahal ukuran itulah yang menentukan diterima atau tidaknya.

                Jadi isinya langsung dipindahkan ke lampiranBaru lalu isiannya
                dikosongkan kembali, dan daftarnya digambar sendiri di bawah.
              -->
              <VCol cols="12">
                <VFileInput
                  :model-value="[]"
                  multiple
                  :chips="false"
                  :show-size="false"
                  prepend-icon=""
                  prepend-inner-icon="tabler-paperclip"
                  :accept="terimaEkstensi"
                  :label="t('pettyCash.topup.form.attachments.label')"
                  :hint="t('pettyCash.topup.form.attachments.hint', { max: LAMPIRAN_MAKS_KB })"
                  persistent-hint
                  @update:model-value="terimaLampiran"
                />
              </VCol>

              <!--
                Berkas yang DITOLAK layar.

                Ditampilkan di sini, bukan lewat toast: orang yang memilih
                lima berkas sekaligus perlu melihat yang mana saja yang
                bermasalah, dan lima toast bertumpuk justru menutupi
                formulirnya.
              -->
              <VCol
                v-if="lampiranDitolak.length"
                cols="12"
                class="pt-0"
              >
                <VAlert
                  type="error"
                  variant="tonal"
                  density="compact"
                >
                  <ul class="tp-lampiran-tolak">
                    <li
                      v-for="(pesan, urut) in lampiranDitolak"
                      :key="`tolak-${urut}`"
                    >
                      {{ pesan }}
                    </li>
                  </ul>
                </VAlert>
              </VCol>

              <!-- Bukti yang SUDAH ada di server; hanya terisi di layar Ubah. -->
              <VCol
                v-if="lampiranLama.length"
                cols="12"
                class="pt-0"
              >
                <div class="text-caption text-medium-emphasis mb-2">
                  {{ t('pettyCash.topup.form.attachments.existing') }}
                </div>

                <div class="tp-lampiran">
                  <div
                    v-for="satu in lampiranLama"
                    :key="`lama-${satu.id}`"
                    class="tp-lampiran__baris"
                    :class="{ 'tp-lampiran__baris--dibuang': lampiranDibuang.includes(satu.id) }"
                  >
                    <VIcon
                      size="18"
                      :icon="ikonBerkas(satu.mime_type, satu.original_filename || satu.filename)"
                    />

                    <a
                      class="tp-lampiran__nama"
                      :href="satu.url || undefined"
                      target="_blank"
                      rel="noopener noreferrer"
                    >
                      {{ satu.original_filename || satu.filename }}
                    </a>

                    <span class="tp-lampiran__ukuran">
                      {{ ukuranBerkas(satu.file_size) }}
                    </span>

                    <!--
                      Dibuang, tetapi bisa dikembalikan sampai Simpan ditekan.
                      Yang terlanjur salah tekan tidak harus menutup formulir
                      lalu mengulang dari awal.
                    -->
                    <VBtn
                      v-if="!lampiranDibuang.includes(satu.id)"
                      icon
                      size="x-small"
                      variant="text"
                      color="error"
                      :title="t('pettyCash.topup.form.attachments.remove')"
                      @click="buangLampiranLama(satu.id)"
                    >
                      <VIcon
                        icon="tabler-trash"
                        size="16"
                      />
                    </VBtn>

                    <VBtn
                      v-else
                      size="x-small"
                      variant="text"
                      color="primary"
                      class="text-none"
                      @click="kembalikanLampiranLama(satu.id)"
                    >
                      {{ t('pettyCash.topup.form.attachments.undo') }}
                    </VBtn>
                  </div>
                </div>
              </VCol>

              <!-- Berkas baru yang menunggu dikirim. -->
              <VCol
                v-if="lampiranBaru.length"
                cols="12"
                class="pt-0"
              >
                <div class="text-caption text-medium-emphasis mb-2">
                  {{ t('pettyCash.topup.form.attachments.pending', { n: lampiranBaru.length }) }}
                </div>

                <div class="tp-lampiran">
                  <div
                    v-for="(berkas, urut) in lampiranBaru"
                    :key="`baru-${berkas.name}-${berkas.size}`"
                    class="tp-lampiran__baris"
                  >
                    <VIcon
                      size="18"
                      :icon="ikonBerkas(berkas.type, berkas.name)"
                    />

                    <span class="tp-lampiran__nama">{{ berkas.name }}</span>

                    <span class="tp-lampiran__ukuran">
                      {{ ukuranBerkas(berkas.size) }}
                    </span>

                    <VBtn
                      icon
                      size="x-small"
                      variant="text"
                      color="error"
                      :title="t('pettyCash.topup.form.attachments.remove')"
                      @click="buangLampiranBaru(urut)"
                    >
                      <VIcon
                        icon="tabler-trash"
                        size="16"
                      />
                    </VBtn>
                  </div>
                </div>
              </VCol>
            </VRow>

            <!--
              Penahannya diumumkan SESUDAH isiannya, berdampingan dengan
              tombol yang tertahan -- bukan di atas, di tempat yang sudah
              terlewat saat tombolnya ternyata mati.
            -->
            <VAlert
              v-if="keadaanBelumTerbaca"
              type="warning"
              variant="tonal"
              density="compact"
              class="mt-4"
            >
              {{ t('pettyCash.topup.form.noState') }}
            </VAlert>

            <!--
              Dua kalimat untuk dua keadaan yang berbeda tindakannya.

              Dokumen yang masih berjalan bisa diselesaikan atau dibatalkan
              pemiliknya. Dokumen yang sudah DISETUJUI menunggu Jurnal Umum
              atasnya, dan sejak 17 Des 2026 juga bisa dibatalkan selama
              belum ditarik ke sana. Dua kalimat karena jalan keluarnya
              memang berbeda: yang pertama tinggal diselesaikan, yang kedua
              menunggu meja lain.
            -->
            <VAlert
              v-else-if="adaYangBerjalan && keadaan?.running_topup"
              type="warning"
              variant="tonal"
              density="compact"
              class="mt-4"
            >
              <template v-if="keadaan.running_topup.status === 'APPROVED'">
                {{ t('pettyCash.topup.form.runningApproved', {
                  number: keadaan.running_topup.topup_number,
                }) }}
              </template>

              <template v-else>
                {{ t('pettyCash.topup.form.running', {
                  number: keadaan.running_topup.topup_number,
                  status: labelStatus(keadaan.running_topup.status),
                }) }}
              </template>
            </VAlert>

            <VAlert
              v-else-if="sudahPenuh"
              type="info"
              variant="tonal"
              density="compact"
              class="mt-4"
            >
              {{ t('pettyCash.topup.form.full') }}
            </VAlert>
          </VCardText>

          <VDivider />

          <VCardActions class="tp-aksi">
            <VSpacer />

            <VBtn
              variant="tonal"
              color="secondary"
              class="text-none"
              :disabled="saving"
              @click="dialog = false"
            >
              {{ t('pettyCash.action.close') }}
            </VBtn>

            <VBtn
              color="primary"
              variant="elevated"
              class="text-none"
              prepend-icon="tabler-device-floppy"
              :loading="saving"
              :disabled="!bisaSimpan"
              @click="save"
            >
              {{ t('pettyCash.action.save') }}
            </VBtn>
          </VCardActions>
        </VCard>
      </VDialog>

      <!--
        KEMBALIKAN UNTUK REVISI

        Dialognya sendiri, bukan menumpang dialog aksi di bawah: alasannya
        WAJIB di sini, dan kirimannya bernama `reason`, bukan `notes`.
      -->
      <DecisionDialog
        v-model="kembaliDialog"
        :title="t('common.revision.dialogTitle', { number: kembaliRow?.topup_number || '-' })"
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
              {{ aksiAktif.row.topup_number }} — {{ rupiah(aksiAktif.row.amount) }}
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
  </div>
</template>

<style scoped>
/* Subtitle halaman boleh membungkus, bukan dipotong elipsis. */
.pc-header :deep(.v-card-subtitle) {
  overflow: visible;
  line-height: 1.5;
  text-overflow: clip;
  white-space: normal;
}

.pc-header__text {
  flex: 1 1 320px;
  max-inline-size: 760px;
  min-inline-size: 0;
}

/*
|--------------------------------------------------------------------------
| Modal pengajuan
|--------------------------------------------------------------------------
*/
.tp-kepala :deep(.v-card-subtitle) {
  overflow: visible;
  opacity: 1;
  text-overflow: clip;
  white-space: normal;
}

.tp-papan {
  border: 1px solid rgba(var(--v-theme-on-surface), 0.12);
  border-radius: 8px;
  background: rgba(var(--v-theme-on-surface), 0.03);
  padding-block: 16px;
  padding-inline: 18px;
}

.tp-papan__atas {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  justify-content: space-between;
  gap: 12px;
  margin-block-end: 12px;
}

.tp-papan__sisi {
  min-inline-size: 0;
}

.tp-papan__sisi--kanan {
  text-align: end;
}

.tp-papan__label {
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-size: 0.75rem;
  letter-spacing: 0.03em;
  line-height: 1.2;
  margin-block-end: 2px;
  text-transform: uppercase;
}

.tp-papan__plafon {
  font-size: 1rem;
  font-weight: 500;
  line-height: 1.3;
}

.tp-papan__angka {
  color: rgb(var(--v-theme-primary));
  font-size: 1.5rem;
  font-weight: 600;
  line-height: 1.2;
}

/*
| Landasannya plafon. Dibingkai, bukan hanya diberi latar: lihat panel saldo
| kas kecil -- latar berwarna samar saja tidak memperlihatkan batas mentoknya
| ketika kedua ruasnya pendek.
*/
.tp-bilah {
  position: relative;
  display: flex;
  overflow: hidden;
  padding: 2px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.22);
  border-radius: 999px;
  background: rgba(var(--v-theme-on-surface), 0.06);
  block-size: 14px;
  gap: 2px;
}

.tp-bilah__isi {
  border-radius: 999px;
  block-size: 100%;
  transition: inline-size 0.45s ease;
}

.tp-bilah__isi--saldo {
  background: rgb(var(--v-theme-success));
}

/*
| Diberi garis miring, bukan sekadar warna lain: ruas ini adalah uang yang
| BELUM ADA -- ia baru ada setelah disetujui dan dikirim. Dibedakan dari
| saldo yang sungguh sudah di tangan.
*/
.tp-bilah__isi--topup {
  background:
    repeating-linear-gradient(
      135deg,
      rgb(var(--v-theme-primary)),
      rgb(var(--v-theme-primary)) 4px,
      rgba(var(--v-theme-primary), 0.55) 4px,
      rgba(var(--v-theme-primary), 0.55) 8px
    );
}

.tp-bilah__ambang {
  position: absolute;
  background: rgba(var(--v-theme-on-surface), 0.55);
  inline-size: 2px;
  inset-block: 0;
}

.tp-kaki {
  display: flex;
  flex-wrap: wrap;
  column-gap: 18px;
  font-size: 0.8125rem;
  margin-block-start: 10px;
  row-gap: 4px;
}

.tp-kaki__butir {
  display: inline-flex;
  align-items: center;
  color: rgba(var(--v-theme-on-surface), 0.72);
  gap: 6px;
}

.tp-titik {
  display: inline-block;
  border-radius: 50%;
  block-size: 8px;
  inline-size: 8px;
}

.tp-titik--saldo {
  background: rgb(var(--v-theme-success));
}

.tp-titik--topup {
  background: rgb(var(--v-theme-primary));
}

.tp-titik--ambang {
  border-radius: 1px;
  background: rgba(var(--v-theme-on-surface), 0.55);
  block-size: 10px;
  inline-size: 2px;
}

.tp-papan__catatan {
  display: flex;
  align-items: flex-start;
  border-block-start: 1px dashed rgba(var(--v-theme-on-surface), 0.12);
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-size: 0.75rem;
  gap: 6px;
  line-height: 1.45;
  margin-block-start: 12px;
  padding-block-start: 10px;
}

/*
|--------------------------------------------------------------------------
| Kartu keterangan di modal detail
|--------------------------------------------------------------------------
| Kisinya auto-fit, bukan jumlah kolom tetap: kartunya bertambah dan
| berkurang mengikuti perjalanan dokumen -- draft punya dua, dokumen yang
| sudah disetujui punya empat -- dan kolom tetap akan menyisakan ruang kosong
| di tengah pada keadaan yang paling sering dilihat orang. Kosong di tengah
| terbaca seperti ada yang gagal dimuat.
|
| Angka-angkanya DISALIN PERSIS dari .pc-detail__* di modal detail Petty
| Cash: lebar minimum kolom, jarak kisi, radius, bingkai, ukuran label dan
| nilai. Dua modul bersaudara yang menampilkan keterangan sejenis tidak
| boleh berbeda ukuran -- orang yang berpindah antar keduanya akan mengira
| ia melihat dua jenis informasi.
|
| Dipakai HANYA di modal detail. Kelas .tp-isian yang datar, yang dulu
| menyusun seluruh keterangan ini sebagai satu kisi tanpa batas, ikut dibuang
| bersama templatnya -- tidak ada lagi yang memakainya.
*/
.tp-kisi {
  display: grid;
  gap: 0.75rem;
  grid-template-columns: repeat(auto-fit, minmax(13.5rem, 1fr));
}

.tp-kartu {
  display: flex;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 10px;
  gap: 0.625rem;
  padding-block: 0.625rem;
  padding-inline: 0.75rem;
}

.tp-kartu .v-icon {
  color: rgba(var(--v-theme-primary), 0.75);
  margin-block-start: 0.125rem;
}

/* Perihal dan catatan: satu kartu selebar kisinya, karena isinya kalimat. */
.tp-kartu--lebar {
  grid-column: 1 / -1;
}

/*
| Tanpa ini nilai yang panjang MELEBARKAN kolomnya, dan kisi auto-fit lalu
| menjatuhkan kartu di sebelahnya ke baris berikutnya.
*/
.tp-kartu__isi {
  min-inline-size: 0;
}

.tp-kartu__label {
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-size: 0.7rem;
  font-weight: 600;
  letter-spacing: 0.04em;
  text-transform: uppercase;
}

.tp-kartu__nilai {
  font-size: 0.9rem;
  font-weight: 500;
  line-height: 1.45;
  overflow-wrap: anywhere;
  white-space: pre-line;
}

/*
| Baris ketiga kartu perjalanan: JAMNYA, di bawah namanya.
|
| Sebelumnya jam dan nama berdempet pada satu baris dipisah titik tengah,
| dan pada kartu sesempit ini keduanya hampir selalu terpotong di tengah
| nama. Dipisah dua baris, nama tetap utuh dan jamnya terbaca sebagai
| keterangan -- bukan sebagai bagian dari namanya.
*/
.tp-kartu__meta {
  color: rgba(var(--v-theme-on-surface), 0.55);
  font-size: 0.75rem;
}

/*
| Daftar petty cash yang mendasari top up.
|
| Tingginya dibatasi, bukan dibiarkan memanjang: satu rentang sebulan bisa
| berisi puluhan dokumen, dan tanpa batas ini tombol Simpan terdorong jauh
| ke bawah dialog yang sudah panjang.
*/
.tp-dasar {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  max-block-size: 260px;
  overflow-y: auto;
}

.tp-dasar__jumlah {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  font-size: 0.8125rem;
  gap: 8px;
}

.tp-dasar__angka {
  color: rgb(var(--v-theme-primary));
  font-size: 1rem;
  margin-inline-start: 4px;
}

.tp-seksi {
  display: flex;
  align-items: center;
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-size: 0.75rem;
  font-weight: 500;
  gap: 6px;
  letter-spacing: 0.04em;
  margin-block-end: 8px;
  text-transform: uppercase;
}

/*
| Penanda "sudah jadi Jurnal Umum".
|
| Sengaja TIDAK berwarna status dan tidak berlatar: ia keterangan di bawah
| chip, bukan status kedua. Yang membacanya harus langsung melihat bahwa
| bobotnya lebih ringan daripada chip di atasnya.
*/
.tp-penanda-jurnal {
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-size: 0.75rem;
  line-height: 1.3;
  margin-block-start: 4px;
}

/* Daftar lampiran: dipakai formulir maupun dialog detail. */
.tp-lampiran {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.tp-lampiran__baris {
  display: flex;
  align-items: center;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  gap: 8px;
  padding-block: 6px;
  padding-inline: 10px;
}

/*
| Baris yang SELURUHNYA tautan, dipakai di dialog detail. Warnanya
| dikembalikan ke warna teks biasa supaya ia tidak terbaca seperti tautan
| biru di tengah daftar -- yang menerangkan bahwa ia bisa dibuka adalah
| ikonnya dan perubahan latar saat disentuh.
*/
.tp-lampiran__baris--tautan {
  color: inherit;
  text-decoration: none;
  transition: background-color 0.15s ease;
}

.tp-lampiran__baris--tautan:hover {
  background-color: rgba(var(--v-theme-primary), 0.06);
}

/*
| Yang ditandai dibuang: masih terbaca, tetapi jelas tidak akan ikut.
| Disembunyikan sama sekali akan membuat tombol "kembalikan" tidak punya
| tempat berdiri.
*/
.tp-lampiran__baris--dibuang {
  opacity: 0.55;
}

.tp-lampiran__nama {
  overflow: hidden;
  flex: 1 1 auto;
  color: inherit;
  font-size: 0.8125rem;
  text-decoration: none;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.tp-lampiran__baris--dibuang .tp-lampiran__nama {
  text-decoration: line-through;
}

a.tp-lampiran__nama:hover {
  text-decoration: underline;
}

.tp-lampiran__ukuran {
  flex: 0 0 auto;
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-size: 0.75rem;
}

.tp-lampiran__oleh {
  overflow: hidden;
  flex: 0 0 auto;
  color: rgba(var(--v-theme-on-surface), 0.45);
  font-size: 0.75rem;
  max-inline-size: 11rem;
  text-overflow: ellipsis;
  white-space: nowrap;
}

/* Daftar berkas yang ditolak layar, di dalam VAlert. */
.tp-lampiran-tolak {
  margin: 0;
  padding-inline-start: 1.1rem;
}

/* Catatan penyetuju, dibedakan dari teks biasa di sekitarnya. */
.tp-kutipan {
  background: rgba(var(--v-theme-on-surface), 0.04);
  border-end-end-radius: 4px;
  border-inline-start: 3px solid rgba(var(--v-theme-on-surface), 0.2);
  border-start-end-radius: 4px;
  font-size: 0.8125rem;
  line-height: 1.5;
  padding-block: 6px;
  padding-inline: 12px;
}

.tp-aksi {
  gap: 8px;
  padding-block: 14px;
  padding-inline: 20px;
}

/*
| Nomor dokumen yang bisa diklik. Kursornya berubah dan garis bawahnya
| muncul saat disentuh -- tanpa itu, yang membacanya tidak punya alasan
| menduga nomornya bisa ditekan.
*/
.tp-nomor {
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
.tp-nomor:focus-visible {
  outline: 2px solid rgb(var(--v-theme-primary));
  outline-offset: 2px;
}

.tp-bilah-muat {
  block-size: 4px;
}

/*
| Baris yang menunggu approval ORANG INI.
|
| Warna dan kepekatannya SAMA PERSIS dengan .ca-row-need-approval di FPU dan
| Realisasi, .cl-row-need-approval di Claim, dan .pc-row-need-approval di
| Petty Cash -- satu keadaan yang sama harus terlihat sama di seluruh modul,
| supaya orang mengenalinya tanpa mempelajarinya lagi di tiap layar.
|
| Penentunya can.approve, yang datang dari server: ia bukan sekadar "dokumen
| ini sedang berjalan", melainkan "giliran Anda". Dokumen yang menunggu
| approval orang lain sengaja tidak berwarna -- kalau semua baris IN PROGRESS
| ikut berwarna, warnanya berhenti menunjuk siapa pun.
*/
.tp-row-need-approval {
  background: rgba(var(--v-theme-warning), 0.06);
}

/*
| Tabel daftar: selebar layar, tanpa gulir ke kanan.
|
| Sel kini dua baris (isi + keterangan kecil), jadi tinggi baku 48px Vuetify
| diganti bantalan atas-bawah supaya keterangannya tidak menempel ke garis.
*/
.tp-tabel.v-table > .v-table__wrapper > table > tbody > tr > td {
  block-size: auto;
  padding-block: 10px;
}

.tp-tabel .tp-sel-cabang,
.tp-tabel .tp-sel-pemohon {
  min-inline-size: 140px;
}

/*
| Ponsel: enam kolom pun tidak muat di 390px, jadi barisnya ditumpuk.
|
|   No  Nomor ............ Status
|       Cabang · tanggal
|       Pemohon ......... Nominal
|
| Kepala tabel disembunyikan; setiap sel sudah membawa keterangannya sendiri.
*/
@media (max-width: 599.98px) {
  .tp-tabel thead {
    display: none;
  }

  .tp-tabel.v-table > .v-table__wrapper > table > tbody > tr {
    display: grid;
    align-items: start;
    gap: 6px 12px;
    grid-template-areas:
      "no nomor status"
      "no cabang cabang"
      "no pemohon nominal";
    grid-template-columns: auto minmax(0, 1fr) auto;
    padding-block: 12px;
    padding-inline: 16px;
  }

  .tp-tabel.v-table > .v-table__wrapper > table > tbody > tr:not(:last-child) {
    border-block-end: thin solid rgba(var(--v-border-color), var(--v-border-opacity));
  }

  .tp-tabel.v-table > .v-table__wrapper > table > tbody > tr > td {
    display: block;
    padding: 0;
    border-block-end: none;
  }

  .tp-tabel .tp-sel-no {
    grid-area: no;
    inline-size: auto;
    min-inline-size: 1.5rem;
  }

  .tp-tabel .tp-sel-nomor { grid-area: nomor; }
  .tp-tabel .tp-sel-cabang { grid-area: cabang; min-inline-size: 0; }
  .tp-tabel .tp-sel-pemohon { grid-area: pemohon; min-inline-size: 0; }
  .tp-tabel .tp-sel-nominal { grid-area: nominal; }

  .tp-tabel .tp-sel-status {
    grid-area: status;
    justify-self: end;
  }

  .tp-tabel.v-table > .v-table__wrapper > table > tbody > tr.tp-baris-kosong {
    display: block;
  }
}

/* Hanya nomornya, bukan teks lencana di bawahnya (VChip juga <span>). */
.tp-nomor:hover .tp-nomor__teks {
  text-decoration: underline;
}

/*
| Kolom nomor urut dibuat sesempit mungkin dan rata kanan: ia penanda
| tempat, bukan data, dan tidak boleh ikut mendesak kolom nomor dokumen.
*/
.tp-urut {
  inline-size: 56px;
  text-align: end;
}
</style>
