<?php

namespace App\Exports;

use App\Models\PettyCashCeiling;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/*
|--------------------------------------------------------------------------
| Export Excel Buku Mutasi Kas Kecil
|--------------------------------------------------------------------------
| Satu baris per MUTASI, urutannya sama persis dengan yang terbaca di layar:
| terbaru di atas. Berkas yang urutannya terbalik dari layarnya memaksa yang
| membacanya mencocokkan baris satu per satu sebelum percaya keduanya sama.
|
| Cabang, department, dan plafon DIULANG di tiap baris, tidak di-merge.
| Berbeda dengan export dokumen yang merge-nya hanya menutupi beberapa baris
| rincian, di sini nilainya sama sepanjang seluruh berkas -- satu merge
| sepanjang ribuan baris membuat saringan Excel jadi menyesatkan, karena sel
| gabungannya tetap terlihat membentang walau barisnya tinggal tiga.
|
| DOKUMEN TERHUBUNG IKUT lewat kolom Dokumen: nomor dokumen di balik tiap
| mutasi, bukan reference_id-nya. Angka id sendirian tidak berarti apa-apa
| bagi yang membaca laporan.
|
| Judul kolom mengikuti locale aktif lewat file lang
| petty_cash_ceiling_messages.
|--------------------------------------------------------------------------
*/
/*
| WithStrictNullComparison wajib ada. Tanpa itu fromArray() PhpSpreadsheet
| memakai perbandingan longgar (0 == null) sehingga setiap sel bernilai 0
| ditulis sebagai sel KOSONG, bukan angka 0 -- dan nol pada buku mutasi
| adalah angka yang justru harus terbaca.
*/
class PettyCashCeilingLedgerExport implements FromArray, WithHeadings, WithEvents, WithTitle, WithStrictNullComparison
{
    protected const COLUMN_COUNT = 11;

    /** Kolom bernilai uang -> format ribuan, tetap numerik agar bisa di-SUM. */
    protected const MONEY_COLUMNS = ['D', 'I', 'J'];

    protected int $lastRow = 1;

    /**
     * @param  \Illuminate\Support\Collection|array  $mutasi  baris buku mutasi
     * @param  array<string, string|null>  $nomor  peta "type#id" -> nomor dokumen
     */
    public function __construct(
        protected PettyCashCeiling $plafon,
        protected $mutasi,
        protected array $nomor = [],
    ) {
    }

    public function title(): string
    {
        return __('petty_cash_ceiling_messages.export.sheet_title');
    }

    public function headings(): array
    {
        $c = 'petty_cash_ceiling_messages.export.columns.';

        return [
            __($c . 'no'),
            __($c . 'branch'),
            __($c . 'department'),
            __($c . 'ceiling_amount'),
            __($c . 'date'),
            __($c . 'type'),
            __($c . 'document'),
            __($c . 'notes'),
            __($c . 'amount'),
            __($c . 'balance_after'),
            __($c . 'created_by'),
        ];
    }

    public function array(): array
    {
        $rows = [];
        $urut = 1;

        $cabang = $this->formatBranch();
        $department = $this->formatDepartment();
        $plafon = $this->formatMoney($this->plafon->ceiling_amount ?? 0);

        foreach ($this->mutasi as $m) {
            $rows[] = [
                $urut++,
                $cabang,
                $department,
                $plafon,
                $this->formatDateTime($m->created_at ?? null),
                $this->formatJenis($m->entry_type ?? null),
                $this->formatDokumen($m),
                $this->formatText($m->notes ?? null),

                /*
                | Nominalnya ditulis bertanda, persis seperti tersimpan:
                | pencairan negatif, pengisian positif. Menulisnya sebagai
                | angka mutlak akan membuat kolomnya tidak bisa dijumlahkan
                | menjadi saldo.
                */
                $this->formatMoney($m->amount ?? 0),

                $this->formatMoney($m->balance_after ?? 0),
                $this->formatText($m->created_by ?? null),
            ];
        }

        $this->lastRow = count($rows) + 1;

        return $rows;
    }

    /*
    |--------------------------------------------------------------------------
    | Formatter
    |--------------------------------------------------------------------------
    */

    protected function formatDateTime($nilai): string
    {
        if (empty($nilai)) {
            return '-';
        }

        try {
            return \Carbon\Carbon::parse($nilai)->format('d/m/Y H:i');
        } catch (\Throwable $e) {
            return (string) $nilai;
        }
    }

    protected function formatText($nilai): string
    {
        $nilai = trim((string) $nilai);

        return $nilai !== '' ? $nilai : '-';
    }

    /*
    | Dikembalikan sebagai angka, bukan string "Rp ...", supaya selnya tetap
    | numerik dan bisa langsung di-SUM. Tampilannya diatur lewat number format
    | pada registerEvents().
    */
    protected function formatMoney($nilai): float
    {
        return round((float) $nilai, 2);
    }

