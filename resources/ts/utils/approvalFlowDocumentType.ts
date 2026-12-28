import { computed, ref } from 'vue'
import axios from '@axios'

/*
|--------------------------------------------------------------------------
| Jenis dokumen Approval Flow
|--------------------------------------------------------------------------
| Daftarnya TIDAK ditulis di sini. Sumbernya adalah master pada backend --
| permission_modules yang kolom approval_document_type-nya terisi -- dan
| dibaca lewat GET /master/approval-flows/document-types.
|
| Menambah jenis dokumen baru cukup mengisi kolom approval_document_type,
| approval_document_label, dan approval_uses_area_matrix pada permission
| module terkait. Tidak ada perubahan kode di frontend maupun backend.
|
| Modul ini menyimpan hasilnya di level module (bukan per komponen) supaya
| tiga halaman approval flow berbagi satu kali pemanggilan API.
|--------------------------------------------------------------------------
*/

export interface ApprovalFlowDocumentType {
  /** Kode sebagaimana tersimpan pada approval_flows.document_type. */
  value: string

  label: string
  module_code: string
  module_id: number

  /** Dokumen yang flow-nya dibedakan per area + department. */
  uses_area_matrix: boolean

  /** Dokumen yang flow-nya juga dibedakan per keterangan transaksi (FPU). */
  uses_transaction_category: boolean

  /*
   | Dokumen yang flow-nya dibedakan per JENIS DOKUMEN SUMBER.
  |
  | Hanya berarti bagi modul yang merangkum dokumen lain: Other Payment
  | (FPU / Claim / Petty Cash) dan Jurnal Umum (Top Up Petty Cash).
  */
  uses_source_type: boolean

  /*
  | Isi dropdown "Berlaku untuk sumber". Kosong untuk jenis dokumen yang
  | tidak merangkum apa pun -- layar menyembunyikan kolomnya, bukan
  | menampilkan dropdown tanpa pilihan.
  */
  source_types: Array<{ value: string; label: string }>

  /*
  | Bolehkah step di alur ini memakai penyetuju "Pemohon".
  |
  | Datang dari config di server, bukan dari sakelar admin: ia menyatakan
  | kemampuan generator modulnya. Dipakai hanya untuk menyembunyikan pilihan
  | yang akan ditolak server -- penjaga sebenarnya ada di sana.
  */
  supports_requester_approver: boolean

  /*
  | Daftar keterangan transaksi milik siapa yang boleh dipilih:
  | 'ADVANCE' untuk FPU dan Realisasi, 'CLAIM' untuk Claim, null untuk
  | jenis dokumen yang memang tidak mengenal keterangan transaksi.
  */
  transaction_category_document_type: string | null
}

/*
 * Dipisahkan dari pemetaan utama bukan demi rapi, melainkan karena
 * kompleksitas kognitifnya: satu map bersarang di dalam map lain beserta
 * rantai fallback-nya membuat fungsi pemuat melewati ambang lint.
 */
const petakanJenisSumber = (
  daftar: unknown,
): Array<{ value: string; label: string }> => {
  if (!Array.isArray(daftar))
    return []

  return daftar.map(jenis => {
    const baris = (jenis ?? {}) as { value?: unknown; label?: unknown }

    return {
      value: String(baris.value || ''),
      label: String(baris.label || baris.value || '-'),
    }
  })
}

const documentTypes = ref<ApprovalFlowDocumentType[]>([])

const isLoaded = ref(false)

/*
 * Menahan pemanggilan ganda ketika beberapa komponen memuat bersamaan.
 */
let inflightRequest: Promise<void> | null = null

export const approvalFlowDocumentTypesLoaded = computed(() => isLoaded.value)

export const approvalFlowDocumentTypeList = computed(() => documentTypes.value)

/**
 * Memuat daftar jenis dokumen dari master.
 *
 * @param force Memuat ulang walau sudah pernah berhasil.
 */
export const loadApprovalFlowDocumentTypes = async (
  force = false,
): Promise<void> => {
  if (isLoaded.value && !force)
    return

  if (inflightRequest)
    return inflightRequest

  inflightRequest = (async () => {
    try {
      const response = await axios.get('/master/approval-flows/document-types', {
        headers: { Accept: 'application/json' },
      })

      const data = Array.isArray(response?.data?.data)
        ? response.data.data
        : []

      documentTypes.value = data.map((item: any): ApprovalFlowDocumentType => ({
        value: String(item.value || ''),
        label: String(item.label || item.value || '-'),
        module_code: String(item.module_code || ''),
        module_id: Number(item.module_id || 0),
        uses_area_matrix: Boolean(item.uses_area_matrix),
        uses_transaction_category: Boolean(item.uses_transaction_category),
        uses_source_type: Boolean(item.uses_source_type),
        source_types: petakanJenisSumber(item.source_types),
        supports_requester_approver: Boolean(item.supports_requester_approver),
        transaction_category_document_type: item.transaction_category_document_type
          ? String(item.transaction_category_document_type)
          : null,
      }))

      isLoaded.value = true
    }
    finally {
      inflightRequest = null
    }
  })()

  return inflightRequest
}

