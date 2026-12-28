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
  showWarningToast,
} from '@/utils/alert'
import { getApiErrorMessage } from '@/utils/apiHelper'
import { buildPrintLoadingPage } from '@/utils/printLoadingPage'
import { usePermissionStore } from '@/stores/permission'
import { usePolling } from '@core/composable/usePolling'
import { useNotificationRefresh } from '@core/composable/useNotificationRefresh'
import { useDebouncedSearch } from '@core/composable/useDebouncedSearch'
import { useRefreshStamp } from '@core/composable/useRefreshStamp'
import type { OpsiMuat } from '@core/composable/useRefreshStamp'
import { formatUang } from '@/utils/numberFormatter'
import { documentStatusColor } from '@/utils/documentStatus'
import { approvalStatusColor } from '@/utils/approvalStatus'
import { useNavigationStore } from '@/stores/navigation'
import TruncatedText from '@/components/common/TruncatedText.vue'
import DecisionDialog from '@/components/approval/DecisionDialog.vue'
import RevisionHistory from '@/components/fund_request/RevisionHistory.vue'
import type { RevisionEntry } from '@/components/fund_request/revision'

/*
|--------------------------------------------------------------------------
| Daftar Journal Voucher
|--------------------------------------------------------------------------
| Bentuknya mengikuti daftar Other Payment: penyaring di atas, tabel di
| bawah, dan rinciannya dibuka sebagai dialog -- bukan halaman tersendiri,
| karena yang dibaca di sana tidak panjang.
|
| Alur approvalnya sejak 16 Des 2026: Ajukan dari daftar, lalu Setujui /
| Tolak / Kembalikan dari daftar maupun dari dalam dialog detail. Ketiga
| keputusan itu memakai satu DecisionDialog -- komponen yang sama dengan
| FPU, Claim, dan Other Payment -- supaya approver yang berpindah modul
| menemui dialog yang sama persis.
|--------------------------------------------------------------------------
*/

interface VoucherRow {
  public_id: string
  voucher_number: string
  date: string | null
  document_type: string
  document_type_label: string
  source_number: string | null
  source_amount: number
  branch: string | null

  /* Nama cabang versi Accurate; terpisah dari cabang aplikasi di atas. */
  branch_name: string | null

  department: string | null
  debit_account_no: string | null
  debit_account_name: string | null
  credit_account_no: string | null
  credit_account_name: string | null
  total_amount: number
  notes: string | null

  /* Banyaknya bukti pada dokumen sumbernya; 0 berarti tidak ada yang bisa digabung. */
  source_attachment_count: number

  status: string
  created_by_name: string | null
  created_at: string | null
  submitted_by_name: string | null
  submitted_at: string | null
  final_approved_by_name: string | null
  final_approved_at: string | null
  rejected_by_name: string | null
  rejected_at: string | null
  rejection_notes: string | null
  cancelled_by_name: string | null
  cancelled_at: string | null
  cancellation_notes: string | null
  can: {
    update: boolean
    delete: boolean
    submit: boolean

    /*
    | Ketiganya dijawab RANTAI APPROVAL, bukan izin: izin hanya menjawab
    | "orang ini termasuk yang pernah boleh menyetujui Jurnal Umum", yang
    | menentukan giliran siapa sekarang adalah baris approval bertahap
    | WAITING. Dikirim terpisah walau nilainya kini selalu sama -- lihat
    | keterangannya di controller.
    */
    approve: boolean
    reject: boolean
    return: boolean

    /*
    | Membatalkan: izin + cakupan + status APPROVED, bukan rantai approval.
    | Rantainya sudah habis -- yang membatalkan pemegang izin, bukan penilai
    | berikutnya.
    */
    cancel: boolean

    /*
    | Mencetak: izin VIEW + status APPROVED. Tidak ada izin cetak tersendiri
    | -- yang boleh membaca vouchernya boleh pula memegang kertasnya.
    */
    print: boolean
  }
  source?: SumberRincian | null

  /*
  | Keduanya hanya ikut pada jawaban show(), bukan pada tiap baris daftar:
  | masing-masing butuh kueri tersendiri per dokumen, dan hanya terbaca
  | saat dialog detailnya dibuka.
  */
  approvals?: RiwayatApproval[]
  revisions?: RevisionEntry[]

  /*
  | Bukti dari dokumen sumbernya: berapa yang dipegang voucher ini, dan
  | berapa yang sudah sampai Accurate. Angkanya, bukan daftarnya -- berkasnya
  | sendiri diunggah dan dibaca di halaman Top Up Petty Cash.
  */
  attachments?: {
    total: number
    terkirim: number
  }
}

/* Satu tahap pada rantai persetujuan voucher ini. */
interface RiwayatApproval {
  step: number | null
  role: string | null
  approver: string | null
  status: string | null
  acted_at: string | null
  notes: string | null
}

interface SumberRincian {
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
}

interface PilihanTeks {
  value: string | number
  title: string
}

const { t, te, locale } = useI18n()
const router = useRouter()
const permissionStore = usePermissionStore()
const navigationStore = useNavigationStore()

const ENDPOINT = '/general-ledger/journal-voucher'

const canView = computed(() => permissionStore.can('journal_voucher.view'))
const canCreate = computed(() => permissionStore.can('journal_voucher.create'))
const canExport = computed(() => permissionStore.can('journal_voucher.export'))

const rows = ref<VoucherRow[]>([])
const loading = ref(false)
const daftarPernahDimuat = ref(false)

/*
| Jawaban server soal apa yang boleh dilakukan orang ini SECARA UMUM --
| bukan per baris. Satu-satunya yang dibaca layar dari sini adalah
| is_approver: penentu tampil tidaknya saringan "menunggu approval saya".
*/
const abilities = ref({ is_approver: false })

/* Satu tindakan sedang berjalan: menyetujui, menolak, atau mengembalikan. */
const memproses = ref(false)

/*
| Jam penyegaran daftar. Penyegaran senyap tidak memasang bilah pemuatan,
| jadi tanpa penanda apa pun pembacanya tidak punya cara tahu angka di layar
| itu per kapan. Jamnya hanya maju bila jawaban server benar-benar masuk.
*/
const { disegarkanPada, gagalBeruntun, jamSegar, tandaiBerhasil, tandaiGagal } = useRefreshStamp()

const currentPage = ref(1)
const rowPerPage = ref(25)
const totalData = ref(0)
const totalPage = ref(1)

/*
| Kolom yang belum diisi bernilai NULL, bukan string kosong.
|
| Bagi Vuetify, '' tetap sebuah nilai: labelnya naik ke atas kolom dan yang
| tersisa di dalamnya ruang putih kosong -- kolom yang tampak sudah terisi
| sesuatu yang tidak terbaca. Hanya null yang membuatnya menawarkan labelnya
| sendiri sebagai teks penuntun, seperti Department yang sejak semula null.
*/
const filter = reactive({
  search: '',
  status: null as string | null,
  branch: null as string | null,
  departmentId: null as number | null,
  dateFrom: '',
  dateTo: '',
})

/*
| Sakelar "hanya yang menunggu approval saya".
|
| Di luar filter reaktif di atas dengan sengaja: ia bukan isian yang
| dikosongkan Reset bersama yang lain -- lihat resetFilter.
*/
const onlyWaitingMyApproval = ref(false)

const statusList = ref<string[]>([])

const branchList = ref<PilihanTeks[]>([])
const departmentList = ref<PilihanTeks[]>([])

/*
| Cakupan izin lihat, dijawab server.
|
| Dipakai memutuskan saringan cabang dan department perlu ditampilkan atau
| tidak -- menyaring menurut cabang tidak ada artinya bagi orang yang memang
| hanya melihat satu cabang. Ini PENAMPILAN; yang menjaga tetap server.
*/
const scope = ref<string>('NONE')

const banyakCabang = computed<boolean>(() =>
  scope.value === 'ALL' || branchList.value.length > 1,
)

const banyakDepartment = computed<boolean>(() =>
  scope.value === 'ALL' || departmentList.value.length > 1,
)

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

const labelStatus = (status: string | null | undefined): string => {
  const kunci = String(status ?? '').trim()

  if (kunci === '')
    return '-'

  /*
   * Diperiksa dengan te() lebih dulu: status yang belum punya terjemahan
   * harus tampil apa adanya, bukan sebagai kunci mentah
   * "journal_voucher.status.XXX".
   */
  const kunciPenuh = `journal_voucher.status.${kunci}`

  return te(kunciPenuh) ? t(kunciPenuh) : kunci
}

/*
| Pilihan status memakai label terjemahan, bukan kode mentahnya.
|
| Chip di tabel sudah menulis "Proses Approval"; penyaring yang menawarkan
| "IN PROGRESS" memaksa pembacanya menerjemahkan sendiri antara dua tempat
| yang membicarakan hal yang sama. Nilainya tetap kodenya -- itu yang
| dimengerti server.
*/
const statusOptions = computed<PilihanTeks[]>(() =>
  statusList.value.map(satu => ({ value: satu, title: labelStatus(satu) })),
)

const rentangTanggalSalah = computed<boolean>(() =>
  !!filter.dateFrom && !!filter.dateTo && filter.dateFrom > filter.dateTo,
)

const keteranganJumlah = computed<string>(() => {
  /*
   * Kaki tabel selalu tampil sekarang, jadi daftar kosong pun harus berbunyi
   * sesuatu -- bukan ruang kosong di sebelah pemilih jumlah baris.
   */
  if (totalData.value === 0)
    return t('journal_voucher.list.showing', { from: 0, to: 0, total: 0 })

  const dari = (currentPage.value - 1) * rowPerPage.value + 1
  const sampai = Math.min(currentPage.value * rowPerPage.value, totalData.value)

  return t('journal_voucher.list.showing', { from: dari, to: sampai, total: totalData.value })
})

const adaPenyaring = computed<boolean>(() =>
  !!filter.search || !!filter.status || !!filter.branch
  || filter.departmentId !== null || !!filter.dateFrom || !!filter.dateTo,
)

/*
| Cabang dan department berbagi satu kolom: cabang di atas, department sebagai
| keterangannya. Masing-masing tetap hanya muncul bila cakupan akses pembaca
| lebih dari satu nilai -- yang cakupannya satu cabang tidak perlu membaca
| nama cabang yang sama di setiap baris.
*/
const adaKolomCabang = computed<boolean>(() => banyakCabang.value || banyakDepartment.value)

/*
| Jumlah kolom tabel, untuk colspan baris "tidak ada data". Dihitung, bukan
| angka tetap: kolom cabang muncul dan hilang mengikuti cakupan akses, dan
| colspan yang meleset membuat baris kosongnya tidak rata dengan tabel.
*/
const jumlahKolom = computed<number>(() => 5 + (adaKolomCabang.value ? 1 : 0))

