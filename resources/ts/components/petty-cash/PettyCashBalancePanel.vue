<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import axios from '@axios'
import TruncatedText from '@/components/common/TruncatedText.vue'
import {
  closeAlert,
  showConfirmAlert,
  showErrorToast,
  showLoadingAlert,
  showSuccessToast,
} from '@/utils/alert'
import { getApiErrorMessage } from '@/utils/apiHelper'
import { usePermissionStore } from '@/stores/permission'
import { LOCALE_ANGKA } from '@/utils/numberFormatter'

/*
|--------------------------------------------------------------------------
| Panel saldo kas kecil
|--------------------------------------------------------------------------
| Inilah yang memunculkan peringatan "saldo menipis" di hadapan pemegang kas
| kecil. Peringatannya juga dikirim sebagai notifikasi harian, tetapi
| notifikasi bisa terlewat begitu ada yang lain menumpuk di atasnya; panel ini
| ada di halaman yang dibuka setiap hari, dan ia hilang sendiri begitu
| saldonya sudah di atas ambang.
|
| TIDAK MENAMPILKAN APA PUN bagi yang bukan pemegang kas kecil. Komponennya
| bisa ditempel di mana saja -- daftar petty cash, dashboard -- tanpa perlu
| yang menempelkannya tahu siapa pemegang kas kecil dan siapa bukan.
|
|--------------------------------------------------------------------------
| DUA ANGKA, BUKAN SATU
|--------------------------------------------------------------------------
| Kartunya dibagi dua: di kiri dokumen yang sudah menunggu uang ini, di kanan
| saldonya. Keduanya satu cerita -- selisih saldo buku dan saldo yang bisa
| dipakai PERSIS jumlah dokumen di sebelah kiri. Menyebut angka tersedia tanpa
| menyebut dokumennya membuat pengurangannya terbaca seperti uang yang sudah
| keluar; uangnya masih ada, yang tidak ada adalah haknya.
|
| Daftar dokumennya bergulir di tempat. Kas kecil yang sedang ramai bisa
| menahan belasan dokumen sekaligus, dan kartu yang memanjang mengikuti
| isinya akan mendorong seluruh halaman di bawahnya.
|
|--------------------------------------------------------------------------
| ANGKANYA HARUS IKUT BERGERAK
|--------------------------------------------------------------------------
| Saldo di sini dibaca sekali saat panelnya dipasang. Pencairan petty cash
| dan top up yang disetujui sama-sama mengubah saldo itu seketika di basis
| data -- dan bila panelnya tidak dimuat ulang, yang tertinggal di layar
| adalah angka sebelum uangnya bergerak. Pemegang kas kecil membaca saldo
| yang sudah tidak benar, tepat pada saat ia paling membutuhkannya.
|
| Karena itu muat() dibuka lewat defineExpose, dan halaman yang menempelkan
| panel ini WAJIB memanggilnya sesudah aksi yang menggerakkan saldo. Lihat
| pemanggilnya di daftar Petty Cash dan daftar Top Up.
|--------------------------------------------------------------------------
*/

interface TopupBerjalan {
  topup_number: string
  status: string
  amount: number
}

interface DokumenTertahan {
  number: string
  status: string
  amount: number
}

interface KasKecil {
  public_id: string
  branch_id: number
  branch: string | null
  ceiling_amount: number
  balance: number
  claim_threshold: number
  warning_percentage: number
  warning_threshold: number
  below_warning: boolean
  topup_amount: number
  running_topup: TopupBerjalan | null
  pending_claims: number
  available: number
  held: number
  held_count: number
  held_documents: DokumenTertahan[]
}

interface Tampilan {
  balance: number
  percent: number
}

/*
| Satu baris buku mutasi. Bentuknya persis yang dikirim
| PettyCashController::ceilingLedger().
*/
interface Mutasi {
  id: number
  entry_type: string
  amount: number
  balance_after: number
  reference_type: string | null
  reference_id: number | null
  reference_number: string | null
  notes: string | null
  created_by: string | null
  created_at: string | null
}

const props = withDefaults(defineProps<{

  /** Hanya menampilkan kartu yang saldonya di bawah ambang. */
  warningsOnly?: boolean
}>(), {
  warningsOnly: false,
})

const { t, locale } = useI18n()
const router = useRouter()
const permissionStore = usePermissionStore()

const rows = ref<KasKecil[]>([])
const loading = ref(false)

const rupiah = (nilai: number | null | undefined): string =>
  new Intl.NumberFormat(LOCALE_ANGKA, { maximumFractionDigits: 0 }).format(Number(nilai ?? 0))

const terlihat = computed(() =>
  props.warningsOnly ? rows.value.filter(r => r.below_warning) : rows.value,
)

const bolehAjukanTopup = computed(() => permissionStore.can('petty_cash_topup.create'))

/*
| Seberapa penuh kas kecilnya, 0-100.
|
| Dibatasi di 100: penyesuaian manual Finance bisa membuat saldo melebihi
| plafonnya, dan bilah yang meluber keluar kotaknya terbaca seperti galat
| gambar, bukan seperti kelebihan saldo.
*/
const persenTerisi = (row: KasKecil): number => {
  const plafon = Number(row.ceiling_amount) || 0

  if (plafon <= 0)
    return 0

  return Math.max(0, Math.min(100, Math.round((Number(row.balance) / plafon) * 100)))
}

/*
| Pita warna menurut seberapa penuh kasnya: 70% ke atas hijau, 30-69% oranye,
| di bawah itu merah.
|
| Ini pembacaan sekilas, bukan aturan. Yang menentukan tindakan tetap
| warning_percentage milik plafonnya -- angka yang disetel Finance per cabang
| dan yang juga memicu notifikasi harian. Pita ini hanya membuat kartu yang
| mulai turun terlihat sebelum ia menyentuh ambang itu.
*/
const pita = (row: KasKecil): 'bahaya' | 'waspada' | 'aman' => {
  /*
  | Plafon nol tidak punya persentase, dan 0% yang lahir dari pembagian yang
  | tidak ada hanya akan memerahkan kartu yang sebenarnya belum disetel.
  | Peringatan palsu lebih merugikan daripada tidak ada peringatan.
  */
  if ((Number(row.ceiling_amount) || 0) <= 0)
    return 'aman'

  const persen = persenTerisi(row)

  if (persen >= 70)
    return 'aman'

  if (persen >= 30)
    return 'waspada'

  return 'bahaya'
}

/*
| Tiga keadaan, bukan dua.
|
| "Menipis" sudah ditentukan server lewat below_warning. Yang ditambahkan di
| sini keadaan ketiga: saldo yang masih di atas ambang tetapi sudah tidak
| cukup membayar satu claim pun. Secara angka ia belum "menipis", tetapi
| akibatnya di meja ADH sama saja -- tidak ada yang bisa dibayar hari itu.
*/
const keadaan = (row: KasKecil): 'bahaya' | 'waspada' | 'aman' => {
  if (row.below_warning)
    return 'bahaya'

  if (row.claim_threshold > 0 && Number(row.balance) < Number(row.claim_threshold))
    return 'waspada'

  return 'aman'
}