const findDocumentType = (
  value: unknown,
): ApprovalFlowDocumentType | undefined => {
  const normalized = String(value || '').trim().toUpperCase()

  if (!normalized)
    return undefined

  return documentTypes.value.find(
    item => item.value.toUpperCase() === normalized,
  )
}

/**
 * Mengembalikan kode baku sesuai master.
 *
 * Kode yang belum dikenali dikembalikan apa adanya: daftar mungkin belum
 * selesai dimuat, dan data lama harus tetap tampil alih-alih hilang.
 */
export const normalizeApprovalFlowDocumentType = (value: unknown): string => {
  const rawValue = String(value || '').trim()

  if (!rawValue)
    return ''

  return findDocumentType(rawValue)?.value ?? rawValue
}

export const getApprovalFlowDocumentTypeLabel = (value: unknown): string => {
  const rawValue = String(value || '').trim()

  return findDocumentType(rawValue)?.label || rawValue || '-'
}

export const getApprovalFlowModuleCode = (value: unknown): string => {
  return findDocumentType(value)?.module_code ?? ''
}

/**
 * Apakah jenis dokumen ini dibedakan per area + department.
 */
export const documentTypeUsesAreaMatrix = (value: unknown): boolean => {
  return findDocumentType(value)?.uses_area_matrix ?? false
}

/**
 * Apakah jenis dokumen ini juga dibedakan per keterangan transaksi.
 */
export const documentTypeUsesTransactionCategory = (value: unknown): boolean => {
  return findDocumentType(value)?.uses_transaction_category ?? false
}

/**
 * Apakah jenis dokumen ini dibedakan per jenis dokumen sumber.
 */
export const documentTypeUsesSourceType = (value: unknown): boolean => {
  return findDocumentType(value)?.uses_source_type ?? false
}

/**
 * Bolehkah alur jenis dokumen ini memakai penyetuju "Pemohon".
 */
export const documentTypeSupportsRequesterApprover = (value: unknown): boolean => {
  return findDocumentType(value)?.supports_requester_approver ?? false
}

/**
 * Isi dropdown "Berlaku untuk sumber", siap pakai untuk VSelect.
 *
 * Pilihan "Semua jenis sumber" TIDAK ikut di sini -- ia nilai kosong, dan
 * layar menambahkannya sendiri supaya labelnya bisa diterjemahkan.
 */
export const documentTypeSourceTypeOptions = (
  value: unknown,
): Array<{ title: string; value: string }> => {
  return (findDocumentType(value)?.source_types ?? []).map(jenis => ({
    title: jenis.label,
    value: jenis.value,
  }))
}

/**
 * Label satu kode jenis sumber. Kode tak dikenal dikembalikan apa adanya,
 * supaya alur lama tetap terbaca alih-alih berubah jadi kosong.
 */
export const getSourceTypeLabel = (
  documentType: unknown,
  sourceType: unknown,
): string => {
  const kode = String(sourceType || '').trim().toUpperCase()

  if (!kode)
    return ''

  const cocok = (findDocumentType(documentType)?.source_types ?? []).find(
    jenis => jenis.value.toUpperCase() === kode,
  )

  return cocok?.label ?? kode
}

/**
 * Daftar keterangan transaksi yang boleh dipilih untuk jenis dokumen ini.
 *
 * Dibaca dari master, tidak ditulis ulang di layar: aturan yang sama
 * ditulis dua kali cepat atau lambat berbeda di salah satunya.
 */
export const documentTypeCategorySource = (value: unknown): string | null => {
  return findDocumentType(value)?.transaction_category_document_type ?? null
}

/**
 * Bentuk siap pakai untuk VSelect / VAutocomplete.
 */
export const approvalFlowDocumentTypeOptions = computed(() =>
  documentTypes.value.map(item => ({
    title: item.label,
    value: item.value,
  })),
)

/**
 * Jenis dokumen pertama pada master, dipakai sebagai pilihan awal ketika
 * halaman dibuka tanpa parameter document_type.
 */
export const getDefaultApprovalFlowDocumentType = (): string => {
  return documentTypes.value[0]?.value ?? ''
}
