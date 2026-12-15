<script setup lang="ts">
import {
  computed,
  nextTick,
  onBeforeUnmount,
  onMounted,
  ref,
  watch,
} from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import axios from '@axios'
import {
  showLoadingAlert,
  showSuccessToast,
  showErrorToast,
  closeAlert,
  showConfirmAlert,
  showWarningToast,
  showInfoToast,
} from '@/utils/alert'
import { useNavigationStore } from '@/stores/navigation'
import { getApiErrorMessage } from '@/utils/apiHelper'
import RevisionHistory from '@/components/fund_request/RevisionHistory.vue'
import { useDeleteConfirm } from '@core/composable/useDeleteConfirm'
import { formatStatusPKP, formatNumberWithoutRp, toTitleCase, formatDecimalQty } from '@/utils/textFormatter'
import { useNativeDatePicker } from '@core/composable/useNativeDatePicker'
import { formatDate } from '@/utils/textFormatter'
import SignaturePad from 'signature_pad'
import ApprovalHistoryDialog from '@core/components/ApprovalHistoryPRDialog.vue'
import { usePolling } from '@core/composable/usePolling'
import { useNotificationRefresh } from '@core/composable/useNotificationRefresh'
import { useRefreshStamp } from '@core/composable/useRefreshStamp'
import type { OpsiMuat } from '@core/composable/useRefreshStamp'
import {
  defaultModuleAbilities,
  normalizeModuleAbilities,
  type ModuleAbilities,
} from '@/types/abilities'
import { usePermissionStore } from '@/stores/permission'

interface ApprovalHistoryItem {
  id?: number
  step_order: number | string
  label?: string | null
  approver_type?: string | null
  approver_id?: number | string | null
  approver_name_snapshot?: string | null
  status?: string | null
  approved_at?: string | null
  rejected_at?: string | null
  signed_at?: string | null
  created_at?: string | null
  updated_at?: string | null
  notes?: string | null
}

interface PurchaseRequestItem {
  id: number
  public_id: string
  nomor_pr: string | null
  tanggal_pr: string | null
  cabang: string | null
  department: string | null
  kategori: string | null
  pr_type: string | null
  status: string | null
  status_po: string | null

  /* Vendor rekomendasi -- usulan, bukan vendor yang sudah ditetapkan. */
  recommended_vendor?: {
    id: number
    nama_vendor: string | null
  } | null

  purchase_orders?: {
    public_id: string
    nomor_po: string | null
    status: string | null
  }[]

  total_amount?: number | string | null
  total_po?: number | string | null
  total_outstanding?: number | string | null

  can_approve?: boolean | number | string | null
  revision_count?: number
  can_submit?: boolean | number | string | null

  /*
  | Hak sunting barisnya, datang dari server.
  |
  | Bukan dihitung dari status di sini: dokumen yang dikembalikan untuk
  | revisi juga boleh disunting, dan layar yang menebak sendiri sempat
  | menyembunyikan tombolnya justru pada saat ia paling dibutuhkan.
  */
  can_update?: boolean | number | string | null
  approval_id?: number | null
  approval_step_order?: number | null
  approval_label?: string | null
  approval_mode?: 'ANY' | 'ALL' | string | null

  created_at?: string | null
  created_by?: number | null
  created_by_name?: string | null

  submitted_at?: string | null
  submitted_by?: number | null
  submitted_by_name?: string | null
}

interface PurchaseRequestApiResponse {
  success?: boolean
  status?: boolean
  status_po?: boolean
  data?: PurchaseRequestItem[]
  meta?: {
    current_page: number
    last_page: number
    per_page: number
    total: number
  }
  abilities?: ModuleAbilities
}

interface AxiosErrorShape {
  response?: {
    status?: number
    data?: {
      message?: string
      errors?: Record<string, string[]>
    }
  }
}

const permissionStore = usePermissionStore()

const canView = computed(() => {
  return permissionStore.can('purchase_request.view')
})

const canCancelPurchaseRequest = computed(() => {
  return permissionStore.can('purchase_request.cancel')
})

/*
 * Permission tersendiri, tanpa scope. Isi file tetap mengikuti visibility
 * daftar, jadi permission ini hanya menentukan boleh-tidaknya menarik data
 * keluar -- bukan data siapa yang terlihat.
 */
const canExport = computed(() => {
  return permissionStore.can('purchase_request.export')
})

const navigationStore = useNavigationStore()

const isCheckingPermission = ref(true)

const route = useRoute()
const router = useRouter()
const { t, locale } = useI18n()

const loading = ref(false)
const rows = ref<PurchaseRequestItem[]>([])

/*
|--------------------------------------------------------------------------
| Approval
|--------------------------------------------------------------------------
*/
const pendingAction = ref<'submit' | 'approve' | null>(null)
const selectedPr = ref<PurchaseRequestItem | null>(null)
const approveLoading = ref(false)
const approveNotes = ref('')
const approveDialog = ref(false)

/*
|--------------------------------------------------------------------------
| Reject
|--------------------------------------------------------------------------
*/
const rejectDialog = ref(false)
const rejectTarget = ref<PurchaseRequestItem | null>(null)
const rejectNotes = ref('')
const rejectLoading = ref(false)

/*
|--------------------------------------------------------------------------
| Cancel
|--------------------------------------------------------------------------
*/
const cancelDialog = ref(false)
const cancelTarget = ref<PurchaseRequestItem | null>(null)
const cancelNotes = ref('')
const cancelLoading = ref(false)

/*
|--------------------------------------------------------------------------
| Print Purchase Requisition
|--------------------------------------------------------------------------
*/
type PrintLanguage = 'id' | 'en'

const printLanguageDialog = ref(false)
const selectedPrintPublicId = ref<string | null>(null)
const printLoadingId = ref<string | null>(null)

/*
|--------------------------------------------------------------------------
| Signature
|--------------------------------------------------------------------------
*/
const signatureDialog = ref(false)
const signatureCanvasRef = ref<HTMLCanvasElement | null>(null)
const signaturePad = ref<SignaturePad | null>(null)
const signatureAgree = ref(false)
const signatureError = ref('')
const signatureLoading = ref(false)

const searchQuery = ref('')
const selectedStatus = ref('')
const tanggalMulai = ref<string | null>(null)
const tanggalSelesai = ref<string | null>(null)
const tanggalMulaiPicker = useNativeDatePicker(tanggalMulai)
const tanggalSelesaiPicker = useNativeDatePicker(tanggalSelesai)
const rowPerPage = ref(10)
const currentPage = ref(1)
const totalData = ref(0)
const totalPage = ref(1)

const loadError = ref(false)

/* Jam penyegaran terakhir. Keterangannya di useRefreshStamp. */
const {
  disegarkanPada,
  gagalBeruntun,
  jamSegar,
  tandaiBerhasil,
  tandaiGagal,
} = useRefreshStamp()

const detailDialog = ref(false)
const detailLoading = ref(false)
const detailError = ref('')
const detailPurchaseRequest = ref<any | null>(null)
const detailPurchaseRequestPublicId = ref<string | null>(null)

const isApprovalHistoryDialogOpen = ref(false)
const selectedApprovalHistory = ref<ApprovalHistoryItem[]>([])
const selectedPRNomor = ref('-')

const openedVendorPanels = ref<number[]>([])

const selectedStatusPO = ref('')
const onlyWaitingMyApproval = ref(false)

const abilities = ref<ModuleAbilities>(
  defaultModuleAbilities(),
)

const canApprovePurchaseRequest = (
  row: PurchaseRequestItem,
): boolean => {
  const status = String(row.status || '')
    .trim()
    .toUpperCase()

  const canApprove = row.can_approve === true
    || row.can_approve === 1
    || row.can_approve === '1'
    || String(row.can_approve).toLowerCase() === 'true'

  return status === 'IN PROGRESS' && canApprove
}

const checkUserSignature = async (): Promise<boolean> => {
  const response = await axios.get(
    '/master/user/check-signature',
    {
      headers: {
        Accept: 'application/json',
      },
    },
  )

  return response.data?.has_signature === true
}

const openSignatureDialog = async (): Promise<void> => {
  signatureError.value = ''
  signatureAgree.value = false
  signatureDialog.value = true

  await nextTick()

  setTimeout(() => {
    initSignaturePad()
  }, 300)
}

const resizeSignatureCanvas = (): void => {
  const canvas = signatureCanvasRef.value

  if (!canvas)
    return

  const ratio = Math.max(
    window.devicePixelRatio || 1,
    1,
  )

  const rect = canvas.getBoundingClientRect()

  canvas.width = rect.width * ratio
  canvas.height = rect.height * ratio

  const context = canvas.getContext('2d')

  if (!context)
    return

  context.setTransform(
    ratio,
    0,
    0,
    ratio,
    0,
    0,
  )

  signaturePad.value?.clear()
}

const initSignaturePad = (): void => {
  const canvas = signatureCanvasRef.value

  if (!canvas)
    return

  const rect = canvas.getBoundingClientRect()

  if (!rect.width || !rect.height) {
    setTimeout(initSignaturePad, 200)

    return
  }

  signaturePad.value?.off()

  signaturePad.value = new SignaturePad(canvas, {
    minWidth: 0.8,
    maxWidth: 2.4,
    throttle: 16,
    penColor: 'black',
    backgroundColor: 'rgba(255,255,255,0)',
  })

  resizeSignatureCanvas()
}

const saveSignatureAndContinue = async (): Promise<void> => {
  if (
    !signaturePad.value
    || signaturePad.value.isEmpty()
  ) {
    signatureError.value = 'Tanda tangan wajib diisi.'

    return
  }

  if (!signatureAgree.value) {
    signatureError.value
      = 'Anda wajib menyetujui penggunaan tanda tangan digital.'

    return
  }

  try {
    signatureLoading.value = true
    signatureError.value = ''

    const signature = signaturePad.value.toDataURL(
      'image/png',
    )

    await axios.post(
      '/master/user/store-signature',
      {
        signature,
      },
      {
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
        },
      },
    )

    signatureDialog.value = false

    await nextTick()

    if (
      pendingAction.value === 'submit'
      && selectedPr.value
    ) {
      await submitPurchaseRequest(selectedPr.value)
    }

    if (pendingAction.value === 'approve') {
      showApprovePurchaseRequestDialog()
      return
    }
  }
  catch (error: unknown) {
    signatureError.value = getApiErrorMessage(
      error,
      'Gagal menyimpan tanda tangan digital.',
    )
  }
  finally {
    signatureLoading.value = false
  }
}

const openApprovalHistory = async (
  item: PurchaseRequestItem,
): Promise<void> => {
  if (!item?.public_id) {
    showErrorToast({
      title: t('common.alert.error'),
      text: t('purchaseRequest.list.toast.publicIdNotFound'),
    })

    return
  }

  try {
    showLoadingAlert(
      'Memuat history approval...',
      'Mohon tunggu sebentar',
    )

    const response = await axios.get(
      `/transaction/purchase-request/${encodeURIComponent(item.public_id)}`,
      {
        headers: {
          Accept: 'application/json',
        },
      },
    )

    closeAlert()

    const data = response.data?.data ?? {}

    selectedPRNomor.value = data.nomor_pr
      ?? item.nomor_pr
      ?? '-'

    selectedApprovalHistory.value = Array.isArray(data.approvals)
      ? data.approvals
      : []

    isApprovalHistoryDialogOpen.value = true
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(
        error,
        'Gagal memuat history approval Purchase Requisition.',
      ),
    })
  }
}

const openPrintLanguageDialog = (
  publicId: string,
): void => {
  if (!publicId || printLoadingId.value)
    return

  selectedPrintPublicId.value = publicId
  printLanguageDialog.value = true
}

const closePrintLanguageDialog = (): void => {
  if (printLoadingId.value)
    return

  printLanguageDialog.value = false
  selectedPrintPublicId.value = null
}

const printPurchaseRequisition = async (
  language: PrintLanguage,
): Promise<void> => {
  const publicId = selectedPrintPublicId.value

  if (!publicId || printLoadingId.value)
    return

  printLoadingId.value = publicId
  printLanguageDialog.value = false

  const loadingTitle = language === 'en'
    ? 'Opening Purchase Requisition print...'
    : 'Membuka cetakan Purchase Requisition...'

  const loadingText = language === 'en'
    ? 'Please wait a moment'
    : 'Mohon tunggu sebentar'

  let printWindow: Window | null = null

  try {
    showLoadingAlert(
      loadingTitle,
      loadingText,
    )

    /*
    |--------------------------------------------------------------------------
    | Buka tab sebelum proses async agar tidak diblokir popup blocker.
    |--------------------------------------------------------------------------
    */
    printWindow = window.open('', '_blank')

    if (!printWindow) {
      throw new Error(
        language === 'en'
          ? 'Popup was blocked. Please allow popups for this site.'
          : 'Popup diblokir browser. Mohon izinkan popup untuk situs ini.',
      )
    }

    /*
    |--------------------------------------------------------------------------
    | Tampilkan halaman loading sementara di tab cetak.
    |--------------------------------------------------------------------------
    */
    printWindow.document.open()
    printWindow.document.write(`
      <!DOCTYPE html>
      <html lang="${language}">
        <head>
          <meta charset="UTF-8">
          <meta
            name="viewport"
            content="width=device-width, initial-scale=1.0"
          >
          <title>${loadingTitle}</title>

          <style>
            body {
              margin: 0;
              min-height: 100vh;
              display: flex;
              align-items: center;
              justify-content: center;
              font-family: Arial, sans-serif;
              background: #f7f7f7;
              color: #333;
            }

            .box {
              padding: 24px;
              text-align: center;
            }

            .spinner {
              width: 42px;
              height: 42px;
              margin: 0 auto 18px;
              border: 4px solid #ddd;
              border-top-color: #2563eb;
              border-radius: 50%;
              animation: spin 1s linear infinite;
            }

            @keyframes spin {
              to {
                transform: rotate(360deg);
              }
            }

            h3 {
              margin: 0 0 8px;
              font-size: 18px;
            }

            p {
              margin: 0;
              font-size: 14px;
              color: #666;
            }
          </style>
        </head>

        <body>
          <div class="box">
            <div class="spinner"></div>
            <h3>${loadingTitle}</h3>
            <p>${loadingText}</p>
          </div>
        </body>
      </html>
    `)
    printWindow.document.close()

    /*
    |--------------------------------------------------------------------------
    | Request ini hanya mengambil signed URL, bukan mengunduh file PDF.
    |--------------------------------------------------------------------------
    */
    const response = await axios.post(
      `/transaction/purchase-request/${encodeURIComponent(publicId)}/print-url`,
      null,
      {
        params: {
          lang: language,
        },
        headers: {
          Accept: 'application/json',
        },
      },
    )

    if (response.data?.success === false) {
      throw new Error(
        response.data?.message
        || (
          language === 'en'
            ? 'Failed to create print URL.'
            : 'Gagal membuat URL cetak.'
        ),
      )
    }

    const printUrl = response.data?.url

    if (
      typeof printUrl !== 'string'
      || printUrl.trim() === ''
    ) {
      throw new Error(
        language === 'en'
          ? 'Print URL was not found.'
          : 'URL cetak tidak ditemukan.',
      )
    }

    /*
    |--------------------------------------------------------------------------
    | Pastikan URL menjadi absolute URL.
    |
    | Mendukung response backend berupa:
    | - https://syopv4.proenergi.com/...
    | - /transaction/purchase-request/...
    |--------------------------------------------------------------------------
    */
    const absolutePrintUrl = new URL(
      printUrl,
      window.location.origin,
    ).toString()

    /*
    |--------------------------------------------------------------------------
    | Pastikan tab masih terbuka sebelum diarahkan ke PDF.
    |--------------------------------------------------------------------------
    */
    if (printWindow.closed) {
      throw new Error(
        language === 'en'
          ? 'The print window was closed.'
          : 'Jendela cetak telah ditutup.',
      )
    }

    closeAlert()

    /*
    |--------------------------------------------------------------------------
    | Browser membuka PDF secara langsung.
    |
    | Tidak menggunakan:
    | - responseType: 'blob'
    | - new Blob()
    | - URL.createObjectURL()
    |
    | Dengan begitu Axios tidak menunggu seluruh file PDF selesai diunduh.
    |--------------------------------------------------------------------------
    */
    printWindow.location.replace(absolutePrintUrl)
  }
  catch (error: unknown) {
    closeAlert()

    if (printWindow && !printWindow.closed)
      printWindow.close()

    showErrorToast({
      title: t('common.alert.error'),
      text: error instanceof Error
        ? error.message
        : getApiErrorMessage(
          error,
          language === 'en'
            ? 'Failed to print Purchase Requisition.'
            : 'Gagal mencetak Purchase Requisition.',
        ),
    })
  }
  finally {
    printLoadingId.value = null
    selectedPrintPublicId.value = null
  }
}

