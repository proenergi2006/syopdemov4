<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Petty Cash {{ $pettyCash->petty_cash_number }}</title>

    <style>
        {{--
            Gaya cetakan FPU dipakai apa adanya, BUKAN disalin.

            Permintaannya memang "ikuti tampilan FPU". Salinan 340 baris CSS
            akan sama hari ini dan berbeda tahun depan: satu tepi tabel
            dirapikan di FPU, dan cetakan ini tertinggal tanpa ada yang
            menyadarinya. Nama kelasnya pun sudah umum -- header, info-card,
            item-table, section-title -- tidak ada satu pun yang khusus FPU.

            Kalau suatu hari cetakan ini memang harus berbeda, saat itulah
            berkas gayanya sendiri dibuat. Bukan sebelumnya.
        --}}
        @include('pdf.partials.cash-advance-styles')
    </style>
</head>

<body>
    @include('pdf.partials.petty-cash-body')
</body>
</html>
