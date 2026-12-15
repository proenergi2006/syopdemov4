<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'

import axios from '@axios'
import { closeAlert, queueToast, showConfirmAlert, showErrorToast, showLoadingAlert } from '@/utils/alert'
import {
  getApiErrorMessage,
  getApiSuccessMessage,
  pastikanDokumenTersimpan,
} from '@/utils/apiHelper'
import { usePermissionStore } from '@/stores/permission'
import { LOCALE_ANGKA } from '@/utils/numberFormatter'

/*
|--------------------------------------------------------------------------
| Formulir Petty Cash -- dipakai halaman Buat dan halaman Ubah
|--------------------------------------------------------------------------
| SATU BERKAS UNTUK DUA HALAMAN, dan itu disengaja.
|
| Buat dan Ubah di sini berbeda hanya pada tiga hal: dari mana isinya datang,
| boleh tidaknya cabang diganti, dan kata kerja permintaannya. Selebihnya --
| daftar claim, hitungan saldo, aturan kapan Simpan boleh ditekan -- persis
| sama. Menyalinnya menjadi dua berkas berarti dua tempat yang harus
| sependapat selamanya, dan yang paling sering berbeda justru aturan
| hitungannya: yang satu diperbaiki, yang satu tertinggal, dan tidak ada
| yang melihatnya sampai angkanya terlanjur salah di dokumen sungguhan.
|
| Dahulu formulir ini sebuah modal. Dipindahkan ke halaman karena isinya
| bukan satu pertanyaan singkat melainkan sebuah tabel pilihan yang bisa
| berisi puluhan baris: di dalam modal, tabelnya ikut menggulung di dalam
| kotak yang tingginya terbatas, dan kolom Perihal -- satu-satunya kolom
| yang menjelaskan untuk apa uangnya keluar -- terpotong.
|
| YANG DITAWARKAN HANYA CLAIM PEMOHONNYA SENDIRI. Daftarnya disaring server,
| bukan di sini; layar ini tidak pernah memegang claim orang lain.
|
| SALDO KAS KECIL BELUM TENTU BOLEH IA LIHAT. Pemohon tidak boleh, pemegang
| kas kecil boleh -- dan penandanya datang dari server bersama daftar
| claim-nya (meta.can_view_balance), bukan ditebak dari permission di layar.
| Tanpa penanda itu, "saldo nol" tidak bisa dibedakan dari "tidak boleh tahu",
| dan formulirnya akan menahan setiap pilihan atas kas kecil yang sebenarnya
| penuh.
|--------------------------------------------------------------------------
*/

interface Props {

  /** 'create' membuat dokumen baru; 'edit' memuat lalu memperbarui. */
  mode: 'create' | 'edit'

  /** Hanya pada mode 'edit'. */
  publicId?: string
}

const props = withDefaults(defineProps<Props>(), { publicId: '' })

interface RincianClaim {
  id: number
  date: string | null
  description: string | null
  amount: number
  category: string | null
}

interface ClaimLayak {
  id: number
  claim_number: string
  date: string | null
  subject: string
  department: string | null

  /* Penyaringnya memakai id, bukan kode: kode department tidak dijamin unik. */
  department_id: number
  requester: string | null
  requester_id: number
  amount: number
  items: RincianClaim[]

  /*
  | Cabang claim-nya.
  |
  | Ada sejak daftarnya bisa memuat lebih dari satu cabang: PIC lintas
  | cabang memilih PEMOHONNYA lebih dulu, dan cabang dokumen diturunkan
  | dari orang yang ia pilih. Idnya yang menentukan, namanya untuk dibaca.
  */
  branch_id: number
  branch: string | null
}

interface ClaimTersimpan {
  claim_id: number
}

/*
| Cabang tempat akun ini boleh mengajukan. Dari /my-branches, yang sengaja
| TIDAK membawa saldo -- lihat PettyCashController::myBranches().
*/
interface CabangSaya {
  branch_id: number
  branch: string | null
  claim_threshold: number
}

/*
| Keadaan satu cabang, dari meta.branches.
|
| Angka saldonya nullable dengan sengaja: bagi yang tidak boleh melihat
| saldo, server tidak mengirim nol melainkan null -- supaya layar bisa
| membedakan "tidak boleh tahu" dari "tahu, dan isinya nol".
*/
interface MetaCabang {
  branch_id: number
  branch: string | null
  claim_threshold: number
  can_view_balance: boolean
  balance: number | null
  available: number | null
  held: number | null
  held_count: number | null
  held_documents: DokumenTertahan[] | null
  ceiling_amount: number | null
}

const { t } = useI18n()
const router = useRouter()
const permissionStore = usePermissionStore()

const ENDPOINT = '/fund-request/petty-cash'
const LIST_PATH = '/fund_request/petty_cash'

/*
| Penanda wajib isi, ditempelkan ke teks labelnya. Lihat layar BDV: isian
| yang dibungkus AppDateTimePicker tidak meneruskan slot label, jadi hanya
| lewat teks penandanya bisa seragam di seluruh isian.
*/
const labelWajib = (kunci: string): string => `${t(kunci)} *`

const sedangUbah = computed<boolean>(() => props.mode === 'edit')

const izinnya = computed<boolean>(() =>
  permissionStore.can(sedangUbah.value ? 'petty_cash.update' : 'petty_cash.create'))

/*
|--------------------------------------------------------------------------
| Keadaan halaman
|--------------------------------------------------------------------------
*/
const memeriksaIzin = ref(true)
const memuat = ref(false)
const menyimpan = ref(false)
const gagalMuat = ref(false)

const cabangSaya = ref<CabangSaya[]>([])

/*
| Keadaan kas kecil per cabang, dari meta.branches jawaban eligible-claims.
*/
const metaCabang = ref<MetaCabang[]>([])
const claimLayak = ref<ClaimLayak[]>([])
const memuatClaim = ref(false)

/*
| Dokumen yang sedang menahan saldo: sudah diajukan, belum diterima
| pemohonnya. Uangnya masih di kas, haknya sudah tidak bebas.
*/
interface DokumenTertahan {
  number: string
  status: string
  amount: number
}

const kasKecil = reactive({
  /*
  | available hanya terisi bila boleh dilihat. Selama bolehLihat false ia
  | tetap nol dan TIDAK boleh dipakai menghitung apa pun -- lihat
  | melebihiSaldo().
  |
  | claim_threshold lain soal: dikirim untuk semua orang, termasuk pemohon.
  */
  bolehLihat: false,
  available: 0,
  claim_threshold: 0,

  /*
  | Batas total satu dokumen. Sama seperti claim_threshold, ia dikirim
  | untuk semua orang termasuk yang tidak boleh melihat saldo: ini aturan,
  | bukan isi kas. Angkanya datang dari server -- layar tidak pernah
  | menuliskannya sendiri, supaya tidak ada dua sumber yang bisa berbeda.
  */
  maxTotal: 0,

  /*
  | held: uang yang MASIH ADA di kas tetapi sudah dijanjikan kepada formulir
  | lain yang sedang berjalan. available = saldo buku - held.
  |
  | Disimpan supaya bisa disebutkan, bukan supaya bisa dihitung ulang:
  | satu-satunya yang menentukan available tetap server.
  */
  held: 0,
  heldCount: 0,
  heldDocuments: [] as DokumenTertahan[],
})

/*
| Menyetel angka kas kecil ke cabang yang sedang berlaku.
|
| Cabang yang tidak dikenali mengosongkan angkanya, bukan membiarkan angka
| cabang sebelumnya bertahan: angka lama yang tertinggal di layar akan
| terbaca sebagai angka cabang yang baru -- keterangan yang keliru, dan
| yang keliru soal uang lebih buruk daripada kosong.
*/
const terapkanMetaCabang = (branchId: number | null): void => {
  const c = branchId !== null
    ? metaCabang.value.find(x => Number(x.branch_id) === branchId)
    : undefined

  if (!c) {
    kasKecil.claim_threshold = 0
    kasKecil.available = 0
    kasKecil.held = 0
    kasKecil.heldCount = 0
    kasKecil.heldDocuments = []

    return
  }

  kasKecil.claim_threshold = Number(c.claim_threshold ?? 0)
  kasKecil.available = Number(c.available ?? 0)
  kasKecil.held = Number(c.held ?? 0)
  kasKecil.heldCount = Number(c.held_count ?? 0)
  kasKecil.heldDocuments = Array.isArray(c.held_documents)
    ? c.held_documents as DokumenTertahan[]
    : []
}

/*
| Cakupan claim yang berlaku bagi akun ini, dari server.
|
| OWN         hanya claim sendiri
| DEPARTMENT  ditambah claim department yang bisa ia akses
| BRANCH      seluruh claim di cabang itu -- pola ADH dan Finance HO
|
| Tidak ditebak dari permission di layar: yang menentukan SCOPE permissionnya,
| dan scope tidak ikut dibawa permissionStore. Menebaknya di sini berarti
| layar dan server bisa berbeda pendapat tentang siapa yang boleh diwakilkan.
*/
const cakupanClaim = ref<'OWN' | 'DEPARTMENT' | 'BRANCH'>('OWN')

const form = reactive({
  branch: null as number | null,
  date: new Date().toISOString().slice(0, 10),
  subject: '',
  notes: '',
  claim_ids: [] as number[],
})

const nomorDokumen = ref<string>('')

/*
| Pencarian di dalam daftar claim.
|
| Disaring DI LAYAR, bukan dengan bertanya ulang ke server: daftar claim
| yang layak dibayar kas kecil satu cabang memang pendek -- dibatasi plafon
| dan ambang nominalnya -- jadi seluruhnya sudah ada di tangan. Bertanya
| ulang tiap ketikan hanya menambah tunggu tanpa menambah apa pun.
*/
const cari = ref('')

