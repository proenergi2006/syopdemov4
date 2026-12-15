<script setup lang="ts">
import { computed, onMounted, ref, watch, onBeforeUnmount, nextTick } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import axios from '@axios'
import {
  showLoadingAlert,
  showSuccessAlert,
  showErrorAlert,
  closeAlert,
  showSuccessToast,
  showErrorToast,
  showWarningToast,
  showInfoToast,
  showConfirmAlert
} from '@/utils/alert'
import { getApiErrorMessage } from '@/utils/apiHelper'
import { formatStatusPKP, formatKategoriVendor, toTitleCase, formatAuditDateTime } from '@/utils/textFormatter'
import { usePolling } from '@core/composable/usePolling'
import { useNotificationRefresh } from '@core/composable/useNotificationRefresh'
import { useRefreshStamp } from '@core/composable/useRefreshStamp'
import type { OpsiMuat } from '@core/composable/useRefreshStamp'
import { useNavigationStore } from '@/stores/navigation'
import { usePermissionStore } from '@/stores/permission'
import ApprovalHistoryDialog from '@core/components/ApprovalHistoryVendorDialog.vue'
import Swal from 'sweetalert2'

interface Vendor {
  id: number
  public_id: string
  nama_vendor: string
  inisial_vendor: string | null
  kategori_vendor: string | null
  is_active: boolean
  status_approval: string | null
  
  is_creator?: boolean
  is_same_department?: boolean
  
  can_approve?: boolean
  requires_vendor_code?: boolean
  is_waiting_my_approval?: boolean
  can_update?: boolean
  can_delete?: boolean
  can_submit?: boolean

  current_step_order?: number | null
  current_approval_candidates_count?: number

  current_approval?: {
    id: number
    step_order: number
    approver_type: 'USER' | 'ROLE'
    approver_id: number
    approval_mode: 'ANY' | 'ALL'
    label?: string | null
    status: string
  } | null

  kode_vendor?: string | null

  created_by?: number | null
  created_by_name?: string | null
  created_at?: string | null

  updated_by?: number | null
  updated_by_name?: string | null
  updated_at?: string | null

  submitted_by?: number | null
  submitted_by_name?: string | null
  submitted_at?: string | null
}

interface VendorListResponse {
  data?: Vendor[]
  total?: number
  last_page?: number
  current_page?: number
  per_page?: number
  abilities?: VendorAbilities
}

interface VendorQueryParams {
  page: number
  per_page: number
  search?: string
  is_active?: string
}

interface ApiErrorResponse {
  message?: string
  errors?: Record<string, string[]>
}

interface AxiosErrorShape {
  response?: {
    status?: number
    data?: ApiErrorResponse
  }
}

interface VendorAbilities {
  can_view: boolean
  view_scope:
    | 'NONE'
    | 'OWN_DATA'
    | 'OWN_DEPARTMENT'
    | 'OWN_CABANG'
    | 'ALL'

  can_create: boolean
  can_update: boolean
  can_submit: boolean
  can_delete: boolean
}

const navigationStore = useNavigationStore()
const { t } = useI18n()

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

const defaultVendorAbilities = (): VendorAbilities => ({
  can_view: false,
  view_scope: 'NONE',
  can_create: false,
  can_update: false,
  can_submit: false,
  can_delete: false,
})

const abilities = ref<VendorAbilities>(
  defaultVendorAbilities(),
)

const isApprovalHistoryDialogOpen = ref(false)
const selectedVendorLabel = ref('')
const selectedApprovalHistory = ref<any[]>([])

const openApprovalHistory = async (
  item: any,
): Promise<void> => {
  try {
    showLoadingAlert(
      t('vendor.toast.loadingHistory'),
      t('vendor.toast.loadingHistorySubtitle'),
    )

    const res = await axios.get(
      `/master/vendor/${encodeURIComponent(item.public_id)}/`,
      {
        headers: {
          Accept: 'application/json',
        },
      },
    )

    closeAlert()

    const data = res.data?.data ?? {}

    selectedVendorLabel.value = [
      data.kode_vendor ?? item.kode_vendor,
      data.nama_vendor ?? item.nama_vendor,
    ]
      .filter(Boolean)
      .join(' - ') || '-'

    selectedApprovalHistory.value
      = Array.isArray(data.approvals)
        ? data.approvals
        : []

    isApprovalHistoryDialogOpen.value = true
  } catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: 'Error',
      text: getApiErrorMessage(
        error,
        'Gagal memuat history approval Master Vendor.',
      ),
    })
  }
}

const permissionStore = usePermissionStore()

const canView = computed(() => {
  return permissionStore.can('vendor.view')
})

const canCreate = computed(() => {
  return permissionStore.can('vendor.create')
})

const canUpdate = computed(() => {
  return permissionStore.can('vendor.update')
})

const canDelete = computed(() => {
  return permissionStore.can('vendor.delete')
})

const isCheckingPermission = ref(true)

type SnackbarColor = 'success' | 'error' | 'warning' | 'info'

const route = useRoute()
const router = useRouter()

const approveVendorLoading = ref(false)

const rejectVendorDialog = ref(false)
const rejectVendorLoading = ref(false)
const rejectVendorTarget = ref<any | null>(null)
const rejectVendorNotes = ref('')
const rejectVendorSubmitted = ref(false)

// =========================
// Navigation
// =========================
const goToCreate = (): void => {
  router.push('/master/vendor/create')
}

const goToEdit = (public_id: string): void => {
  router.push(`/master/vendor/edit?id=${public_id}`)
}

// =========================
// Status dialog
// =========================
const statusDialog = ref<boolean>(false)
const statusLoading = ref<boolean>(false)
const statusTarget = ref<Vendor | null>(null)
const loadError = ref(false)

const openStatusDialog = (row: Vendor): void => {
  statusTarget.value = row
  statusDialog.value = true
}

const closeStatusDialog = (): void => {
  statusDialog.value = false
  statusTarget.value = null
}

const confirmUpdateStatus = async (): Promise<void> => {
  if (!statusTarget.value || statusLoading.value) return

  statusLoading.value = true

  const vendorPublicId = statusTarget.value.public_id
  const vendorName = statusTarget.value.nama_vendor
  const nextStatus = !statusTarget.value.is_active

  try {
    closeAlert()
    closeStatusDialog()

    showLoadingAlert('Memperbarui status vendor...', 'Mohon tunggu sebentar')

    await axios.patch(`/master/vendor/${vendorPublicId}/status`, {
      is_active: nextStatus,
    })

    closeAlert()

    showSuccessToast({
      title: 'Berhasil',
      text: `Status vendor "${vendorName}" berhasil diubah menjadi ${nextStatus ? 'AKTIF' : 'NON AKTIF'}`,
    })

    await fetchRows({ diam: true })
  } catch (error: unknown) {
    closeAlert()

    const err = error as AxiosErrorShape

    showErrorToast({
      title: 'Error',
      text: getApiErrorMessage(err, 'Gagal memperbarui status vendor'),
    })
  } finally {
    statusLoading.value = false
  }
}

