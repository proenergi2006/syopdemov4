<?php

namespace App\Services\ApprovalFlow;

use App\Models\FundRequestTransactionCategory;
use App\Models\PermissionModule;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/*
|--------------------------------------------------------------------------
| Daftar jenis dokumen Approval Flow
|--------------------------------------------------------------------------
| Sumber datanya adalah permission_modules yang kolom approval_document_type
| -nya terisi. Tidak ada daftar jenis dokumen yang ditulis di kode.
|
| Menambah jenis dokumen baru cukup mengisi approval_document_type,
| approval_document_label, dan approval_uses_area_matrix pada permission
| module terkait -- tanpa mengubah controller maupun frontend.
|--------------------------------------------------------------------------
*/
class ApprovalDocumentTypeService
{
    /**
     * Cache satu request. Daftar ini dibaca berkali-kali dalam sekali
     * pemanggilan API (normalisasi, label, module, aturan area).
     *
     * @var Collection<int, PermissionModule>|null
     */
    private ?Collection $cache = null;

    /**
     * Seluruh jenis dokumen yang aktif, terurut seperti daftar module.
     *
     * @return Collection<int, PermissionModule>
     */
    public function all(): Collection
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        return $this->cache = PermissionModule::query()
            ->approvalDocumentType()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * Membuang hasil cache. Dipakai setelah daftar module berubah.
     */
    public function flush(): void
    {
        $this->cache = null;
    }

    /**
     * Mencari module berdasarkan kode jenis dokumen, tanpa membedakan
     * huruf besar/kecil -- 'vendor', 'Vendor', dan 'VENDOR' sama saja.
     */
    public function find(?string $documentType): ?PermissionModule
    {
        $needle = strtoupper(trim((string) $documentType));

        if ($needle === '') {
            return null;
        }

        return $this->all()->first(
            fn(PermissionModule $module) => strtoupper(
                trim((string) $module->approval_document_type),
            ) === $needle,
        );
    }

    /**
     * Mengembalikan kode baku sebagaimana tersimpan pada master.
     *
     * @throws ValidationException bila jenis dokumen tidak terdaftar.
     */
    public function normalize(?string $documentType): string
    {
        $module = $this->find($documentType);

        if (!$module) {
            throw ValidationException::withMessages([
                'document_type' => [
                    'Jenis dokumen approval flow tidak valid.',
                ],
            ]);
        }

        return (string) $module->approval_document_type;
    }

    /**
     * Label tampilan. Kode yang tidak terdaftar dikembalikan apa adanya
     * supaya data lama tetap terbaca, bukan berubah menjadi kosong.
     */
    public function label(?string $documentType): string
    {
        $module = $this->find($documentType);

        if ($module) {
            return (string) (
                $module->approval_document_label
                ?: $module->name
            );
        }

        return trim((string) $documentType) ?: '-';
    }

    /**
     * Code permission_modules untuk jenis dokumen tersebut.
     *
     * @throws ValidationException bila jenis dokumen belum dipetakan.
     */
    public function permissionModuleCode(?string $documentType): string
    {
        $module = $this->find($documentType);

        if (!$module) {
            throw ValidationException::withMessages([
                'permission_module_id' => [
                    'Module untuk jenis dokumen tersebut belum dikonfigurasi.',
                ],
            ]);
        }

        return (string) $module->code;
    }

    /**
     * Apakah flow jenis dokumen ini dibedakan per area + department.
     *
     * Dokumen seperti ini (PR, FPU) wajib mengisi Area dan Department, dan
     * daftar step-nya tidak boleh digabung antar-flow karena tiap flow
     * berdiri sendiri.
     */
    public function usesAreaMatrix(?string $documentType): bool
    {
        return (bool) $this->find($documentType)?->approval_uses_area_matrix;
    }

    /**
     * Apakah flow jenis dokumen ini juga dibedakan per keterangan transaksi.
     *
     * Berlaku untuk FPU. Penentunya kolom
     * permission_modules.approval_uses_transaction_category, bukan pemeriksaan
     * jenis dokumen di dalam kode.
     */
    public function usesTransactionCategory(?string $documentType): bool
    {
        return (bool) $this->find($documentType)?->approval_uses_transaction_category;
    }

    /**
     * Apakah alur jenis dokumen ini dibedakan per JENIS DOKUMEN SUMBER.
     *
     * Berlaku untuk modul yang merangkum dokumen lain: Other Payment
     * (FPU / Claim / Petty Cash) dan Jurnal Umum (Top Up Petty Cash).
     *
     * Penentunya kolom permission_modules.approval_uses_source_type. Selama
     * MATI, pencocokan alur tidak menyentuh kriteria ini sama sekali --
     * itulah sebabnya menaikkan kolomnya tidak mengubah alur yang berjalan.
     */
    public function usesSourceType(?string $documentType): bool
    {
        return (bool) $this->find($documentType)?->approval_uses_source_type;
    }

