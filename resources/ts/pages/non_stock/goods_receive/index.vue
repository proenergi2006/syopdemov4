<script setup lang="ts">
import axios from '@axios'
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import {
  showLoadingAlert,
  showSuccessToast,
  showWarningToast,
  showErrorToast,
  closeAlert,
  showConfirmAlert,
} from '@/utils/alert'
import { formatDate, formatStatusPKP, formatAuditDateTime, toTitleCase, formatDecimalQty } from '@/utils/textFormatter'
import { getApiErrorMessage } from '@/utils/apiHelper'
import { useDeleteConfirm } from '@core/composable/useDeleteConfirm'
import { nextTick } from 'vue'
import {
  defaultModuleAbilities,
  normalizeModuleAbilities,
  type ModuleAbilities,
} from '@/types/abilities'
import { usePolling } from '@core/composable/usePolling'
import { useRefreshStamp } from '@core/composable/useRefreshStamp'
import type { OpsiMuat } from '@core/composable/useRefreshStamp'
import { usePermissionStore } from '@/stores/permission'

interface AxiosErrorShape {
  response?: {
    status?: number
    data?: {
      message?: string
      errors?: Record<string, string[]>
    }
  }
}

interface GoodsReturnHistoryItemDetail {
  id: number | string
  public_id?: string

  nama_item?: string | null
  unit_id?: number | null
  unit_name?: string | null
  unit?: string | null

  qty_received?: number
  qty_returned_before?: number
  qty_return?: number
  qty_returned_after?: number
  qty_returnable_after?: number

  reason_id?: number | null
  reason_code?: string | null
  reason_name?: string | null
  reason_description?: string | null
  reason_notes?: string | null
}

interface GoodsReturnHistoryAttachment {
  id: number | string
  public_id?: string

  file_name?: string | null
  file_original_name?: string | null
  file_url?: string | null
  file_mime_type?: string | null
  file_size?: number | string | null
  created_at?: string | null
}

interface GoodsReturnHistoryRow {
  id: number | string
  public_id: string

  nomor_return?: string | null
  tanggal_return?: string | null
  status?: string | null
  notes?: string | null

  total_item?: number
  total_qty_return?: number
  is_effective?: boolean

  items?: GoodsReturnHistoryItemDetail[]
  attachments?: GoodsReturnHistoryAttachment[]

  created_by_id?: number | null
  created_by?: string | null
  created_at?: string | null

  posted_by_id?: number | null
  posted_by?: string | null
  posted_at?: string | null

  cancelled_by_id?: number | null
  cancelled_by?: string | null
  cancelled_at?: string | null
  cancel_notes?: string | null
}

interface GoodsReturnHistorySummary {
  total_return: number
  draft_count: number
  posted_count: number
  cancelled_count: number
  total_effective_qty_return: number
}

interface GoodsReturnHistoryGoodsReceive {
  id?: number | string
  public_id?: string

  nomor_gr?: string | null
  tanggal_gr?: string | null
  status?: string | null

  purchase_order_id?: number | string | null
  nomor_po?: string | null
  status_receive?: string | null

  vendor?: string | null
  cabang?: string | null
  department?: string | null
}

interface GoodsReturnHistoryData {
  goods_receive: GoodsReturnHistoryGoodsReceive | null
  summary: GoodsReturnHistorySummary
  history: GoodsReturnHistoryRow[]
}

const permissionStore = usePermissionStore()

const canView = computed(() => {
  return permissionStore.can('goods_receive.view')
})

const canCreate = computed(() => {
  return permissionStore.can('goods_receive.create')
})

const canUpdate = computed(() => {
  return permissionStore.can('goods_receive.update')
})

const canDelete = computed(() => {
  return permissionStore.can('goods_receive.delete')
})

const canViewReturnHistory = computed(() => {
  return permissionStore.can(
    'goods_return.view',
  )
})

const isCheckingPermission = ref(true)

const route = useRoute()
const router = useRouter()
const { t } = useI18n()

const loading = ref(false)
const loadError = ref(false)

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

const rows = ref<any[]>([])
const totalData = ref(0)
const currentPage = ref(1)
const rowPerPage = ref(10)

const searchQuery = ref('')
const selectedStatus = ref<string | null>(null)
const tanggalMulai = ref<string | null>(null)
const tanggalSelesai = ref<string | null>(null)

const abilities = ref<ModuleAbilities>(
  defaultModuleAbilities(),
)

const detailDialog = ref(false)
const selectedGr = ref<any>(null)

const detailGrItemPage = ref(1)
const detailGrItemPerPage = ref<number | 'ALL'>(5)

const detailGrItemPerPageItems = [
{ title: '5', value: 5 },
{ title: '10', value: 10 },
{ title: '20', value: 20 },
{ title: '50', value: 50 },
{ title: 'All', value: 'ALL' },
]

/*
|--------------------------------------------------------------------------
| Cancel Goods Receive
|--------------------------------------------------------------------------
*/
const cancelDialog = ref(false)
const cancelTarget = ref<any>(null)
const cancelNotes = ref('')
const cancelLoading = ref(false)

/*
|--------------------------------------------------------------------------
| History Goods Return
|--------------------------------------------------------------------------
*/
const returnHistoryDialog = ref(false)
const returnHistoryLoading = ref(false)
const returnHistoryError = ref('')

const openedReturnPanels = ref<number[]>([])

const returnHistoryData = ref<GoodsReturnHistoryData>({
  goods_receive: null,

  summary: {
    total_return: 0,
    draft_count: 0,
    posted_count: 0,
    cancelled_count: 0,
    total_effective_qty_return: 0,
  },

  history: [],
})

/*
|--------------------------------------------------------------------------
| History Goods Return computed
|--------------------------------------------------------------------------
| Harus berada di level utama script setup, bukan di dalam function.
|--------------------------------------------------------------------------
*/
const returnHistories = computed<GoodsReturnHistoryRow[]>(() => {
  return returnHistoryData.value.history ?? []
})

const returnHistorySummary = computed<GoodsReturnHistorySummary>(() => {
  return returnHistoryData.value.summary
})

const getReturnStatusColor = (
  status?: string | null,
): string => {
  const normalizedStatus = String(
    status || '',
  )
    .trim()
    .toUpperCase()

  if (normalizedStatus === 'POSTED')
    return 'success'

  if (normalizedStatus === 'DRAFT')
    return 'warning'

  if (normalizedStatus === 'CANCELLED')
    return 'error'

  return 'secondary'
}

const statusItems = [
  { title: 'Semua', value: '' },
  { title: 'Draft', value: 'Draft' },
  { title: 'Posted', value: 'Posted' },
]

const totalPage = computed(() => {
  return Math.ceil(totalData.value / rowPerPage.value) || 1
})

const paginationData = computed(() => {
  const firstIndex = rows.value.length ? ((currentPage.value - 1) * rowPerPage.value) + 1 : 0
  const lastIndex = Math.min(currentPage.value * rowPerPage.value, totalData.value)

  return `${firstIndex}-${lastIndex} of ${totalData.value}`
})

const detailGrItems = computed(() => {
  return selectedGr.value?.items ?? []
})

const detailGrItemTotalPage = computed(() => {
  if (detailGrItemPerPage.value === 'ALL') return 1

  return Math.ceil(detailGrItems.value.length / Number(detailGrItemPerPage.value)) || 1
})

const paginatedDetailGrItems = computed(() => {
  if (detailGrItemPerPage.value === 'ALL') return detailGrItems.value

  const start = (Number(detailGrItemPage.value) - 1) * Number(detailGrItemPerPage.value)
  const end = start + Number(detailGrItemPerPage.value)

  return detailGrItems.value.slice(start, end)
})

const getStatusColor = (status?: string | null): string => {
  switch (String(status || '').toUpperCase()) {
    case 'POSTED':
      return 'success'
    case 'DRAFT':
      return 'warning'
    default:
      return 'secondary'
  }
}

const { openDeleteConfirm } = useDeleteConfirm()

const datePickerKey = ref(0)
const isResettingDateFilter = ref(false)

