<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Slip Pengemasan - {{ $order->number }}</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; color: #111827; font-size: 13px; }
        .header { display: flex; justify-content: space-between; border-bottom: 2px solid #111827; padding-bottom: 10px; margin-bottom: 14px; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        th, td { border: 1px solid #d1d5db; padding: 8px; text-align: left; }
        th { background: #f3f4f6; }
        @media print { .no-print { display: none; } }
    </style>
</head>
<body>
<div class="no-print" style="margin-bottom: 12px;">
    <a href="{{ request()->fullUrlWithQuery(['download' => '1']) }}" download style="display:inline-block; padding: 8px 14px; background:#1d4ed8; color:#fff; border-radius:4px; text-decoration:none; margin-right:6px;">Unduh PDF</a>
    <button onclick="window.print()" style="padding: 8px 14px; background:#111827; color:#fff; border:none; border-radius:4px; cursor:pointer;">Cetak Slip</button>
</div>
<div class="header">
    <div>
        <h2 style="margin:0;">{{ shopper_setting('name') ?: config('app.name', 'OceanMall') }}</h2>
        <div>SLIP PENGEMASAN</div>
    </div>
    <div style="text-align:right;">
        <div><strong>Pesanan:</strong> #{{ $order->number }}</div>
        <div><strong>Tanggal:</strong> {{ $order->created_at?->translatedFormat('d M Y H:i') }}</div>
    </div>
</div>
<p><strong>Penerima:</strong> {{ $order->shippingAddress?->full_name ?: ($order->customer?->full_name ?? 'Pelanggan') }} — {{ implode(', ', array_filter([$order->shippingAddress?->street_address, $order->shippingAddress?->street_address_plus])) }}, {{ $order->shippingAddress?->city }} {{ $order->shippingAddress?->postal_code }} ({{ $order->shippingAddress?->phone ?: '-' }})</p>
<table>
    <thead>
        <tr>
            <th>Barang</th>
            <th>SKU</th>
            <th style="text-align:center;">Jumlah</th>
            <th>Cek</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($order->items as $item)
            <tr>
                <td>
                    {{ $item->name }}
                    @isset ($contents[$item->id])
                        <div style="display:flex; gap:4px; font-size:12px; margin-top:4px;">
                            <span>Isi per paket:</span>
                            <div>
                                @foreach ($contents[$item->id] as $component)
                                    <div>{{ $component }}</div>
                                @endforeach
                            </div>
                        </div>
                    @endisset
                </td>
                <td>{{ $item->sku ?: '-' }}</td>
                <td style="text-align:center; font-weight:bold;">{{ $item->quantity }}</td>
                <td style="width:60px;">[  ]</td>
            </tr>
        @endforeach
    </tbody>
</table>
</body>
</html>