const approveVendor = async (vendor: any): Promise<void> => {
  if (
    !vendor?.public_id
    || approveVendorLoading.value
  ) {
    return
  }

  if (vendor.can_approve !== true) {
    showErrorToast({
      title: t('vendor.toast.approveNotApprover'),
      text: t('vendor.toast.approveNotApproverText'),
    })

    return
  }

  let kodeVendor: string | null = null

  /*
  |--------------------------------------------------------------------------
  | Final approval wajib input Kode Vendor
  |--------------------------------------------------------------------------
  */
  if (vendor.requires_vendor_code === true) {
    const existingCode = String(
      vendor.kode_vendor ?? '',
    )
      .trim()
      .toUpperCase()

    const inputResult = await Swal.fire({
      icon: 'info',
      title: 'Masukkan Kode Vendor',
      text: `Vendor "${vendor.nama_vendor}" akan memasuki approval final.`,

      input: 'text',
      inputLabel: 'Kode Vendor Final',
      inputPlaceholder: 'Contoh: VND-0001',

      inputValue: existingCode.startsWith('TEMP-')
        ? ''
        : existingCode,

      showCancelButton: true,
      confirmButtonText: 'Simpan Kode',
      cancelButtonText: 'Batal',
      reverseButtons: true,

      customClass: {
        confirmButton: 'swal-confirm-button-white',
        cancelButton: 'swal-confirm-button-white',
        input: 'swal-input-uppercase',
      },

      inputAttributes: {
        maxlength: '100',
        autocapitalize: 'characters',
        autocomplete: 'off',
        spellcheck: 'false',
      },

      /*
      |--------------------------------------------------------------------------
      | Auto uppercase ketika user mengetik
      |--------------------------------------------------------------------------
      */
      didOpen: () => {
        const input = Swal.getInput()

        if (!input)
          return

        input.addEventListener('input', () => {
          const cursorPosition = input.selectionStart

          input.value = input.value.toUpperCase()

          if (cursorPosition !== null) {
            input.setSelectionRange(
              cursorPosition,
              cursorPosition,
            )
          }
        })

        input.focus()
      },

      inputValidator: value => {
        const normalizedCode = String(value ?? '')
          .trim()
          .toUpperCase()

        if (!normalizedCode)
          return 'Kode Vendor wajib diisi.'

        if (normalizedCode.startsWith('TEMP-'))
          return 'Kode Vendor final tidak boleh menggunakan kode TEMP.'

        if (normalizedCode.length > 100)
          return 'Kode Vendor maksimal 100 karakter.'

        return undefined
      },
    })

    if (!inputResult.isConfirmed)
      return

    kodeVendor = String(inputResult.value ?? '')
      .trim()
      .toUpperCase()

    /*
    |--------------------------------------------------------------------------
    | Safety check sebelum request API
    |--------------------------------------------------------------------------
    */
    if (!kodeVendor) {
      showErrorToast({
        title: 'Kode Vendor Belum Diisi',
        text: 'Kode Vendor wajib diisi pada approval final.',
      })

      return
    }
  }

  const confirm = await showConfirmAlert({
    title: 'Approve Vendor?',
    text: kodeVendor
      ? `Vendor "${vendor.nama_vendor}" akan disetujui dengan kode "${kodeVendor}".`
      : `Vendor "${vendor.nama_vendor}" akan disetujui.`,
    confirmButtonText: 'Ya, approve',
    cancelButtonText: 'Batal',
  })

  if (!confirm.isConfirmed)
    return

  approveVendorLoading.value = true

  try {
    showLoadingAlert(
      t('vendor.toast.approveLoadingText'),
      t('vendor.toast.loadingHistorySubtitle'),
    )

    /*
    |--------------------------------------------------------------------------
    | kode_vendor wajib berada di body request
    |--------------------------------------------------------------------------
    */
    const payload: {
      notes: string | null
      kode_vendor: string | null
    } = {
      notes: null,
      kode_vendor: kodeVendor,
    }

    console.log('[APPROVE VENDOR PAYLOAD]', payload)

    const response = await axios.patch(
      `/master/vendor/${encodeURIComponent(vendor.public_id)}/approve`,
      payload,
      {
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
        },
      },
    )

    closeAlert()

    showSuccessToast({
      title: 'Berhasil',
      text:
        response.data?.message
        || `Vendor "${vendor.nama_vendor}" berhasil diapprove.`,
    })

    await fetchRows({ diam: true })
    await navigationStore.refreshBadges()
  } catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: 'Error',
      text: getApiErrorMessage(
        error,
        'Gagal approve Vendor.',
      ),
    })
  } finally {
    approveVendorLoading.value = false
  }
}

const openRejectVendor = (vendor: any): void => {
  if (!vendor?.public_id || rejectVendorLoading.value)
    return

  if (vendor.can_approve !== true) {
    showErrorToast({
      title: t('vendor.toast.approveNotApprover'),
      text: t('vendor.toast.approveNotApproverText'),
    })

    return
  }

  rejectVendorTarget.value = vendor
  rejectVendorNotes.value = ''
  rejectVendorSubmitted.value = false
  rejectVendorDialog.value = true
}

const confirmRejectVendor = async (): Promise<void> => {
  if (
    !rejectVendorTarget.value?.public_id
    || rejectVendorLoading.value
  ) {
    return
  }

  rejectVendorSubmitted.value = true

  const notes = rejectVendorNotes.value.trim()

  if (!notes) {
    return
  }

  const target = {
    ...rejectVendorTarget.value,
  }

  /*
  |--------------------------------------------------------------------------
  | Tutup dialog notes terlebih dahulu
  |--------------------------------------------------------------------------
  */
  rejectVendorDialog.value = false

  await nextTick()

  /*
  |--------------------------------------------------------------------------
  | Tunggu animasi VDialog selesai
  |--------------------------------------------------------------------------
  */
  await new Promise<void>(resolve => {
    window.setTimeout(resolve, 250)
  })

  /*
  |--------------------------------------------------------------------------
  | Baru tampilkan SweetAlert
  |--------------------------------------------------------------------------
  */
  const confirm = await showConfirmAlert({
    title: 'Reject Vendor?',
    text: `Vendor "${target.nama_vendor}" akan ditolak.`,
    confirmButtonText: 'Ya, reject',
    cancelButtonText: 'Batal',
  })

  if (!confirm.isConfirmed) {
    /*
    |--------------------------------------------------------------------------
    | Jika batal, buka kembali dialog dan notes tidak hilang
    |--------------------------------------------------------------------------
    */
    rejectVendorDialog.value = true

    return
  }

  await submitRejectVendor(target, notes)
}

const closeRejectVendorDialog = (): void => {
  if (rejectVendorLoading.value)
    return

  rejectVendorDialog.value = false
  rejectVendorTarget.value = null
  rejectVendorNotes.value = ''
  rejectVendorSubmitted.value = false
}

const rejectVendor = async (): Promise<void> => {
  if (
    !rejectVendorTarget.value?.public_id
    || rejectVendorLoading.value
  ) {
    return
  }

  rejectVendorSubmitted.value = true

  const notes = rejectVendorNotes.value.trim()

  /*
  |--------------------------------------------------------------------------
  | Notes wajib karena backend reject Master Vendor juga required
  |--------------------------------------------------------------------------
  */
  if (!notes) {
    showErrorToast({
      title: t('vendor.rejectDialog.notesLabel'),
      text: t('vendor.rejectDialog.notesError'),
    })

    return
  }

  const target = {
    ...rejectVendorTarget.value,
  }

  /*
  |--------------------------------------------------------------------------
  | Tutup dialog notes agar SweetAlert tidak tertutup overlay dialog
  |--------------------------------------------------------------------------
  */
  rejectVendorDialog.value = false

  await nextTick()

  const confirm = await showConfirmAlert({
    title: 'Reject Vendor?',
    text: `Vendor "${target.nama_vendor}" akan ditolak.`,
    confirmButtonText: 'Ya, reject',
    cancelButtonText: 'Batal',
  })

  if (!confirm.isConfirmed) {
    /*
    |--------------------------------------------------------------------------
    | Jika batal, buka kembali dialog dengan notes tetap tersimpan
    |--------------------------------------------------------------------------
    */
    rejectVendorDialog.value = true

    return
  }

  rejectVendorLoading.value = true

  try {
    showLoadingAlert(
      t('vendor.toast.rejectLoadingText'),
      t('vendor.toast.loadingHistorySubtitle'),
    )

    const response = await axios.patch(
      `/master/vendor/${target.public_id}/reject`,
      {
        notes,
      },
      {
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
        },
      },
    )

    closeAlert()

    showSuccessToast({
      title: 'Berhasil',
      text:
        response.data?.message
        || `Vendor "${target.nama_vendor}" berhasil direject.`,
    })

    rejectVendorNotes.value = ''
    rejectVendorTarget.value = null
    rejectVendorSubmitted.value = false
    rejectVendorDialog.value = false

    await fetchRows({ diam: true })
    await navigationStore.refreshBadges()
  } catch (error: unknown) {
    closeAlert()

    /*
    |--------------------------------------------------------------------------
    | Jika gagal, tampilkan kembali dialog agar notes tidak perlu diketik ulang
    |--------------------------------------------------------------------------
    */
    rejectVendorDialog.value = true

    showErrorToast({
      title: 'Error',
      text: getApiErrorMessage(
        error,
        'Gagal reject Vendor.',
      ),
    })
  } finally {
    rejectVendorLoading.value = false
  }
}