/*
|--------------------------------------------------------------------------
| Memuat daftar
|--------------------------------------------------------------------------
*/
/*
| Penyaring yang kosong dibuang, tidak dikirim sebagai string kosong: server
| memvalidasinya sebagai 'nullable|string', dan '' lolos validasi lalu ikut
| menyaring -- yang berarti tidak ada baris yang pernah cocok.
*/
/*
| Penyaringnya saja, TANPA halaman.
|
| Dipakai bersama oleh permintaan daftar dan permintaan export -- itulah yang
| memastikan berkas yang diunduh berisi tepat baris yang sedang terlihat.
| Export tidak berhalaman, jadi page dan per_page ditambahkan terpisah.
*/
const penyaringDaftar = (): Record<string, unknown> => ({
  search: filter.search || undefined,
  status: filter.status || undefined,
  branch: filter.branch || undefined,
  department_id: filter.departmentId ?? undefined,
  date_from: filter.dateFrom || undefined,
  date_to: filter.dateTo || undefined,

  /*
  | Dikirim hanya saat menyala. false yang ikut terkirim membuat server
  | memeriksa sesuatu yang tidak diminta, dan mengubah urutan hasilnya
  | tanpa alasan.
  */
  waiting_my_approval: onlyWaitingMyApproval.value ? 1 : undefined,
})

const parameterDaftar = (): Record<string, unknown> => ({
  ...penyaringDaftar(),

  page: currentPage.value,
  per_page: rowPerPage.value,
})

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

/*
| Penanganan kegagalan muat daftar, dipisah dari fetch-nya supaya alur jawaban
| yang berhasil tetap bisa dibaca sekali lihat. Sama seperti di daftar Other
| Payment.
|
| Senyap hanya berlaku untuk pengumumannya, bukan untuk kegagalannya: kegagalan
| pertama dalam satu rentetan tetap diberitahukan, sisanya ditahan supaya tab
| yang ditinggal berjam-jam tidak menumpuk toast.
|
| Daftarnya sendiri TIDAK dikosongkan: data yang masih terbaca lebih berguna
| daripada tabel yang mendadak kosong, dan basinya sudah ditandai jam
| penyegaran di kepala tabel.
*/
const tanganiGagalMuat = (error: unknown, diam: boolean): void => {
  if (!tandaiGagal(diam))
    return

  showErrorToast({
    title: t('common.alert.error'),
    text: getApiErrorMessage(error, t(diam
      ? 'journal_voucher.list.refreshFailed'
      : 'journal_voucher.list.loadFailed')),
  })
}

const fetchRows = async (opsi: OpsiMuat = {}): Promise<void> => {
  if (!canView.value)
    return

  const diam = opsi.diam === true

  const nomorPermintaan = ++nomorPermintaanDaftar

  if (!diam)
    loading.value = true

  try {
    const { data } = await axios.get(ENDPOINT, {
      headers: { Accept: 'application/json' },
      params: parameterDaftar(),
    })

    /* Hanya jawaban permintaan TERAKHIR yang boleh dipakai. */
    if (nomorPermintaan !== nomorPermintaanDaftar)
      return

    rows.value = Array.isArray(data?.data) ? data.data : []
    totalData.value = Number(data?.meta?.total ?? 0)
    totalPage.value = Number(data?.meta?.last_page ?? 1)
    scope.value = String(data?.meta?.scope ?? 'NONE')
    abilities.value = { is_approver: data?.abilities?.is_approver === true }

    /* Jawaban server sudah masuk -- barulah jamnya boleh maju. */
    tandaiBerhasil()
  }
  catch (error: unknown) {
    if (nomorPermintaan !== nomorPermintaanDaftar)
      return

    tanganiGagalMuat(error, diam)
  }
  finally {
    if (nomorPermintaan === nomorPermintaanDaftar) {
      if (!diam)
        loading.value = false

      daftarPernahDimuat.value = true
    }
  }
}

const muatOptions = async (): Promise<void> => {
  try {
    const { data } = await axios.get(`${ENDPOINT}/options`, {
      headers: { Accept: 'application/json' },
    })

    const isi = data?.data ?? {}

    statusList.value = Array.isArray(isi.statuses) ? isi.statuses : []
    branchList.value = Array.isArray(isi.branches) ? isi.branches : []
    departmentList.value = Array.isArray(isi.departments) ? isi.departments : []
  }
  catch {
    /*
     * Dibiarkan senyap, dan itu disengaja: yang gagal hanya isi penyaringnya.
     * Daftarnya sendiri tetap tampil, dan toast kedua di atas toast kegagalan
     * daftar hanya menutupi yang pertama.
     */
    statusList.value = []
    branchList.value = []
    departmentList.value = []
  }
}

/*
| Penyaring diterapkan dengan mengembalikan halaman ke satu lebih dulu.
|
| Tanpa itu, menyaring dari halaman 3 meminta halaman 3 dari hasil yang
| mungkin cuma punya satu halaman -- dan jawabannya tabel kosong, padahal
| datanya ada.
*/
const terapkanFilter = (): void => {
  if (rentangTanggalSalah.value) {
    showWarningToast({
      title: t('common.alert.warning'),
      text: t('journal_voucher.list.dateRangeInvalid'),
    })

    return
  }

  currentPage.value = 1
  fetchRows()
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

const resetFilter = (): void => {
  filter.search = ''
  filter.status = null
  filter.branch = null
  filter.departmentId = null
  filter.dateFrom = ''
  filter.dateTo = ''

  /*
  | Sakelar approval IKUT dimatikan. Membiarkannya menyala sesudah Reset
  | menghasilkan keadaan yang paling membingungkan: seluruh isian tampak
  | kosong, tetapi daftarnya tetap menyembunyikan sebagian besar barisnya,
  | dan tidak ada satu pun isian terisi yang bisa menerangkannya.
  */
  onlyWaitingMyApproval.value = false

  currentPage.value = 1
  fetchRows()
}

watch([currentPage, rowPerPage], () => fetchRows())

/*
|------------------------------------------------------------------------------
| Export Excel
|------------------------------------------------------------------------------
| Penyaring yang sedang aktif IKUT DIKIRIM, parameter yang sama persis dengan
| permintaan daftarnya. Berkas yang diunduh karena itu berisi tepat baris yang
| sedang terlihat di layar -- bukan seluruh isi tabel.
|
| responseType 'blob' wajib: tanpa itu Axios memperlakukan biner xlsx sebagai
| teks, dan berkas yang terunduh rusak tanpa satu pun galat yang terlihat.
|------------------------------------------------------------------------------
*/
const sedangExport = ref(false)

const exportExcel = async (): Promise<void> => {
  if (sedangExport.value)
    return

  sedangExport.value = true

  try {
    showLoadingAlert(
      t('journal_voucher.list.export.loading'),
      t('common.alert.pleaseWait'),
    )

    const response = await axios.get('/general-ledger/journal-voucher/export-excel', {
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
      : 'Journal_Voucher.xlsx'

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
      text: t('journal_voucher.list.export.success'),
    })
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: t('journal_voucher.list.export.failed'),
    })
  }
  finally {
    sedangExport.value = false
  }
}

/*
|------------------------------------------------------------------------------
| Cetak PDF
|------------------------------------------------------------------------------
| Dua langkah: minta TAUTAN bertanda tangan dulu, lalu buka tautan itu di tab
| baru. Tab tidak bisa dibuka dengan header Authorization, jadi PDF-nya tidak
| bisa diminta langsung -- yang menggantikan token adalah tanda tangan URL
| yang berlaku sepuluh menit.
|
| DUA PILIHAN, dan bahasanya selalu ditanyakan -- sama seperti Other Payment.
| Lampiran hanya ditawarkan kalau dokumen sumbernya memang punya bukti.
|------------------------------------------------------------------------------
*/
type BahasaCetak = 'id' | 'en'

const cetakLoadingId = ref<string | null>(null)
const cetakDialog = ref(false)
const cetakTarget = ref<VoucherRow | null>(null)
const cetakBahasa = ref<BahasaCetak>('id')
const cetakDenganLampiran = ref(false)

const pilihanBahasaCetak = computed(() => [
  { value: 'id' as BahasaCetak, title: t('journal_voucher.list.print.langId') },
  { value: 'en' as BahasaCetak, title: t('journal_voucher.list.print.langEn') },
])

const jalankanCetak = async (
  row: VoucherRow,
  bahasa: BahasaCetak,
  denganLampiran: boolean,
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
      throw new Error(t('journal_voucher.list.print.popupBlocked'))

    jendela.document.open()
    jendela.document.write(buildPrintLoadingPage(
      t('journal_voucher.list.print.loading'),
      t('common.alert.pleaseWait'),
    ))
    jendela.document.close()

    const response = await axios.post(
      `${ENDPOINT}/${encodeURIComponent(row.public_id)}/print-url`,
      denganLampiran ? { lang: bahasa, with_attachments: 1 } : { lang: bahasa },
      { headers: { Accept: 'application/json' } },
    )

    const url = response.data?.url

    if (response.data?.success === false || typeof url !== 'string' || !url.trim())
      throw new Error(response.data?.message || t('journal_voucher.list.print.urlFailed'))

    if (jendela.closed)
      throw new Error(t('journal_voucher.list.print.windowClosed'))

    jendela.location.replace(new URL(url, window.location.origin).toString())
  }
  catch (error: unknown) {
    if (jendela && !jendela.closed)
      jendela.close()

    showErrorToast({
      title: t('common.alert.error'),
      text: error instanceof Error && error.message
        ? error.message
        : getApiErrorMessage(error, t('journal_voucher.list.print.failed')),
    })
  }
  finally {
    cetakLoadingId.value = null
  }
}

const cetak = async (row: VoucherRow): Promise<void> => {
  if (!row.public_id || cetakLoadingId.value)
    return

  /*
  | SELALU ditanyakan, karena bahasanya selalu bisa dipilih.
  |
  | Sampai 21 Des 2026 dialognya dilewati pada dokumen tanpa bukti: tidak ada
  | yang perlu ditanyakan, jadi cetakannya langsung berangkat. Sejak pilihan
  | bahasa ada, melewatinya berarti dokumen tanpa bukti tidak akan pernah bisa
  | dicetak dalam bahasa Inggris.
  |
  | Pilihannya dikembalikan ke bawaan setiap kali dibuka, bukan diwarisi dari
  | dokumen sebelumnya: yang mencetak dua dokumen berturut-turut untuk dua
  | pembaca berbeda tidak akan menyadari pilihan yang tertinggal.
  */
  cetakTarget.value = row
  cetakBahasa.value = 'id'
  cetakDenganLampiran.value = false
  cetakDialog.value = true
}

