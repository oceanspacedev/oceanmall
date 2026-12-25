<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pick List Gudang</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; color: #111827; font-size: 13px; }
        h1 { font-size: 18px; margin-bottom: 4px; }
        h2 { font-size: 15px; margin: 20px 0 0; }
        .skipped { color: #b91c1c; font-size: 12px; }
        .meta { color: #4b5563; font-size: 12px; margin-bottom: 16px; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        th, td { border: 1px solid #d1d5db; padding: 8px; text-align: left; }
        th { background: #f3f4f6; }
        @media print { .no-print { display: none; } }
    </style>
</head>
<body>
<div class="no-print" style="margin-bottom: 12px;">
    <a href="{{ request()->fullUrlWithQuery(['download' => '1']) }}" download style="display:inline-block; padding: 8px 14px; background:#1d4ed8; color:#fff; border-radius:4px; text-decoration:none; margin-right:6px;">Unduh PDF</a>
    <button onclick="window.print()" style="padding: 8px 14px; background:#111827; color:#fff; border:none; border-radius:4px; cursor:pointer;">Cetak Pick List</button>
</div>
<h1>Pick List Pengambilan Barang Gudang</h1>
<div class="meta">Dicetak: {{ $generatedAt->translatedFormat('d M Y H:i') }} · Total Pesanan: {{ $orders->count() }}</div>
@if ($skipped->isNotEmpty())
    <p class="skipped">Tidak dimasukkan karena dibatalkan, sudah selesai, atau belum dibayar: {{ $skipped->pluck('number')->implode(', ') }}</p>
@endif
@forelse ($warehouses as $warehouse)
    <h2>{{ $warehouse['name'] }}</h2>
    <table>
        <thead>
            <tr>
                <th>#</th>
                <th>SKU</th>
                <th>Nama Produk</th>
                <th style="text-align:center;">Total Qty</th>
                <th>Nomor Pesanan</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($warehouse['items'] as $idx => $item)
                <tr>
                    <td>{{ $idx + 1 }}</td>
                    <td>{{ $item['sku'] }}</td>
                    <td>{{ $item['name'] }}</td>
                    <td style="text-align:center; font-weight:bold;">{{ $item['qty'] }}</td>
                    <td>{{ implode(', ', array_unique($item['orders'])) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@empty
    <p>Tidak ada barang yang siap diambil.</p>
@endforelse
</body>
</html>
