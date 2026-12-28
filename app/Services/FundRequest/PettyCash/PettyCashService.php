<?php

namespace App\Services\FundRequest\PettyCash;

use App\Models\Claim;
use App\Models\PettyCash;
use App\Models\PettyCashCeiling;
use App\Models\PettyCashClaim;
use App\Models\PettyCashTopup;
use App\Models\User;
use App\Support\DocumentChainGuard;
use App\Support\OtherPaymentDisbursementGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/*
|--------------------------------------------------------------------------
| Perpindahan uang kas kecil
|--------------------------------------------------------------------------
| Yang dikerjakan di sini hanya hal-hal yang menyentuh uang atau status
| dokumen lain: menautkan claim, menerima uang, membatalkan, dan menerapkan
| top up yang sudah disetujui. CRUD biasa tetap di controller, seperti modul
| lain.
|
| Pemisahan ini bukan selera. Tiga di antara empat tindakan di bawah mengubah
| DUA tabel sekaligus -- kas kecil dan claim -- dan keduanya harus berubah
| bersama atau tidak berubah sama sekali. Menyebarnya ke dalam controller
| berarti aturan itu dijaga oleh ingatan orang yang menyuntingnya nanti.
|
| SELURUH METHOD DI SINI MENUNTUT TRANSAKSI SUDAH TERBUKA. Yang memanggil
| yang membukanya, karena ia pula yang tahu apa lagi yang harus ikut gagal
| bila salah satu langkah gagal.
|--------------------------------------------------------------------------
*/
class PettyCashService
{
    public function __construct(
        private readonly PettyCashLedgerService $ledger,
        private readonly PettyCashEligibilityService $kelayakan,
    ) {
    }

    /*
    |--------------------------------------------------------------------------
    | Penautan claim
    |--------------------------------------------------------------------------
    */