const konfirmasiCetak = async (): Promise<void> => {
  const row = cetakTarget.value

  if (!row)
    return

  cetakDialog.value = false

  await jalankanCetak(row, cetakBahasa.value, cetakDenganLampiran.value)
}

/*
| Jalur cepat: lonceng notifikasi yang menyegarkan daftar ini. Kode modulnya
| yang diminta, bukan nama event-nya -- lihat useNotificationRefresh.
*/
useNotificationRefresh('journal_voucher', () => fetchRows({ diam: true }))

/*
| Jaring pengaman, bukan jalur utama: 2 menit. Ia menutup dua celah yang
| tidak bisa ditutup jembatan di atas -- lonceng hanya menembak saat jumlah
| belum-dibaca naik, dan hanya orang yang dikirimi notifikasi yang kena.
*/
usePolling(() => fetchRows({ diam: true }), {
  interval: 120000,
  immediate: false,
})

/*
|--------------------------------------------------------------------------
| Rincian
|--------------------------------------------------------------------------
*/
const detailDialog = ref(false)
const detail = ref<VoucherRow | null>(null)
const detailLoading = ref(false)

const bukaDetail = async (row: VoucherRow): Promise<void> => {
  /*
   * Barisnya dipasang lebih dulu sebagai isi sementara, lalu ditimpa jawaban
   * server. Dialog yang terbuka kosong selama satu permintaan terbaca sebagai
   * gagal, padahal sebagian besar isinya sudah ada di tangan.
   */
  detail.value = row
  detailDialog.value = true
  detailLoading.value = true

  try {
    const { data } = await axios.get(`${ENDPOINT}/${encodeURIComponent(row.public_id)}`, {
      headers: { Accept: 'application/json' },
    })

    if (data?.data)
      detail.value = data.data
  }
  catch (error: unknown) {
    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('journal_voucher.detail.loadFailed')),
    })
  }
  finally {
    detailLoading.value = false
  }
}

const tutupDetail = (): void => {
  detailDialog.value = false
  detail.value = null
}

/*
| Keterangan dokumen -- kartu pertama pada dialog rincian.
|
| Dibagi dua kartu, bukan satu kisi datar: yang di sini milik VOUCHERNYA,
| yang di kartu berikutnya milik PERJALANANNYA. Tanpa batas apa pun keduanya
| terbaca sebagai satu daftar panjang yang tidak jelas urutannya -- persoalan
| yang sama sudah diperbaiki di modal detail Top Up.
*/
const kartuDokumen = computed<Array<{ label: string; nilai: string; ikon: string }>>(() => {
  const d = detail.value

  if (!d)
    return []

  return [
    { label: t('journal_voucher.detail.date'), nilai: tanggal(d.date), ikon: 'tabler-calendar' },
    { label: t('journal_voucher.detail.documentType'), nilai: isiAtauStrip(d.document_type_label), ikon: 'tabler-file-text' },

    /*
    | Disebut sebagai "x dari y", bukan hanya jumlahnya. Yang perlu
    | diketahui orang bukan berapa bukti yang ada, melainkan apakah
    | semuanya sudah sampai Accurate -- dan itu hanya terjawab oleh dua
    | angka berdampingan.
    */
    {
      label: t('journal_voucher.detail.attachments'),
      nilai: t('journal_voucher.detail.attachmentProgress', {
        sent: d.attachments?.terkirim ?? 0,
        total: d.attachments?.total ?? 0,
      }),
      ikon: 'tabler-paperclip',
    },

    /*
    | Department sengaja tidak ditampilkan (permintaan 18 Des 2026), sama
    | dengan formulirnya. Datanya tetap ikut ke Accurate.
    */
    { label: t('journal_voucher.detail.branch'), nilai: isiAtauStrip(d.branch), ikon: 'tabler-building' },
    { label: t('journal_voucher.detail.branchName'), nilai: isiAtauStrip(d.branch_name), ikon: 'tabler-building-store' },
  ]
})

const kartuJurnal = computed<Array<{ label: string; nilai: string; ikon: string }>>(() => {
  const d = detail.value

  if (!d)
    return []

  const akun = (no: string | null, nama: string | null): string => {
    const gabung = [String(no ?? '').trim(), String(nama ?? '').trim()].filter(Boolean)

    return gabung.length === 0
      ? t('journal_voucher.detail.accountEmpty')
      : gabung.join(' - ')
  }

  return [
    {
      label: t('journal_voucher.detail.debitAccount'),
      nilai: akun(d.debit_account_no, d.debit_account_name),
      ikon: 'tabler-arrow-down-left',
    },
    {
      label: t('journal_voucher.detail.creditAccount'),
      nilai: akun(d.credit_account_no, d.credit_account_name),
      ikon: 'tabler-arrow-up-right',
    },
  ]
})

/*
| Perjalanan dokumen. Peristiwa yang BELUM terjadi tidak ditampilkan sebagai
| baris kosong -- ia dilewati. Baris "Ditolak: -" pada dokumen yang tidak
| pernah ditolak hanya mengundang pertanyaan.
*/
const kartuPerjalanan = computed<Array<{ label: string; nama: string; jam: string; ikon: string }>>(() => {
  const d = detail.value

  if (!d)
    return []

  const daftar: Array<{ label: string; nama: string | null; jam: string | null; ikon: string }> = [
    { label: t('journal_voucher.detail.createdBy'), nama: d.created_by_name, jam: d.created_at, ikon: 'tabler-pencil' },
    { label: t('journal_voucher.detail.submittedBy'), nama: d.submitted_by_name, jam: d.submitted_at, ikon: 'tabler-send' },
    { label: t('journal_voucher.detail.approvedBy'), nama: d.final_approved_by_name, jam: d.final_approved_at, ikon: 'tabler-circle-check' },
    { label: t('journal_voucher.detail.rejectedBy'), nama: d.rejected_by_name, jam: d.rejected_at, ikon: 'tabler-circle-x' },
    { label: t('journal_voucher.detail.cancelledBy'), nama: d.cancelled_by_name, jam: d.cancelled_at, ikon: 'tabler-ban' },
  ]

  return daftar
    .filter(satu => satu.nama || satu.jam)
    .map(satu => ({
      label: satu.label,
      nama: isiAtauStrip(satu.nama),
      jam: isiAtauStrip(satu.jam),
      ikon: satu.ikon,
    }))
})

const ringkasanSumber = computed<Array<{ label: string; nilai: string }>>(() => {
  const s = detail.value?.source

  if (!s)
    return []

  const periode = (s.basis_from && s.basis_to)
    ? `${tanggal(s.basis_from)} - ${tanggal(s.basis_to)}`
    : '-'

  return [
    { label: t('journal_voucher.source.number'), nilai: isiAtauStrip(s.number) },
    { label: t('journal_voucher.source.date'), nilai: tanggal(s.date) },
    { label: t('journal_voucher.source.requester'), nilai: isiAtauStrip(s.requester) },
    { label: t('journal_voucher.source.basisPeriod'), nilai: periode },
    { label: t('journal_voucher.source.ceilingAmount'), nilai: s.ceiling_amount === null ? '-' : rupiah(s.ceiling_amount) },
    { label: t('journal_voucher.source.balanceBefore'), nilai: s.balance_before === null ? '-' : rupiah(s.balance_before) },
    { label: t('journal_voucher.source.totalAmount'), nilai: rupiah(s.total_amount) },
    { label: t('journal_voucher.source.approvedAt'), nilai: isiAtauStrip(s.approved_at) },
  ]
})

/*
|--------------------------------------------------------------------------
| Aksi
|--------------------------------------------------------------------------
*/
const bukaBuat = (): void => {
  router.push('/general_ledger/journal_voucher/create')
}

const bukaUbah = (row: VoucherRow): void => {
  router.push(`/general_ledger/journal_voucher/edit?id=${encodeURIComponent(row.public_id)}`)
}

const bukaUbahDariDetail = (): void => {
  if (!detail.value)
    return

  const baris = detail.value

  tutupDetail()
  bukaUbah(baris)
}

const hapus = async (row: VoucherRow): Promise<void> => {
  const konfirmasi = await showConfirmAlert({
    title: t('journal_voucher.list.delete.confirmTitle'),
    text: t('journal_voucher.list.delete.confirmText', { number: row.voucher_number }),
    confirmButtonText: t('journal_voucher.list.delete.confirmButton'),
    cancelButtonText: t('common.actions.cancel'),
  })

  if (!konfirmasi.isConfirmed)
    return

  showLoadingAlert(
    t('journal_voucher.list.delete.loading'),
    t('common.alert.pleaseWait'),
  )

  try {
    const { data } = await axios.delete(`${ENDPOINT}/${encodeURIComponent(row.public_id)}`, {
      headers: { Accept: 'application/json' },
    })

    closeAlert()

    showSuccessToast({
      title: t('common.alert.success'),
      text: data?.message || t('journal_voucher.list.delete.success'),
    })

    /*
     * Senyap: tabelnya tidak dikosongkan dan bilah pemuatannya tidak muncul.
     * Yang baru saja menekan Hapus sudah tahu sesuatu sedang terjadi.
     */
    await fetchRows({ diam: true })
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('journal_voucher.list.delete.failed')),
    })
  }
  finally {
    closeAlert()
  }
}

const hapusDariDetail = async (): Promise<void> => {
  if (!detail.value)
    return

  const baris = detail.value

  tutupDetail()
  await hapus(baris)
}

/*
|--------------------------------------------------------------------------
| Mengajukan
|--------------------------------------------------------------------------
| Penegasannya menyebut AKIBATNYA, bukan hanya menanyakan "yakin?".
|
| Mengajukan mengunci vouchernya: sejak saat itu ia tidak bisa diubah lagi
| sampai seseorang mengembalikannya untuk revisi. Orang yang menekan tombol
| ini sering mengira masih bisa menyunting sesudahnya.
|--------------------------------------------------------------------------
*/
const mengajukan = ref(false)

