<?php

namespace App\Exports;

use App\Services\JournalVoucher\JournalVoucherSourceRegistry;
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
| Export Excel Jurnal Umum
|--------------------------------------------------------------------------
| Tata letaknya mengikuti export FPU dan Claim, tetapi apa yang menjadi
| "rincian" di sini berbeda, dan itu perlu diterangkan.
|
| Jurnal Umum TIDAK punya rincian sendiri: isinya dua baris akun, debit dan
| kredit, dengan nominal yang sama besar. Keduanya karena itu menjadi KOLOM
| tingkat voucher, bukan dua baris -- menuliskannya sebagai dua baris akan
| menggandakan setiap nominal di laporan dan membuat SUM apa pun salah dua
| kali lipat.
|
| Yang menjadi baris rincian adalah DOKUMEN DASAR dokumen sumbernya. Satu
| Top Up Petty Cash menanggung beberapa dokumen Petty Cash, dan nomor-nomor
| itulah yang dicari orang ketika membuka laporan ini -- bukan nomor akun.
|
| Nama relasi dan nama kolomnya tidak ditulis di sini: seluruhnya datang dari
| JournalVoucherSourceRegistry::barisDokumen(), yang membacanya dari
| config/journal_voucher.php. Jenis dokumen sumber kedua kelak cukup menyebut
| relasinya di config, tanpa menyentuh berkas ini.
|
| Judul kolom mengikuti locale aktif lewat file lang journal_voucher_messages.
|--------------------------------------------------------------------------
*/
/*
| WithStrictNullComparison wajib ada. Tanpa itu fromArray() PhpSpreadsheet
| memakai perbandingan longgar (0 == null) sehingga setiap sel bernilai 0
| ditulis sebagai sel KOSONG, bukan angka 0.
*/
class JournalVoucherExport implements FromArray, WithHeadings, WithEvents, WithTitle, WithStrictNullComparison
{
    protected const COLUMN_COUNT = 19;

