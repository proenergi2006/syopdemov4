<?php

namespace App\Exports;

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
| Export Excel Petty Cash
|--------------------------------------------------------------------------
| Tata letaknya mengikuti export FPU, Claim, Other Payment, dan Jurnal Umum
| supaya kelimanya terbaca dengan kebiasaan yang sama:
|
| - Satu baris per CLAIM yang disusun dokumen ini. Petty Cash tanpa claim
|   tetap ditulis satu baris supaya tidak diam-diam hilang dari laporan.
| - Kolom milik dokumennya di-merge vertikal sepanjang baris claimnya, jadi
|   satu Petty Cash tetap terbaca sebagai satu kesatuan.
|
| DOKUMEN TERHUBUNG IKUT, dari dua arah:
|
| - KE BELAKANG: claim-claim yang menyusunnya, menjadi baris rinciannya.
|   Dibaca dari displayClaimLinks() -- yang belum dilepas, ditambah yang
|   dilepas OLEH penutupan dokumennya. Dokumen yang ditolak atau dibatalkan
|   karena itu tetap menyebut claim apa saja yang pernah ia pegang, dan
|   justru dokumen itulah yang paling sering ditanyakan.
|
| - KE DEPAN: nomor Other Payment yang mencairkannya dan nomor Top Up yang
|   mengganti uangnya. Keduanya dikirim controller lewat $terhubung, bukan
|   dibaca dari relasi: tautannya tidak berbentuk foreign key tunggal, dan
|   mencarinya di sini berarti dua kueri per baris laporan.
|
| Judul kolom mengikuti locale aktif lewat file lang petty_cash_messages.
|--------------------------------------------------------------------------
*/
/*
| WithStrictNullComparison wajib ada. Tanpa itu fromArray() PhpSpreadsheet
| memakai perbandingan longgar (0 == null) sehingga setiap sel bernilai 0
| ditulis sebagai sel KOSONG, bukan angka 0.
*/
class PettyCashExport implements FromArray, WithHeadings, WithEvents, WithTitle, WithStrictNullComparison
{
    protected const COLUMN_COUNT = 17;

    /** Kolom milik dokumennya (1 = A). Kolom 8-11 adalah data claim. */
    protected const DOCUMENT_LEVEL_COLUMNS = [1, 2, 3, 4, 5, 6, 7, 12, 13, 14, 15, 16, 17];

    /** Kolom bernilai uang -> format ribuan, tetap numerik agar bisa di-SUM. */
    protected const MONEY_COLUMNS = ['K', 'L'];

    protected $data;

    /**
     * Nomor dokumen lanjutan per id Petty Cash.
     *
     * @var array<int, array{other_payment?:array<int, string>, topup?:array<int, string>}>
     */
    protected array $terhubung;

    /** @var array<int, array{start:int, end:int}> */
    protected array $mergeRanges = [];

    protected int $lastRow = 1;

    public function __construct($pettyCashes, array $terhubung = [])
    {
        $this->data = $pettyCashes;
        $this->terhubung = $terhubung;
    }

    public function title(): string
    {
        return __('petty_cash_messages.export.sheet_title');
    }

    public function headings(): array
    {
        $c = 'petty_cash_messages.export.columns.';

        return [
            __($c . 'no'),
            __($c . 'petty_cash_number'),
            __($c . 'date'),
            __($c . 'branch'),
            __($c . 'department'),
            __($c . 'subject'),
            __($c . 'requester'),
            __($c . 'claim_number'),
            __($c . 'claim_date'),
            __($c . 'claim_subject'),
            __($c . 'claim_amount'),
            __($c . 'total_amount'),
            __($c . 'status'),
            __($c . 'received_at'),
            __($c . 'other_payment_number'),
            __($c . 'topup_number'),
            __($c . 'created_by'),
        ];
    }