const ajukan = async (row: VoucherRow): Promise<void> => {
  if (mengajukan.value)
    return

  const konfirmasi = await showConfirmAlert({
    title: t('journal_voucher.list.submit.confirmTitle'),
    text: t('journal_voucher.list.submit.confirmText', {
      number: row.voucher_number || t('journal_voucher.list.notNumbered'),
    }),
    confirmButtonText: t('journal_voucher.list.submit.confirmButton'),
    cancelButtonText: t('common.actions.cancel'),
  })

  if (!konfirmasi.isConfirmed)
    return

  mengajukan.value = true

  showLoadingAlert(t('journal_voucher.list.submit.loading'), t('common.alert.pleaseWait'))

  try {
    const { data } = await axios.patch(
      `${ENDPOINT}/${encodeURIComponent(row.public_id)}/submit`,
      {},
      { headers: { Accept: 'application/json' } },
    )

    closeAlert()

    showSuccessToast({
      title: t('common.alert.success'),
      text: data?.message || t('journal_voucher.list.submit.success'),
    })

    await fetchRows({ diam: true })
    await navigationStore.refreshBadges()
  }
  catch (error: unknown) {
    closeAlert()

    /*
    | Pesan dari server ditampilkan apa adanya, bukan diganti kalimat umum.
    | Kegagalan di sini hampir selalu soal matriks approval yang belum
    | lengkap, dan pesannya menyebutkan persis kombinasi mana yang belum
    | ada -- satu-satunya petunjuk yang bisa dipakai admin.
    */
    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('journal_voucher.list.submit.failed')),
    })
  }
  finally {
    mengajukan.value = false
  }
}

/*
|--------------------------------------------------------------------------
| Riwayat approval dan riwayat revisi
|--------------------------------------------------------------------------
*/
const riwayatApproval = computed<RiwayatApproval[]>(() => detail.value?.approvals ?? [])

const riwayatRevisi = computed<RevisionEntry[]>(() => detail.value?.revisions ?? [])

/*
| Rantai approval kosong KARENA pernah dikembalikan -- bukan karena belum
| pernah diajukan.
|
| Dua keadaan yang kelihatan sama persis dari sisi layar: keduanya berarti
| tabel journal_voucher_approvals kosong. Yang membedakan hanya ada tidaknya
| riwayat revisi. Tanpa pembedaan ini, voucher yang sudah beredar
| berminggu-minggu diberi keterangan "belum diajukan" -- keterangan yang
| membuat pemohon mengira pengajuannya gagal terkirim, lalu mengajukan ulang
| hal yang sebenarnya sedang menunggu perbaikannya sendiri.
*/
const rantaiDibongkarRevisi = computed<boolean>(() =>
  riwayatApproval.value.length === 0 && riwayatRevisi.value.length > 0)

/*
| Rantai putaran TERAKHIR, dibentuk ulang dari arsipnya.
|
| riwayatRevisi urut dari yang terbaru (riwayat() mengurutkan
| revision_number menurun), jadi yang pertama memang putaran terakhir.
|
| Dipetakan ke bentuk yang sama dengan rantai hidup, supaya garis waktunya
| tidak perlu tahu dari mana barisnya datang -- satu tampilan, bukan dua
| yang perlahan berbeda.
*/
const rantaiPutaranLalu = computed<RiwayatApproval[]>(() => {
  if (!rantaiDibongkarRevisi.value)
    return []

  const terakhir = riwayatRevisi.value[0]

  return (terakhir?.approvals_before ?? []).map(baris => ({
    step: baris.step_order ?? 0,
    role: baris.label,
    approver: baris.approver_name_snapshot,
    status: baris.status,

    /* Waktu tindakannya: disetujui atau ditolak, mana pun yang terisi. */
    acted_at: baris.approved_at ?? baris.rejected_at,
    notes: baris.notes,
  }))
})

/* Yang benar-benar digambar garis waktunya. */
const rantaiDitampilkan = computed<RiwayatApproval[]>(() =>
  (riwayatApproval.value.length > 0 ? riwayatApproval.value : rantaiPutaranLalu.value))

/*
|--------------------------------------------------------------------------
| Setujui / Tolak / Kembalikan
|--------------------------------------------------------------------------
| Sasarannya sebuah SALINAN RINGKAS, bukan barisnya sendiri -- supaya
| keputusan bisa diambil langsung dari daftar tanpa membuka dialog detail
| lebih dulu. Approver yang menyetujui sepuluh voucher berturut-turut tidak
| perlu membuka dan menutup sepuluh dialog.
|--------------------------------------------------------------------------
*/
interface SasaranKeputusan {
  public_id: string
  voucher_number: string | null
}

type JalurKeputusan = 'approve' | 'reject' | 'return' | 'cancel'

const dialogKeputusan = ref(false)
const jalurKeputusan = ref<JalurKeputusan>('approve')
const sasaranKeputusan = ref<SasaranKeputusan | null>(null)

const sasaranDari = (row?: VoucherRow): SasaranKeputusan | null => {
  if (row)
    return { public_id: row.public_id, voucher_number: row.voucher_number }

  if (detail.value)
    return { public_id: detail.value.public_id, voucher_number: detail.value.voucher_number }

  return null
}

const bukaKeputusan = (jalur: JalurKeputusan, row?: VoucherRow): void => {
  const sasaran = sasaranDari(row)

  if (memproses.value || !sasaran)
    return

  jalurKeputusan.value = jalur
  sasaranKeputusan.value = sasaran
  dialogKeputusan.value = true
}

/*
| Tanpa argumen berarti "yang sedang dibuka di dialog detail". Dipanggil
| dari daftar dengan barisnya, dari kaki dialog lewat pembungkus di bawah.
*/
const setujui = (row?: VoucherRow): void => bukaKeputusan('approve', row)
const tolak = (row?: VoucherRow): void => bukaKeputusan('reject', row)
const kembalikan = (row?: VoucherRow): void => bukaKeputusan('return', row)
const batalkan = (row?: VoucherRow): void => bukaKeputusan('cancel', row)

/*
| Pembungkus tanpa argumen untuk kaki dialog detail.
|
| Bukan kerapian: @click="setujui" meneruskan MouseEvent sebagai argumen
| pertama, dan setujui() akan mengira event itu sebuah baris daftar lalu
| membaca public_id yang tidak ada. Menulis @click="setujui()" menghindarinya
| tetapi dilarang aturan vue/v-on-function-call. Pembungkus ini satu-satunya
| bentuk yang benar sekaligus lolos.
*/
const setujuiDetail = (): void => bukaKeputusan('approve')
const tolakDetail = (): void => bukaKeputusan('reject')
const kembalikanDetail = (): void => bukaKeputusan('return')
const batalkanDetail = (): void => bukaKeputusan('cancel')

const nomorKeputusan = computed<string>(() =>
  sasaranKeputusan.value?.voucher_number || t('journal_voucher.list.notNumbered'))

/*
| Teks dan perilaku tiap jalur, dikumpulkan di satu tempat.
|
| minLength memakai angka yang SAMA dengan penjaga di server: penolakan
| cukup tidak kosong, pengembalian menuntut tiga huruf. Layar yang lebih
| longgar daripada server hanya akan meloloskan sesuatu yang pasti ditolak
| sesudah orangnya menekan tombol.
*/
const konfigKeputusan = computed(() => {
  const number = nomorKeputusan.value

  if (jalurKeputusan.value === 'reject') {
    return {
      title: t('journal_voucher.detail.reject.dialogTitle', { number }),
      subtitle: t('journal_voucher.detail.reject.dialogSubtitle'),
      notesLabel: t('journal_voucher.detail.reject.notesLabel'),
      notesPlaceholder: t('journal_voucher.detail.reject.notesPlaceholder'),
      confirmText: t('journal_voucher.detail.reject.confirmButton'),
      confirmColor: 'error',
      minLength: 1,
      requiredMessage: t('journal_voucher.detail.reject.notesRequired'),
    }
  }

  if (jalurKeputusan.value === 'cancel') {
    return {
      title: t('journal_voucher.detail.cancel.dialogTitle', { number }),
      subtitle: t('journal_voucher.detail.cancel.dialogSubtitle'),
      notesLabel: t('journal_voucher.detail.cancel.notesLabel'),
      notesPlaceholder: t('journal_voucher.detail.cancel.notesPlaceholder'),
      confirmText: t('journal_voucher.detail.cancel.confirmButton'),
      confirmColor: 'error',

      /*
      | Tiga huruf, angka yang SAMA dengan penjaga di server. Alasannya
      | dituntut karena pembatalan mencabut jurnalnya dari Accurate: ia satu-
      | satunya keterangan yang tersisa tentang kenapa pembukuan tidak lagi
      | memuatnya.
      */
      minLength: 3,
      requiredMessage: t('journal_voucher.detail.cancel.notesRequired'),
    }
  }

  if (jalurKeputusan.value === 'return') {
    return {
      title: t('common.revision.dialogTitle', { number }),
      subtitle: t('common.revision.dialogSubtitle'),
      notesLabel: t('common.revision.reasonLabel'),
      notesPlaceholder: t('common.revision.reasonPlaceholder'),
      confirmText: t('common.revision.confirmButton'),

      /*
      | Warnanya BUKAN merah. Mengembalikan bukan menolak: dokumennya masih
      | hidup, dan yang diminta adalah perbaikan.
      */
      confirmColor: 'warning',
      minLength: 3,
      requiredMessage: t('common.revision.reasonRequired'),
    }
  }

  return {
    title: t('journal_voucher.detail.approve.dialogTitle', { number }),
    subtitle: t('journal_voucher.detail.approve.dialogSubtitle'),
    notesLabel: t('journal_voucher.detail.approve.notesLabel'),
    notesPlaceholder: t('journal_voucher.detail.approve.notesPlaceholder'),
    confirmText: t('journal_voucher.detail.approve.confirmButton'),
    confirmColor: 'success',

    /* Catatan persetujuan memang opsional. */
    minLength: 0,
    requiredMessage: '',
  }
})

/*
| Mengirim keputusannya.
|
| Dialognya hanya ditutup bila BERHASIL. Kegagalan jaringan membiarkannya
| terbuka beserta catatan yang sudah diketik, supaya tidak ada yang perlu
| mengetik ulang alasan sepanjang satu paragraf.
*/
const jalankanKeputusan = async (catatan: string | null): Promise<void> => {
  const sasaran = sasaranKeputusan.value

  if (!sasaran || memproses.value)
    return

  const jalur = jalurKeputusan.value
  const revisi = jalur === 'return'

  memproses.value = true

  showLoadingAlert(
    revisi ? t('common.alert.processing') : t(`journal_voucher.detail.${jalur}.loading`),
    t('common.alert.pleaseWait'),
  )

  /*
  | Nama ruasnya: 'return' -> return-for-revision, sisanya memakai namanya
  | sendiri. Dipisah ke variabel supaya tidak dihitung dua kali di bawah.
  */
  const ruas = revisi ? 'return-for-revision' : jalur

  try {
    const { data } = await axios.patch(
      `${ENDPOINT}/${encodeURIComponent(sasaran.public_id)}/${ruas}`,

      /*
      | Nama kolomnya berbeda, dan itu bukan kelalaian: menyetujui dan
      | menolak meninggalkan CATATAN pada baris approval, sedangkan
      | mengembalikan menuliskan ALASAN pada riwayat revisinya. Dua kolom
      | di dua tabel yang berbeda.
      */
      revisi ? { reason: catatan } : { notes: catatan },

      { headers: { Accept: 'application/json' } },
    )

    closeAlert()

    showSuccessToast({
      title: t('common.alert.success'),
      text: data?.message
        || (revisi
          ? t('common.revision.successFallback')
          : t(`journal_voucher.detail.${jalur}.success`)),
    })

    dialogKeputusan.value = false
    detailDialog.value = false

    await fetchRows({ diam: true })
    await navigationStore.refreshBadges()
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(
        error,
        revisi
          ? t('common.revision.failedFallback')
          : t(`journal_voucher.detail.${jalur}.failed`),
      ),
    })
  }
  finally {
    memproses.value = false
  }
}