    /*
    |--------------------------------------------------------------------------
    | Bolehkah alur jenis dokumen ini memakai penyetuju "Pemohon"
    |--------------------------------------------------------------------------
    | DARI CONFIG, BUKAN DARI SAKELAR DI permission_modules -- dan bedanya
    | dengan usesSourceType() di atas disengaja.
    |
    | Sakelar di basis data menyatakan pilihan admin: "modul ini SEDANG
    | membedakan alurnya per jenis sumber". Yang ini menyatakan kemampuan
    | kodenya: "generator modul ini TAHU cara mencairkan step pemohon". Yang
    | kedua tidak boleh bisa dinyalakan dari layar -- menyalakannya pada modul
    | yang generatornya tidak mengenal tipe ini hanya menghasilkan dokumen
    | yang ditolak saat diajukan, jauh dari layar tempat sakelarnya ditekan.
    |--------------------------------------------------------------------------
    */
    public function supportsRequesterApprover(?string $documentType): bool
    {
        $kode = strtoupper(trim((string) $documentType));

        if ($kode === '') {
            return false;
        }

        $daftar = config('approval_flow.requester_approver_document_types', []);

        return in_array($kode, is_array($daftar) ? $daftar : [], true);
    }

    /**
     * Daftar jenis dokumen sumber yang boleh dipilih untuk jenis dokumen ini.
     *
     * Dibaca dari config modulnya sendiri lewat peta di
     * config/approval_flow.php -- tidak ada daftar yang ditulis di sini.
     * Modul yang tidak merangkum dokumen lain mengembalikan array kosong,
     * dan layar cukup menyembunyikan kolomnya.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function sourceTypeOptions(?string $documentType): array
    {
        $module = $this->find($documentType);

        if (!$module) {
            return [];
        }

        $kode = strtoupper(trim((string) $module->approval_document_type));

        $jalur = config('approval_flow.source_document_types.' . $kode);

        if (!is_string($jalur) || $jalur === '') {
            return [];
        }

        $daftar = config($jalur);

        if (!is_array($daftar)) {
            return [];
        }

        $hasil = [];

        foreach ($daftar as $kodeSumber => $setelan) {
            $kodeSumber = strtoupper(trim((string) $kodeSumber));

            if ($kodeSumber === '') {
                continue;
            }

            $label = is_array($setelan) ? ($setelan['label'] ?? null) : null;

            $hasil[] = [
                'value' => $kodeSumber,
                'label' => is_string($label) && $label !== '' ? $label : $kodeSumber,
            ];
        }

        return $hasil;
    }

    /**
     * Memeriksa kode jenis sumber yang dikirim layar.
     *
     * Kosong dikembalikan sebagai NULL -- itu nilai sah, artinya "berlaku
     * untuk semua jenis sumber", dan itulah keadaan seluruh alur lama.
     *
     * @throws ValidationException bila kodenya tidak terdaftar pada modul itu.
     */
    public function normalizeSourceType(?string $documentType, ?string $sourceType): ?string
    {
        $kode = strtoupper(trim((string) $sourceType));

        if ($kode === '') {
            return null;
        }

        $sah = array_column($this->sourceTypeOptions($documentType), 'value');

        if (!in_array($kode, $sah, true)) {
            throw ValidationException::withMessages([
                'source_document_type' => [
                    'Jenis dokumen sumber tidak terdaftar pada jenis dokumen ini.',
                ],
            ]);
        }

        return $kode;
    }

    /**
     * Label tampilan jenis sumber. Kode yang tidak terdaftar dikembalikan apa
     * adanya, supaya alur lama tetap terbaca alih-alih berubah jadi kosong.
     */
    public function sourceTypeLabel(?string $documentType, ?string $sourceType): ?string
    {
        $kode = strtoupper(trim((string) $sourceType));

        if ($kode === '') {
            return null;
        }

        foreach ($this->sourceTypeOptions($documentType) as $pilihan) {
            if ($pilihan['value'] === $kode) {
                return $pilihan['label'];
            }
        }

        return $kode;
    }

    /**
     * Bentuk ringkas untuk dropdown di frontend.
     *
     * @return array<int, array<string, mixed>>
     */
    public function toOptions(): array
    {
        return $this->all()
            ->map(fn(PermissionModule $module) => [
                'value' => (string) $module->approval_document_type,
                'label' => (string) (
                    $module->approval_document_label
                    ?: $module->name
                ),
                'module_code' => (string) $module->code,
                'module_id' => (int) $module->id,
                'uses_area_matrix' => (bool) $module->approval_uses_area_matrix,
                'uses_transaction_category'
                => (bool) $module->approval_uses_transaction_category,
                'uses_source_type'
                => (bool) $module->approval_uses_source_type,

                /*
                | Bolehkah step di alur ini memakai penyetuju "Pemohon".
                |
                | Dari config, bukan dari sakelar admin -- ia menyatakan
                | kemampuan generator modulnya, bukan pilihan siapa pun. Layar
                | memakainya untuk menyembunyikan pilihan yang akan ditolak
                | server, bukan sebagai satu-satunya penjaga.
                */
                'supports_requester_approver'
                => $this->supportsRequesterApprover($module->approval_document_type),

                /*
                | Isi dropdown "Berlaku untuk sumber". Kosong untuk modul yang
                | tidak merangkum dokumen lain -- layar menyembunyikan
                | kolomnya, bukan menampilkan dropdown tanpa pilihan.
                */
                'source_types' => $this->sourceTypeOptions(
                    $module->approval_document_type,
                ),

                /*
                | Daftar keterangan transaksi milik siapa yang boleh dipilih.
                |
                | Tanpa ini layar menawarkan SELURUH master -- termasuk
                | keterangan transaksi milik Claim pada flow FPU, yang tidak
                | akan pernah cocok dengan dokumen mana pun.
                */
                'transaction_category_document_type'
                => FundRequestTransactionCategory::documentTypeForModule(
                    $module->approval_document_type,
                ),
            ])
            ->values()
            ->all();
    }
}