/*
| Warna kartunya: yang TERBURUK di antara pita dan keadaan.
|
| Dua sumber warna pada satu kartu akan saling membantah -- angka oranye di
| sebelah lencana hijau tidak bisa dibaca siapa pun. Mengambil yang terburuk
| membuat keduanya tetap terpakai tanpa pernah berselisih: pita menangkap kas
| yang mulai turun, keadaan menangkap kas yang sudah melewati ambang yang
| disetel, dan yang lebih mendesak selalu menang.
*/
const URUTAN = { aman: 0, waspada: 1, bahaya: 2 } as const

const tingkat = (row: KasKecil): 'bahaya' | 'waspada' | 'aman' => {
  const a = keadaan(row)
  const b = pita(row)

  return URUTAN[b] > URUTAN[a] ? b : a
}

const warna = (row: KasKecil): string => ({
  bahaya: 'error',
  waspada: 'warning',
  aman: 'success',
}[tingkat(row)])

const ikon = (row: KasKecil): string => ({
  bahaya: 'tabler-alert-triangle',
  waspada: 'tabler-alert-circle',
  aman: 'tabler-wallet',
}[tingkat(row)])

const labelKeadaan = (row: KasKecil): string => ({
  bahaya: t('pettyCash.warningPanel.stateLow'),
  waspada: t('pettyCash.warningPanel.stateTight'),
  aman: t('pettyCash.warningPanel.stateHealthy'),
}[tingkat(row)])

/*
| Kalimat sebabnya mengikuti FAKTA, bukan warnanya.
|
| Kartu bisa berwarna oranye semata-mata karena pitanya, pada saldo yang
| sebenarnya masih jauh di atas ambang claim. Menempelkan kalimat "tidak ada
| claim yang bisa dibayar" di situ adalah keterangan yang salah -- dan
| keterangan yang salah pada kartu peringatan jauh lebih merugikan daripada
| kartu tanpa keterangan sama sekali.
*/
const sebab = (row: KasKecil): 'low' | 'tight' | 'band' | null => {
  if (row.below_warning)
    return 'low'

  if (row.claim_threshold > 0 && Number(row.balance) < Number(row.claim_threshold))
    return 'tight'

  return pita(row) === 'aman' ? null : 'band'
}

/* Kata-katanya dipinjam dari formulir, supaya satu keadaan satu sebutan. */
/*
| Status top up yang sedang berjalan, dalam bahasa pembacanya.
|
| Dahulu dikirim mentah ke kalimatnya, jadi yang terbaca "Top up ... sedang
| berjalan (IN PROGRESS)". Labelnya diambil dari daftar status yang sama
| dengan halaman Top Up; status yang belum punya label tetap tampil apa
| adanya daripada hilang.
*/
const labelStatusTopup = (status: string): string => {
  const kunci = `pettyCash.status.${status}`
  const hasil = t(kunci)

  return hasil === kunci ? status : hasil
}

const statusTertahan = (status: string): string => {
  const kunci = String(status).toUpperCase() === 'APPROVED'
    ? 'heldApproved'
    : 'heldInProgress'

  return t(`pettyCash.form.${kunci}`)
}

/*
|--------------------------------------------------------------------------
| Angka yang berjalan
|--------------------------------------------------------------------------
| Saldo dihitung naik dari angka sebelumnya ke angka yang baru, bukan
| berganti seketika. Gunanya bukan hiasan: panel ini dimuat ulang di tempat,
| tanpa halamannya berkedip, sehingga saldo yang berubah sesudah pencairan
| bisa berganti tanpa ada yang menyadarinya. Gerakan itulah yang menandai
| "angka ini baru saja berubah".
|
| WARNANYA TIDAK IKUT BERJALAN. Warna diambil dari angka akhir, bukan dari
| angka yang sedang berjalan -- kalau ikut, setiap pemuatan akan berkedip
| merah lalu oranye lalu hijau dalam setengah detik, dan kedipan merah pada
| kartu yang sebenarnya sehat adalah peringatan palsu.
|
| Yang menyetel sistemnya untuk mengurangi gerakan memperoleh angkanya
| langsung, tanpa animasi.
|--------------------------------------------------------------------------
*/
const DURASI_ANIMASI = 700

const tampil = ref<Record<string, Tampilan>>({})

let frame = 0

const kurangiGerak = (): boolean =>
  typeof window !== 'undefined'
  && typeof window.matchMedia === 'function'
  && window.matchMedia('(prefers-reduced-motion: reduce)').matches

const jalankanAnimasi = (): void => {
  const dari: Record<string, Tampilan> = {}
  const ke: Record<string, Tampilan> = {}

  for (const row of rows.value) {
    dari[row.public_id] = tampil.value[row.public_id] ?? { balance: 0, percent: 0 }
    ke[row.public_id] = { balance: Number(row.balance) || 0, percent: persenTerisi(row) }
  }

  if (frame)
    cancelAnimationFrame(frame)

  if (kurangiGerak() || typeof requestAnimationFrame !== 'function') {
    tampil.value = ke

    return
  }

  /* Dipasang lebih dulu supaya bingkai pertama sudah berada di titik awal. */
  tampil.value = dari

  const mulai = performance.now()

  const langkah = (saat: number): void => {
    const maju = Math.min(1, (saat - mulai) / DURASI_ANIMASI)
    const halus = 1 - ((1 - maju) ** 3)

    const kini: Record<string, Tampilan> = {}

    for (const id of Object.keys(ke)) {
      kini[id] = {
        balance: dari[id].balance + ((ke[id].balance - dari[id].balance) * halus),
        percent: dari[id].percent + ((ke[id].percent - dari[id].percent) * halus),
      }
    }

    tampil.value = kini

    if (maju < 1)
      frame = requestAnimationFrame(langkah)
    else
      frame = 0
  }

  frame = requestAnimationFrame(langkah)
}

const saldoBerjalan = (row: KasKecil): number =>
  tampil.value[row.public_id]?.balance ?? (Number(row.balance) || 0)

const persenBerjalan = (row: KasKecil): number =>
  tampil.value[row.public_id]?.percent ?? persenTerisi(row)