/*
|--------------------------------------------------------------------------
| Pemohon formulir ini
|--------------------------------------------------------------------------
| SATU FORMULIR, SATU PEMOHON -- aturan yang ditegakkan server, dan yang di
| sini dibuat tidak mungkin dilanggar sejak awal: daftar claim selalu disaring
| ke satu pemohon, jadi tidak ada cara mencampurnya walau sengaja.
|
| Menahan di layar BUKAN pengganti penjagaan di server; ia menggantikan
| sesuatu yang lain, yaitu penolakan yang datang terlambat. Tanpa ini, PIC
| mencentang dua belas claim lintas orang, menekan Simpan, dan baru di situ
| diberi tahu bahwa seluruh pilihannya keliru.
|
| Pemilihnya disembunyikan bila cuma ada satu pemohon di daftarnya -- yaitu
| pada setiap orang yang mengajukan untuk dirinya sendiri. Pilihan tunggal
| bukan pilihan, dan menampilkannya hanya menambah satu kotak yang harus
| dibaca untuk tahu bahwa ia tidak perlu dibaca.
*/
const pemohonTerpilih = ref<number | null>(null)

/*
| Daftar pemohonnya MELINTASI CABANG.
|
| Bagi PIC yang boleh mengajukan di beberapa cabang, yang muncul di sini
| pemohon dari seluruh cabang itu -- tidak disaring satu cabang lebih
| dahulu. Urutannya memang begitu: yang dicari orangnya, dan cabangnya
| mengikuti orang yang ditemukan.
|
| Cabangnya disebut di belakang namanya, tapi HANYA bila cabangnya lebih
| dari satu. Pada PIC satu cabang, keterangan itu sama untuk setiap baris
| dan hanya memanjangkan daftar tanpa membedakan apa pun.
*/
const pilihanPemohon = computed(() => {
  const lintasCabang = new Set(claimLayak.value.map(c => c.branch_id)).size > 1

  const peta = new Map<number, { nama: string; cabang: Set<string> }>()

  for (const c of claimLayak.value) {
    const ada = peta.get(c.requester_id)
      ?? { nama: c.requester ?? String(c.requester_id), cabang: new Set<string>() }

    if (c.branch)
      ada.cabang.add(c.branch)

    peta.set(c.requester_id, ada)
  }

  return Array.from(peta, ([value, isi]) => ({
    value,

    /*
    | Nama cabang ikut di title, bukan di subtitle: pencarian ketik
    | VAutocomplete membaca title, jadi "samarinda" pun bisa diketik
    | untuk menemukan orangnya.
    */
    title: lintasCabang && isi.cabang.size > 0
      ? `${isi.nama} — ${Array.from(isi.cabang).sort().join(', ')}`
      : isi.nama,
  }))
    .sort((a, b) => a.title.localeCompare(b.title))
})

const pemohonBanyak = computed<boolean>(() => pilihanPemohon.value.length > 1)

/*
|--------------------------------------------------------------------------
| Department formulir ini
|--------------------------------------------------------------------------
| SATU FORMULIR, SATU DEPARTMENT -- pasangan aturan pemohon di atas, dan
| sama-sama ditegakkan server.
|
| Perlu pemilih tersendiri karena department menempel pada CLAIM, bukan pada
| orangnya: claim yang dibuat sebelum seseorang berpindah department tetap
| membawa department lamanya. Jadi satu pemohon pun bisa punya dua.
|
| Jarang terjadi, dan karena itu pemilihnya hanya muncul ketika memang
| terjadi. Pilihan yang isinya selalu satu bukan pilihan -- ia cuma satu
| kotak lagi yang harus dibaca untuk tahu bahwa ia tidak perlu dibaca.
*/
const departmentTerpilih = ref<number | null>(null)

/* Daftar sesudah disaring pemohonnya, sebelum disaring department-nya. */
const claimSepemohon = computed<ClaimLayak[]>(() =>
  pemohonTerpilih.value !== null
    ? claimLayak.value.filter(c => c.requester_id === pemohonTerpilih.value)
    : (pemohonBanyak.value ? [] : claimLayak.value),
)

/*
|--------------------------------------------------------------------------
| Cabang formulir ini
|--------------------------------------------------------------------------
| SATU FORMULIR, SATU CABANG -- ditegakkan server di syncClaims().
|
| Berdiri di antara pemohon dan department dengan alasan yang sama seperti
| department: cabang menempel pada CLAIM, bukan pada orangnya. Claim yang
| dibuat sebelum seseorang berpindah cabang tetap membawa cabang lamanya,
| jadi satu pemohon pun bisa punya dua.
|
| Dan seperti department, pemilihnya hanya muncul ketika memang terjadi.
| Pada keadaan biasa -- seorang pemohon dengan claim di satu cabang --
| cabangnya diturunkan tanpa satu pun kotak tambahan untuk dibaca.
*/
const cabangTerpilih = ref<number | null>(null)

const pilihanCabangClaim = computed(() => {
  const peta = new Map<number, string>()

  for (const c of claimSepemohon.value) {
    if (!peta.has(c.branch_id))
      peta.set(c.branch_id, c.branch ?? String(c.branch_id))
  }

  return Array.from(peta, ([value, title]) => ({ value, title }))
    .sort((a, b) => a.title.localeCompare(b.title))
})

const cabangClaimBanyak = computed<boolean>(() => pilihanCabangClaim.value.length > 1)

/*
| Daftar sesudah disaring cabangnya, sebelum disaring department-nya.
|
| Belum memilih cabang pada daftar yang memuat beberapa cabang berarti
| TIDAK ADA yang boleh dicentang -- bukan "semuanya boleh". Alasannya sama
| persis dengan penyaring pemohon dan department.
*/
const claimSecabang = computed<ClaimLayak[]>(() => {
  if (!cabangClaimBanyak.value)
    return claimSepemohon.value

  if (cabangTerpilih.value === null)
    return []

  return claimSepemohon.value.filter(c => c.branch_id === cabangTerpilih.value)
})

/*
| Cabang yang BERLAKU bagi dokumen ini, apa pun jalannya.
|
| Satu-satunya sumber kebenaran untuk form.branch dan untuk memilih angka
| kas kecil cabang mana yang ditampilkan. Diturunkan, bukan dipilih di
| kotak teratas -- kotak itu sekarang hanya memperlihatkan hasilnya.
*/
const cabangBerlaku = computed<number | null>(() => {
  if (cabangClaimBanyak.value)
    return cabangTerpilih.value

  return claimSepemohon.value[0]?.branch_id ?? null
})

const pilihanDepartment = computed(() => {
  const peta = new Map<number, string>()

  for (const c of claimSecabang.value) {
    if (!peta.has(c.department_id))
      peta.set(c.department_id, c.department ?? String(c.department_id))
  }

  return Array.from(peta, ([value, title]) => ({ value, title }))
    .sort((a, b) => a.title.localeCompare(b.title))
})

const departmentBanyak = computed<boolean>(() => pilihanDepartment.value.length > 1)

/*
| Daftar sesudah disaring department-nya juga.
|
| Belum memilih department pada daftar yang memuat beberapa department
| berarti TIDAK ADA yang boleh dicentang -- bukan "semuanya boleh".
| Dikembalikan daftar penuh, tombol Pilih Semua akan menandai claim lintas
| department yang pasti ditolak server. Alasannya sama persis dengan
| penyaring pemohon di atasnya.
*/
const claimSedepartment = computed<ClaimLayak[]>(() => {
  if (!departmentBanyak.value)
    return claimSecabang.value

  if (departmentTerpilih.value === null)
    return []

  return claimSecabang.value.filter(c => c.department_id === departmentTerpilih.value)
})

/*
| Penanda bahwa isian sedang DIISI PROGRAM, bukan oleh orangnya.
|
| Dideklarasikan di sini, jauh di atas tempat ia dipakai memuat dokumen,
| karena beberapa pengawas di bawah ini harus membacanya -- dan const tidak
| terangkat seperti var: dipakai sebelum barisnya dijalankan, yang terjadi
| bukan peringatan gaya melainkan galat saat berkasnya dimuat.
*/
const sedangMemuatDokumen = ref(false)

/*
|--------------------------------------------------------------------------
| Angka
|--------------------------------------------------------------------------
*/
const rupiah = (nilai: number | null | undefined): string =>
  new Intl.NumberFormat(LOCALE_ANGKA, { maximumFractionDigits: 0 }).format(Number(nilai ?? 0))

