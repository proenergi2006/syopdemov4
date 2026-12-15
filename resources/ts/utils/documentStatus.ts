/*
|--------------------------------------------------------------------------
| Warna status DOKUMEN
|--------------------------------------------------------------------------
| STATUS DOKUMEN, BUKAN STATUS BARIS APPROVAL. Untuk baris approval
| (WAITING, PENDING, SKIPPED) pakai approvalStatusColor() di
| approvalStatus.ts -- himpunannya berbeda, lihat keterangan di sana.
|
| Satu peta untuk semua modul (FPU, Realisasi, Claim, Petty Cash, BDV,
| Perdin, PR/PO). Nilainya mengikuti yang sudah dipakai sebagian besar
| modul sejak lama dan tercatat di DESIGN.md -- bukan pilihan baru:
|
|   DRAFT ............ kelabu   belum masuk alur siapa pun
|   IN PROGRESS ...... kuning   sedang menunggu di meja seseorang
|   NEED REVISION .... kuning   kembali ke pemohon, menunggu perbaikan
|   APPROVED ......... hijau    sudah ditandatangani
|   REJECTED ......... merah
|   CANCELLED ........ kelabu   sudah selesai, tidak menuntut siapa pun
|   RECEIVED ......... ungu     uang/berkas sudah diterima
|   DISBURSED, PAID .. biru     dana sudah keluar
|
| Dahulu Petty Cash memegang petanya sendiri: APPROVED biru, RECEIVED
| hijau, CANCELLED kelabu. Di dialog detailnya, tabel claim di bawahnya
| memakai peta ini -- jadi "Disetujui" tampil biru di kepala dialog dan
| hijau beberapa senti di bawahnya.
|
| KENAPA CANCELLED KELABU, BUKAN MERAH. Dokumen yang dibatalkan tidak
| menuntut tindakan siapa pun. Merah disimpan untuk REJECTED, satu-satunya
| penolakan yang perlu dibaca pemohonnya (keputusan 15 Des 2026).
|
| Modul lain masih memegang salinan getStatusColor masing-masing. FPU,
| Realisasi, dan Claim masih memberi CANCELLED merah; Perdin, BDV, dan
| Top Up sudah kelabu. Yang baru, dan yang sedang disentuh, memakai berkas ini.
|--------------------------------------------------------------------------
*/

const PETA: Record<string, string> = {
  'DRAFT': 'secondary',
  'IN PROGRESS': 'warning',
  'NEED REVISION': 'warning',
  'APPROVED': 'success',
  'REJECTED': 'error',
  'CANCELLED': 'secondary',
  'RECEIVED': 'primary',
  'DISBURSED': 'info',
  'PAID': 'info',
}

/**
 * Warna Vuetify untuk status sebuah dokumen.
 *
 * Nilai kosong dan status yang belum dikenal jatuh ke 'secondary' -- diam,
 * bukan menyala.
 */
export const documentStatusColor = (status?: string | null): string => {
  if (!status)
    return 'secondary'

  return PETA[status.trim().toUpperCase()] ?? 'secondary'
}
