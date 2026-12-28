<!DOCTYPE html>
<html lang="{{ $bahasa ?? 'id' }}">
<head>
    <meta charset="UTF-8">
    <title>{{ trans('journal_voucher_print.title', [], $bahasa ?? 'id') }} {{ $voucher->voucher_number }}</title>

    <style>
        {{--
            Gaya cetakan FPU dipakai apa adanya, BUKAN disalin -- sama seperti
            cetakan Petty Cash. Nama kelasnya sudah umum: header, info-card,
            item-table, section-title, tidak ada satu pun yang khusus FPU.

            Salinan 340 baris CSS akan sama hari ini dan berbeda tahun depan:
            satu tepi tabel dirapikan di FPU, dan cetakan ini tertinggal tanpa
            ada yang menyadarinya. Kalau suatu hari cetakan ini memang harus
            berbeda, saat itulah berkas gayanya sendiri dibuat.
        --}}
        @include('pdf.partials.cash-advance-styles')
    </style>
</head>

<body>
    @include('pdf.partials.journal-voucher-body')
</body>
</html>