/*
| Status dokumen penahan, dalam kalimat pembacanya.
|
| "IN PROGRESS" dan "APPROVED" menjawab pertanyaan approval, bukan
| pertanyaan yang sedang ditanyakan di sini -- yang ditanyakan adalah kenapa
| uang ini belum boleh dipakai. Keduanya diterjemahkan ke jawaban itu.
*/
const statusTertahan = (status: string): string => {
  const kunci = String(status).toUpperCase() === 'APPROVED'
    ? 'heldApproved'
    : 'heldInProgress'

  return t(`pettyCash.form.${kunci}`)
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

/*
|--------------------------------------------------------------------------
| Pilihan cabang
|--------------------------------------------------------------------------
| Hanya cabang tempat akun ini boleh mengajukan -- bukan seluruh master
| cabang. Menawarkan cabang yang kas kecilnya tidak hidup hanya menghasilkan
| penolakan server sesudah formulirnya terlanjur terisi.
*/
const pilihanCabang = computed(() =>
  cabangSaya.value.map(p => ({
    value: p.branch_id,
    title: p.branch ?? String(p.branch_id),
  })))

/*
| Cabangnya TIDAK PERNAH diisi tangan lagi.
|
| Saat mengubah, memindahkan dokumen antar kas kecil berarti memindahkan
| beban plafonnya, dan itu bukan sunting biasa. Saat membuat, cabangnya
| diturunkan dari pemohon yang dipilih -- lihat cabangBerlaku.
|
| Dua kotak yang sama-sama menentukan cabang akan saling membantah: yang
| satu dari daftar cabang, yang lain dari claim pemohonnya. Maka yang
| boleh menentukan cuma satu, dan kotak teratas berpindah tugas menjadi
| penampil hasil.
*/
const cabangTerkunci = computed<boolean>(() => true)

/*
|--------------------------------------------------------------------------
| Daftar claim dan pilihannya
|--------------------------------------------------------------------------
*/
const claimTampil = computed<ClaimLayak[]>(() => {
  /* Penyaring pemohon dan department-nya ada di claimSedepartment. */
  const kata = cari.value.trim().toLowerCase()

  if (kata === '')
    return claimSedepartment.value

  return claimSedepartment.value.filter(c =>
    [c.claim_number, c.subject, c.requester, c.department]
      .some(nilai => String(nilai ?? '').toLowerCase().includes(kata)))
})

/*
|--------------------------------------------------------------------------
| Halaman pada daftar claim
|--------------------------------------------------------------------------
| Dipotong DI LAYAR, bukan dengan bertanya ulang ke server: seluruh claim
| yang layak sudah ada di tangan sejak awal -- jumlahnya memang terbatas
| plafon dan ambang nominal cabangnya -- jadi berpindah halaman tidak perlu
| menunggu apa pun.
|
| Itu sekaligus yang membuat pilihan tidak hilang saat berpindah halaman:
| yang dipotong hanya yang DIGAMBAR, sementara form.claim_ids tetap
| memegang seluruh pilihannya. Kalau barisnya diambil ulang per halaman,
| claim yang dipilih di halaman 1 tidak punya baris lagi untuk ditandai
| ketika orangnya kembali ke sana.
|--------------------------------------------------------------------------
*/
const halaman = ref(1)
const perHalaman = ref(10)

const totalHalaman = computed<number>(() =>
  Math.max(1, Math.ceil(claimTampil.value.length / perHalaman.value)))

const claimHalaman = computed<ClaimLayak[]>(() => {
  const mulai = (halaman.value - 1) * perHalaman.value

  return claimTampil.value.slice(mulai, mulai + perHalaman.value)
})

const rentangHalaman = computed<string>(() => {
  const jumlah = claimTampil.value.length

  if (jumlah === 0)
    return '0-0 of 0'

  const pertama = ((halaman.value - 1) * perHalaman.value) + 1
  const terakhir = Math.min(halaman.value * perHalaman.value, jumlah)

  return `${pertama}-${terakhir} of ${jumlah}`
})

/*
| Kembali ke halaman pertama setiap kali isinya berubah.
|
| Tanpa ini, mengetik pencarian sewaktu berada di halaman 3 menghasilkan
| daftar kosong yang terbaca seperti "tidak ada yang cocok", padahal
| hasilnya ada -- di halaman 1.
*/
watch([cari, claimLayak, perHalaman], () => {
  halaman.value = 1
})

/* Penjaga terakhir bila jumlah halamannya menyusut dari arah lain. */
watch(totalHalaman, batas => {
  if (halaman.value > batas)
    halaman.value = batas
})

/*
|--------------------------------------------------------------------------
| Rincian item tiap claim
|--------------------------------------------------------------------------
| Ditampilkan langsung, bukan di balik tombol bentangkan: yang sedang
| memilih claim butuh membandingkan isinya, dan membandingkan dua hal yang
| harus dibuka satu per satu bukan membandingkan.
|
| Tetapi dibatasi tiga baris. Claim belanja bulanan bisa berisi dua puluh
| baris, dan satu claim seperti itu di tengah daftar akan mendorong sembilan
| claim lainnya keluar layar -- daftarnya berhenti bisa dipandang sekaligus,
| yang justru satu-satunya alasan rinciannya ditaruh di sini.
*/
const RINCIAN_RINGKAS = 3

const rincianDibuka = ref<number[]>([])

const rincianTerbuka = (id: number): boolean => rincianDibuka.value.includes(id)

const rincianTampil = (c: ClaimLayak): RincianClaim[] =>
  rincianTerbuka(c.id) ? c.items : c.items.slice(0, RINCIAN_RINGKAS)

const sisaRincian = (c: ClaimLayak): number =>
  Math.max(0, c.items.length - RINCIAN_RINGKAS)

const alihkanRincian = (id: number): void => {
  rincianDibuka.value = rincianTerbuka(id)
    ? rincianDibuka.value.filter(satu => satu !== id)
    : [...rincianDibuka.value, id]
}

/*
| Daftar claimnya berganti -> bentangan rinciannya ikut ditutup. Id claim
| dari cabang sebelumnya tidak berarti apa-apa pada daftar yang baru, dan
| yang tertinggal adalah baris yang terbentang tanpa ada yang membukanya.
*/
watch(claimLayak, () => {
  rincianDibuka.value = []
})

watch(pemohonTerpilih, (baru, lama) => {
  /*
  | Hanya pergantian OLEH ORANGNYA yang mengosongkan pilihan. Pengisian dari
  | program -- daftar baru yang pemohonnya cuma satu, atau dokumen yang
  | sedang dimuat untuk disunting -- justru datang berbarengan dengan
  | pilihannya, dan mengosongkannya di situ berarti membuang isi dokumen yang
  | baru saja dibaca.
  */
  if (lama === null || baru === lama || sedangMemuatDokumen.value)
    return

  form.claim_ids = []
  cabangTerpilih.value = null
  departmentTerpilih.value = null
  halaman.value = 1
})

/*
| Ganti cabang mengosongkan pilihan, dengan alasan yang sama seperti ganti
| pemohon: yang tercentang berasal dari cabang sebelumnya dan pasti ditolak
| server. Department-nya ikut dikosongkan -- daftar department diturunkan
| dari claim yang sudah tersaring cabang, jadi pilihan lama bisa saja tidak
| ada lagi di daftar yang baru.
*/
watch(cabangTerpilih, (baru, lama) => {
  if (lama === null || baru === lama || sedangMemuatDokumen.value)
    return

  form.claim_ids = []
  departmentTerpilih.value = null
  halaman.value = 1
})

/*
| Cabang dokumennya mengikuti cabang yang berlaku.
|
| Satu arah, dan memang harus satu arah: form.branch adalah AKIBAT dari
| claim yang dipilih, bukan sebabnya. Sebelum ada pemohon yang dipilih ia
| null, dan tombol Simpan sudah menahannya lewat bolehSimpan.
*/
watch(cabangBerlaku, baru => {
  if (sedangUbah.value)
    return

  form.branch = baru
  terapkanMetaCabang(baru)
}, { immediate: false })

/*
| Ganti department mengosongkan pilihan, dengan alasan yang sama seperti
| ganti pemohon: yang tercentang berasal dari department sebelumnya.
*/
watch(departmentTerpilih, (baru, lama) => {
  if (lama === null || baru === lama || sedangMemuatDokumen.value)
    return

  form.claim_ids = []
  halaman.value = 1
})

const keteranganClaim = computed<string>(() => {
  const berambang = kasKecil.claim_threshold > 0

  const kunci = cakupanClaim.value === 'OWN'
    ? (berambang ? 'claimsHintThreshold' : 'claimsHint')
    : (berambang ? 'claimsTeamHintThreshold' : 'claimsTeamHint')

  return t(`pettyCash.form.${kunci}`, { threshold: rupiah(kasKecil.claim_threshold) })
})

const terpilih = (id: number): boolean => form.claim_ids.includes(id)

const totalDipilih = computed<number>(() =>
  claimLayak.value
    .filter(c => form.claim_ids.includes(c.id))
    .reduce((jumlah, c) => jumlah + Number(c.amount), 0))

/*
| Yang dipakai saldo TERSEDIA, bukan saldo buku: saldo buku dikurangi dokumen
| petty cash lain yang sedang berjalan di cabang itu. Itulah angka yang
| menentukan pengajuan ini lolos atau tertahan saat diajukan nanti, jadi
| itulah angka yang harus terlihat sekarang -- memperlihatkan saldo buku
| berarti menjanjikan uang yang sudah ditunggu orang lain.
*/
const saldoSesudah = computed<number>(() => kasKecil.available - totalDipilih.value)

/*
| Penahan di layar HANYA berlaku bagi yang boleh melihat saldonya.
|
| Bagi pemohon, penahannya ada di server saat ia mengajukan -- dan pesannya
| sengaja tanpa angka. Menahan di sini atas angka yang tidak pernah dikirim
| berarti menahan setiap pilihan: kasKecil.available-nya nol selamanya.
*/
const melebihiSaldo = computed<boolean>(() =>
  kasKecil.bolehLihat && totalDipilih.value > kasKecil.available)

/*
|--------------------------------------------------------------------------
| Batas total satu dokumen
|--------------------------------------------------------------------------
|
| Beda sifat dari penahan saldo di atas, dan itu sebabnya ia berdiri
| sendiri: penahan saldo hanya berlaku bagi yang boleh melihat saldo,
| sedangkan batas ini berlaku bagi semua orang -- angkanya memang bukan
| rahasia.
|
| Nol berarti batasnya dimatikan lewat config. Diperiksa, bukan diabaikan:
| tanpa pemeriksaan itu, nol akan terbaca sebagai "tidak ada ruang sama
| sekali" dan setiap claim menjadi tidak bisa dicentang.
*/
const adaBatas = computed<boolean>(() => kasKecil.maxTotal > 0)

const sisaRuang = computed<number>(() =>
  adaBatas.value ? kasKecil.maxTotal - totalDipilih.value : Number.POSITIVE_INFINITY)

const melebihiBatas = computed<boolean>(() =>
  adaBatas.value && totalDipilih.value > kasKecil.maxTotal)

/*
| Claim yang masih muat di sisa ruangnya.
|
| Yang sudah tercentang SELALU dianggap muat -- kalau tidak, claim yang
| membuat totalnya mentok akan ikut terkunci dan orangnya tidak bisa lagi
| mencabutnya. Satu-satunya jalan keluar dari keadaan penuh adalah
| mencabut pilihan, jadi jalan itu tidak boleh ditutup.
*/
const muat = (c: ClaimLayak): boolean =>
  terpilih(c.id) || !adaBatas.value || Number(c.amount) <= sisaRuang.value

/*
| Masih ada baris tampil yang belum tercentang dan masih muat.
|
| Dipakai tombol Pilih Semua untuk tahu kapan ia sudah tidak bisa
| menambah apa pun lagi. Tanpa ini tombolnya menjadi mati rasa: ditekan,
| tidak ada yang berubah, dan tidak ada keterangan apa pun.
*/
const adaYangMasihMuat = computed<boolean>(() =>
  claimTampil.value.some(c => !terpilih(c.id)
    && (!adaBatas.value || Number(c.amount) <= sisaRuang.value)))

/*
| Berapa baris yang dilewati pada penekanan Pilih Semua terakhir.
|
| Disimpan supaya bisa DIKATAKAN. Memilih 3 dari 10 baris tanpa penjelasan
| apa pun terbaca sebagai layar yang rusak, bukan sebagai batas yang
| sedang bekerja.
*/
const terlewatSaatPilihSemua = ref(0)

/*
| Pilih semua berlaku pada BARIS YANG SEDANG TAMPIL, bukan seluruh daftar.
|
| Begitu pencariannya aktif, "semua" yang dimaksud orang adalah yang ada di
| depan matanya. Menandai baris yang tersembunyi di balik pencarian berarti
| menambahkan claim yang tidak pernah ia lihat ke dalam dokumen yang ia
| tandatangani.
|
| Sebaliknya, mengosongkan pun hanya mencabut yang tampil -- pilihan yang
| dibuat sebelum pencarian diketik tidak ikut hilang.
*/
const idTampil = computed<number[]>(() => claimTampil.value.map(c => c.id))

const jumlahTampilTerpilih = computed<number>(() =>
  idTampil.value.filter(id => form.claim_ids.includes(id)).length)

const semuaTampilTerpilih = computed<boolean>(() =>
  idTampil.value.length > 0 && jumlahTampilTerpilih.value === idTampil.value.length)

const sebagianTampilTerpilih = computed<boolean>(() =>
  jumlahTampilTerpilih.value > 0 && !semuaTampilTerpilih.value)

/*
| Tombolnya punya dua arti, dan mana yang berlaku ditentukan di sini.
|
| Mengosongkan bila semuanya sudah tercentang -- atau bila tidak ada lagi
| yang muat. Yang kedua itu yang penting: pada keadaan penuh, "pilih semua"
| tidak punya pekerjaan apa pun, dan tombol yang tidak punya pekerjaan
| lebih baik berpindah tugas daripada diam.
*/
const modeKosongkan = computed<boolean>(() =>
  jumlahTampilTerpilih.value > 0
  && (semuaTampilTerpilih.value || !adaYangMasihMuat.value))

const alihkanSemua = (): void => {
  terlewatSaatPilihSemua.value = 0

  if (modeKosongkan.value) {
    form.claim_ids = form.claim_ids.filter(id => !idTampil.value.includes(id))

    return
  }

  /*
  | DARI ATAS KE BAWAH, berhenti pada yang tidak muat lalu lanjut ke
  | bawahnya. Urutannya mengikuti claimTampil -- urutan yang sama dengan
  | yang dilihat orangnya, supaya hasil pilihannya bisa ia telusuri sendiri
  | dari atas tabel.
  |
  | Yang kecil di bawah tetap diambil walau yang besar di atasnya dilewati.
  | Alternatifnya -- berhenti total pada penolakan pertama -- menyisakan
  | ruang kosong yang sebenarnya masih bisa dipakai.
  */
  const gabungan = new Set<number>(form.claim_ids)
  let total = totalDipilih.value
  let dilewati = 0

  claimTampil.value.forEach(c => {
    if (gabungan.has(c.id))
      return

    const nominal = Number(c.amount)

    if (adaBatas.value && total + nominal > kasKecil.maxTotal) {
      dilewati += 1

      return
    }

    gabungan.add(c.id)
    total += nominal
  })

  form.claim_ids = Array.from(gabungan)
  terlewatSaatPilihSemua.value = dilewati
}

const alihkanSatu = (id: number): void => {
  terlewatSaatPilihSemua.value = 0

  if (terpilih(id)) {
    form.claim_ids = form.claim_ids.filter(satu => satu !== id)

    return
  }

  /*
  | Penahan kedua, dan memang bukan yang pertama.
  |
  | Kotak centangnya sudah dimatikan untuk baris yang tidak muat, tetapi
  | SELURUH barisnya bisa diklik -- dan tr yang dimatikan tidak ada. Tanpa
  | baris ini, mengklik badan baris tetap menambahkannya.
  */
  const claim = claimLayak.value.find(c => c.id === id)

  if (claim && adaBatas.value && Number(claim.amount) > sisaRuang.value)
    return

  form.claim_ids = [...form.claim_ids, id]
}

const kosongkanPilihan = (): void => {
  form.claim_ids = []
  terlewatSaatPilihSemua.value = 0
}

const bolehSimpan = computed<boolean>(() =>
  !!form.branch
  && !!form.date
  && form.subject.trim().length > 0
  && form.claim_ids.length > 0
  && !melebihiSaldo.value
  && !melebihiBatas.value
  && !menyimpan.value)

/*
|--------------------------------------------------------------------------
| Memuat
|--------------------------------------------------------------------------
*/
/*
| Pilihan cabangnya dari /my-branches, BUKAN /my-ceilings.
|
| my-ceilings membawa saldo dan karena itu menuntut petty_cash.view_balance
| -- pemohon akan menerima daftar kosong dari sana dan formulirnya tidak
| punya satu pun cabang untuk dipilih, tanpa satu pun pesan yang menjelaskan
| sebabnya.
*/
const muatCabang = async (): Promise<void> => {
  try {
    const { data } = await axios.get(`${ENDPOINT}/my-branches`, {
      headers: { Accept: 'application/json' },
    })

    cabangSaya.value = (data?.data ?? []) as CabangSaya[]
  }
  catch {
    cabangSaya.value = []
  }
}

/*
| Keadaan kas kecil dan cakupan claim, dari meta jawaban eligible-claims.
|
| Dipisahkan dari muatClaim bukan demi rapi melainkan demi terbaca: yang di
| sana urusan memuat daftar, yang di sini urusan membaca keadaan, dan
| keduanya tidak saling membutuhkan selain lewat satu objek ini.
*/
const terapkanMeta = (meta: Record<string, unknown>): void => {
  /*
   * Ambang nominal per claim selalu dikirim: itu aturan yang berlaku pada
   * claim-nya sendiri, dan pemohon memang perlu tahu claim sebesar apa
   * yang lewat kas kecil. Saldonya yang tidak.
   */
  kasKecil.claim_threshold = Number(meta.claim_threshold ?? 0)
  kasKecil.maxTotal = Number(meta.max_document_total ?? 0)

  kasKecil.bolehLihat = meta.can_view_balance === true
  kasKecil.available = Number(meta.available ?? 0)
  kasKecil.held = Number(meta.held ?? 0)
  kasKecil.heldCount = Number(meta.held_count ?? 0)
  kasKecil.heldDocuments = Array.isArray(meta.held_documents)
    ? meta.held_documents as DokumenTertahan[]
    : []

  cakupanClaim.value = meta.claim_scope === 'BRANCH' || meta.claim_scope === 'DEPARTMENT'
    ? meta.claim_scope
    : 'OWN'

  /*
  | Keadaan TIAP cabang disimpan, bukan hanya yang sedang berlaku.
  |
  | Ambang per claim, saldo, dan dana tertahan berbeda di tiap cabang.
  | Daftar lintas cabang karena itu tidak punya satu angka yang benar --
  | yang benar baru diketahui sesudah pemohonnya dipilih. Menyimpannya di
  | sini membuat pergantian pemohon tidak perlu memanggil server lagi.
  */
  metaCabang.value = Array.isArray(meta.branches)
    ? meta.branches as MetaCabang[]
    : []

  terapkanMetaCabang(cabangBerlaku.value)
}

/*
| Pada mode BUAT, cabangnya sengaja tidak disebut.
|
| Server lalu mengembalikan claim dari seluruh cabang tempat akun ini boleh
| mengajukan, sehingga daftar pemohonnya melintasi cabang. Bagi PIC satu
| cabang hasilnya sama saja dengan sebelumnya -- daftarnya memang cuma
| berisi cabang itu.
|
| Pada mode UBAH cabangnya tetap disebut: di sana cabangnya sudah tertentu
| dan terkunci, dan menawarkan claim cabang lain hanya mengundang pilihan
| yang pasti ditolak.
*/
const muatClaim = async (): Promise<void> => {
  if (sedangUbah.value && !form.branch) {
    claimLayak.value = []

    return
  }

  memuatClaim.value = true

  try {
    const { data } = await axios.get(`${ENDPOINT}/eligible-claims`, {
      headers: { Accept: 'application/json' },
      params: {
        /* undefined, bukan null: axios membuang kunci yang undefined,
         * sementara null ikut terkirim sebagai "branch=" dan gagal
         * validasi integer di server. */
        branch: sedangUbah.value ? form.branch : undefined,

        /*
         * Pada mode ubah, claim yang SUDAH terpakai dokumen ini sendiri
         * harus ikut ditawarkan -- tanpa ini daftarnya terbuka kosong dan
         * pilihan yang sudah tersimpan tidak punya baris untuk ditandai.
         */
        petty_cash_id: sedangUbah.value ? props.publicId : undefined,
      },
    })

    claimLayak.value = ((data?.data ?? []) as ClaimLayak[])
      .map(c => ({ ...c, items: c.items ?? [] }))

    /*
     * Satu-satunya pemohon di daftar tidak perlu dipilih. Yang lebih dari
     * satu dibiarkan kosong supaya PIC menyatakannya dengan sengaja --
     * memilihkan yang pertama berarti memilihkan orang yang kebetulan paling
     * tua claim-nya.
     */
    if (!sedangMemuatDokumen.value) {
      pemohonTerpilih.value = pilihanPemohon.value.length === 1
        ? pilihanPemohon.value[0].value
        : null

      /*
       * Dibaca SESUDAH pemohonnya disetel: pilihan department diturunkan
       * dari daftar yang sudah tersaring pemohon, jadi membacanya lebih
       * dahulu akan menghitung department milik orang lain juga.
       */
      departmentTerpilih.value = pilihanDepartment.value.length === 1
        ? pilihanDepartment.value[0].value
        : null
    }

    terapkanMeta((data?.meta ?? {}) as Record<string, unknown>)
  }
  catch (error: unknown) {
    claimLayak.value = []

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('pettyCash.form.noEligible')),
    })
  }
  finally {
    memuatClaim.value = false
  }
}

