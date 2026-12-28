/*
|--------------------------------------------------------------------------
| Ringkasan satu dokumen sumber Other Payment
|--------------------------------------------------------------------------
| Dipakai bersama oleh halaman buat, ubah, dan modal detail. Ketiganya
| memperlihatkan dokumen yang sama kepada orang yang sama; menyusunnya
| tiga kali berarti tiga tempat yang harus diubah setiap kolom bertambah,
| dan dua di antaranya akan tertinggal.
|
| Kolom MANA yang ditampilkan tidak diputuskan di sini, melainkan dikirim
| server sebagai detail_fields -- lihat config/other_payment.php. Petty cash
| tidak mengenal keterangan transaksi maupun jadwal pembayaran, dan kolom
| yang selalu berisi "-" terbaca sebagai data yang hilang, bukan sebagai
| pertanyaan yang memang tidak berlaku di sana.
|--------------------------------------------------------------------------
*/

/** Bentuk rincian dokumen sumber, sebatas yang dibaca ringkasan ini. */
export interface RincianSumberRingkas {
  detail_fields?: string[] | null
  date: string | null
  subject: string | null
  branch: string | null
  department: string | null
  transaction_category: string | null
  requester: string | null
  prepared_by?: string | null
  received_at: string | null
  scheduled_payment_date: string | null
  total_amount: number
}

/** Pembantu tampilan milik halaman pemanggil, supaya format angka dan
 *  tanggalnya tetap satu dengan isi halaman itu. */
export interface PembantuRingkasan {
  t: (kunci: string) => string
  tanggal: (nilai: string | null) => string
  rupiah: (nilai: number) => string
  isiAtauStrip: (nilai: string | null | undefined) => string
}

export interface KolomRingkasan {
  key: string
  label: string
  nilai: string
}

/*
| Dipakai bila server tidak menyebut detail_fields sama sekali -- jenis
| dokumen lama, atau jawaban yang tersimpan sebelum kunci itu ada.
*/
const KOLOM_BAKU = [
  'date',
  'subject',
  'branch',
  'department',
  'transaction_category',
  'requester',
  'received_at',
  'scheduled_payment_date',
  'total_amount',
]

/*
| Satu kolom = satu kunci terjemahan + satu cara membaca nilainya.
|
| Kunci yang tidak terdaftar di sini sengaja DIABAIKAN, bukan ditampilkan
| apa adanya: config di server bisa menyebut kolom yang layarnya belum
| mengenal, dan nama kolom mentah di tengah tabel lebih buruk daripada
| kolom yang belum muncul.
*/
const PETA: Record<string, {
  label: string
  nilai: (r: RincianSumberRingkas, p: PembantuRingkasan) => string
}> = {
  date: { label: 'date', nilai: (r, p) => p.tanggal(r.date) },
  subject: { label: 'subject', nilai: (r, p) => p.isiAtauStrip(r.subject) },
  branch: { label: 'branch', nilai: (r, p) => p.isiAtauStrip(r.branch) },
  department: { label: 'department', nilai: (r, p) => p.isiAtauStrip(r.department) },
  transaction_category: { label: 'category', nilai: (r, p) => p.isiAtauStrip(r.transaction_category) },
  requester: { label: 'requester', nilai: (r, p) => p.isiAtauStrip(r.requester) },
  prepared_by: { label: 'preparedBy', nilai: (r, p) => p.isiAtauStrip(r.prepared_by ?? null) },
  received_at: { label: 'receivedAt', nilai: (r, p) => p.tanggal(r.received_at) },
  scheduled_payment_date: { label: 'scheduledPaymentDate', nilai: (r, p) => p.tanggal(r.scheduled_payment_date) },
  total_amount: { label: 'amount', nilai: (r, p) => p.rupiah(r.total_amount) },
}

/*
| Kolom yang hilang begitu nilainya kosong.
|
| Hanya penyiap formulir: ia menjawab "siapa yang mengetikkan ini atas nama
| pemohon", dan pada dokumen yang diajukan sendiri pertanyaan itu tidak
| pernah ada. Kolom lain tetap berisi "-" -- di sana kosong adalah jawaban.
*/
const SEMBUNYI_BILA_KOSONG = new Set(['prepared_by'])

export const ringkasanDokumenSumber = (
  r: RincianSumberRingkas,
  p: PembantuRingkasan,
): KolomRingkasan[] => {
  const daftar = (Array.isArray(r.detail_fields) && r.detail_fields.length)
    ? r.detail_fields
    : KOLOM_BAKU

  return daftar
    .map(key => {
      const kolom = PETA[key]

      if (!kolom)
        return null

      if (SEMBUNYI_BILA_KOSONG.has(key)) {
        const mentah = (r as unknown as Record<string, unknown>)[key]

        if (mentah === null || mentah === undefined || String(mentah).trim() === '')
          return null
      }

      return {
        key,
        label: p.t(`other_payment.create.detail.${kolom.label}`),
        nilai: kolom.nilai(r, p),
      }
    })
    .filter((kolom): kolom is KolomRingkasan => kolom !== null)
}
