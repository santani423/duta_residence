{{-- Kuitansi A4. Struk printer thermal memakai template tersendiri: pdf.kwitansi-thermal. --}}
@php
    $rupiah = fn ($value) => number_format((float) $value, 0, ',', '.');
    $company = $data['company'];
    $cancelled = ($data['status'] ?? null) === 'Dibatalkan';
    $bankName = config('payment.manual.bank_name');
    $accountNumber = config('payment.manual.account_number');
    $accountName = config('payment.manual.account_name');
    $via = $data['loket'] ? 'Loket '.$data['loket'] : (str_contains($data['method'], 'Transfer') ? 'Transfer' : $data['method']);
@endphp
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Kuitansi {{ $data['number'] }}</title>
    <style>
        @page { margin: 26px 32px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; line-height: 1.35; color: #000; margin: 0; }
        table { width: 100%; border-collapse: collapse; }
        .head td { vertical-align: middle; }
        .company { font-size: 13px; font-weight: bold; }
        .logo { width: 112px; max-height: 40px; object-fit: contain; }
        .title { font-size: 17px; font-weight: bold; text-align: center; padding: 8px 0 7px; }
        .rule { border-top: 2px solid #000; margin: 0 0 10px; }
        .info { margin-bottom: 11px; }
        .info td { padding: 2px 4px; vertical-align: top; }
        .info .label { width: 100px; font-weight: bold; }
        .info .colon { width: 8px; }
        .info .left { width: 50%; }
        .info .right { width: 50%; }
        .lines th { border: 1px solid #000; background: #ededed; padding: 5px 4px; font-size: 9px; text-align: center; }
        .lines td { border: 1px solid #888; padding: 4px; vertical-align: top; }
        .lines tr { page-break-inside: avoid; }
        .lines .type { width: 12%; }
        .lines .amount { width: 18%; }
        .lines .period { width: 24%; }
        .lines .penalty { width: 14%; }
        .lines .discount { width: 14%; }
        .lines .subtotal { width: 18%; }
        .right-align { text-align: right; white-space: nowrap; }
        .center { text-align: center; }
        .small { font-size: 8px; }
        .totals-notes { margin-top: 8px; page-break-inside: avoid; }
        .totals-notes > tbody > tr > td { vertical-align: top; }
        .notes-cell { width: 56%; padding: 2px 16px 0 4px; }
        .summary-cell { width: 44%; }
        .summary td { padding: 3px 5px; border-bottom: 1px solid #aaa; }
        .summary .grand td { border-top: 1.5px solid #000; border-bottom: 2px solid #000; font-size: 10px; font-weight: bold; }
        .note { margin: 0 0 7px; }
        .footer { margin-top: 13px; page-break-inside: avoid; }
        .footer td { vertical-align: bottom; }
        .bank { width: 58%; }
        .signature { width: 42%; text-align: center; }
        .signature-space { height: 42px; }
        .signature-name { font-weight: bold; }
        .stamp { border: 1.5px solid #000; padding: 3px 8px; font-weight: bold; }
        .printed { margin-top: 8px; text-align: center; font-size: 8px; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td><div class="company">{{ $company['name'] }}</div></td>
            <td style="width: 140px; text-align: right;">
                @if ($company['logo'])<img class="logo" src="{{ $company['logo'] }}" alt="">@endif
            </td>
        </tr>
    </table>
    <div class="title">KUITANSI</div>
    <div class="rule"></div>

    <table class="info">
        <tr>
            <td class="left"><table>
                <tr><td class="label">Kepada Yth,</td><td class="colon"></td><td><b>{{ $data['payer_name'] ?? $data['resident_name'] }}</b></td></tr>
                @if ($data['payer_name'] ?? null)<tr><td class="label">Atas Nama</td><td class="colon">:</td><td>{{ $data['resident_name'] }}</td></tr>@endif
                <tr><td class="label">Unit</td><td class="colon">:</td><td>{{ $data['unit_id'] }}</td></tr>
                <tr><td class="label">Perumahan</td><td class="colon">:</td><td>{{ $data['address'] }}</td></tr>
            </table></td>
            <td class="right"><table>
                <tr><td class="label">No. Kuitansi *</td><td class="colon">:</td><td><b>{{ $data['number'] }}</b></td></tr>
                <tr><td class="label">Tgl Pembayaran *</td><td class="colon">:</td><td>{{ $data['date']?->locale('id')->translatedFormat('d F Y') ?? '-' }}</td></tr>
                <tr><td class="label">Metode Bayar *</td><td class="colon">:</td><td>{{ $data['method'] }}</td></tr>
                <tr><td class="label">Via Bayar *</td><td class="colon">:</td><td>{{ $via }}</td></tr>
                <tr><td class="label">Kasir *</td><td class="colon">:</td><td>{{ $data['cashier'] ?: '-' }}</td></tr>
                <tr><td class="label">Status *</td><td class="colon">:</td><td>{{ $data['status'] }}</td></tr>
            </table></td>
        </tr>
    </table>

    <table class="lines">
        <thead>
            <tr>
                <th class="type">Jenis</th>
                <th class="amount right-align">Nominal Iuran</th>
                <th class="period">Periode Pembayaran</th>
                <th class="penalty right-align">Denda</th>
                <th class="discount right-align">Diskon</th>
                <th class="subtotal right-align">Subtotal</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($data['rows'] as $row)
                @php
                    $period = preg_match('/^\d{4}-\d{2}$/', (string) $row['period'])
                        ? \Carbon\Carbon::createFromFormat('Y-m', $row['period'])->locale('id')->translatedFormat('F Y')
                        : $row['period'];
                    $lineSubtotal = (float) $row['billed'] + (float) $row['penalty'] - (float) $row['discount'];
                @endphp
                <tr>
                    <td>{{ $row['type'] ?: '-' }}</td>
                    <td class="right-align">{{ $rupiah($row['billed']) }}</td>
                    <td class="center">{{ $period }}@if ($row['overdue_months']) <br><span class="small">({{ $row['overdue_months'] }} bln tunggakan)</span>@endif</td>
                    <td class="right-align">{{ $rupiah($row['penalty']) }}@if ($row['waived'] > 0)<br><span class="small">Keringanan {{ $rupiah($row['waived']) }}</span>@endif</td>
                    <td class="right-align">{{ $row['discount'] > 0 ? $rupiah($row['discount']) : '-' }}</td>
                    <td class="right-align">{{ $rupiah($lineSubtotal) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals-notes">
        <tr>
            <td class="notes-cell">
                <div class="note"><b>Catatan</b><br>Dikenakan denda keterlambatan apabila melebihi jatuh tempo.@if ($data['notes'])<br>{{ $data['notes'] }}@endif</div>
                @if ($bankName || $accountNumber || $accountName)
                    <div class="note">Pembayaran melalui transfer ke:<br><b>{{ $bankName ?: 'Bank' }} A.N. {{ $accountName ?: $company['name'] }}</b><br>No. rekening: <b>{{ $accountNumber ?: '-' }}</b></div>
                @endif
            </td>
            <td class="summary-cell">
                <table class="summary">
                    <tr><td>Subtotal *</td><td class="right-align">{{ $rupiah(collect($data['rows'])->sum('billed')) }}</td></tr>
                    <tr><td>Denda *</td><td class="right-align">{{ $rupiah($data['total_penalty']) }}</td></tr>
                    <tr><td>Diskon *</td><td class="right-align">{{ $rupiah($data['total_discount']) }}</td></tr>
                    <tr class="grand"><td>Grand Total *</td><td class="right-align">{{ $rupiah($data['grand_total']) }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="footer">
        <tr>
            <td class="bank small">
                @if ($data['balance_used'] > 0)<div>Dibayar dari saldo unit: {{ $rupiah($data['balance_used']) }}</div>@endif
                @if ($data['deposit'] > 0)<div>Kelebihan bayar masuk saldo unit: {{ $rupiah($data['deposit']) }}</div>@endif
            </td>
            <td class="signature">
                <div>Petugas penerima</div>
                <div class="signature-space">@if ($cancelled)<span class="stamp">DIBATALKAN</span>@endif</div>
                <div class="signature-name">( {{ $data['cashier'] ?: '........................' }} )</div>
            </td>
        </tr>
    </table>
    <div class="printed">Kuitansi ini sah sebagai bukti pembayaran. Dicetak {{ now()->format('d/m/Y H:i') }}.</div>
</body>
</html>
