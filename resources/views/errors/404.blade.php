<!DOCTYPE html>
<html lang="id">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1" />
        <title>Halaman tidak ditemukan - {{ config('app.name', 'OceanMall') }}</title>
        <meta name="robots" content="noindex" />
        <link rel="icon" type="image/png" href="{{ asset('/images/logo-icon.png') }}" />
        <link rel="apple-touch-icon" href="{{ asset('/images/logo-icon.png') }}" />

        @fonts

        {{--
            A standalone page on purpose: no database, no Inertia, no build step, so it
            still renders when the rest of the app is the thing that is broken. It follows
            the storefront header and tokens (resources/css/app.css, store-header.vue).
        --}}
        <style>
            /* Values from resources/css/app.css: colours, text 12/14/16/20/24, weights 400/500/600, 44 px controls. */
            :root {
                color-scheme: light;
                --navy: #0a2a6b;
                --navy-hover: #0b3a8f;
                --foreground: #111827;
                --muted-foreground: #616875;
                --muted: #f3f4f6;
                --border: #e5e7eb;
                --input: #d4d7de;
            }
            * {
                box-sizing: border-box;
            }
            body {
                margin: 0;
                min-height: 100vh;
                display: flex;
                flex-direction: column;
                background: #ffffff;
                color: var(--foreground);
                font-family: "Plus Jakarta Sans", ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
                font-size: 14px;
                line-height: 20px;
                -webkit-font-smoothing: antialiased;
            }
            a {
                color: inherit;
                text-decoration: none;
            }
            :focus-visible {
                outline: 2px solid var(--navy);
                outline-offset: 2px;
            }
            .utility {
                display: none;
                background: var(--navy);
                color: rgba(255, 255, 255, 0.8);
                font-size: 12px;
                line-height: 16px;
                font-weight: 500;
            }
            .utility-inner {
                max-width: 80rem;
                height: 32px;
                margin: 0 auto;
                padding: 0 24px;
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 24px;
            }
            .utility a {
                color: #ffffff;
            }
            .bar {
                border-bottom: 1px solid var(--border);
                background: #ffffff;
            }
            .bar-inner {
                max-width: 80rem;
                height: 60px;
                margin: 0 auto;
                padding: 0 16px;
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 16px;
            }
            .brand {
                display: inline-flex;
                align-items: center;
                gap: 8px;
            }
            .brand img {
                width: 32px;
                height: 32px;
                object-fit: contain;
            }
            .brand .wordmark {
                width: auto;
                height: 16px;
            }
            .nav-link {
                display: inline-flex;
                align-items: center;
                height: 44px;
                font-weight: 500;
                color: var(--muted-foreground);
                transition: color 150ms ease;
            }
            .nav-link:hover {
                color: var(--navy);
            }
            main {
                flex: 1;
                width: 100%;
                max-width: 40rem;
                margin: 0 auto;
                padding: 32px 16px 48px;
            }
            .illustration {
                display: block;
                width: 160px;
                height: 120px;
                margin: 0 0 24px;
                object-fit: contain;
            }
            h1 {
                margin: 0;
                font-size: 24px;
                line-height: 32px;
                font-weight: 600;
                color: var(--foreground);
            }
            .lead {
                margin: 8px 0 0;
                max-width: 52ch;
                color: var(--muted-foreground);
            }
            form {
                margin-top: 24px;
            }
            .search {
                display: flex;
                align-items: center;
                height: 44px;
                border: 1px solid var(--input);
                border-radius: 8px;
                background: #ffffff;
                transition: border-color 150ms ease, box-shadow 150ms ease;
            }
            .search:focus-within {
                border-color: var(--navy);
                box-shadow: 0 0 0 2px rgba(10, 42, 107, 0.2);
            }
            .search svg {
                flex: none;
                margin-left: 12px;
                color: var(--muted-foreground);
            }
            .search input {
                flex: 1;
                min-width: 0;
                height: 100%;
                padding: 0 8px;
                border: 0;
                background: transparent;
                font: inherit;
                font-size: 16px;
                color: var(--foreground);
                outline: none;
            }
            .search input::placeholder {
                color: var(--muted-foreground);
            }
            .search input::-webkit-search-cancel-button {
                display: none;
            }
            .search button {
                align-self: stretch;
                padding: 0 16px;
                border: 0;
                border-left: 1px solid var(--border);
                border-radius: 0 8px 8px 0;
                background: transparent;
                font: inherit;
                font-weight: 500;
                color: var(--navy);
                cursor: pointer;
                transition: background-color 150ms ease;
            }
            .search button:hover {
                background: var(--muted);
            }
            .actions {
                display: flex;
                flex-wrap: wrap;
                gap: 12px;
                margin-top: 16px;
            }
            .btn {
                flex: 1;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                height: 44px;
                padding: 0 20px;
                border-radius: 8px;
                border: 1px solid transparent;
                font-weight: 500;
                white-space: nowrap;
                transition: background-color 150ms ease, border-color 150ms ease;
            }
            .btn-primary {
                background: var(--navy);
                color: #ffffff;
            }
            .btn-primary:hover {
                background: var(--navy-hover);
            }
            .btn-secondary {
                background: #ffffff;
                border-color: var(--input);
                color: var(--foreground);
            }
            .btn-secondary:hover {
                background: var(--muted);
            }
            footer {
                border-top: 1px solid var(--border);
            }
            .footer-inner {
                max-width: 80rem;
                margin: 0 auto;
                padding: 16px;
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                justify-content: space-between;
                gap: 8px 24px;
                font-size: 12px;
                line-height: 16px;
                color: var(--muted-foreground);
            }
            .footer-inner nav {
                display: flex;
                gap: 16px;
            }
            .footer-inner a:hover {
                color: var(--navy);
            }
            @media (min-width: 640px) {
                .btn {
                    flex: none;
                }
                .search input {
                    font-size: 14px;
                }
            }
            @media (min-width: 768px) {
                .utility {
                    display: block;
                }
                .bar-inner {
                    height: 64px;
                    padding: 0 24px;
                }
                main {
                    padding: 64px 24px 80px;
                }
                .footer-inner {
                    padding: 16px 24px;
                }
            }
        </style>
    </head>
    {{-- Staff who followed an old link go back to the panel, not to the shop. --}}
    @php($panel = request()->is('cpanel', 'cpanel/*'))
    <body>
        @unless ($panel)
        <div class="utility">
            <div class="utility-inner">
                <a href="{{ url('/shop') }}">Semua produk</a>
                <span>Pengiriman seluruh Indonesia</span>
            </div>
        </div>
        @endunless
        <header class="bar">
            <div class="bar-inner">
                <a href="{{ url('/') }}" class="brand" aria-label="{{ config('app.name', 'OceanMall') }}, ke beranda">
                    <img src="{{ asset('images/logo-icon-transparent.png') }}" alt="" width="32" height="32" />
                    <img src="{{ asset('images/logo-wordmark.png') }}" alt="" width="138" height="16" class="wordmark" />
                </a>
                <a href="{{ url($panel ? '/cpanel' : '/shop') }}" class="nav-link">{{ $panel ? 'Panel admin' : 'Katalog produk' }}</a>
            </div>
        </header>

        <main>
            <section aria-labelledby="not-found-title">
                <img src="{{ asset('images/illustrations/load-error.svg') }}" alt="" width="160" height="120" class="illustration" aria-hidden="true" />
                @if ($panel)
                    <h1 id="not-found-title">Halaman tidak ditemukan</h1>
                    <p class="lead">Data yang kamu buka mungkin sudah dihapus, atau alamat halamannya keliru.</p>
                    <div class="actions">
                        <a href="{{ url('/cpanel/dashboard') }}" class="btn btn-primary">Kembali ke dasbor</a>
                    </div>
                @else
                <h1 id="not-found-title">Halaman atau produk tidak ditemukan</h1>
                <p class="lead">Tautan yang kamu buka mungkin sudah dipindahkan, produk sedang tidak tersedia, atau alamat halaman keliru.</p>

                <form action="{{ url('/search') }}" method="get" role="search">
                    <label for="not-found-search" style="position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0);">Cari produk</label>
                    <div class="search">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                        <input id="not-found-search" type="search" name="q" placeholder="Cari produk atau merek" autocomplete="off" />
                        <button type="submit">Cari</button>
                    </div>
                </form>

                <div class="actions">
                    <a href="{{ url('/') }}" class="btn btn-primary">Kembali ke beranda</a>
                    <a href="{{ url('/shop') }}" class="btn btn-secondary">Lihat semua produk</a>
                </div>
                @endif
            </section>
        </main>

        <footer>
            <div class="footer-inner">
                <span>© {{ date('Y') }} {{ config('app.name', 'OceanMall') }}</span>
                @unless ($panel)
                <nav aria-label="Tautan cepat">
                    <a href="{{ url('/') }}">Beranda</a>
                    <a href="{{ url('/shop') }}">Semua produk</a>
                </nav>
                @endunless
            </div>
        </footer>
    </body>
</html>