const submitRejectVendor = async (
  target: any,
  notes: string,
): Promise<void> => {
  if (
    !target?.public_id
    || rejectVendorLoading.value
  ) {
    return
  }

  rejectVendorLoading.value = true

  try {
    showLoadingAlert(
      t('vendor.toast.rejectLoadingText'),
      t('vendor.toast.loadingHistorySubtitle'),
    )

    const response = await axios.patch(
      `/master/vendor/${target.public_id}/reject`,
      {
        notes,
      },
      {
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
        },
      },
    )

    closeAlert()

    showSuccessToast({
      title: 'Berhasil',
      text:
        response.data?.message
        || `Vendor "${target.nama_vendor}" berhasil direject.`,
    })

    rejectVendorDialog.value = false
    rejectVendorTarget.value = null
    rejectVendorNotes.value = ''
    rejectVendorSubmitted.value = false

    await fetchRows({ diam: true })
    await navigationStore.refreshBadges()
  } catch (error: unknown) {
    closeAlert()

    /*
    |--------------------------------------------------------------------------
    | Buka kembali dialog agar notes dapat dikoreksi
    |--------------------------------------------------------------------------
    */
    rejectVendorDialog.value = true

    showErrorToast({
      title: 'Error',
      text: getApiErrorMessage(
        error,
        'Gagal reject Vendor.',
      ),
    })
  } finally {
    rejectVendorLoading.value = false
  }
}

// =========================
// Main state
// =========================
const loading = ref<boolean>(false)
const rows = ref<Vendor[]>([])
const isVendorDraft = (vendor: any): boolean => {
  return String(vendor?.status_approval || '').toUpperCase() === 'DRAFT'
}

// =========================
// Filters
// =========================
const searchQuery = ref<string | null>('')
const selectedStatus = ref<string>('all')

const statusItems = computed(() => [
  { title: t('vendor.list.filters.statusAll'), value: 'all' },
  { title: t('vendor.list.filters.statusActive'), value: 'true' },
  { title: t('vendor.list.filters.statusInactive'), value: 'false' },
])

// =========================
// Pagination
// =========================
const rowPerPage = ref<number>(10)
const currentPage = ref<number>(1)
const totalPage = ref<number>(1)
const totalRows = ref<number>(0)

const paginationData = computed<string>(() => {
  if (totalRows.value === 0) {
    return '0-0 of 0'
  }

  const firstIndex = (currentPage.value - 1) * rowPerPage.value + 1
  const lastIndex = Math.min(
    currentPage.value * rowPerPage.value,
    totalRows.value,
  )

  return `${firstIndex}-${lastIndex} of ${totalRows.value}`
})

// =========================
// Detail Vendor
// =========================

interface MasterDokumenItem {
  id: number
  nama_dokumen: string
  deskripsi?: string | null
}

interface MasterTransaksiItem { 
  id: number 
  kategori: string | null 
  pasal_pajak: string | null 
}

const detailDialog = ref(false)
const detailLoading = ref(false)
const detailError = ref('')

const detailVendor = ref<any | null>(null)
const detailVendorPublicId = ref('')

const loadingTransaksi = ref(false)
const transaksiError = ref('')

const masterDokumen = ref<MasterDokumenItem[]>([])
const masterTransaksi = ref<MasterTransaksiItem[]>([])

const isVendorPKP = computed(() => {
  return String(detailVendor.value?.status_pkp ?? '').toLowerCase() === 'pkp'
})

const loadMasterDokumen = async (): Promise<void> => {
  try {
    const response = await axios.get('/master/dokumen-pendukung')
    masterDokumen.value = Array.isArray(response.data?.data) ? response.data.data : []
  } catch (error) {
    console.error('[Vendor] LOAD MASTER DOKUMEN ERROR:', error)
  }
}

const loadTransaksi = async (): Promise<void> => {
  loadingTransaksi.value = true
  transaksiError.value = ''

  try {
    const response = await axios.get('/master/keterangan-transaksi')
    masterTransaksi.value = Array.isArray(response.data?.data)
      ? response.data.data
      : []
  } catch (error: unknown) {
    const err = error as AxiosErrorShape
    transaksiError.value = getApiErrorMessage(err, 'Gagal memuat data transaksi')
    console.error('[Vendor] LOAD TRANSAKSI ERROR:', err)
  } finally {
    loadingTransaksi.value = false
  }
}

const openDetail = async (publicId: string): Promise<void> => {
  if (!publicId) return

  detailDialog.value = true
  detailLoading.value = true
  detailError.value = ''
  detailVendor.value = null
  detailVendorPublicId.value = publicId

  try {
    const response = await axios.get(`/master/vendor/${publicId}`)
    const detail = response.data?.data

    if (!detail) {
      throw new Error('Data vendor tidak ditemukan')
    }

    detailVendor.value = detail
  } catch (error: unknown) {
    const err = error as AxiosErrorShape
    detailError.value = getApiErrorMessage(err, 'Gagal memuat detail vendor')

    showErrorToast({
      title: 'Error',
      text: detailError.value,
    })
  } finally {
    detailLoading.value = false
  }
}

const closeDetail = (): void => {
  detailDialog.value = false
  detailLoading.value = false
  detailError.value = ''
  detailVendor.value = null
  detailVendorPublicId.value = ''
}

const openDokumenFile = (url?: string | null): void => {
  if (!url) return
  window.open(url, '_blank', 'noopener,noreferrer')
}

const getJenisPerusahaanLabel = (value: string | number | null | undefined): string => {
  const map: Record<string, string> = {
    '1': 'Orang Pribadi / Perorangan',
    '2': 'Firma / CV / PD',
    '3': 'PT / Perseroan',
  }

  return map[String(value ?? '')] || '-'
}

const getDokumenName = (dokumenId: number): string => {
  const item = masterDokumen.value.find(doc => doc.id === dokumenId)
  if (!item) return `Dokumen ID: ${dokumenId}`

  return [item.nama_dokumen, item.deskripsi].filter(Boolean).join(' ')
}

const groupedDokumenFiles = computed(() => {
  const files = detailVendor.value?.dokumen_files ?? []

  const grouped: Record<number, typeof files> = {}

  files.forEach((file: any) => {
    if (!grouped[file.dokumen_id]) {
      grouped[file.dokumen_id] = []
    }

    grouped[file.dokumen_id].push(file)
  })

  return Object.entries(grouped).map(([dokumenId, items]) => ({
    dokumen_id: Number(dokumenId),
    dokumen_name: getDokumenName(Number(dokumenId)),
    files: items,
  }))
})

const selectedTransaksiList = computed(() => {
  const ids = detailVendor.value?.transaksi_ids ?? []

  return ids
    .map((id: number) => {
      const item = masterTransaksi.value.find(trx => trx.id === id)

      if (!item) {
        return {
          id,
          label: `Transaksi ID ${id}`,
        }
      }

      const parts = [item.kategori, item.pasal_pajak].filter(Boolean)

      return {
        id,
        label: parts.length ? parts.join(' - ') : `Transaksi ID ${id}`,
      }
    })
})

const submitVendorLoading = ref(false)

const submitVendor = async (vendor: any): Promise<void> => {
  if (!vendor?.public_id || submitVendorLoading.value)
    return

  const confirm = await showConfirmAlert({
    title: 'Submit Vendor?',
    text: `Vendor "${vendor.nama_vendor}" akan masuk proses approval.`,
    confirmButtonText: 'Ya, submit',
    cancelButtonText: 'Batal',
  })

  if (!confirm.isConfirmed)
    return

  submitVendorLoading.value = true

  try {
    showLoadingAlert(
      t('vendor.toast.submitLoadingText'),
      t('vendor.toast.loadingHistorySubtitle'),
    )

    const response = await axios.patch(
      `/master/vendor/${vendor.public_id}/submit`,
      {},
      {
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
        },
      },
    )

    closeAlert()

    showSuccessToast({
      title: 'Berhasil',
      text:
        response.data?.message
        || `Vendor "${vendor.nama_vendor}" berhasil disubmit.`,
    })

    await fetchRows({ diam: true })
    await navigationStore.refreshBadges()
  } catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: 'Error',
      text: getApiErrorMessage(
        error,
        'Gagal submit Vendor',
      ),
    })
  } finally {
    submitVendorLoading.value = false
  }
}

const isVendorRejected = (vendor: Vendor): boolean => {
  return String(vendor.status_approval ?? '')
    .trim()
    .toUpperCase() === 'REJECTED'
}