const openApprovePurchaseRequest = async (
  row: PurchaseRequestItem,
): Promise<void> => {
  if (!canApprovePurchaseRequest(row))
    return

  selectedPr.value = row
  pendingAction.value = 'approve'

  try {
    const hasSignature = await checkUserSignature()

    if (!hasSignature) {
      await openSignatureDialog()

      return
    }

    /*
    |--------------------------------------------------------------------------
    | Tanda tangan sudah tersedia
    |--------------------------------------------------------------------------
    | Tampilkan dialog approve + catatan opsional.
    | Tidak langsung menjalankan API approve.
    |--------------------------------------------------------------------------
    */
    showApprovePurchaseRequestDialog()
  }
  catch (error: unknown) {
    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(
        error,
        'Gagal memeriksa tanda tangan digital.',
      ),
    })
  }
}

const approvePurchaseRequest = async (): Promise<void> => {
  if (
    !selectedPr.value
    || approveLoading.value
  ) {
    return
  }

  const target = {
    ...selectedPr.value,
  }

  /*
  |--------------------------------------------------------------------------
  | Catatan approval bersifat opsional
  |--------------------------------------------------------------------------
  */
  const notes = approveNotes.value.trim() || null

  /*
  |--------------------------------------------------------------------------
  | Dialog ini sekaligus menjadi konfirmasi
  |--------------------------------------------------------------------------
  | Tidak ada SweetAlert konfirmasi kedua.
  |--------------------------------------------------------------------------
  */
  approveDialog.value = false

  await nextTick()

  approveLoading.value = true

  try {
    showLoadingAlert(
      t('purchaseRequest.list.toast.approveLoading'),
      'Mohon tunggu sebentar',
    )

    const response = await axios.patch(
      `/transaction/purchase-request/${encodeURIComponent(target.public_id)}/approve`,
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
      title: t('common.alert.success'),
      text:
        response.data?.message
        || t('purchaseRequest.list.toast.approveSuccessFallback', { nomor: target.nomor_pr || '-' }),
    })

    approveNotes.value = ''
    selectedPr.value = null
    pendingAction.value = null

    await fetchPurchaseRequests({ diam: true })
    await navigationStore.refreshBadges()

    /*
    |--------------------------------------------------------------------------
    | Refresh modal detail jika sedang terbuka untuk PR ini
    |--------------------------------------------------------------------------
    */
    if (detailDialog.value && detailPurchaseRequestPublicId.value === target.public_id)
      await openDetail(target.public_id)
  }
  catch (error: unknown) {
    closeAlert()

    /*
    |--------------------------------------------------------------------------
    | Jika API gagal
    |--------------------------------------------------------------------------
    | Dialog dibuka kembali dan catatan tidak dihapus.
    |--------------------------------------------------------------------------
    */
    approveDialog.value = true

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(
        error,
        t('purchaseRequest.list.toast.approveFailedFallback'),
      ),
    })
  }
  finally {
    approveLoading.value = false
  }
}

const showApprovePurchaseRequestDialog = (): void => {
  if (!selectedPr.value)
    return

  approveNotes.value = ''
  approveDialog.value = true
}

/*
|--------------------------------------------------------------------------
| Kembalikan dokumen ke pemohon untuk direvisi
|--------------------------------------------------------------------------
| Pilihan KETIGA di meja approver, di samping menyetujui dan menolak, dan
| bukan salah satu dari keduanya: dokumennya tidak ditolak -- ia dikembalikan
| untuk diperbaiki, lalu berjalan lagi dari tahap pertama.
|
| Alasannya wajib, dan di situ seluruh gunanya. Dokumen yang kembali tanpa
| sepatah kata pun akan diajukan ulang apa adanya, lalu berputar sekali lagi
| melewati seluruh rantai approval.
|
| Penjaganya memakai hal yang sama dengan tombol Setujui -- can_approve dari
| server, dihitung dari baris approval, dan sudah menolak pemohon atas
| dokumennya sendiri.
|--------------------------------------------------------------------------
*/
const returnDialog = ref(false)
const returnTarget = ref<PurchaseRequestItem | null>(null)
const returnReason = ref('')
const returnError = ref('')
const returnLoading = ref(false)

const openReturn = (row: PurchaseRequestItem): void => {
  returnTarget.value = row
  returnReason.value = ''
  returnError.value = ''
  returnDialog.value = true
}

const returnForRevision = async (): Promise<void> => {
  if (!returnTarget.value?.public_id || returnLoading.value)
    return

  /* Sama dengan penjaga di server: tiga huruf. */
  if (returnReason.value.trim().length < 3) {
    returnError.value = t('common.revision.reasonRequired')

    return
  }

  returnLoading.value = true

  try {
    showLoadingAlert(
      t('common.alert.processing'),
      t('common.alert.pleaseWait'),
    )

    const response = await axios.patch(
      `/transaction/purchase-request/${encodeURIComponent(returnTarget.value.public_id)}/return-for-revision`,
      { reason: returnReason.value.trim() },
      { headers: { Accept: 'application/json' } },
    )

    closeAlert()

    returnDialog.value = false
    detailDialog.value = false

    showSuccessToast({
      title: t('common.alert.success'),
      text: response.data?.message || t('common.revision.successFallback'),
    })

    await fetchPurchaseRequests({ diam: true })
  }
  catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('common.revision.failedFallback')),
    })
  }
  finally {
    returnLoading.value = false
  }
}

const openRejectPurchaseRequest = (
  row: PurchaseRequestItem,
): void => {
  if (!canApprovePurchaseRequest(row))
    return

  rejectTarget.value = row
  rejectNotes.value = ''
  rejectDialog.value = true
}

const rejectPurchaseRequisition = async (): Promise<void> => {
  if (
    !rejectTarget.value
    || rejectLoading.value
  ) {
    return
  }

  const target = {
    ...rejectTarget.value,
  }

  const notes = rejectNotes.value.trim() || null

  /*
  |--------------------------------------------------------------------------
  | Tutup dialog agar SweetAlert tampil di atas
  |--------------------------------------------------------------------------
  */
  rejectDialog.value = false

  await nextTick()

  const confirm = await showConfirmAlert({
    title: t('purchaseRequest.list.toast.rejectConfirmTitle'),
    text: t('purchaseRequest.list.toast.rejectConfirmText', { nomor: target.nomor_pr || '-' }),
    confirmButtonText: t('purchaseRequest.list.toast.rejectConfirmButton'),
    cancelButtonText: t('common.actions.cancel'),
  })

  if (!confirm.isConfirmed) {
    /*
    |--------------------------------------------------------------------------
    | Buka kembali agar catatan tidak hilang
    |--------------------------------------------------------------------------
    */
    rejectDialog.value = true

    return
  }

  rejectLoading.value = true

  try {
    showLoadingAlert(
      t('purchaseRequest.list.toast.rejectLoading'),
      'Mohon tunggu sebentar',
    )

    const response = await axios.patch(
      `/transaction/purchase-request/${encodeURIComponent(target.public_id)}/reject`,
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

    rejectNotes.value = ''
    rejectTarget.value = null

    showSuccessToast({
      title: t('common.alert.success'),
      text: response.data?.message
        || t('purchaseRequest.list.toast.rejectSuccessFallback', { nomor: target.nomor_pr || '-' }),
    })

    await fetchPurchaseRequests({ diam: true })
    await navigationStore.refreshBadges()

    /*
    |--------------------------------------------------------------------------
    | Refresh modal detail jika sedang terbuka untuk PR ini
    |--------------------------------------------------------------------------
    */
    if (detailDialog.value && detailPurchaseRequestPublicId.value === target.public_id)
      await openDetail(target.public_id)
  }
  catch (error: unknown) {
    closeAlert()

    /*
    |--------------------------------------------------------------------------
    | Kalau gagal, tampilkan kembali dialog catatan
    |--------------------------------------------------------------------------
    */
    rejectDialog.value = true

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(
        error,
        t('purchaseRequest.list.toast.rejectFailedFallback'),
      ),
    })
  }
  finally {
    rejectLoading.value = false
  }
}

const openCancelPurchaseRequest = (
  row: PurchaseRequestItem,
): void => {
  cancelTarget.value = row
  cancelNotes.value = ''
  cancelDialog.value = true
}

const cancelPurchaseRequisition = async (): Promise<void> => {
  if (!cancelTarget.value || cancelLoading.value) return

  if (!cancelNotes.value.trim()) {
    showErrorToast({
      title: t('common.alert.error'),
      text: t('purchaseRequest.list.toast.cancelNotesRequired'),
    })

    return
  }

  const target = { ...cancelTarget.value }
  const notes = cancelNotes.value.trim()

  /*
  |--------------------------------------------------------------------------
  | Tutup dialog agar SweetAlert tampil di atas
  |--------------------------------------------------------------------------
  */
  cancelDialog.value = false

  await nextTick()

  const confirm = await showConfirmAlert({
    title: t('purchaseRequest.list.toast.cancelConfirmTitle'),
    text: t('purchaseRequest.list.toast.cancelConfirmText', { nomor: target.nomor_pr || '-' }),
    confirmButtonText: t('purchaseRequest.list.toast.cancelConfirmButton'),
    cancelButtonText: t('common.actions.cancel'),
    icon: 'warning',
  })

  if (!confirm.isConfirmed) {
    /*
    |--------------------------------------------------------------------------
    | Buka kembali agar catatan tidak hilang
    |--------------------------------------------------------------------------
    */
    cancelDialog.value = true

    return
  }

  cancelLoading.value = true

  try {
    showLoadingAlert(
      t('purchaseRequest.list.toast.cancelLoading'),
      t('common.alert.pleaseWait'),
    )

    const response = await axios.patch(
      `/transaction/purchase-request/${encodeURIComponent(target.public_id)}/cancel`,
      {
        cancel_notes: notes,
      },
      {
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
        },
      },
    )

    closeAlert()

    cancelNotes.value = ''
    cancelTarget.value = null

    showSuccessToast({
      title: t('common.alert.success'),
      text: response.data?.message
        || t('purchaseRequest.list.toast.cancelSuccessFallback', { nomor: target.nomor_pr || '-' }),
    })

    await fetchPurchaseRequests({ diam: true })
    await navigationStore.refreshBadges()

    /*
    |--------------------------------------------------------------------------
    | Refresh modal detail jika sedang terbuka untuk PR ini
    |--------------------------------------------------------------------------
    */
    if (detailDialog.value && detailPurchaseRequestPublicId.value === target.public_id)
      await openDetail(target.public_id)
  }
  catch (error: unknown) {
    closeAlert()

    /*
    |--------------------------------------------------------------------------
    | Kalau gagal, tampilkan kembali dialog catatan
    |--------------------------------------------------------------------------
    */
    cancelDialog.value = true

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(
        error,
        t('purchaseRequest.list.toast.cancelFailedFallback'),
      ),
    })
  }
  finally {
    cancelLoading.value = false
  }
}

const canCreatePurchaseRequest = computed(() => {
  return abilities.value.can_create
})

const canDeletePurchaseRequest = computed(() => {
  return abilities.value.can_delete
})

const statusItems = computed(() => [
  {
    title: t('purchaseRequest.list.filters.statusAll'),
    value: '',
  },
  {
    title: t('purchaseRequest.list.filters.statusDraft'),
    value: 'DRAFT',
  },
  {
    title: t('purchaseRequest.list.filters.statusInProgress'),
    value: 'IN PROGRESS',
  },
  {
    title: t('purchaseRequest.list.filters.statusApproved'),
    value: 'APPROVED',
  },
  {
    title: t('purchaseRequest.list.filters.statusRejected'),
    value: 'REJECTED',
  },
  {
    title: t('purchaseRequest.list.filters.statusCancelled'),
    value: 'CANCELLED',
  },
  {
    title: t('purchaseRequest.list.filters.statusNeedRevision'),
    value: 'NEED REVISION',
  },
])

const statusPOItems = computed(() => [
  {
    title: t('purchaseRequest.list.filters.statusPoAll'),
    value: '',
  },
  {
    title: t('purchaseRequest.list.filters.statusPoOpen'),
    value: 'OPEN',
  },
  {
    title: t('purchaseRequest.list.filters.statusPoPartial'),
    value: 'PARTIAL',
  },
  {
    title: t('purchaseRequest.list.filters.statusPoCompleted'),
    value: 'COMPLETED',
  },
])

const paginationData = computed(() => {
  if (!totalData.value) return '0-0 of 0'

  const firstIndex = (currentPage.value - 1) * rowPerPage.value + 1
  const lastIndex = Math.min(currentPage.value * rowPerPage.value, totalData.value)

  return `${firstIndex}-${lastIndex} of ${totalData.value}`
})

const detailVendors = computed(() => {
  const vendors = detailPurchaseRequest.value?.vendors || []

  return [...vendors].sort((a, b) => {
    return Number(b.is_selected || false) - Number(a.is_selected || false)
  })
})

const visiblePoCount = ref(2)

const visiblePurchaseOrders = computed(() => {
  const list = detailPurchaseRequest.value?.purchase_orders || []

  return list.slice(0, visiblePoCount.value)
})

const hasMorePurchaseOrders = computed(() => {
  const list = detailPurchaseRequest.value?.purchase_orders || []

  return visiblePoCount.value < list.length
})

const showMorePurchaseOrders = (): void => {
  visiblePoCount.value += 5
}

const formatStatus = (status: string | null): string => {
  const normalized = String(status || '').trim().toUpperCase()

  const map: Record<string, string> = {
    'DRAFT': t('purchaseRequest.status.DRAFT'),
    'IN PROGRESS': t('purchaseRequest.status.IN PROGRESS'),
    'APPROVED': t('purchaseRequest.status.APPROVED'),
    'REJECTED': t('purchaseRequest.status.REJECTED'),
    'NEED REVISION': t('purchaseRequest.status.NEED REVISION'),
    'CANCELLED': t('purchaseRequest.status.CANCELLED'),
  }

  return map[normalized] || (status || '-')
}

const getStatusColor = (status: string | null): string => {
  const normalized = String(status || '').toLowerCase()

  if (normalized === 'draft') return 'secondary'
  if (normalized === 'in progress') return 'warning'
  if (normalized === 'approved') return 'success'
  if (normalized === 'rejected') return 'error'
  if (normalized === 'cancelled') return 'error'
  if (normalized === 'need revision') return 'warning'

  return 'secondary'
}

const formatStatusPO = (status: string | null): string => {
  if (!status) return '-'

  const normalized = String(status).toUpperCase()

  if (normalized === 'OPEN') return 'Open'
  if (normalized === 'PARTIAL') return 'Partial PO'
  if (normalized === 'COMPLETED') return 'Completed'

  return status
}

const getStatusPOColor = (status: string | null): string => {
  const normalized = String(status || '').toUpperCase()

  if (normalized === 'OPEN') return 'info'
  if (normalized === 'PARTIAL') return 'warning'
  if (normalized === 'COMPLETED') return 'success'

  return 'secondary'
}