onMounted(async () => {
  /*
  | Kabar dari halaman Buat dan halaman Ubah dikeluarkan DI SINI, bukan di
  | sana. Toast yang ditampilkan tepat sebelum pindah halaman ikut lenyap
  | bersama halaman yang ditinggalkan, sebelum sempat terbaca -- itulah
  | sebabnya keduanya menitipkannya lewat queueToast.
  |
  | Dipanggil sebelum izin dimuat: titipannya tidak boleh tertahan hanya
  | karena pemeriksaan izin sempat menunggu jaringan.
  */
  flushQueuedToast()

  await permissionStore.loadPermissions()

  if (!canView.value)
    return

  await muatOptions()
  await fetchRows()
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
          {{ t('journal_voucher.noAccess') }}
        </div>
      </VCardText>
    </VCard>

    <template v-else>
      <!--
        ================= PENYARING =================

        Kartu penyaringlah yang membawa judul halaman, bukan kartu tersendiri
        di atasnya -- susunan yang sama dengan Other Payment. Kartu judul yang
        isinya hanya satu baris teks mendorong seluruh tabel turun satu layar
        tanpa memberi tahu apa pun yang belum tertulis di menu sidebar.
      -->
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
                  icon="tabler-notebook"
                  size="24"
                />
              </VAvatar>

              <div>
                <div class="text-h5 font-weight-bold">
                  {{ t('journal_voucher.list.filtersTitle') }}
                </div>

                <div class="text-body-2 text-medium-emphasis mt-1">
                  {{ t('journal_voucher.list.filtersSubtitle') }}
                </div>
              </div>
            </div>

            <!--
              Selalu tampil, tidak hanya saat ada penyaring yang menyala.

              Tombol yang muncul dan hilang membuat tata letak kepala kartu
              bergeser setiap kali satu kolom diisi, dan yang mencarinya harus
              menebak lebih dulu apakah ia sedang ada. Dimatikan saat memuat,
              bukan disembunyikan.
            -->
            <VBtn
              color="secondary"
              variant="tonal"
              prepend-icon="tabler-refresh"
              class="text-none"
              :disabled="loading"
              @click="resetFilter"
            >
              {{ t('journal_voucher.list.resetButton') }}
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
                :label="t('journal_voucher.list.search')"
                @keyup.enter="cariSekarang"
                @click:clear="cariSekarang"
              />
            </VCol>

            <!--
              TIDAK ADA penyaring jenis dokumen di sini, walau Other Payment
              punya: jenisnya baru satu, jadi kolomnya tidak pernah bisa
              mempersempit apa pun -- yang ada hanya kolom mati yang diklik
              lalu tidak menjawab. Servernya tetap menerima `document_type`
              (sudah diuji), jadi kolomnya tinggal dipasang kembali di sini
              saat jenis kedua muncul.
            -->
            <VCol
              cols="12"
              md="4"
            >
              <VSelect
                v-model="filter.status"
                :menu-props="{ maxHeight: 300, location: 'bottom', offset: 4 }"
                density="compact"
                clearable
                hide-details
                prepend-inner-icon="tabler-flag"
                :items="statusOptions"
                :label="t('journal_voucher.list.status')"
                @update:model-value="terapkanFilter"
              />
            </VCol>

            <!--
              Cabang dan department hanya tampil bila cakupan izin
              journal_voucher.view memang memuat lebih dari satu nilai.
              Menyaring menurut cabang tidak ada artinya bagi orang yang hanya
              pernah melihat satu cabang -- yang ada hanya kolom yang
              jawabannya selalu sama.
            -->
            <VCol
              v-if="banyakCabang"
              cols="12"
              md="4"
            >
              <VAutocomplete
                v-model="filter.branch"
                :menu-props="{ maxHeight: 300, location: 'bottom', offset: 4 }"
                density="compact"
                clearable
                hide-details
                prepend-inner-icon="tabler-building"
                :items="branchList"
                :label="t('journal_voucher.list.branch')"
                @update:model-value="terapkanFilter"
              />
            </VCol>

            <VCol
              v-if="banyakDepartment"
              cols="12"
              md="4"
            >
              <VAutocomplete
                v-model="filter.departmentId"
                :menu-props="{ maxHeight: 300, location: 'bottom', offset: 4 }"
                density="compact"
                clearable
                hide-details
                prepend-inner-icon="tabler-users-group"
                :items="departmentList"
                :label="t('journal_voucher.list.department')"
                @update:model-value="terapkanFilter"
              />
            </VCol>

            <!--
              Memakai AppDateTimePicker, bukan input tanggal bawaan peramban.
              Yang bawaan mengikuti setelan wilayah komputer pemakainya,
              sehingga di sebagian mesin tertulis mm/dd/yyyy -- urutan yang
              berbeda dari seluruh tanggal lain di aplikasi ini, dan sumber
              salah baca yang tidak disadari.
            -->
            <VCol
              cols="12"
              md="4"
            >
              <AppDateTimePicker
                v-model="filter.dateFrom"
                density="compact"
                clearable
                :label="t('journal_voucher.list.dateFrom')"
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
                clearable
                :label="t('journal_voucher.list.dateTo')"
                :config="{ dateFormat: 'Y-m-d', position: 'below' }"
                @update:model-value="terapkanFilter"
              />
            </VCol>

            <!--
              Hanya bagi yang memang berdiri di rantai approval Jurnal Umum.

              Bagi yang tidak pernah menyetujui apa pun di sini -- pembuat
              voucher, kasir, GA -- sakelar ini hanya tombol yang selalu
              mengosongkan daftar. Yang menyalakannya akan mengira datanya
              hilang, bukan mengira dirinya memang bukan penyetuju.
            -->
            <VCol
              v-if="abilities.is_approver"
              cols="12"
              md="8"
            >
              <div class="jv-saring-approval">
                <div class="d-flex align-center gap-3 min-w-0">
                  <VAvatar
                    size="34"
                    :color="onlyWaitingMyApproval ? 'warning' : 'secondary'"
                    variant="tonal"
                  >
                    <VIcon
                      icon="tabler-user-check"
                      size="19"
                    />
                  </VAvatar>

                  <div class="text-caption text-medium-emphasis">
                    {{ t('journal_voucher.list.onlyMyApproval') }}
                  </div>
                </div>

                <VSwitch
                  v-model="onlyWaitingMyApproval"
                  color="warning"
                  inset
                  hide-details
                  @update:model-value="terapkanFilter"
                />
              </div>
            </VCol>
          </VRow>
        </VCardText>
      </VCard>

      <!-- ================= TABEL ================= -->
      <VCard>
        <!--
          Tombol Buat berada DI ATAS tabel, di dalam kartunya sendiri, bukan
          di kepala halaman -- susunan yang sama dengan Other Payment.
          Tempatnya menyatu dengan daftar yang akan bertambah isinya, dan jam
          penyegaran berdiri di ujung seberangnya pada baris yang sama.
        -->
        <VCardText class="d-flex flex-wrap gap-4 align-center">
          <VBtn
            v-if="canCreate"
            color="primary"
            prepend-icon="tabler-plus"
            class="text-none"
            @click="bukaBuat"
          >
            {{ t('journal_voucher.list.addButton') }}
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
            {{ t('journal_voucher.list.export.button') }}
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
          Tempat bilah pemuatan selalu disediakan, ada atau tidak ada bilahnya:
          kalau tidak, tabel melompat 4px setiap kali daftar disegarkan.
        -->
        <div class="jv-bilah-muat">
          <VProgressLinear
            v-if="loading"
            indeterminate
            color="primary"
            height="4"
          />
        </div>

        <!--
          Kolom berlebar tetap (table-layout: fixed), dan setiap sel paling
          banyak dua baris: isi utama + satu keterangan. Setiap baris sama
          tinggi dan lebar kolom tidak berubah dari halaman ke halaman. Teks
          yang tidak muat dipotong elipsis; isi lengkapnya muncul di tooltip
          (TruncatedText) dan di dialog detail.

          Tanggal menumpang di bawah nomor voucher, jenis dokumen di bawah
          nomor sumber, department di bawah cabang.

          Tidak ada kolom Aksi: tindakannya menempel pada nomor voucher, sama
          seperti Other Payment, FPU, dan Claim.
        -->
        <VTable class="jv-tabel">
          <colgroup>
            <col class="jv-kol-no">
            <col class="jv-kol-nomor">
            <col class="jv-kol-sumber">
            <col
              v-if="adaKolomCabang"
              class="jv-kol-cabang"
            >
            <col class="jv-kol-total">
            <col class="jv-kol-status">
          </colgroup>

          <thead>
            <tr>
              <th scope="col">
                {{ t('journal_voucher.list.columns.no') }}
              </th>
              <th scope="col">
                {{ t('journal_voucher.list.columns.number') }}
              </th>
              <th scope="col">
                {{ t('journal_voucher.list.columns.sourceNumber') }}
              </th>
              <th
                v-if="adaKolomCabang"
                scope="col"
              >
                {{ banyakCabang
                  ? t('journal_voucher.list.columns.branch')
                  : t('journal_voucher.list.columns.department') }}
              </th>
              <th
                scope="col"
                class="text-end"
              >
                {{ t('journal_voucher.list.columns.amount') }}
              </th>
              <th scope="col">
                {{ t('journal_voucher.list.columns.status') }}
              </th>
            </tr>
          </thead>

          <tbody>
            <tr
              v-if="!loading && rows.length === 0"
              class="jv-baris-kosong"
            >
              <td
                :colspan="jumlahKolom"
                class="text-center py-10 text-medium-emphasis"
              >
                {{ adaPenyaring
                  ? t('journal_voucher.list.emptyFiltered')
                  : t('journal_voucher.list.empty') }}
              </td>
            </tr>

            <!--
              Barisnya berwarna bila giliran orang ini: penentunya can.approve
              dari server, BUKAN statusnya. Mewarnai semua baris IN PROGRESS
              membuat warnanya berhenti menunjuk siapa pun.
            -->
            <tr
              v-for="(row, index) in rows"
              :key="row.public_id"
              :class="{ 'jv-baris-perlu-approval': row.can.approve }"
            >
              <!--
                Nomornya meneruskan hitungan antar halaman, bukan mulai dari 1
                lagi di tiap halaman: baris ke-26 harus tetap bernomor 26
                supaya bisa disebut saat dibicarakan dengan orang lain.
              -->
              <td class="jv-sel-no text-medium-emphasis">
                {{ ((currentPage - 1) * rowPerPage) + Number(index) + 1 }}
              </td>

              <!--
                Tindakannya menempel di nomor voucher, sama seperti Other
                Payment. Menunya tidak bersyarat: "Lihat Detail" tersedia bagi
                siapa pun yang bisa membuka daftar ini, jadi tidak pernah ada
                nomor yang bisa diklik tetapi membuka daftar kosong. Ubah dan
                Hapus-lah yang bersyarat, masing-masing per baris.
              -->
              <td class="jv-sel-nomor font-weight-medium">
                <VMenu location="bottom start">
                  <template #activator="{ props }">
                    <button
                      v-bind="props"
                      type="button"
                      class="jv-number-action d-inline-flex align-center gap-1 text-primary"
                    >
                      <TruncatedText :text="row.voucher_number" />

                      <VIcon
                        icon="tabler-chevron-down"
                        size="16"
                      />
                    </button>
                  </template>

                  <VList>
                    <VListItem
                      href="javascript:void(0)"
                      @click="bukaDetail(row)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-eye"
                          :size="20"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle>
                        {{ t('journal_voucher.list.menu.detail') }}
                      </VListItemTitle>
                    </VListItem>

                    <!--
                      Cetak PDF: hanya setelah disetujui penuh. Sebelum itu
                      tanda tangan penyetujunya belum lengkap, dan kertasnya
                      bisa disalahpahami sebagai dokumen sah.
                    -->
                    <VListItem
                      v-if="row.can.print"
                      href="javascript:void(0)"
                      :disabled="cetakLoadingId === row.public_id"
                      @click="cetak(row)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-printer"
                          :size="20"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle>
                        {{ t('journal_voucher.list.menu.print') }}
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
                        {{ t('journal_voucher.list.menu.edit') }}
                      </VListItemTitle>
                    </VListItem>

                    <!--
                      Mengajukan. Boleh tidaknya dijawab SERVER per baris:
                      izin saja tidak cukup, sebab cakupannya bisa OWN_DATA
                      sehingga satu izin yang sama berarti boleh pada satu
                      baris dan tidak pada baris berikutnya. Statusnya pun
                      sudah ikut diperhitungkan di sana.
                    -->
                    <VListItem
                      v-if="row.can.submit"
                      href="javascript:void(0)"
                      :disabled="mengajukan"
                      @click="ajukan(row)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-send"
                          :size="20"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle>
                        {{ t('journal_voucher.list.menu.submit') }}
                      </VListItemTitle>
                    </VListItem>

                    <!--
                      Keputusan approver, langsung dari daftar.

                      Ketiganya memakai can.* dari server, bukan status
                      barisnya: "IN PROGRESS" tidak berarti menunggu orang yang
                      kebetulan membuka daftar ini. Penentunya rantai approval
                      -- lihat bolehMemutuskan() di controller.

                      URUTANNYA Setujui, Tolak, Kembalikan, sama dengan Other
                      Payment, FPU, dan Claim. Jangan diubah sendiri: orang
                      yang berpindah antar modul mengandalkan letak entri yang
                      sama, dan satu modul yang berbeda urutan membuat Tolak
                      jatuh di tempat Setujui biasanya berada.
                    -->
                    <VListItem
                      v-if="row.can.approve"
                      href="javascript:void(0)"
                      :disabled="memproses"
                      @click="setujui(row)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-check"
                          :size="20"
                          class="me-3 text-success"
                        />
                      </template>

                      <VListItemTitle class="text-success">
                        {{ t('journal_voucher.list.menu.approve') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="row.can.reject"
                      href="javascript:void(0)"
                      :disabled="memproses"
                      @click="tolak(row)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-x"
                          :size="20"
                          class="me-3 text-error"
                        />
                      </template>

                      <VListItemTitle class="text-error">
                        {{ t('journal_voucher.list.menu.reject') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="row.can.return"
                      href="javascript:void(0)"
                      :disabled="memproses"
                      @click="kembalikan(row)"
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

                    <!--
                      Batalkan: satu-satunya jalan keluar voucher yang sudah
                      disetujui penuh lalu ternyata keliru. Penjaganya BUKAN
                      rantai approval melainkan izin + status APPROVED, jadi
                      ia tidak pernah berdampingan dengan Setujui/Tolak pada
                      baris yang sama.
                    -->
                    <VListItem
                      v-if="row.can.cancel"
                      href="javascript:void(0)"
                      :disabled="memproses"
                      @click="batalkan(row)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-ban"
                          :size="20"
                          class="me-3 text-error"
                        />
                      </template>

                      <VListItemTitle class="text-error">
                        {{ t('journal_voucher.list.menu.cancel') }}
                      </VListItemTitle>
                    </VListItem>

                    <!--
                      Hapus diberi warna merah: ia satu-satunya entri di sini
                      yang tidak bisa dibatalkan. Tidak ada garis pemisah --
                      bentuk menunya mengikuti modul lain.
                    -->
                    <VListItem
                      v-if="row.can.delete"
                      href="javascript:void(0)"
                      @click="hapus(row)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-trash"
                          :size="20"
                          class="me-3 text-error"
                        />
                      </template>

                      <VListItemTitle class="text-error">
                        {{ t('journal_voucher.list.menu.delete') }}
                      </VListItemTitle>
                    </VListItem>
                  </VList>
                </VMenu>

                <TruncatedText
                  tag="div"
                  class="text-caption text-medium-emphasis"
                  :text="tanggal(row.date)"
                />
              </td>

              <td class="jv-sel-sumber">
                <TruncatedText
                  tag="div"
                  :text="isiAtauStrip(row.source_number)"
                />

                <TruncatedText
                  tag="div"
                  class="text-caption text-medium-emphasis"
                  :text="isiAtauStrip(row.document_type_label)"
                />
              </td>

              <td
                v-if="adaKolomCabang"
                class="jv-sel-cabang"
              >
                <TruncatedText
                  tag="div"
                  :text="isiAtauStrip(banyakCabang ? row.branch : row.department)"
                />

                <TruncatedText
                  v-if="banyakCabang && banyakDepartment"
                  tag="div"
                  class="text-caption text-medium-emphasis"
                  :text="isiAtauStrip(row.department)"
                />
              </td>

              <td class="jv-sel-total text-end font-weight-medium">
                {{ rupiah(row.total_amount) }}
              </td>

              <td class="jv-sel-status">
                <VChip
                  size="small"
                  variant="tonal"
                  :color="documentStatusColor(row.status)"
                >
                  {{ labelStatus(row.status) }}
                </VChip>
              </td>
            </tr>
          </tbody>
        </VTable>

        <VDivider />

        <!--
          Kaki tabel selalu tampil, juga saat halamannya cuma satu: pemilih
          jumlah baris per halaman ada di sini, dan menyembunyikannya pada
          daftar pendek berarti orang tidak bisa memperbesarnya sebelum
          daftarnya terlanjur panjang.
        -->
        <VCardText class="d-flex flex-wrap justify-space-between align-center gap-4">
          <div class="d-flex align-center gap-3">
            <span class="text-body-2">{{ keteranganJumlah }}</span>

            <VSelect
              v-model="rowPerPage"
              :menu-props="{ maxHeight: 300, location: 'bottom', offset: 4 }"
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

      <!-- ================= DIALOG RINCIAN ================= -->
      <VDialog
        v-model="detailDialog"
        max-width="1000"
        :fullscreen="$vuetify.display.xs"
        scrollable
      >
        <!--
          Rincian Jurnal Umum, berpola sama dengan rincian Other Payment:
          kepala tetap (nomor, status, nilai), satu badan yang bergulir, dan
          kaki tombol yang tetap. Dulu kepala dan kaki masing-masing VCardText,
          sehingga di dialog scrollable keduanya ikut bergulir sendiri-sendiri
          (tiga bilah gulir), dan setiap bagian berupa kartu bertepi berisi
          kotak bertepi -- kartu di dalam kartu.
        -->
        <VCard
          v-if="detail"
          class="jv-rinci"
        >
          <div class="jv-rinci__kepala">
            <div class="d-flex align-center justify-space-between gap-3">
              <div class="jv-rinci__eyebrow">
                <VIcon
                  icon="tabler-notebook"
                  size="16"
                />
                {{ t('journal_voucher.detail.title') }}
              </div>

              <VBtn
                icon
                variant="text"
                size="small"
                :aria-label="t('journal_voucher.detail.close')"
                @click="tutupDetail"
              >
                <VIcon icon="tabler-x" />
              </VBtn>
            </div>

            <div class="d-flex align-end justify-space-between flex-wrap gap-4 mt-2">
              <div class="min-w-0">
                <div class="jv-rinci__nomor">
                  {{ isiAtauStrip(detail.voucher_number) }}
                </div>

                <div class="d-flex align-center flex-wrap gap-2 mt-2">
                  <VChip
                    size="small"
                    variant="tonal"
                    :color="documentStatusColor(detail.status)"
                  >
                    {{ labelStatus(detail.status) }}
                  </VChip>

                  <span
                    v-if="detail.document_type_label"
                    class="text-body-2 text-medium-emphasis"
                  >
                    {{ detail.document_type_label }}
                  </span>
                </div>
              </div>

              <div class="jv-rinci__nilai-kotak">
                <div class="jv-rinci__label">
                  {{ t('journal_voucher.detail.amount') }}
                </div>

                <div class="jv-rinci__nilai-besar">
                  {{ rupiah(detail.total_amount) }}
                </div>
              </div>
            </div>
          </div>

          <div class="dt-bilah-muat">
            <VProgressLinear
              v-if="detailLoading"
              indeterminate
              height="4"
              color="primary"
            />
          </div>

          <VDivider />

          <VCardText class="jv-rinci__badan">
            <!--
              Alasan penolakan dan pembatalan paling atas, penuh: keduanya
              kalimat yang menjelaskan kenapa dokumennya berhenti, dan itulah
              yang dicari orang yang membuka dokumen berstatus begitu.
            -->
            <VAlert
              v-if="detail.rejection_notes"
              type="error"
              variant="tonal"
              density="compact"
              class="mb-4"
            >
              {{ detail.rejection_notes }}
            </VAlert>

            <VAlert
              v-if="detail.cancellation_notes"
              type="warning"
              variant="tonal"
              density="compact"
              class="mb-4"
            >
              {{ detail.cancellation_notes }}
            </VAlert>

            <div class="jv-rinci__judul mt-0">
              <VIcon
                icon="tabler-file-description"
                size="18"
              />
              {{ t('journal_voucher.detail.sectionDocument') }}
            </div>

                <div class="jv-rinci__kisi jv-rinci__kisi--dokumen">
                  <div
                    v-for="satu in kartuDokumen"
                    :key="satu.label"
                    class="jv-rinci__medan"
                  >
                    <VIcon
                      :icon="satu.ikon"
                      size="18"
                    />

                    <div class="jv-rinci__isi">
                      <div class="jv-rinci__label">
                        {{ satu.label }}
                      </div>

                      <div class="jv-rinci__nilai">
                        {{ satu.nilai }}
                      </div>
                    </div>
                  </div>
                </div>

            <div
              v-if="detail.notes"
              class="jv-rinci__catatan mt-3"
            >
              <div class="jv-rinci__label">
                {{ t('journal_voucher.detail.notes') }}
              </div>

              <div class="jv-rinci__catatan-teks">
                {{ detail.notes }}
              </div>
            </div>

            <div class="jv-rinci__judul">
              <VIcon
                icon="tabler-arrows-exchange"
                size="18"
              />
              {{ t('journal_voucher.detail.sectionJournal') }}
            </div>

                <div class="jv-rinci__kisi">
                  <div
                    v-for="satu in kartuJurnal"
                    :key="satu.label"
                    class="jv-rinci__medan"
                  >
                    <VIcon
                      :icon="satu.ikon"
                      size="18"
                    />

                    <div class="jv-rinci__isi">
                      <div class="jv-rinci__label">
                        {{ satu.label }}
                      </div>

                      <div class="jv-rinci__nilai">
                        {{ satu.nilai }}
                      </div>
                    </div>
                  </div>
                </div>

            <div class="jv-rinci__judul">
              <VIcon
                icon="tabler-link"
                size="18"
              />
              {{ t('journal_voucher.detail.sectionSource') }}
            </div>

            <!--
              Dokumen sumbernya bisa saja tidak terbaca lagi -- terhapus,
              atau jenisnya sudah dicabut dari config. Dikatakan terang,
              bukan ditampilkan sebagai kotak kosong.
            -->
            <div
              v-if="ringkasanSumber.length === 0"
              class="text-body-2 text-disabled"
            >
              {{ t('journal_voucher.detail.sourceMissing') }}
            </div>

            <template v-else>

                  <div class="jv-rinci__kisi">
                    <div
                      v-for="satu in ringkasanSumber"
                      :key="satu.label"
                      class="jv-rinci__medan"
                    >
                      <div class="jv-rinci__isi">
                        <div class="jv-rinci__label">
                          {{ satu.label }}
                        </div>

                        <div class="jv-rinci__nilai">
                          {{ satu.nilai }}
                        </div>
                      </div>
                    </div>
                  </div>

              <div
                v-if="detail.source?.subject"
                class="jv-rinci__catatan mt-3"
              >
                <div class="jv-rinci__label">
                  {{ t('journal_voucher.source.subject') }}
                </div>

                <div class="jv-rinci__catatan-teks">
                  {{ detail.source.subject }}
                </div>
              </div>
            </template>

            <div class="jv-rinci__judul">
              <VIcon
                icon="tabler-route"
                size="18"
              />
              {{ t('journal_voucher.detail.sectionTimeline') }}
            </div>

            <!--
              Namanya jadi isi, jamnya turun jadi baris keterangan di
              bawahnya. Berdempet dipisah titik tengah, keduanya hampir
              selalu terpotong di tengah nama.
            -->

                <div class="jv-rinci__kisi">
                  <div
                    v-for="satu in kartuPerjalanan"
                    :key="satu.label"
                    class="jv-rinci__medan"
                  >
                    <VIcon
                      :icon="satu.ikon"
                      size="18"
                    />

                    <div class="jv-rinci__isi">
                      <div class="jv-rinci__label">
                        {{ satu.label }}
                      </div>

                      <div class="jv-rinci__nilai">
                        {{ satu.nama }}
                      </div>

                      <div class="text-caption text-medium-emphasis">
                        {{ satu.jam }}
                      </div>
                    </div>
                  </div>
                </div>

            <div class="jv-rinci__judul">
              <VIcon
                icon="tabler-timeline-event"
                size="18"
              />
              {{ t('journal_voucher.detail.approvalTitle') }}
            </div>

            <!--
              Riwayat kosong punya DUA sebab, dan keduanya dikatakan
              terang-terangan. Bagian kosong tanpa keterangan terbaca
              sebagai kerusakan; keterangan yang keliru lebih buruk lagi.
            -->
            <VAlert
              v-if="rantaiDibongkarRevisi"
              type="warning"
              variant="tonal"
              density="compact"
            >
              {{ t('journal_voucher.detail.approvalResetByRevision') }}
            </VAlert>

            <VAlert
              v-else-if="riwayatApproval.length === 0"
              type="info"
              variant="tonal"
              density="compact"
            >
              {{ t('journal_voucher.detail.approvalEmpty') }}
            </VAlert>

            <VTimeline
              v-if="rantaiDitampilkan.length"
              side="end"
              align="start"
              density="compact"
              truncate-line="both"
              class="jv-rinci__garis"
              :class="{ 'mt-3': rantaiDibongkarRevisi }"
            >
              <VTimelineItem
                v-for="(langkah, urutan) in rantaiDitampilkan"
                :key="`approval-${urutan}`"
                size="x-small"
                :dot-color="approvalStatusColor(langkah.status)"
              >
                <div class="d-flex align-center flex-wrap gap-2">
                  <span class="font-weight-medium">
                    {{ isiAtauStrip(langkah.role) }}
                  </span>

                  <VChip
                    v-if="langkah.status"
                    size="x-small"
                    variant="tonal"
                    :color="approvalStatusColor(langkah.status)"
                  >
                    {{ labelStatus(langkah.status) }}
                  </VChip>
                </div>

                <div class="text-body-2 text-medium-emphasis">
                  {{ isiAtauStrip(langkah.approver) }}
                  <template v-if="langkah.acted_at">
                    · {{ tanggal(langkah.acted_at) }}
                  </template>
                </div>

                <div
                  v-if="langkah.notes"
                  class="jv-rinci__catatan-teks mt-1"
                  v-text="langkah.notes"
                />
              </VTimelineItem>
            </VTimeline>

            <!--
              Riwayat revisi, beserta tanda tangan tiap putaran.

              Komponen yang sama dengan FPU/Claim/Realisasi/Perdin/Other
              Payment. Di dalamnya ada panel "Persetujuan sebelumnya" yang
              membuka rantai approval putaran itu -- satu-satunya tempat
              tanda tangan lama masih tercatat sesudah rantainya dibongkar
              untuk putaran yang baru.
            -->
            <div
              v-if="riwayatRevisi.length"
              class="mt-5"
            >
              <RevisionHistory :revisions="riwayatRevisi" />
            </div>
          </VCardText>

          <VDivider />

          <VCardActions class="jv-rinci__kaki">
            <!--
              Ketiganya memanggil PEMBUNGKUS tanpa argumen, bukan setujui()
              langsung -- lihat keterangan pada setujuiDetail di skripnya.
            -->
            <VBtn
              v-if="detail.can.return"
              color="warning"
              variant="tonal"
              prepend-icon="mdi-undo-variant"
              class="text-none"
              :disabled="memproses"
              @click="kembalikanDetail"
            >
              {{ t('common.revision.menuReturn') }}
            </VBtn>

            <VBtn
              v-if="detail.can.reject"
              color="error"
              variant="tonal"
              prepend-icon="tabler-x"
              class="text-none"
              :disabled="memproses"
              @click="tolakDetail"
            >
              {{ t('journal_voucher.detail.reject.button') }}
            </VBtn>

            <VBtn
              v-if="detail.can.approve"
              color="success"
              prepend-icon="tabler-check"
              class="text-none"
              :disabled="memproses"
              @click="setujuiDetail"
            >
              {{ t('journal_voucher.detail.approve.button') }}
            </VBtn>

            <VBtn
              v-if="detail.can.cancel"
              color="error"
              variant="tonal"
              prepend-icon="tabler-ban"
              class="text-none"
              :disabled="memproses"
              @click="batalkanDetail"
            >
              {{ t('journal_voucher.list.menu.cancel') }}
            </VBtn>

            <VBtn
              v-if="detail.can.delete"
              color="error"
              variant="tonal"
              prepend-icon="tabler-trash"
              class="text-none"
              @click="hapusDariDetail"
            >
              {{ t('journal_voucher.list.menu.delete') }}
            </VBtn>

            <VBtn
              v-if="detail.can.update"
              color="primary"
              variant="tonal"
              prepend-icon="tabler-pencil"
              class="text-none"
              @click="bukaUbahDariDetail"
            >
              {{ t('journal_voucher.list.menu.edit') }}
            </VBtn>

            <VBtn
              color="secondary"
              variant="tonal"
              class="text-none"
              @click="tutupDetail"
            >
              {{ t('journal_voucher.detail.close') }}
            </VBtn>
          </VCardActions>
        </VCard>
      </VDialog>
    </template>

    <!--
      Dialog keputusan: satu untuk Setujui, Tolak, dan Kembalikan.
      Bentuknya milik bersama -- lihat components/approval/DecisionDialog.vue.

      Di LUAR template v-if di atas dengan sengaja: ia dipanggil dari daftar
      juga, bukan hanya dari dalam dialog detail.
    -->
    <DecisionDialog
      v-model="dialogKeputusan"
      :title="konfigKeputusan.title"
      :subtitle="konfigKeputusan.subtitle"
      :notes-label="konfigKeputusan.notesLabel"
      :notes-placeholder="konfigKeputusan.notesPlaceholder"
      :confirm-text="konfigKeputusan.confirmText"
      :confirm-color="konfigKeputusan.confirmColor"
      :min-length="konfigKeputusan.minLength"
      :required-message="konfigKeputusan.requiredMessage"
      :loading="memproses"
      @confirm="jalankanKeputusan"
    />

    <!--
      Pilihan cetaknya: bahasa, dan penggabungan bukti dokumen sumbernya.

      Bahasa selalu ada. Bukti hanya ditawarkan kalau dokumen sumbernya memang
      punya berkas -- centang yang tidak bisa mengubah apa pun hanya membuat
      yang menekannya mengira ada sesuatu yang tidak jadi ikut. Keterangan soal
      berkas PDF disebutkan di muka, bukan disembunyikan sampai cetakannya
      jadi: yang mengira seluruh buktinya ikut tercetak akan berhenti
      memeriksa.
    -->
    <AppDialog
      v-model="cetakDialog"
      :title="t('journal_voucher.list.print.dialogTitle')"
      :subtitle="cetakTarget?.voucher_number"
      icon="tabler-printer"
      max-width="480"
    >
      <VSelect
        v-model="cetakBahasa"
        :items="pilihanBahasaCetak"
        item-title="title"
        item-value="value"
        :label="t('journal_voucher.list.print.langLabel')"
        prepend-inner-icon="tabler-language"
        density="comfortable"
        hide-details
        class="mb-4"
      />

      <template v-if="(cetakTarget?.source_attachment_count ?? 0) > 0">
        <div class="text-body-2 mb-3">
          {{ t('journal_voucher.list.print.attachmentCount', {
            count: cetakTarget?.source_attachment_count ?? 0,
            document: cetakTarget?.source_number ?? '-',
          }) }}
        </div>

        <VCheckbox
          v-model="cetakDenganLampiran"
          :label="t('journal_voucher.list.print.attachmentInclude')"
          density="comfortable"
          hide-details
        />
      </template>

      <VAlert
        v-if="cetakDenganLampiran"
        type="info"
        variant="tonal"
        density="compact"
        class="mt-3"
      >
        {{ t('journal_voucher.list.print.attachmentPdfNotice') }}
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
          {{ t('journal_voucher.list.print.confirm') }}
        </VBtn>
      </template>
    </AppDialog>
  </div>
</template>

<style scoped lang="scss">
/*
| Baris yang menunggu keputusan orang ini.
|
| Kadar warnanya 6% -- angka yang SAMA dengan FPU, Claim, Petty Cash, Top
| Up, dan Other Payment, dan serendah itu dengan sengaja: deretan baris
| berwarna yang mencolok berhenti berarti "yang ini perlu Anda" dan mulai
| berarti "tabel ini memang begitu rupanya". Dirangkai dari token tema, jadi
| mode gelap tidak perlu aturan tandingan sendiri.
*/
.jv-baris-perlu-approval {
  background: rgba(var(--v-theme-warning), 6%);
}

/*
| Kotak sakelar "hanya yang menunggu approval saya".
|
| Diberi garis tepi supaya tingginya sejajar dengan isian di sebelahnya;
| tanpa itu sakelarnya melayang di tengah baris yang tingginya ditentukan
| kotak lain.
*/
.jv-saring-approval {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0 12px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  block-size: 40px;
  gap: 12px;
}

/*
| Garis waktu approval: diratakan ke kiri, tanpa lekuk bawaan Vuetify yang
| menyisakan ruang kosong selebar satu kolom di sebelah kirinya.
*/
.jv-rinci__garis {
  grid-row-gap: 0;
}

/*
| Nomor voucher yang membuka menu. Tombol asli, bukan div, supaya bisa
| dicapai dengan Tab dan dibuka dengan Enter/Spasi; gaya bawaan tombolnya
| dilucuti sehingga bagi pengguna tetikus rupanya tetap teks bernomor.
*/
.jv-number-action {
  max-inline-size: 100%;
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

.jv-number-action:focus-visible {
  outline: 2px solid rgb(var(--v-theme-primary));
  outline-offset: 1px;
}

/*
| Tabel daftar: lebar kolom tetap, tinggi baris seragam -- sama dengan
| daftar Other Payment. Lebar kolom ditentukan colgroup, bukan isinya.
*/
.jv-bilah-muat {
  block-size: 4px;
}

.jv-tabel :deep(table) {
  table-layout: fixed;
}

.jv-tabel .jv-kol-no { inline-size: 3.5rem; }
.jv-tabel .jv-kol-nomor { inline-size: 22%; }
.jv-tabel .jv-kol-sumber { inline-size: 21%; }
.jv-tabel .jv-kol-cabang { inline-size: 17%; }
.jv-tabel .jv-kol-total { inline-size: 14%; }

/*
| Status mengambil sisanya: 26% dikurangi kolom No. Dulu hanya 17% dan chip
| terpanjang -- "Proses Approval" -- terpotong.
*/
.jv-tabel .jv-kol-status { inline-size: auto; }

.jv-tabel.v-table > :deep(.v-table__wrapper) > table > tbody > tr > td {
  block-size: 64px;
  padding-block: 10px;
  vertical-align: middle;
}

.jv-tabel .jv-sel-nomor,
.jv-tabel .jv-sel-sumber,
.jv-tabel .jv-sel-cabang,
.jv-tabel .jv-sel-total,
.jv-tabel .jv-sel-status {
  overflow: hidden;
  white-space: nowrap;
}

/*
| Layar sempit (ponsel dan tablet tegak): baris ditumpuk menjadi kartu.
|
|   No  Nomor ............ Status
|       Dokumen sumber (selebar kartu)
|       Cabang ............ Nilai
*/
@media (max-width: 959.98px) {
  .jv-tabel thead,
  .jv-tabel colgroup {
    display: none;
  }

  .jv-tabel :deep(table) {
    table-layout: auto;
  }

  .jv-tabel.v-table > :deep(.v-table__wrapper) > table > tbody > tr {
    display: grid;
    align-items: start;
    gap: 6px 12px;
    grid-template-areas:
      "no nomor status"
      "no sumber sumber"
      "no cabang total";
    grid-template-columns: auto minmax(0, 1fr) auto;
    padding-block: 12px;
    padding-inline: 16px;
  }

  .jv-tabel.v-table > :deep(.v-table__wrapper) > table > tbody > tr:not(:last-child) {
    border-block-end: thin solid rgba(var(--v-border-color), var(--v-border-opacity));
  }

  .jv-tabel.v-table > :deep(.v-table__wrapper) > table > tbody > tr > td {
    display: block;
    padding: 0;
    block-size: auto;
    border-block-end: none;
  }

  .jv-tabel .jv-sel-no { grid-area: no; min-inline-size: 1.5rem; }
  .jv-tabel .jv-sel-nomor { grid-area: nomor; min-inline-size: 0; }
  .jv-tabel .jv-sel-sumber { grid-area: sumber; min-inline-size: 0; }
  .jv-tabel .jv-sel-cabang { grid-area: cabang; min-inline-size: 0; }
  .jv-tabel .jv-sel-total { grid-area: total; }

  .jv-tabel .jv-sel-status {
    grid-area: status;
    justify-self: end;
  }

  .jv-tabel.v-table > :deep(.v-table__wrapper) > table > tbody > tr.jv-baris-kosong {
    display: block;
  }
}

/*
| auto-fit, bukan jumlah kolom tetap -- isinya keterangan yang panjangnya
| jauh berbeda, dan jumlah kolom yang dipatok membuat kartu terpendek
| menyisakan ruang kosong selebar kartu terpanjang.
*/
/*
| Rincian Jurnal Umum -- lihat keterangan di markup. Kosakatanya mengikuti
| rincian Other Payment (eyebrow, nomor besar, kotak nilai, judul bagian
| berikon, kisi medan bertepi), tanpa kepala bergradien dan bayangan.
*/
.jv-rinci__kepala {
  padding-block: 1.25rem 1rem;
  padding-inline: 1.5rem;
}

.jv-rinci__eyebrow {
  display: inline-flex;
  align-items: center;
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
  font-size: 0.75rem;
  font-weight: 600;
  gap: 0.375rem;
  letter-spacing: 0.06em;
  text-transform: uppercase;
}

.jv-rinci__nomor {
  font-size: 1.375rem;
  font-weight: 700;
  line-height: 1.25;
  overflow-wrap: anywhere;
}

.jv-rinci__nilai-kotak {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  padding-block: 0.5rem;
  padding-inline: 1rem;
  text-align: end;
}

.jv-rinci__nilai-besar {
  font-size: 1.25rem;
  font-variant-numeric: tabular-nums;
  font-weight: 700;
  line-height: 1.3;
  white-space: nowrap;
}

.jv-rinci__badan {
  padding-block: 1.25rem 1.5rem;
  padding-inline: 1.5rem;
}

.jv-rinci__judul {
  display: flex;
  align-items: center;
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
  font-size: 0.95rem;
  font-weight: 700;
  gap: 0.5rem;
  margin-block: 1.5rem 0.75rem;
}

.jv-rinci__judul .v-icon {
  color: rgba(var(--v-theme-primary), 0.8);
}

/* Kolomnya sebanyak yang muat; di layar sempit jatuh menjadi satu kolom. */
.jv-rinci__kisi {
  display: grid;
  gap: 0.75rem;
  grid-template-columns: repeat(auto-fill, minmax(13.5rem, 1fr));
}

/*
| Keterangan dokumen: lima kotak. Kisi enam lajur supaya tidak tersisa satu
| kotak sendirian di baris kedua -- baris atas tiga kotak (Tanggal, Jenis,
| Bukti), baris bawah dua kotak berpasangan (Cabang, Nama cabang Accurate).
*/
.jv-rinci__kisi--dokumen {
  grid-template-columns: repeat(6, minmax(0, 1fr));
}

.jv-rinci__kisi--dokumen > * {
  grid-column: span 2;
}

.jv-rinci__kisi--dokumen > :nth-child(n + 4) {
  grid-column: span 3;
}

@media (max-width: 599.98px) {
  .jv-rinci__kisi--dokumen {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .jv-rinci__kisi--dokumen > *,
  .jv-rinci__kisi--dokumen > :nth-child(n + 4) {
    grid-column: span 1;
  }

  .jv-rinci__kisi--dokumen > :nth-child(3) {
    grid-column: 1 / -1;
  }
}

.jv-rinci__medan {
  display: flex;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  gap: 0.625rem;
  padding-block: 0.625rem;
  padding-inline: 0.75rem;
}

.jv-rinci__medan .v-icon {
  flex: 0 0 auto;
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
  margin-block-start: 0.125rem;
}

.jv-rinci__isi {
  min-inline-size: 0;
}

.jv-rinci__label {
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
  font-size: 0.75rem;
}

.jv-rinci__nilai {
  font-size: 0.9rem;
  font-weight: 500;
  overflow-wrap: anywhere;
}

.jv-rinci__catatan {
  border-radius: 6px;
  background: rgba(var(--v-theme-on-surface), 0.04);
  padding-block: 0.625rem;
  padding-inline: 0.875rem;
}

.jv-rinci__catatan-teks {
  font-size: 0.9rem;
  overflow-wrap: anywhere;
  white-space: pre-line;
}

.jv-rinci__kaki {
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 0.75rem;
  padding-block: 1rem;
  padding-inline: 1.5rem;
}
</style>