/*
| Mengganti cabang membuang pilihannya: claim milik cabang lain pasti
| ditolak server, dan penolakan itu baru datang setelah formulirnya penuh.
|
| Tidak berlaku saat memuat dokumen pada mode ubah -- di sana cabangnya
| memang baru terisi untuk pertama kali, dan pilihannya menyusul.
*/
watch(() => form.branch, async () => {
  if (sedangMemuatDokumen.value)
    return

  /*
  | Di mode BUAT, form.branch adalah AKIBAT dari pemohon yang dipilih --
  | bukan sebabnya. Memuat ulang di sini akan melingkar: muat mengubah
  | daftar, daftar mengubah cabang, cabang memuat lagi. Pengosongan
  | pilihannya sudah ditangani pengawas pemohon dan cabang di atas.
  */
  if (!sedangUbah.value)
    return

  form.claim_ids = []

  await muatClaim()
})

const muatDokumen = async (): Promise<void> => {
  sedangMemuatDokumen.value = true
  memuat.value = true

  try {
    const { data } = await axios.get(`${ENDPOINT}/${props.publicId}`, {
      headers: { Accept: 'application/json' },
    })

    const d = data?.data ?? {}

    nomorDokumen.value = String(d.petty_cash_number ?? '')
    form.branch = Number(d.branch_id ?? 0) || null
    form.date = String(d.date ?? '').slice(0, 10)
    form.subject = String(d.subject ?? '')
    form.notes = String(d.notes ?? '')

    await muatClaim()

    /* Pilihannya disetel SESUDAH daftarnya ada, supaya barisnya bisa ditandai. */
    form.claim_ids = ((d.claims ?? []) as ClaimTersimpan[])
      .map(c => Number(c.claim_id))
      .filter(id => id > 0)

    /*
     * Pemohonnya diturunkan dari isinya, bukan dari dokumennya: yang
     * dibutuhkan penyaring daftar adalah id pemohon claim, dan itu sudah ada
     * di baris claim yang baru saja dimuat.
     */
    const pertama = claimLayak.value.find(c => form.claim_ids.includes(c.id))

    pemohonTerpilih.value = pertama?.requester_id ?? null
    departmentTerpilih.value = pertama?.department_id ?? null
  }
  catch (error: unknown) {
    gagalMuat.value = true

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('pettyCash.detail.loadFailed')),
    })
  }
  finally {
    memuat.value = false
    sedangMemuatDokumen.value = false
  }
}