const getPoLinkStatusColor = (status: string | null): string => {
  const normalized = String(status || '').toUpperCase()

  if (normalized === 'DRAFT') return 'secondary'
  if (normalized === 'IN PROGRESS') return 'warning'
  if (normalized === 'APPROVED') return 'success'
  if (normalized === 'REJECTED') return 'error'
  if (normalized === 'CANCELLED') return 'error'

  return 'secondary'
}

let filterTimer: ReturnType<typeof setTimeout> | null = null

watch(
  [
    searchQuery,
    tanggalMulai,
    tanggalSelesai,
    selectedStatus,
    selectedStatusPO,
    onlyWaitingMyApproval,
  ],
  () => {
    if (filterTimer)
      clearTimeout(filterTimer)

    filterTimer = setTimeout(() => {
      currentPage.value = 1
      fetchPurchaseRequests()
    }, 350)
  },
)

/* Saringan yang sedang aktif, dirangkai jadi parameter permintaan. */
const paramDaftar = (): Record<string, unknown> => ({
  page: currentPage.value,
  per_page: rowPerPage.value,

  search: searchQuery.value || undefined,
  tanggal_mulai: tanggalMulai.value || undefined,
  tanggal_selesai: tanggalSelesai.value || undefined,
  status: selectedStatus.value || undefined,
  status_po: selectedStatusPO.value || undefined,
  waiting_my_approval: onlyWaitingMyApproval.value ? 1 : undefined,
})

const fetchPurchaseRequests = async (opsi: OpsiMuat = {}): Promise<void> => {
  const diam = opsi.diam === true

  if (!diam)
    loading.value = true

  loadError.value = false

  try {
    const response = await axios.get<PurchaseRequestApiResponse>(
      '/transaction/purchase-request',
      {
        headers: {
          Accept: 'application/json',
        },
        params: paramDaftar(),
      },
    )

    const responseData = response.data

    rows.value = Array.isArray(responseData?.data)
      ? responseData.data
      : []

    abilities.value = normalizeModuleAbilities(
      responseData?.abilities,
    )

    const meta = responseData?.meta

    totalData.value = Number(meta?.total ?? rows.value.length ?? 0)
    totalPage.value = Number(meta?.last_page ?? 1)
    currentPage.value = Number(meta?.current_page ?? 1)

    /* Jawaban server sudah masuk -- barulah jamnya boleh maju. */
    tandaiBerhasil()
  } catch (error: unknown) {
    const err = error as AxiosErrorShape
    const status = err.response?.status

    /*
    * 401 berarti token tidak ada atau sudah kedaluwarsa.
    * Jangan tampilkan toast Unauthenticated karena user
    * sudah diarahkan kembali ke halaman login.
    */
    if (status === 401) {
      rows.value = []
      totalData.value = 0
      totalPage.value = 1

      return
    }

    loadError.value = true

    console.error(
      '[Purchase Requisition] FETCH ERROR:',
      err,
    )

    if (tandaiGagal(diam)) {
      showErrorToast({
        title: t('common.alert.error'),
        text: getApiErrorMessage(
          err,
          'Gagal memuat data purchase requisition',
        ),
      })
    }

    /*
    | Penyegaran senyap TIDAK mengosongkan tabel.
    |
    | Pada pemuatan yang diminta orang, tabel kosong adalah jawaban yang jujur:
    | ia memang gagal diambil, dan orangnya sedang menunggu jawaban itu. Pada
    | penyegaran yang tidak diminta, mengosongkannya berarti MENGHAPUS data yang
    | masih benar dan masih terbaca -- tanpa ada yang menyentuh apa pun. Yang
    | basi lebih berguna daripada yang lenyap, dan basinya sudah ditandai jam
    | penyegaran di kepala tabel.
    */
    if (!diam) {
      rows.value = []
      totalData.value = 0
      totalPage.value = 1
    }
  } finally {
    if (!diam)
      loading.value = false
  }
}

/*
| Jalur cepat: lonceng notifikasi yang menyegarkan daftar ini.
|
| Begitu ada kabar baru untuk modul ini, daftarnya ikut disegarkan -- senyap,
| dalam hitungan detik, tanpa halaman ini ikut bertanya ke server sesering
| loncengnya. Kode modulnya yang diminta, bukan nama event-nya; lihat
| useNotificationRefresh untuk alasannya.
*/
useNotificationRefresh('purchase_request', () => fetchPurchaseRequests({ diam: true }))

/*
| Jaring pengaman: 2 menit, bukan 30 detik.
|
| Tidak setiap perubahan mengirimi orang ini notifikasi, dan lonceng hanya
| menembak saat jumlah yang BELUM DIBACA naik -- kabar yang sudah terbaca
| duluan tidak menembakkan apa pun. Polling menutup celah itu; ia tidak perlu
| cepat karena bukan dia lagi jalur utamanya.
*/
usePolling(() => fetchPurchaseRequests({ diam: true }), {
  interval: 120000,
})

const resetFilters = async (): Promise<void> => {
  searchQuery.value = ''
  tanggalMulai.value = null
  tanggalSelesai.value = null
  selectedStatus.value = ''
  selectedStatusPO.value = ''
  onlyWaitingMyApproval.value = false

  currentPage.value = 1

  await fetchPurchaseRequests()
}

const openSubmitPurchaseRequest = async (
  row: PurchaseRequestItem,
): Promise<void> => {
  if (!row?.public_id)
    return

  selectedPr.value = row
  pendingAction.value = 'submit'

  try {
    const hasSignature = await checkUserSignature()

    if (!hasSignature) {
      await openSignatureDialog()

      return
    }

    await submitPurchaseRequest(row)
  }
  catch (error: unknown) {
    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(
        error,
        'Gagal memeriksa tanda tangan digital.',
      ),
    })
  }
}

const submitPurchaseRequest = async (row: any): Promise<void> => {
  if (!row?.public_id) return

  const confirm = await showConfirmAlert({
    title: t('purchaseRequest.list.toast.submitConfirmTitle'),
    text: t('purchaseRequest.list.toast.submitConfirmText', { nomor: row.nomor_pr }),
    confirmButtonText: t('purchaseRequest.list.toast.submitConfirmButton'),
    cancelButtonText: t('common.actions.cancel'),
  })

  if (!confirm.isConfirmed) return

  try {
    showLoadingAlert(t('purchaseRequest.list.toast.submitLoading'), t('common.alert.pleaseWait'))

    const response = await axios.patch(
      `/transaction/purchase-request/${row.public_id}/submit`,
      {},
      {
        headers: {
          Accept: 'application/json',
        },
      },
    )

    closeAlert()

    showSuccessToast({
      title: t('common.alert.success'),
      text: response.data?.message || t('purchaseRequest.list.toast.submitSuccessFallback'),
    })

    await fetchPurchaseRequests({ diam: true })
    await navigationStore.refreshBadges()
  } catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(error, t('purchaseRequest.list.toast.submitFailedFallback')),
    })
  }
}

const goToCreate = (): void => {
  router.push('/non_stock/purchase_request/create')
}

/*
|--------------------------------------------------------------------------
| Export Excel
|--------------------------------------------------------------------------
| Mengirim filter yang sedang aktif supaya isi file sama dengan yang terlihat
| di layar, plus locale aktif agar judul kolom mengikuti bahasa UI.
|
| responseType 'blob' wajib -- tanpa itu axios memperlakukan biner xlsx
| sebagai teks dan file hasil unduhan akan rusak.
|--------------------------------------------------------------------------
*/
const isExporting = ref(false)

const exportExcel = async (): Promise<void> => {
  if (isExporting.value)
    return

  isExporting.value = true

  try {
    showLoadingAlert(
      t('purchaseRequest.list.toast.exportLoading'),
      t('common.alert.pleaseWait'),
    )

    const response = await axios.get('/transaction/purchase-request/export-excel', {
      params: {
        lang: locale.value === 'en' ? 'en' : 'id',
        search: searchQuery.value || undefined,
        tanggal_mulai: tanggalMulai.value || undefined,
        tanggal_selesai: tanggalSelesai.value || undefined,
        status: selectedStatus.value || undefined,
        status_po: selectedStatusPO.value || undefined,
      },
      responseType: 'blob',
    })

    /*
     * Nama file diambil dari header Content-Disposition agar mengikuti
     * penamaan dari backend (termasuk timestamp-nya).
     */
    const disposition = String(response.headers?.['content-disposition'] ?? '')
    const matched = disposition.match(/filename="?([^";]+)"?/i)

    const fileName = matched?.[1]
      ? decodeURIComponent(matched[1].trim())
      : 'purchase_requisition.xlsx'

    const blobUrl = window.URL.createObjectURL(new Blob([response.data]))
    const link = document.createElement('a')

    link.href = blobUrl
    link.setAttribute('download', fileName)
    document.body.appendChild(link)
    link.click()
    link.remove()

    window.URL.revokeObjectURL(blobUrl)

    closeAlert()

    showSuccessToast({
      title: t('common.alert.success'),
      text: t('purchaseRequest.list.toast.exportSuccess'),
    })
  } catch (error: unknown) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: t('purchaseRequest.list.toast.exportFailed'),
    })

    console.error('[Purchase Requisition] EXPORT ERROR:', error)
  } finally {
    isExporting.value = false
  }
}

const goToEdit = (publicId: string): void => {
  router.push(`/non_stock/purchase_request/edit?id=${publicId}`)
}

const { openDeleteConfirm } = useDeleteConfirm()

const openDelete = async (row: any): Promise<void> => {
  if (String(row.status || '').toUpperCase() !== 'DRAFT') {
    showErrorToast({
      title: t('purchaseRequest.list.toast.deleteNotAllowedTitle'),
      text: t('purchaseRequest.list.toast.deleteNotAllowedText'),
    })

    return
  }

  const nomorPr = row.nomor_pr || row.nomor_po || '-'

  const confirm = await showConfirmAlert({
    icon: 'question',
    title: 'Hapus Purchase Requisition?',
    html: `Apakah Anda yakin ingin menghapus Purchase Requisition <strong>${nomorPr}</strong>?`,
    confirmButtonText: 'Ya, hapus',
    cancelButtonText: t('common.actions.cancel'),
  })

  if (!confirm.isConfirmed) return

  try {
    showLoadingAlert('Menghapus Purchase Requisition...', 'Mohon tunggu sebentar.')

    const response = await axios.delete(
      `/transaction/purchase-request/${encodeURIComponent(row.public_id)}`,
      {
        headers: {
          Accept: 'application/json',
        },
      },
    )

    closeAlert()

    if (response.data?.success) {
      showSuccessToast({
        title: t('common.alert.success'),
        text: `Purchase Requisition "${nomorPr}" berhasil dihapus`,
      })

      await fetchPurchaseRequests({ diam: true })

      return
    }

    showErrorToast({
      title: 'Gagal',
      text: response.data?.message || 'Gagal menghapus Purchase Requisition',
    })
  } catch (error: any) {
    closeAlert()

    showErrorToast({
      title: 'Gagal',
      text: error.response?.data?.message || 'Gagal menghapus Purchase Requisition',
    })
  }
}

const openDetail = async (publicId: string): Promise<void> => {
  if (!publicId) return

  visiblePoCount.value = 2
  detailDialog.value = true
  detailLoading.value = true
  detailError.value = ''
  detailPurchaseRequest.value = null
  detailPurchaseRequestPublicId.value = publicId

  try {
    const response = await axios.get(`/transaction/purchase-request/${publicId}`, {
      headers: {
        Accept: 'application/json',
      },
    })

    const detail = response.data?.data

    if (!detail) {
      throw new Error('Data purchase requisition tidak ditemukan')
    }

    if (
      !Array.isArray(detail.approvals)
      && Array.isArray(response.data?.approvals)
    ) {
      detail.approvals = response.data.approvals
    }

    detailPurchaseRequest.value = detail

    await nextTick()

    const selectedIndex = detailVendors.value.findIndex(v => v.is_selected)
    openedVendorPanels.value = selectedIndex >= 0 ? [selectedIndex] : []
  } catch (error: unknown) {
    const err = error as AxiosErrorShape

    detailError.value = getApiErrorMessage(
      err,
      'Gagal memuat detail purchase requisition',
    )

    detailLoading.value = false

  } finally {
    detailLoading.value = false
  }
}


type SimpleApprovalHistory = {
  id: number | string
  step_order: number
  label: string
  status: string
  processed_by: string
  processed_at: string | null
  notes: string | null
}

const normalizeApprovalText = (value: unknown): string => {
  return String(value ?? '').trim()
}

const formatSimpleApprovalDateTime = (value?: string | null): string => {
  if (!value)
    return '-'

  const date = new Date(value)

  if (Number.isNaN(date.getTime()))
    return String(value)

  const dd = String(date.getDate()).padStart(2, '0')
  const mm = String(date.getMonth() + 1).padStart(2, '0')
  const yyyy = date.getFullYear()
  const hh = String(date.getHours()).padStart(2, '0')
  const ii = String(date.getMinutes()).padStart(2, '0')

  return `${dd}/${mm}/${yyyy} ${hh}:${ii}`
}

const getRawDetailApprovals = (): any[] => {
  const detail = detailPurchaseRequest.value as any

  const rawApprovals =
    detail?.approvals
    ?? detail?.approval_histories
    ?? detail?.approvalHistories
    ?? detail?.approval_history
    ?? detail?.approvalHistory
    ?? []

  return Array.isArray(rawApprovals)
    ? rawApprovals
    : []
}

const detailApprovalHistories = computed<SimpleApprovalHistory[]>(() => {
  return getRawDetailApprovals()
    .map((item: any, index: number): SimpleApprovalHistory => {
      const stepOrder = Number(
        item.step_order
        ?? item.approval_step_order
        ?? item.step
        ?? index + 1,
      )

      const status = normalizeApprovalText(
        item.status
        ?? item.result
        ?? item.action
        ?? item.approval_status,
      ).toUpperCase()

      const actionAt = status === 'REJECTED'
        ? (
          item.rejected_at
          ?? item.processed_at
          ?? item.updated_at
          ?? item.created_at
          ?? null
        )
        : status === 'APPROVED'
          ? (
            item.approved_at
            ?? item.signed_at
            ?? item.processed_at
            ?? item.updated_at
            ?? item.created_at
            ?? null
          )
          : (
            item.processed_at
            ?? item.updated_at
            ?? item.created_at
            ?? null
          )

      return {
        id: item.id ?? `${stepOrder}-${index}`,
        step_order: Number.isFinite(stepOrder) && stepOrder > 0
          ? stepOrder
          : index + 1,
        label:
          normalizeApprovalText(item.label)
          || normalizeApprovalText(item.approval_label)
          || normalizeApprovalText(item.position)
          || normalizeApprovalText(item.role_name)
          || normalizeApprovalText(item.role)
          || `Tahap ${index + 1}`,
        status,
        /*
        |--------------------------------------------------------------------------
        | Diproses Oleh
        |--------------------------------------------------------------------------
        | Hanya tampilkan nama untuk tahap yang benar-benar sudah diproses.
        | Tahap WAITING/PENDING belum diproses siapapun, walaupun nama calon
        | approver sudah tersimpan sebagai snapshot.
        |--------------------------------------------------------------------------
        */
        processed_by: ['APPROVED', 'REJECTED'].includes(status)
          ? (
            normalizeApprovalText(item.approver_name_snapshot)
            || normalizeApprovalText(item.processed_by_name)
            || normalizeApprovalText(item.approved_by_name)
            || normalizeApprovalText(item.rejected_by_name)
            || normalizeApprovalText(item.user_name)
            || normalizeApprovalText(item.approver_name)
            || '-'
          )
          : '-',
        processed_at: actionAt,
        notes:
          normalizeApprovalText(item.notes)
          || normalizeApprovalText(item.remark)
          || normalizeApprovalText(item.keterangan)
          || null,
      }
    })
    .sort((a, b) => a.step_order - b.step_order)
})