/*
| Jawaban server dirapikan di satu tempat.
|
| Kolom tertahan baru ada sesudah perubahan ini. Berkas depan dan belakang
| tidak selalu naik berbarengan -- satu tab yang belum dimuat ulang masih
| memanggil versi lama -- dan kolom yang hilang tidak boleh berubah menjadi
| NaN di layar.
*/
const rapikan = (mentah: unknown): KasKecil[] => {
  if (!Array.isArray(mentah))
    return []

  return mentah.map((baris: Record<string, unknown>) => ({
    ...baris,
    balance: Number(baris.balance ?? 0),
    available: Number(baris.available ?? baris.balance ?? 0),
    held: Number(baris.held ?? 0),
    held_count: Number(baris.held_count ?? 0),
    held_documents: Array.isArray(baris.held_documents)
      ? baris.held_documents as DokumenTertahan[]
      : [],
  }) as KasKecil)
}

const muat = async (): Promise<void> => {
  if (!permissionStore.can('petty_cash.view'))
    return

  loading.value = true

  try {
    const response = await axios.get('/fund-request/petty-cash/my-ceilings', {
      headers: { Accept: 'application/json' },
    })

    rows.value = rapikan(response.data?.data)
    jalankanAnimasi()
  }
  catch {
    /*
     * Panel tambahan. Kegagalan memuatnya tidak boleh mengganggu halaman
     * yang menempelkannya -- yang terlihat cukup panel yang tidak muncul.
     */
    rows.value = []
  }
  finally {
    loading.value = false
  }
}

const keTopup = (): void => {
  router.push('/fund_request/petty_cash_topup')
}

onMounted(muat)

onBeforeUnmount(() => {
  if (frame)
    cancelAnimationFrame(frame)
})

/*
|--------------------------------------------------------------------------
| Riwayat mutasi
|--------------------------------------------------------------------------
| Saldo tanpa riwayat hanya bisa dipercaya atau tidak dipercaya -- tidak
| bisa diperiksa. Bukunya sudah ditulis sejak awal, tetapi selama ini hanya
| terbuka dari Master Plafon Petty Cash, di balik izin yang justru tidak
| dipegang ADH cabang. Jadi orang yang memegang uangnya adalah satu-satunya
| orang yang tidak bisa melihat ke mana uangnya pergi.
|
| Dimuat saat dialognya dibuka, bukan bersama panelnya: riwayat adalah
| pertanyaan kedua, dan tidak semua orang menanyakannya.
|--------------------------------------------------------------------------
*/
const riwayatDialog = ref(false)
const riwayatLoading = ref(false)
const riwayatRows = ref<Mutasi[]>([])
const riwayatUntuk = ref<KasKecil | null>(null)
const riwayatAwal = ref(0)
const riwayatJenis = ref<string | null>(null)

/*
| Paginasi buku mutasi.
|
| Bawaannya 5 baris, bukan seluruhnya: yang membuka buku ini hampir selalu
| menanyakan mutasi terakhir, dan deretan panjang justru mengubur barisnya.
| "Semua" tetap disediakan untuk yang memang memeriksa dari awal.
|
| Halamannya dihitung server, bukan dipotong di layar: buku ini tidak punya
| batas atas, dan memuat seluruhnya demi menampilkan lima baris adalah beban
| yang tumbuh selamanya.
*/
const riwayatHalaman = ref(1)
const riwayatPerHalaman = ref<number | 'ALL'>(5)
const riwayatTotal = ref(0)
const riwayatTotalHalaman = ref(1)
const riwayatSampai = ref(0)

/*
| Batas atas permintaan "Semua", sama dengan batas validasi servernya.
| Di atas angka ini halamannya tetap ada -- lebih baik terbagi daripada
| satu permintaan yang menggantung.
*/
const BATAS_SEMUA = 1000

const PILIHAN_PER_HALAMAN = [5, 10, 25, 50, 100]

const opsiPerHalaman = computed(() => [
  ...PILIHAN_PER_HALAMAN.map(n => ({ value: n, title: String(n) })),
  { value: 'ALL' as const, title: t('pettyCash.ceiling.ledger.allRows') },
])

const ringkasRiwayat = computed(() => {
  if (riwayatTotal.value === 0)
    return t('pettyCash.ceiling.ledger.showing', { from: 0, to: 0, total: 0 })

  return t('pettyCash.ceiling.ledger.showing', {
    from: riwayatAwal.value,
    to: riwayatSampai.value,
    total: riwayatTotal.value,
  })
})

const JENIS_MUTASI = ['OPENING', 'TOPUP', 'DISBURSEMENT', 'REVERSAL', 'ADJUSTMENT']

const jenisOptions = computed(() =>
  JENIS_MUTASI.map(kode => ({ value: kode, title: labelJenis(kode) })),
)

function labelJenis(kode: string): string {
  const kunci = `pettyCash.ceiling.ledger.types.${kode}`
  const hasil = t(kunci)

  /* Jenis baru yang belum punya terjemahan tetap terbaca apa adanya. */
  return hasil === kunci ? kode : hasil
}

/*
| Saringan yang sedang aktif, dirangkai jadi parameter permintaan.
|
| Diangkat dari muatRiwayat() supaya export memakai penyaring yang SAMA,
| bukan salinannya: dua salinan akan berpisah jalan pada suntingan
| berikutnya, dan selisihnya muncul sebagai berkas yang isinya tidak sama
| dengan yang terlihat di layar -- tanpa galat apa pun yang menunjukkannya.
|
| Halamannya sengaja TIDAK di sini: export tidak berhalaman.
*/
const penyaringRiwayat = (): Record<string, unknown> => ({
  entry_type: riwayatJenis.value || undefined,
})

const muatRiwayat = async (): Promise<void> => {
  const plafon = riwayatUntuk.value

  if (!plafon)
    return

  riwayatLoading.value = true

  try {
    const response = await axios.get(
      `/fund-request/petty-cash/my-ceilings/${plafon.public_id}/ledger`,
      {
        headers: { Accept: 'application/json' },
        params: {
          page: riwayatHalaman.value,
          per_page: riwayatPerHalaman.value === 'ALL'
            ? Math.max(1, Math.min(riwayatTotal.value || BATAS_SEMUA, BATAS_SEMUA))
            : riwayatPerHalaman.value,
          ...penyaringRiwayat(),
        },
      },
    )

    const halaman = response.data?.data ?? {}

    riwayatRows.value = halaman.data ?? []
    riwayatAwal.value = Number(halaman.from ?? 0)
    riwayatSampai.value = Number(halaman.to ?? 0)
    riwayatTotal.value = Number(halaman.total ?? 0)
    riwayatTotalHalaman.value = Math.max(1, Number(halaman.last_page ?? 1))
  }
  catch (error: unknown) {
    riwayatRows.value = []
    riwayatTotal.value = 0
    riwayatTotalHalaman.value = 1

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('pettyCash.ceiling.loadFailed')),
    })
  }
  finally {
    riwayatLoading.value = false
  }
}

