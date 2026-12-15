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
| AKUN DEBIT DAN KREDIT MASIH KETIKAN BEBAS. Daftarnya akan datang dari
| Accurate Online dan endpoint-nya belum ditentukan. Keempat kolomnya sudah
| disediakan dan sudah tersimpan; yang berubah kelak hanya jenis kolomnya --
| dari VTextField menjadi VAutocomplete -- tanpa menyentuh server.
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
}

const { t } = useI18n()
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
const form = reactive({
  voucherNumber: '',
  date: '',
  debitAccountNo: '',
  debitAccountName: '',
  creditAccountNo: '',
  creditAccountName: '',
  notes: '',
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

  return `${tanggal(dari)} - ${tanggal(sampai)}`
})

/*
| Ringkasan dokumen sumbernya, dirakit sebagai daftar label-nilai supaya
| templatnya tidak mengulang blok yang sama sepuluh kali.
*/
const ringkasanSumber = computed<Array<{ label: string; nilai: string }>>(() => {
  const r = rincian.value

  if (!r)
    return []

  return [
    { label: t('journal_voucher.source.number'), nilai: isiAtauStrip(r.number) },
    { label: t('journal_voucher.source.date'), nilai: tanggal(r.date) },
    { label: t('journal_voucher.source.branch'), nilai: isiAtauStrip(r.branch) },
    { label: t('journal_voucher.source.department'), nilai: isiAtauStrip(r.department) },
    { label: t('journal_voucher.source.requester'), nilai: isiAtauStrip(r.requester) },
    { label: t('journal_voucher.source.basisPeriod'), nilai: periodeDasar.value },
    { label: t('journal_voucher.source.ceilingAmount'), nilai: r.ceiling_amount === null ? '-' : rupiah(r.ceiling_amount) },
    { label: t('journal_voucher.source.balanceBefore'), nilai: r.balance_before === null ? '-' : rupiah(r.balance_before) },
    { label: t('journal_voucher.source.totalAmount'), nilai: rupiah(r.total_amount) },
    { label: t('journal_voucher.source.approvedAt'), nilai: isiAtauStrip(r.approved_at) },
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
  form.debitAccountNo = String(v.debit_account_no ?? '')
  form.debitAccountName = String(v.debit_account_name ?? '')
  form.creditAccountNo = String(v.credit_account_no ?? '')
  form.creditAccountName = String(v.credit_account_name ?? '')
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
  debit_account_no: form.debitAccountNo.trim() || null,
  debit_account_name: form.debitAccountName.trim() || null,
  credit_account_no: form.creditAccountNo.trim() || null,
  credit_account_name: form.creditAccountName.trim() || null,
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
                    :hint="t('journal_voucher.create.step1.typeSingle')"
                    persistent-hint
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

              <div
                v-if="!rincian"
                class="text-body-2 text-disabled"
              >
                {{ t('journal_voucher.create.step3.waitingDocument') }}
              </div>

              <template v-else>
                <!-- ---- Rincian dokumen sumber ---- -->
                <VCard
                  variant="outlined"
                  class="mb-5"
                >
                  <VCardText class="pa-4">
                    <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-4">
                      <div class="text-subtitle-1 font-weight-medium">
                        {{ t('journal_voucher.create.step3.sourceTitle') }}
                      </div>

                      <VChip
                        size="small"
                        label
                        :color="documentStatusColor(rincian.status)"
                      >
                        {{ rincian.status }}
                      </VChip>
                    </div>

                    <div class="jv-kisi">
                      <div
                        v-for="satu in ringkasanSumber"
                        :key="satu.label"
                        class="jv-kartu"
                      >
                        <div class="jv-kartu__label">
                          {{ satu.label }}
                        </div>

                        <div class="jv-kartu__nilai">
                          {{ satu.nilai }}
                        </div>
                      </div>
                    </div>

                    <div
                      v-if="rincian.subject || rincian.notes"
                      class="mt-4"
                    >
                      <div
                        v-if="rincian.subject"
                        class="text-body-2"
                      >
                        <span class="text-medium-emphasis">{{ t('journal_voucher.source.subject') }}:</span>
                        {{ rincian.subject }}
                      </div>

                      <div
                        v-if="rincian.notes"
                        class="text-body-2 mt-1"
                      >
                        <span class="text-medium-emphasis">{{ t('journal_voucher.source.notes') }}:</span>
                        {{ rincian.notes }}
                      </div>
                    </div>
                  </VCardText>
                </VCard>

                <VForm ref="formRef">
                  <!-- ---- Akun jurnal ---- -->
                  <div class="text-subtitle-1 font-weight-medium mb-1">
                    {{ t('journal_voucher.create.step3.journalTitle') }}
                  </div>

                  <!--
                    Keterangan ini TIDAK boleh dihapus selama kolomnya masih
                    ketikan bebas. Yang mengisinya perlu tahu bahwa tidak ada
                    daftar yang memeriksa nomor akunnya -- salah ketik di sini
                    tidak akan ditolak siapa pun.
                  -->
                  <VAlert
                    type="info"
                    variant="tonal"
                    density="compact"
                    class="mb-4"
                  >
                    {{ t('journal_voucher.create.step3.accountsPending') }}
                  </VAlert>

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

                      <VTextField
                        v-model="form.debitAccountNo"
                        :label="t('journal_voucher.create.step3.debitAccountNo')"
                        density="comfortable"
                        prepend-inner-icon="tabler-hash"
                        class="mb-3"
                        hide-details
                      />

                      <VTextField
                        v-model="form.debitAccountName"
                        :label="t('journal_voucher.create.step3.debitAccountName')"
                        density="comfortable"
                        prepend-inner-icon="tabler-book"
                        hide-details
                      />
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

                      <VTextField
                        v-model="form.creditAccountNo"
                        :label="t('journal_voucher.create.step3.creditAccountNo')"
                        density="comfortable"
                        prepend-inner-icon="tabler-hash"
                        class="mb-3"
                        hide-details
                      />

                      <VTextField
                        v-model="form.creditAccountName"
                        :label="t('journal_voucher.create.step3.creditAccountName')"
                        density="comfortable"
                        prepend-inner-icon="tabler-book"
                        hide-details
                      />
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
                        :hint="t('journal_voucher.create.voucher.numberHint')"
                        persistent-hint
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
                        prepend-inner-icon="tabler-coin"
                        :hint="t('journal_voucher.create.step3.amountHint')"
                        persistent-hint
                      />
                    </VCol>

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
| auto-fit, bukan jumlah kolom tetap: isinya sepuluh keterangan yang
| panjangnya jauh berbeda, dan jumlah kolom yang dipatok membuat kartu
| terpendek menyisakan ruang kosong selebar kartu terpanjang.
*/
.jv-kisi {
  display: grid;
  gap: 0.75rem;
  grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
}

.jv-kartu {
  padding: 0.625rem 0.75rem;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
}

.jv-kartu__label {
  margin-block-end: 0.125rem;
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-size: 0.75rem;
}

.jv-kartu__nilai {
  font-size: 0.875rem;
  font-weight: 500;
  overflow-wrap: anywhere;
}
</style>
