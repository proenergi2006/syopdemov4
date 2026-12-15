/*
|--------------------------------------------------------------------------
| Bentuk keputusan dokumen
|--------------------------------------------------------------------------
| Lima keputusan yang bentuknya sama di SELURUH modul berdokumen: setujui,
| tolak, kembalikan untuk revisi, terima, dan batalkan. Namanya bisa berbeda
| per modul -- "Terima Uang" di Petty Cash, "Terima Berkas" di Realisasi --
| tetapi pintunya satu dan urutannya satu.
|
| Ditaruh di berkas tersendiri, bukan di dalam komponennya, karena tipe yang
| diumumkan dari dalam <script setup> tidak bisa diimpor siapa pun. Pola yang
| sama dipakai revision.ts di folder ini.
|--------------------------------------------------------------------------
*/

/** Satu keputusan yang bisa diambil atas sebuah dokumen. */
export type DecisionKind = 'approve' | 'reject' | 'return' | 'receive' | 'cancel'

/**
 * Pintu-pintu yang terbuka bagi pembaca dokumen ini.
 *
 * DIHITUNG SERVER, bukan disimpulkan ulang di layar. Layar yang menyimpulkan
 * sendiri dari status dan izin akan berbeda dari servernya pada hari salah
 * satunya diperbaiki, dan yang berbeda berarti tombol yang muncul tetapi
 * ditolak begitu ditekan.
 *
 * Semuanya opsional: modul yang tidak mengenal sebuah keputusan cukup tidak
 * mengirimkannya, dan tombolnya tidak pernah ada.
 */
export interface DecisionAbility {
  approve?: boolean
  reject?: boolean
  return?: boolean
  receive?: boolean
  cancel?: boolean
}

/**
 * Urutan tampilnya, dan inilah inti gunanya berkas ini.
 *
 * Urutan yang ditulis ulang per modul akan berbeda per modul, dan tombol
 * yang berpindah tempat antarhalaman membuat orang menekan yang salah --
 * pada deretan ini, yang salah berarti menolak dokumen yang hendak
 * disetujui.
 */
export const DECISION_ORDER: DecisionKind[] = [
  'approve',
  'reject',
  'return',
  'receive',
  'cancel',
]

/** Rupa tiap keputusan: warna dan ikonnya, sama di mana pun ia muncul. */
export const DECISION_STYLE: Record<DecisionKind, { color: string; icon: string }> = {
  approve: { color: 'success', icon: 'tabler-circle-check' },
  reject: { color: 'error', icon: 'tabler-circle-x' },
  return: { color: 'warning', icon: 'mdi-undo-variant' },
  receive: { color: 'success', icon: 'tabler-cash-banknote' },
  cancel: { color: 'warning', icon: 'tabler-ban' },
}

/**
 * Kunci kalimat bawaannya.
 *
 * Dipakai bila modulnya tidak mengirim nama sendiri. Semuanya di bawah
 * common, supaya modul baru tidak perlu menulis satu pun kalimat untuk
 * mendapat kaki dialog yang lengkap.
 */
export const DECISION_LABEL_KEY: Record<DecisionKind, string> = {
  approve: 'common.decision.approve',
  reject: 'common.decision.reject',
  return: 'common.revision.menuReturn',
  receive: 'common.decision.receive',
  cancel: 'common.decision.cancel',
}