const bukaRiwayat = (row: KasKecil): void => {
  riwayatUntuk.value = row
  riwayatRows.value = []
  riwayatJenis.value = null
  riwayatAwal.value = 0
  riwayatSampai.value = 0
  riwayatTotal.value = 0
  riwayatTotalHalaman.value = 1
  riwayatHalaman.value = 1
  riwayatPerHalaman.value = 5
  riwayatDialog.value = true

  muatRiwayat()
}

/*
| Mengganti saringan atau jumlah baris WAJIB mengembalikan ke halaman 1:
| halaman 4 dari hasil lama hampir selalu kosong pada hasil yang baru, dan
| yang membacanya akan mengira mutasinya hilang.
*/
const gantiSaringanRiwayat = (): void => {
  riwayatHalaman.value = 1
  muatRiwayat()
}

/*
|--------------------------------------------------------------------------
| Export Excel buku mutasi
|--------------------------------------------------------------------------
| Berkasnya sama persis dengan yang diterbitkan layar Master Plafon -- kelas
| export dan berkas lang yang sama di server. Yang berbeda hanya pintunya:
| di sini izin petty_cash.export_balance, di sana izin master. Panel ini ada
| justru untuk orang yang tidak memegang izin master mana pun.
|
| Penyaring yang dikirim SAMA PERSIS dengan yang sedang dipakai layarnya --
| penyaringRiwayat() itu juga, bukan salinannya. Halamannya tidak ikut:
| berkasnya memuat seluruh mutasi yang lolos saringan, bukan lima baris yang
| kebetulan sedang terlihat.
|--------------------------------------------------------------------------
*/
const canExportRiwayat = computed(() => permissionStore.can('petty_cash.export_balance'))

const sedangExport = ref(false)

const exportRiwayat = async (): Promise<void> => {
  const plafon = riwayatUntuk.value

  if (!plafon || sedangExport.value)
    return

  const konfirmasi = await showConfirmAlert({
    title: t('pettyCash.ceiling.ledger.export.confirmTitle'),
    text: t('pettyCash.ceiling.ledger.export.confirmText', { branch: plafon.branch ?? '-' }),
    confirmButtonText: t('pettyCash.ceiling.ledger.export.button'),
    cancelButtonText: t('common.actions.cancel'),
  })

  if (!konfirmasi?.isConfirmed)
    return

  sedangExport.value = true

  try {
    showLoadingAlert(
      t('pettyCash.ceiling.ledger.export.loading'),
      t('common.alert.pleaseWait'),
    )

    const response = await axios.get(
      `/fund-request/petty-cash/my-ceilings/${plafon.public_id}/ledger-export`,
      {
        params: {
          lang: locale.value === 'en' ? 'en' : 'id',
          ...penyaringRiwayat(),
        },
        responseType: 'blob',
      },
    )

    /*
    | Nama berkas diambil dari header Content-Disposition supaya mengikuti
    | penamaan server, termasuk cap waktunya.
    */
    const disposition = String(response.headers?.['content-disposition'] ?? '')
    const cocok = disposition.match(/filename="?([^";]+)"?/i)

    const namaBerkas = cocok?.[1]
      ? decodeURIComponent(cocok[1].trim())
      : 'Buku_Mutasi_Kas_Kecil.xlsx'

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
      text: t('pettyCash.ceiling.ledger.export.success'),
    })
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: t('pettyCash.ceiling.ledger.export.failed'),
    })
  }
  finally {
    sedangExport.value = false
  }
}

watch(riwayatPerHalaman, () => {
  riwayatHalaman.value = 1
  muatRiwayat()
})

watch(riwayatHalaman, () => {
  muatRiwayat()
})