// =========================
// Snackbar
// =========================
const snackbar = ref<boolean>(false)
const snackText = ref<string>('')
const snackColor = ref<SnackbarColor>('success')
const snackTimeout = ref<number>(3000)

const notify = (
  text: string,
  color: SnackbarColor = 'success',
  timeout = 3000,
): void => {
  snackText.value = text
  snackColor.value = color
  snackTimeout.value = timeout
  snackbar.value = true
}

// =========================
// Delete Vendor
// =========================
const deleteLoading = ref<boolean>(false)

const openDelete = async (row: Vendor): Promise<void> => {
  if (deleteLoading.value) return

  const vendorPublicId = row.public_id
  const vendorName = row.nama_vendor || '-'

  if (!vendorPublicId) {
    showErrorToast({
      title: t('vendor.toast.invalidVendor'),
      text: t('vendor.toast.invalidVendorText'),
    })

    return
  }

  const confirm = await showConfirmAlert({
    icon: 'question',
    title: 'Hapus Vendor?',
    html: `Apakah Anda yakin ingin menghapus vendor <strong>${vendorName}</strong>?`,
    confirmButtonText: 'Ya, hapus',
    cancelButtonText: 'Batal',
  })

  if (!confirm.isConfirmed) return

  deleteLoading.value = true

  try {
    showLoadingAlert(
      t('vendor.toast.deleteLoadingText'),
      t('vendor.toast.loadingHistorySubtitle'),
    )

    const response = await axios.delete(
      `/master/vendor/${encodeURIComponent(vendorPublicId)}`,
      {
        headers: {
          Accept: 'application/json',
        },
      },
    )

    closeAlert()

    if (response.data?.success) {
      showSuccessToast({
        title: 'Berhasil',
        text: `Vendor "${vendorName}" berhasil dihapus`,
      })

      await fetchRows({ diam: true })

      return
    }

    showErrorToast({
      title: 'Gagal',
      text: response.data?.message || 'Gagal menghapus vendor',
    })
  } catch (error: unknown) {
    closeAlert()

    const err = error as AxiosErrorShape

    showErrorToast({
      title: 'Gagal',
      text: getApiErrorMessage(
        err,
        'Gagal menghapus vendor',
      ),
    })

    console.error('[Vendor] DELETE ERROR:', err)
  } finally {
    deleteLoading.value = false
  }
}

// =========================
// Helpers
// =========================
const buildParams = (): VendorQueryParams => {
  const params: VendorQueryParams = {
    page: currentPage.value,
    per_page: rowPerPage.value,
  }

  const keyword = (searchQuery.value ?? '').trim()

  if (keyword !== '') {
    params.search = keyword
  }

  if (selectedStatus.value !== 'all') {
    params.is_active = selectedStatus.value
  }

  return params
}

const resetFilters = async (): Promise<void> => {
  searchQuery.value = ''
  selectedStatus.value = 'all'
  currentPage.value = 1
  await fetchRows()
}

// =========================
// Fetch data
// =========================
/*
|--------------------------------------------------------------------------
| Nomor urut permintaan daftar
|--------------------------------------------------------------------------
| Penahan "sedang memuat" di bawah hanya berlaku bagi pemuatan yang terdengar.
| Penyegaran senyap TIDAK boleh ikut ditahan: kalau giliran polling kebetulan
| sedang berjalan, penyegaran sesudah tindakan akan terbuang -- dan layar
| tetap memperlihatkan status lama walaupun servernya sudah benar. Itu persis
| kegagalan yang paling sulit dipercaya: senyap, dan tidak terbarui.
|
| Konsekuensinya dua permintaan bisa berangkat bersamaan, jadi nomor urut ini
| yang menentukan siapa yang berhak menulis ke layar: hanya yang terakhir.
|--------------------------------------------------------------------------
*/
let nomorPermintaanDaftar = 0

/*
| Penanganan kegagalan muat daftar, dipisah dari fetch-nya supaya alur
| jawaban yang berhasil tetap bisa dibaca sekali lihat.
*/
const tanganiGagalMuat = (error: unknown, diam: boolean): void => {
  const err = error as AxiosErrorShape

  /*
  | Penyegaran senyap TIDAK mengosongkan tabel: data yang masih terbaca lebih
  | berguna daripada tabel yang mendadak kosong, dan basinya sudah ditandai
  | jam penyegaran di kepala tabel.
  */
  if (!diam) {
    rows.value = []
    totalRows.value = 0
    totalPage.value = 1
  }

  /*
  * Token tidak ada atau sudah kedaluwarsa.
  * Jangan tampilkan toast "Unauthenticated"
  * ketika user diarahkan ke halaman login.
  */
  if (err.response?.status === 401)
    return

  loadError.value = true

  console.error(
    '[Vendor] FETCH ERROR:',
    err,
  )

  /*
  | Senyap hanya berlaku untuk pengumumannya, bukan untuk kegagalannya:
  | kegagalan pertama dalam satu rentetan tetap diberitahukan, sisanya
  | ditahan supaya tab yang ditinggal berjam-jam tidak menumpuk toast.
  */
  if (tandaiGagal(diam)) {
    showErrorToast({
      title: 'Error',
      text: getApiErrorMessage(
        err,
        'Gagal memuat data vendor',
      ),
    })
  }
}

const fetchRows = async (opsi: OpsiMuat = {}): Promise<void> => {
  const diam = opsi.diam === true

  if (!diam && loading.value) return

  const nomorPermintaan = ++nomorPermintaanDaftar

  if (!diam)
    loading.value = true

  loadError.value = false

  try {
    const params = buildParams()

    const response = await axios.get<VendorListResponse>('/master/vendor', {
      params,
    })

    const data = response.data

    /*
    | Jawaban basi: sudah ada permintaan yang lebih baru sesudah yang ini
    | berangkat, jadi hasilnya dibuang tanpa menyentuh apa pun di layar.
    */
    if (nomorPermintaan !== nomorPermintaanDaftar)
      return

    rows.value = Array.isArray(data?.data) ? data.data : []
    totalRows.value = Number(data?.total ?? 0)

    const lastPage = Number(data?.last_page ?? 1)
    totalPage.value = lastPage > 0 ? lastPage : 1

    if (currentPage.value > totalPage.value) {
      currentPage.value = totalPage.value
    }

    const responseAbilities = data.abilities ?? {
      can_view: false,
      view_scope: 'NONE',
      can_create: false,
      can_update: false,
      can_submit: false,
      can_delete: false,
    }

    abilities.value = {
      can_view: responseAbilities.can_view === true,
      view_scope: responseAbilities.view_scope ?? 'NONE',
      can_create: responseAbilities.can_create === true,
      can_update: responseAbilities.can_update === true,
      can_submit: responseAbilities.can_submit === true,
      can_delete: responseAbilities.can_delete === true,
    }

    /* Jawaban server sudah masuk -- barulah jamnya boleh maju. */
    tandaiBerhasil()
  } catch (error: unknown) {
    /* Kegagalan dari permintaan basi juga tidak boleh mengubah layar. */
    if (nomorPermintaan === nomorPermintaanDaftar)
      tanganiGagalMuat(error, diam)
  } finally {
    /*
    | Hanya pemuatan yang terdengar yang menyalakan penandanya, jadi hanya ia
    | yang boleh memadamkannya. Dan karena penahan di atas memastikan tidak
    | pernah ada dua pemuatan terdengar sekaligus, tidak ada yang bisa
    | memadamkan penanda milik permintaan lain.
    */
    if (!diam)
      loading.value = false
  }
}

/*
| Penyegaran berkala, senyap.
|
| Pemuatan pertama sudah dikerjakan onMounted, dan di sana ia berbarengan
| dengan pemuatan lainnya. Dibiarkan segera di sini, permintaannya berangkat
| dua kali setiap halaman dibuka.
*/
/*
| Jalur cepat: lonceng notifikasi yang menyegarkan daftar ini.
|
| Begitu ada kabar baru untuk modul ini, daftarnya ikut disegarkan -- senyap,
| dalam hitungan detik, tanpa halaman ini ikut bertanya ke server sesering
| loncengnya. Kode modulnya yang diminta, bukan nama event-nya; lihat
| useNotificationRefresh untuk alasannya.
*/
useNotificationRefresh('master_vendor', () => fetchRows({ diam: true }))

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

