<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/*
|--------------------------------------------------------------------------
| Urutan pembatalan: dari dokumen teratas dulu
|--------------------------------------------------------------------------
| Satu dokumen boleh dibatalkan HANYA bila tidak ada dokumen lain yang masih
| berdiri di atasnya. "Di atas" berarti dokumen yang menarik dokumen ini ke
| dalam dirinya: Other Payment menarik Petty Cash, Petty Cash menarik Claim,
| Jurnal Umum menarik Top Up, PO menarik PR, Goods Receipt menarik PO,
| Realisasi menarik FPU.
|
| Sebabnya: dokumen atas sudah terlanjur memakai angka dan nomor dokumen
| bawahnya -- sebagiannya bahkan sudah berdiri di Accurate. Membatalkan yang
| bawah lebih dulu meninggalkan dokumen atas yang menunjuk pengajuan yang
| sudah tidak berlaku, dan tidak ada satu pun layar di sini yang akan
| memberi tahu siapa pun tentangnya.
|
|--------------------------------------------------------------------------
| YANG DISEBUT "MASIH BERDIRI"
|--------------------------------------------------------------------------
| Statusnya bukan CANCELLED dan bukan REJECTED. Itu saja -- bukan daftar
| status yang boleh, melainkan daftar status yang sudah mati.
|
| Ditulis sebagai daftar yang MATI, bukan daftar yang hidup, karena status
| baru akan bermunculan. NEED REVISION lahir belakangan di beberapa modul,
| dan daftar "yang hidup" akan diam-diam meloloskannya: dokumen yang
| dikembalikan untuk revisi masih memegang dokumen bawahnya dan akan
| diajukan lagi, jadi ia memang harus menahan. Daftar yang mati tidak perlu
| disunting setiap kali status baru ditambahkan.
|
| DRAFT ikut menahan. Draft memang belum diputuskan siapa pun, tetapi ia
| sudah memegang dokumen bawahnya -- indeks unik parsial di tabel
| penghubung membacanya sebagai pemegang yang sah, dan selama ia berdiri
| tidak ada dokumen atas lain yang bisa mengangkat dokumen yang sama.
| Membebaskan dokumen bawah sementara draftnya masih ada berarti satu
| pengajuan hidup yang menunjuk dokumen batal.
|
|--------------------------------------------------------------------------
| YANG TIDAK DIJAGA DI SINI, DAN KENAPA
|--------------------------------------------------------------------------
| TOLAK tidak dijaga. Tolak hanya hidup saat dokumennya IN PROGRESS,
| sementara setiap rantai di aplikasi ini baru menarik dokumen yang sudah
| APPROVED ke atas -- dokumen yang sedang diproses belum pernah bisa punya
| dokumen atas. Memasang penjaga di sana berarti menjaga keadaan yang tidak
| bisa terjadi.
|
| HAPUS dijaga, walau alasannya sama tipisnya: hapus hanya untuk DRAFT.
| Bedanya, penghapusan menghilangkan barisnya -- kalau suatu hari ada rantai
| yang menarik dokumen draft, yang tertinggal adalah dokumen atas yang
| menunjuk baris yang sudah tidak ada.
|--------------------------------------------------------------------------
*/
final class DocumentChainGuard
{
    /**
     * Status yang menandakan dokumen atas sudah mati dan tidak lagi menahan.
     *
     * Satu-satunya tempat aturan ini ditulis. Sebelum 22 Desember 2026 ia
     * tersalin di empat berkas dengan empat bentuk berbeda -- dua di
     * antaranya lewat whereRaw yang mengeja nama statusnya sendiri.
     */
    public const DEAD_STATUSES = ['CANCELLED', 'REJECTED'];

    /**
     * Saring kueri dokumen atas jadi hanya yang masih berdiri.
     *
     * Statusnya dibandingkan sesudah UPPER(TRIM(...)) karena kolom status di
     * repo ini tidak seragam: sebagian diisi dengan spasi di ujung, dan
     * perbandingan apa adanya akan meloloskan 'CANCELLED ' sebagai status
     * yang masih hidup.
     *
     * Menerima Builder maupun Relation: modul-modul di sini menyimpan
     * pertanyaan "dokumen atas mana" sebagai relasi di modelnya
     * ($pr->purchaseOrders(), $claim->pettyCashHolders()), dan memaksa
     * pemanggilnya membongkar relasi jadi Builder lebih dulu hanya akan
     * menambah satu baris yang tidak menjelaskan apa pun.
     *
     * @param  string  $kolomStatus  nama kolom, boleh berkualifikasi tabel
     *                               (mis. 'purchase_orders.status') -- datang
     *                               dari kode, tidak pernah dari pengguna.
     *                               WAJIB berkualifikasi bila kueri ini
     *                               melakukan join dan kedua tabelnya punya
     *                               kolom status.
     */
    public static function scopeLive(
        Builder|Relation $dokumenAtas,
        string $kolomStatus = 'status',
    ): Builder|Relation {
        return $dokumenAtas->whereRaw(
            'UPPER(TRIM(' . $kolomStatus . ')) NOT IN (?, ?)',
            self::DEAD_STATUSES,
        );
    }

