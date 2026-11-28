@extends('pdf.layout')

@section('content')
    <h1 class="billing-recap-title">SURAT TAGIHAN<br>IURAN PEMELIHARAAN KEBERSIHAN LINGKUNGAN (IPKL) PERUMAHAN DUTA INDAH RESIDANCE</h1>
    @if ($unit)
        <table class="billing-unit-meta">
            <tbody>
                <tr>
                    <td class="label">ID Unit</td>
                    <td class="value">{{ $unit->id }}</td>
                    <td class="label">Klaster</td>
                    <td class="value">{{ $unit->cluster?->name ?: '-' }}</td>
                </tr>
                <tr>
                    <td class="label">No. VA</td>
                    <td class="value">{{ $unit->va_number ?: '-' }}</td>
                    <td class="label">Penghuni/Pemilik Unit</td>
                    <td class="value">{{ $residentName ?: '-' }}</td>
                </tr>
                <tr>
                    <td class="label">Alamat</td>
                    <td colspan="3">{{ $address ?: '-' }}</td>
                </tr>
                <tr>
                    <td class="label">Biaya IPKL Berjalan</td>
                    <td colspan="3">{{ $currentClusterRate !== null ? 'Rp '.number_format($currentClusterRate, 0, ',', '.') : '-' }}</td>
                </tr>
            </tbody>
        </table>
    @endif
    <p class="billing-intro">Berdasarkan catatan kami, Bapak/Ibu/Sdr/i. mempunyai tagihan IPKL sebagai berikut:</p>
    <table class="billing-recap-table">
        <thead><tr><th>No.</th><th>Umur Tunggakan</th><th>Periode</th><th>Keterangan</th><th class="right">Pokok</th><th class="right">Denda</th><th class="right">Total</th><th>Ket.</th></tr></thead>
        <tbody>
            @foreach ($billings as $billing)
                @php($detail = $penaltyDetails[$billing->id])
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $detail['overdue_months'] }} bulan</td>
                    <td>{{ sprintf('%04d-%02d', $billing->year, $billing->month) }}</td>
                    <td>{{ $billing->description ?: '-' }}</td>
                    <td class="right">Rp {{ number_format($detail['principal_amount'], 0, ',', '.') }}</td>
                    <td class="right">Rp {{ number_format($detail['penalty_amount'], 0, ',', '.') }}</td>
                    <td class="right">Rp {{ number_format($detail['total_amount'], 0, ',', '.') }}</td>
                    <td>{{ $billing->status->name ?? '-' }}</td>
                </tr>
            @endforeach
            <tr class="billing-grand-total">
                <th colspan="4" class="right">TOTAL KESELURUHAN</th>
                <th class="right">Rp {{ number_format($grandTotals['principal_amount'], 0, ',', '.') }}</th>
                <th class="right">Rp {{ number_format($grandTotals['penalty_amount'], 0, ',', '.') }}</th>
                <th class="right">Rp {{ number_format($grandTotals['total_amount'], 0, ',', '.') }}</th>
                <th></th>
            </tr>
        </tbody>
    </table>

    <section class="billing-notes">
        <h2>CATATAN</h2>
        <ol>
            <li>Pembayaran tagihan tersebut di atas sangat membantu kami dalam upaya meningkatkan keamanan, kenyamanan, dan kebersihan lingkungan. Tagihan memiliki tanggal jatuh tempo setiap tanggal <strong>10 setiap bulannya</strong>.</li>
            <li>Kami mengucapkan terima kasih apabila Bapak/Ibu/Saudara dapat menyelesaikan pembayaran paling lambat <strong>7 (tujuh) hari sejak tanggal surat pemberitahuan ini diterbitkan</strong>.</li>
            <li>Pembayaran dapat dilakukan melalui Virtual Account (VA) berikut: <strong>{{ $unit?->va_number ?: '-' }}</strong>.</li>
            <li>Apabila tagihan tidak dibayarkan hingga melewati tanggal jatuh tempo, pengelola berhak memasang stiker bertuliskan <strong>"IPKL MENUNGGAK"</strong> pada jendela kaca rumah sebagai penanda tunggakan. Selama tunggakan belum diselesaikan, petugas lapangan tidak berkewajiban memberikan layanan khusus, meliputi:
                <ul>
                    <li>Layanan keamanan, termasuk bantuan pembukaan pintu pagar masuk dan keluar.</li>
                    <li>Layanan kebersihan, khususnya pengangkutan sampah harian rumah tangga.</li>
                </ul>
            </li>
            <li>Surat tagihan Iuran Pemeliharaan dan Kebersihan Lingkungan (IPKL) ini diterbitkan secara otomatis melalui sistem komputerisasi sehingga tidak memerlukan tanda tangan basah.</li>
            <li>Apabila terdapat perbedaan atau ketidaksesuaian catatan pembayaran, Bapak/Ibu/Saudara dapat menghubungi pihak Estate Management, petugas keamanan (Security), atau petugas terkait dengan melampirkan bukti pembayaran yang sah untuk dilakukan pengecekan dan penyesuaian data.</li>
        </ol>
        <p class="billing-issued">Diterbitkan secara otomatis oleh sistem pada tanggal {{ $printDate }}.</p>
        <h2 class="billing-confirmation-title">INFORMASI DAN KONFIRMASI DATA</h2>
        <p>Mohon melakukan konfirmasi apabila alamat yang tercantum pada surat tagihan ini tidak sesuai dengan alamat atau data tempat tinggal saat ini. Untuk informasi dan pembaruan data lebih lanjut, Bapak/Ibu dapat menghubungi Kantor Estate Management melalui nomor <strong>{{ $adminNumber }}</strong>.</p>
    </section>
@endsection