// =========================
// Watchers
// =========================
let searchDebounceTimer: ReturnType<typeof setTimeout> | null = null

watch(searchQuery, () => {
  if (searchDebounceTimer) {
    clearTimeout(searchDebounceTimer)
  }

  searchDebounceTimer = setTimeout(() => {
    if (currentPage.value !== 1) {
      currentPage.value = 1
      return
    }

    fetchRows()
  }, 400)
})

watch(selectedStatus, async () => {
  currentPage.value = 1
  await fetchRows()
})

watch(rowPerPage, async () => {
  currentPage.value = 1
  await fetchRows()
})

watch(currentPage, async (newPage, oldPage) => {
  if (newPage !== oldPage) {
    await fetchRows()
  }
})

onBeforeUnmount(() => {
  if (searchDebounceTimer) {
    clearTimeout(searchDebounceTimer)
  }
})

// =========================
// Initial load
// =========================
onMounted(async () => {

  await permissionStore.loadPermissions()

  if (!canView.value) {
    await router.replace('/forbidden')
    return
  }

  isCheckingPermission.value = false

  await Promise.all([
    fetchRows(),
    loadMasterDokumen(),
    loadTransaksi(),
  ])

  const success = route.query.success

  if (success) {
    await router.replace({
      path: '/master/vendor',
      query: {},
    })

    setTimeout(() => {
      if (success === 'created') {
        showSuccessToast({
          title: 'Berhasil',
          text: 'Data Vendor berhasil disimpan.',
        })
      }

      if (success === 'updated') {
        showSuccessToast({
          title: 'Berhasil',
          text: 'Data Vendor berhasil diperbarui.',
        })
      }
    }, 300)
  }
})
</script>