const resetDatePickerValue = async (field: 'mulai' | 'selesai') => {
  isResettingDateFilter.value = true

  if (field === 'mulai') {
    tanggalMulai.value = null
  } else {
    tanggalSelesai.value = null
  }

  // Force re-render AppDateTimePicker supaya display value ikut kosong
  datePickerKey.value += 1

  await nextTick()

  setTimeout(() => {
    isResettingDateFilter.value = false
  }, 150)
}

const validateTanggalFilter = async (changedField: 'mulai' | 'selesai') => {
  if (isResettingDateFilter.value) return
  if (!tanggalMulai.value || !tanggalSelesai.value) return

  const startDate = new Date(tanggalMulai.value)
  const endDate = new Date(tanggalSelesai.value)

  if (Number.isNaN(startDate.getTime()) || Number.isNaN(endDate.getTime())) return

  if (changedField === 'mulai' && startDate > endDate) {
    await resetDatePickerValue('mulai')

    showErrorToast({
        title: t('goodsReceive.list.toast.invalidDateRangeTitle'),
        text: t('goodsReceive.list.toast.invalidStartDateText'),
    })

    return
  }

  if (changedField === 'selesai' && endDate < startDate) {
    await resetDatePickerValue('selesai')

    showErrorToast({
        title: t('goodsReceive.list.toast.invalidDateRangeTitle'),
        text: t('goodsReceive.list.toast.invalidEndDateText'),
    })
  }
}

const openDelete = async (row: any): Promise<void> => {
  if (String(row.status || '').toUpperCase() !== 'DRAFT') {
    showErrorToast({
      title: t('goodsReceive.list.toast.deleteNotAllowedTitle'),
      text: t('goodsReceive.list.toast.deleteNotAllowedText'),
    })

    return
  }

  const confirm = await showConfirmAlert({
    icon: 'question',
    title: t('goodsReceive.list.toast.deleteConfirmTitle'),
    html: t('goodsReceive.list.toast.deleteConfirmHtml', { nomor: row.nomor_gr }),
    confirmButtonText: t('goodsReceive.list.toast.deleteConfirmButton'),
    cancelButtonText: t('common.actions.cancel'),
  })

  if (!confirm.isConfirmed) return

  try {
    showLoadingAlert(t('goodsReceive.list.toast.deleteLoading'), t('common.alert.pleaseWait'))

    const response = await axios.delete(
      `/transaction/goods-receive/${encodeURIComponent(row.public_id)}`,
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
        text: t('goodsReceive.list.toast.deleteSuccessFallback', { nomor: row.nomor_gr }),
      })

      await fetchGoodsReceives({ diam: true })

      return
    }

    showErrorToast({
      title: t('common.alert.error'),
      text: response.data?.message || t('goodsReceive.list.toast.deleteFailedFallback'),
    })
  } catch (error: any) {
    closeAlert()

    showErrorToast({
      title: t('common.alert.error'),
      text: error.response?.data?.message || t('goodsReceive.list.toast.deleteFailedFallback'),
    })
  }
}

const formatFileSize = (size: number | string | null | undefined): string => {
  const bytes = Number(size || 0)

  if (!bytes) return '-'

  const kb = bytes / 1024

  if (kb < 1024) return `${kb.toFixed(2)} KB`

  return `${(kb / 1024).toFixed(2)} MB`
}

const openDetail = async (publicId: string): Promise<void> => {
  if (!publicId) {
    showErrorToast({
      title: t('common.alert.error'),
      text: t('goodsReceive.list.toast.detailNotFound'),
    })

    return
  }

  try {
    detailGrItemPage.value = 1
    detailGrItemPerPage.value = 5

    showLoadingAlert(t('goodsReceive.list.toast.detailLoadingTitle'), t('common.alert.pleaseWait'))

    const response = await axios.get(
      `/transaction/goods-receive/${encodeURIComponent(publicId)}`,
      {
        headers: { Accept: 'application/json' },
      },
    )

    selectedGr.value = response.data?.data ?? null

    closeAlert()

    await nextTick()

    detailDialog.value = true
  } catch (error) {
    closeAlert()

    const err = error as AxiosErrorShape

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(err, t('goodsReceive.list.toast.detailLoadFailed')),
    })
  }
}

const closeDetail = (): void => {
  detailDialog.value = false
  selectedGr.value = null
}

const openReturnHistory = async (
  goodsReceive: any,
): Promise<void> => {
  if (!goodsReceive?.public_id) {
    showErrorToast({
      title: t('common.alert.error'),
      text: t('goodsReceive.list.toast.returnHistoryNotFound'),
    })

    return
  }

  if (!canViewReturnHistory.value) {
    await router.push('/forbidden')

    return
  }

  returnHistoryLoading.value = true
  returnHistoryError.value = ''
  openedReturnPanels.value = []

  returnHistoryData.value = {
    goods_receive: null,

    summary: {
      total_return: 0,
      draft_count: 0,
      posted_count: 0,
      cancelled_count: 0,
      total_effective_qty_return: 0,
    },

    history: [],
  }

  try {
    showLoadingAlert(
      t('goodsReceive.list.toast.returnHistoryLoadingTitle'),
      t('common.alert.pleaseWait'),
    )

    const response = await axios.get(
      `/transaction/goods-receive/${encodeURIComponent(goodsReceive.public_id)}/return-history`,
      {
        headers: {
          Accept: 'application/json',
        },
      },
    )

    const responseData = response.data?.data

    if (!responseData) {
      throw new Error(
        t('goodsReceive.list.toast.returnHistoryDataNotFound'),
      )
    }

    returnHistoryData.value = {
      goods_receive:
        responseData.goods_receive
        ?? null,

      summary: {
        total_return:
          Number(
            responseData.summary?.total_return
            ?? 0,
          ),

        draft_count:
          Number(
            responseData.summary?.draft_count
            ?? 0,
          ),

        posted_count:
          Number(
            responseData.summary?.posted_count
            ?? 0,
          ),

        cancelled_count:
          Number(
            responseData.summary?.cancelled_count
            ?? 0,
          ),

        total_effective_qty_return:
          Number(
            responseData.summary
              ?.total_effective_qty_return
            ?? 0,
          ),
      },

      history:
        Array.isArray(responseData.history)
          ? responseData.history
          : [],
    }

    if (returnHistoryData.value.history.length) {
      openedReturnPanels.value = [0]
    }

    closeAlert()

    await nextTick()

    returnHistoryDialog.value = true
  }
  catch (error: unknown) {
    closeAlert()

    const err = error as AxiosErrorShape

    returnHistoryError.value = getApiErrorMessage(
      err,
      t('goodsReceive.list.toast.returnHistoryLoadFailed'),
    )

    showErrorToast({
      title: t('common.alert.error'),
      text: returnHistoryError.value,
    })
  }
  finally {
    returnHistoryLoading.value = false
  }
}

const closeReturnHistory = (): void => {
  returnHistoryDialog.value = false
  returnHistoryError.value = ''
  openedReturnPanels.value = []

  returnHistoryData.value = {
    goods_receive: null,

    summary: {
      total_return: 0,
      draft_count: 0,
      posted_count: 0,
      cancelled_count: 0,
      total_effective_qty_return: 0,
    },

    history: [],
  }
}

const statusGRColor = (status?: string): string => {
  const value = String(status || '').toUpperCase()

  if (value === 'POSTED') return 'success'
  if (value === 'DRAFT') return 'warning'

  return 'secondary'
}

const totalQtyReceiveDetail = computed(() => {
  const rows = selectedGr.value?.items ?? []

  return rows.reduce((sum: number, item: any) => {
    return sum + Number(item.qty_receive || 0)
  }, 0)
})