const getSimpleApprovalStatusLabel = (status: string): string => {
  const normalized = normalizeApprovalText(status).toUpperCase()

  if (normalized === 'APPROVED')
    return t('purchaseRequest.detail.approvalStatus.approved')

  if (normalized === 'WAITING')
    return t('purchaseRequest.detail.approvalStatus.waiting')

  if (normalized === 'PENDING')
    return t('purchaseRequest.detail.approvalStatus.pending')

  if (normalized === 'REJECTED')
    return t('purchaseRequest.detail.approvalStatus.rejected')

  if (normalized === 'CANCELLED')
    return t('purchaseRequest.detail.approvalStatus.cancelled')

  if (!normalized)
    return '-'

  return normalized
    .replace(/_/g, ' ')
    .toLowerCase()
    .replace(/\b\w/g, char => char.toUpperCase())
}

const getSimpleApprovalStatusColor = (status: string): string => {
  const normalized = normalizeApprovalText(status).toUpperCase()

  if (normalized === 'APPROVED')
    return 'success'

  if (normalized === 'WAITING')
    return 'warning'

  if (normalized === 'PENDING')
    return 'secondary'

  if (normalized === 'REJECTED')
    return 'error'

  if (normalized === 'CANCELLED')
    return 'default'

  return 'primary'
}

const getSimpleApprovalStatusIcon = (status: string): string => {
  const normalized = normalizeApprovalText(status).toUpperCase()

  if (normalized === 'APPROVED')
    return 'tabler-circle-check'

  if (normalized === 'WAITING')
    return 'tabler-loader-2'

  if (normalized === 'PENDING')
    return 'tabler-clock'

  if (normalized === 'REJECTED')
    return 'tabler-circle-x'

  if (normalized === 'CANCELLED')
    return 'tabler-ban'

  return 'tabler-help-circle'
}

const parseDetailNumber = (value: unknown): number => {
  if (typeof value === 'number')
    return Number.isFinite(value) ? value : 0

  if (value === null || value === undefined)
    return 0

  let normalized = String(value)
    .trim()
    .replace(/Rp/gi, '')
    .replace(/IDR/gi, '')
    .replace(/\s+/g, '')

  if (!normalized)
    return 0

  if (normalized.includes('.') && normalized.includes(',')) {
    normalized = normalized.replace(/\./g, '').replace(',', '.')
  }
  else if (/^\d{1,3}(\.\d{3})+(,\d+)?$/.test(normalized)) {
    normalized = normalized.replace(/\./g, '').replace(',', '.')
  }
  else {
    normalized = normalized.replace(',', '.')
  }

  normalized = normalized.replace(/[^\d.-]/g, '')

  const numeric = Number(normalized)

  return Number.isFinite(numeric) ? numeric : 0
}

const calcDetailGrandTotal = (items: any[] = []): number => {
  return items.reduce((total, item) => {
    return total + parseDetailNumber(item.subtotal || 0)
  }, 0)
}

const roundDetailCurrency = (value: number): number => {
  return Math.round((Number(value || 0) + Number.EPSILON) * 100) / 100
}

const normalizePKPValue = (value: unknown): string => {
  return String(value ?? 'NON_PKP')
    .trim()
    .toUpperCase()
    .replace(/[\s-]+/g, '_')
}

const isPKPStatus = (value: unknown): boolean => {
  return normalizePKPValue(value) === 'PKP'
}

const getDetailStatusPKP = (detail: any | null | undefined): string => {
  return String(
    detail?.recommended_vendor?.status_pkp
    ?? detail?.status_pkp
    ?? 'NON_PKP',
  )
}

const isDetailPurchaseRequestPKP = (detail: any | null | undefined): boolean => {
  return isPKPStatus(getDetailStatusPKP(detail))
}

const getDetailSubtotalItem = (detail: any | null | undefined): number => {
  const storedSubtotal = parseDetailNumber(
    detail?.subtotal_item
    ?? detail?.subtotal_before_tax
    ?? 0,
  )

  if (storedSubtotal > 0)
    return roundDetailCurrency(storedSubtotal)

  const items = Array.isArray(detail?.items)
    ? detail.items
    : []

  return roundDetailCurrency(calcDetailGrandTotal(items))
}

const getDetailDpp = (detail: any | null | undefined): number => {
  const storedDpp = parseDetailNumber(detail?.dpp ?? 0)

  if (storedDpp > 0)
    return roundDetailCurrency(storedDpp)

  if (!isDetailPurchaseRequestPKP(detail))
    return 0

  return roundDetailCurrency(getDetailSubtotalItem(detail) * 11 / 12)
}

const getDetailPpn = (detail: any | null | undefined): number => {
  const storedPpn = parseDetailNumber(detail?.ppn ?? 0)

  if (storedPpn > 0)
    return roundDetailCurrency(storedPpn)

  if (!isDetailPurchaseRequestPKP(detail))
    return 0

  return roundDetailCurrency(getDetailDpp(detail) * 0.12)
}

const getDetailGrandTotal = (detail: any | null | undefined): number => {
  const storedTotal = parseDetailNumber(
    detail?.total_amount
    ?? detail?.grand_total
    ?? detail?.total_nilai
    ?? detail?.total
    ?? 0,
  )

  if (storedTotal > 0)
    return roundDetailCurrency(storedTotal)

  const subtotal = getDetailSubtotalItem(detail)

  if (!isDetailPurchaseRequestPKP(detail))
    return roundDetailCurrency(subtotal)

  return roundDetailCurrency(subtotal + getDetailPpn(detail))
}

const getDetailTotalPo = (detail: any | null | undefined): number => {
  const purchaseOrders = Array.isArray(detail?.purchase_orders)
    ? detail.purchase_orders
    : []

  if (purchaseOrders.length > 0) {
    return roundDetailCurrency(
      purchaseOrders.reduce((total: number, po: any) => {
        const status = String(po?.status ?? '')
          .trim()
          .toUpperCase()

        if (['REJECTED', 'CANCELLED', 'CANCELED'].includes(status))
          return total

        return total + parseDetailNumber(
          po?.total_nilai
          ?? po?.total_amount
          ?? po?.grand_total
          ?? po?.total
          ?? 0,
        )
      }, 0),
    )
  }

  return roundDetailCurrency(
    parseDetailNumber(
      detail?.total_po
      ?? detail?.total_po_amount
      ?? detail?.total_ordered
      ?? 0,
    ),
  )
}

const getDetailOutstandingSubtotal = (detail: any | null | undefined): number => {
  const items = Array.isArray(detail?.items)
    ? detail.items
    : []

  return roundDetailCurrency(
    items.reduce((total: number, item: any) => {
      const qtyOutstanding = parseDetailNumber(
        item?.qty_outstanding
        ?? item?.outstanding_qty
        ?? 0,
      )

      const price = parseDetailNumber(
        item?.harga_unit
        ?? item?.price
        ?? item?.unit_price
        ?? 0,
      )

      return total + (qtyOutstanding * price)
    }, 0),
  )
}

const getDetailTotalOutstanding = (detail: any | null | undefined): number => {
  const outstandingSubtotal = getDetailOutstandingSubtotal(detail)

  if (outstandingSubtotal <= 0)
    return 0

  const backendOutstanding = parseDetailNumber(
    detail?.outstanding_po_amount
    ?? detail?.total_outstanding
    ?? 0,
  )

  if (backendOutstanding > 0)
    return roundDetailCurrency(backendOutstanding)

  if (!isDetailPurchaseRequestPKP(detail))
    return roundDetailCurrency(outstandingSubtotal)

  const outstandingDpp = roundDetailCurrency(outstandingSubtotal * 11 / 12)
  const outstandingPpn = roundDetailCurrency(outstandingDpp * 0.12)

  return roundDetailCurrency(outstandingSubtotal + outstandingPpn)
}

const getDetailValueDifferenceRaw = (detail: any | null | undefined): number => {
  const backendRawDifference = detail?.value_difference_raw

  if (backendRawDifference !== null && backendRawDifference !== undefined)
    return roundDetailCurrency(parseDetailNumber(backendRawDifference))

  const totalPo = getDetailTotalPo(detail)

  if (totalPo <= 0)
    return 0

  return roundDetailCurrency(
    getDetailGrandTotal(detail) - totalPo,
  )
}

const getDetailValueDifferenceAmount = (detail: any | null | undefined): number => {
  const backendDifference = parseDetailNumber(
    detail?.value_difference_amount
    ?? 0,
  )

  if (backendDifference > 0)
    return roundDetailCurrency(backendDifference)

  return roundDetailCurrency(
    Math.abs(getDetailValueDifferenceRaw(detail)),
  )
}

const getDetailValueDifferenceType = (detail: any | null | undefined): string => {
  const backendType = String(detail?.value_difference_type ?? '')
    .trim()
    .toUpperCase()

  if (['EFFICIENCY', 'INCREASE', 'NONE'].includes(backendType))
    return backendType

  const amount = getDetailValueDifferenceAmount(detail)

  if (amount <= 0)
    return 'NONE'

  return getDetailValueDifferenceRaw(detail) >= 0
    ? 'EFFICIENCY'
    : 'INCREASE'
}

const getDetailValueDifferenceLabel = (detail: any | null | undefined): string => {
  /*
  |--------------------------------------------------------------------------
  | value_difference_label dari backend sengaja tidak dipakai
  |--------------------------------------------------------------------------
  | Backend mengembalikan label dalam Bahasa Indonesia saja, sehingga akan
  | menimpa terjemahan i18n di sini. Label selalu dihitung ulang di FE dari
  | value_difference_type (netral bahasa) supaya ikut berubah sesuai locale.
  |--------------------------------------------------------------------------
  */
  const type = getDetailValueDifferenceType(detail)

  if (type === 'EFFICIENCY')
    return t('purchaseRequest.detail.valueDifferenceEfficiency')

  if (type === 'INCREASE')
    return t('purchaseRequest.detail.valueDifferenceIncrease')

  return t('purchaseRequest.detail.valueDifferenceDefault')
}

const getDetailValueDifferenceColor = (detail: any | null | undefined): string => {
  const type = getDetailValueDifferenceType(detail)

  if (type === 'EFFICIENCY')
    return 'success'

  if (type === 'INCREASE')
    return 'error'

  return 'secondary'
}

const shouldShowDetailValueDifference = (detail: any | null | undefined): boolean => {
  const statusPo = String(detail?.status_po ?? '')
    .trim()
    .toUpperCase()

  /*
  |--------------------------------------------------------------------------
  | Selisih nilai baru final jika seluruh qty PR sudah menjadi PO
  |--------------------------------------------------------------------------
  | Jika status_po masih OPEN / PARTIAL, selisih antara Grand Total PR dan
  | Total Sudah PO belum boleh dianggap efisiensi atau kenaikan, karena proses
  | PO belum selesai.
  |--------------------------------------------------------------------------
  */
  if (statusPo !== 'COMPLETED')
    return false

  return getDetailTotalPo(detail) > 0
    && getDetailValueDifferenceAmount(detail) > 0
}

const getDetailItemSubtotal = (item: any): number => {
  const storedSubtotal = parseDetailNumber(item?.subtotal ?? 0)

  if (storedSubtotal > 0)
    return roundDetailCurrency(storedSubtotal)

  return roundDetailCurrency(
    parseDetailNumber(item?.qty ?? 0)
    * parseDetailNumber(item?.harga_unit ?? 0),
  )
}

const getDetailItemDpp = (item: any): number => {
  return roundDetailCurrency(getDetailItemSubtotal(item) * 11 / 12)
}

const getDetailItemPpn = (item: any): number => {
  return roundDetailCurrency(getDetailItemDpp(item) * 0.12)
}

const getDetailVendorPaymentMethod = (detail: any | null | undefined): string => {
  return String(
    detail?.recommended_vendor?.jenis_pembayaran
    ?? detail?.jenis_pembayaran
    ?? '-',
  ) || '-'
}

const getDetailVendorTop = (detail: any | null | undefined): string => {
  const top = detail?.recommended_vendor?.top
    ?? detail?.top
    ?? null

  if (top === null || top === undefined || top === '')
    return '-'

  const numericTop = parseDetailNumber(top)

  if (!Number.isFinite(numericTop) || numericTop <= 0)
    return '-'

  return `${formatNumberWithoutRp(numericTop)} Hari`
}

watch(currentPage, async () => {
  await fetchPurchaseRequests()
})

watch(rowPerPage, async () => {
  currentPage.value = 1
  await fetchPurchaseRequests()
})

watch([searchQuery, selectedStatus, selectedStatusPO, tanggalMulai, tanggalSelesai, onlyWaitingMyApproval], async () => {
  currentPage.value = 1
  await fetchPurchaseRequests()
})

watch(tanggalSelesai, async (newValue) => {
  if (!newValue || !tanggalMulai.value) return

  const startDate = new Date(tanggalMulai.value)
  const endDate = new Date(newValue)

  if (endDate < startDate) {
    tanggalSelesai.value = null

    showErrorToast({
      title: 'Tanggal Tidak Valid',
      text: 'Tanggal akhir tidak boleh lebih kecil dari tanggal awal.',
    })
  }
})

watch(tanggalMulai, async (newValue) => {
  if (!newValue || !tanggalSelesai.value) return

  const startDate = new Date(newValue)
  const endDate = new Date(tanggalSelesai.value)

  if (endDate < startDate) {
    tanggalSelesai.value = null

    showErrorToast({
      title: 'Tanggal Tidak Valid',
      text: 'Tanggal akhir tidak boleh lebih kecil dari tanggal awal.',
    })
  }
})

onMounted(async () => {
  await permissionStore.loadPermissions()

  if (!canView.value) {
    await router.replace('/forbidden')
    return
  }

  isCheckingPermission.value = false


  await fetchPurchaseRequests()

  const success = route.query.success

  window.addEventListener(
    'resize',
    resizeSignatureCanvas,
  )

  if (success) {
    await router.replace({
      path: '/non_stock/purchase_request',
      query: {},
    })

    setTimeout(() => {
      if (success === 'created') {
        showSuccessToast({
          title: t('common.alert.success'),
          text: t('purchaseRequest.list.toast.createdSuccess'),
        })
      }

      if (success === 'updated') {
        showSuccessToast({
          title: t('common.alert.success'),
          text: t('purchaseRequest.list.toast.updatedSuccess'),
        })
      }
    }, 300)
  }
})

onBeforeUnmount(() => {
  window.removeEventListener('resize', resizeSignatureCanvas)
})
</script>