<template>
  <section>
    <!-- Filters -->
    <VCard :title="t('vendor.list.filters.title')" class="mb-6">
      <VCardText>
        <VRow>
          <VCol cols="12" sm="5">
            <VTextField
              v-model="searchQuery"
              :label="t('vendor.list.filters.searchLabel')"
              :placeholder="t('vendor.list.filters.searchPlaceholder')"
              density="compact"
              clearable
            />
          </VCol>

          <VCol cols="12" sm="4">
            <VSelect
              v-model="selectedStatus"
              :label="t('vendor.list.filters.statusLabel')"
              :items="statusItems"
              item-title="title"
              item-value="value"
              density="compact"
            />
          </VCol>

          <VCol cols="12" sm="3" class="d-flex align-end">
            <VBtn
              color="secondary"
              prepend-icon="tabler-refresh"
              block
              @click="resetFilters"
              class="text-none"
            >
              {{ t('vendor.list.filters.resetButton') }}
            </VBtn>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- Table -->
    <VCard>
      <VCardText class="d-flex flex-wrap gap-4 align-center">
        <VBtn color="primary" @click="goToCreate" class="text-none" v-if="abilities.can_create" prepend-icon="tabler-plus">
        {{ t('vendor.list.buttons.createButton') }}
        </VBtn>

        <VSpacer />

        <ListRefreshStamp
          :at="disegarkanPada"
          :time="jamSegar"
          :failures="gagalBeruntun"
        />

        <div class="d-flex align-center gap-2">
          <!-- LOADING -->
          <VChip
            v-if="loading"
            size="small"
            variant="tonal"
          >
            {{ t('vendor.list.buttons.loadingText') }}
          </VChip>

          <!-- ERROR -->
          <VBtn
            v-else-if="loadError"
            size="small"
            color="error"
            variant="tonal"
            prepend-icon="tabler-refresh"
            @click="fetchRows"
          >
            {{ t('vendor.list.buttons.reloadData') }}
          </VBtn>
        </div>
      </VCardText>

      <VDivider />

      <VTable class="text-no-wrap">
        <thead>
          <tr>
            <th scope="col">{{ t('vendor.list.table.headers.no') }}</th>
            <th scope="col">{{ t('vendor.list.table.headers.code') }}</th>
            <th scope="col">{{ t('vendor.list.table.headers.name') }}</th>
            <th scope="col">{{ t('vendor.list.table.headers.initial') }}</th>
            <th scope="col">{{ t('vendor.list.table.headers.status') }}</th>
            <th scope="col">{{ t('vendor.list.table.headers.submissionStatus') }}</th>
            <th scope="col" class="text-center" style="width: 5rem;">{{ t('vendor.list.table.headers.actions') }}</th>
          </tr>
        </thead>

        <tbody>
          <tr v-for="(v, index) in rows" :key="v.id" :class="{
            'vendor-row-need-approval': v.is_waiting_my_approval,
          }">
            <td class="text-medium-emphasis">{{ index + 1 }}</td>
            <td>
              <div class="d-flex flex-column gap-1">
                <div class="font-weight-medium">
                  {{ v.kode_vendor || '-' }}
                </div>

                <VChip
                  v-if="v.is_waiting_my_approval === true"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                >
                  <VIcon
                    icon="tabler-alert-circle"
                    size="14"
                    start
                  />
                  {{ t('vendor.list.table.waitingApprovalBadge') }}
                </VChip>
              </div>
            </td>
            <td class="text-medium-emphasis">{{ v.nama_vendor }}</td>
            <td class="text-medium-emphasis">{{ v.inisial_vendor ?? '-' }}</td>
            <td>
              <VChip :color="v.is_active ? 'success' : 'secondary'" size="small">
                {{ v.is_active ? t('vendor.list.table.statusActive') : t('vendor.list.table.statusInactive') }}
              </VChip>
            </td>
            <td>
              <VChip
                :color="
                  v.status_approval === 'DRAFT'
                    ? 'secondary'
                    : v.status_approval === 'APPROVED'
                    ? 'success'
                    : v.status_approval === 'REJECTED'
                    ? 'error'
                    : v.status_approval === 'PENDING REVIEW'
                    ? 'warning'
                    : 'secondary'
                "
                size="small"
              >
                {{toTitleCase(v.status_approval)}}
              </VChip>
            </td>
            <td class="text-center" style="width: 5rem;">
              <VBtn size="x-small" color="default" variant="plain" icon>
                <VIcon size="24" icon="mdi-dots-vertical" />

                <VMenu activator="parent">
                  <VList>
                    <!-- Selalu muncul -->
                    <VListItem
                      href="javascript:void(0)"
                      @click="openDetail(v.public_id)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-eye"
                          :size="20"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle>{{ t('vendor.list.menu.viewDetail') }}</VListItemTitle>
                    </VListItem>

                    <VListItem
                      @click="openApprovalHistory(v)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-history"
                          size="20"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle>
                        {{ t('vendor.list.menu.approvalHistory') }}
                      </VListItemTitle>
                    </VListItem>

                    <!-- Hanya muncul jika DRAFT -->
                    <template v-if="isVendorDraft(v)">
                      <VListItem
                        v-if="v.can_update === true"
                        href="javascript:void(0)"
                        @click="goToEdit(v.public_id)"
                      >
                        <template #prepend>
                          <VIcon
                            icon="mdi-pencil-outline"
                            :size="20"
                            class="me-3"
                          />
                        </template>

                        <VListItemTitle>
                          {{ t('vendor.list.menu.edit') }}
                        </VListItemTitle>
                      </VListItem>

                      <VListItem
                        v-if="v.can_submit === true"
                        :disabled="submitVendorLoading"
                        @click="submitVendor(v)"
                      >
                        <template #prepend>
                          <VIcon
                            icon="mdi-send-outline"
                            :size="20"
                            class="me-3"
                          />
                        </template>

                        <VListItemTitle>
                          {{ t('vendor.list.menu.submit') }}
                        </VListItemTitle>
                      </VListItem>

                      <VListItem
                        v-if="v.can_delete === true"
                        href="javascript:void(0)"
                        class="text-error"
                        @click="openDelete(v)"
                      >
                        <template #prepend>
                          <VIcon
                            icon="mdi-delete-outline"
                            :size="20"
                            class="me-3"
                          />
                        </template>

                        <VListItemTitle class="text-error">
                          {{ t('vendor.list.menu.delete') }}
                        </VListItemTitle>
                      </VListItem>
                    </template>

                    <VListItem
                      v-if="!isVendorRejected(v) && canUpdate"
                      href="javascript:void(0)"
                      @click="openStatusDialog(v)"
                    >
                      <template #prepend>
                        <VIcon
                          :icon="
                            v.is_active
                              ? 'mdi-toggle-switch-off-outline'
                              : 'mdi-toggle-switch-outline'
                          "
                          :size="20"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle>
                        {{ v.is_active ? t('vendor.list.menu.deactivate') : t('vendor.list.menu.activate') }}
                      </VListItemTitle>
                    </VListItem>

                    <!-- ========================= -->
                    <!-- ACTION PENDING REVIEW -->
                    <!-- ========================= -->
                    <template v-if="String(v.status_approval).toUpperCase() === 'PENDING REVIEW'">
                      <VListItem v-if="v.can_approve === true" @click="approveVendor(v)">
                        <template #prepend>
                          <VIcon
                            icon="mdi-check-circle-outline"
                            :size="20"
                            class="me-3"
                            color="success"
                          />
                        </template>

                        <VListItemTitle>
                          {{ t('vendor.list.menu.approve') }}
                        </VListItemTitle>
                      </VListItem>

                      <VListItem v-if="v.can_approve === true" :disabled="rejectVendorLoading" @click="openRejectVendor(v)">
                        <template #prepend>
                          <VIcon
                            icon="mdi-close-circle-outline"
                            :size="20"
                            class="me-3"
                            color="error"
                          />
                        </template>

                        <VListItemTitle>
                          {{ t('vendor.list.menu.reject') }}
                        </VListItemTitle>
                      </VListItem>
                    </template>
                  </VList>
                </VMenu>
              </VBtn>
            </td>
          </tr>
        </tbody>

        <tfoot v-show="!rows.length && !loading">
          <tr>
            <td colspan="8" class="text-center">
              {{ t('vendor.list.table.noDataAvailable') }}
            </td>
          </tr>
        </tfoot>
      </VTable>

      <VDivider />

      <!-- Footer pagination -->
      <VCardText class="d-flex align-center flex-wrap justify-end gap-4 pa-2">
        <div class="d-flex align-center me-3" style="width: 220px;">
          <span class="text-no-wrap me-3">{{ t('vendor.list.pagination.rowsPerPage') }}</span>

          <VSelect
            v-model="rowPerPage"
            density="compact"
            variant="plain"
            class="user-pagination-select"
            :items="[10, 20, 30, 50]"
          />
        </div>

        <div class="d-flex align-center">
          <h6 class="text-sm font-weight-regular">
            {{ paginationData }}
          </h6>

          <VPagination
            v-model="currentPage"
            size="small"
            :total-visible="1"
            :length="totalPage"
          />
        </div>
      </VCardText>
    </VCard>

    <!-- Confirm Update Status -->
    <VDialog v-model="statusDialog" max-width="420">
      <VCard>
        <VCardTitle class="text-h6">
          {{ t('vendor.statusDialog.title') }}
        </VCardTitle>

        <VCardText v-if="statusTarget">
          Apakah Anda yakin ingin mengubah status vendor
          <strong>{{ statusTarget.nama_vendor }}</strong>
          menjadi
          <strong>{{ statusTarget.is_active ? 'nonaktif' : 'aktif' }}</strong>?
        </VCardText>

        <VCardActions class="justify-end">
          <VBtn
            variant="text"
            color="secondary"
            :disabled="statusLoading"
            @click="closeStatusDialog"
          >
            {{ t('vendor.statusDialog.cancelButton') }}
          </VBtn>

          <VBtn
            color="warning"
            :loading="statusLoading"
            @click="confirmUpdateStatus"
          >
            {{ t('vendor.statusDialog.confirmButton') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Detail vendor -->
     <VDialog
        v-model="detailDialog"
        max-width="1100"
        scrollable
      >
        <VCard rounded="lg">
          <!-- Header -->
          <VCardItem class="px-6 py-5">
            <template #prepend>
              <VAvatar
                size="42"
                color="primary"
                variant="tonal"
              >
                <VIcon icon="tabler-building-store" />
              </VAvatar>
            </template>

            <VCardTitle class="text-h5 font-weight-bold">
              Detail Vendor
            </VCardTitle>

            <VCardSubtitle>
              Informasi lengkap vendor
            </VCardSubtitle>

            <template #append>
              <VBtn
                icon
                variant="text"
                @click="closeDetail"
              >
                <VIcon icon="tabler-x" />
              </VBtn>
            </template>
          </VCardItem>

          <VDivider />

          <VCardText class="pa-6">
            <!-- loading -->
            <div v-if="detailLoading" class="py-10">
              <div class="d-flex flex-column align-center justify-center ga-4">
                <VProgressCircular indeterminate color="primary" size="40" />
                <div class="text-medium-emphasis">Memuat detail vendor...</div>
              </div>
            </div>

            <!-- error -->
            <VAlert
              v-else-if="detailError"
              type="error"
              variant="tonal"
              border="start"
            >
              {{ detailError }}
            </VAlert>

            <!-- content -->
            <div v-else-if="detailVendor" class="vendor-detail-content">
              <!-- Ringkasan -->
              <div class="mb-8">
                <div class="d-flex flex-wrap justify-space-between align-center ga-4">
                  <div>
                    <div class="text-h5 font-weight-bold">
                      {{ detailVendor.nama_vendor || '-' }}
                    </div>

                    <div class="vendor-summary-meta mt-2">
                      <div class="vendor-summary-item">
                        <span class="vendor-summary-label">
                          Kode Vendor
                        </span>

                        <span class="vendor-summary-value">
                          {{ detailVendor.kode_vendor || '-' }}
                        </span>
                      </div>

                      <div class="vendor-summary-item">
                        <span class="vendor-summary-label">
                          Inisial Vendor
                        </span>

                        <span class="vendor-summary-value">
                          {{ detailVendor.inisial_vendor || '-' }}
                        </span>
                      </div>
                    </div>
                  </div>

                  <div class="d-flex flex-wrap ga-2">
                    <VChip
                      :color="detailVendor.is_active ? 'success' : 'error'"
                      variant="tonal"
                    >
                      {{ detailVendor.is_active ? 'Aktif' : 'Nonaktif' }}
                    </VChip>
                  </div>
                </div>
              </div>

              <!-- Informasi Aktivitas -->
<section class="detail-section">
  <div class="detail-section-title">
    Informasi Aktivitas
  </div>

  <VRow>
    <!-- Dibuat -->
    <VCol
      cols="12"
      md="4"
    >
      <VCard
        variant="tonal"
        color="primary"
        class="h-100"
      >
        <VCardText>
          <div class="d-flex align-start ga-3">
            <VAvatar
              size="38"
              color="primary"
              variant="tonal"
            >
              <VIcon
                icon="tabler-user-plus"
                size="20"
              />
            </VAvatar>

            <div>
              <div class="text-caption text-medium-emphasis">
                Dibuat oleh
              </div>

              <div class="font-weight-medium">
                {{ detailVendor.created_by_name || '-' }}
              </div>

              <div class="text-caption text-medium-emphasis mt-2">
                Dibuat pada
              </div>

              <div class="text-body-2">
                {{ formatAuditDateTime(detailVendor.created_at) }}
              </div>
            </div>
          </div>
        </VCardText>
      </VCard>
    </VCol>

    <!-- Diupdate -->
    <VCol
      cols="12"
      md="4"
    >
      <VCard
        variant="tonal"
        color="warning"
        class="h-100"
      >
        <VCardText>
          <div class="d-flex align-start ga-3">
            <VAvatar
              size="38"
              color="warning"
              variant="tonal"
            >
              <VIcon
                icon="tabler-edit"
                size="20"
              />
            </VAvatar>

            <div>
              <div class="text-caption text-medium-emphasis">
                Diupdate oleh
              </div>

              <div class="font-weight-medium">
                {{ detailVendor.updated_by_name || '-' }}
              </div>

              <div class="text-caption text-medium-emphasis mt-2">
                Diupdate pada
              </div>

              <div class="text-body-2">
                {{ formatAuditDateTime(detailVendor.updated_at) }}
              </div>
            </div>
          </div>
        </VCardText>
      </VCard>
    </VCol>

    <!-- Disubmit -->
    <VCol
      cols="12"
      md="4"
    >
      <VCard
        variant="tonal"
        color="success"
        class="h-100"
      >
        <VCardText>
          <div class="d-flex align-start ga-3">
            <VAvatar
              size="38"
              color="success"
              variant="tonal"
            >
              <VIcon
                icon="tabler-send"
                size="20"
              />
            </VAvatar>

            <div>
              <div class="text-caption text-medium-emphasis">
                Disubmit oleh
              </div>

              <div class="font-weight-medium">
                {{ detailVendor.submitted_by_name || '-' }}
              </div>

              <div class="text-caption text-medium-emphasis mt-2">
                Disubmit pada
              </div>

              <div class="text-body-2">
                {{ formatAuditDateTime(detailVendor.submitted_at) }}
              </div>
            </div>
          </div>
        </VCardText>
      </VCard>
    </VCol>
  </VRow>
</section>

              <!-- Data Utama Vendor -->
              <section class="detail-section">
                <div class="detail-section-title">Data Vendor</div>

                <VRow>
                  <VCol cols="12" md="6">
                    <div class="detail-item">
                      <div class="detail-label">Nama Vendor</div>
                      <div class="detail-value">{{ detailVendor.nama_vendor || '-' }}</div>
                    </div>

                    <div class="detail-item">
                      <div class="detail-label">Inisial Vendor</div>
                      <div class="detail-value">{{ detailVendor.inisial_vendor || '-' }}</div>
                    </div>

                    <div class="detail-item">
                      <div class="detail-label">Jenis Perusahaan</div>
                      <div class="detail-value">{{ getJenisPerusahaanLabel(detailVendor.jenis_perusahaan) }}</div>
                    </div>

                    <div class="detail-item">
                      <div class="detail-label">Kategori Vendor</div>
                      <div class="detail-value">{{ formatKategoriVendor(detailVendor.kategori_vendor) || '-' }}</div>
                    </div>

                    <div class="detail-item">
                      <div class="detail-label">Department Vendor</div>
                      <div class="detail-value">{{ detailVendor.department.label || '-' }}</div>
                    </div>
                  </VCol>

                  <VCol cols="12" md="6">
                    <div class="detail-item">
                      <div class="detail-label">Nomor KTP</div>
                      <div class="detail-value">{{ detailVendor.nomor_ktp || '-' }}</div>
                    </div>

                    <div class="detail-item">
                      <div class="detail-label">Telepon</div>
                      <div class="detail-value">{{ detailVendor.telepon || '-' }}</div>
                    </div>

                    <div class="detail-item">
                      <div class="detail-label">Fax</div>
                      <div class="detail-value">{{ detailVendor.fax || '-' }}</div>
                    </div>

                    <div class="detail-item">
                      <div class="detail-label">Email</div>
                      <div class="detail-value">{{ detailVendor.email || '-' }}</div>
                    </div>
                  </VCol>

                  <VCol cols="12">
                    <div class="detail-item">
                      <div class="detail-label">Alamat</div>
                      <div class="detail-value">{{ detailVendor.alamat || '-' }}</div>
                    </div>
                  </VCol>
                </VRow>
              </section>

              <!-- Data PIC -->
              <section class="detail-section">
                <div class="detail-section-title">Data PIC</div>

                <VRow>
                  <VCol cols="12" md="3">
                    <div class="detail-item">
                      <div class="detail-label">Nama PIC</div>
                      <div class="detail-value">{{ detailVendor.contact_nama || '-' }}</div>
                    </div>
                  </VCol>

                  <VCol cols="12" md="3">
                    <div class="detail-item">
                      <div class="detail-label">Jabatan PIC</div>
                      <div class="detail-value">{{ detailVendor.contact_jabatan || '-' }}</div>
                    </div>
                  </VCol>

                  <VCol cols="12" md="3">
                    <div class="detail-item">
                      <div class="detail-label">HP PIC</div>
                      <div class="detail-value">{{ detailVendor.contact_hp || '-' }}</div>
                    </div>
                  </VCol>

                  <VCol cols="12" md="3">
                    <div class="detail-item">
                      <div class="detail-label">Email PIC</div>
                      <div class="detail-value">{{ detailVendor.contact_email || '-' }}</div>
                    </div>
                  </VCol>
                </VRow>
              </section>

              <!-- Data Pajak / PKP -->
              <section class="detail-section">
                <div class="detail-section-title">Data Pajak / PKP</div>

                <!-- jika NON PKP -->
                <VRow v-if="!isVendorPKP">
                  <VCol cols="12" md="4">
                    <div class="detail-item">
                      <div class="detail-label">Status PKP</div>
                      <div class="detail-value">{{ formatStatusPKP(detailVendor.status_pkp) }}</div>
                    </div>
                  </VCol>
                </VRow>

                <!-- jika PKP -->
                <div v-else>
                  <VRow class="mb-4">
                    <VCol cols="12">
                      <div class="detail-item mb-0">
                        <div class="detail-label">Status PKP</div>
                        <div class="detail-value">{{ formatStatusPKP(detailVendor.status_pkp) }}</div>
                      </div>
                    </VCol>
                  </VRow>

                  <VRow class="pkp-split-row">
                    <!-- kiri : NPWP -->
                    <VCol cols="12" md="6" class="pkp-col pkp-col-left">
                      <div class="text-subtitle-2 font-weight-bold mb-4">Data NPWP</div>

                      <div class="detail-item">
                        <div class="detail-label">NPWP</div>
                        <div class="detail-value">{{ detailVendor.npwp || '-' }}</div>
                      </div>

                      <div class="detail-item mb-0">
                        <div class="detail-label">Alamat NPWP</div>
                        <div class="detail-value">{{ detailVendor.npwp_alamat || '-' }}</div>
                      </div>
                    </VCol>

                    <!-- kanan : SPPKP -->
                    <VCol cols="12" md="6" class="pkp-col pkp-col-right">
                      <div class="text-subtitle-2 font-weight-bold mb-4">Data SPPKP</div>

                      <div class="detail-item">
                        <div class="detail-label">No. SPPKP</div>
                        <div class="detail-value">{{ detailVendor.sppkp_nomor || '-' }}</div>
                      </div>

                      <div class="detail-item">
                        <div class="detail-label">Tanggal SPPKP</div>
                        <div class="detail-value">{{ detailVendor.sppkp_tanggal || '-' }}</div>
                      </div>

                      <div class="detail-item">
                        <div class="detail-label">Alamat sama seperti NPWP</div>
                        <div class="detail-value">{{ detailVendor.same_as_npwp ? 'Ya' : 'Tidak' }}</div>
                      </div>

                      <div class="detail-item mb-0">
                        <div class="detail-label">Alamat SPPKP</div>
                        <div class="detail-value">{{ detailVendor.sppkp_alamat || '-' }}</div>
                      </div>
                    </VCol>
                  </VRow>
                </div>
              </section>

              <!-- Data Pembayaran -->
              <section class="detail-section">
                <div class="detail-section-title">Data Pembayaran</div>

                <VRow>
                  <VCol cols="12" md="6">
                    <div class="detail-item">
                      <div class="detail-label">Jenis Pembayaran</div>
                      <div class="detail-value">{{ detailVendor.jenis_pembayaran || '-' }}</div>
                    </div>
                  </VCol>

                  <VCol cols="12" md="6">
                    <div class="detail-item">
                      <div class="detail-label">TOP</div>
                      <div class="detail-value">{{ detailVendor.top || '-' }}</div>
                    </div>
                  </VCol>
                </VRow>
              </section>

              <!-- Data Transaksi -->
               <section class="detail-section">
                <div class="detail-section-title">Data Transaksi</div>

                <VList
                  v-if="selectedTransaksiList.length"
                  density="compact"
                  class="pa-0"
                >
                  <VListItem
                    v-for="(trx, index) in selectedTransaksiList"
                    :key="trx.id"
                    class="px-0"
                  >
                    <template #prepend>
                      <div class="me-3 text-medium-emphasis font-weight-medium">
                        {{ Number(index) + 1 }}.
                      </div>
                    </template>

                    <VListItemTitle class="text-body-1">
                      {{ trx.label }}
                    </VListItemTitle>
                  </VListItem>
                </VList>

                <div v-else class="text-medium-emphasis">
                  Tidak ada data transaksi
                </div>
              </section>

              <!-- Data Dokumen Pendukung -->
              <section class="detail-section">
                <div class="detail-section-title">Data Dokumen Pendukung</div>

                <div
                  v-if="groupedDokumenFiles.length"
                  class="d-flex flex-column ga-5"
                >
                  <div
                    v-for="group in groupedDokumenFiles"
                    :key="group.dokumen_id"
                  >
                    <div class="text-subtitle-1 font-weight-medium mb-3">
                      {{ group.dokumen_name }}
                    </div>

                    <VList density="compact" border rounded>
                      <VListItem
                        v-for="file in group.files"
                        :key="file.id"
                      >
                        <template #prepend>
                          <VIcon icon="mdi-file-document-outline" />
                        </template>

                        <VListItemTitle>
                          {{ file.file_name }}
                        </VListItemTitle>

                        <template #append>
                          <VBtn
                            size="small"
                            color="primary"
                            variant="text"
                            @click="openDokumenFile(file.file_url || file.file_path)"
                          >
                            Lihat File
                          </VBtn>
                        </template>
                      </VListItem>
                    </VList>
                  </div>
                </div>

                <div v-else class="text-medium-emphasis">
                  Tidak ada dokumen pendukung
                </div>
              </section>

              <!-- Data Rekening Bank -->
              <section class="detail-section">
                <div class="detail-section-title">Data Rekening Bank</div>

                <VTable v-if="detailVendor.banks?.length" class="text-no-wrap">
                  <thead>
                    <tr>
                      <th>No</th>
                      <th>Nama Bank</th>
                      <th>Atas Nama</th>
                      <th>No. Rekening</th>
                      <th>Cabang</th>
                      <th>Alamat Bank</th>
                      <th>Swift Code</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr
                      v-for="(bank, index) in detailVendor.banks"
                      :key="bank.id || `${bank.bank_id}-${bank.nomor_rekening}`"
                    >
                      <td>{{ Number(index) + 1 }}</td>
                      <td>{{ bank.nama_bank || '-' }}</td>
                      <td>{{ bank.atas_nama || '-' }}</td>
                      <td>{{ bank.nomor_rekening || '-' }}</td>
                      <td>{{ bank.cabang || '-' }}</td>
                      <td>{{ bank.alamat_bank || '-' }}</td>
                      <td>{{ bank.swift_code || '-' }}</td>
                    </tr>
                  </tbody>
                </VTable>

                <div v-else class="text-medium-emphasis">
                  Tidak ada data rekening bank
                </div>
              </section>
            </div>
          </VCardText>

          <VDivider />

          <VCardActions class="justify-end px-6 py-4">
            <VBtn
              color="secondary"
              variant="tonal"
              @click="closeDetail"
              class="text-none"
            >
              Tutup
            </VBtn>
          </VCardActions>
        </VCard>
      </VDialog>

      <VDialog
        v-model="rejectVendorDialog"
        max-width="560"
        persistent
      >
        <VCard>
          <VCardTitle class="d-flex align-center gap-2">
            <VIcon
              icon="mdi-close-circle-outline"
              color="error"
            />
            Reject Vendor
          </VCardTitle>

          <VDivider />

          <VCardText>
            <p class="text-body-2 mb-4">
              Anda akan menolak Vendor:
              <strong>{{ rejectVendorTarget?.nama_vendor || '-' }}</strong>
            </p>

            <VTextarea
              v-model="rejectVendorNotes"
              label="Catatan reject"
              placeholder="Masukkan alasan reject jika diperlukan"
              rows="4"
              auto-grow
              clearable
              :disabled="rejectVendorLoading"
            />

            <div class="text-caption text-medium-emphasis mt-2">
              Catatan bersifat optional, namun disarankan diisi agar pembuat vendor mengetahui alasan penolakan.
            </div>
          </VCardText>

          <VDivider />

          <VCardActions>
            <VSpacer />

            <VBtn
              variant="tonal"
              color="secondary"
              :disabled="rejectVendorLoading"
              @click="rejectVendorDialog = false"
            >
              Batal
            </VBtn>

            <VBtn
              color="error"
              :loading="rejectVendorLoading"
              @click="rejectVendor"
            >
              Reject
            </VBtn>
          </VCardActions>
        </VCard>
      </VDialog>

      <VDialog
        v-model="rejectVendorDialog"
        max-width="560"
        persistent
      >
        <VCard>
          <VCardTitle class="d-flex align-center gap-2">
            <VIcon
              icon="mdi-close-circle-outline"
              color="error"
            />

            {{ t('vendor.rejectDialog.title') }}
          </VCardTitle>

          <VDivider />

          <VCardText>
            <p class="text-body-2 mb-4">
              Anda akan menolak Vendor:
              <strong>
                {{ rejectVendorTarget?.nama_vendor || '-' }}
              </strong>
            </p>

            <VTextarea
              v-model="rejectVendorNotes"
              :label="t('vendor.rejectDialog.notesLabel')"
              :placeholder="t('vendor.rejectDialog.notesPlaceholder')"
              rows="4"
              auto-grow
              clearable
              counter="2000"
              maxlength="2000"
              :disabled="rejectVendorLoading"
              :error="
                rejectVendorSubmitted
                  && !rejectVendorNotes.trim()
              "
              :error-messages="
                rejectVendorSubmitted
                  && !rejectVendorNotes.trim()
                    ? [t('vendor.rejectDialog.notesError')]
                    : []
              "
            />

            <div class="text-caption text-medium-emphasis mt-2">
              {{ t('vendor.rejectDialog.notesHelp') }}
            </div>
          </VCardText>

          <VDivider />

          <VCardActions>
            <VSpacer />

            <VBtn
              variant="tonal"
              color="secondary"
              :disabled="rejectVendorLoading"
              @click="closeRejectVendorDialog"
            >
              {{ t('vendor.rejectDialog.cancelButton') }}
            </VBtn>

            <VBtn
              color="error"
              :loading="rejectVendorLoading"
              :disabled="
                rejectVendorLoading
                  || !rejectVendorNotes.trim()
              "
              @click="confirmRejectVendor"
            >
              {{ t('vendor.rejectDialog.saveNotesButton') }}
            </VBtn>
          </VCardActions>
        </VCard>
      </VDialog>

      <ApprovalHistoryDialog
        v-model="isApprovalHistoryDialogOpen"
        :vendor-label="selectedVendorLabel"
        :approvals="selectedApprovalHistory"
      />

    <!-- Snackbar -->
    <VSnackbar
      v-model="snackbar"
      :timeout="snackTimeout"
      :color="snackColor"
      location="top end"
    >
      {{ snackText }}
      <template #actions>
        <VBtn variant="text" @click="snackbar = false">Tutup</VBtn>
      </template>
    </VSnackbar>
  </section>
</template>

<style lang="scss" scoped>
.user-pagination-select {
  .v-field__input,
  .v-field__append-inner {
    padding-block-start: 0.3rem;
  }
}

.vendor-detail-content {
  display: flex;
  flex-direction: column;
  gap: 32px;
}

.detail-section {
  border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  padding-top: 20px;
}

.detail-section-title {
  font-size: 1.05rem;
  font-weight: 700;
  margin-bottom: 18px;
}

.detail-item {
  margin-bottom: 16px;
}

.detail-label {
  font-size: 0.78rem;
  color: rgba(var(--v-theme-on-surface), 0.6);
  margin-bottom: 4px;
}

.detail-value {
  font-size: 0.98rem;
  font-weight: 500;
  word-break: break-word;
  line-height: 1.6;
}

.pkp-split-row {
  align-items: stretch;
}

.pkp-col {
  padding-top: 4px;
  padding-bottom: 4px;
}

.pkp-col-right {
  border-left: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

@media (max-width: 959px) {
  .pkp-col-right {
    border-left: none;
    border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    margin-top: 16px;
    padding-top: 20px;
  }
}

.vendor-row-need-approval {
  background: rgba(var(--v-theme-warning), 0.055);

  &:hover {
    background: rgba(var(--v-theme-warning), 0.09);
  }
}

.vendor-summary-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  column-gap: 32px;
  row-gap: 8px;
}

.vendor-summary-item {
  display: flex;
  align-items: center;
  gap: 8px;
}

.vendor-summary-label {
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-size: 0.875rem;
}

.vendor-summary-label::after {
  content: ':';
}

.vendor-summary-value {
  color: rgba(var(--v-theme-on-surface), 0.87);
  font-size: 0.875rem;
  font-weight: 600;
}
</style>