const fetchGoodsReceives = async (opsi: OpsiMuat = {}): Promise<void> => {
  const diam = opsi.diam === true

  if (!diam)
    loading.value = true

  loadError.value = false

  try {
    const response = await axios.get('/transaction/goods-receive', {
      headers: { Accept: 'application/json' },
      params: {
        search: searchQuery.value || undefined,
        status: selectedStatus.value || undefined,
        tanggal_mulai: tanggalMulai.value || undefined,
        tanggal_selesai: tanggalSelesai.value || undefined,
        page: currentPage.value,
        per_page: rowPerPage.value,
      },
    })

    rows.value = response.data?.data || []
    totalData.value = Number(response.data?.total || 0)
    currentPage.value = Number(response.data?.current_page || 1)
    rowPerPage.value = Number(response.data?.per_page || 10)

    abilities.value = normalizeModuleAbilities(
      response.data?.abilities,
    )

    /* Jawaban server sudah masuk -- barulah jamnya boleh maju. */
    tandaiBerhasil()
  } catch (error) {
    loadError.value = true

    const err = error as AxiosErrorShape

    /*
    | Senyap hanya berlaku untuk pengumumannya, bukan untuk kegagalannya:
    | kegagalan pertama dalam satu rentetan tetap diberitahukan, sisanya
    | ditahan supaya tab yang ditinggal berjam-jam tidak menumpuk toast.
    */
    if (tandaiGagal(diam)) {
      showErrorToast({
        title: t('common.alert.error'),
        text: getApiErrorMessage(err, t('goodsReceive.list.toast.loadFailed')),
      })
    }

    /*
    | Penyegaran senyap TIDAK mengosongkan tabel: data yang masih terbaca
    | lebih berguna daripada tabel yang mendadak kosong, dan basinya sudah
    | ditandai jam penyegaran di kepala tabel.
    */
    if (!diam) {
      rows.value = []
      totalData.value = 0
    }
  } finally {
    if (!diam)
      loading.value = false
  }
}

const resetFilters = async (): Promise<void> => {
  searchQuery.value = ''
  selectedStatus.value = null
  tanggalMulai.value = null
  tanggalSelesai.value = null
  currentPage.value = 1

  await fetchGoodsReceives()
}

const goToCreate = (): void => {
  router.push('/non_stock/goods_receive/create')
}

const goToEdit = (publicId: string): void => {
  router.push(`/non_stock/goods_receive/edit?id=${publicId}`)
}

const postGoodsReceive = async (gr: any): Promise<void> => {
  if (!gr?.public_id) {
    showErrorToast({
      title: t('common.alert.error'),
      text: t('goodsReceive.list.toast.postNotFound'),
    })

    return
  }

  if (String(gr.status || '').toUpperCase() !== 'DRAFT') {
    showErrorToast({
      title: t('goodsReceive.list.toast.postNotAllowedTitle'),
      text: t('goodsReceive.list.toast.postNotAllowedText'),
    })

    return
  }

  const confirm = await showConfirmAlert({
    title: t('goodsReceive.list.toast.postConfirmTitle'),
    text: t('goodsReceive.list.toast.postConfirmText', { nomor: gr.nomor_gr }),
    confirmButtonText: t('goodsReceive.list.toast.postConfirmButton'),
    cancelButtonText: t('common.actions.cancel'),
    icon: 'question',
  })

  if (!confirm.isConfirmed) return

  try {
    showLoadingAlert(t('goodsReceive.list.toast.postLoading'), t('common.alert.pleaseWait'))

    await axios.patch(
      `/transaction/goods-receive/${encodeURIComponent(gr.public_id)}/post`,
      {},
      {
        headers: { Accept: 'application/json' },
      },
    )

    closeAlert()

    showSuccessToast({
      title: t('common.alert.success'),
      text: t('goodsReceive.list.toast.postSuccessFallback', { nomor: gr.nomor_gr }),
    })

    await fetchGoodsReceives({ diam: true })
  } catch (error: unknown) {
    closeAlert()

    const err = error as AxiosErrorShape

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(err, t('goodsReceive.list.toast.postFailed')),
    })
  }
}

const openCancelGR = (gr: any): void => {
  cancelTarget.value = gr
  cancelNotes.value = ''
  cancelDialog.value = true
}

const cancelGoodsReceive = async (): Promise<void> => {
  if (!cancelTarget.value || cancelLoading.value) return

  if (!cancelNotes.value.trim()) {
    showErrorToast({
      title: t('common.alert.error'),
      text: t('goodsReceive.list.toast.cancelNotesRequired'),
    })

    return
  }

  const target = { ...cancelTarget.value }
  const notes = cancelNotes.value.trim()

  // tutup modal notes dulu supaya SweetAlert tidak ketutup
  cancelDialog.value = false

  await nextTick()

  const confirm = await showConfirmAlert({
    title: t('goodsReceive.list.toast.cancelConfirmTitle'),
    text: t('goodsReceive.list.toast.cancelConfirmText', { nomor: target.nomor_gr }),
    confirmButtonText: t('goodsReceive.list.toast.cancelConfirmButton'),
    cancelButtonText: t('common.actions.cancel'),
    icon: 'warning',
  })

  if (!confirm.isConfirmed) {
    // kalau batal, buka lagi modal notes agar catatan tidak hilang
    cancelDialog.value = true
    return
  }

  cancelLoading.value = true

  try {
    showLoadingAlert(t('goodsReceive.list.toast.cancelLoading'), t('common.alert.pleaseWait'))

    const response = await axios.patch(`/transaction/goods-receive/${encodeURIComponent(target.public_id)}/cancel`, {
      cancel_notes: notes,
    }, {
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
      },
    })

    closeAlert()

    cancelNotes.value = ''
    cancelTarget.value = null

    showSuccessToast({
      title: t('common.alert.success'),
      text: response.data?.message || t('goodsReceive.list.toast.cancelSuccessFallback', { nomor: target.nomor_gr }),
    })

    await fetchGoodsReceives({ diam: true })
  } catch (error: unknown) {
    closeAlert()

    // kalau gagal, modal notes dibuka lagi supaya user bisa koreksi/ulang
    cancelDialog.value = true

    const err = error as AxiosErrorShape

    showErrorToast({
      title: t('common.alert.error'),
      text: getApiErrorMessage(err, t('goodsReceive.list.toast.cancelFailed')),
    })
  } finally {
    cancelLoading.value = false
  }
}

/*
| Penyegaran berkala, senyap.
|
| Pemuatan pertama sudah dikerjakan onMounted, dan di sana ia bersyarat --
| pembaca tanpa izin lihat tidak meminta apa-apa. Dibiarkan segera di sini,
| permintaannya berangkat dua kali setiap halaman dibuka.
*/
usePolling(() => fetchGoodsReceives({ diam: true }), {
  interval: 30000,
  immediate: false,
})

watch([searchQuery, selectedStatus, tanggalMulai, tanggalSelesai], async () => {
  currentPage.value = 1
  await fetchGoodsReceives()
})

watch(currentPage, async () => {
  await fetchGoodsReceives()
})

watch(rowPerPage, async () => {
  currentPage.value = 1
  await fetchGoodsReceives()
})

onMounted(async () => {
  await permissionStore.loadPermissions()

  if (!canView.value) {
    await router.replace('/forbidden')
    return
  }

  isCheckingPermission.value = false

  fetchGoodsReceives()

  const success = route.query.success

  if (success) {
    await router.replace({
      path: '/non_stock/goods_receive',
      query: {},
    })

    setTimeout(() => {
      if (success === 'created') {
        showSuccessToast({
          title: t('common.alert.success'),
          text: t('goodsReceive.list.toast.createdSuccess'),
        })
      }

      if (success === 'updated') {
        showSuccessToast({
          title: t('common.alert.success'),
          text: t('goodsReceive.list.toast.updatedSuccess'),
        })
      }
    }, 300)
  }
})
</script>