/*
|--------------------------------------------------------------------------
| Menyimpan
|--------------------------------------------------------------------------
*/
const simpan = async (): Promise<void> => {
  if (!bolehSimpan.value)
    return

  const konfirmasi = await showConfirmAlert({
    title: sedangUbah.value
      ? t('pettyCash.form.updateConfirm.title')
      : t('pettyCash.form.saveConfirm.title'),
    text: sedangUbah.value
      ? t('pettyCash.form.updateConfirm.text', { nomor: nomorDokumen.value })
      : t('pettyCash.form.saveConfirm.text'),
    confirmButtonText: sedangUbah.value
      ? t('pettyCash.form.updateConfirm.button')
      : t('pettyCash.form.saveConfirm.button'),
    cancelButtonText: t('common.actions.cancel'),
  })

  if (!konfirmasi?.isConfirmed)
    return

  menyimpan.value = true

  try {
    /*
     * Penahan satu layar, sama seperti FPU. Loading di tombolnya saja tidak
     * cukup: formulir ini panjang, tombolnya sering sudah tergulung keluar
     * layar saat ditekan, dan sisa halamannya tetap bisa disentuh -- claim
     * dicentang ulang, cabang diganti, Simpan ditekan dua kali. Yang
     * menutupi layar menjawab ketiganya sekaligus.
     */
    showLoadingAlert(
      t('common.alert.processing'),
      t('common.alert.pleaseWait'),
    )

    const muatan = {
      date: form.date,
      subject: form.subject.trim(),
      notes: form.notes.trim() || null,
      claim_ids: form.claim_ids,
    }

    const jawaban = sedangUbah.value
      ? await axios.put(`${ENDPOINT}/${props.publicId}`, muatan, {
        headers: { Accept: 'application/json' },
      })
      : await axios.post(ENDPOINT, { ...muatan, branch: form.branch }, {
        headers: { Accept: 'application/json' },
      })

    /*
     * Status 2xx saja tidak membuktikan dokumennya tersimpan -- lihat
     * pastikanDokumenTersimpan(). Diperiksa SEBELUM halaman berpindah:
     * kalau belum terbukti, lebih baik tetap di sini dengan pilihan claim
     * yang masih utuh daripada kembali ke daftar lalu mencari dokumen yang
     * ternyata tidak ada.
     */
    pastikanDokumenTersimpan(jawaban)

    closeAlert()

    queueToast('success', {
      title: t('common.alert.success'),
      text: getApiSuccessMessage(
        jawaban,
        sedangUbah.value
          ? t('pettyCash.form.updated')
          : t('pettyCash.form.saved'),
      ),
    })

    await router.replace(LIST_PATH)
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(
        error,
        sedangUbah.value
          ? t('pettyCash.form.updateFailed')
          : t('pettyCash.form.saveFailed'),
      ),
    })
  }
  finally {
    menyimpan.value = false
  }
}

const kembali = async (): Promise<void> => {
  await router.replace(LIST_PATH)
}

onMounted(async () => {
  await permissionStore.loadPermissions()

  memeriksaIzin.value = false

  if (!izinnya.value)
    return

  await muatCabang()

  if (sedangUbah.value) {
    await muatDokumen()

    return
  }

  /*
  | Daftarnya dimuat langsung, tanpa menyetel cabang lebih dulu.
  |
  | Dahulu baris ini mengisi form.branch, dan pengawasnya yang memanggil
  | muatClaim. Sekarang cabangnya diturunkan DARI daftar, jadi daftarnya
  | yang harus datang lebih dahulu.
  */
  await muatClaim()
})
</script>

