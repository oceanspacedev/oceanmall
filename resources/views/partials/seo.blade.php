@if ($seo['description'])
    <meta name="description" content="{{ $seo['description'] }}">
@endif
<link rel="canonical" href="{{ $seo['canonical'] }}">
<meta property="og:site_name" content="{{ config('app.name') }}">
<meta property="og:locale" content="id_ID">
<meta property="og:type" content="{{ $seo['type'] }}">
<meta property="og:title" content="{{ $seo['title'] }}">
@if ($seo['description'])
    <meta property="og:description" content="{{ $seo['description'] }}">
@endif
<meta property="og:url" content="{{ $seo['canonical'] }}">
@if ($seo['image'])
    <meta property="og:image" content="{{ $seo['image'] }}">
    <meta name="twitter:card" content="summary_large_image">
@else
    <meta name="twitter:card" content="summary">
@endif
@if ($seo['price'])
    <meta property="product:price:amount" content="{{ $seo['price']['amount'] }}">
    <meta property="product:price:currency" content="{{ $seo['price']['currency'] }}">
@endif
@if ($seo['json_ld'])
    <script type="application/ld+json">{!! json_encode($seo['json_ld'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endif
