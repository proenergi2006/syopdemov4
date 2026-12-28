<?php

namespace App\Exports;

use App\Services\OtherPayment\OtherPaymentSourceRegistry;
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
| Export Excel Other Payment
|--------------------------------------------------------------------------
| Tata letaknya mengikuti export FPU dan Claim supaya ketiganya terbaca
| dengan kebiasaan yang sama:
|
| - Satu baris per RINCIAN. Voucher tanpa rincian tetap ditulis satu baris
|   supaya tidak diam-diam hilang dari laporan.
| - Kolom milik voucher (nomor, tanggal, cabang, department, total, status)
|   di-merge vertikal sepanjang baris rinciannya, jadi satu voucher tetap
|   terbaca sebagai satu kesatuan.
|
| DOKUMEN SUMBER IKUT, di dua tempat sekaligus dan itu disengaja:
|
| - Kolom "Dokumen Sumber" tingkat voucher memuat SELURUH nomornya -- satu
|   Other Payment bisa mencairkan beberapa FPU, Claim, atau Petty Cash
|   sekaligus, dan yang membaca laporan perlu melihat semuanya tanpa harus
|   menelusuri baris rincian.
| - Kolom "Dokumen Baris" tingkat rincian menyebut dokumen asal baris itu
|   sendiri. Pada voucher campuran, satu-satunya cara mengetahui nominal mana
|   milik dokumen mana.
|
| Sumbernya dibaca dari sourcesRiwayat(), BUKAN sources(): voucher yang
| ditolak atau dibatalkan sudah melepaskan seluruh sumbernya, dan justru
| voucher itu yang paling sering ditanyakan.
|
| Judul kolom mengikuti locale aktif lewat file lang other_payment_messages.
|--------------------------------------------------------------------------
*/
/*
| WithStrictNullComparison wajib ada. Tanpa itu fromArray() PhpSpreadsheet
| memakai perbandingan longgar (0 == null) sehingga setiap sel bernilai 0
| ditulis sebagai sel KOSONG, bukan angka 0.
*/
class OtherPaymentExport implements FromArray, WithHeadings, WithEvents, WithTitle, WithStrictNullComparison
{
    protected const COLUMN_COUNT = 19;

    /** Kolom milik voucher (1 = A). Kolom 9-15 adalah data rincian. */
    protected const DOCUMENT_LEVEL_COLUMNS = [1, 2, 3, 4, 5, 6, 7, 8, 16, 17, 18, 19];

    /** Kolom bernilai uang -> format ribuan, tetap numerik agar bisa di-SUM. */
    protected const MONEY_COLUMNS = ['M', 'N', 'P'];

    protected $data;

    /** @var array<int, array{start:int, end:int}> */
    protected array $mergeRanges = [];

    protected int $lastRow = 1;

    public function __construct($otherPayments)
    {
        $this->data = $otherPayments;
    }

    public function title(): string
    {
        return __('other_payment_messages.export.sheet_title');
    }

