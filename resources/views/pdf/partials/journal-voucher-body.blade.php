{{--
    Badan cetakan Jurnal Umum.

    Susunannya mengikuti cetakan FPU dan Petty Cash sampai urutan bloknya:
    kepala, kartu informasi, rincian, terbilang, catatan, tanda tangan, kaki,
    lampiran. Yang berbeda hanya isi rinciannya -- dokumen ini merinci DUA
    BARIS JURNAL, debit dan kredit, bukan daftar barang atau claim.

    DUA BAHASA sejak 21 Des 2026, menurut $bahasa yang dikirim pemanggilnya
    ('id' atau 'en'). Terjemahannya diambil dengan trans(..., $bahasaCetak),
    BUKAN dengan __(): yang kedua mengikuti locale aplikasi, sehingga cetakan
    yang diminta berbahasa Inggris akan keluar separuh Indonesia pada akun
    yang locale-nya Indonesia.

    Blok PHP di bawah ikut ke sini, bukan tinggal di pembungkusnya: di sanalah
    penolongnya didefinisikan, dan tiap include punya lingkupnya sendiri
    sehingga penolong bernama sama pada dokumen lain tidak saling menimpa.
--}}
@php
    /*
    |--------------------------------------------------------------------------
    | Cetakan Jurnal Umum
    |--------------------------------------------------------------------------
    | Kolom tanda tangannya dua: "Dibuat Oleh" dan "Disetujui Oleh", memakai
    | blok yang sama dengan FPU, Realisasi, Claim, Petty Cash, dan Perdin --
    | dengan label yang dititipkan, karena cetakan ini bisa berbahasa Inggris.
    |--------------------------------------------------------------------------
    */

    /*
    | Bakunya DIHITUNG LEBIH DULU, baru diperiksa.
    |
    | Bentuk ringkas "in_array($bahasa ?? 'id', ...) ? $bahasa : 'id'" terlihat
    | benar dan tidak: kalau $bahasa memang tidak dikirim, yang diperiksa
    | adalah 'id' -- lolos -- lalu yang DIPAKAI tetap $bahasa yang null, dan
    | trans() dengan locale null jatuh ke locale aplikasi. Pada akun
    | berbahasa Inggris, cetakan yang tidak menyebut bahasa sama sekali
    | keluar seluruhnya berbahasa Inggris, bukan Indonesia seperti yang
    | dimaksud baris ini.
    */
    $bahasaCetak = $bahasa ?? 'id';
    $bahasaCetak = in_array($bahasaCetak, ['id', 'en'], true) ? $bahasaCetak : 'id';

    $teks = static fn (string $kunci, array $ganti = []): string =>
        (string) trans('journal_voucher_print.' . $kunci, $ganti, $bahasaCetak);

    $rupiah = static fn ($value): string =>
        'Rp ' . angka((float) $value, 0);

    $tanggal = static fn ($value): string =>
        $value ? \Carbon\Carbon::parse($value)->format('d/m/Y') : '-';

    $tanggalJam = static fn ($value): string =>
        $value ? \Carbon\Carbon::parse($value)->format('d/m/Y H:i') : '-';

    $cabang = $voucher->branchData
        ? trim(($voucher->branchData->inisial_cabang ?? '-') . ' - ' . ($voucher->branchData->nama_cabang ?? '-'))
        : ($voucher->branch ?: '-');

    $department = $voucher->departmentData
        ? trim(($voucher->departmentData->kode ?? '-') . ' - ' . ($voucher->departmentData->nama ?? '-'))
        : '-';

    $nilai = (float) ($voucher->total_amount ?? 0);

    /*
    | Akun ditulis "nomor - nama", dan namanya boleh kosong tanpa merusak
    | barisnya: yang menentukan di Accurate adalah nomornya.
    */
    $akun = static function (?string $nomor, ?string $nama): string {
        $nomor = trim((string) $nomor);
        $nama = trim((string) $nama);

        if ($nomor === '' && $nama === '') {
            return '-';
        }

        return $nama !== '' ? ($nomor . ' - ' . $nama) : $nomor;
    };