/* Tanggal berikut jamnya: dua mutasi di hari yang sama harus bisa diurut. */
const waktu = (nilai: string | null): string => {
  if (!nilai)
    return '-'

  /*
  | 'id-ID' seperti seluruh layar petty cash lainnya, BUKAN LOCALE_ANGKA --
  | yang itu mengatur pemisah ribuan dan desimal, bukan nama bulan.
  */
  return new Date(nilai).toLocaleString('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
}

/* Uang masuk hijau, uang keluar merah -- dan tandanya ikut ditulis. */
const nominalMutasi = (nilai: number): string =>
  `${nilai < 0 ? '-' : '+'} Rp ${rupiah(Math.abs(nilai))}`

defineExpose({ muat })

/*
|--------------------------------------------------------------------------
| Kartu saldo digeser, bukan ditumpuk
|--------------------------------------------------------------------------
| Pemegang kas lintas cabang bisa punya beberapa kartu. Ditumpuk ke bawah,
| kartu kedua dan seterusnya mendorong seluruh isi halaman -- daftar
| dokumennya terdorong jauh ke bawah lipatan layar, padahal daftar itulah
| yang dicari orang ketika membuka halamannya.
|
| Digeser mendatar, tingginya tetap berapa pun cabangnya.
|
| Scroll-snap, bukan perhitungan posisi sendiri: menggeser dengan jari di
| layar sentuh dan dengan tombol panah lalu berhenti di tempat yang sama,
| dan browser yang mengurus animasinya.
*/
const relKorsel = ref<HTMLElement | null>(null)
const indeksAktif = ref(0)

const banyakKartu = computed<boolean>(() => terlihat.value.length > 1)

const keKartu = (i: number): void => {
  const rel = relKorsel.value

  if (!rel)
    return

  const tujuan = Math.min(Math.max(i, 0), terlihat.value.length - 1)
  const anak = rel.children[tujuan] as HTMLElement | undefined

  if (!anak)
    return

  rel.scrollTo({ left: anak.offsetLeft - rel.offsetLeft, behavior: 'smooth' })
  indeksAktif.value = tujuan
}

const geser = (arah: number): void => keKartu(indeksAktif.value + arah)

/*
| Posisinya dibaca dari scroll-nya, bukan hanya disetel oleh tombol.
|
| Tanpa ini, menggeser dengan jari atau trackpad membuat titik penandanya
| berbohong: kartu kedua di layar, titik pertama yang menyala.
*/
const catatPosisi = (): void => {
  const rel = relKorsel.value

  if (!rel || rel.children.length === 0)
    return

  const lebar = (rel.children[0] as HTMLElement).offsetWidth || 1

  indeksAktif.value = Math.round(rel.scrollLeft / lebar)
}

/*
| Kartunya bisa berkurang -- saringan "hanya yang menipis" dinyalakan, atau
| sebuah cabang dicabut plafonnya. Penanda yang tertinggal di luar batas
| akan menyalakan titik yang sudah tidak ada kartunya.
*/
watch(() => terlihat.value.length, jumlah => {
  if (indeksAktif.value > jumlah - 1)
    indeksAktif.value = Math.max(jumlah - 1, 0)
})
</script>

<template>
  <div v-if="terlihat.length > 0">
    <!--
      Kemudi di ATAS relnya, bukan panah yang melayang di atas kartunya:
      kartu saldo sudah punya tombol muat ulang dan riwayat di pojok
      kanannya, dan panah melayang akan menutupi keduanya.
    -->
    <div
      v-if="banyakKartu"
      class="pc-kemudi"
    >
      <div class="pc-kemudi__titik">
        <button
          v-for="(kartu, i) in terlihat"
          :key="kartu.public_id"
          type="button"
          class="pc-titik"
          :class="{ 'pc-titik--aktif': i === indeksAktif }"
          :aria-label="kartu.branch ?? String(i + 1)"
          @click="keKartu(i)"
        />
      </div>

      <div class="pc-kemudi__panah">
        <VBtn
          icon
          size="x-small"
          variant="tonal"
          :disabled="indeksAktif <= 0"
          @click="geser(-1)"
        >
          <VIcon icon="tabler-chevron-left" />
        </VBtn>

        <VBtn
          icon
          size="x-small"
          variant="tonal"
          :disabled="indeksAktif >= terlihat.length - 1"
          @click="geser(1)"
        >
          <VIcon icon="tabler-chevron-right" />
        </VBtn>
      </div>
    </div>

    <div
      ref="relKorsel"
      class="pc-rel"
      :class="{ 'pc-rel--tunggal': !banyakKartu }"
      @scroll.passive="catatPosisi"
    >
      <div
        v-for="row in terlihat"
        :key="row.public_id"
        class="pc-rel__isi"
      >
        <VCard
          class="pc-saldo"
          :class="`pc-saldo--${tingkat(row)}`"
        >
          <VCardText class="pb-4">
            <!--
              ======================================================
              KEPALA: cabang + keadaannya
              ======================================================
            -->
            <div class="d-flex align-center gap-3 mb-2">
              <VAvatar
                size="42"
                rounded="lg"
                variant="tonal"
                :color="warna(row)"
              >
                <VIcon
                  :icon="ikon(row)"
                  size="24"
                />
              </VAvatar>

              <div class="min-w-0 flex-grow-1">
                <div class="text-body-1 font-weight-medium text-truncate">
                  {{ row.branch ?? '-' }}
                </div>

                <div class="text-caption text-medium-emphasis">
                  {{ t('pettyCash.warningPanel.title') }}
                </div>
              </div>

              <VChip
                size="small"
                variant="tonal"
                :color="warna(row)"
              >
                {{ labelKeadaan(row) }}
              </VChip>

              <!--
                Muat ulang saldo tanpa memuat ulang halaman.
                Ada di sini karena saldo adalah angka yang berubah di luar
                layar ini -- dicairkan orang lain, atau top up yang baru
                disetujui atasan semenit yang lalu.
              -->
              <VBtn
                icon
                variant="text"
                size="small"
                density="comfortable"
                :loading="loading"
                :title="t('pettyCash.warningPanel.refresh')"
                @click="muat"
              >
                <VIcon
                  icon="tabler-refresh"
                  size="18"
                />
              </VBtn>

              <!--
                Riwayat mutasi. Ditempatkan di sini, pada kartu saldonya,
                karena pertanyaan "kenapa saldonya segini" selalu muncul
                tepat ketika angkanya sedang dibaca.
              -->
              <VBtn
                icon
                variant="text"
                size="small"
                density="comfortable"
                :title="t('pettyCash.warningPanel.history')"
                @click="bukaRiwayat(row)"
              >
                <VIcon
                  icon="tabler-history"
                  size="18"
                />
              </VBtn>
            </div>

            <VRow>
              <!--
                ==================================================
                KIRI: dokumen yang menggantung
                ==================================================
                Di layar sempit ia turun ke BAWAH saldonya. Saldo
                adalah yang dicari orang saat membuka halaman ini;
                rinciannya menjawab pertanyaan kedua, bukan pertama.
                ==================================================
              -->
              <VCol
                cols="12"
                md="6"
                order="2"
                order-md="1"
              >
                <div class="d-flex align-center flex-wrap gap-2 mb-1">
                  <span class="text-body-2 font-weight-medium">
                    {{ t('pettyCash.warningPanel.heldTitle') }}
                  </span>

                  <VChip
                    v-if="row.held_count > 0"
                    size="x-small"
                    variant="tonal"
                    color="warning"
                  >
                    {{ t('pettyCash.warningPanel.heldSummary', {
                      count: row.held_count,
                      amount: rupiah(row.held),
                    }) }}
                  </VChip>
                </div>

                <div
                  v-if="row.held_count > 0"
                  class="pc-tertahan"
                >
                  <div
                    v-for="dok in row.held_documents"
                    :key="dok.number"
                    class="pc-tertahan__baris"
                  >
                    <div class="min-w-0">
                      <div class="text-body-2 font-weight-medium text-truncate">
                        {{ dok.number }}
                      </div>

                      <div class="text-caption text-medium-emphasis">
                        {{ statusTertahan(dok.status) }}
                      </div>
                    </div>

                    <div class="text-body-2 font-weight-medium pc-nominal">
                      Rp {{ rupiah(dok.amount) }}
                    </div>
                  </div>
                </div>

                <div
                  v-else
                  class="text-caption text-medium-emphasis"
                >
                  {{ t('pettyCash.warningPanel.heldEmpty') }}
                </div>
              </VCol>

              <!--
                ==================================================
                KANAN: saldonya
                ==================================================
                Saldo dibuat besar dan berdiri sendiri; plafonnya
                menyusul sebagai pembanding yang teredam. Dahulu
                keduanya satu kalimat "Saldo 5.000.000 / Plafon
                5.000.000" -- dua angka sederajat yang harus dibaca
                dulu sebelum ketahuan mana yang sedang ditanyakan.
                ==================================================
              -->
              <VCol
                cols="12"
                md="6"
                order="1"
                order-md="2"
                class="pc-kolom-saldo"
              >
                <div class="d-flex align-end flex-wrap gap-x-2 gap-y-1">
                  <span class="text-caption text-medium-emphasis">Rp</span>

                  <span
                    class="text-h4 font-weight-medium pc-saldo__angka"
                    :class="`text-${warna(row)}`"
                  >
                    {{ rupiah(saldoBerjalan(row)) }}
                  </span>

                  <span class="text-body-2 text-medium-emphasis pb-1">
                    {{ t('pettyCash.warningPanel.ofCeiling', { ceiling: rupiah(row.ceiling_amount) }) }}
                  </span>
                </div>

                <!-- Seberapa penuh, beserta ambang peringatannya. -->
                <div class="mt-3">
                  <div class="pc-bilah">
                    <VProgressLinear
                      :model-value="persenBerjalan(row)"
                      :color="warna(row)"
                      height="8"
                      rounded
                      bg-color="rgba(var(--v-theme-on-surface), 0.1)"
                      bg-opacity="1"
                    />
                  </div>

                  <div class="d-flex flex-wrap justify-space-between gap-x-3 text-caption text-medium-emphasis mt-2">
                    <span>{{ Math.round(persenBerjalan(row)) }}%</span>

                    <span>
                      {{ t('pettyCash.warningPanel.warningAt', {
                        amount: rupiah(row.warning_threshold),
                        percentage: row.warning_percentage,
                      }) }}
                    </span>
                  </div>
                </div>

                <!--
                  Angka yang sebenarnya menentukan pengajuan berikutnya
                  lolos atau tertahan. Hanya disebut saat memang berbeda
                  dari saldo bukunya; saat tidak ada yang menggantung,
                  dua angka kembar hanya menimbulkan pertanyaan.
                -->
                <div
                  v-if="row.held_count > 0"
                  class="d-flex align-center justify-space-between gap-2 mt-3 pc-tersedia"
                >
                  <span class="text-caption text-medium-emphasis">
                    {{ t('pettyCash.warningPanel.availableLabel') }}
                  </span>

                  <span class="text-body-1 font-weight-medium pc-nominal">
                    Rp {{ rupiah(row.available) }}
                  </span>
                </div>

                <!--
                  ==============================================
                  KETERANGAN YANG MENGUBAH KEPUTUSAN
                  ==============================================
                  Hanya ditampilkan ketika memang berlaku:
                  - top up berjalan, supaya ia tidak mengajukan dua kali
                  - claim menunggu, supaya ia tahu seberapa mendesak
                  - ambang claim, batas nominal yang boleh lewat kas kecil
                  ==============================================
                -->
                <div class="pc-keterangan d-flex flex-wrap gap-2 mt-4">
                  <VChip
                    v-if="row.running_topup"
                    size="small"
                    variant="tonal"
                    color="info"
                    prepend-icon="tabler-clock"
                  >
                    {{ t('pettyCash.warningPanel.runningTopup', {
                      number: row.running_topup.topup_number,
                      status: labelStatusTopup(row.running_topup.status),
                    }) }}
                  </VChip>

                  <VChip
                    v-if="row.pending_claims > 0"
                    size="small"
                    variant="tonal"
                    color="secondary"
                    prepend-icon="tabler-receipt"
                  >
                    {{ t('pettyCash.warningPanel.pendingClaims', { count: row.pending_claims }) }}
                  </VChip>

                  <VChip
                    v-if="row.claim_threshold > 0"
                    size="small"
                    variant="tonal"
                    color="secondary"
                    prepend-icon="tabler-arrows-horizontal"
                  >
                    {{ t('pettyCash.warningPanel.threshold') }}: {{ rupiah(row.claim_threshold) }}
                  </VChip>
                </div>
              </VCol>
            </VRow>

            <!--
              Kalimat sebabnya hanya muncul saat memang bermasalah; saat aman
              angkanya sudah bercerita sendiri dan kalimat tambahan hanya
              menambah yang harus dibaca.
            -->
            <div
              v-if="sebab(row)"
              class="text-body-2 mt-3"
              :class="`text-${warna(row)}`"
            >
              <template v-if="sebab(row) === 'low'">
                {{ t('pettyCash.warningPanel.lowBody', {
                  balance: rupiah(row.balance),
                  ceiling: rupiah(row.ceiling_amount),
                  percentage: row.warning_percentage,
                }) }}
              </template>

              <template v-else-if="sebab(row) === 'tight'">
                {{ t('pettyCash.warningPanel.tightBody', {
                  threshold: rupiah(row.claim_threshold),
                }) }}
              </template>

              <template v-else>
                {{ t('pettyCash.warningPanel.bandBody', { percentage: persenTerisi(row) }) }}
              </template>
            </div>

            <VBtn
              v-if="keadaan(row) !== 'aman' && !row.running_topup && bolehAjukanTopup && row.topup_amount > 0"
              :color="warna(row)"
              variant="flat"
              size="small"
              class="text-none mt-4"
              prepend-icon="tabler-cash-banknote"
              @click="keTopup"
            >
              {{ t('pettyCash.warningPanel.topupCta', { amount: rupiah(row.topup_amount) }) }}
            </VBtn>
          </VCardText>
        </VCard>
      </div>
    </div>

    <!--
      ==================================================================
      RIWAYAT MUTASI
      ==================================================================
      Satu baris per pergerakan uang, terbaru di atas, lengkap dengan
      nomor dokumennya dan saldo sesudahnya. Nomornya ditampilkan sebagai
      kolom tersendiri, bukan dibiarkan terkubur di dalam keterangan --
      itulah yang dicocokkan orang dengan kertas di mejanya.
      ==================================================================
    -->
    <VDialog
      v-model="riwayatDialog"
      max-width="1000"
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
                icon="tabler-history"
              />
            </VAvatar>
          </template>

          <VCardTitle>
            {{ t('pettyCash.ceiling.ledger.title') }} — {{ riwayatUntuk?.branch ?? '-' }}
          </VCardTitle>

          <VCardSubtitle>
            {{ t('pettyCash.ceiling.ledger.subtitle') }}
          </VCardSubtitle>

          <template #append>
            <VBtn
              icon
              size="small"
              variant="text"
              color="default"
              @click="riwayatDialog = false"
            >
              <VIcon icon="tabler-x" />
            </VBtn>
          </template>
        </VCardItem>

        <VDivider />

        <VCardText>
          <div class="d-flex flex-wrap align-center gap-4 mb-4">
            <div
              v-if="riwayatUntuk"
              class="pc-riwayat__ringkas"
            >
              <span class="text-caption text-medium-emphasis d-flex align-center gap-1">
                <VIcon
                  icon="tabler-target"
                  size="14"
                />

                {{ t('pettyCash.topup.form.ceiling') }}
              </span>

              <strong>Rp {{ rupiah(riwayatUntuk.ceiling_amount) }}</strong>
            </div>

            <div
              v-if="riwayatUntuk"
              class="pc-riwayat__ringkas"
            >
              <span class="text-caption text-medium-emphasis d-flex align-center gap-1">
                <VIcon
                  icon="tabler-wallet"
                  size="14"
                />

                {{ t('pettyCash.warningPanel.balance') }}
              </span>

              <strong>Rp {{ rupiah(riwayatUntuk.balance) }}</strong>
            </div>

            <div class="pc-riwayat__ringkas">
              <span class="text-caption text-medium-emphasis d-flex align-center gap-1">
                <VIcon
                  icon="tabler-list-numbers"
                  size="14"
                />

                {{ t('pettyCash.ceiling.ledger.rowCount') }}
              </span>

              <strong>{{ rupiah(riwayatTotal) }}</strong>
            </div>

            <VSpacer />

            <VSelect
              v-model="riwayatJenis"
              density="compact"
              clearable
              hide-details
              style="max-inline-size: 240px;"
              prepend-inner-icon="tabler-filter"
              :items="jenisOptions"
              :label="t('pettyCash.ceiling.ledger.columns.type')"
              @update:model-value="gantiSaringanRiwayat"
            />
          </div>

          <div class="dt-bilah-muat mb-2">
            <VProgressLinear
              v-if="riwayatLoading"
              indeterminate
              rounded
              height="4"
              color="primary"
            />
          </div>

          <div
            v-if="!riwayatLoading && riwayatRows.length === 0"
            class="text-center text-medium-emphasis py-8"
          >
            <VIcon
              icon="tabler-book-off"
              size="32"
              class="mb-2 d-block mx-auto"
            />

            {{
              riwayatJenis
                ? t('pettyCash.ceiling.ledger.emptyFiltered')
                : t('pettyCash.ceiling.ledger.empty')
            }}
          </div>

          <VTable
            v-else
            class="dt-tabel pc-mutasi"
          >
            <colgroup>
              <col style="inline-size: 3.5rem;">
              <col style="inline-size: 20%;">
              <col>
              <col style="inline-size: 17%;">
              <col style="inline-size: 17%;">
            </colgroup>

            <thead>
              <tr>
                <th class="dt-no">
                  {{ t('pettyCash.topup.columns.index') }}
                </th>
                <th>{{ t('pettyCash.ceiling.ledger.columns.date') }}</th>
                <th>{{ t('pettyCash.ceiling.ledger.columns.document') }}</th>
                <th class="text-end">
                  {{ t('pettyCash.ceiling.ledger.columns.amount') }}
                </th>
                <th class="text-end">
                  {{ t('pettyCash.ceiling.ledger.columns.balance') }}
                </th>
              </tr>
            </thead>

            <tbody>
              <tr
                v-for="(m, i) in riwayatRows"
                :key="m.id"
              >
                <td class="dt-no text-medium-emphasis">
                  {{ riwayatAwal + i }}
                </td>

                <td class="dt-kiri">
                  <div class="text-no-wrap">
                    {{ waktu(m.created_at) }}
                  </div>

                  <TruncatedText
                    class="text-caption text-medium-emphasis"
                    :text="m.created_by ?? '-'"
                  />
                </td>

                <td class="dt-nomor">
                  <TruncatedText
                    class="font-weight-medium"
                    :text="m.reference_number ?? '-'"
                  />

                  <div class="pc-mutasi__ket text-caption">
                    <span
                      class="pc-mutasi__jenis"
                      :class="m.amount < 0 ? 'text-error' : 'text-success'"
                    >
                      {{ labelJenis(m.entry_type) }}
                    </span>

                    <template v-if="m.notes">
                      <span class="text-disabled">·</span>

                      <TruncatedText
                        class="text-medium-emphasis"
                        :text="m.notes"
                      />
                    </template>
                  </div>
                </td>

                <td
                  class="dt-status text-end font-weight-medium"
                  :class="m.amount < 0 ? 'text-error' : 'text-success'"
                >
                  {{ nominalMutasi(m.amount) }}
                </td>

                <td class="dt-kanan">
                  <div>Rp {{ rupiah(m.balance_after) }}</div>

                  <div class="text-caption text-medium-emphasis d-md-none">
                    {{ t('pettyCash.ceiling.ledger.columns.balance') }}
                  </div>
                </td>
              </tr>
            </tbody>
          </VTable>

          <!--
            Kaki paginasi mengikuti bentuk yang dipakai daftar modul lain:
            ringkasan di kiri bersama jumlah baris, nomor halaman di kanan.
          -->
          <div
            v-if="riwayatTotal > 0"
            class="pc-riwayat__kaki d-flex align-center flex-wrap justify-space-between gap-4 mt-4"
          >
            <div class="d-flex align-center gap-3">
              <span class="text-body-2 text-medium-emphasis">
                {{ ringkasRiwayat }}
              </span>

              <VSelect
                v-model="riwayatPerHalaman"
                density="compact"
                variant="outlined"
                hide-details
                style="inline-size: 7.5rem;"
                :items="opsiPerHalaman"
              />
            </div>

            <VPagination
              v-if="riwayatTotalHalaman > 1"
              v-model="riwayatHalaman"
              :length="riwayatTotalHalaman"
              :total-visible="5"
              density="comfortable"
            />
          </div>
        </VCardText>

        <VDivider />

        <VCardActions class="pc-riwayat__aksi">
          <!--
            Tombol mengikuti izin export tersendiri. Isi berkasnya persis
            yang sedang terlihat: saringan jenis ikut, halamannya tidak.
          -->
          <VBtn
            v-if="canExportRiwayat"
            variant="tonal"
            color="success"
            class="text-none"
            prepend-icon="tabler-file-spreadsheet"
            :loading="sedangExport"
            :disabled="sedangExport || riwayatTotal === 0"
            @click="exportRiwayat"
          >
            {{ t('pettyCash.ceiling.ledger.export.button') }}
          </VBtn>

          <VSpacer />

          <VBtn
            variant="tonal"
            color="secondary"
            class="text-none"
            @click="riwayatDialog = false"
          >
            {{ t('pettyCash.action.close') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>

<style scoped>
/*
| Rel geser kartu saldo.
|
| overflow-x auto, bukan hidden: menggeser dengan jari atau trackpad
| harus tetap bekerja. Tombol panahnya tambahan untuk tetikus, bukan
| satu-satunya jalan.
*/
.pc-rel {
  display: flex;
  gap: 16px;
  overflow-x: auto;
  scroll-behavior: smooth;
  scroll-snap-type: x mandatory;

  /* Bilah gulirnya disembunyikan: kemudi di atas sudah menyatakan
   * posisinya, dan bilah di bawah kartu hanya menambah garis. */
  scrollbar-width: none;
}

.pc-rel::-webkit-scrollbar {
  display: none;
}

.pc-rel__isi {
  flex: 0 0 100%;

  /*
  | Tanpa ini kartu tidak bisa lebih sempit dari isinya yang terpanjang:
  | item flex bawaannya min-width: auto. Di ponsel, chip "Top up ...
  | sedang berjalan" dan baris ambang peringatan yang tidak boleh
  | membungkus memaksa kartu lebih lebar dari layar, dan sisi kanannya --
  | termasuk tombol riwayat -- terpotong keluar layar.
  */
  min-inline-size: 0;

  /* Bayangan kartunya terpotong tepi rel tanpa ruang ini. */
  padding-block: 2px;
  scroll-snap-align: start;
}

/*
| Satu kartu tidak perlu diperlakukan sebagai rel: snap pada isi tunggal
| membuat halaman sesekali meloncat sendiri saat diubah ukurannya.
*/
.pc-rel--tunggal {
  overflow-x: visible;
  scroll-snap-type: none;
}

.pc-kemudi {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-block-end: 8px;
}

.pc-kemudi__titik {
  display: flex;
  align-items: center;
  gap: 6px;
}

.pc-kemudi__panah {
  display: flex;
  align-items: center;
  gap: 6px;
}

.pc-titik {
  border: none;
  border-radius: 999px;
  background: rgba(var(--v-theme-on-surface), 25%);
  block-size: 6px;
  cursor: pointer;
  inline-size: 18px;
  padding-block: 0;
  padding-inline: 0;
  transition: background 0.2s ease, inline-size 0.2s ease;
}

.pc-titik:hover {
  background: rgba(var(--v-theme-on-surface), 45%);
}

.pc-titik--aktif {
  background: rgb(var(--v-theme-primary));
  inline-size: 28px;
}

/*
| Garis tebal di tepi kiri sebagai penanda keadaan.
|
| Warnanya tidak dipakai sendirian: ada ikon, chip berlabel, dan kalimat
| sebabnya. Yang tidak membedakan merah dari hijau tetap memperoleh
| jawabannya.
*/
.pc-saldo {
  block-size: 100%;
  border-inline-start: 4px solid rgba(var(--v-theme-on-surface), 0.12);
}

.pc-saldo--aman {
  border-inline-start-color: rgb(var(--v-theme-success));
}

.pc-saldo--waspada {
  border-inline-start-color: rgb(var(--v-theme-warning));
}

.pc-saldo--bahaya {
  border-inline-start-color: rgb(var(--v-theme-error));
}

/* Angka saldo tidak boleh ikut membungkus bersama kata di sekitarnya. */
.pc-saldo__angka {
  line-height: 1.1;
  transition: color 0.3s ease;
  white-space: nowrap;
}

.pc-nominal {
  white-space: nowrap;
}

/*
| Chip keterangan boleh turun baris.
|
| VChip bawaannya satu baris dengan tinggi tetap, dan kalimat seperti
| "Top up TUPC/HO/FIN/26/XII/001 sedang berjalan (Proses Approval)." lebih
| panjang dari layar ponsel. Dibiarkan satu baris, ujungnya terpotong.
*/
.pc-keterangan .v-chip {
  block-size: auto;
  max-inline-size: 100%;
  min-block-size: 24px;
  padding-block: 4px;
  white-space: normal;
}

.pc-keterangan :deep(.v-chip__content) {
  overflow-wrap: anywhere;
  white-space: normal;
}

/*
| Ponsel: angka saldo dikecilkan ke ukuran Headline (1.5rem) supaya
| "Rp 4,320,310 dari plafon Rp 5,000,000" tidak terpecah menjadi tiga
| baris, dan bantalan kartu dirapatkan agar nama cabang tidak terdesak
| chip dan dua tombolnya.
*/
@media (max-width: 599.98px) {
  .pc-saldo__angka {
    font-size: 1.5rem !important;
  }

  .pc-saldo :deep(.v-card-text) {
    padding-inline: 16px;
  }
}

/*
| Bilahnya diberi bingkai, dan treknya dibuat benar-benar terlihat.
|
| Dua hal yang membuat bilah lama berbohong di angka tinggi:
|
| 1. Tidak ada tanda di mana 100% berada. Bilah 95% dan bilah 100% sama-sama
|    terbaca "mentok", padahal justru sisa itulah yang ingin dilihat.
|
| 2. Treknya nyaris tidak ada. VProgressLinear mengalikan warna latar dengan
|    --v-border-opacity miliknya sendiri (sekitar 0,12), jadi warna 0,08 yang
|    dikirim ke sana berakhir di sekitar 0,01 -- di bawah ambang yang bisa
|    dilihat mata pada layar mana pun. Karena itu bg-opacity dipasang 1:
|    alpha-nya ditentukan di satu tempat saja, di warnanya.
|
| Jarak 2px antara isi dan bingkai disengaja. Bilah yang menyentuh
| bingkainya sendiri saat penuh membuat keduanya melebur jadi satu garis,
| dan bingkainya hilang tepat pada keadaan yang paling perlu dibedakan.
*/
.pc-bilah {
  padding: 2px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.22);
  border-radius: 999px;
}

/*
| Daftar dokumen bergulir DI TEMPAT, dengan tinggi tetap.
|
| Kas kecil yang sedang ramai menahan belasan dokumen sekaligus. Kartu yang
| memanjang mengikuti isinya akan mendorong seluruh halaman di bawahnya, dan
| tinggi kartu yang berubah-ubah setiap kali dimuat ulang membuat tombol di
| bawahnya berpindah tepat saat orang hendak menekannya.
*/
.pc-tertahan {
  max-block-size: 184px;
  overflow-y: auto;
  padding-inline-end: 4px;
  scrollbar-width: thin;
}

.pc-tertahan::-webkit-scrollbar {
  inline-size: 6px;
}

.pc-tertahan::-webkit-scrollbar-thumb {
  border-radius: 3px;
  background: rgba(var(--v-theme-on-surface), 0.2);
}

.pc-tertahan__baris {
  display: flex;
  align-items: center;
  justify-content: space-between;
  border-block-end: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  gap: 12px;
  padding-block: 8px;
}

.pc-tertahan__baris:last-child {
  border-block-end: none;
}

.pc-tersedia {
  border-block-start: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  padding-block-start: 12px;
}

/* Pemisah dua kolomnya hanya saat keduanya memang bersebelahan. */
@media (min-width: 960px) {
  .pc-kolom-saldo {
    border-inline-start: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  }
}

/*
|--------------------------------------------------------------------------
| Riwayat mutasi
|--------------------------------------------------------------------------
*/
.pc-riwayat__ringkas {
  display: flex;
  flex-direction: column;
  padding: 0.5rem 0.75rem;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  line-height: 1.3;
}

/*
| Garisnya membuat kaki terbaca sebagai kaki. Tanpanya, ringkasan dan nomor
| halaman mengambang begitu saja di bawah baris terakhir tabel.
*/
.pc-riwayat__kaki {
  padding-block-start: 0.75rem;
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.pc-riwayat__aksi {
  gap: 8px;
  padding-block: 14px;
  padding-inline: 20px;
}
/*
| Buku mutasi memakai tabel bersama (_daftar-tabel.scss): lima kolom, baris
| seragam, kartu di ponsel. Jenis dan keterangan turun menjadi keterangan
| kecil di bawah nomor dokumen; keterangan yang panjang dipotong elipsis dan
| tampil utuh di tooltip -- kalimatnya tetap terbaca seluruhnya, hanya tidak
| lagi membuat satu baris setinggi tiga.
*/
.pc-mutasi__ket {
  display: flex;
  overflow: hidden;
  align-items: center;
  gap: 4px;
  white-space: nowrap;
}

.pc-mutasi__jenis {
  flex: 0 0 auto;
  font-weight: 500;
}
</style>