<template>
  <section>
    <!-- Filters -->
    <VCard class="mb-6 pr-filter-card">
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
                {{ t('purchaseRequest.list.filtersTitle') }}
              </div>

              <div class="text-body-2 text-medium-emphasis mt-1">
                {{ t('purchaseRequest.list.filtersSubtitle') }}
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
            {{ t('purchaseRequest.list.filters.resetButton') }}
          </VBtn>
        </div>

        <VRow class="pr-filter-grid">
          <VCol
            cols="12"
            md="4"
          >
            <VTextField
              v-model="searchQuery"
              :label="t('purchaseRequest.list.filters.searchLabel')"
              :placeholder="t('purchaseRequest.list.filters.searchPlaceholder')"
              density="compact"
              prepend-inner-icon="tabler-search"
              clearable
              hide-details
            />
          </VCol>

          <VCol
            cols="12"
            md="4"
          >
            <AppDateTimePicker
              v-model="tanggalMulai"
              :label="t('purchaseRequest.list.filters.startDate')"
              density="compact"
              clearable
              :config="{ dateFormat: 'Y-m-d', position: 'below' }"
            />
          </VCol>

          <VCol
            cols="12"
            md="4"
          >
            <AppDateTimePicker
              v-model="tanggalSelesai"
              :label="t('purchaseRequest.list.filters.endDate')"
              density="compact"
              clearable
              :config="{ dateFormat: 'Y-m-d', position: 'below' }"
            />
          </VCol>

          <VCol
            cols="12"
            md="3"
          >
            <VSelect
              v-model="selectedStatus"
              :label="t('purchaseRequest.list.filters.statusLabel')"
              :items="statusItems"
              item-title="title"
              item-value="value"
              density="compact"
              prepend-inner-icon="tabler-progress-check"
              hide-details
            />
          </VCol>

          <VCol
            cols="12"
            md="3"
          >
            <VSelect
              v-model="selectedStatusPO"
              :label="t('purchaseRequest.list.table.statusPo')"
              :items="statusPOItems"
              item-title="title"
              item-value="value"
              density="compact"
              prepend-inner-icon="tabler-file-invoice"
              hide-details
            />
          </VCol>

          <!--
            Hanya bagi yang memang berdiri di rantai approval modul ini.

            Bagi yang tidak pernah menyetujui apa pun di sini, saringan ini
            hanya tombol yang selalu mengosongkan daftar -- dan yang
            menyalakannya akan mengira datanya hilang.
          -->
          <VCol
            v-if="abilities.is_approver"
            cols="12"
            md="6"
          >
            <div
              class="approval-filter-box"
              :class="{ 'is-active': onlyWaitingMyApproval }"
            >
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

                <div class="min-w-0">
                  <div class="text-caption text-medium-emphasis approval-filter-subtitle">
                    {{ t('purchaseRequest.list.onlyMyApproval') }}
                  </div>
                </div>
              </div>

              <VSwitch
                v-model="onlyWaitingMyApproval"
                color="warning"
                inset
                hide-details
              />
            </div>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- Table -->
    <VCard>
      <VCardText class="d-flex flex-wrap gap-4 align-center">
        <VBtn
          v-if="canCreatePurchaseRequest"
          color="primary"
          prepend-icon="tabler-plus"
          class="text-none"
          @click="goToCreate"
        >
          {{ t('purchaseRequest.list.createButton') }}
        </VBtn>

        <!--
          Tombol mengikuti permission export tersendiri. Isi file selalu sama
          dengan daftar yang sedang tampil, termasuk filternya.
        -->
        <VBtn
          v-if="canExport"
          color="success"
          variant="tonal"
          prepend-icon="tabler-file-spreadsheet"
          class="text-none"
          :loading="isExporting"
          :disabled="loading"
          @click="exportExcel"
        >
          {{ t('purchaseRequest.list.exportButton') }}
        </VBtn>

        <VSpacer />

        <!-- Pasangan wajib dari penyegaran senyap; lihat useRefreshStamp. -->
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
            {{ t('purchaseRequest.list.toast.loadingText') }}
          </VChip>

          <!-- ERROR -->
          <VBtn
            v-else-if="loadError"
            size="small"
            color="error"
            variant="tonal"
            prepend-icon="tabler-refresh"
            @click="fetchPurchaseRequests"
          >
            {{ t('purchaseRequest.list.toast.reloadData') }}
          </VBtn>
        </div>
      </VCardText>

      <VDivider />

      <VTable class="text-no-wrap">
        <thead>
          <tr>
            <th scope="col">{{ t('purchaseRequest.list.table.no') }}</th>
            <th scope="col">{{ t('purchaseRequest.list.table.nomorPr') }}</th>
            <th scope="col">{{ t('purchaseRequest.list.table.tanggal') }}</th>
            <th scope="col">{{ t('purchaseRequest.list.table.cabang') }}</th>
            <th scope="col">{{ t('purchaseRequest.list.table.department') }}</th>
            <th scope="col" class="text-end">{{ t('purchaseRequest.list.table.total') }}</th>
            <th scope="col">{{ t('purchaseRequest.list.table.statusApproval') }}</th>
            <th scope="col">
              <span class="d-inline-flex align-center gap-1">
                {{ t('purchaseRequest.list.table.statusPo') }}

                <VIcon
                  icon="tabler-info-circle"
                  size="16"
                  class="text-medium-emphasis"
                  style="cursor: help;"
                />

                <VTooltip
                  activator="parent"
                  location="top"
                  max-width="320"
                >
                  {{ t('purchaseRequest.list.table.statusPoTooltip') }}
                </VTooltip>
              </span>
            </th>
            <th scope="col">{{ t('purchaseRequest.list.table.nomorPo') }}</th>
            <th scope="col" class="text-center" style="width: 5rem;">{{ t('purchaseRequest.list.table.actions') }}</th>
          </tr>
        </thead>

        <tbody>
          <tr
            v-for="(v, index) in rows"
            :key="v.id"
            :class="{
              'pr-row-need-approval':
                canApprovePurchaseRequest(v),
            }"
          >
            <td class="text-medium-emphasis">
              {{ ((currentPage - 1) * rowPerPage) + Number(index) + 1 }}
            </td>
            <td>
              <VMenu location="bottom start">
                <template #activator="{ props }">
                  <div
                    v-bind="props"
                    class="pr-number-action d-inline-flex flex-column gap-1"
                  >
                    <div class="d-flex align-center gap-1 font-weight-medium text-primary">
                      <span>{{ v.nomor_pr || '-' }}</span>
                      <VIcon
                        icon="tabler-chevron-down"
                        size="16"
                      />
                    </div>

                    <!--
                      Nama vendornya, di bawah nomornya.

                      Hanya bila ada: yang kosong tidak perlu diumumkan, dan
                      baris daftar yang padat tidak pantas diisi tanda hubung
                      yang tidak mengatakan apa-apa.
                    -->
                    <div
                      v-if="v.recommended_vendor?.nama_vendor"
                      class="text-caption text-medium-emphasis"
                    >
                      {{ v.recommended_vendor?.nama_vendor }}
                    </div>

                    <VChip
                      v-if="canApprovePurchaseRequest(v)"
                      size="x-small"
                      color="warning"
                      variant="tonal"
                      class="pr-approval-chip"
                    >
                      <VIcon
                        icon="tabler-alert-circle"
                        size="14"
                        start
                      />

                      {{ t('purchaseRequest.list.menu.waitingMyApprovalBadge') }}
                    </VChip>
                  </div>
                </template>

                  <VList>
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

                      <VListItemTitle>
                        {{ t('purchaseRequest.list.menu.viewDetail') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      href="javascript:void(0)"
                      @click="openApprovalHistory(v)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-history"
                          :size="20"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle>
                        {{ t('purchaseRequest.list.menu.approvalHistory') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="
                        String(v.status).toLowerCase() === 'approved'
                        && String(v.status).toLowerCase() !== 'rejected'
                      "
                      href="javascript:void(0)"
                      :disabled="printLoadingId === v.public_id"
                      @click="openPrintLanguageDialog(v.public_id)"
                    >
                      <template #prepend>
                        <VProgressCircular
                          v-if="printLoadingId === v.public_id"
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
                        {{
                          printLoadingId === v.public_id
                            ? t('purchaseRequest.list.menu.printLoading')
                            : t('purchaseRequest.list.menu.print')
                        }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="canApprovePurchaseRequest(v)"
                      href="javascript:void(0)"
                      :disabled="approveLoading"
                      @click="openApprovePurchaseRequest(v)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-circle-check"
                          :size="20"
                          class="me-3 text-success"
                        />
                      </template>

                      <VListItemTitle class="text-success">
                        {{ t('purchaseRequest.list.menu.approve') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="canApprovePurchaseRequest(v)"
                      href="javascript:void(0)"
                      :disabled="rejectLoading"
                      @click="openRejectPurchaseRequest(v)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="mdi-close-circle-outline"
                          :size="20"
                          color="error"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle class="text-error">
                        {{ t('purchaseRequest.list.menu.reject') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="String(v.status).toUpperCase() === 'APPROVED' && String(v.status_po).toUpperCase() === 'OPEN' && canCancelPurchaseRequest"
                      href="javascript:void(0)"
                      @click="openCancelPurchaseRequest(v)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-ban"
                          :size="20"
                          color="error"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle class="text-error">
                        {{ t('purchaseRequest.list.toast.cancelMenuLabel') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="v.can_submit"
                      href="javascript:void(0)"
                      @click="openSubmitPurchaseRequest(v)"
                    >
                      <template #prepend>
                        <VIcon icon="mdi-send-outline" :size="20" class="me-3" />
                      </template>

                      <VListItemTitle>{{ t('purchaseRequest.list.menu.submit') }}</VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="v.can_update"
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
                        {{ t('purchaseRequest.list.menu.edit') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="
                        String(v.status).toLowerCase() === 'draft'
                          && canDeletePurchaseRequest
                      "
                      href="javascript:void(0)"
                      @click="openDelete(v)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-trash"
                          :size="20"
                          class="me-3 text-error"
                        />
                      </template>

                      <VListItemTitle class="text-error">
                        {{ t('purchaseRequest.list.menu.delete') }}
                      </VListItemTitle>
                    </VListItem>
                  </VList>
              </VMenu>
            </td>
            <td class="text-medium-emphasis">{{ formatDate(v.tanggal_pr) }}</td>
            <td class="text-medium-emphasis">{{ v.cabang || '-' }}</td>
            <td class="text-medium-emphasis">{{ v.department || '-' }}</td>
            <td class="text-end font-weight-medium">
              Rp {{ formatNumberWithoutRp(v.total_amount || 0) }}
            </td>
            <td>
              <div class="d-flex flex-column align-start gap-1">
                <VChip
                  :color="getStatusColor(v.status)"
                  size="small"
                  class="text-capitalize"
                >
                  {{ formatStatus(v.status) }}
                </VChip>

                <!--
                  Lencana revisi, pada dokumen yang pernah dikembalikan.
                  Tetap tampil walau dokumennya sudah berjalan lagi:
                  inilah yang memberi tahu approver bahwa isinya sudah
                  berubah.
                -->
                <VChip
                  v-if="(v.revision_count || 0) > 0"
                  size="x-small"
                  color="warning"
                  variant="outlined"
                >
                  {{ t('common.revision.badge', { n: v.revision_count }) }}
                </VChip>
              </div>
            </td>
            <td>
              <template v-if="v.status_po">
                <VChip
                  :color="getStatusPOColor(v.status_po)"
                  size="small"
                  class="text-capitalize"
                >
                  {{ formatStatusPO(v.status_po) }}
                </VChip>
              </template>

              <span
                v-else
                class="text-medium-emphasis"
              >
                -
              </span>
            </td>
            <td>
              <template v-if="v.purchase_orders && v.purchase_orders.length">
                <div class="d-flex align-center gap-1">
                  <VChip
                    :color="getPoLinkStatusColor(v.purchase_orders[0].status)"
                    size="small"
                    variant="tonal"
                  >
                    {{ v.purchase_orders[0].nomor_po || '-' }}
                  </VChip>

                  <VMenu
                    v-if="v.purchase_orders.length > 1"
                    location="bottom start"
                  >
                    <template #activator="{ props }">
                      <VChip
                        v-bind="props"
                        size="small"
                        variant="tonal"
                        color="secondary"
                        style="cursor: pointer;"
                      >
                        +{{ v.purchase_orders.length - 1 }}
                      </VChip>
                    </template>

                    <VList density="compact">
                      <VListItem
                        v-for="po in v.purchase_orders"
                        :key="po.public_id"
                      >
                        <template #prepend>
                          <VChip
                            :color="getPoLinkStatusColor(po.status)"
                            size="x-small"
                            variant="flat"
                            class="me-2"
                          >
                            {{ formatStatus(po.status) }}
                          </VChip>
                        </template>

                        <VListItemTitle>
                          {{ po.nomor_po || '-' }}
                        </VListItemTitle>
                      </VListItem>
                    </VList>
                  </VMenu>
                </div>
              </template>

              <span
                v-else
                class="text-medium-emphasis"
              >
                -
              </span>
            </td>
            <td class="text-center" style="width: 5rem;">
              <VBtn
                size="x-small"
                color="default"
                variant="plain"
                icon
              >
                <VIcon
                  size="24"
                  icon="mdi-dots-vertical"
                />

                <VMenu activator="parent" location="bottom end">
                  <VList>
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

                      <VListItemTitle>
                        {{ t('purchaseRequest.list.menu.viewDetail') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      href="javascript:void(0)"
                      @click="openApprovalHistory(v)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-history"
                          :size="20"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle>
                        {{ t('purchaseRequest.list.menu.approvalHistory') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="
                        String(v.status).toLowerCase() === 'approved'
                        && String(v.status).toLowerCase() !== 'rejected'
                      "
                      href="javascript:void(0)"
                      :disabled="printLoadingId === v.public_id"
                      @click="openPrintLanguageDialog(v.public_id)"
                    >
                      <template #prepend>
                        <VProgressCircular
                          v-if="printLoadingId === v.public_id"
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
                        {{
                          printLoadingId === v.public_id
                            ? t('purchaseRequest.list.menu.printLoading')
                            : t('purchaseRequest.list.menu.print')
                        }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="canApprovePurchaseRequest(v)"
                      href="javascript:void(0)"
                      :disabled="approveLoading"
                      @click="openApprovePurchaseRequest(v)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-circle-check"
                          :size="20"
                          class="me-3 text-success"
                        />
                      </template>

                      <VListItemTitle class="text-success">
                        {{ t('purchaseRequest.list.menu.approve') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="canApprovePurchaseRequest(v)"
                      href="javascript:void(0)"
                      :disabled="rejectLoading"
                      @click="openRejectPurchaseRequest(v)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="mdi-close-circle-outline"
                          :size="20"
                          color="error"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle class="text-error">
                        {{ t('purchaseRequest.list.menu.reject') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="canApprovePurchaseRequest(v)"
                      href="javascript:void(0)"
                      :disabled="returnLoading"
                      @click="openReturn(v)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="mdi-undo-variant"
                          :size="20"
                          color="warning"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle class="text-warning">
                        {{ t('common.revision.menuReturn') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="String(v.status).toUpperCase() === 'APPROVED' && String(v.status_po).toUpperCase() === 'OPEN' && canCancelPurchaseRequest"
                      href="javascript:void(0)"
                      @click="openCancelPurchaseRequest(v)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-ban"
                          :size="20"
                          color="error"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle class="text-error">
                        {{ t('purchaseRequest.list.toast.cancelMenuLabel') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="v.can_submit"
                      href="javascript:void(0)"
                      @click="openSubmitPurchaseRequest(v)"
                    >
                      <template #prepend>
                        <VIcon icon="mdi-send-outline" :size="20" class="me-3" />
                      </template>

                      <VListItemTitle>{{ t('purchaseRequest.list.menu.submit') }}</VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="v.can_update"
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
                        {{ t('purchaseRequest.list.menu.edit') }}
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="
                        String(v.status).toLowerCase() === 'draft'
                          && canDeletePurchaseRequest
                      "
                      href="javascript:void(0)"
                      @click="openDelete(v)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-trash"
                          :size="20"
                          class="me-3 text-error"
                        />
                      </template>

                      <VListItemTitle class="text-error">
                        {{ t('purchaseRequest.list.menu.delete') }}
                      </VListItemTitle>
                    </VListItem>
                  </VList>
                </VMenu>
              </VBtn>
            </td>
          </tr>
        </tbody>

        <tfoot v-show="!rows.length && !loading">
          <tr>
            <td colspan="9" class="text-center">
              {{ t('purchaseRequest.list.toast.noDataAvailable') }}
            </td>
          </tr>
        </tfoot>
      </VTable>

      <VDivider />

      <!-- Footer pagination -->
      <VCardText class="d-flex align-center flex-wrap justify-end gap-4 pa-2">
        <div class="d-flex align-center me-3" style="width: 220px;">
          <span class="text-no-wrap me-3">{{ t('purchaseRequest.list.toast.rowsPerPage') }}</span>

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

    <VDialog
      v-model="printLanguageDialog"
      max-width="460"
      persistent
    >
      <VCard class="rounded-lg">
        <VCardItem>
          <template #prepend>
            <VAvatar
              color="primary"
              variant="tonal"
              size="42"
              class="me-3"
            >
              <VIcon
                icon="tabler-language"
                size="23"
              />
            </VAvatar>
          </template>

          <VCardTitle>
            {{ t('purchaseRequest.list.printLanguageDialog.title') }}
          </VCardTitle>

          <VCardSubtitle>
            {{ t('purchaseRequest.list.printLanguageDialog.subtitle') }}
          </VCardSubtitle>
        </VCardItem>

        <VDivider />

        <VCardText class="pa-5">
          <VRow>
            <VCol
              cols="12"
              sm="6"
            >
              <VBtn
                block
                size="large"
                color="primary"
                variant="tonal"
                :disabled="Boolean(printLoadingId)"
                @click="printPurchaseRequisition('id')"
                class="text-none"
              >

                Indonesia
              </VBtn>
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <VBtn
                block
                size="large"
                color="primary"
                variant="tonal"
                :disabled="Boolean(printLoadingId)"
                @click="printPurchaseRequisition('en')"
                class="text-none"
              >

                English
              </VBtn>
            </VCol>
          </VRow>
        </VCardText>

        <VDivider />

        <VCardActions class="justify-end pa-4">
          <VBtn
            variant="text"
            color="secondary"
            :disabled="Boolean(printLoadingId)"
            @click="closePrintLanguageDialog"
            class="text-none"
          >
            {{ t('common.actions.cancel') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <VDialog
      v-model="detailDialog"
      max-width="1250"
      persistent
      scrollable
    >
      <VCard class="pr-detail-card">
        <VCardTitle class="pr-detail-header px-6 py-5">
          <div class="d-flex align-center gap-3">
            <VAvatar
              color="primary"
              variant="tonal"
              size="42"
            >
              <VIcon icon="tabler-file-description" />
            </VAvatar>

            <div>
              <div class="text-h6 font-weight-bold">
                {{ t('purchaseRequest.detail.title') }}
              </div>
            </div>

            <VChip
              v-if="detailPurchaseRequest"
              size="small"
              variant="tonal"
              :color="getStatusColor(detailPurchaseRequest.status)"
              class="text-capitalize ms-2"
            >
              {{ formatStatus(detailPurchaseRequest.status) || '-' }}
            </VChip>
          </div>

          <VBtn
            icon
            variant="text"
            color="primary"
            @click="detailDialog = false"
          >
            <VIcon icon="tabler-x" />
          </VBtn>
        </VCardTitle>

        <VDivider />

        <VCardText class="pa-6">
          <div
            v-if="detailLoading"
            class="d-flex flex-column align-center justify-center py-12"
          >
            <VProgressCircular
              indeterminate
              size="46"
              width="4"
              color="primary"
            />
            <div class="mt-4 text-medium-emphasis">
              {{ t('purchaseRequest.detail.loading') }}
            </div>
          </div>

          <VAlert
            v-else-if="detailError"
            type="error"
            variant="tonal"
            border="start"
          >
            <div class="d-flex align-center justify-space-between w-100">
              <div>{{ detailError }}</div>

              <VBtn
                size="small"
                color="error"
                variant="outlined"
                prepend-icon="tabler-refresh"
                @click="detailPurchaseRequestPublicId && openDetail(detailPurchaseRequestPublicId)"
              >
                {{ t('purchaseRequest.detail.retryButton') }}
              </VBtn>
            </div>
          </VAlert>

          <div v-else-if="detailPurchaseRequest">
            <!-- SUMMARY TOP -->
            <VRow class="mb-5">
              <VCol cols="12" md="8">
                <VCard
                  class="h-100 rounded-md pr-info-card"
                >
                  <VCardText>
                    <div class="d-flex align-center justify-space-between flex-wrap gap-3 mb-4">
                      <div>
                        <div class="text-caption text-medium-emphasis">
                          {{ t('purchaseRequest.detail.labelPr') }}
                        </div>
                        <div class="text-h6 font-weight-bold">
                          {{ detailPurchaseRequest.nomor_pr || '-' }}
                        </div>
                      </div>

                      <!-- <VChip
                        size="small"
                        color="primary"
                        variant="tonal"
                        prepend-icon="tabler-calendar"
                      >
                        {{ formatDate(detailPurchaseRequest.tanggal_pr) || '-' }}
                      </VChip> -->
                    </div>

                    <VRow>
                      <VCol cols="12" md="6">
                        <div class="info-box">
                          <div class="info-label">{{ t('purchaseRequest.detail.cabang') }}</div>
                          <div class="info-value">{{ detailPurchaseRequest.cabang || '-' }}</div>
                        </div>
                      </VCol>

                      <VCol cols="12" md="6">
                        <div class="info-box">
                          <div class="info-label">{{ t('purchaseRequest.detail.department') }}</div>
                          <div class="info-value">{{ detailPurchaseRequest.department || '-' }}</div>
                        </div>
                      </VCol>

                      <VCol cols="12" md="6">
                        <div class="info-box">
                          <div class="info-label">{{ t('purchaseRequest.detail.kategori') }}</div>
                          <div class="info-value">{{ detailPurchaseRequest.kategori || '-' }}</div>
                        </div>
                      </VCol>

                      <VCol cols="12" md="6">
                        <div class="info-box">
                          <div class="info-label">{{ t('purchaseRequest.detail.tipe') }}</div>
                          <div class="info-value">{{ detailPurchaseRequest.pr_type || '-' }}</div>
                        </div>
                      </VCol>


                      <VCol cols="12" md="6">
                        <div class="info-box">
                          <div class="info-label">{{ t('purchaseRequest.detail.createdBy') }}</div>
                          <div class="info-value">
                            {{ detailPurchaseRequest.created_by_name || '-' }}
                          </div>
                        </div>
                      </VCol>

                      <VCol cols="12" md="6">
                        <div class="info-box">
                          <div class="info-label">{{ t('purchaseRequest.detail.createdAt') }}</div>
                          <div class="info-value">
                            {{ formatDate(detailPurchaseRequest.created_at) }}
                          </div>
                        </div>
                      </VCol>

                      <VCol cols="12" md="6">
                        <div class="info-box">
                          <div class="info-label">{{ t('purchaseRequest.detail.submittedBy') }}</div>
                          <div class="info-value">
                            {{ detailPurchaseRequest.submitted_by_name || '-' }}
                          </div>
                        </div>
                      </VCol>

                      <VCol cols="12" md="6">
                        <div class="info-box">
                          <div class="info-label">{{ t('purchaseRequest.detail.submittedAt') }}</div>
                          <div class="info-value">
                            {{ formatDate(detailPurchaseRequest.submitted_at) }}
                          </div>
                        </div>
                      </VCol>

                      <VCol cols="12">
                        <div class="info-box">
                          <div class="info-label">{{ t('purchaseRequest.detail.notes') }}</div>
                          <div class="info-value">
                            {{ detailPurchaseRequest.notes || '-' }}
                          </div>
                        </div>
                      </VCol>
                    </VRow>
                  </VCardText>
                </VCard>
              </VCol>

              <VCol cols="12" md="4">
                <VCard class="h-100 rounded-md total-card">
                  <VCardText>
                    <div class="text-caption text-medium-emphasis mb-1">
                      {{ t('purchaseRequest.detail.grandTotalEstimate') }}
                    </div>
                    <div class="text-h5 font-weight-bold mb-4">
                      Rp {{ formatNumberWithoutRp(getDetailGrandTotal(detailPurchaseRequest)) }}
                    </div>

                    <div class="text-caption text-medium-emphasis mb-2 d-inline-flex align-center gap-1">
                      {{ t('purchaseRequest.list.table.statusPo') }}

                      <VIcon
                        icon="tabler-info-circle"
                        size="14"
                        style="cursor: help;"
                      />

                      <VTooltip
                        activator="parent"
                        location="top"
                        max-width="320"
                      >
                        {{ t('purchaseRequest.list.table.statusPoTooltip') }}
                      </VTooltip>
                    </div>

                    <div class="mb-4">
                      <template v-if="detailPurchaseRequest.status_po">
                        <VChip
                          :color="getStatusPOColor(detailPurchaseRequest.status_po)"
                          size="small"
                          variant="tonal"
                        >
                          {{ formatStatusPO(detailPurchaseRequest.status_po) }}
                        </VChip>
                      </template>

                      <span
                        v-else
                        class="text-medium-emphasis"
                      >
                        -
                      </span>
                    </div>

                    <div
                      v-if="detailPurchaseRequest.purchase_orders?.length"
                      class="mb-4"
                    >
                      <div class="d-flex align-center justify-space-between mb-2">
                        <div class="text-caption text-medium-emphasis">
                          {{ t('purchaseRequest.detail.relatedPo') }}
                        </div>

                        <VChip
                          size="x-small"
                          color="primary"
                          variant="tonal"
                        >
                          {{ t('purchaseRequest.detail.poCount', { count: detailPurchaseRequest.purchase_orders.length }) }}
                        </VChip>
                      </div>

                      <div class="related-po-scroll">
                        <div class="d-flex flex-column gap-2">
                          <TransitionGroup
                            name="po-slide"
                            tag="div"
                            class="d-flex flex-column gap-2"
                          >
                            <div
                              v-for="po in visiblePurchaseOrders"
                              :key="po.id"
                              class="related-po-item"
                            >
                              <div class="d-flex align-start gap-2">
                                <VAvatar
                                  size="28"
                                  color="primary"
                                  variant="tonal"
                                >
                                  <VIcon
                                    icon="tabler-file-invoice"
                                    size="16"
                                  />
                                </VAvatar>

                                <div class="flex-grow-1 min-w-0">
                                  <div class="d-flex align-center justify-space-between gap-2">
                                    <div
                                      class="font-weight-bold text-primary related-po-number"
                                      :title="po.nomor_po"
                                    >
                                      {{ po.nomor_po }}
                                    </div>

                                    <VChip
                                      :color="getPoLinkStatusColor(po.status)"
                                      size="x-small"
                                      variant="tonal"
                                    >
                                      {{ formatStatus(po.status) }}
                                    </VChip>
                                  </div>

                                  <div class="related-po-meta">
                                    <span>Rp {{ formatNumberWithoutRp(po.total_nilai || 0) }}</span>
                                    <span>{{ formatDate(po.tanggal_po) }}</span>
                                  </div>
                                </div>
                              </div>
                            </div>
                          </TransitionGroup>

                          <VBtn
                            v-if="hasMorePurchaseOrders"
                            size="small"
                            variant="tonal"
                            color="primary"
                            block
                            prepend-icon="tabler-chevron-down"
                            @click="showMorePurchaseOrders"
                          >
                            {{ t('purchaseRequest.detail.showMore') }}
                          </VBtn>
                        </div>
                      </div>
                    </div>

                    <VDivider class="my-4" />

                    <div class="text-caption text-medium-emphasis mb-2">
                      {{ t('purchaseRequest.detail.recommendedVendor') }}
                    </div>

                    <div v-if="detailPurchaseRequest.recommended_vendor">
                      <div class="vendor-recommendation-box">
                        <div class="d-flex align-start gap-3">
                          <VAvatar
                            size="36"
                            color="success"
                            variant="tonal"
                            rounded="lg"
                          >
                            <VIcon icon="tabler-building-store" />
                          </VAvatar>

                          <div class="flex-grow-1 min-w-0">
                            <div class="font-weight-bold vendor-name">
                              {{ detailPurchaseRequest.recommended_vendor.nama_vendor || '-' }}
                            </div>

                            <div class="d-flex align-center flex-wrap gap-2 mt-2">
                              <VChip
                                :color="isDetailPurchaseRequestPKP(detailPurchaseRequest) ? 'primary' : 'secondary'"
                                size="small"
                                variant="tonal"
                              >
                                {{ formatStatusPKP(getDetailStatusPKP(detailPurchaseRequest)) }}
                              </VChip>

                              <VChip
                                color="success"
                                size="small"
                                variant="tonal"
                                prepend-icon="tabler-check"
                              >
                                {{ t('purchaseRequest.detail.recommendedBadge') }}
                              </VChip>
                            </div>
                          </div>
                        </div>

                        <VDivider class="my-3" />

                        <div class="vendor-payment-grid">
                          <div class="vendor-payment-item">
                            <div class="vendor-payment-label">
                              {{ t('purchaseRequest.detail.paymentType') }}
                            </div>
                            <div class="vendor-payment-value">
                              {{ getDetailVendorPaymentMethod(detailPurchaseRequest) }}
                            </div>
                          </div>

                          <div class="vendor-payment-item">
                            <div class="vendor-payment-label">
                              {{ t('purchaseRequest.detail.top') }}
                            </div>
                            <div class="vendor-payment-value">
                              {{ getDetailVendorTop(detailPurchaseRequest) }}
                            </div>
                          </div>
                        </div>
                      </div>
                    </div>

                    <VAlert
                      v-else
                      type="info"
                      variant="tonal"
                      density="compact"
                    >
                      {{ t('purchaseRequest.detail.noRecommendedVendor') }}
                    </VAlert>

                    <!--
                      Tipe Dokumen Khusus hanya muncul bila PR memang ditandai.
                      PR biasa tidak menampilkan bagian ini sama sekali, bukan
                      menampilkan tanda hubung.
                    -->
                    <div
                      v-if="detailPurchaseRequest.special_document_type?.name"
                      class="mt-4"
                    >
                      <VDivider class="mb-3" />

                      <div class="text-caption text-medium-emphasis mb-2">
                        {{ t('purchaseRequest.detail.specialDocumentType') }}
                      </div>

                      <VChip
                        size="small"
                        color="warning"
                        variant="tonal"
                      >
                        <VIcon
                          icon="tabler-ship"
                          size="14"
                          start
                        />
                        {{ detailPurchaseRequest.special_document_type.name }}
                      </VChip>
                    </div>
                  </VCardText>
                </VCard>
              </VCol>
            </VRow>

            <!-- ATTACHMENTS -->
            <VCard
              flat
              class="rounded-md"
            >
              <VCardText>
                <div class="d-flex align-center justify-space-between flex-wrap gap-3 mb-3">
                  <div class="d-flex align-center gap-2">
                    <VIcon
                      icon="tabler-paperclip"
                      color="primary"
                    />
                    <div class="text-subtitle-1 font-weight-bold">
                      {{ t('purchaseRequest.detail.attachmentsTitle') }}
                    </div>
                  </div>

                  <VChip
                    size="small"
                    color="primary"
                    variant="tonal"
                  >
                    {{ t('purchaseRequest.detail.fileCount', { count: detailPurchaseRequest.attachments?.length || 0 }) }}
                  </VChip>
                </div>

                <div
                  v-if="detailPurchaseRequest.attachments?.length"
                  class="d-flex flex-wrap gap-2"
                >
                  <VBtn
                    v-for="(file, index) in detailPurchaseRequest.attachments"
                    :key="index"
                    :href="file.filepath"
                    target="_blank"
                    variant="tonal"
                    color="primary"
                    size="small"
                    prepend-icon="tabler-external-link"
                  >
                    {{ file.original_filename || t('purchaseRequest.detail.attachmentFallbackName') }}
                  </VBtn>
                </div>

                <VAlert
                  v-else
                  type="info"
                  variant="tonal"
                  density="compact"
                >
                  {{ t('purchaseRequest.detail.noAttachments') }}
                </VAlert>
              </VCardText>
            </VCard>

            <!-- ITEMS -->
            <VCard
              flat
              class="rounded-md"
            >
              <VCardText>
                <div class="d-flex align-center justify-space-between flex-wrap gap-3 mb-4">
                  <div>
                    <div class="text-subtitle-1 font-weight-bold">
                      {{ t('purchaseRequest.detail.itemsTitle') }}
                    </div>
                  </div>

                  <VChip
                    size="small"
                    color="primary"
                    variant="tonal"
                    prepend-icon="tabler-list-details"
                  >
                    {{ t('purchaseRequest.detail.itemCount', { count: detailPurchaseRequest.items?.length || 0 }) }}
                  </VChip>
                </div>

                <div class="detail-item-table-wrapper">
                  <VTable class="detail-item-table">
                    <thead>
                      <tr>
                        <th class="text-center col-no">{{ t('common.itemTable.no') }}</th>
                        <th class="col-item">{{ t('common.itemTable.namaItem') }}</th>
                        <th class="col-note">{{ t('common.itemTable.keterangan') }}</th>
                        <th class="text-center col-unit">{{ t('common.itemTable.satuan') }}</th>
                        <th class="text-center col-qty">{{ t('common.itemTable.qty') }}</th>
                        <th class="text-center col-qty">{{ t('common.itemTable.qtyPo') }}</th>
                        <th class="text-center col-outstanding">{{ t('common.itemTable.outstanding') }}</th>
                        <th class="text-end col-money">{{ t('common.itemTable.hargaUnit') }}</th>
                        <th class="text-end col-money">{{ t('purchaseRequest.detail.subtotalPr') }}</th>
                      </tr>
                    </thead>

                    <tbody>
                      <tr
                        v-for="(item, itemIndex) in detailPurchaseRequest.items || []"
                        :key="item.id || itemIndex"
                      >
                        <td class="text-center col-no">{{ Number(itemIndex) + 1 }}</td>

                        <td class="col-item">
                          <div class="item-title">
                            {{ toTitleCase(item.nama_item) || '-' }}
                          </div>

                          <!--
                            Material group ditampilkan di bawah nama item.
                            Item lama yang belum punya grup tidak menampilkan
                            apa pun, bukan tanda hubung, agar tidak berisik.
                          -->
                          <VChip
                            v-if="item.material_group?.name && item.material_group.name !== '-'"
                            size="x-small"
                            color="primary"
                            variant="tonal"
                            class="mt-1"
                          >
                            <VIcon
                              icon="tabler-category"
                              size="12"
                              start
                            />
                            {{ item.material_group.name }}
                          </VChip>

                          <div
                            v-if="item.spesifikasi"
                            class="item-subtitle"
                          >
                            {{ item.spesifikasi }}
                          </div>
                        </td>

                        <td class="col-note">
                          <div class="text-wrap-cell text-pre-line">
                            {{ item.keterangan || '-' }}
                          </div>
                        </td>

                        <td class="text-center col-unit">
                          <VChip size="x-small" variant="tonal" color="secondary">
                            {{ item.satuan?.nama || '-' }}
                          </VChip>
                        </td>

                        <td class="text-center col-qty">{{ formatDecimalQty(item.qty) }}</td>
                        <td class="text-center col-qty">{{ formatDecimalQty(item.qty_po) }}</td>

                        <td class="text-center col-outstanding">
                          <VChip
                            size="default"
                            :color="Number(item.qty_outstanding || 0) > 0 ? 'warning' : 'success'"
                            variant="tonal"
                          >
                            {{ formatDecimalQty(item.qty_outstanding) }}
                          </VChip>
                        </td>

                        <td class="text-end col-money">{{ formatNumberWithoutRp(item.harga_unit) }}</td>
                        <td class="text-end col-money font-weight-bold">{{ formatNumberWithoutRp(item.subtotal) }}</td>
                      </tr>

                      <tr v-if="!detailPurchaseRequest.items?.length">
                        <td
                          colspan="11"
                          class="text-center text-medium-emphasis py-6"
                        >
                          {{ t('purchaseRequest.detail.noItems') }}
                        </td>
                      </tr>
                    </tbody>
                  </VTable>
                </div>

                <VRow class="mt-4 align-stretch">
                  <VCol
                    cols="12"
                    md="5"
                    lg="4"
                    class="order-1 order-md-2"
                  >
                    <VCard
                      variant="tonal"
                      class="summary-total-box h-100"
                    >
                      <VCardText class="py-3 px-4">
                        <div class="summary-row">
                          <span>{{ t('purchaseRequest.detail.subtotalItem') }}</span>
                          <strong>Rp {{ formatNumberWithoutRp(getDetailSubtotalItem(detailPurchaseRequest)) }}</strong>
                        </div>

                        <template v-if="isDetailPurchaseRequestPKP(detailPurchaseRequest)">
                          <div class="summary-row">
                            <span>{{ t('purchaseRequest.detail.dpp') }}</span>
                            <strong>Rp {{ formatNumberWithoutRp(getDetailDpp(detailPurchaseRequest)) }}</strong>
                          </div>

                          <div class="summary-row">
                            <span>{{ t('purchaseRequest.detail.ppn') }}</span>
                            <strong>Rp {{ formatNumberWithoutRp(getDetailPpn(detailPurchaseRequest)) }}</strong>
                          </div>
                        </template>

                        <VDivider class="my-2" />

                        <div class="summary-row grand-total">
                          <span>{{ t('purchaseRequest.detail.grandTotalPr') }}</span>
                          <strong>Rp {{ formatNumberWithoutRp(getDetailGrandTotal(detailPurchaseRequest)) }}</strong>
                        </div>

                        <div class="summary-row">
                          <span>{{ t('purchaseRequest.detail.totalPoDone') }}</span>
                          <strong>Rp {{ formatNumberWithoutRp(getDetailTotalPo(detailPurchaseRequest)) }}</strong>
                        </div>

                        <VDivider class="my-2" />

                        <div class="summary-row outstanding">
                          <span>{{ t('purchaseRequest.detail.outstandingPo') }}</span>
                          <strong>Rp {{ formatNumberWithoutRp(getDetailTotalOutstanding(detailPurchaseRequest)) }}</strong>
                        </div>

                        <template v-if="shouldShowDetailValueDifference(detailPurchaseRequest)">
                          <div class="summary-row value-difference">
                            <span>{{ getDetailValueDifferenceLabel(detailPurchaseRequest) }}</span>
                            <strong
                              :class="`text-${getDetailValueDifferenceColor(detailPurchaseRequest)}`"
                            >
                              Rp {{ formatNumberWithoutRp(getDetailValueDifferenceAmount(detailPurchaseRequest)) }}
                            </strong>
                          </div>
                        </template>
                      </VCardText>
                    </VCard>
                  </VCol>

                  <VCol
                    cols="12"
                    md="7"
                    lg="8"
                    class="order-2 order-md-1"
                  >
                    <VCard
                      variant="tonal"
                      class="approval-simple-box h-100"
                    >
                      <VCardText class="py-3 px-4">
                        <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-3">
                          <div class="d-flex align-center gap-2">
                            <VAvatar
                              size="30"
                              color="primary"
                              variant="tonal"
                            >
                              <VIcon
                                icon="tabler-route"
                                size="17"
                              />
                            </VAvatar>

                            <div>
                              <div class="text-subtitle-2 font-weight-bold">
                                {{ t('purchaseRequest.detail.approvalHistoryTitle') }}
                              </div>
                              <div class="text-caption text-medium-emphasis">
                                {{ t('purchaseRequest.detail.approvalHistorySubtitle') }}
                              </div>
                            </div>
                          </div>

                          <VChip
                            size="x-small"
                            color="primary"
                            variant="tonal"
                          >
                            {{ t('purchaseRequest.detail.approvalStageCount', { count: detailApprovalHistories.length }) }}
                          </VChip>
                        </div>

                        <div
                          v-if="detailApprovalHistories.length"
                          class="approval-simple-list"
                        >
                          <div
                            v-for="history in detailApprovalHistories"
                            :key="history.id"
                            class="approval-simple-item"
                          >
                            <div class="approval-step-circle">
                              {{ history.step_order }}
                            </div>

                            <div class="approval-simple-content">
                              <div class="d-flex align-center justify-space-between flex-wrap gap-2">
                                <div class="font-weight-bold approval-simple-title">
                                  {{ history.label }}
                                </div>

                                <VChip
                                  size="x-small"
                                  variant="tonal"
                                  :color="getSimpleApprovalStatusColor(history.status)"
                                  :prepend-icon="getSimpleApprovalStatusIcon(history.status)"
                                >
                                  {{ getSimpleApprovalStatusLabel(history.status) }}
                                </VChip>
                              </div>

                              <div class="approval-simple-meta">
                                <span>
                                  <VIcon
                                    icon="tabler-user"
                                    size="14"
                                    class="me-1"
                                  />
                                  {{ history.processed_by }}
                                </span>

                                <span>
                                  <VIcon
                                    icon="tabler-clock"
                                    size="14"
                                    class="me-1"
                                  />
                                  {{ formatSimpleApprovalDateTime(history.processed_at) }}
                                </span>
                              </div>

                              <div
                                v-if="history.notes"
                                class="approval-simple-notes"
                              >
                                {{ history.notes }}
                              </div>
                            </div>
                          </div>
                        </div>

                        <VAlert
                          v-else
                          type="info"
                          variant="tonal"
                          density="compact"
                        >
                          {{ t('purchaseRequest.detail.noApprovalHistory') }}
                        </VAlert>
                      </VCardText>
                    </VCard>
                  </VCol>
                </VRow>
              </VCardText>
            </VCard>
          </div>
          <!--
            Revisi: yang sedang berjalan, dan riwayatnya.

            Ditaruh paling bawah dengan sengaja. Yang dibaca lebih dulu
            adalah dokumennya sendiri; riwayat revisi dibaca sesudahnya,
            oleh orang yang ingin mengerti kenapa isinya seperti itu.
          -->
          <div class="mt-5">
            <RevisionHistory
              :revisions="detailPurchaseRequest?.revisions || []"
              :open-revision="detailPurchaseRequest?.revision_open || null"
            />
          </div>
        </VCardText>

        <VDivider />

        <VCardActions class="justify-end px-6 py-4">
          <VBtn
            v-if="detailPurchaseRequest && canApprovePurchaseRequest(detailPurchaseRequest)"
            color="success"
            variant="tonal"
            prepend-icon="tabler-circle-check"
            class="text-none"
            :disabled="approveLoading"
            @click="openApprovePurchaseRequest(detailPurchaseRequest)"
          >
            {{ t('purchaseRequest.detail.approveButton') }}
          </VBtn>

          <VBtn
            v-if="detailPurchaseRequest && canApprovePurchaseRequest(detailPurchaseRequest)"
            color="error"
            variant="tonal"
            prepend-icon="mdi-close-circle-outline"
            class="text-none"
            :disabled="rejectLoading"
            @click="openRejectPurchaseRequest(detailPurchaseRequest)"
          >
            {{ t('purchaseRequest.detail.rejectButton') }}
          </VBtn>

          <VBtn
            v-if="detailPurchaseRequest && canApprovePurchaseRequest(detailPurchaseRequest)"
            color="warning"
            variant="tonal"
            prepend-icon="mdi-undo-variant"
            class="text-none"
            :disabled="returnLoading"
            @click="openReturn(detailPurchaseRequest)"
          >
            {{ t('common.revision.menuReturn') }}
          </VBtn>

          <VBtn
            variant="tonal"
            @click="detailDialog = false"
            class="text-none"
          >
            {{ t('purchaseRequest.detail.closeButton') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <VDialog
      v-model="signatureDialog"
      max-width="720"
      persistent
    >
      <VCard class="signature-dialog-card">
        <VCardTitle class="d-flex align-center gap-3 px-6 py-5">
          <VAvatar
            color="primary"
            variant="tonal"
            size="42"
          >
            <VIcon icon="tabler-signature" />
          </VAvatar>

          <div>
            <div class="text-h6 font-weight-bold">
              Registrasi Tanda Tangan Digital
            </div>

            <div class="text-caption text-medium-emphasis">
              Tanda tangan dibutuhkan untuk proses approval.
            </div>
          </div>
        </VCardTitle>

        <VDivider />

        <VCardText class="pa-6">
          <VAlert
            type="info"
            variant="tonal"
            class="mb-5"
          >
            Anda belum memiliki tanda tangan digital.
            Silakan buat tanda tangan terlebih dahulu untuk melanjutkan approval.
          </VAlert>

          <div class="signature-wrapper">
            <div class="d-flex align-center justify-space-between mb-2">
              <span class="text-subtitle-2 font-weight-medium">
                Tanda tangan
              </span>

              <VBtn
                variant="text"
                color="error"
                size="small"
                :disabled="signatureLoading"
                @click="signaturePad?.clear()"
              >
                Clear
              </VBtn>
            </div>

            <canvas
              ref="signatureCanvasRef"
              class="signature-canvas"
            />
          </div>

          <div class="signature-agreement">
            <VCheckbox
              v-model="signatureAgree"
              density="compact"
              hide-details
              :disabled="signatureLoading"
            />

            <span>
              Saya menyetujui penggunaan tanda tangan digital ini sebagai identitas persetujuan saya pada dokumen dan transaksi yang memerlukan proses approval di sistem.
            </span>
          </div>

          <div
            v-if="signatureError"
            class="signature-error"
          >
            {{ signatureError }}
          </div>
        </VCardText>

        <VDivider />

        <VCardActions class="signature-footer">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="signatureLoading"
            @click="signatureDialog = false"
            class="text-none"
          >
            Batal
          </VBtn>

          <VBtn
            color="primary"
            :loading="signatureLoading"
            @click="saveSignatureAndContinue"
            class="text-none"
          >
            Simpan & Lanjutkan
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!--
      DIALOG KEMBALIKAN

      Judulnya bertanya dan menyebut nomornya sekaligus. Yang menekan
      tombol ini sedang memindahkan dokumen orang lain kembali ke
      mejanya, dan nomornya adalah hal pertama yang perlu dipastikan.

      Warnanya bukan merah. Mengembalikan bukan menolak: dokumennya
      masih hidup, dan yang diminta adalah perbaikan.
    -->
    <VDialog
      v-model="returnDialog"
      max-width="520"
    >
      <VCard>
        <VCardTitle class="text-h6 font-weight-bold">
          {{ t('common.revision.dialogTitle', {
            number: returnTarget?.nomor_pr || '-',
          }) }}
        </VCardTitle>

        <VCardText>
          <div class="text-body-2 text-medium-emphasis mb-4">
            {{ t('common.revision.dialogSubtitle') }}
          </div>

          <VTextarea
            v-model="returnReason"
            :label="t('common.revision.reasonLabel')"
            :placeholder="t('common.revision.reasonPlaceholder')"
            rows="3"
            auto-grow
            :error="!!returnError"
            :error-messages="returnError ? [returnError] : []"
          />
        </VCardText>

        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            class="text-none"
            :disabled="returnLoading"
            @click="returnDialog = false"
          >
            {{ t('common.actions.cancel') }}
          </VBtn>

          <VBtn
            color="warning"
            class="text-none"
            :loading="returnLoading"
            @click="returnForRevision"
          >
            {{ t('common.revision.confirmButton') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <VDialog
      v-model="rejectDialog"
      max-width="560"
      persistent
    >
      <VCard>
        <VCardTitle class="d-flex align-center gap-2">
          <VIcon
            icon="mdi-close-circle-outline"
            color="error"
          />

          Reject Purchase Requisition
        </VCardTitle>

        <VDivider />

        <VCardText>
          <p class="text-body-2 mb-4">
            Anda akan menolak Purchase Requisition:

            <strong>
              {{ rejectTarget?.nomor_pr || '-' }}
            </strong>
          </p>

          <VTextarea
            v-model="rejectNotes"
            label="Catatan reject"
            placeholder="Masukkan alasan reject jika diperlukan"
            rows="4"
            auto-grow
            clearable
            :disabled="rejectLoading"
          />

          <div class="text-caption text-medium-emphasis mt-2">
            Catatan bersifat opsional, namun disarankan diisi agar requester mengetahui alasan penolakan.
          </div>
        </VCardText>

        <VDivider />

        <VCardActions>
          <VSpacer />

          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="rejectLoading"
            @click="rejectDialog = false"
          >
            Batal
          </VBtn>

          <VBtn
            color="error"
            :loading="rejectLoading"
            @click="rejectPurchaseRequisition"
          >
            Reject
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <VDialog
      v-model="cancelDialog"
      max-width="560"
      persistent
    >
      <VCard>
        <VCardTitle class="d-flex align-center gap-2">
          <VIcon
            icon="tabler-ban"
            color="error"
          />
          {{ t('purchaseRequest.list.toast.cancelDialogTitle') }}
        </VCardTitle>

        <VDivider />

        <VCardText>
          <p class="text-body-2 mb-4">
            {{ t('purchaseRequest.list.toast.cancelDialogText') }}
            <strong>{{ cancelTarget?.nomor_pr || '-' }}</strong>
          </p>

          <VAlert
            type="warning"
            variant="tonal"
            density="compact"
            class="mb-4"
          >
            {{ t('purchaseRequest.list.toast.cancelIrreversibleWarning') }}
          </VAlert>

          <VTextarea
            v-model="cancelNotes"
            :label="t('purchaseRequest.list.toast.cancelNotesLabel')"
            :placeholder="t('purchaseRequest.list.toast.cancelNotesPlaceholder')"
            rows="4"
            auto-grow
            clearable
            :disabled="cancelLoading"
          />

          <div class="text-caption text-medium-emphasis mt-2">
            {{ t('purchaseRequest.list.toast.cancelNotesHint') }}
          </div>
        </VCardText>

        <VDivider />

        <VCardActions>
          <VSpacer />

          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="cancelLoading"
            @click="cancelDialog = false"
          >
            {{ t('common.actions.cancel') }}
          </VBtn>

          <VBtn
            color="error"
            :loading="cancelLoading"
            @click="cancelPurchaseRequisition"
          >
            {{ t('purchaseRequest.list.toast.cancelMenuLabel') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <VDialog
      v-model="approveDialog"
      max-width="560"
      persistent
    >
      <VCard class="rounded-lg">
        <VCardItem>
          <template #prepend>
            <VAvatar
              color="success"
              variant="tonal"
              rounded
            >
              <VIcon icon="tabler-circle-check" />
            </VAvatar>
          </template>

          <VCardTitle>
            Approve Purchase Requisition?
          </VCardTitle>

          <VCardSubtitle>
            Konfirmasi persetujuan Purchase Requisition
          </VCardSubtitle>
        </VCardItem>

        <VDivider />

        <VCardText class="pt-5">
          <VAlert
            color="success"
            variant="tonal"
            icon="tabler-info-circle"
            class="mb-5"
          >
            Purchase Requisition
            <strong>
              "{{ selectedPr?.nomor_pr || '-' }}"
            </strong>
            akan disetujui.
          </VAlert>

          <VTextarea
            v-model="approveNotes"
            label="Catatan Approval"
            placeholder="Tambahkan catatan bila diperlukan..."
            variant="outlined"
            rows="4"
            auto-grow
            counter="2000"
            maxlength="2000"
            :disabled="approveLoading"
            hint="Catatan bersifat opsional."
            persistent-hint
          />
        </VCardText>

        <VDivider />

        <VCardActions class="px-6 py-4">
          <VSpacer />

          <VBtn
            color="secondary"
            variant="tonal"
            :disabled="approveLoading"
            @click="approveDialog = false"
          >
            Batal
          </VBtn>

          <VBtn
            color="success"
            prepend-icon="tabler-circle-check"
            :loading="approveLoading"
            @click="approvePurchaseRequest"
          >
            Ya, Approve
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <ApprovalHistoryDialog
      v-model="isApprovalHistoryDialogOpen"
      :nomor-pr="selectedPRNomor"
      :approvals="selectedApprovalHistory"
    />

  </section>
</template>

<style lang="scss">
.text-capitalize { text-transform: capitalize; }
.pr-filter-card {
  border-radius: 16px;
}

.pr-filter-grid {
  align-items: center;
}

.approval-filter-box {
  min-height: 40px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding: 10px 14px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 12px;
  background: rgba(var(--v-theme-surface), 0.96);
  transition: all 0.18s ease;
}

.approval-filter-box.is-active {
  border-color: rgba(var(--v-theme-warning), 0.55);
  background: rgba(var(--v-theme-warning), 0.08);
}

.approval-filter-title {
  line-height: 1.2;
}

.approval-filter-subtitle {
  line-height: 1.2;
  white-space: normal;
}

.pr-number-action {
  cursor: pointer;
  max-width: 260px;
}

.pr-number-action:hover span {
  text-decoration: underline;
}

@media (max-width: 959px) {
  .approval-filter-box {
    align-items: flex-start;
  }
}

</style>

<style lang="scss" scoped>

.pr-number-action {
  cursor: pointer;
  padding: 4px 6px;
  margin: -4px -6px;
  border-radius: 10px;
  transition: background-color 0.18s ease;
}

.pr-number-action:hover {
  background-color: rgba(var(--v-theme-primary), 0.06);
}

.po-slide-enter-active {
  transition: all 0.28s ease;
}

.po-slide-enter-from {
  opacity: 0;
  transform: translateY(-8px);
  max-height: 0;
}

.po-slide-enter-to {
  opacity: 1;
  transform: translateY(0);
  max-height: 90px;
}

.related-po-scroll {
  max-height: 260px;
  overflow-y: auto;
  padding-right: 4px;
}

.related-po-scroll::-webkit-scrollbar {
  width: 6px;
}

.related-po-scroll::-webkit-scrollbar-thumb {
  border-radius: 999px;
  background: rgba(var(--v-theme-primary), 0.25);
}

.related-po-item {
  padding: 10px 12px;
  border-radius: 14px;
  background: rgba(var(--v-theme-primary), 0.08);
}

/*
 * Nomor PO dibuat lebih kecil dan ditahan dalam satu baris supaya tidak
 * mendorong chip status ke baris berikutnya.
 *
 * Ellipsis dipakai sebagai pengaman untuk nomor yang sangat panjang -- isi
 * penuhnya tetap dapat dilihat lewat tooltip pada elemennya, sehingga tidak
 * ada bagian nomor yang benar-benar hilang.
 */
.related-po-number {
  font-size: 0.75rem;
  line-height: 1.3;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.related-po-meta {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-top: 4px;
  color: rgba(var(--v-theme-on-surface), 0.62);
  font-size: 12px;
  white-space: nowrap;
}

.related-po-meta span:first-child {
  font-weight: 600;
}

.related-po-meta span:last-child {
  text-align: right;
}

.related-po-amount {
  min-width: 110px;
  font-size: 12px;
  font-weight: 700;
  color: rgba(var(--v-theme-on-surface), 0.78);
}

@media (max-width: 600px) {
  .related-po-amount {
    min-width: auto;
    font-size: 11px;
  }
}

.detail-item-table-wrapper {
  width: 100%;
  overflow-x: auto;
  border-radius: 18px;
}

.detail-item-table {
  width: 100%;
  min-width: 1180px;
  table-layout: fixed;
}

.detail-item-table th,
.detail-item-table td {
  padding: 12px 10px !important;
  vertical-align: top;
}

.detail-item-table th {
  white-space: nowrap;
}

.col-no {
  width: 56px;
}

.col-item {
  width: 220px;
}

.col-note {
  width: 250px;
}

.col-unit {
  width: 90px;
}

.col-qty {
  width: 80px;
}

.col-outstanding {
  width: 120px;
}

.col-money {
  width: 150px;
}

.item-title {
  font-weight: 700;
  white-space: normal;
  word-break: break-word;
  overflow-wrap: anywhere;
  line-height: 1.35;
}

.item-subtitle,
.text-wrap-cell {
  color: rgba(var(--v-theme-on-surface), 0.62);
  font-size: 12px;
  line-height: 1.35;
  white-space: normal;
  word-break: break-word;
  overflow-wrap: anywhere;
}

@media (max-width: 1280px) {
  .detail-item-table {
    min-width: 1080px;
  }

  .col-item,
  .col-note {
    width: 190px;
  }

  .col-money {
    width: 135px;
  }
}

.summary-total-box {
  min-width: 360px;
  border-radius: 18px;
}

.summary-row {
  display: flex;
  justify-content: space-between;
  gap: 24px;
  margin-block: 6px;
  color: rgba(var(--v-theme-on-surface), 0.72);
}

.summary-row strong {
  color: rgba(var(--v-theme-on-surface), 0.85);
}

.summary-row.outstanding {
  font-weight: 700;
}

.summary-row.outstanding strong {
  color: rgb(var(--v-theme-warning));
}

.summary-row.value-difference {
  font-weight: 700;
}

.summary-row.value-difference strong {
  font-weight: 800;
}

.pr-detail-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  background: linear-gradient(135deg, rgba(var(--v-theme-primary), 0.08), rgba(var(--v-theme-primary), 0.02));
}

.pr-info-card {
  border: 1px solid rgba(var(--v-theme-primary), 0.18);
  background: linear-gradient(
    135deg,
    rgba(var(--v-theme-primary), 0.10),
    rgba(var(--v-theme-surface), 1)
  );
  box-shadow: 0 10px 28px rgba(0, 0, 0, 0.06);
}

.pr-detail-card {
  overflow: hidden;
}

.info-box {
  padding: 12px 14px;
  border: 1px solid rgba(var(--v-theme-primary), 0.10);
  border-radius: 14px;
  background: rgba(var(--v-theme-surface), 0.72);
}

.info-label {
  margin-bottom: 4px;
  color: rgba(var(--v-theme-on-surface), 0.58);
  font-size: 12px;
}

.info-value {
  color: rgba(var(--v-theme-on-surface), 0.78);
  font-weight: 700;
}

.total-card {
  border: 1px solid rgba(var(--v-theme-primary), 0.18);
  background: linear-gradient(135deg, rgba(var(--v-theme-primary), 0.12), rgba(var(--v-theme-surface), 1));
}

.detail-item-table-wrapper {
  overflow-x: auto;
  border-radius: 18px;
  background: rgba(var(--v-theme-surface), 1);
}

.detail-item-table {
  border-collapse: separate;
  border-spacing: 0;
}

.detail-item-table th {
  white-space: nowrap;
  background: rgba(var(--v-theme-primary), 0.05);
  color: rgba(var(--v-theme-on-surface), 0.75);
  font-weight: 700;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.08);
}

.detail-item-table td {
  vertical-align: middle;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.06);
}

.detail-item-table tbody tr:last-child td {
  border-bottom: none;
}

.summary-total-box {
  min-width: 320px;
  border-radius: 18px;
  background: linear-gradient(
    135deg,
    rgba(var(--v-theme-primary), 0.10),
    rgba(var(--v-theme-primary), 0.03)
  );
  border: 1px solid rgba(var(--v-theme-primary), 0.08);
  box-shadow: 0 8px 20px rgba(0,0,0,.04);
}

.summary-table {
  width: 100%;
  border-collapse: collapse;
}

.summary-table td {
  padding: 6px 20px;
}

.label-col {
  width: 100%;
}

.currency-col {
  width: 40px;
  text-align: right;
  white-space: nowrap;
  font-weight: 600;
}

.amount-col {
  width: 180px;
  text-align: right;
  white-space: nowrap;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
}

.grand-total-row td {
  padding-top: 14px;
  font-size: 16px;
  font-weight: 700;
}

.divider-row td {
  padding-top: 10px;
  padding-bottom: 10px;
}

.user-pagination-select {
  .v-field__input,
  .v-field__append-inner {
    padding-block-start: 0.3rem;
  }
}


.vendor-recommendation-box {
  padding: 12px;
  border: 1px solid rgba(var(--v-theme-success), 0.18);
  border-radius: 16px;
  background: rgba(var(--v-theme-success), 0.06);
}

.vendor-name {
  white-space: normal;
  word-break: break-word;
  overflow-wrap: anywhere;
  line-height: 1.35;
}

.vendor-payment-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
}

.vendor-payment-item {
  padding: 10px;
  border-radius: 12px;
  background: rgba(var(--v-theme-surface), 0.82);
  border: 1px solid rgba(var(--v-border-color), 0.45);
}

.vendor-payment-label {
  margin-bottom: 3px;
  color: rgba(var(--v-theme-on-surface), 0.58);
  font-size: 11px;
  line-height: 1.25;
}

.vendor-payment-value {
  color: rgba(var(--v-theme-on-surface), 0.86);
  font-size: 13px;
  font-weight: 700;
  line-height: 1.35;
  word-break: break-word;
}

.summary-row.grand-total {
  font-weight: 800;
}

.summary-row.grand-total strong {
  color: rgb(var(--v-theme-primary));
}

@media (max-width: 600px) {
  .vendor-payment-grid {
    grid-template-columns: 1fr;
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

.pr-row-need-approval {
  background: rgba(var(--v-theme-warning), 0.055);

  &:hover {
    background: rgba(var(--v-theme-warning), 0.09);
  }
}

.pr-approval-chip {
  width: fit-content;
}

.signature-dialog-card {
  border-radius: 12px !important;
}

.signature-wrapper {
  padding: 16px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.18);
  border-radius: 12px;
  background: rgba(var(--v-theme-surface), 1);
}

.signature-canvas {
  display: block;
  width: 100%;
  height: 220px;
  border: 1px dashed rgba(var(--v-theme-on-surface), 0.28);
  border-radius: 10px;
  background: #fff;
  cursor: crosshair;
  touch-action: none;
}

.signature-agreement {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  margin-block-start: 18px;
  color: rgba(var(--v-theme-on-surface), 0.7);
  font-size: 13px;
  line-height: 1.5;
}

.signature-error {
  margin-block-start: 12px;
  color: rgb(var(--v-theme-error));
  font-size: 13px;
}

.signature-footer {
  justify-content: flex-end;
  gap: 10px;
  padding: 16px 24px;
}

.approval-simple-box {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: linear-gradient(
    135deg,
    rgba(var(--v-theme-primary), 0.08),
    rgba(var(--v-theme-surface), 0.96)
  );
}

.approval-simple-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
  max-height: 190px;
  overflow-y: auto;
  padding-right: 4px;
}

.approval-simple-item {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 10px;
  border-radius: 14px;
  background: rgba(var(--v-theme-surface), 0.78);
  border: 1px solid rgba(var(--v-border-color), 0.55);
}

.approval-step-circle {
  width: 26px;
  height: 26px;
  min-width: 26px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  background: rgba(var(--v-theme-primary), 0.14);
  color: rgb(var(--v-theme-primary));
  font-size: 12px;
  font-weight: 700;
}

.approval-simple-content {
  min-width: 0;
  flex: 1;
}

.approval-simple-title {
  font-size: 13px;
  color: rgba(var(--v-theme-on-surface), 0.86);
}

.approval-simple-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  margin-top: 6px;
  color: rgba(var(--v-theme-on-surface), 0.62);
  font-size: 12px;
}

.approval-simple-meta span {
  display: inline-flex;
  align-items: center;
  min-width: 0;
}

.approval-simple-notes {
  margin-top: 6px;
  font-size: 12px;
  color: rgba(var(--v-theme-on-surface), 0.68);
  white-space: pre-line;
}

@media (max-width: 960px) {
  .approval-simple-list {
    max-height: none;
  }
}

.pr-filter-card {
  border-radius: 5px;
}

.pr-filter-grid {
  align-items: center;
}

.approval-filter-box {
  min-height: 40px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding: 10px 14px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 12px;
  background: rgba(var(--v-theme-surface), 0.96);
  transition: all 0.18s ease;
}

.approval-filter-box.is-active {
  border-color: rgba(var(--v-theme-warning), 0.55);
  background: rgba(var(--v-theme-warning), 0.08);
}

.approval-filter-title {
  line-height: 1.2;
}

.approval-filter-subtitle {
  line-height: 1.2;
  white-space: normal;
}

.pr-number-action {
  cursor: pointer;
  max-width: 260px;
}

.pr-number-action:hover span {
  text-decoration: underline;
}

@media (max-width: 959px) {
  .approval-filter-box {
    align-items: flex-start;
  }
}

</style>
