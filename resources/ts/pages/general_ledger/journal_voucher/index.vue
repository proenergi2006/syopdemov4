<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'

import axios from '@axios'
import {
  closeAlert,
  showConfirmAlert,
  showErrorToast,
  showLoadingAlert,
  showSuccessToast,
  showWarningToast,
} from '@/utils/alert'
import { getApiErrorMessage } from '@/utils/apiHelper'
import { usePermissionStore } from '@/stores/permission'
import { usePolling } from '@core/composable/usePolling'
import { useNotificationRefresh } from '@core/composable/useNotificationRefresh'
import { useRefreshStamp } from '@core/composable/useRefreshStamp'
import type { OpsiMuat } from '@core/composable/useRefreshStamp'
import { formatUang } from '@/utils/numberFormatter'
import { documentStatusColor } from '@/utils/documentStatus'

/*
|--------------------------------------------------------------------------
| Daftar Journal Voucher
|--------------------------------------------------------------------------
| Bentuknya mengikuti daftar Other Payment: penyaring di atas, tabel di
| bawah, dan rinciannya dibuka sebagai dialog -- bukan halaman tersendiri,
| karena yang dibaca di sana tidak panjang.
|
| BELUM ADA SARINGAN "menunggu approval saya", dan itu bukan kelalaian: alur
| approval Journal Voucher belum dibangun, jadi tidak ada dokumen yang pernah
| menunggu di meja siapa pun. Saringannya menyusul bersama alurnya, satu
| paket dengan tombol Ajukan dan kolom badge menunya.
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
  department: string | null
  debit_account_no: string | null
  debit_account_name: string | null
  credit_account_no: string | null
  credit_account_name: string | null
  total_amount: number
  notes: string | null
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
  }
  source?: SumberRincian | null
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

/** Satu jenis dokumen sumber, sebagaimana dikirim `options`. */
interface PilihanDokumen {
  code: string
  label: string
}

const { t, te } = useI18n()
const router = useRouter()
const permissionStore = usePermissionStore()

const ENDPOINT = '/general-ledger/journal-voucher'

const canView = computed(() => permissionStore.can('journal_voucher.view'))
const canCreate = computed(() => permissionStore.can('journal_voucher.create'))

const rows = ref<VoucherRow[]>([])
const loading = ref(false)
const daftarPernahDimuat = ref(false)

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

const filter = reactive({
  search: '',
  status: '',
  documentType: '',
  branch: '',
  departmentId: null as number | null,
  dateFrom: '',
  dateTo: '',
})

const statusList = ref<string[]>([])
const documentTypes = ref<PilihanDokumen[]>([])

/*
| Pilihan jenis dokumen untuk penyaring.
|
| Bentuk { code, label } dari server diubah menjadi { value, title } yang
| dimengerti VSelect. Dipisahkan sebagai computed, bukan dipetakan saat
| memuat: bila kelak labelnya ikut diterjemahkan, yang berubah cukup di sini.
*/
const documentTypeOptions = computed<PilihanTeks[]>(() =>
  documentTypes.value.map(satu => ({ value: satu.code, title: satu.label })),
)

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
  !!filter.search || !!filter.status || !!filter.documentType || !!filter.branch
  || filter.departmentId !== null || !!filter.dateFrom || !!filter.dateTo,
)

/*
| Jumlah kolom tabel, untuk colspan baris "tidak ada data".
|
| Dihitung, bukan ditulis sebagai angka tetap: dua kolomnya muncul dan hilang
| mengikuti cakupan akses, dan colspan yang meleset membuat baris kosongnya
| tidak rata dengan tabel di atasnya.
*/
const jumlahKolom = computed<number>(() =>
  7 + (banyakCabang.value ? 1 : 0) + (banyakDepartment.value ? 1 : 0),
)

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
const parameterDaftar = (): Record<string, unknown> => ({
  search: filter.search || undefined,
  status: filter.status || undefined,
  document_type: filter.documentType || undefined,
  branch: filter.branch || undefined,
  department_id: filter.departmentId ?? undefined,
  date_from: filter.dateFrom || undefined,
  date_to: filter.dateTo || undefined,
  page: currentPage.value,
  per_page: rowPerPage.value,
})