    public function array(): array
    {
        $rows = [];
        $rowIndex = 2; // baris 1 dipakai heading
        $sequence = 1;

        foreach ($this->data as $pettyCash) {
            $startRow = $rowIndex;

            $lanjutan = $this->terhubung[(int) $pettyCash->getKey()] ?? [];

            $kepala = [
                $sequence,
                $pettyCash->petty_cash_number ?? '-',
                $this->formatDate($pettyCash->date ?? null),
                $this->formatBranch($pettyCash),
                $this->formatDepartment($pettyCash),
                $this->formatText($pettyCash->subject ?? null),

                /*
                | Pemohonnya: orang yang uangnya diganti dokumen ini. Bukan
                | yang mengetik formulirnya -- keduanya bisa berbeda, dan
                | itulah sebabnya claim_requester_id ada.
                */
                $this->formatText($pettyCash->claimRequester->name ?? null),
            ];

            $ekor = [
                $this->formatMoney($pettyCash->total_amount ?? 0),
                $this->formatText($pettyCash->status ?? null),
                $this->formatDate($pettyCash->received_at ?? null),
                $this->formatNomor($lanjutan['other_payment'] ?? null),
                $this->formatNomor($lanjutan['topup'] ?? null),
                $this->formatText($pettyCash->creator->name ?? null),
            ];

            $pasangan = $pettyCash->displayClaimLinks ?? collect();

            if ($pasangan->isEmpty()) {
                $rows[] = array_merge($kepala, [
                    __('petty_cash_messages.export.no_claim'),
                    null,
                    null,
                    null,
                ], $ekor);

                $rowIndex++;
            } else {
                foreach ($pasangan as $satu) {
                    $claim = $satu->claim ?? null;

                    $rows[] = array_merge($kepala, [
                        $this->formatText($claim->claim_number ?? null),
                        $this->formatDate($claim->date ?? null),
                        $this->formatText($claim->subject ?? null),

                        /*
                        | Nominal PASANGANNYA, bukan total claimnya. Satu claim
                        | bisa dipotong sebagian; yang membebani kas kecil ini
                        | adalah angka pada pasangannya.
                        */
                        $this->formatMoney($satu->amount ?? 0),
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

    /**
     * Nomor dokumen yang menarik petty cash ini, dari peta controller.
     *
     * Bentuknya daftar, bukan satu nilai. Indeks unik parsialnya memang hanya
     * mengizinkan satu yang aktif per arah, tetapi menulisnya sebagai daftar
     * membuat dokumen yang menembus aturan itu terlihat di laporan alih-alih
     * diam-diam hanya menampilkan yang pertama.
     *
     * @param  array<int, string>|string|null  $nomor
     */
    protected function formatNomor($nomor): string
    {
        $daftar = collect(is_array($nomor) ? $nomor : [$nomor])
            ->map(fn ($satu): string => trim((string) $satu))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return $daftar !== [] ? implode(', ', $daftar) : '-';
    }

    protected function formatBranch($dokumen): string
    {
        $branch = $dokumen->branchData ?? null;

        if (! $branch) {
            return $this->formatText($dokumen->branch ?? null);
        }

        $parts = array_filter([
            $branch->inisial_cabang ?? null,
            $branch->nama_cabang ?? null,
        ]);

        return $parts ? implode(' - ', $parts) : '-';
    }

    protected function formatDepartment($dokumen): string
    {
        $department = $dokumen->departmentData ?? null;

        if (! $department) {
            return '-';
        }

        $parts = array_filter([
            $department->kode ?? null,
            $department->nama ?? null,
        ]);

        return $parts ? implode(' - ', $parts) : '-';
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
                | Merge kolom milik dokumennya sepanjang baris claimnya.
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
                    | No, nomor dokumen, tanggal, tanggal claim, status,
                    | tanggal terima -> tengah.
                    */
                    foreach ([1, 2, 3, 9, 13, 14] as $column) {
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
                    'B' => 26,
                    'C' => 13,
                    'D' => 24,
                    'E' => 24,
                    'F' => 30,
                    'G' => 22,
                    'H' => 24,
                    'I' => 13,
                    'J' => 30,
                    'K' => 18,
                    'L' => 18,
                    'M' => 14,
                    'N' => 15,
                    'O' => 26,
                    'P' => 26,
                    'Q' => 22,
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