    /** Kolom milik voucher (1 = A). Kolom 12-14 adalah dokumen dasarnya. */
    protected const DOCUMENT_LEVEL_COLUMNS = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 15, 16, 17, 18, 19];

    /** Kolom bernilai uang -> format ribuan, tetap numerik agar bisa di-SUM. */
    protected const MONEY_COLUMNS = ['H', 'N', 'O'];

    protected $data;

    protected JournalVoucherSourceRegistry $registry;

    /** @var array<int, array{start:int, end:int}> */
    protected array $mergeRanges = [];

    protected int $lastRow = 1;

    public function __construct($vouchers, JournalVoucherSourceRegistry $registry)
    {
        $this->data = $vouchers;
        $this->registry = $registry;
    }

    public function title(): string
    {
        return __('journal_voucher_messages.export.sheet_title');
    }

    public function headings(): array
    {
        $c = 'journal_voucher_messages.export.columns.';

        return [
            __($c . 'no'),
            __($c . 'voucher_number'),
            __($c . 'date'),
            __($c . 'branch'),
            __($c . 'department'),
            __($c . 'document_type'),
            __($c . 'source_number'),
            __($c . 'source_amount'),
            __($c . 'basis_period'),
            __($c . 'debit_account'),
            __($c . 'credit_account'),
            __($c . 'basis_number'),
            __($c . 'basis_date'),
            __($c . 'basis_amount'),
            __($c . 'total_amount'),
            __($c . 'status'),
            __($c . 'accurate_number'),
            __($c . 'notes'),
            __($c . 'created_by'),
        ];
    }

    public function array(): array
    {
        $rows = [];
        $rowIndex = 2; // baris 1 dipakai heading
        $sequence = 1;

        foreach ($this->data as $voucher) {
            $startRow = $rowIndex;

            $kode = (string) $voucher->document_type;
            $sumber = $voucher->sumberDokumen ?? null;

            $kepala = [
                $sequence,
                $voucher->voucher_number ?? '-',
                $this->formatDate($voucher->date ?? null),
                $this->formatBranch($voucher),
                $this->formatDepartment($voucher),
                $this->registry->has($kode) ? $this->registry->label($kode) : $this->formatText($kode),
                $this->formatText($voucher->source_number ?? null),
                $this->formatMoney($voucher->source_amount ?? 0),
                $this->formatPeriode($sumber),
                $this->formatAkun($voucher->debit_account_no ?? null, $voucher->debit_account_name ?? null),
                $this->formatAkun($voucher->credit_account_no ?? null, $voucher->credit_account_name ?? null),
            ];

            $ekor = [
                $this->formatMoney($voucher->total_amount ?? 0),
                $this->formatText($voucher->status ?? null),
                $this->formatText($voucher->accurate_number ?? null),
                $this->formatText($voucher->notes ?? null),
                $this->formatText($voucher->creator->name ?? null),
            ];

            $dasar = $sumber !== null
                ? $this->registry->barisDokumen($kode, $sumber)
                : [];

            if ($dasar === []) {
                $rows[] = array_merge($kepala, [
                    __('journal_voucher_messages.export.no_basis'),
                    null,
                    null,
                ], $ekor);

                $rowIndex++;
            } else {
                foreach ($dasar as $satu) {
                    $rows[] = array_merge($kepala, [
                        $this->formatText($satu['number'] ?? null),
                        $this->formatDate($satu['date'] ?? null),
                        $this->formatMoney($satu['amount'] ?? 0),
                    ], $ekor);

                    $rowIndex++;
                }
            }

            $endRow = $rowIndex - 1;

            if ($endRow > $startRow) {
                $this->mergeRanges[] = [
                    'start' => $startRow,
                    'end' => $endRow,
                ];
            }

            $sequence++;
        }

        $this->lastRow = max($rowIndex - 1, 1);

        return $rows;
    }

    /*
    |--------------------------------------------------------------------------
    | Formatter
    |--------------------------------------------------------------------------
    */

    protected function formatDate($date): string
    {
        if (empty($date)) {
            return '-';
        }

        try {
            return \Carbon\Carbon::parse($date)->format('d/m/Y');
        } catch (\Throwable $e) {
            return (string) $date;
        }
    }

    protected function formatText($value): string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : '-';
    }

    /*
    | Dikembalikan sebagai angka, bukan string "Rp ...", supaya selnya tetap
    | numerik dan bisa langsung di-SUM. Tampilannya diatur lewat number format
    | pada registerEvents().
    */
    protected function formatMoney($value): float
    {
        return round((float) $value, 2);
    }

    protected function formatBranch($voucher): string
    {
        $branch = $voucher->branchData ?? null;

        if (! $branch) {
            /*
            | Cadangannya kolom branch pada vouchernya sendiri -- inisial
            | cabang yang disimpan saat voucher dibuat. Cabang yang sudah
            | dihapus dari master tetap terbaca, bukan menjadi tanda hubung.
            */
            return $this->formatText($voucher->branch ?? null);
        }

        $parts = array_filter([
            $branch->inisial_cabang ?? null,
            $branch->nama_cabang ?? null,
        ]);

        return $parts ? implode(' - ', $parts) : '-';
    }

    protected function formatDepartment($voucher): string
    {
        $department = $voucher->departmentData ?? null;

        if (! $department) {
            return '-';
        }

        $parts = array_filter([
            $department->kode ?? null,
            $department->nama ?? null,
        ]);

        return $parts ? implode(' - ', $parts) : '-';
    }

    /**
     * Akun ditulis "nomor - nama", sama seperti di cetakan PDF-nya.
     *
     * Namanya boleh kosong tanpa merusak selnya: yang menentukan di Accurate
     * adalah nomornya.
     */
    protected function formatAkun($nomor, $nama): string
    {
        $nomor = trim((string) $nomor);
        $nama = trim((string) $nama);

        if ($nomor === '' && $nama === '') {
            return '-';
        }

        return $nama !== '' ? ($nomor . ' - ' . $nama) : $nomor;
    }

    /**
     * Periode dasar dokumen sumbernya, "dd/mm/yyyy - dd/mm/yyyy".
     *
     * Dokumen sumber yang lahir sebelum kolom periodenya ada menjawab tanda
     * hubung, bukan separuh rentang: separuh rentang terbaca seolah-olah
     * batasnya memang hanya satu sisi.
     */
    protected function formatPeriode($sumber): string
    {
        if ($sumber === null) {
            return '-';
        }

        $dari = $sumber->basis_from ?? null;
        $sampai = $sumber->basis_to ?? null;

        if (empty($dari) || empty($sampai)) {
            return '-';
        }

        return $this->formatDate($dari) . ' - ' . $this->formatDate($sampai);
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
                | Merge kolom milik voucher sepanjang baris dokumen dasarnya.
                */
                foreach ($this->mergeRanges as $range) {
                    foreach (self::DOCUMENT_LEVEL_COLUMNS as $column) {
                        $letter = Coordinate::stringFromColumnIndex($column);

                        $sheet->mergeCells(
                            $letter . $range['start'] . ':' . $letter . $range['end'],
                        );
                    }
                }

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

                    /*
                    | No, nomor voucher, tanggal, periode, tanggal dokumen
                    | dasar, status -> tengah.
                    */
                    foreach ([1, 2, 3, 9, 13, 16] as $column) {
                        $letter = Coordinate::stringFromColumnIndex($column);

                        $sheet->getStyle($letter . $bodyStart . ':' . $letter . $lastRow)
                            ->getAlignment()
                            ->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    }

                    /*
                    | Kolom uang -> kanan + pemisah ribuan, tetap numerik supaya
                    | bisa langsung dijumlahkan di Excel.
                    */
                    foreach (self::MONEY_COLUMNS as $letter) {
                        $range = $letter . $bodyStart . ':' . $letter . $lastRow;

                        $sheet->getStyle($range)->getAlignment()
                            ->setHorizontal(Alignment::HORIZONTAL_RIGHT);

                        $sheet->getStyle($range)->getNumberFormat()
                            ->setFormatCode('#,##0.00');
                    }
                }

                /*
                | Lebar kolom ditetapkan manual. Auto-size meleset jauh karena
                | ada sel yang di-merge dan sel multi-baris.
                */
                $widths = [
                    'A' => 6,
                    'B' => 24,
                    'C' => 13,
                    'D' => 24,
                    'E' => 24,
                    'F' => 20,
                    'G' => 26,
                    'H' => 18,
                    'I' => 22,
                    'J' => 30,
                    'K' => 30,
                    'L' => 26,
                    'M' => 15,
                    'N' => 18,
                    'O' => 18,
                    'P' => 14,
                    'Q' => 18,
                    'R' => 28,
                    'S' => 22,
                ];

                foreach ($widths as $column => $width) {
                    $sheet->getColumnDimension($column)->setWidth($width);
                }

                $sheet->freezePane('A2');

                if ($lastRow >= 2) {
                    $sheet->setAutoFilter('A1:' . $lastColumn . $lastRow);
                }
            },
        ];
    }
}