    /**
     * Menyetel claim yang dibayar formulir ini, menggantikan isi sebelumnya.
     *
     * Nominal tiap claim DIBEKUKAN di baris pasangannya, dan total dokumen
     * dihitung dari angka beku itu -- bukan dari claims.total_amount saat
     * dibaca nanti. Dengan begitu formulir yang sudah dicairkan tidak pernah
     * berubah arti karena dokumen lain disentuh.
     *
     * @param  array<int>  $claimIds
     */
    public function syncClaims(PettyCash $pettyCash, array $claimIds, ?User $user = null): void
    {
        $this->assertDalamTransaksi();

        $claimIds = collect($claimIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        if ($claimIds->isEmpty()) {
            throw ValidationException::withMessages([
                'claims' => ['Pilih minimal satu claim yang akan dibayar.'],
            ]);
        }

        $plafon = $this->kelayakan->ceilingForBranch((int) $pettyCash->branch);

        if (!$plafon) {
            throw ValidationException::withMessages([
                'branch' => ['Cabang ini belum punya plafon petty cash yang aktif.'],
            ]);
        }

        /*
        | Claim diambil terkunci. Dua ADH yang memilih claim yang sama pada
        | detik yang sama tidak akan saling terlihat tanpa ini -- indeks unik
        | akan menahannya, tetapi pesannya akan berupa galat database alih-alih
        | keterangan yang bisa dibaca.
        */
        $claims = Claim::query()
            ->whereIn('id', $claimIds->all())
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $barisLama = PettyCashClaim::query()
            ->where('petty_cash_id', $pettyCash->id)
            ->whereNull('released_at')
            ->get()
            ->keyBy('claim_id');

        /*
        | Yang diperiksa wewenang PELAKUNYA, bukan wewenang pembuat dokumen.
        |
        | Dialah yang sedang menambahkan claim ke dalamnya, dan dialah yang
        | harus boleh membundelnya. Pada dokumen buatan sendiri keduanya orang
        | yang sama; pada dokumen yang disunting orang lain, yang berlaku
        | wewenang yang menyunting hari ini -- bukan wewenang yang mungkin
        | sudah dicabut dari pembuatnya sejak kemarin.
        */
        $pelaku = $user ?? User::find($pettyCash->created_by);

        foreach ($claimIds as $claimId) {
            $claim = $claims->get($claimId);

            if (!$claim) {
                throw ValidationException::withMessages([
                    'claims' => ['Salah satu claim yang dipilih tidak ditemukan.'],
                ]);
            }

            $this->assertClaimLayak(
                $claim,
                $pettyCash,
                $plafon,
                $barisLama->has($claimId),
                $pelaku,
            );
        }

        /*
        | SATU FORMULIR, SATU PEMOHON.
        |
        | PIC boleh memilih claim siapa pun di cabangnya, tetapi tidak boleh
        | MENCAMPURNYA dalam satu formulir. Sebabnya ada di ujung alurnya:
        | aksi terima uang cuma satu tombol, ditekan pembuat dokumennya. Pada
        | formulir berisi claim lima orang, satu tekanan itu menyatakan kelima
        | orang sudah menerima uangnya -- padahal yang menyatakan cuma satu,
        | dan empat lainnya mungkin belum dititipi apa pun.
        |
        | Diperiksa sebelum apa pun disimpan: formulir yang terlanjur tersimpan
        | campur akan menyeret pemeriksaan itu ke setiap layar yang membacanya
        | nanti.
        */
        $pemohon = $claims
            ->only($claimIds->all())
            ->map(fn (Claim $c): int => (int) $c->created_by)
            ->unique()
            ->values();

        if ($pemohon->count() > 1) {
            $nama = User::query()
                ->whereIn('id', $pemohon->all())
                ->orderBy('name')
                ->pluck('name')
                ->implode(', ');

            throw ValidationException::withMessages([
                'claims' => [sprintf(
                    'Satu Petty Cash hanya boleh memuat claim dari satu pemohon. '
                    . 'Yang dipilih milik %d orang: %s. Pisahkan menjadi formulir tersendiri '
                    . 'untuk tiap pemohon.',
                    $pemohon->count(),
                    $nama !== '' ? $nama : '-',
                )],
            ]);
        }


        /*
        | SATU FORMULIR, SATU DEPARTMENT.
        |
        | Pasangan dari aturan cabang di atas, yang sudah lebih dulu dijaga
        | assertClaimLayak(). Keduanya kini menentukan identitas dokumennya:
        | cabang DAN department-nya diambil dari claim yang dipilih, dan
        | keduanya muncul di nomor dokumennya.
        |
        | Kenapa perlu diperiksa walau pemohonnya sudah dipaksa satu orang:
        | satu orang bisa punya claim di dua department. Department menempel
        | pada CLAIM, bukan pada orangnya, jadi claim lama yang dibuat sebelum
        | ia berpindah department tetap membawa department lamanya. Hari ini
        | belum ada satu pun akun seperti itu di basis data -- tapi "belum
        | ada" bukan "tidak mungkin", dan yang menanggungnya adalah nomor
        | dokumen yang menyebut satu department padahal isinya dua.
        |
        | Diperiksa sebelum apa pun disimpan, dengan alasan yang sama seperti
        | aturan pemohon: dokumen yang terlanjur tersimpan campur akan
        | menyeret pemeriksaan itu ke setiap layar yang membacanya nanti.
        */
        $department = $claims
            ->only($claimIds->all())
            ->map(fn (Claim $c): ?int => $c->department_id !== null ? (int) $c->department_id : null)
            ->unique()
            ->values();

        if ($department->count() > 1) {
            $kode = DB::table('departments')
                ->whereIn('id', $department->filter()->all())
                ->orderBy('nama')
                ->pluck('nama')
                ->implode(', ');

            throw ValidationException::withMessages([
                'claims' => [sprintf(
                    'Satu Petty Cash hanya boleh memuat claim dari satu department. '
                    . 'Yang dipilih berasal dari %d department: %s. Pisahkan menjadi '
                    . 'formulir tersendiri untuk tiap department.',
                    $department->count(),
                    $kode !== '' ? $kode : '-',
                )],
            ]);
        }

        /*
        | BATAS TOTAL SATU DOKUMEN.
        |
        | Berlaku sama di semua cabang dan department, jadi angkanya diambil
        | dari config -- bukan dari plafon, yang disetel per cabang. Lihat
        | keterangan lengkapnya di config/petty_cash.php.
        |
        | Diperiksa di sini, dan hanya di sini, karena syncClaims() adalah
        | satu-satunya pintu yang menentukan isi dokumen -- ia dipanggil saat
        | menyimpan DAN saat mengajukan. Dengan begitu claim yang nominalnya
        | dibetulkan naik setelah draft dibuat tetap tertahan saat diajukan,
        | bukan lolos karena pemeriksaannya sudah lewat.
        |
        | Penahan di layar tidak dianggap cukup: claim_ids datang dari layar,
        | dan apa pun yang datang dari layar bisa diganti sebelum sampai.
        |
        | Dihitung dari claims.total_amount hari ini, bukan dari angka beku
        | di baris pasangannya -- angka beku itu baru ditulis beberapa baris
        | di bawah, dan yang harus ditahan adalah keadaan sekarang.
        */
        $batasDokumen = (float) config('petty_cash.max_document_total');

        $totalDipilih = $claims
            ->only($claimIds->all())
            ->sum(fn (Claim $c): float => (float) $c->total_amount);

        if ($batasDokumen > 0 && $totalDipilih > $batasDokumen) {
            throw ValidationException::withMessages([
                'claims' => [sprintf(
                    'Total satu Petty Cash tidak boleh lebih dari Rp %s. '
                    . 'Yang dipilih %d claim bernilai Rp %s, kelebihan Rp %s. '
                    . 'Kurangi claim-nya, atau pisahkan menjadi formulir tersendiri.',
                    angka($batasDokumen, 0),
                    $claimIds->count(),
                    angka($totalDipilih, 0),
                    angka($totalDipilih - $batasDokumen, 0),
                )],
            ]);
        }

        /* Pasangan yang tidak lagi dipilih dilepas, bukan dihapus. */
        $barisLama
            ->reject(fn (PettyCashClaim $baris): bool => $claimIds->contains((int) $baris->claim_id))
            ->each(fn (PettyCashClaim $baris) => $baris->update(['released_at' => now()]));

        $total = 0.0;

        foreach ($claimIds as $claimId) {
            $nominal = (float) $claims->get($claimId)->total_amount;
            $total += $nominal;

            if ($barisLama->has($claimId)) {
                $barisLama->get($claimId)->update(['amount' => $nominal]);

                continue;
            }

            PettyCashClaim::create([
                'petty_cash_id' => $pettyCash->id,
                'claim_id' => $claimId,
                'amount' => $nominal,
            ]);
        }

        $pettyCash->update([
            'total_amount' => $total,
            'petty_cash_ceiling_id' => $plafon->id,

            /*
            | Pemohonnya ikut disimpan, bukan diturunkan ulang setiap kali
            | dibaca: pembatalan melepas seluruh pasangan claim, dan dokumen
            | batal itu justru yang paling sering ditanyakan punya siapa.
            */
            'claim_requester_id' => $pemohon->first(),

            /*
            | DEPARTMENT DOKUMEN DIAMBIL DARI CLAIM-NYA, bukan dari plafon.
            |
            | Dahulu dari plafon, dan hasilnya selalu Finance -- karena kas
            | kecilnya memang milik Finance. Itu benar selama satu formulir
            | boleh memuat claim lintas department: tidak ada department lain
            | yang bisa disebut tanpa memilih salah satu secara sewenang.
            |
            | Sejak claim-nya wajib sedepartment, dokumennya punya department
            | yang sesungguhnya, dan itulah yang muncul di nomornya. Disimpan
            | di sini, di satu tempat, bersama pemohonnya -- bukan diisi saat
            | dokumen dibuat lalu ditimpa di sini, karena satu kolom dengan
            | dua penulis adalah dua tempat yang bisa menjauh diam-diam.
            |
            | Yang TIDAK ikut berubah: potongan plafonnya tetap per cabang
            | (PettyCashLedgerService hanya membaca branch_id), dan pemilihan
            | alur approval-nya tidak bergeser selama flow PETTY_CASH-nya
            | ber-"Semua Divisi" seperti sekarang.
            */
            'department_id' => $department->first(),

            'updated_by' => $user?->id ?? $pettyCash->updated_by,
        ]);
    }

    /**
     * Melepas seluruh pasangan claim formulir ini.
     *
     * Dipakai saat formulirnya batal, ditolak, atau dihapus. Claim-claimnya
     * bebas dipakai formulir berikutnya, dan jejak bahwa mereka pernah ada di
     * formulir yang gagal tetap tersimpan.
     *
     * $pada adalah JAM PENUTUPAN dokumennya, dan yang memanggil wajib
     * mengisinya bila ia menutup dokumen. Bukan hiasan: itulah yang kelak
     * membedakan claim yang ikut berhenti bersama dokumennya dari claim yang
     * sebelumnya dicoret pemohon sewaktu menyunting -- lihat
     * PettyCash::displayClaimLinks(). Dibiarkan kosong hanya pada penghapusan,
     * karena dokumen yang hilang tidak punya layar yang perlu membacanya.
     */
    public function releaseClaims(PettyCash $pettyCash, $pada = null): int
    {
        $this->assertDalamTransaksi();

        return PettyCashClaim::query()
            ->where('petty_cash_id', $pettyCash->id)
            ->whereNull('released_at')
            ->update(['released_at' => $pada ?? now()]);
    }

    /*
    |--------------------------------------------------------------------------
    | Penerimaan uang
    |--------------------------------------------------------------------------
    */

    /**
     * Pemohon menyatakan uangnya sudah ia terima: uang keluar dari kas kecil.
     *
     * Satu kejadian, tiga akibat yang harus terjadi bersama:
     *
     *   1. saldo kas kecil terpotong, tercatat di buku mutasi;
     *   2. claim-claim di dalamnya menjadi PAID;
     *   3. dokumennya menjadi RECEIVED -- dan selesai.
     *
     * Tidak ada keadaan di mana sebagian saja terjadi. Kalau saldonya tidak
     * cukup, tidak ada satu pun yang terjadi.
     *
     * YANG MEMANGGIL WAJIB SUDAH MEMASTIKAN ini dokumen milik $user. Gerbang
     * itu tidak ada di sini karena bentuknya pertanyaan akses, bukan
     * perpindahan uang -- lihat PettyCashController::receive().
     *
     * @return array{ok: bool, message: string|null, balance_after: float|null}
     */
    public function receive(PettyCash $pettyCash, User $user, ?string $notes = null): array
    {
        $this->assertDalamTransaksi();

        if (strtoupper((string) $pettyCash->status) !== PettyCash::STATUS_APPROVED) {
            return [
                'ok' => false,
                'message' => 'Hanya Petty Cash yang sudah disetujui penuh yang uangnya bisa diterima.',
                'balance_after' => null,
            ];
        }

        $plafon = PettyCashCeiling::query()
            ->whereKey($pettyCash->petty_cash_ceiling_id)
            ->first();

        if (!$plafon) {
            return [
                'ok' => false,
                'message' => 'Plafon petty cash cabang ini sudah tidak ada. Hubungi admin.',
                'balance_after' => null,
            ];
        }

        $baris = PettyCashClaim::query()
            ->where('petty_cash_id', $pettyCash->id)
            ->whereNull('released_at')
            ->get();

        if ($baris->isEmpty()) {
            return [
                'ok' => false,
                'message' => 'Formulir ini tidak lagi memuat claim mana pun.',
                'balance_after' => null,
            ];
        }

        /*
        | Mutasi dicatat LEBIH DULU, karena di situlah kecukupan saldo diuji
        | di bawah kuncian. Kalau tidak cukup, tidak ada claim yang tersentuh.
        */
        $mutasi = $this->ledger->recordDisbursement($plafon, $pettyCash, $user);

        if (!$mutasi) {
            return [
                'ok' => false,
                'message' => $this->pesanSaldoKurang($user, $plafon, (float) $pettyCash->total_amount),
                'balance_after' => null,
            ];
        }

        $diterimaPada = now();

        /*
        | Claim ditandai dibayar di sini, bukan lewat ClaimController::pay().
        |
        | pay() menuntut status RECEIVED dan hari pembayaran kasir, dan
        | keduanya tidak berlaku bagi uang tunai yang diserahkan langsung di
        | cabang. Yang dicatat tetap sama: siapa membayar, kapan, dan atas
        | dasar apa -- nomor formulirnya ikut masuk ke catatan pembayaran
        | supaya claim dan kas kecil bisa saling ditemukan dari dua arah.
        |
        | paid_by kini PENERIMANYA, bukan yang menyerahkan. Uang tunai
        | berpindah tangan di cabang tanpa melewati sistem, jadi tidak ada
        | tindakan penyerahan yang bisa dicatat -- yang ada hanya pernyataan
        | penerimaan. Catatannya menyebutkannya dengan kata-kata supaya tidak
        | ada yang membacanya sebagai "pemohon membayar dirinya sendiri".
        */
        foreach ($baris as $pasangan) {
            Claim::query()
                ->whereKey($pasangan->claim_id)
                ->whereIn('status', [Claim::STATUS_APPROVED, Claim::STATUS_RECEIVED])
                ->update([
                    'status' => Claim::STATUS_PAID,
                    'paid_by' => $user->id,
                    'paid_at' => $diterimaPada,
                    'payment_notes' => 'Uang diterima pemohon dari kas kecil lewat '
                        . $pettyCash->petty_cash_number,
                    'updated_at' => $diterimaPada,
                ]);
        }

        $pettyCash->update([
            'status' => PettyCash::STATUS_RECEIVED,
            'received_by' => $user->id,
            'received_at' => $diterimaPada,
            'receipt_notes' => $notes,
        ]);

        return [
            'ok' => true,
            'message' => null,
            'balance_after' => (float) $mutasi->balance_after,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Pembatalan
    |--------------------------------------------------------------------------
    */

    /**
     * Membatalkan formulir yang sudah disetujui penuh tetapi UANGNYA BELUM
     * DITERIMA.
     *
     * Sesudah diterima, pembatalan tidak disediakan: uangnya sudah berpindah
     * tangan di cabang, dan membalikkan catatan tidak membalikkan uangnya.
     * Untuk keadaan itu yang tersedia adalah penyesuaian saldo yang tercatat
     * alasannya -- lihat PettyCashLedgerService::recordAdjustment().
     *
     * @return array{ok: bool, message: string|null}
     */
    public function cancel(PettyCash $pettyCash, User $user, string $notes): array
    {
        $this->assertDalamTransaksi();

        $status = strtoupper((string) $pettyCash->status);

        if ($status === PettyCash::STATUS_RECEIVED) {
            return [
                'ok' => false,
                'message' => 'Petty Cash yang uangnya sudah diterima tidak dapat dibatalkan. '
                    . 'Uangnya sudah berpindah tangan; yang tersedia adalah penyesuaian saldo kas kecil.',
            ];
        }

        if ($status !== PettyCash::STATUS_APPROVED) {
            return [
                'ok' => false,
                'message' => 'Hanya Petty Cash yang sudah disetujui penuh dan uangnya belum diterima '
                    . 'yang dapat dibatalkan.',
            ];
        }

        /*
        | DOKUMEN TERATAS DULU
        |
        | Petty Cash yang sudah diangkat Other Payment tidak boleh dibatalkan
        | dari sini. Vouchernya sudah memakai nomor dan nominal dokumen ini,
        | dan sejak 22 Desember 2026 ia bahkan sudah berdiri di Accurate sejak
        | penyimpanan pertamanya -- membatalkan petty cash-nya lebih dulu
        | meninggalkan voucher yang menunjuk pengajuan yang sudah tidak
        | berlaku, tanpa satu pun layar yang memberi tahu siapa pun.
        |
        | Draft pun menahan. Syarat "mana yang masih berdiri" ada di
        | DocumentChainGuard, satu rumah untuk semua modul.
        */
        $voucher = DocumentChainGuard::firstLive(
            OtherPaymentDisbursementGuard::vouchersHolding('PETTY_CASH', (int) $pettyCash->id),
        );

        if ($voucher) {
            return [
                'ok' => false,
                'message' => DocumentChainGuard::message(
                    __('document_chain.module.petty_cash'),
                    __('document_chain.module.other_payment'),
                    $voucher,
                    'other_payment_number',
                ),
            ];
        }

        /*
        | Satu jam untuk dua tulisan, bukan dua kali now().
        |
        | Jam pembatalan dokumennya dan jam lepasnya claim-claimnya menandai
        | SATU kejadian; dua panggilan now() yang meleset beberapa mikrodetik
        | membuat keduanya terbaca seperti dua kejadian berbeda, dan itu
        | persis yang dipakai displayClaimLinks() untuk membedakan pelepasan
        | penutupan dari pelepasan penyuntingan.
        */
        $pada = now();

        $pettyCash->update([
            'status' => PettyCash::STATUS_CANCELLED,
            'cancelled_by' => $user->id,
            'cancelled_at' => $pada,
            'cancellation_notes' => $notes,
        ]);

        /*
        | Claim-claimnya dilepas supaya bisa masuk formulir berikutnya.
        | Statusnya TIDAK disentuh: mereka masih RECEIVED, karena belum pernah
        | dibayar -- saldo pun belum terpotong, jadi tidak ada yang perlu
        | dibalikkan di buku mutasi.
        */
        $this->releaseClaims($pettyCash, $pada);

        return ['ok' => true, 'message' => null];
    }

    /*
    |--------------------------------------------------------------------------
    | Kecukupan saldo
    |--------------------------------------------------------------------------
    */

    /**
     * Saldo yang benar-benar bisa dipakai pengajuan baru.
     *
     * Saldo buku DIKURANGI dokumen yang sedang berjalan: yang masih dalam
     * approval dan yang sudah disetujui tetapi uangnya belum diambil. Uang
     * itu belum keluar dari kas, tetapi sudah ada yang menunggunya.
     *
     * Tanpa pengurangan ini, penahan saat mengajukan tidak berarti apa-apa.
     * Tiga pemohon dengan kas kecil Rp 2 juta bisa mengajukan Rp 1 juta
     * masing-masing, ketiganya lolos karena saldo bukunya masih Rp 2 juta
     * saat masing-masing diperiksa, ketiganya disetujui penuh -- lalu yang
     * ketiga ditolak sistem persis di depan meja ADH, sesudah seluruh
     * atasannya menandatangani. Penolakan di tahap itu jauh lebih mahal
     * daripada penolakan saat mengajukan.
     *
     * @param  int|null  $kecualiPettyCashId  dokumen yang sedang diperiksa
     */
    public function saldoTersedia(PettyCashCeiling $plafon, ?int $kecualiPettyCashId = null): float
    {
        $tertahan = $this->danaTertahan($plafon, $kecualiPettyCashId);

        return $this->ledger->balance($plafon->id) - $tertahan['amount'];
    }

    /**
     * Uang yang masih di kas tetapi sudah ada yang menunggunya.
     *
     * Satu-satunya tempat yang mendefinisikan "sedang berjalan". Dipakai dua
     * kali: untuk menghitung saldo tersedia, dan untuk MENYEBUTKANNYA di
     * layar. Keduanya harus satu definisi -- angka tertahan yang tidak sama
     * dengan selisih saldo buku dan saldo tersedia hanya akan membuat
     * pembacanya berhenti percaya pada ketiganya.
     *
     * Disebutkan di layar karena tanpa itu, pengurangannya terbaca sebagai
     * uang yang sudah keluar. Uangnya masih ada; yang tidak ada adalah
     * haknya.
     *
     * TIDAK ADA TABELNYA. Angka ini tidak disimpan di mana pun: ia dihitung
     * ulang setiap kali ditanyakan, dari status dokumen-dokumennya sendiri.
     * Itu disengaja. Kolom "saldo tertahan" yang disimpan adalah salinan
     * yang wajib diperbarui di setiap pintu -- submit, setuju, tolak, batal,
     * revisi, terima, hapus -- dan satu pintu yang terlewat membuatnya
     * berbohong diam-diam, tanpa cara mengetahuinya. Yang disimpan hanyalah
     * uang yang BENAR-BENAR berpindah, di petty_cash_ledgers.
     *
     * @param  int|null  $kecualiPettyCashId  dokumen yang sedang diperiksa
     * @return array{amount: float, count: int, documents: array<int, array{number: string, status: string, amount: float}>}
     */
    public function danaTertahan(PettyCashCeiling $plafon, ?int $kecualiPettyCashId = null): array
    {
        $baris = PettyCash::query()
            ->where('petty_cash_ceiling_id', $plafon->id)
            ->whereIn('status', [
                PettyCash::STATUS_IN_PROGRESS,
                PettyCash::STATUS_APPROVED,
            ])
            ->when(
                $kecualiPettyCashId !== null && $kecualiPettyCashId > 0,
                fn ($q) => $q->whereKeyNot($kecualiPettyCashId),
            )
            ->orderBy('date')
            ->orderBy('id')
            ->get(['id', 'petty_cash_number', 'status', 'total_amount']);

        return [
            'amount' => (float) $baris->sum('total_amount'),
            'count' => $baris->count(),

            /*
            | Dokumennya disebutkan satu per satu, bukan hanya dijumlah:
            | "Rp 250.000 tertahan" menimbulkan pertanyaan "oleh siapa", dan
            | jawabannya sudah ada di tangan -- menyembunyikannya hanya
            | memaksa orang membuka halaman daftar untuk mencarinya sendiri.
            */
            'documents' => $baris->map(fn (PettyCash $d): array => [
                'number' => (string) $d->petty_cash_number,
                'status' => strtoupper((string) $d->status),
                'amount' => (float) $d->total_amount,
            ])->values()->all(),
        ];
    }

    /**
     * Saldo kas kecil masih cukup untuk mengajukan dokumen ini.
     *
     * Dipanggil saat MENGAJUKAN, bukan saat menyimpan draft: draft yang
     * belum cukup saldonya masih sah disiapkan hari ini dan diajukan besok
     * sesudah kas kecilnya diisi kembali. Yang tidak boleh adalah menyita
     * waktu para penyetuju untuk uang yang belum ada.
     *
     * @return array{ok: bool, message: string|null}
     */
    public function cukupUntukPengajuan(PettyCash $pettyCash, User $user): array
    {
        $plafon = PettyCashCeiling::query()
            ->whereKey($pettyCash->petty_cash_ceiling_id)
            ->first();

        if (!$plafon) {
            return [
                'ok' => false,
                'message' => 'Plafon petty cash cabang ini sudah tidak aktif. Hubungi admin.',
            ];
        }

        $dibutuhkan = (float) $pettyCash->total_amount;

        if ($this->saldoTersedia($plafon, (int) $pettyCash->id) >= $dibutuhkan) {
            return ['ok' => true, 'message' => null];
        }

        return [
            'ok' => false,
            'message' => $this->pesanSaldoKurang($user, $plafon, $dibutuhkan, saatMengajukan: true),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Top up
    |--------------------------------------------------------------------------
    */

    /**
     * Nominal top up untuk sebuah plafon: plafon dikurangi saldo berjalan.
     *
     * Mengembalikan null bila saldonya sudah penuh -- tidak ada yang perlu
     * diisi, dan dokumen bernominal nol tidak punya arti.
     */
    public function hitungNominalTopup(PettyCashCeiling $plafon): ?float
    {
        $kekurangan = (float) $plafon->ceiling_amount - $this->ledger->balance($plafon->id);

        return $kekurangan > 0 ? $kekurangan : null;
    }

    /**
     * Mengisi saldo plafon dari sebuah top up.
     *
     * BUKAN lagi dipanggil dari aksi approve top up. Sejak 16 Desember 2026
     * pengisiannya menunggu Jurnal Umum atas dokumen itu disetujui penuh;
     * jalur itulah yang memanggil metode ini, dan sampai alur approval
     * Jurnal Umum dibangun, metode ini memang belum punya pemanggil.
     *
     * Ditinggalkan utuh dan bukan dihapus karena bentuknya sudah benar dan
     * sudah teruji; yang berubah hanyalah siapa yang menekannya.
     *
     * Aman dipanggil dua kali: dokumen yang credited_at-nya sudah terisi
     * mengembalikan saldo berjalan apa adanya tanpa menulis baris kedua.
     * Penjagaan itu ada di sini, bukan di pemanggilnya, karena satu baris
     * TOPUP yang terlanjur ganda tidak akan terlihat dari saldo -- saldonya
     * memang naik seperti yang diharapkan.
     */
    public function isiSaldoDariTopup(PettyCashTopup $topup, User $user): float
    {
        $this->assertDalamTransaksi();

        $plafon = PettyCashCeiling::query()
            ->whereKey($topup->petty_cash_ceiling_id)
            ->firstOrFail();

        if ($topup->sudahMengisiSaldo()) {
            return $this->ledger->balance($plafon->id);
        }

        $mutasi = $this->ledger->recordTopup($plafon, $topup, $user);

        $topup->forceFill([
            'credited_by' => $user->id,
            'credited_at' => now(),
        ])->save();

        return (float) $mutasi->balance_after;
    }

    /*
    |--------------------------------------------------------------------------
    | Dalam
    |--------------------------------------------------------------------------
    */

    /**
     * Claim ini sah dibayar formulir ini.
     *
     * Lima syarat, masing-masing dengan pesannya sendiri. Satu pesan umum
     * "claim tidak valid" akan membuat pemohon menebak -- padahal kelima
     * sebabnya berbeda tindakan lanjutannya.
     *
     * $pelaku boleh null hanya pada jalur yang memang tidak punya pengguna;
     * bila null, tidak ada claim orang lain yang lolos.
     */
    private function assertClaimLayak(
        Claim $claim,
        PettyCash $pettyCash,
        PettyCashCeiling $plafon,
        bool $sudahDiFormulirIni,
        ?User $pelaku,
    ): void {
        /*
        | Boleh dibundel pelakunya.
        |
        | Diperiksa di sini, bukan hanya disaring di daftar yang ditawarkan:
        | claim_ids datang dari layar, dan apa pun yang datang dari layar bisa
        | diganti sebelum sampai. Tanpa baris ini seseorang bisa menautkan
        | claim orang lain ke formulirnya sendiri, lalu MENERIMA uangnya --
        | sebab penerimaan uang memang tidak menuntut permission apa pun,
        | hanya kepemilikan dokumennya.
        |
        | Claim sendiri selalu lolos. Claim orang lain hanya lolos bila scope
        | permissionnya mengizinkan DAN pemohonnya bukan role level 1 atau 2
        | -- lihat PettyCashEligibilityService::bolehBundelClaim().
        */
        if (!$this->kelayakan->bolehBundelClaim($pelaku, $claim)) {
            throw ValidationException::withMessages([
                'claims' => [sprintf(
                    'Claim %s tidak bisa Anda ajukan. Claim milik orang lain hanya bisa '
                    . 'diwakilkan bila wewenang Anda mencakupnya, dan pemohonnya bukan '
                    . 'jajaran staf atau supervisor -- yang wajib mengajukan petty '
                    . 'cash-nya sendiri.',
                    $claim->claim_number,
                )],
            ]);
        }

        if ((string) $claim->branch !== (string) $pettyCash->branch) {
            throw ValidationException::withMessages([
                'claims' => [sprintf(
                    'Claim %s bukan milik cabang formulir ini.',
                    $claim->claim_number,
                )],
            ]);
        }

        $statusLayak = [Claim::STATUS_APPROVED, Claim::STATUS_RECEIVED];

        if (!in_array(strtoupper((string) $claim->status), $statusLayak, true)) {
            throw ValidationException::withMessages([
                'claims' => [sprintf(
                    'Claim %s berstatus %s. Hanya claim yang sudah disetujui yang bisa dibayar dari kas kecil.',
                    $claim->claim_number,
                    $claim->status,
                )],
            ]);
        }

        if ((float) $claim->total_amount > (float) $plafon->claim_threshold) {
            throw ValidationException::withMessages([
                'claims' => [sprintf(
                    'Claim %s bernominal Rp %s, melebihi ambang petty cash cabang ini (Rp %s).',
                    $claim->claim_number,
                    angka((float) $claim->total_amount, 0),
                    angka((float) $plafon->claim_threshold, 0),
                )],
            ]);
        }

        if ($sudahDiFormulirIni) {
            return;
        }

        $nomorLain = $this->kelayakan->livePettyCashNumberFor((int) $claim->id);

        if ($nomorLain) {
            throw ValidationException::withMessages([
                'claims' => [sprintf(
                    'Claim %s sudah dipakai formulir %s.',
                    $claim->claim_number,
                    $nomorLain,
                )],
            ]);
        }
    }

    /**
     * Pesan saldo tidak cukup, dengan angka HANYA bagi yang boleh melihatnya.
     *
     * Pemohon tidak boleh melihat isi kas kecil cabangnya -- itu keputusan
     * yang dijaga permission petty_cash.view_balance, dan pesan galat adalah
     * celah paling mudah untuk membocorkannya: "dibutuhkan Rp 3 juta,
     * tersedia Rp 1,2 juta" menyebutkan saldonya dengan tepat.
     *
     * Yang tertinggal bagi pemohon memang kalimat tanpa angka. Itu disengaja,
     * dan gantinya kalimat itu harus menyebut APA YANG BISA IA LAKUKAN --
     * sebab tanpa angkanya ia tidak punya cara menakar sendiri.
     */
    private function pesanSaldoKurang(
        User $user,
        PettyCashCeiling $plafon,
        float $dibutuhkan,
        bool $saatMengajukan = false,
    ): string {
        if ($this->kelayakan->canViewBalance($user)) {
            return sprintf(
                'Saldo kas kecil tidak cukup. Dibutuhkan Rp %s, tersedia Rp %s. Ajukan top up lebih dulu.',
                angka($dibutuhkan, 0),
                angka($this->saldoTersedia($plafon), 0),
            );
        }

        return $saatMengajukan
            ? 'Saldo kas kecil cabang ini belum cukup untuk seluruh claim yang dipilih. '
                . 'Kurangi claim pada formulir ini, atau ajukan lagi setelah kas kecil cabang diisi kembali.'
            : 'Saldo kas kecil cabang ini tidak lagi mencukupi dokumen ini. '
                . 'Hubungi pemegang kas kecil cabang Anda -- kas kecilnya perlu diisi kembali lebih dulu.';
    }

    private function assertDalamTransaksi(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException(
                'Perpindahan uang kas kecil hanya boleh dikerjakan di dalam transaksi database.'
            );
        }
    }
}
