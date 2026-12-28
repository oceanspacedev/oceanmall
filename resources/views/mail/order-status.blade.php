@php($cell = static fn (string $value): string => str_replace('|', '\|', $value))
<x-mail::message>
# {{ $title }}

{{ $greeting }}

{{ $body }}

@if ($payment)
<x-mail::panel>
**Cara bayar{{ $payment['method'] ? ' · '.$payment['method'] : '' }}**

@if ($payment['va'])
Nomor Virtual Account{{ $payment['bank'] ? ' '.$payment['bank'] : '' }}: **{{ $payment['va'] }}**

@endif
@if ($payment['qris'])
Buka halaman pesanan untuk scan atau simpan kode QRIS.

@endif
Total bayar: **{{ $payment['amount'] }}**

@if ($payment['deadline'])
Bayar sebelum **{{ $payment['deadline'] }}**. Lewat dari itu, pesanan dibatalkan otomatis.

@endif
@if ($payment['instructions'])
{{ $payment['instructions'] }}

@endif
@if ($payment['url'])
[Buka halaman pembayaran]({{ $payment['url'] }})
@endif
</x-mail::panel>
@endif

<x-mail::table>
| Produk | Jumlah | Harga |
|:-------|:------:|------:|
@foreach ($items as $item)
| {{ $cell($item['name']) }} | {{ $item['quantity'] }} | {{ $item['total'] }} |
@endforeach
@foreach ($totals as $label => $amount)
| {{ $label }} | | {{ $amount }} |
@endforeach
| **Total** | | **{{ $total }}** |
</x-mail::table>

@if ($parcels)
**Pengiriman**

@foreach ($parcels as $parcel)
- {{ $parcel['courier'] }}: No. resi **{{ $parcel['awb'] }}**
@endforeach

@endif
@if ($address)
**Alamat pengiriman**<br>
{!! implode("<br>\n", array_map('e', $address)) !!}

@endif
<x-mail::button :url="$url">
Lihat pesanan
</x-mail::button>

Terima kasih telah belanja di {{ $seller['name'] }}.

<x-slot:subcopy>
Penjual: {{ $seller['legal_name'] ?? $seller['name'] }}@if ($seller['address']), {{ $seller['address'] }}@endif.
@if ($seller['email'] || $seller['phone'])
Kontak: {{ implode(' · ', array_filter([$seller['email'], $seller['phone']])) }}.
@endif
</x-slot:subcopy>
</x-mail::message>