    /**
     * Dokumen atas yang masih berdiri, atau null bila dokumen ini bebas.
     *
     * Mengembalikan dokumennya, bukan bool, supaya pesannya bisa menyebut
     * nomor dan statusnya. "Tidak bisa dibatalkan" tanpa menyebut dokumen
     * mana yang menahannya memaksa orangnya menebak, dan satu-satunya cara
     * menebaknya adalah membuka modul lain satu per satu.
     *
     * Yang terbaru dulu: bila entah bagaimana ada lebih dari satu, yang
     * disebut adalah yang paling mungkin dikenali orangnya.
     */
    public static function firstLive(
        Builder|Relation $dokumenAtas,
        string $kolomStatus = 'status',
    ): ?Model {
        return self::scopeLive($dokumenAtas, $kolomStatus)
            ->orderByDesc($dokumenAtas->getModel()->getQualifiedKeyName())
            ->first();
    }

    /**
     * Ada dokumen atas yang masih berdiri -- untuk bendera tombol.
     *
     * Dipisah dari firstLive() karena pembentuk bendera dipanggil sekali per
     * baris daftar dan tidak membutuhkan dokumennya, hanya jawabannya.
     */
    public static function hasLive(
        Builder|Relation $dokumenAtas,
        string $kolomStatus = 'status',
    ): bool {
        return self::scopeLive($dokumenAtas, $kolomStatus)->exists();
    }

    /**
     * Kalimat penolakan yang sama untuk semua modul.
     *
     * Satu bentuk, supaya orang yang pernah membacanya di satu modul
     * mengenalinya di modul berikutnya: apa yang menahan, nomornya, status
     * yang sedang disandangnya, dan tindakan apa yang membebaskannya.
     *
     * @param  string  $bawah   nama modul dokumen yang hendak dibatalkan
     * @param  string  $atas    nama modul dokumen yang menahannya
     * @param  Model   $dokumen dokumen atas itu sendiri
     * @param  string  $kolomNomor  kolom nomor dokumen di modul atas
     * @param  string  $kunci  'blocked' untuk pembatalan, 'blocked_reject'
     *                         untuk penolakan. Kata kerjanya mengikuti pintu
     *                         yang sedang dicoba; yang menahannya sama persis.
     */
    public static function message(
        string $bawah,
        string $atas,
        Model $dokumen,
        string $kolomNomor,
        string $kunci = 'blocked',
    ): string {
        $nomor = trim((string) ($dokumen->{$kolomNomor} ?? ''));
        $status = self::statusLabel((string) $dokumen->status);

        /*
        | Dokumen tanpa nomor bukan keadaan mustahil: sebagian modul baru
        | menerbitkan nomornya saat diajukan, jadi draft yang menahan memang
        | belum punya nomor untuk disebut. Kalimat yang berbunyi
        | "... ke Jurnal Umum  (DRAFT)" terbaca seperti galat, bukan seperti
        | keterangan.
        */
        return $nomor === ''
            ? __('document_chain.' . $kunci . '_no_number', [
                'child' => $bawah,
                'parent' => $atas,
                'status' => $status,
            ])
            : __('document_chain.' . $kunci, [
                'child' => $bawah,
                'parent' => $atas,
                'number' => $nomor,
                'status' => $status,
            ]);
    }

    /**
     * Status dokumen dalam kosakata yang dipakai layar.
     *
     * Pesan ini dibaca orang yang baru saja melihat chip status di tabel;
     * menyebut 'IN PROGRESS' di kalimat sementara chipnya berbunyi "Proses
     * Approval" memaksa ia mencocokkan dua nama untuk satu keadaan. Yang
     * tidak terdaftar ditampilkan apa adanya -- status baru lebih baik
     * terbaca mentah daripada hilang dari kalimatnya.
     */
    public static function statusLabel(string $status): string
    {
        $kode = strtoupper(trim($status));
        $peta = (array) __('document_chain.status');

        return is_string($peta[$kode] ?? null) ? $peta[$kode] : $kode;
    }
}