<template>
  <section>
    <!-- Filters -->
    <VCard class="mb-6 filter-card">
      <VCardText class="pa-5">
        <div class="d-flex align-center justify-space-between flex-wrap gap-3 mb-4">
          <div class="d-flex align-center gap-3">
            <VAvatar
              color="primary"
              variant="tonal"
              size="38"
            >
              <VIcon
                icon="tabler-filter"
                size="20"
              />
            </VAvatar>

            <div>
              <div class="text-subtitle-1 font-weight-bold">
                {{ t('goodsReceive.list.filtersTitle') }}
              </div>
              <div class="text-caption text-medium-emphasis">
                {{ t('goodsReceive.list.filtersSubtitle') }}
              </div>
            </div>
          </div>

          <VBtn
            color="secondary"
            variant="tonal"
            prepend-icon="tabler-refresh"
            @click="resetFilters"
            class="text-none"
          >
            {{ t('goodsReceive.list.filters.resetButton') }}
          </VBtn>
        </div>

        <VRow class="align-center">
          <VCol
            cols="12"
            md="3"
          >
            <VTextField
              v-model="searchQuery"
              :label="t('goodsReceive.list.filters.searchLabel')"
              :placeholder="t('goodsReceive.list.filters.searchPlaceholder')"
              density="compact"
              clearable
              hide-details="auto"
              prepend-inner-icon="tabler-search"
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="3"
          >
            <AppDateTimePicker
              :key="`tanggal-mulai-${datePickerKey}`"
              v-model="tanggalMulai"
              :label="t('goodsReceive.list.filters.startDate')"
              density="compact"
              clearable
              hide-details="auto"
              :config="{ dateFormat: 'Y-m-d', position: 'below' }"
              @update:model-value="validateTanggalFilter('mulai')"
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="3"
          >
            <AppDateTimePicker
              :key="`tanggal-selesai-${datePickerKey}`"
              v-model="tanggalSelesai"
              :label="t('goodsReceive.list.filters.endDate')"
              density="compact"
              clearable
              hide-details="auto"
              :config="{ dateFormat: 'Y-m-d', position: 'below' }"
              @update:model-value="validateTanggalFilter('selesai')"
            />
          </VCol>

          <VCol
            cols="12"
            md="3"
          >
            <VSelect
              v-model="selectedStatus"
              :label="t('goodsReceive.list.filters.statusLabel')"
              :items="statusItems"
              item-title="title"
              item-value="value"
              density="compact"
              hide-details="auto"
              clearable
            />
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- Table -->
    <VCard>
      <VCardText class="d-flex flex-wrap gap-4 align-center">
        <VBtn
          v-if="canCreate"
          color="primary"
          prepend-icon="tabler-plus"
          @click="goToCreate"
          class="text-none"
        >
        {{ t('goodsReceive.list.createButton') }}
        </VBtn>

        <VSpacer />

        <ListRefreshStamp
          :at="disegarkanPada"
          :time="jamSegar"
          :failures="gagalBeruntun"
        />

        <div class="d-flex align-center gap-2">
          <VChip
            v-if="loading"
            size="small"
            variant="tonal"
          >
            {{ t('goodsReceive.list.toast.loadingText') }}
          </VChip>

          <VBtn
            v-else-if="loadError"
            size="small"
            color="error"
            variant="tonal"
            prepend-icon="tabler-refresh"
            @click="fetchGoodsReceives"
          >
            {{ t('goodsReceive.list.toast.reloadData') }}
          </VBtn>
        </div>
      </VCardText>

      <VDivider />

      <VTable class="text-no-wrap">
        <thead>
          <tr>
            <th
              scope="col"
              class="text-center"
            >
              {{ t('goodsReceive.list.table.no') }}
            </th>
            <th
              scope="col"
              class="text-start gr-number-header"
            >
              {{ t('goodsReceive.list.table.nomorGr') }}
            </th>
            <th
              scope="col"
              class="text-center"
            >
              {{ t('goodsReceive.list.table.tanggal') }}
            </th>
            <th
              scope="col"
              class="text-center"
            >
              {{ t('goodsReceive.list.table.nomorPo') }}
            </th>
            <th
              scope="col"
              class="text-center"
            >
              {{ t('goodsReceive.list.table.vendor') }}
            </th>
            <th
              scope="col"
              class="text-center"
            >
              {{ t('goodsReceive.list.table.status') }}
            </th>
            <th
              scope="col"
              class="text-center"
            >
              {{ t('goodsReceive.list.table.return') }}
            </th>
            <th
              scope="col"
              class="text-center"
              style="width: 5rem;"
            >
              {{ t('goodsReceive.list.table.actions') }}
            </th>
          </tr>
        </thead>

        <tbody>
          <tr
            v-for="(v, index) in rows"
            :key="v.id"
          >
            <td class="text-medium-emphasis text-center">
              {{ ((currentPage - 1) * rowPerPage) + Number(index) + 1 }}
            </td>

            <td class="gr-number-cell">
              <VMenu>
                <template #activator="{ props }">
                  <VBtn
                    v-bind="props"
                    color="primary"
                    variant="text"
                    density="comfortable"
                    class="gr-number-btn text-none px-1"
                  >
                    <span class="font-weight-medium">
                      {{ v.nomor_gr || '-' }}
                    </span>

                    <VIcon
                      icon="tabler-chevron-down"
                      size="16"
                      class="ms-1"
                    />
                  </VBtn>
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
                        Lihat Detail
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="
                        canViewReturnHistory
                        && Number(v.goods_return_count || 0) > 0
                      "
                      href="javascript:void(0)"
                      @click="openReturnHistory(v)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-history"
                          :size="20"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle>
                        History Return
                      </VListItemTitle>

                      <VListItemSubtitle>
                        {{ Number(v.goods_return_count || 0) }}
                        dokumen return
                      </VListItemSubtitle>
                    </VListItem>

                    <VListItem
                      v-if="String(v.status).toUpperCase() === 'DRAFT' && canUpdate"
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
                        Edit
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="String(v.status || '').toUpperCase() === 'DRAFT' && canDelete"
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
                        Hapus
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="String(v.status).toUpperCase() === 'DRAFT'"
                      href="javascript:void(0)"
                      @click="postGoodsReceive(v)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-circle-check"
                          :size="20"
                          color="success"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle class="text-success">
                        Post GR
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="String(v.status).toUpperCase() === 'POSTED' && permissionStore.can('goods_receive.cancel')"
                      href="javascript:void(0)"
                      @click="openCancelGR(v)"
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
                        {{ t('goodsReceive.list.toast.cancelMenuLabel') }}
                      </VListItemTitle>
                    </VListItem>
                  </VList>
              </VMenu>
            </td>

            <td class="text-medium-emphasis text-center">
              {{ formatDate(v.tanggal_gr) }}
            </td>

            <td class="text-medium-emphasis text-center">
              {{ v.nomor_po || v.purchase_order?.nomor_po || '-' }}
            </td>

            <td class="text-medium-emphasis text-center">
              {{ v.vendor || v.vendor_name || v.vendor?.nama_vendor || '-' }}
            </td>

            <td class="text-center">
              <VChip
                :color="getStatusColor(v.status)"
                size="small"
                class="text-capitalize"
              >
                {{ toTitleCase(v.status) }}
              </VChip>
            </td>

            <td class="text-center">
              <template v-if="Number(v.goods_return_count || 0) > 0">
                <VChip
                  color="primary"
                  variant="tonal"
                  size="small"
                  prepend-icon="tabler-history"
                  class="cursor-pointer"
                  @click="openReturnHistory(v)"
                >
                  {{ Number(v.goods_return_count || 0) }}
                  Return
                </VChip>

                <div class="d-flex justify-center flex-wrap gap-1 mt-1">
                  <VChip
                    v-if="Number(v.goods_return_posted_count || 0) > 0"
                    color="success"
                    variant="tonal"
                    size="x-small"
                  >
                    Posted:
                    {{ Number(v.goods_return_posted_count || 0) }}
                  </VChip>

                  <VChip
                    v-if="Number(v.goods_return_cancelled_count || 0) > 0"
                    color="error"
                    variant="tonal"
                    size="x-small"
                  >
                    Cancelled:
                    {{ Number(v.goods_return_cancelled_count || 0) }}
                  </VChip>

                  <VChip
                    v-if="Number(v.goods_return_draft_count || 0) > 0"
                    color="warning"
                    variant="tonal"
                    size="x-small"
                  >
                    Draft:
                    {{ Number(v.goods_return_draft_count || 0) }}
                  </VChip>
                </div>
              </template>

              <span
                v-else
                class="text-medium-emphasis"
              >
                -
              </span>
            </td>

            <td
              class="text-center"
              style="width: 5rem;"
            >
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

                <VMenu activator="parent">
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
                        Lihat Detail
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="
                        canViewReturnHistory
                        && Number(v.goods_return_count || 0) > 0
                      "
                      href="javascript:void(0)"
                      @click="openReturnHistory(v)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-history"
                          :size="20"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle>
                        History Return
                      </VListItemTitle>

                      <VListItemSubtitle>
                        {{ Number(v.goods_return_count || 0) }}
                        dokumen return
                      </VListItemSubtitle>
                    </VListItem>

                    <VListItem
                      v-if="String(v.status).toUpperCase() === 'DRAFT' && canUpdate"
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
                        Edit
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="String(v.status || '').toUpperCase() === 'DRAFT' && canDelete"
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
                        Hapus
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="String(v.status).toUpperCase() === 'DRAFT'"
                      href="javascript:void(0)"
                      @click="postGoodsReceive(v)"
                    >
                      <template #prepend>
                        <VIcon
                          icon="tabler-circle-check"
                          :size="20"
                          color="success"
                          class="me-3"
                        />
                      </template>

                      <VListItemTitle class="text-success">
                        Post GR
                      </VListItemTitle>
                    </VListItem>

                    <VListItem
                      v-if="String(v.status).toUpperCase() === 'POSTED' && permissionStore.can('goods_receive.cancel')"
                      href="javascript:void(0)"
                      @click="openCancelGR(v)"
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
                        {{ t('goodsReceive.list.toast.cancelMenuLabel') }}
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
            <td
              colspan="8"
              class="text-center"
            >
              No data available
            </td>
          </tr>
        </tfoot>
      </VTable>

      <VDivider />

      <VCardText class="d-flex align-center flex-wrap justify-end gap-4 pa-2">
        <div
          class="d-flex align-center me-3"
          style="width: 220px;"
        >
          <span class="text-no-wrap me-3">Rows per page:</span>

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
      v-model="detailDialog"
      max-width="1100"
      persistent
      scrollable
    >
      <VCard
        v-if="selectedGr"
        class="rounded-lg overflow-hidden"
      >
        <VCardText class="pa-0">
          <div class="pa-6 bg-primary text-white">
            <div class="d-flex flex-wrap align-start justify-space-between gap-4">
              <div>
                <div class="text-caption text-uppercase mb-1 opacity-80">
                  Goods Receipt Detail
                </div>

                <h2 class="text-h5 font-weight-bold mb-2">
                  {{ selectedGr.nomor_gr || '-' }}
                </h2>

                <div class="d-flex flex-wrap gap-2">
                  <VChip
                    :color="statusGRColor(selectedGr.status)"
                    variant="flat"
                    size="small"
                  >
                    {{ toTitleCase(selectedGr.status) || '-' }}
                  </VChip>
                </div>
              </div>

              <VBtn
                icon
                variant="text"
                color="white"
                @click="closeDetail"
              >
                <VIcon icon="tabler-x" />
              </VBtn>
            </div>
          </div>

          <div class="pa-6">
            <VRow>
              <VCol cols="12" md="4">
                <VCard variant="tonal" color="primary" class="h-100">
                  <VCardText>
                    <div class="text-caption text-medium-emphasis mb-1">
                      Purchase Order
                    </div>
                    <div class="text-h6 font-weight-bold">
                      {{ selectedGr.nomor_po ?? '-' }}
                    </div>
                    <div class="text-body-2 mt-1">
                      {{ formatDate(selectedGr.tanggal_po) ?? '-' }}
                    </div>
                  </VCardText>
                </VCard>
              </VCol>

              <VCol cols="12" md="4">
                <VCard variant="tonal" color="success" class="h-100">
                  <VCardText>
                    <div class="text-caption text-medium-emphasis mb-1">
                      Vendor
                    </div>
                    <div class="text-h6 font-weight-bold">
                      {{ selectedGr.vendor ?? '-' }}
                    </div>
                    <div class="text-body-2 mt-1">
                      {{ formatStatusPKP(selectedGr.status_pkp) ?? '-' }}
                    </div>
                  </VCardText>
                </VCard>
              </VCol>

              <VCol cols="12" md="4">
                <VCard variant="tonal" color="info" class="h-100">
                  <VCardText>
                    <div class="text-caption text-medium-emphasis mb-1">
                      Total Qty Receive
                    </div>
                    <div class="text-h6 font-weight-bold">
                      {{ formatDecimalQty(totalQtyReceiveDetail) }}
                    </div>
                  </VCardText>
                </VCard>
              </VCol>
            </VRow>

            <VRow class="mt-2">
              <VCol cols="12" md="4">
                <div class="text-caption text-medium-emphasis">
                  Tanggal GR
                </div>
                <div class="font-weight-medium">
                  {{ formatDate(selectedGr.tanggal_gr) || '-' }}
                </div>

                <div class="text-caption text-medium-emphasis mt-4">
                  Dibuat Oleh
                </div>
                <div class="font-weight-medium">
                  {{ selectedGr.created_by || '-' }}
                </div>
              </VCol>

              <VCol cols="12" md="4">
                <div class="text-caption text-medium-emphasis">
                  Tanggal Posted
                </div>
                <div class="font-weight-medium">
                  {{ formatDate(selectedGr.posted_at) || '-' }}
                </div>

                <div class="text-caption text-medium-emphasis mt-4">
                  Dipost Oleh
                </div>
                <div class="font-weight-medium">
                  {{ selectedGr.posted_by || '-' }}
                </div>
              </VCol>
            </VRow>

            <VDivider class="my-6" />

            <VRow class="mt-2">
              <VCol cols="12" md="4">
                <div class="text-caption text-medium-emphasis">
                  Cabang
                </div>
                <div class="font-weight-medium">
                  {{ selectedGr.cabang ?? '-' }}
                </div>
              </VCol>

              <VCol cols="12" md="4">
                <div class="text-caption text-medium-emphasis">
                  Department
                </div>
                <div class="font-weight-medium">
                  {{ selectedGr.department ?? '-' }}
                </div>
              </VCol>

              <VCol cols="12" md="4">
                <div class="text-caption text-medium-emphasis">
                  Catatan
                </div>
                <div class="font-weight-medium">
                  {{ selectedGr.notes || '-' }}
                </div>
              </VCol>
            </VRow>

            <VDivider class="my-6" />

              <div class="d-flex align-center justify-space-between mb-4">
                <div>
                  <h3 class="text-h6 font-weight-bold mb-1">
                    Lampiran
                  </h3>
                  <div class="text-body-2 text-medium-emphasis">
                    Dokumen pendukung Goods Receipt seperti Surat Jalan, DO, atau foto barang.
                  </div>
                </div>

                <VChip
                  color="primary"
                  variant="tonal"
                  prepend-icon="tabler-paperclip"
                >
                  {{ selectedGr.attachments?.length || 0 }} File
                </VChip>
              </div>

              <VAlert
                v-if="!selectedGr.attachments?.length"
                type="info"
                variant="tonal"
                density="compact"
              >
                Tidak ada Lampiran.
              </VAlert>

              <VTable
                v-else
                class="text-no-wrap rounded border"
              >
                <thead>
                  <tr>
                    <th width="60">No</th>
                    <th>Nama File</th>
                    <th width="160">Ukuran</th>
                    <th width="180">Tipe</th>
                    <th width="120" class="text-center">Aksi</th>
                  </tr>
                </thead>

                <tbody>
                  <tr
                    v-for="(attachment, index) in selectedGr.attachments"
                    :key="attachment.id || index"
                  >
                    <td>{{ Number(index) + 1 }}</td>

                    <td>
                      <div class="d-flex align-center">
                        <VIcon
                          icon="tabler-file"
                          size="18"
                          class="me-2"
                        />

                        <div>
                          <div class="font-weight-medium">
                            {{ attachment.file_original_name || attachment.file_name || '-' }}
                          </div>
                          <div class="text-caption text-medium-emphasis">
                            {{ attachment.file_name || '-' }}
                          </div>
                        </div>
                      </div>
                    </td>

                    <td>
                      {{ formatFileSize(attachment.file_size) }}
                    </td>

                    <td>
                      {{ attachment.file_mime_type || '-' }}
                    </td>

                    <td class="text-center">
                      <VBtn
                        v-if="attachment.file_url"
                        icon
                        size="small"
                        variant="text"
                        color="primary"
                        :href="attachment.file_url"
                        target="_blank"
                      >
                        <VIcon icon="tabler-eye" />
                        <VTooltip activator="parent" location="top">
                          Lihat File
                        </VTooltip>
                      </VBtn>
                    </td>
                  </tr>
                </tbody>
              </VTable>

            <VDivider class="my-6" />

            <div class="d-flex align-center justify-space-between mb-4">
              <div>
                <h3 class="text-h6 font-weight-bold mb-1">
                  Item Goods Receipt
                </h3>
                <div class="text-body-2 text-medium-emphasis">
                  Detail quantity penerimaan berdasarkan item PO.
                </div>
              </div>

              <VChip
                size="small"
                color="primary"
                variant="tonal"
                prepend-icon="tabler-list-details"
              >
                {{ detailGrItems.length }} Item
              </VChip>
            </div>

            <VTable class="text-no-wrap rounded border">
              <thead>
                <tr>
                  <th width="50">No</th>
                  <th class="gr-item-name">Item</th>
                  <th class="text-end">Qty PO</th>
                  <th class="text-end">Sudah GR</th>
                  <th class="text-end">Qty Receipt</th>
                  <th class="text-end">Total Setelah GR</th>
                  <th class="text-end">Sisa</th>
                  <th>Catatan</th>
                </tr>
              </thead>

              <tbody>
                <tr
                  v-for="(item, index) in paginatedDetailGrItems"
                  :key="item.id"
                >
                  <td>
                    {{ detailGrItemPerPage === 'ALL'
                      ? Number(index) + 1
                      : ((Number(detailGrItemPage) - 1) * Number(detailGrItemPerPage)) + Number(index) + 1
                    }}
                  </td>

                  <td class="gr-item-name">
                    <div class="font-weight-medium">
                      {{ toTitleCase(item.nama_item) }}
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      {{ item.unit }}
                    </div>
                  </td>

                  <td class="text-end">
                    {{ formatDecimalQty(item.qty_ordered) }}
                  </td>

                  <td class="text-end">
                    {{ formatDecimalQty(item.qty_received_before) }}
                  </td>

                  <td class="text-end">
                    <VChip color="primary" variant="tonal" size="small">
                      {{ formatDecimalQty(item.qty_receive) }}
                    </VChip>
                  </td>

                  <td class="text-end">
                    {{ formatDecimalQty(item.qty_received_after) }}
                  </td>

                  <td class="text-end">
                    <VChip
                      :color="Number(item.qty_outstanding || 0) > 0 ? 'warning' : 'success'"
                      variant="tonal"
                      size="small"
                    >
                      {{ formatDecimalQty(item.qty_outstanding) }}
                    </VChip>
                  </td>

                  <td>
                    {{ item.notes || '-' }}
                  </td>
                </tr>

                <tr v-if="!detailGrItems.length">
                  <td colspan="8" class="text-center py-8 text-medium-emphasis">
                    Item Goods Receipt belum tersedia.
                  </td>
                </tr>
              </tbody>
            </VTable>

            <div class="d-flex align-center justify-space-between flex-wrap gap-3 mt-3">
              <div class="text-caption text-medium-emphasis">
                Total Item GR: {{ detailGrItems.length }}
              </div>

              <div class="d-flex align-center gap-3">
                <VSelect
                  v-model="detailGrItemPerPage"
                  :items="detailGrItemPerPageItems"
                  item-title="title"
                  item-value="value"
                  density="compact"
                  hide-details
                  style="width: 110px;"
                  @update:model-value="detailGrItemPage = 1"
                />

                <VPagination
                  v-if="detailGrItemPerPage !== 'ALL' && detailGrItems.length > Number(detailGrItemPerPage)"
                  v-model="detailGrItemPage"
                  :length="detailGrItemTotalPage"
                  size="small"
                  :total-visible="3"
                />
              </div>
            </div>
          </div>
        </VCardText>

        <VCardActions class="justify-end pa-6 pt-0">
          <VBtn
            variant="tonal"
            color="secondary"
            @click="closeDetail"
          >
            Tutup
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!--
    |--------------------------------------------------------------------------
    | History Goods Return
    |--------------------------------------------------------------------------
    -->
    <VDialog
      v-model="returnHistoryDialog"
      max-width="1200"
      persistent
      scrollable
    >
      <VCard class="rounded-lg overflow-hidden">
        <VCardText class="pa-0">
          <!-- Header -->
          <div class="pa-6 bg-primary text-white">
            <div class="d-flex flex-wrap align-start justify-space-between gap-4">
              <div>
                <div class="text-caption text-uppercase mb-1 opacity-80">
                  History Goods Return
                </div>

                <h2 class="text-h5 font-weight-bold mb-2">
                  {{
                    returnHistoryData.goods_receive
                      ?.nomor_gr
                    || '-'
                  }}
                </h2>

                <div class="d-flex flex-wrap gap-2">
                  <VChip
                    color="white"
                    variant="tonal"
                    size="small"
                  >
                    {{
                      returnHistorySummary.total_return
                    }}
                    Dokumen Return
                  </VChip>

                  <VChip
                    color="white"
                    variant="tonal"
                    size="small"
                  >
                    PO:
                    {{
                      returnHistoryData.goods_receive
                        ?.nomor_po
                      || '-'
                    }}
                  </VChip>
                </div>
              </div>

              <VBtn
                icon
                variant="text"
                color="white"
                @click="closeReturnHistory"
              >
                <VIcon icon="tabler-x" />
              </VBtn>
            </div>
          </div>

          <div class="pa-6">
            <VAlert
              v-if="returnHistoryError"
              type="error"
              variant="tonal"
              class="mb-6"
            >
              {{ returnHistoryError }}
            </VAlert>

            <!-- Summary -->
            <VRow>
              <VCol
                cols="12"
                sm="6"
                md="3"
              >
                <VCard
                  color="primary"
                  variant="tonal"
                  class="h-100"
                >
                  <VCardText>
                    <div class="text-caption text-medium-emphasis mb-1">
                      Total Return
                    </div>

                    <div class="text-h5 font-weight-bold">
                      {{
                        returnHistorySummary.total_return
                      }}
                    </div>

                    <div class="text-body-2 mt-1">
                      Seluruh dokumen history
                    </div>
                  </VCardText>
                </VCard>
              </VCol>

              <VCol
                cols="12"
                sm="6"
                md="3"
              >
                <VCard
                  color="success"
                  variant="tonal"
                  class="h-100"
                >
                  <VCardText>
                    <div class="text-caption text-medium-emphasis mb-1">
                      Posted
                    </div>

                    <div class="text-h5 font-weight-bold">
                      {{
                        returnHistorySummary.posted_count
                      }}
                    </div>

                    <div class="text-body-2 mt-1">
                      Return yang masih efektif
                    </div>
                  </VCardText>
                </VCard>
              </VCol>

              <VCol
                cols="12"
                sm="6"
                md="3"
              >
                <VCard
                  color="error"
                  variant="tonal"
                  class="h-100"
                >
                  <VCardText>
                    <div class="text-caption text-medium-emphasis mb-1">
                      Cancelled
                    </div>

                    <div class="text-h5 font-weight-bold">
                      {{
                        returnHistorySummary.cancelled_count
                      }}
                    </div>

                    <div class="text-body-2 mt-1">
                      Return yang dibatalkan
                    </div>
                  </VCardText>
                </VCard>
              </VCol>

              <VCol
                cols="12"
                sm="6"
                md="3"
              >
                <VCard
                  color="info"
                  variant="tonal"
                  class="h-100"
                >
                  <VCardText>
                    <div class="text-caption text-medium-emphasis mb-1">
                      Qty Return Efektif
                    </div>

                    <div class="text-h5 font-weight-bold">
                      {{
                        formatDecimalQty(
                          returnHistorySummary
                            .total_effective_qty_return,
                        )
                      }}
                    </div>

                    <div class="text-body-2 mt-1">
                      Hanya status Posted
                    </div>
                  </VCardText>
                </VCard>
              </VCol>
            </VRow>

            <!-- Informasi GR -->
            <VRow class="mt-3 mb-2">
              <VCol
                cols="12"
                md="3"
              >
                <div class="text-caption text-medium-emphasis">
                  Tanggal Goods Receipt
                </div>

                <div class="font-weight-medium">
                  {{
                    formatDate(
                      returnHistoryData
                        .goods_receive
                        ?.tanggal_gr
                      ?? null,
                    )
                  }}
                </div>
              </VCol>

              <VCol
                cols="12"
                md="3"
              >
                <div class="text-caption text-medium-emphasis">
                  Vendor
                </div>

                <div class="font-weight-medium">
                  {{
                    returnHistoryData.goods_receive
                      ?.vendor
                    || '-'
                  }}
                </div>
              </VCol>

              <VCol
                cols="12"
                md="3"
              >
                <div class="text-caption text-medium-emphasis">
                  Cabang
                </div>

                <div class="font-weight-medium">
                  {{
                    returnHistoryData.goods_receive
                      ?.cabang
                    || '-'
                  }}
                </div>
              </VCol>

              <VCol
                cols="12"
                md="3"
              >
                <div class="text-caption text-medium-emphasis">
                  Department
                </div>

                <div class="font-weight-medium">
                  {{
                    returnHistoryData.goods_receive
                      ?.department
                    || '-'
                  }}
                </div>
              </VCol>
            </VRow>

            <VDivider class="my-6" />

            <div class="d-flex align-center justify-space-between flex-wrap gap-3 mb-4">
              <div>
                <h3 class="text-h6 font-weight-bold mb-1">
                  Daftar Goods Return
                </h3>

                <div class="text-body-2 text-medium-emphasis">
                  Klik setiap dokumen untuk melihat detail item dan lampiran.
                </div>
              </div>

              <VChip
                color="primary"
                variant="tonal"
                prepend-icon="tabler-history"
              >
                {{ returnHistories.length }}
                History
              </VChip>
            </div>

            <VAlert
              v-if="!returnHistories.length"
              type="info"
              variant="tonal"
            >
              Goods Receipt ini belum memiliki History Return.
            </VAlert>

            <VExpansionPanels
              v-else
              v-model="openedReturnPanels"
              multiple
              variant="accordion"
            >
              <VExpansionPanel
                v-for="(
                  goodsReturn,
                  returnIndex
                ) in returnHistories"
                :key="
                  goodsReturn.public_id
                  || goodsReturn.id
                "
                elevation="0"
                class="mb-3 border rounded"
              >
                <VExpansionPanelTitle>
                  <div
                    class="
                      d-flex
                      align-center
                      justify-space-between
                      flex-wrap
                      gap-4
                      w-100
                      pe-4
                    "
                  >
                    <div class="d-flex align-center gap-3">
                      <VAvatar
                        :color="
                          getReturnStatusColor(
                            goodsReturn.status,
                          )
                        "
                        variant="tonal"
                        size="42"
                      >
                        <VIcon icon="tabler-package-export" />
                      </VAvatar>

                      <div>
                        <div class="font-weight-bold">
                          {{
                            goodsReturn.nomor_return
                            || '-'
                          }}
                        </div>

                        <div class="text-caption text-medium-emphasis">
                          Return ke-{{ returnHistories.length - returnIndex }}
                          ·
                          {{
                            formatDate(
                              goodsReturn.tanggal_return
                              ?? null,
                            )
                          }}
                        </div>
                      </div>
                    </div>

                    <div class="d-flex align-center flex-wrap gap-2">
                      <VChip
                        :color="
                          getReturnStatusColor(
                            goodsReturn.status,
                          )
                        "
                        size="small"
                        variant="tonal"
                      >
                        {{
                          toTitleCase(
                            goodsReturn.status
                            || '',
                          )
                        }}
                      </VChip>

                      <VChip
                        color="primary"
                        size="small"
                        variant="tonal"
                      >
                        {{
                          Number(
                            goodsReturn.total_item
                            || 0,
                          )
                        }}
                        Item
                      </VChip>

                      <VChip
                        color="info"
                        size="small"
                        variant="tonal"
                      >
                        Qty:
                        {{
                          formatDecimalQty(
                            goodsReturn
                              .total_qty_return
                            || 0,
                          )
                        }}
                      </VChip>
                    </div>
                  </div>
                </VExpansionPanelTitle>

                <VExpansionPanelText>
                  <!-- Informasi header Return -->
                  <VRow class="mb-2">
                    <VCol
                      cols="12"
                      md="3"
                    >
                      <div class="text-caption text-medium-emphasis">
                        Tanggal Return
                      </div>

                      <div class="font-weight-medium">
                        {{
                          formatDate(
                            goodsReturn.tanggal_return
                            ?? null,
                          )
                        }}
                      </div>
                    </VCol>

                    <VCol
                      cols="12"
                      md="3"
                    >
                      <div class="text-caption text-medium-emphasis">
                        Dibuat Oleh
                      </div>

                      <div class="font-weight-medium">
                        {{
                          goodsReturn.created_by
                          || '-'
                        }}
                      </div>

                      <div class="text-caption text-medium-emphasis">
                        {{
                          formatAuditDateTime(
                            goodsReturn.created_at,
                          )
                        }}
                      </div>
                    </VCol>

                    <VCol
                      v-if="goodsReturn.posted_at"
                      cols="12"
                      md="3"
                    >
                      <div class="text-caption text-medium-emphasis">
                        Diposting Oleh
                      </div>

                      <div class="font-weight-medium">
                        {{
                          goodsReturn.posted_by
                          || '-'
                        }}
                      </div>

                      <div class="text-caption text-medium-emphasis">
                        {{
                          formatAuditDateTime(
                            goodsReturn.posted_at,
                          )
                        }}
                      </div>
                    </VCol>

                    <VCol
                      cols="12"
                      md="3"
                    >
                      <div class="text-caption text-medium-emphasis">
                        Dampak ke PO
                      </div>

                      <VChip
                        :color="
                          goodsReturn.is_effective
                            ? 'success'
                            : 'secondary'
                        "
                        size="small"
                        variant="tonal"
                        class="mt-1"
                      >
                        {{
                          goodsReturn.is_effective
                            ? 'Efektif'
                            : 'Tidak Efektif'
                        }}
                      </VChip>
                    </VCol>

                    <VCol cols="12">
                      <div class="text-caption text-medium-emphasis">
                        Catatan Return
                      </div>

                      <div class="font-weight-medium">
                        {{ goodsReturn.notes || '-' }}
                      </div>
                    </VCol>
                  </VRow>

                  <VAlert
                    v-if="
                      String(goodsReturn.status || '')
                        .toUpperCase()
                        === 'CANCELLED'
                    "
                    type="error"
                    variant="tonal"
                    class="mb-5"
                  >
                    <div class="font-weight-bold mb-1">
                      Goods Return Dibatalkan
                    </div>

                    <div>
                      Oleh:
                      {{
                        goodsReturn.cancelled_by
                        || '-'
                      }}
                    </div>

                    <div>
                      Tanggal:
                      {{
                        formatAuditDateTime(
                          goodsReturn.cancelled_at,
                        )
                      }}
                    </div>

                    <div class="mt-2">
                      Alasan:
                      {{
                        goodsReturn.cancel_notes
                        || '-'
                      }}
                    </div>
                  </VAlert>

                  <!-- Detail item Return -->
                  <div class="text-subtitle-1 font-weight-bold mb-3">
                    Detail Item Return
                  </div>

                  <div class="table-responsive">
                    <VTable class="text-no-wrap rounded border">
                      <thead>
                        <tr>
                          <th width="60">
                            No
                          </th>

                          <th class="gr-item-name">
                            Item
                          </th>

                          <th class="text-end">
                            Qty Received
                          </th>

                          <th class="text-end">
                            Sudah Return
                          </th>

                          <th class="text-end">
                            Qty Return
                          </th>

                          <th class="text-end">
                            Sisa Returnable
                          </th>

                          <th>
                            Alasan
                          </th>

                          <th>
                            Catatan
                          </th>
                        </tr>
                      </thead>

                      <tbody>
                        <tr
                          v-for="(
                            returnItem,
                            itemIndex
                          ) in goodsReturn.items || []"
                          :key="
                            returnItem.public_id
                            || returnItem.id
                            || itemIndex
                          "
                        >
                          <td>
                            {{ itemIndex + 1 }}
                          </td>

                          <td class="gr-item-name">
                            <div class="font-weight-medium">
                              {{
                                toTitleCase(
                                  returnItem.nama_item
                                  || '',
                                )
                              }}
                            </div>

                            <div class="text-caption text-medium-emphasis">
                              {{
                                returnItem.unit_name
                                || returnItem.unit
                                || '-'
                              }}
                            </div>
                          </td>

                          <td class="text-end">
                            {{
                              formatDecimalQty(
                                returnItem.qty_received
                                || 0,
                              )
                            }}
                          </td>

                          <td class="text-end">
                            {{
                              formatDecimalQty(
                                returnItem
                                  .qty_returned_before
                                || 0,
                              )
                            }}
                          </td>

                          <td class="text-end">
                            <VChip
                              color="primary"
                              variant="tonal"
                              size="small"
                            >
                              {{
                                formatDecimalQty(
                                  returnItem.qty_return
                                  || 0,
                                )
                              }}
                            </VChip>
                          </td>

                          <td class="text-end">
                            <VChip
                              :color="
                                Number(
                                  returnItem
                                    .qty_returnable_after
                                  || 0,
                                ) > 0
                                  ? 'warning'
                                  : 'success'
                              "
                              variant="tonal"
                              size="small"
                            >
                              {{
                                formatDecimalQty(
                                  returnItem
                                    .qty_returnable_after
                                  || 0,
                                )
                              }}
                            </VChip>
                          </td>

                          <td>
                            {{
                              returnItem.reason_name
                              || '-'
                            }}
                          </td>

                          <td>
                            {{
                              returnItem.reason_notes
                              || '-'
                            }}
                          </td>
                        </tr>

                        <tr
                          v-if="
                            !(goodsReturn.items || []).length
                          "
                        >
                          <td
                            colspan="8"
                            class="text-center py-6 text-medium-emphasis"
                          >
                            Detail item Return tidak tersedia.
                          </td>
                        </tr>
                      </tbody>
                    </VTable>
                  </div>

                  <!-- Lampiran Return -->
                  <template
                    v-if="
                      (goodsReturn.attachments || []).length
                    "
                  >
                    <VDivider class="my-5" />

                    <div class="d-flex align-center justify-space-between mb-3">
                      <div class="text-subtitle-1 font-weight-bold">
                        Lampiran Return
                      </div>

                      <VChip
                        color="primary"
                        variant="tonal"
                        size="small"
                        prepend-icon="tabler-paperclip"
                      >
                        {{
                          goodsReturn.attachments
                            ?.length
                          || 0
                        }}
                        File
                      </VChip>
                    </div>

                    <VTable class="text-no-wrap rounded border">
                      <thead>
                        <tr>
                          <th width="60">
                            No
                          </th>

                          <th>
                            Nama File
                          </th>

                          <th width="150">
                            Ukuran
                          </th>

                          <th width="180">
                            Tipe
                          </th>

                          <th
                            width="100"
                            class="text-center"
                          >
                            Aksi
                          </th>
                        </tr>
                      </thead>

                      <tbody>
                        <tr
                          v-for="(
                            attachment,
                            attachmentIndex
                          ) in goodsReturn.attachments"
                          :key="
                            attachment.public_id
                            || attachment.id
                            || attachmentIndex
                          "
                        >
                          <td>
                            {{ attachmentIndex + 1 }}
                          </td>

                          <td>
                            {{
                              attachment
                                .file_original_name
                              || attachment.file_name
                              || '-'
                            }}
                          </td>

                          <td>
                            {{
                              formatFileSize(
                                attachment.file_size,
                              )
                            }}
                          </td>

                          <td>
                            {{
                              attachment.file_mime_type
                              || '-'
                            }}
                          </td>

                          <td class="text-center">
                            <VBtn
                              v-if="attachment.file_url"
                              icon
                              size="small"
                              variant="text"
                              color="primary"
                              :href="attachment.file_url"
                              target="_blank"
                            >
                              <VIcon icon="tabler-eye" />

                              <VTooltip
                                activator="parent"
                                location="top"
                              >
                                Lihat File
                              </VTooltip>
                            </VBtn>
                          </td>
                        </tr>
                      </tbody>
                    </VTable>
                  </template>
                </VExpansionPanelText>
              </VExpansionPanel>
            </VExpansionPanels>
          </div>
        </VCardText>

        <VCardActions class="justify-end pa-6 pt-0">
          <VBtn
            variant="tonal"
            color="secondary"
            @click="closeReturnHistory"
          >
            Tutup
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
          {{ t('goodsReceive.list.toast.cancelDialogTitle') }}
        </VCardTitle>

        <VDivider />

        <VCardText>
          <p class="text-body-2 mb-4">
            {{ t('goodsReceive.list.toast.cancelDialogText') }}
            <strong>{{ cancelTarget?.nomor_gr || '-' }}</strong>
          </p>

          <VAlert
            type="warning"
            variant="tonal"
            density="compact"
            class="mb-4"
          >
            {{ t('goodsReceive.list.toast.cancelIrreversibleWarning') }}
          </VAlert>

          <VTextarea
            v-model="cancelNotes"
            :label="t('goodsReceive.list.toast.cancelNotesLabel')"
            :placeholder="t('goodsReceive.list.toast.cancelNotesPlaceholder')"
            rows="4"
            auto-grow
            clearable
            :disabled="cancelLoading"
          />

          <div class="text-caption text-medium-emphasis mt-2">
            {{ t('goodsReceive.list.toast.cancelNotesHint') }}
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
            @click="cancelGoodsReceive"
          >
            {{ t('goodsReceive.list.toast.cancelConfirmButton') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </section>
</template>

<style lang="scss" scoped>
.filter-card {
  border-radius: 5px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

/*
| Nama item boleh turun ke bawah.
|
| Tabel detail memakai text-no-wrap supaya kolom angka tidak patah di tengah
| bilangan. Spesifikasi barang -- yang bisa sepanjang 275 karakter -- ikut
| kena dan mendorong kolom lain keluar dari dialog. Hanya kolom ini yang
| dikecualikan.
*/
.gr-item-name {
  inline-size: 100%;
  min-inline-size: 240px;
  max-inline-size: 440px;
  white-space: normal;
  overflow-wrap: anywhere;
}

.gr-number-header,
.gr-number-cell {
  min-width: 320px;
  width: 320px;
}

.gr-number-btn {
  min-width: 300px;
  max-width: 100%;
  justify-content: flex-start;
  user-select: text;
}

.gr-number-btn :deep(.v-btn__content) {
  justify-content: flex-start;
  min-width: 0;
  max-width: 100%;
  user-select: text;
}

.gr-number-btn span {
  display: inline-block;
  max-width: 270px;
  overflow: visible;
  text-overflow: clip;
  white-space: nowrap;
  user-select: text;
}

.user-pagination-select {
  .v-field__input,
  .v-field__append-inner {
    padding-block-start: 0.3rem;
  }
}

@media (max-width: 960px) {
  .gr-number-header,
  .gr-number-cell {
    min-width: 280px;
    width: 280px;
  }

  .gr-number-btn {
    min-width: 260px;
  }

  .gr-number-btn span {
    max-width: 230px;
  }
}
</style>