<template>
  <div>
    <!-- Memeriksa izin -->
    <div
      v-if="memeriksaIzin"
      class="d-flex justify-center align-center"
      style="min-block-size: 300px;"
    >
      <VProgressCircular indeterminate />
    </div>

    <!-- Tidak berizin -->
    <VCard v-else-if="!izinnya">
      <VCardText class="text-center py-12">
        <VIcon
          icon="tabler-lock"
          size="48"
          class="mb-3 text-disabled"
        />

        <div class="text-body-1">
          {{ t('pettyCash.noAccess') }}
        </div>

        <VBtn
          variant="tonal"
          class="text-none mt-4"
          @click="kembali"
        >
          {{ t('pettyCash.form.back') }}
        </VBtn>
      </VCardText>
    </VCard>

    <template v-else>
      <!--
        ============================================================
        KEPALA HALAMAN
        ============================================================
      -->
      <VCard class="mb-4">
        <VCardText class="d-flex align-center flex-wrap gap-4">
          <div class="flex-grow-1">
            <div class="text-h5">
              {{ sedangUbah ? t('pettyCash.form.editTitle') : t('pettyCash.form.createTitle') }}
            </div>

            <div class="text-body-2 text-medium-emphasis mt-1">
              {{ sedangUbah && nomorDokumen
                ? nomorDokumen
                : t('pettyCash.form.createSubtitle') }}
            </div>
          </div>

          <VBtn
            variant="tonal"
            color="secondary"
            class="text-none"
            prepend-icon="tabler-arrow-left"
            @click="kembali"
          >
            {{ t('pettyCash.form.back') }}
          </VBtn>
        </VCardText>
      </VCard>

      <VProgressLinear
        v-if="memuat"
        indeterminate
        color="primary"
        class="mb-4"
      />

      <VAlert
        v-if="gagalMuat"
        type="error"
        variant="tonal"
        class="mb-4"
      >
        {{ t('pettyCash.detail.loadFailed') }}
      </VAlert>

      <template v-else>
        <!--
          ============================================================
          KETERANGAN FORMULIR
          ============================================================
        -->
        <VCard class="mb-4">
          <VCardItem>
            <VCardTitle class="text-body-1 font-weight-medium">
              {{ t('pettyCash.form.sectionDocument') }}
            </VCardTitle>
          </VCardItem>

          <VDivider />

          <VCardText>
            <VRow>
              <VCol
                cols="12"
                md="4"
              >
                <!--
                  Penampil, bukan pemilih.

                  Saat membuat, isinya diturunkan dari pemohon yang dipilih
                  di bawah; saat mengubah, ia terkunci. Dua kotak yang
                  sama-sama menentukan cabang akan saling membantah, jadi
                  yang boleh menentukan cuma satu -- dan di formulir ini
                  yang menentukan claim-nya.

                  Tetap ditampilkan, bukan disembunyikan: cabang adalah
                  bagian dari identitas dokumennya dan ikut ke nomornya.
                  Yang menandatangani perlu melihatnya sebelum menyimpan.
                -->
                <VSelect
                  v-model="form.branch"
                  :items="pilihanCabang"
                  :label="labelWajib('pettyCash.form.branch')"
                  :disabled="cabangTerkunci"
                  :placeholder="t('pettyCash.form.branchFromRequesterEmpty')"
                  persistent-placeholder
                  density="comfortable"
                  prepend-inner-icon="tabler-building"
                  :hint="sedangUbah
                    ? t('pettyCash.form.branchLocked')
                    : t('pettyCash.form.branchFromRequester')"
                  persistent-hint
                />
              </VCol>

              <VCol
                cols="12"
                md="4"
              >
                <AppDateTimePicker
                  v-model="form.date"
                  :label="labelWajib('pettyCash.form.date')"
                  density="comfortable"
                  hide-details
                  :config="{ dateFormat: 'Y-m-d', position: 'below' }"
                />
              </VCol>

              <VCol
                cols="12"
                md="4"
              >
                <VTextField
                  v-model="form.subject"
                  :label="labelWajib('pettyCash.form.subject')"
                  density="comfortable"
                  prepend-inner-icon="tabler-file-text"
                  hide-details
                />
              </VCol>

              <VCol cols="12">
                <VTextarea
                  v-model="form.notes"
                  rows="2"
                  auto-grow
                  :label="t('pettyCash.form.notes')"
                  density="comfortable"
                  hide-details
                />
              </VCol>
            </VRow>
          </VCardText>
        </VCard>

        <!--
          ============================================================
          CLAIM YANG DIBAYAR
          ============================================================
        -->
        <VCard class="mb-4">
          <VCardItem>
            <VCardTitle class="text-body-1 font-weight-medium">
              {{ labelWajib('pettyCash.form.claims') }}
            </VCardTitle>

            <!--
              Ambang nominalnya disebut dengan angka begitu cabangnya dipilih.
              Itulah yang menjelaskan kenapa sebagian claim tidak ada di daftar
              ini -- dan tanpa angkanya, kalimat "tidak melebihi ambang cabang"
              menyuruh orang mencari ambang itu entah ke mana.
            -->
            <VCardSubtitle class="text-wrap mt-1">
              {{ keteranganClaim }}
            </VCardSubtitle>
          </VCardItem>

          <VDivider />

          <!--
            Angka berdampingan sebagai kotak tersendiri, bukan deretan teks di
            pojok kanan seperti dahulu -- di dalam modal ketiganya berdesakan
            sampai tidak terbaca mana yang mana.

            BERAPA KOTAKNYA BERGANTUNG SIAPA YANG MEMBUKA. Pemohon melihat dua
            yang memang urusannya: berapa claim yang ia pilih dan berapa
            totalnya. Pemegang kas kecil melihat dua lagi -- saldo tersedia
            dan sisanya sesudah ini -- karena dialah yang harus tahu kasnya
            cukup atau tidak.
          -->
          <VCardText>
            <VRow class="mb-1">
              <VCol
                v-if="kasKecil.bolehLihat"
                cols="12"
                sm="3"
              >
                <div class="pc-stat">
                  <div class="text-caption text-medium-emphasis">
                    {{ t('pettyCash.form.availableBalance') }}
                  </div>

                  <div class="text-h6 mt-1">
                    {{ rupiah(kasKecil.available) }}
                  </div>

                  <!--
                    Angka di atas lebih kecil daripada isi kas selama ada
                    formulir yang sedang berjalan. Tanpa penanda ini,
                    selisihnya terbaca sebagai uang yang sudah keluar.

                    Yang tampil hanya satu baris. Rinciannya -- nomor dokumen
                    dan status masing-masing -- dibuka kalau ditanyakan:
                    satu formulir bisa ditahan sepuluh dokumen, dan sepuluh
                    kalimat di dalam kotak statistik bukan lagi statistik.
                  -->
                  <VMenu
                    v-if="kasKecil.held > 0"
                    location="bottom start"
                    :close-on-content-click="false"
                  >
                    <template #activator="{ props: aktivator }">
                      <button
                        v-bind="aktivator"
                        type="button"
                        class="pc-tertahan"
                      >
                        <VIcon
                          icon="tabler-lock"
                          size="14"
                        />

                        <span>{{ t('pettyCash.form.heldShort', {
                          amount: rupiah(kasKecil.held),
                          count: kasKecil.heldCount,
                        }) }}</span>

                        <VIcon
                          icon="tabler-chevron-down"
                          size="14"
                        />
                      </button>
                    </template>

                    <VCard min-width="320">
                      <VCardItem class="pb-2">
                        <VCardTitle class="text-body-2 font-weight-medium">
                          {{ t('pettyCash.form.heldTitle') }}
                        </VCardTitle>

                        <VCardSubtitle class="text-caption">
                          {{ t('pettyCash.form.heldExplain') }}
                        </VCardSubtitle>
                      </VCardItem>

                      <VDivider />

                      <VList
                        density="compact"
                        class="py-1"
                      >
                        <VListItem
                          v-for="dok in kasKecil.heldDocuments"
                          :key="dok.number"
                        >
                          <VListItemTitle class="text-body-2">
                            {{ dok.number }}
                          </VListItemTitle>

                          <VListItemSubtitle class="text-caption">
                            {{ statusTertahan(dok.status) }}
                          </VListItemSubtitle>

                          <template #append>
                            <span class="text-body-2 font-weight-medium">
                              {{ rupiah(dok.amount) }}
                            </span>
                          </template>
                        </VListItem>
                      </VList>
                    </VCard>
                  </VMenu>
                </div>
              </VCol>

              <VCol
                cols="12"
                :sm="kasKecil.bolehLihat ? 3 : 6"
              >
                <div class="pc-stat">
                  <div class="text-caption text-medium-emphasis">
                    {{ t('pettyCash.form.claimCount') }}
                  </div>

                  <div class="text-h6 mt-1">
                    {{ form.claim_ids.length }}
                  </div>
                </div>
              </VCol>

              <VCol
                cols="12"
                :sm="kasKecil.bolehLihat ? 3 : 6"
              >
                <div class="pc-stat">
                  <div class="text-caption text-medium-emphasis">
                    {{ t('pettyCash.form.totalSelected') }}
                  </div>

                  <div
                    class="text-h6 mt-1"
                    :class="melebihiBatas ? 'text-error' : ''"
                  >
                    {{ rupiah(totalDipilih) }}
                  </div>

                  <!--
                    Sisa ruangnya duduk tepat di bawah angka yang ia batasi,
                    bukan di kartu tersendiri. Yang sedang memilih claim
                    membaca totalnya lalu bertanya "masih boleh berapa lagi"
                    -- dan jawabannya sebaiknya ada di tempat ia bertanya.
                  -->
                  <div
                    v-if="adaBatas"
                    class="text-caption mt-1"
                    :class="melebihiBatas ? 'text-error' : 'text-medium-emphasis'"
                  >
                    {{ t('pettyCash.form.roomLeft', {
                      amount: rupiah(Math.max(sisaRuang, 0)),
                      max: rupiah(kasKecil.maxTotal),
                    }) }}
                  </div>
                </div>
              </VCol>

              <VCol
                v-if="kasKecil.bolehLihat"
                cols="12"
                sm="3"
              >
                <div
                  class="pc-stat"
                  :class="melebihiSaldo ? 'pc-stat--bahaya' : ''"
                >
                  <div class="text-caption text-medium-emphasis">
                    {{ t('pettyCash.form.balanceAfter') }}
                  </div>

                  <div
                    class="text-h6 mt-1"
                    :class="melebihiSaldo ? 'text-error' : ''"
                  >
                    {{ rupiah(saldoSesudah) }}
                  </div>
                </div>
              </VCol>
            </VRow>

            <VAlert
              v-if="melebihiBatas"
              type="error"
              variant="tonal"
              density="compact"
              class="mb-4"
            >
              {{ t('pettyCash.form.overMaxTotal', {
                total: rupiah(totalDipilih),
                max: rupiah(kasKecil.maxTotal),
                over: rupiah(totalDipilih - kasKecil.maxTotal),
              }) }}
            </VAlert>

            <!--
              Pilih Semua yang berhenti di tengah jalan WAJIB berbicara.
              Tanpa kalimat ini, 3 baris tercentang dari 10 terbaca sebagai
              layar yang rusak -- bukan sebagai batas yang sedang bekerja.
            -->
            <VAlert
              v-if="terlewatSaatPilihSemua > 0 && !melebihiBatas"
              type="info"
              variant="tonal"
              density="compact"
              class="mb-4"
            >
              {{ t('pettyCash.form.selectAllStopped', {
                count: terlewatSaatPilihSemua,
                max: rupiah(kasKecil.maxTotal),
              }) }}
            </VAlert>

            <VAlert
              v-if="melebihiSaldo"
              type="error"
              variant="tonal"
              density="compact"
              class="mb-4"
            >
              {{ t('pettyCash.form.overBalance') }}
            </VAlert>

            <!--
              Bagi yang tidak boleh melihat saldo, penahannya baru bekerja di
              server saat dokumennya DIAJUKAN. Disebutkan di sini supaya
              penolakan itu tidak datang sebagai kejutan -- dan tanpa angka,
              karena angkanya memang yang disembunyikan.
            -->
            <VAlert
              v-if="!kasKecil.bolehLihat && form.claim_ids.length > 0"
              type="info"
              variant="tonal"
              density="compact"
              class="mb-4"
            >
              {{ t('pettyCash.form.balanceCheckedOnSubmit') }}
            </VAlert>

            <!--
              Pemohonnya, bila daftarnya memuat lebih dari satu orang.

              Ditaruh di atas pencarian, bukan di sampingnya: ia bukan
              penyaring kenyamanan melainkan pernyataan tentang formulir ini
              milik siapa, dan urutan membacanya memang lebih dulu.
            -->
            <template v-if="pemohonBanyak">
              <VAlert
                type="info"
                variant="tonal"
                density="compact"
                class="mb-3"
              >
                {{ t('pettyCash.form.oneRequesterRule') }}
              </VAlert>

              <!--
                VAutocomplete, bukan VSelect: daftar pemohon bisa panjang
                -- ia memuat orang dari SELURUH cabang yang boleh diajukan
                PIC ini. Menggulung puluhan nama jauh lebih lambat daripada
                mengetik tiga huruf namanya.

                Nama cabangnya ada di dalam title, jadi "samarinda" pun
                bisa diketik untuk menemukan orangnya.
              -->
              <VAutocomplete
                v-model="pemohonTerpilih"
                :items="pilihanPemohon"
                :label="labelWajib('pettyCash.form.requester')"
                :placeholder="t('pettyCash.form.requesterPlaceholder')"
                persistent-placeholder
                density="comfortable"
                variant="outlined"
                clearable
                auto-select-first
                :no-data-text="t('pettyCash.form.noRequesterMatch')"
                hide-details
                class="mb-3"
                style="max-inline-size: 420px;"
              />
            </template>

            <!--
              Pemilih cabang, muncul hanya bila claim pemohonnya memang
              tersebar di lebih dari satu cabang -- keadaan yang timbul dari
              claim lama yang dibuat sebelum orangnya berpindah cabang.
              Lihat alasannya di deklarasi cabangTerpilih.
            -->
            <template v-if="cabangClaimBanyak">
              <VAlert
                type="info"
                variant="tonal"
                density="compact"
                class="mb-3"
              >
                {{ t('pettyCash.form.oneBranchRule') }}
              </VAlert>

              <VAutocomplete
                v-model="cabangTerpilih"
                :items="pilihanCabangClaim"
                :label="labelWajib('pettyCash.form.branch')"
                :placeholder="t('pettyCash.form.branchPlaceholder')"
                persistent-placeholder
                density="comfortable"
                variant="outlined"
                clearable
                auto-select-first
                hide-details
                class="mb-3"
                style="max-inline-size: 420px;"
              />
            </template>

            <!--
              Pemilih department, muncul hanya bila claim pemohonnya memang
              tersebar di lebih dari satu department. Lihat alasannya di
              deklarasi departmentTerpilih.
            -->
            <template v-if="departmentBanyak">
              <VAlert
                type="info"
                variant="tonal"
                density="compact"
                class="mb-3"
              >
                {{ t('pettyCash.form.oneDepartmentRule') }}
              </VAlert>

              <VAutocomplete
                v-model="departmentTerpilih"
                :items="pilihanDepartment"
                :label="labelWajib('pettyCash.form.department')"
                :placeholder="t('pettyCash.form.departmentPlaceholder')"
                persistent-placeholder
                auto-select-first
                density="comfortable"
                variant="outlined"
                clearable
                hide-details
                class="mb-3"
                style="max-inline-size: 360px;"
              />
            </template>

            <!-- Pencarian + pilih semua -->
            <div class="d-flex align-center flex-wrap gap-3 mb-3">
              <VTextField
                v-model="cari"
                :placeholder="t('pettyCash.form.searchClaim')"
                density="compact"
                prepend-inner-icon="tabler-search"
                clearable
                hide-details
                style="max-inline-size: 320px;"
              />

              <VSpacer />

              <VBtn
                variant="tonal"
                size="small"
                class="text-none"
                :disabled="idTampil.length === 0 || (!modeKosongkan && !adaYangMasihMuat)"
                :prepend-icon="modeKosongkan ? 'tabler-square-off' : 'tabler-checkbox'"
                @click="alihkanSemua"
              >
                {{ modeKosongkan
                  ? t('pettyCash.form.unselectAll', { count: jumlahTampilTerpilih })
                  : t('pettyCash.form.selectAll', { count: idTampil.length }) }}
              </VBtn>

              <VBtn
                variant="text"
                size="small"
                color="secondary"
                class="text-none"
                :disabled="form.claim_ids.length === 0"
                @click="kosongkanPilihan"
              >
                {{ t('pettyCash.form.clearSelection') }}
              </VBtn>
            </div>

            <div class="text-caption text-medium-emphasis mb-3">
              {{ t('pettyCash.form.selectAllScope') }}

              <template v-if="adaBatas">
                &middot; {{ t('pettyCash.form.maxTotalHint', { max: rupiah(kasKecil.maxTotal) }) }}
              </template>
            </div>

            <VProgressLinear
              v-if="memuatClaim"
              indeterminate
              color="primary"
              class="mb-3"
            />

            <div
              v-if="!memuatClaim && claimLayak.length === 0"
              class="text-center py-10 text-medium-emphasis"
            >
              {{ t('pettyCash.form.noEligible') }}
            </div>

            <div
              v-else-if="!memuatClaim && pemohonBanyak && pemohonTerpilih === null"
              class="text-center py-10 text-medium-emphasis"
            >
              {{ t('pettyCash.form.chooseRequesterFirst') }}
            </div>

            <div
              v-else-if="!memuatClaim && departmentBanyak && departmentTerpilih === null"
              class="text-center py-10 text-medium-emphasis"
            >
              {{ t('pettyCash.form.chooseDepartmentFirst') }}
            </div>

            <div
              v-else-if="!memuatClaim && claimTampil.length === 0"
              class="text-center py-10 text-medium-emphasis"
            >
              {{ t('pettyCash.form.noMatch') }}
            </div>

            <!--
              Tabelnya dibungkus kotak bergulung mendatar sendiri.

              Di layar sempit, tabel tujuh kolom tidak muat; tanpa pembungkus
              ini kolom paling kanan -- Nominal, satu-satunya angka yang
              menentukan -- terpotong di luar tepi kartu tanpa cara apa pun
              untuk melihatnya.
            -->
            <div
              v-else
              class="pc-tabel"
            >
              <VTable density="comfortable">
                <thead>
                  <tr>
                    <th class="pc-kolom-pilih">
                      <VCheckbox
                        :model-value="semuaTampilTerpilih"
                        :indeterminate="sebagianTampilTerpilih"
                        :disabled="idTampil.length === 0 || (!modeKosongkan && !adaYangMasihMuat)"
                        density="compact"
                        hide-details
                        @update:model-value="alihkanSemua"
                      />
                    </th>

                    <th class="text-no-wrap">
                      {{ t('pettyCash.form.claimColumns.number') }}
                    </th>

                    <th class="text-no-wrap">
                      {{ t('pettyCash.form.claimColumns.date') }}
                    </th>

                    <th class="pc-kolom-perihal">
                      {{ t('pettyCash.form.claimColumns.subject') }}
                    </th>

                    <th class="text-no-wrap">
                      {{ t('pettyCash.form.claimColumns.requester') }}
                    </th>

                    <th class="text-no-wrap">
                      {{ t('pettyCash.form.claimColumns.department') }}
                    </th>

                    <th class="text-end text-no-wrap">
                      {{ t('pettyCash.form.claimColumns.amount') }}
                    </th>
                  </tr>
                </thead>

                <tbody>
                  <!--
                    Seluruh barisnya bisa diklik, bukan hanya kotak centangnya.
                    Sasaran seluas satu baris jauh lebih mudah dikenai daripada
                    kotak 18 piksel, terutama ketika yang dipilih berpuluh baris
                    berturut-turut.
                  -->
                  <template
                    v-for="c in claimHalaman"
                    :key="c.id"
                  >
                    <tr
                      class="pc-baris"
                      :class="{
                        'pc-baris--terpilih': terpilih(c.id),
                        'pc-baris--berincian': c.items.length > 0,
                        'pc-baris--takmuat': !muat(c),
                      }"
                      :title="muat(c) ? undefined : t('pettyCash.form.claimDoesNotFit', {
                        amount: rupiah(Number(c.amount)),
                        remaining: rupiah(Math.max(sisaRuang, 0)),
                      })"
                      @click="alihkanSatu(c.id)"
                    >
                      <td class="pc-kolom-pilih">
                        <VCheckbox
                          :model-value="terpilih(c.id)"
                          :disabled="!muat(c)"
                          density="compact"
                          hide-details
                          @click.stop
                          @update:model-value="alihkanSatu(c.id)"
                        />
                      </td>

                      <td class="text-no-wrap font-weight-medium">
                        {{ c.claim_number }}
                      </td>

                      <td class="text-no-wrap">
                        {{ tanggal(c.date) }}
                      </td>

                      <td class="pc-kolom-perihal">
                        {{ c.subject }}
                      </td>

                      <td class="text-no-wrap">
                        {{ c.requester ?? '-' }}
                      </td>

                      <td class="text-no-wrap">
                        {{ c.department ?? '-' }}
                      </td>

                      <td class="text-end text-no-wrap font-weight-medium">
                        {{ rupiah(c.amount) }}
                      </td>
                    </tr>

                    <!--
                      Rincian itemnya, satu baris tabel tersendiri yang
                      menempel pada claimnya.

                      Ikut terklik seperti baris induknya: keduanya satu
                      kesatuan di mata yang membacanya, dan bagian yang
                      tampak sebaris tetapi tidak menanggapi klik terbaca
                      seperti layar yang macet.

                      Kolom pertama dibiarkan kosong -- bukan ikut
                      digabung -- supaya rinciannya mulai tepat di bawah
                      nomor claimnya, bukan di bawah kotak centang.
                    -->
                    <tr
                      v-if="c.items.length > 0"
                      class="pc-rincian"
                      :class="{ 'pc-rincian--terpilih': terpilih(c.id) }"
                      @click="alihkanSatu(c.id)"
                    >
                      <td class="pc-kolom-pilih" />

                      <td colspan="6">
                        <div class="pc-rincian-kotak">
                          <div
                            v-for="r in rincianTampil(c)"
                            :key="r.id"
                            class="pc-rincian-baris"
                          >
                            <span class="pc-rincian-tanggal">
                              {{ tanggal(r.date) }}
                            </span>

                            <span class="pc-rincian-nama">
                              {{ r.description || '-' }}
                            </span>

                            <!--
                              Keterangan transaksinya. Ditulis di belakang
                              keterangan barisnya, bukan di depan: yang
                              dicari mata lebih dulu selalu "ini belanja
                              apa", dan kategorinya menjawab pertanyaan
                              berikutnya -- masuk pos mana.
                            -->
                            <span
                              v-if="r.category"
                              class="pc-rincian-kategori"
                            >
                              {{ r.category }}
                            </span>

                            <span class="pc-rincian-nominal">
                              {{ rupiah(r.amount) }}
                            </span>
                          </div>

                          <button
                            v-if="sisaRincian(c) > 0"
                            type="button"
                            class="pc-rincian-lagi"
                            @click.stop="alihkanRincian(c.id)"
                          >
                            {{
                              rincianTerbuka(c.id)
                                ? t('pettyCash.form.itemsLess')
                                : t('pettyCash.form.itemsMore', { count: sisaRincian(c) })
                            }}
                          </button>
                        </div>
                      </td>
                    </tr>
                  </template>
                </tbody>
              </VTable>

              <VDivider />

              <div class="d-flex align-center flex-wrap justify-space-between gap-4 pa-3">
                <div class="d-flex align-center gap-3">
                  <span class="text-body-2">{{ rentangHalaman }}</span>

                  <VSelect
                    v-model="perHalaman"
                    :items="[10, 25, 50, 100]"
                    density="compact"
                    variant="outlined"
                    hide-details
                    style="inline-size: 6rem;"
                  />
                </div>

                <VPagination
                  v-model="halaman"
                  :length="totalHalaman"
                  :total-visible="5"
                  density="comfortable"
                />
              </div>
            </div>
          </VCardText>
        </VCard>

        <!--
          ============================================================
          BARIS TINDAKAN
          ============================================================
          Menempel di bawah layar supaya Simpan tetap terjangkau tanpa
          menggulung kembali ke bawah daftar yang panjang -- keluhan yang
          sama yang membuat formulir ini dipindahkan dari modal.
          ============================================================
        -->
        <VCard class="pc-aksi">
          <VCardText class="d-flex align-center flex-wrap gap-3 py-3">
            <div class="text-body-2">
              <span class="font-weight-medium">
                {{ t('pettyCash.form.selected', { count: form.claim_ids.length }) }}
              </span>

              <span class="text-medium-emphasis"> &middot; {{ rupiah(totalDipilih) }}</span>
            </div>

            <VSpacer />

            <VBtn
              variant="tonal"
              color="secondary"
              class="text-none"
              @click="kembali"
            >
              {{ t('pettyCash.form.back') }}
            </VBtn>

            <VBtn
              color="primary"
              class="text-none"
              :loading="menyimpan"
              :disabled="!bolehSimpan"
              @click="simpan"
            >
              {{ t('pettyCash.action.save') }}
            </VBtn>
          </VCardText>
        </VCard>
      </template>
    </template>
  </div>