@endphp

    {{-- ============================================================
         HEADER
         ============================================================ --}}
    <div class="header">
        <table class="header-table">
            <tr>
                <td style="width: 42%;">
                    <img
                        src="{{ public_path('logo-proenergi.png') }}"
                        class="company-logo"
                        alt="PT Pro Energi"
                    >
                </td>

                <td style="width: 58%;">
                    <div class="document-title">
                        {{ $teks('title') }}
                    </div>

                    <div class="document-subtitle">
                        {!! $teks('subtitle') !!}
                    </div>

                    <div class="document-number">
                        {{ $voucher->voucher_number ?? '-' }}
                    </div>
                </td>
            </tr>
        </table>
    </div>

    {{-- ============================================================
         INFORMASI DOKUMEN
         ============================================================ --}}
    <div class="info-card">
        <div class="info-card-title">{{ $teks('info_title') }}</div>

        <table class="info-table">
            <tr>
                <td class="info-label">{{ $teks('number') }}</td>
                <td class="info-separator">:</td>
                <td class="info-value">{{ $voucher->voucher_number ?? '-' }}</td>

                <td class="info-label">{{ $teks('date') }}</td>
                <td class="info-separator">:</td>
                <td class="info-value">{{ $tanggal($voucher->date) }}</td>
            </tr>

            <tr>
                <td class="info-label">{{ $teks('branch') }}</td>
                <td class="info-separator">:</td>
                <td class="info-value">{{ $cabang }}</td>

                <td class="info-label">{{ $teks('department') }}</td>
                <td class="info-separator">:</td>
                <td class="info-value">{{ $department }}</td>
            </tr>

            <tr>
                <td class="info-label">{{ $teks('document_type') }}</td>
                <td class="info-separator">:</td>
                <td class="info-value">{{ $jenisLabel ?: '-' }}</td>

                <td class="info-label">{{ $teks('source_document') }}</td>
                <td class="info-separator">:</td>
                <td class="info-value">{{ $voucher->source_number ?: '-' }}</td>
            </tr>

            <tr>
                <td class="info-label">{{ $teks('requester') }}</td>
                <td class="info-separator">:</td>
                <td class="info-value">
                    {{ $voucher->submitter->name ?? $voucher->creator->name ?? '-' }}
                </td>

                <td class="info-label">{{ $teks('status') }}</td>
                <td class="info-separator">:</td>
                <td class="info-value">{{ $voucher->status ?? '-' }}</td>
            </tr>

            {{--
                Nomor Accurate ikut dicetak kalau vouchernya memang sudah
                berdiri di sana. Yang memegang kertas ini sering harus
                mencocokkannya dengan pembukuan, dan tanpa nomor itu ia harus
                mencarinya satu per satu berdasarkan tanggal dan nominal.
            --}}
            @if (!empty($voucher->accurate_number))
                <tr>
                    <td class="info-label">{{ $teks('accurate_number') }}</td>
                    <td class="info-separator">:</td>
                    <td class="info-value" colspan="4">{{ $voucher->accurate_number }}</td>
                </tr>
            @endif
        </table>
    </div>

    {{-- ============================================================
         RINCIAN JURNAL
         ============================================================
         Dua baris, debit dan kredit, dengan nominal yang sama besar.

         Urutannya debit lebih dulu, sama dengan yang dikirim ke Accurate
         dan sama dengan yang tampil di layar. Kertas yang membalik urutan
         itu akan membuat yang mencocokkannya berhenti sejenak setiap kali.
         ============================================================ --}}
    <div class="section-title">{{ $teks('detail_title') }}</div>

    <table class="item-table">
        <thead>
            <tr>
                <th class="item-no">{{ $teks('col_no') }}</th>
                <th>{{ $teks('col_account') }}</th>
                <th style="width: 15%;">{{ $teks('col_position') }}</th>
                <th class="item-amount">{{ $teks('col_amount') }}</th>
            </tr>
        </thead>

        <tbody>
            <tr>
                <td class="item-no">1</td>
                <td>{{ $akun($voucher->debit_account_no, $voucher->debit_account_name) }}</td>
                <td>{{ $teks('debit') }}</td>
                <td class="item-amount nowrap">{{ $rupiah($nilai) }}</td>
            </tr>

            <tr>
                <td class="item-no">2</td>
                <td>{{ $akun($voucher->credit_account_no, $voucher->credit_account_name) }}</td>
                <td>{{ $teks('credit') }}</td>
                <td class="item-amount nowrap">{{ $rupiah($nilai) }}</td>
            </tr>

            <tr class="total-row">
                <td colspan="3" class="text-right">{{ $teks('total') }}</td>
                <td class="item-amount nowrap">{{ $rupiah($nilai) }}</td>
            </tr>
        </tbody>
    </table>

    <div class="terbilang-box">
        <span class="terbilang-label">{{ $teks('say') }}</span> {{ $terbilang }}
    </div>

    {{--
        Dokumen yang dijurnal.

        Nilai jurnal ini tidak bisa diketik siapa pun -- ia selalu sama dengan
        nominal dokumen sumbernya. Karena itu asal usulnya ikut dicetak:
        tanpa blok ini, yang memeriksa hanya melihat satu angka tanpa tahu
        dari mana datangnya.
    --}}
    @if (!empty($sumber))
        <div class="section-title">{{ $teks('source_title') }}</div>

        <table class="item-table">
            <thead>
                <tr>
                    <th style="width: 24%;">{{ $teks('col_number') }}</th>
                    <th class="item-date">{{ $teks('col_date') }}</th>
                    <th>{{ $teks('col_subject') }}</th>
                    <th class="item-amount">{{ $teks('col_amount') }}</th>
                </tr>
            </thead>

            <tbody>
                <tr>
                    <td>{{ $sumber['number'] ?: '-' }}</td>
                    <td class="item-date">{{ $tanggal($sumber['date'] ?? null) }}</td>
                    <td>
                        {{ $sumber['subject'] ?: '-' }}

                        @if (!empty($sumber['requester']))
                            <div style="color: #555;">
                                {{ $teks('source_requester', ['name' => $sumber['requester']]) }}
                            </div>
                        @endif
                    </td>
                    <td class="item-amount nowrap">{{ $rupiah($sumber['total_amount'] ?? 0) }}</td>
                </tr>
            </tbody>
        </table>

        @if (!empty($sumber['basis_from']) && !empty($sumber['basis_to']))
            <div style="margin-top: 4px; color: #555; font-size: 9px;">
                {!! $teks('basis_period', [
                    'from' => $tanggal($sumber['basis_from']),
                    'to' => $tanggal($sumber['basis_to']),
                ]) !!}
            </div>
        @endif
    @endif

    @if (!empty($voucher->notes))
        <div class="notes-box">
            <div class="notes-label">{{ $teks('notes') }}</div>
            <div>{{ $voucher->notes }}</div>
        </div>
    @endif

    {{--
        Blok tanda tangan dipakai bersama FPU, Realisasi, Claim, Petty Cash,
        dan Perdin. Ia memakai $requester, $approvers, dan $tanggalJam dari
        lingkup ini; label kolomnya dititipkan lewat $teksTtd karena cetakan
        ini bisa berbahasa Inggris, sedangkan keempat cetakan lain tidak.
    --}}
    @include('pdf.partials.signatures', [
        'teksTtd' => [
            'prepared' => $teks('prepared_by'),
            'requester' => $teks('requester_role'),
            'approved' => $teks('approved_by'),
            'approver' => $teks('approver_role'),
            'empty' => $teks('no_approval'),
        ],
    ])

    <div class="footer">
        {{ $teks('footer', ['waktu' => now()->format('d/m/Y H:i')]) }}
    </div>

    {{--
        Bukti dari dokumen sumbernya, bila pencetaknya memintanya digabung.
        Tanpa permintaan itu, variabelnya kosong dan partial ini tidak
        menghasilkan satu halaman pun.
    --}}
    @include('pdf.partials.attachments')