const fetchRows = async (opsi: OpsiMuat = {}): Promise<void> => {
  if (!canView.value)
    return

  const diam = opsi.diam === true

  if (!diam)
    loading.value = true

  try {
    const { data } = await axios.get(ENDPOINT, {
      headers: { Accept: 'application/json' },
      params: parameterDaftar(),
    })

    rows.value = Array.isArray(data?.data) ? data.data : []
    totalData.value = Number(data?.meta?.total ?? 0)
    totalPage.value = Number(data?.meta?.last_page ?? 1)
    scope.value = String(data?.meta?.scope ?? 'NONE')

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
    if (tandaiGagal(diam)) {
      showErrorToast({
        title: t('common.alert.error'),
        text: getApiErrorMessage(error, t(diam
          ? 'journal_voucher.list.refreshFailed'
          : 'journal_voucher.list.loadFailed')),
      })
    }
  }
  finally {
    if (!diam)
      loading.value = false

    daftarPernahDimuat.value = true
  }
}

const muatOptions = async (): Promise<void> => {
  try {
    const { data } = await axios.get(`${ENDPOINT}/options`, {
      headers: { Accept: 'application/json' },
    })

    const isi = data?.data ?? {}

    statusList.value = Array.isArray(isi.statuses) ? isi.statuses : []
    documentTypes.value = Array.isArray(isi.document_types) ? isi.document_types : []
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
    documentTypes.value = []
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

const resetFilter = (): void => {
  filter.search = ''
  filter.status = ''
  filter.documentType = ''
  filter.branch = ''
  filter.departmentId = null
  filter.dateFrom = ''
  filter.dateTo = ''

  currentPage.value = 1
  fetchRows()
}

watch([currentPage, rowPerPage], () => fetchRows())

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
    { label: t('journal_voucher.detail.number'), nilai: isiAtauStrip(d.voucher_number), ikon: 'tabler-hash' },
    { label: t('journal_voucher.detail.date'), nilai: tanggal(d.date), ikon: 'tabler-calendar' },
    { label: t('journal_voucher.detail.documentType'), nilai: isiAtauStrip(d.document_type_label), ikon: 'tabler-file-text' },
    { label: t('journal_voucher.detail.branch'), nilai: isiAtauStrip(d.branch), ikon: 'tabler-building' },
    { label: t('journal_voucher.detail.department'), nilai: isiAtauStrip(d.department), ikon: 'tabler-users-group' },
    { label: t('journal_voucher.detail.amount'), nilai: rupiah(d.total_amount), ikon: 'tabler-coin' },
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

onMounted(async () => {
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
                @keyup.enter="terapkanFilter"
                @click:clear="terapkanFilter"
              />
            </VCol>

            <!--
              Jenis dokumen ikut disediakan walau isinya baru satu, supaya
              susunannya sejajar dengan Other Payment dan kolomnya tidak perlu
              disisipkan ulang saat jenis kedua muncul. Dimatikan selama
              pilihannya memang cuma satu -- kolom yang jawabannya tidak
              pernah berbeda hanya menuntut satu klik yang sia-sia.
            -->
            <VCol
              cols="12"
              md="4"
            >
              <VSelect
                v-model="filter.documentType"
                :menu-props="{ maxHeight: 300, location: 'bottom', offset: 4 }"
                density="compact"
                clearable
                hide-details
                prepend-inner-icon="tabler-file-text"
                :items="documentTypeOptions"
                :disabled="documentTypeOptions.length <= 1"
                :label="t('journal_voucher.list.documentType')"
                @update:model-value="terapkanFilter"
              />
            </VCol>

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
                :items="statusList"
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
              md="3"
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
              md="3"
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
              md="3"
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
              md="3"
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

          <VSpacer />

          <ListRefreshStamp
            :at="disegarkanPada"
            :time="jamSegar"
            :failures="gagalBeruntun"
          />
        </VCardText>

        <VDivider />

        <VProgressLinear
          v-if="loading"
          indeterminate
          color="primary"
        />

        <VTable class="text-no-wrap">
          <thead>
            <!--
              Tidak ada kolom Aksi tersendiri: tindakannya menempel pada nomor
              voucher, sama seperti Other Payment, FPU, dan Claim. Satu kolom
              selebar satu tombol di ujung kanan hanya menggeser tabel
              menjauh tanpa menambah apa pun.
            -->
            <tr>
              <th
                scope="col"
                style="inline-size: 4rem;"
              >
                {{ t('journal_voucher.list.columns.no') }}
              </th>
              <th scope="col">
                {{ t('journal_voucher.list.columns.number') }}
              </th>
              <th scope="col">
                {{ t('journal_voucher.list.columns.date') }}
              </th>
              <th scope="col">
                {{ t('journal_voucher.list.columns.documentType') }}
              </th>
              <th scope="col">
                {{ t('journal_voucher.list.columns.sourceNumber') }}
              </th>
              <th
                v-if="banyakCabang"
                scope="col"
              >
                {{ t('journal_voucher.list.columns.branch') }}
              </th>
              <th
                v-if="banyakDepartment"
                scope="col"
              >
                {{ t('journal_voucher.list.columns.department') }}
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
            <tr v-if="!loading && rows.length === 0">
              <td
                :colspan="jumlahKolom"
                class="text-center py-10 text-medium-emphasis"
              >
                {{ adaPenyaring
                  ? t('journal_voucher.list.emptyFiltered')
                  : t('journal_voucher.list.empty') }}
              </td>
            </tr>

            <tr
              v-for="(row, index) in rows"
              :key="row.public_id"
            >
              <!--
                Nomornya meneruskan hitungan antar halaman, bukan mulai dari 1
                lagi di tiap halaman: baris ke-26 harus tetap bernomor 26
                supaya bisa disebut saat dibicarakan dengan orang lain.
              -->
              <td class="text-medium-emphasis">
                {{ ((currentPage - 1) * rowPerPage) + Number(index) + 1 }}
              </td>

              <!--
                Tindakannya menempel di nomor voucher, sama seperti Other
                Payment. Menunya tidak bersyarat: "Lihat Detail" tersedia bagi
                siapa pun yang bisa membuka daftar ini, jadi tidak pernah ada
                nomor yang bisa diklik tetapi membuka daftar kosong. Ubah dan
                Hapus-lah yang bersyarat, masing-masing per baris.
              -->
              <td class="font-weight-medium">
                <VMenu location="bottom start">
                  <template #activator="{ props }">
                    <div
                      v-bind="props"
                      class="jv-number-action d-inline-flex align-center gap-1 text-primary"
                    >
                      <span>{{ row.voucher_number }}</span>

                      <VIcon
                        icon="tabler-chevron-down"
                        size="16"
                      />
                    </div>
                  </template>

                  <VList density="compact">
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
                      Hapus dipisah garis dan diberi warna merah: ia
                      satu-satunya entri di sini yang tidak bisa dibatalkan.
                    -->
                    <template v-if="row.can.delete">
                      <VDivider class="my-1" />

                      <VListItem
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
                    </template>
                  </VList>
                </VMenu>
              </td>

              <td>{{ tanggal(row.date) }}</td>

              <td>{{ isiAtauStrip(row.document_type_label) }}</td>

              <td>{{ isiAtauStrip(row.source_number) }}</td>

              <td v-if="banyakCabang">
                {{ isiAtauStrip(row.branch) }}
              </td>

              <td v-if="banyakDepartment">
                {{ isiAtauStrip(row.department) }}
              </td>

              <td class="text-end">
                {{ rupiah(row.total_amount) }}
              </td>

              <td>
                <VChip
                  size="small"
                  label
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
        max-width="900"
        scrollable
      >
        <VCard v-if="detail">
          <VCardText class="pa-5 pb-0">
            <div class="d-flex align-center justify-space-between flex-wrap gap-3">
              <div>
                <div class="text-h6">
                  {{ t('journal_voucher.detail.title') }}
                </div>

                <div class="text-body-2 text-medium-emphasis">
                  {{ t('journal_voucher.detail.subtitle', { number: detail.voucher_number }) }}
                </div>
              </div>

              <VChip
                size="small"
                label
                :color="documentStatusColor(detail.status)"
              >
                {{ labelStatus(detail.status) }}
              </VChip>
            </div>
          </VCardText>

          <VProgressLinear
            v-if="detailLoading"
            indeterminate
            color="primary"
            class="mt-3"
          />

          <VCardText class="pa-5">
            <!-- ---- Keterangan dokumen ---- -->
            <VCard
              variant="outlined"
              class="mb-5"
            >
              <VCardText class="pa-4">
                <div class="text-subtitle-2 font-weight-medium mb-3">
                  {{ t('journal_voucher.detail.sectionDocument') }}
                </div>

                <div class="jv-kisi">
                  <div
                    v-for="satu in kartuDokumen"
                    :key="satu.label"
                    class="jv-kartu"
                  >
                    <div class="jv-kartu__label">
                      <VIcon
                        :icon="satu.ikon"
                        size="14"
                        class="me-1"
                      />
                      {{ satu.label }}
                    </div>

                    <div class="jv-kartu__nilai">
                      {{ satu.nilai }}
                    </div>
                  </div>
                </div>

                <div
                  v-if="detail.notes"
                  class="text-body-2 mt-4"
                >
                  <span class="text-medium-emphasis">{{ t('journal_voucher.detail.notes') }}:</span>
                  {{ detail.notes }}
                </div>
              </VCardText>
            </VCard>

            <!-- ---- Akun jurnal ---- -->
            <VCard
              variant="outlined"
              class="mb-5"
            >
              <VCardText class="pa-4">
                <div class="text-subtitle-2 font-weight-medium mb-3">
                  {{ t('journal_voucher.detail.sectionJournal') }}
                </div>

                <div class="jv-kisi">
                  <div
                    v-for="satu in kartuJurnal"
                    :key="satu.label"
                    class="jv-kartu"
                  >
                    <div class="jv-kartu__label">
                      <VIcon
                        :icon="satu.ikon"
                        size="14"
                        class="me-1"
                      />
                      {{ satu.label }}
                    </div>

                    <div class="jv-kartu__nilai">
                      {{ satu.nilai }}
                    </div>
                  </div>
                </div>
              </VCardText>
            </VCard>

            <!-- ---- Dokumen sumber ---- -->
            <VCard
              variant="outlined"
              class="mb-5"
            >
              <VCardText class="pa-4">
                <div class="text-subtitle-2 font-weight-medium mb-3">
                  {{ t('journal_voucher.detail.sectionSource') }}
                </div>

                <!--
                  Dokumen sumbernya bisa saja tidak terbaca lagi -- terhapus,
                  atau jenisnya sudah dicabut dari config. Dikatakan terang,
                  bukan ditampilkan sebagai kartu kosong.
                -->
                <div
                  v-if="ringkasanSumber.length === 0"
                  class="text-body-2 text-disabled"
                >
                  {{ t('journal_voucher.detail.sourceMissing') }}
                </div>

                <template v-else>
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
                    v-if="detail.source?.subject"
                    class="text-body-2 mt-4"
                  >
                    <span class="text-medium-emphasis">{{ t('journal_voucher.source.subject') }}:</span>
                    {{ detail.source.subject }}
                  </div>
                </template>
              </VCardText>
            </VCard>

            <!-- ---- Perjalanan dokumen ---- -->
            <VCard variant="outlined">
              <VCardText class="pa-4">
                <div class="text-subtitle-2 font-weight-medium mb-3">
                  {{ t('journal_voucher.detail.sectionTimeline') }}
                </div>

                <div class="jv-kisi">
                  <div
                    v-for="satu in kartuPerjalanan"
                    :key="satu.label"
                    class="jv-kartu"
                  >
                    <div class="jv-kartu__label">
                      <VIcon
                        :icon="satu.ikon"
                        size="14"
                        class="me-1"
                      />
                      {{ satu.label }}
                    </div>

                    <!--
                      Namanya jadi isi, jamnya turun jadi baris keterangan di
                      bawahnya. Berdempet dipisah titik tengah, keduanya hampir
                      selalu terpotong di tengah nama pada kartu sesempit ini.
                    -->
                    <div class="jv-kartu__nilai">
                      {{ satu.nama }}
                    </div>

                    <div class="jv-kartu__label mt-1">
                      {{ satu.jam }}
                    </div>
                  </div>
                </div>
              </VCardText>
            </VCard>

            <!--
              Alasan penolakan dan pembatalan ditampilkan penuh, di luar kisi:
              keduanya kalimat, bukan nilai -- dan di dalam kartu selebar 190px
              kalimat itu terpotong justru pada bagian yang perlu dibaca.
            -->
            <VAlert
              v-if="detail.rejection_notes"
              type="error"
              variant="tonal"
              density="compact"
              class="mt-4"
            >
              {{ detail.rejection_notes }}
            </VAlert>

            <VAlert
              v-if="detail.cancellation_notes"
              type="warning"
              variant="tonal"
              density="compact"
              class="mt-4"
            >
              {{ detail.cancellation_notes }}
            </VAlert>
          </VCardText>

          <VDivider />

          <VCardText class="pa-5 d-flex justify-end flex-wrap gap-3">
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
          </VCardText>
        </VCard>
      </VDialog>
    </template>
  </div>
</template>

<style scoped lang="scss">
/* Nomor voucher yang membuka menu -- penunjuknya harus memberi tahu bahwa ia bisa diklik. */
.jv-number-action {
  cursor: pointer;
}

/*
| auto-fit, bukan jumlah kolom tetap -- isinya keterangan yang panjangnya
| jauh berbeda, dan jumlah kolom yang dipatok membuat kartu terpendek
| menyisakan ruang kosong selebar kartu terpanjang.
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
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-size: 0.75rem;
}

.jv-kartu__nilai {
  margin-block-start: 0.125rem;
  font-size: 0.875rem;
  font-weight: 500;
  overflow-wrap: anywhere;
}
</style>