</template>

<style scoped>
.pc-stat {
  padding: 12px 14px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  block-size: 100%;
}

.pc-stat--bahaya {
  border-color: rgb(var(--v-theme-error));
}

/*
| Penanda saldo tertahan. Dibuat <button> dan bukan teks biasa karena ia
| memang bisa ditekan -- rinciannya ada di baliknya, dan sesuatu yang bisa
| ditekan harus terlihat begitu, juga bagi yang menyusuri halaman dengan
| papan ketik.
*/
.pc-tertahan {
  display: inline-flex;
  align-items: center;
  margin-block-start: 4px;
  color: rgb(var(--v-theme-warning));
  cursor: pointer;
  font-size: 0.75rem;
  gap: 4px;
  line-height: 1.2;
}

.pc-tertahan:hover,
.pc-tertahan:focus-visible {
  text-decoration: underline;
}

/*
| Tabelnya menggulung mendatar sendiri bila kolomnya tidak muat, alih-alih
| memaksa seluruh halaman ikut menggulung atau membiarkan kolom terakhir
| terpotong di luar tepi kartu.
*/
.pc-tabel {
  overflow-x: auto;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
}

.pc-kolom-pilih {
  inline-size: 56px;
}

/*
| Satu-satunya kolom yang boleh membungkus. Perihal panjangnya tidak tentu
| dan justru di situlah keterangannya; dibiarkan nowrap, ia memanjangkan
| tabel sampai kolom lain ikut terdorong keluar.
*/
.pc-kolom-perihal {
  min-inline-size: 240px;
  max-inline-size: 420px;
  white-space: normal;
}

