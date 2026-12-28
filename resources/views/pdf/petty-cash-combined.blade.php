{{--
    Cetakan gabungan: rangkuman petty cash beserta claim-claim yang
    dirangkumnya.

    SUSUNANNYA SELALU SAMA -- rangkuman di atas, claim-claimnya menyusul
    sesuai urutan pemasangannya di formulir. Lihat PettyCashPrintComposer.

    Berdiri sendiri, bukan menumpang pdf/petty-cash.blade.php: badan cetakan
    petty cash dipakai juga sendirian, dan menambahkan daftar blok padanya
    membuatnya melayani dua bentuk sekaligus.

    Gaya kedua dokumen dimuat berdampingan. Banyak nama kelasnya sama, dan
    itu aman: aturannya memang identik, jadi yang mana pun yang menang
    hasilnya sama. Gaya petty cash sendiri memang gaya FPU -- lihat
    keterangan di pdf/petty-cash.blade.php.
--}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>{{ $judul }}</title>

    <style>
        @include('pdf.partials.cash-advance-styles')
        @include('pdf.partials.claim-styles')

        /*
        | Pemisah antar dokumen.
        |
        | Memakai elemen tersendiri, bukan page-break-after pada dokumen
        | sebelumnya: tiap badan dokumen dipakai juga sendirian, dan
        | menambahkan pemutus halaman padanya akan melahirkan satu halaman
        | kosong di belakang setiap cetakan tunggal.
        */
        .gabung-pemisah {
            page-break-before: always;
        }
    </style>
</head>

<body>
    {{--
        Rangkumannya. Lampirannya dititipkan lewat include ini supaya ia
        tidak mengambil yang kebetulan ada di lingkup luar -- yaitu milik
        claim yang menyusul di bawah.
    --}}
    @include('pdf.partials.petty-cash-body', [
        'attachmentPages' => $attachmentPages,
        'attachmentOthers' => $attachmentOthers,
    ])

    @foreach ($blokClaim as $blok)
        <div class="gabung-pemisah"></div>

        @include('pdf.partials.' . $blok['body'], $blok['data'])
    @endforeach
</body>
</html>
