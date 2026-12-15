{{--
    Badan cetakan Petty Cash.

    Susunannya mengikuti cetakan FPU, sampai urutan bloknya: kepala, kartu
    informasi, rincian, terbilang, catatan, tanda tangan, kaki, lampiran.
    Yang berbeda hanya isi rinciannya -- FPU merinci barang yang akan
    dibeli, dokumen ini merinci CLAIM YANG SUDAH DIBAYARKAN.

    Blok PHP di bawah ikut ke sini, bukan tinggal di pembungkusnya: di
    sanalah penolongnya didefinisikan, dan tiap include punya lingkupnya
    sendiri sehingga penolong bernama sama pada dokumen lain tidak saling
    menimpa.
--}}
@php
    /*
    |--------------------------------------------------------------------------
    | Cetakan Petty Cash
    |--------------------------------------------------------------------------
    | Bahasa Indonesia saja, tanpa pilihan bahasa -- dokumen internal, sama
    | seperti cetakan FPU.
    |
    | Kolom tanda tangannya dua: "Dibuat Oleh" dan "Disetujui Oleh", memakai
    | blok yang sama dengan FPU, Realisasi, Claim, dan Perdin.
    |--------------------------------------------------------------------------
    */

    $rupiah = static fn ($value): string =>
        'Rp ' . angka((float) $value, 0);

    $tanggal = static fn ($value): string =>
        $value ? \Carbon\Carbon::parse($value)->format('d/m/Y') : '-';

    $tanggalJam = static fn ($value): string =>
        $value ? \Carbon\Carbon::parse($value)->format('d/m/Y H:i') : '-';

    $cabang = $pettyCash->branchData
        ? trim(($pettyCash->branchData->inisial_cabang ?? '-') . ' - ' . ($pettyCash->branchData->nama_cabang ?? '-'))
        : ($pettyCash->branch ?: '-');

    $department = $pettyCash->departmentData
        ? trim(($pettyCash->departmentData->kode ?? '-') . ' - ' . ($pettyCash->departmentData->nama ?? '-'))
        : '-';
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
                        Petty Cash
                    </div>

                    <div class="document-subtitle">
                        Petty Cash &middot; Pembayaran Claim dari Kas Kecil
                    </div>

                    <div class="document-number">
                        {{ $pettyCash->petty_cash_number ?? '-' }}
                    </div>
                </td>
            </tr>
        </table>
    </div>

    {{-- ============================================================
         INFORMASI DOKUMEN
         ============================================================ --}}
    <div class="info-card">
        <div class="info-card-title">Informasi Petty Cash</div>

        <table class="info-table">
            <tr>
                <td class="info-label">Nomor Petty Cash</td>
                <td class="info-separator">:</td>
                <td class="info-value">{{ $pettyCash->petty_cash_number ?? '-' }}</td>

                <td class="info-label">Tanggal</td>
                <td class="info-separator">:</td>
                <td class="info-value">{{ $tanggal($pettyCash->date) }}</td>
            </tr>

            <tr>
                <td class="info-label">Cabang</td>
                <td class="info-separator">:</td>
                <td class="info-value">{{ $cabang }}</td>

                <td class="info-label">Department</td>
                <td class="info-separator">:</td>
                <td class="info-value">{{ $department }}</td>
            </tr>

            <tr>
                {{--
                    Pemohon claimnya, BUKAN pembuat dokumennya. Sejak PIC boleh
                    mewakilkan, keduanya bisa orang yang berbeda -- dan yang
                    uangnya diambil adalah yang pertama.
                --}}
                <td class="info-label">Pemohon Claim</td>
                <td class="info-separator">:</td>
                <td class="info-value">
                    {{ $pettyCash->claimRequester->name ?? '-' }}
                </td>

                <td class="info-label">Jumlah Claim</td>
                <td class="info-separator">:</td>
                <td class="info-value">{{ count($rincian) }} claim</td>
            </tr>

            <tr>
                <td class="info-label">Dibuat Oleh</td>
                <td class="info-separator">:</td>
                <td class="info-value">
                    {{ $pettyCash->submitter->name ?? $pettyCash->creator->name ?? '-' }}
                </td>

                <td class="info-label">Status</td>
                <td class="info-separator">:</td>
                <td class="info-value">{{ $pettyCash->status ?? '-' }}</td>
            </tr>

            <tr>
                <td class="info-label">Perihal</td>
                <td class="info-separator">:</td>
                <td class="info-value" colspan="4">{{ $pettyCash->subject ?? '-' }}</td>
            </tr>
        </table>
    </div>

    {{-- ============================================================
         RINCIAN CLAIM
         ============================================================
         Satu baris satu claim, bukan satu baris satu item claim.

         Yang dipertanggungjawabkan dokumen ini adalah claim sebagai
         dokumen: nomornya sudah disetujui dan nominalnya sudah tetap.
         Memecahnya kembali menjadi item akan membuat cetakan ini bersaing
         dengan cetakan claimnya sendiri, dan dua kertas yang merinci hal
         yang sama dengan jumlah baris berbeda adalah awal pertanyaan yang
         tidak perlu.
         ============================================================ --}}
    <div class="section-title">Rincian Claim</div>

    <table class="item-table">
        <thead>
            <tr>
                <th class="item-no">No</th>
                <th class="item-date">Tanggal</th>
                <th>Nomor &amp; Perihal Claim</th>
                <th>Keterangan Transaksi</th>
                <th class="item-amount">Nominal</th>
            </tr>
        </thead>

        <tbody>
            @forelse ($rincian as $index => $baris)
                <tr>
                    <td class="item-no">{{ $index + 1 }}</td>
                    <td class="item-date">{{ $tanggal($baris['date']) }}</td>
                    <td>
                        {{ $baris['number'] }}

                        @if (!empty($baris['subject']))
                            <div style="color: #555;">{{ $baris['subject'] }}</div>
                        @endif
                    </td>
                    <td>{{ $baris['category'] ?: '-' }}</td>
                    <td class="item-amount nowrap">{{ $rupiah($baris['amount']) }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="5" class="text-center" style="padding: 14px;">
                        Tidak ada claim pada dokumen ini.
                    </td>
                </tr>
            @endforelse

            <tr class="total-row">
                <td colspan="4" class="text-right">Total Pembayaran</td>
                <td class="item-amount nowrap">{{ $rupiah($totalAmount) }}</td>
            </tr>
        </tbody>
    </table>

    <div class="terbilang-box">
        <span class="terbilang-label">Terbilang:</span> {{ $terbilang }}
    </div>

    @if (!empty($pettyCash->notes))
        <div class="notes-box">
            <div class="notes-label">Catatan</div>
            <div>{{ $pettyCash->notes }}</div>
        </div>
    @endif

    {{--
        Penerimaan uang, bukan pencairan.

        Yang mengakhiri dokumen ini adalah PEMOHONNYA SENDIRI yang menyatakan
        uangnya sudah ia terima dari kas kecil -- bukan pemegang kas yang
        mengeluarkannya. Karena itu yang dicatat di sini "siapa yang
        menerima", dan itulah yang dicetak.
    --}}
    @if (!empty($pettyCash->received_at))
        <div class="notes-box">
            <div class="notes-label">Penerimaan Uang</div>
            <div>
                Diterima pada {{ $tanggalJam($pettyCash->received_at) }}
                oleh {{ $pettyCash->receiver->name ?? '-' }}.
                @if (!empty($pettyCash->receipt_notes))
                    {{ $pettyCash->receipt_notes }}
                @endif
            </div>
        </div>
    @endif

    {{--
        Blok tanda tangan dipakai bersama FPU, Realisasi, Claim, dan Perdin.
        Memakai $requester, $approvers, dan $tanggalJam dari lingkup berkas ini.
    --}}
    @include('pdf.partials.signatures')

    <div class="footer">
        Dokumen ini dicetak dari sistem SYOP pada {{ now()->format('d/m/Y H:i') }} WIB.
    </div>

    {{--
        Lampiran claim-claimnya, bila pencetaknya memintanya digabung. Tanpa
        permintaan itu, variabelnya kosong dan partial ini tidak menghasilkan
        satu halaman pun.
    --}}
    @include('pdf.partials.attachments')
