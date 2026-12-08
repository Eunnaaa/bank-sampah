<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Struk {{ strtoupper(substr($receipt['id'], 0, 8)) }} · Si-BankSampah</title>
    <style>
        body { font-family: system-ui, sans-serif; color: #17251f; margin: 0; padding: 24px; }
        .receipt { max-width: 340px; margin: 0 auto; border: 1px dashed #5d6b63; padding: 16px; }
        h1 { font-size: 16px; margin: 0 0 2px; text-align: center; }
        .muted { color: #5d6b63; font-size: 12px; text-align: center; margin: 0 0 12px; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        td { padding: 3px 0; vertical-align: top; }
        td:last-child { text-align: right; }
        .total td { border-top: 1px solid #17251f; font-weight: 700; padding-top: 6px; }
        .actions { text-align: center; margin-top: 16px; }
        @media print { .actions { display: none; } body { padding: 0; } .receipt { border: 0; } }
    </style>
</head>
<body>
    <div class="receipt">
        <h1>{{ $tenant?->name ?? 'Bank Sampah' }}</h1>
        <p class="muted">{{ $receipt['reversalOfId'] ?? false ? 'BUKTI KOREKSI' : ($receipt['type'] === 'deposit' ? 'BUKTI SETORAN SAMPAH' : 'BUKTI PENCAIRAN SALDO') }} · #{{ strtoupper(substr($receipt['id'], 0, 8)) }}</p>
        <table>
            <tr><td>Nasabah</td><td>{{ $receipt['residentName'] }}</td></tr>
            <tr><td>Alamat</td><td>{{ $receipt['householdCode'] ?? '-' }}</td></tr>
            <tr><td>Waktu</td><td>{{ $receipt['date'] }} WIB</td></tr>
            <tr><td>Petugas</td><td>{{ $receipt['officerName'] }}</td></tr>
            @if($receipt['type'] === 'withdrawal')<tr><td>Metode</td><td>{{ $receipt['channelLabel'] ?? '-' }}</td></tr>@endif
            @if(! empty($receipt['destinationLabel']))<tr><td>Rekening tujuan</td><td>{{ $receipt['destinationLabel'] }}</td></tr>@endif
            @if(! empty($receipt['payoutReference']))<tr><td>No. referensi transfer</td><td>{{ $receipt['payoutReference'] }}</td></tr>@endif
            @foreach($receipt['items'] ?? [] as $item)
                <tr><td>{{ $item['name'] }} · {{ number_format((float) $item['weight'], 2, ',', '.') }} {{ $item['unit'] }}</td><td>Rp {{ number_format($item['subtotal'], 0, ',', '.') }}</td></tr>
            @endforeach
            <tr class="total"><td>{{ $receipt['type'] === 'deposit' ? 'Total setoran' : 'Nominal' }}</td><td>Rp {{ number_format(abs($receipt['totalAmount']), 0, ',', '.') }}</td></tr>
            <tr><td>Saldo setelah transaksi</td><td>Rp {{ number_format($receipt['newBalance'] ?? 0, 0, ',', '.') }}</td></tr>
        </table>
        @if(! empty($receipt['notes']))<p style="font-size: 12px; margin: 10px 0 0;">Catatan: {{ $receipt['notes'] }}</p>@endif
    </div>
    <div class="actions"><button type="button" data-print>Cetak Struk</button></div>
    <script nonce="{{ $cspNonce ?? '' }}">
        document.querySelector('[data-print]').addEventListener('click', () => window.print());
    </script>
</body>
</html>