    public function headings(): array
    {
        $c = 'other_payment_messages.export.columns.';

        return [
            __($c . 'no'),
            __($c . 'other_payment_number'),
            __($c . 'date'),
            __($c . 'branch'),
            __($c . 'department'),
            __($c . 'document_type'),
            __($c . 'source_documents'),
            __($c . 'notes'),
            __($c . 'item_date'),
            __($c . 'item_description'),
            __($c . 'item_category'),
            __($c . 'item_qty'),
            __($c . 'item_unit_price'),
            __($c . 'item_amount'),
            __($c . 'item_source_document'),
            __($c . 'total_amount'),
            __($c . 'status'),
            __($c . 'accurate_number'),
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

            $sumber = $voucher->sourcesRiwayat ?? collect();

            $date = $this->formatDate($voucher->date ?? null);
            $branch = $this->formatBranch($voucher);
            $department = $this->formatDepartment($voucher);
            $jenis = $this->formatJenisDokumen($sumber);
            $nomorSumber = $this->formatNomorSumber($sumber);
            $notes = $this->formatText($voucher->notes ?? null);
            $total = $this->formatMoney($voucher->total_amount ?? 0);
            $status = $this->formatText($voucher->status ?? null);
            $accurate = $this->formatText($voucher->accurate_number ?? null);
            $createdBy = $this->formatText($voucher->creator->name ?? null);

            /*
            | Nomor dokumen sumber per BARIS, dipetakan sekali di muka.
            |
            | other_payment_items.other_payment_source_id menunjuk ke baris
            | sumbernya; mencarinya ulang di dalam perulangan rincian berarti
            | satu penelusuran per baris pada voucher yang bisa memuat puluhan.
            */
            $petaSumber = [];

            foreach ($sumber as $satu) {
                $petaSumber[(int) $satu->id] = trim((string) $satu->source_number);
            }

            $items = $voucher->items ?? collect();

            if ($items->isEmpty()) {
                $rows[] = [
                    $sequence,
                    $voucher->other_payment_number ?? '-',
                    $date,
                    $branch,
                    $department,
                    $jenis,
                    $nomorSumber,
                    $notes,
                    null,
                    __('other_payment_messages.export.no_item'),
                    null,
                    null,
                    null,
                    null,
                    null,
                    $total,
                    $status,
                    $accurate,
                    $createdBy,
                ];

                $rowIndex++;
            } else {
                foreach ($items as $item) {
                    $idSumber = (int) ($item->other_payment_source_id ?? 0);

                    $rows[] = [
                        $sequence,
                        $voucher->other_payment_number ?? '-',
                        $date,
                        $branch,
                        $department,
                        $jenis,
                        $nomorSumber,
                        $notes,
                        $this->formatDate($item->item_date ?? null),
                        $this->formatText($item->description ?? null),
                        $this->formatText($item->category ?? null),

                        /*
                        | Qty dikembalikan sebagai angka, bukan teks: baris
                        | rincian voucher sering dijumlahkan di Excel oleh yang
                        | mencocokkannya dengan dokumen sumber.
                        */
                        $item->qty !== null ? (float) $item->qty : null,
                        $this->formatMoney($item->unit_price ?? 0),
                        $this->formatMoney($item->amount ?? 0),
                        $this->formatText($petaSumber[$idSumber] ?? null),
                        $total,
                        $status,
                        $accurate,
                        $createdBy,
                    ];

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
            return '-';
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
     * Jenis dokumen yang dicairkan voucher ini.
     *
     * Satu voucher wajib satu jenis, jadi biasanya satu nilai. Tetap ditulis
     * sebagai himpunan unik alih-alih mengambil yang pertama: aturan itu
     * ditegakkan saat menyimpan, dan laporan yang menyembunyikan
     * pelanggarannya membuat data rusak terlihat baik-baik saja.
     */
    protected function formatJenisDokumen($sumber): string
    {
        $jenis = [];

        /*
        | LABELNYA, bukan kodenya. Kolom ini dibaca orang di Excel, dan
        | "PETTY_CASH" adalah nama yang hanya berlaku di dalam kode.
        |
        | Petanya dibaca dari registry, sama dengan yang dipakai layar --
        | menyalinnya ke sini berarti kolom Excel dan kolom di layar suatu
        | hari menyebut jenis yang sama dengan dua nama berbeda.
        */
        $registry = app(OtherPaymentSourceRegistry::class);

        foreach ($sumber as $satu) {
            $kode = trim((string) ($satu->document_type ?? ''));

            if ($kode === '') {
                continue;
            }

            $label = $registry->labelUntukTampilan($kode);

            if (! in_array($label, $jenis, true)) {
                $jenis[] = $label;
            }
        }

        return $jenis !== [] ? implode(', ', $jenis) : '-';
    }

    /**
     * Seluruh nomor dokumen sumber, dipisah koma.
     */
    protected function formatNomorSumber($sumber): string
    {
        $nomor = [];

        foreach ($sumber as $satu) {
            $satuNomor = trim((string) ($satu->source_number ?? ''));

            if ($satuNomor !== '') {
                $nomor[] = $satuNomor;
            }
        }

        return $nomor !== [] ? implode(', ', $nomor) : '-';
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
                | Merge kolom milik voucher sepanjang baris rinciannya.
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
                    | No, nomor voucher, tanggal, tanggal rincian, qty,
                    | status -> tengah.
                    */
                    foreach ([1, 2, 3, 9, 12, 17] as $column) {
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
                    'F' => 18,
                    'G' => 30,
                    'H' => 28,
                    'I' => 13,
                    'J' => 34,
                    'K' => 22,
                    'L' => 8,
                    'M' => 16,
                    'N' => 18,
                    'O' => 26,
                    'P' => 18,
                    'Q' => 14,
                    'R' => 18,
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