.pc-baris {
  cursor: pointer;
}

.pc-baris:hover {
  background: rgba(var(--v-theme-on-surface), 4%);
}

.pc-baris--terpilih {
  background: rgba(var(--v-theme-primary), 8%);
}

/*
| Claim yang tidak lagi muat di sisa ruangnya.
|
| Diredupkan, dan kursornya dikembalikan ke panah: baris yang masih
| berkursor tangan menjanjikan bahwa ia bisa diklik. Isinya tetap
| terbaca -- yang sedang memilih perlu melihat nominalnya untuk tahu
| mana yang harus ia cabut supaya claim ini masuk.
*/
.pc-baris--takmuat {
  cursor: not-allowed;
  opacity: 0.55;
}

.pc-baris--takmuat:hover {
  background: transparent;
}

/*
| Baris claim yang punya rincian tidak diberi garis bawah: garisnya akan
| memisahkan claim dari isinya sendiri, dan yang terbaca lalu dua baris yang
| tidak berhubungan.
*/
.pc-baris--berincian > td {
  border-block-end: none !important;
}

.pc-rincian {
  cursor: pointer;
}

.pc-rincian > td {
  block-size: auto !important;
  padding-block: 0 10px !important;
}

.pc-rincian:hover {
  background: rgba(var(--v-theme-on-surface), 4%);
}

.pc-rincian--terpilih {
  background: rgba(var(--v-theme-primary), 8%);
}

/*
| Garis tegak di tepi kiri, bukan kotak berlatar: yang dibutuhkan hanya
| penanda bahwa baris-baris ini milik claim di atasnya. Kotak berlatar pada
| sepuluh claim sekaligus membuat tabelnya terbaca seperti sepuluh tabel.
*/
.pc-rincian-kotak {
  display: flex;
  flex-direction: column;
  gap: 2px;
  border-inline-start: 2px solid rgba(var(--v-theme-primary), 30%);
  padding-inline-start: 10px;
}

.pc-rincian-baris {
  display: flex;
  align-items: baseline;
  gap: 12px;
  font-size: 0.78rem;
  line-height: 1.55;
  opacity: 0.85;
}

.pc-rincian-tanggal {
  flex: 0 0 auto;
  min-inline-size: 92px;
  opacity: 0.7;
}

/*
| Kategori diberi latar redup, bukan hanya warna teks yang lain.
|
| Ia duduk di antara dua keterangan yang sama-sama teks biasa; tanpa batas
| yang terlihat, ketiganya terbaca sebagai satu kalimat panjang yang
| terputus-putus. Tidak memakai VChip: chip membawa tinggi dan bulatannya
| sendiri, dan sepuluh chip bertumpuk di dalam tabel justru menjadi
| ramai -- yang dibutuhkan hanya batas, bukan tombol.
*/
.pc-rincian-kategori {
  flex: 0 1 auto;
  border-radius: 4px;
  background: rgba(var(--v-theme-on-surface), 6%);
  padding-block: 1px;
  padding-inline: 6px;
  font-size: 0.72rem;
  opacity: 0.85;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

/*
| Satu-satunya yang boleh membungkus, dan satu-satunya yang melar. Nominal
| di ujung kanan dengan begitu berhenti tepat di bawah total claimnya --
| jumlah dan rinciannya bisa dicocokkan tanpa memindahkan mata.
*/
.pc-rincian-nama {
  flex: 1 1 auto;
  min-inline-size: 0;
  white-space: normal;
}

.pc-rincian-nominal {
  flex: 0 0 auto;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.pc-rincian-lagi {
  align-self: flex-start;
  border: 0;
  background: none;
  color: rgb(var(--v-theme-primary));
  cursor: pointer;
  font-size: 0.75rem;
  padding-block: 2px;
}

.pc-rincian-lagi:hover {
  text-decoration: underline;
}

.pc-aksi {
  position: sticky;
  z-index: 2;
  inset-block-end: 0;
}
</style>
