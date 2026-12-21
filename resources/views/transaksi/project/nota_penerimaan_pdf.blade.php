<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Nota Penerimaan {{ $nota->nota_no }}</title>
    <style>
        @page { margin: 32px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #243247; }
        table { width: 100%; border-collapse: collapse; }
        .header td, .info td, .info th, .summary td, .summary th, .signatures td { border: 0; }
        .brand { width: 58%; vertical-align: middle; }
        .brand-content { width: auto; }
        .logo-cell { width: 82px; vertical-align: middle; }
        .logo { max-width: 70px; max-height: 65px; }
        .company-name { margin: 0; color: #17365d; font-size: 18px; }
        .muted { margin-top: 4px; color: #64748b; font-size: 10px; }
        .meta { vertical-align: middle; text-align: right; line-height: 1.8; }
        .accent { margin: 14px 0 18px; border-top: 3px solid #1e5b91; }
        .document-title { margin: 0 0 14px; color: #17365d; font-size: 16px; text-align: center; letter-spacing: 1px; }
        .info { margin-bottom: 18px; }
        .info th { width: 110px; color: #64748b; text-align: left; }
        .info td, .info th { padding: 5px 3px; }
        .details th { padding: 9px 7px; border: 1px solid #17365d; background: #17365d; color: #fff; }
        .details td { padding: 8px 7px; border: 1px solid #d5dde7; }
        .right { text-align: right; }
        .center { text-align: center; }
        .summary { width: 52%; margin: 14px 0 0 auto; }
        .summary th, .summary td { padding: 6px 4px; }
        .summary th { color: #64748b; text-align: right; }
        .grand-total th, .grand-total td { border-top: 2px solid #17365d; color: #17365d; font-size: 14px; font-weight: bold; }
        .signatures { margin-top: 48px; }
        .signatures td { width: 50%; text-align: center; line-height: 1.8; }
        .signature-line { display: block; margin: 42px auto 0; width: 190px; border-top: 1px solid #64748b; }
        .footer { margin-top: 28px; padding-top: 8px; border-top: 1px solid #d5dde7; color: #94a3b8; font-size: 9px; text-align: center; }
    </style>
</head>
<body>
    <table class="header">
        <tr>
            @if($logoPath)
                <td class="logo-cell"><img class="logo" src="{{ $logoPath }}" alt="Logo"></td>
            @endif
            <td class="brand">
                <h1 class="company-name">{{ $company->company_name ?? $nota->project->namaproject ?? 'Project' }}</h1>
                @if($company && $company->alamat)
                    <div class="muted">{{ $company->alamat }}</div>
                @endif
                <div class="muted">Project: {{ $nota->project->namaproject ?? '-' }}</div>
            </td>
            <td class="meta">
                <strong>No. Nota:</strong> {{ $nota->nota_no }}<br>
                <strong>Tanggal:</strong> {{ \Carbon\Carbon::parse($nota->tanggal)->format('d/m/Y') }}<br>
                <strong>Pembayaran:</strong> {{ ucfirst($nota->paymen_method) }}<br>
                <strong>Rekening:</strong> {{ $nota->rekening->namarek ?? '-' }}
            </td>
        </tr>
    </table>

    <div class="accent"></div>
    <h2 class="document-title">NOTA PENERIMAAN</h2>

    <table class="info">
        <tr>
            <th>Nama Transaksi</th>
            <td>{{ $nota->namatransaksi }}</td>
            <th style="width: 55px;">Status</th>
            <td>{{ strtoupper($nota->status) }}</td>
        </tr>
        @if($nota->customerToko)
            <tr>
                <th>Customer</th>
                <td colspan="3">{{ $nota->customerToko->nama_lengkap }}</td>
            </tr>
        @endif
    </table>

    <table class="details">
        <thead>
            <tr>
                <th class="center" style="width: 35px;">No</th>
                <th style="width: 75px;">Kode</th>
                <th>Deskripsi</th>
                <th class="right" style="width: 60px;">Qty</th>
                <th class="right" style="width: 105px;">Nominal</th>
                <th class="right" style="width: 105px;">Total</th>
            </tr>
        </thead>
        <tbody>
            @forelse($details as $index => $transaction)
                <tr>
                    <td class="center">{{ $index + 1 }}</td>
                    <td>{{ $transaction->kodeTransaksi->kodetransaksi ?? '-' }}</td>
                    <td>{{ $transaction->description }}</td>
                    <td class="right">{{ number_format((float) $transaction->jml, 2, ',', '.') }}</td>
                    <td class="right">Rp {{ number_format((float) $transaction->nominal, 0, ',', '.') }}</td>
                    <td class="right">Rp {{ number_format((float) $transaction->total, 0, ',', '.') }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="center">Tidak ada detail transaksi.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <table class="summary">
        <tr>
            <th>Subtotal</th>
            <td class="right">Rp {{ number_format((float) $nota->subtotal, 0, ',', '.') }}</td>
        </tr>
        <tr class="grand-total">
            <th>Total Penerimaan</th>
            <td class="right">Rp {{ number_format((float) $nota->total, 0, ',', '.') }}</td>
        </tr>
    </table>

    <table class="signatures">
        <tr>
            <td>
                Diterima oleh,
                <span class="signature-line"></span>
            </td>
            <td>
                Diserahkan oleh,
                <span class="signature-line">{{ $nota->namauser }}</span>
            </td>
        </tr>
    </table>

    <div class="footer">Dokumen dicetak dari Solar System ERP</div>
</body>
</html>