    /**
     * Nama jenis mutasi.
     *
     * Jenis yang belum punya terjemahan ditulis apa adanya, sama dengan
     * perilaku layarnya: kode mentah masih terbaca, sel kosong tidak.
     */
    protected function formatJenis($kode): string
    {
        $kode = trim((string) $kode);

        if ($kode === '') {
            return '-';
        }

        $kunci = 'petty_cash_ceiling_messages.export.types.' . $kode;
        $hasil = __($kunci);

        return $hasil === $kunci ? $kode : $hasil;
    }

    /**
     * Nomor dokumen di balik satu mutasi.
     *
     * Petanya disusun controller sekali untuk seluruh baris lewat
     * PettyCashLedgerService::referenceNumbers(). Mutasi tanpa dokumen --
     * saldo awal dan penyesuaian manual -- memang tidak punya nomor.
     */
    protected function formatDokumen($m): string
    {
        $kunci = ($m->reference_type ?? '') . '#' . ($m->reference_id ?? '');

        return $this->formatText($this->nomor[$kunci] ?? null);
    }

    protected function formatBranch(): string
    {
        $cabang = $this->plafon->branchData ?? null;

        if (! $cabang) {
            return '-';
        }

        $bagian = array_filter([
            $cabang->inisial_cabang ?? null,
            $cabang->nama_cabang ?? null,
        ]);

        return $bagian ? implode(' - ', $bagian) : '-';
    }

    protected function formatDepartment(): string
    {
        $department = $this->plafon->departmentData ?? null;

        if (! $department) {
            return '-';
        }

        $bagian = array_filter([
            $department->kode ?? null,
            $department->nama ?? null,
        ]);

        return $bagian ? implode(' - ', $bagian) : '-';
    }

    /*
    |--------------------------------------------------------------------------
    | Styling
    |--------------------------------------------------------------------------
    */

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();

                $lastColumn = Coordinate::stringFromColumnIndex(self::COLUMN_COUNT);
                $lastRow = $this->lastRow;

                /*
                | Header.
                */
                $headerRange = 'A1:' . $lastColumn . '1';

                $sheet->getStyle($headerRange)->getFont()
                    ->setBold(true)
                    ->getColor()->setARGB('FFFFFFFF');

                $sheet->getStyle($headerRange)->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()->setARGB('FF4B4EDE');

                $sheet->getStyle($headerRange)->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                    ->setVertical(Alignment::VERTICAL_CENTER)
                    ->setWrapText(true);

                $sheet->getRowDimension(1)->setRowHeight(28);

                /*
                | Border seluruh tabel.
                */
                if ($lastRow >= 1) {
                    $tableRange = 'A1:' . $lastColumn . $lastRow;

                    $sheet->getStyle($tableRange)->getBorders()->getAllBorders()
                        ->setBorderStyle(Border::BORDER_THIN)
                        ->getColor()->setARGB('FFBFBFBF');

                    $sheet->getStyle($tableRange)->getAlignment()
                        ->setVertical(Alignment::VERTICAL_CENTER)
                        ->setWrapText(true);
                }

                if ($lastRow >= 2) {
                    $bodyStart = 2;

                    /* No, waktu, jenis -> tengah. */
                    foreach ([1, 5, 6] as $kolom) {
                        $huruf = Coordinate::stringFromColumnIndex($kolom);

                        $sheet->getStyle($huruf . $bodyStart . ':' . $huruf . $lastRow)
                            ->getAlignment()
                            ->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    }

                    /*
                    | Kolom uang -> kanan + pemisah ribuan, tetap numerik supaya
                    | bisa langsung dijumlahkan di Excel. Nominal memakai format
                    | bertanda kurung untuk negatif: pencairan harus terbaca
                    | sebagai uang keluar sekali lihat.
                    */
                    foreach (self::MONEY_COLUMNS as $huruf) {
                        $range = $huruf . $bodyStart . ':' . $huruf . $lastRow;

                        $sheet->getStyle($range)->getAlignment()
                            ->setHorizontal(Alignment::HORIZONTAL_RIGHT);

                        $sheet->getStyle($range)->getNumberFormat()
                            ->setFormatCode('#,##0.00;[Red](#,##0.00)');
                    }
                }

                /*
                | Lebar kolom ditetapkan manual. Auto-size meleset jauh karena
                | ada sel multi-baris.
                */
                $widths = [
                    'A' => 6,
                    'B' => 24,
                    'C' => 24,
                    'D' => 18,
                    'E' => 18,
                    'F' => 20,
                    'G' => 26,
                    'H' => 40,
                    'I' => 18,
                    'J' => 18,
                    'K' => 22,
                ];

                foreach ($widths as $kolom => $lebar) {
                    $sheet->getColumnDimension($kolom)->setWidth($lebar);
                }

                $sheet->freezePane('A2');

                if ($lastRow >= 2) {
                    $sheet->setAutoFilter('A1:' . $lastColumn . $lastRow);
                }
            },
        ];
    }
}
