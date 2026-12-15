<!DOCTYPE html>
<html lang="id">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1" />
        <title>Halaman tidak ditemukan — {{ config('app.name', 'OceanMall') }}</title>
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
            :root {
                color-scheme: light;
                --navy: #0a2a6b;
                --navy-hover: #0b3a8f;
                --text: #18181b;
                --text-2: #52525b;
                --muted: #71717a;
                --line: #ededed;
                --line-strong: #e4e4e7;
                --surface: #fafafa;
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
                color: var(--text);
                font-family: "Plus Jakarta Sans", ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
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
                font-size: 11px;
                font-weight: 500;
            }
            .utility-inner {
                max-width: 80rem;
                height: 28px;
                margin: 0 auto;
                padding: 0 1.5rem;
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 1.5rem;
            }
            .utility a {
                color: rgba(255, 255, 255, 0.95);
            }
            .bar {
                border-bottom: 1px solid var(--line);
                background: #ffffff;
            }
            .bar-inner {
                max-width: 80rem;
                height: 60px;
                margin: 0 auto;
                padding: 0 1.25rem;
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 1rem;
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
            .wordmark {
                font-size: 1.3125rem;
                line-height: 1;
                letter-spacing: -0.03em;
            }
            .wordmark b {
                font-weight: 800;
                color: var(--navy);
            }
            .wordmark span {
                font-weight: 500;
                color: var(--muted);
            }
            .nav-link {
                font-size: 13px;
                font-weight: 500;
                color: var(--text-2);
                transition: color 150ms cubic-bezier(0.22, 1, 0.36, 1);
            }
            .nav-link:hover {
                color: var(--navy);
            }
            main {
                flex: 1;
                width: 100%;
                max-width: 40rem;
                margin: 0 auto;
                padding: 3rem 1.25rem 4rem;
            }
            .illustration {
                display: block;
                width: 160px;
                height: 120px;
                margin: 0 0 1.25rem;
                object-fit: contain;
            }
            .code {
                margin: 0;
                font-size: 13px;
                font-weight: 500;
                color: var(--navy);
                font-variant-numeric: tabular-nums;
            }
            h1 {
                margin: 0.5rem 0 0;
                font-size: clamp(1.5rem, 3vw, 2rem);
                line-height: 1.2;
                font-weight: 600;
                letter-spacing: -0.025em;
                color: var(--text);
            }
            .lead {
                margin: 0.75rem 0 0;
                max-width: 52ch;
                font-size: 15px;
                line-height: 1.6;
                color: var(--text-2);
            }
            form {
                margin-top: 1.75rem;
            }
            .search {
                display: flex;
                align-items: center;
                height: 44px;
                border: 1px solid var(--line-strong);
                border-radius: 8px;
                background: var(--surface);
                transition: border-color 150ms cubic-bezier(0.22, 1, 0.36, 1), background-color 150ms cubic-bezier(0.22, 1, 0.36, 1), box-shadow 150ms cubic-bezier(0.22, 1, 0.36, 1);
            }
            .search:focus-within {
                border-color: var(--navy);
                background: #ffffff;
                box-shadow: 0 0 0 3px rgba(10, 42, 107, 0.1);
            }
            .search svg {
                flex: none;
                margin-left: 14px;
                color: var(--muted);
            }
            .search input {
                flex: 1;
                min-width: 0;
                height: 100%;
                padding: 0 10px;
                border: 0;
                background: transparent;
                font: inherit;
                font-size: 14px;
                color: var(--text);
                outline: none;
            }
            .search input::placeholder {
                color: var(--muted);
            }
            .search input::-webkit-search-cancel-button {
                display: none;
            }
            .search button {
                height: 32px;
                margin-right: 6px;
                padding: 0 12px;
                border: 0;
                border-radius: 6px;
                background: transparent;
                font: inherit;
                font-size: 12px;
                font-weight: 600;
                color: var(--muted);
                cursor: pointer;
                transition: background-color 150ms cubic-bezier(0.22, 1, 0.36, 1), color 150ms cubic-bezier(0.22, 1, 0.36, 1);
            }
            .search button:hover {
                background: #f4f4f5;
                color: var(--navy);
            }
            hr {
                margin: 1.75rem 0;
                border: 0;
                border-top: 1px dashed var(--line-strong);
            }
            .actions {
                display: flex;
                flex-wrap: wrap;
                gap: 0.75rem;
            }
            .btn {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                height: 44px;
                padding: 0 1.25rem;
                border-radius: 8px;
                border: 1px solid transparent;
                font-size: 13px;
                font-weight: 600;
                transition: background-color 150ms cubic-bezier(0.22, 1, 0.36, 1), border-color 150ms cubic-bezier(0.22, 1, 0.36, 1);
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
                border-color: var(--line-strong);
                color: var(--text);
            }
            .btn-secondary:hover {
                background: #f4f4f5;
                border-color: #d4d4d8;
            }
            footer {
                border-top: 1px solid var(--line);
            }
            .footer-inner {
                max-width: 80rem;
                margin: 0 auto;
                padding: 1.25rem 1.25rem;
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                justify-content: space-between;
                gap: 0.5rem 1.5rem;
                font-size: 12px;
                color: var(--muted);
            }
            .footer-inner nav {
                display: flex;
                gap: 1rem;
            }
            .footer-inner a:hover {
                color: var(--navy);
            }
            @media (min-width: 768px) {
                .utility {
                    display: block;
                }
                .bar-inner {
                    height: 64px;
                    padding: 0 1.5rem;
                }
                main {
                    padding: 4rem 1.5rem 5rem;
                }
                .footer-inner {
                    padding: 1.25rem 1.5rem;
                }
            }
        </style>
    </head>
    <body>
        <div class="utility">
            <div class="utility-inner">
                <a href="{{ url('/shop') }}">Semua produk</a>
                <span>Pengiriman seluruh Indonesia</span>
            </div>
        </div>
        <header class="bar">
            <div class="bar-inner">
                <a href="{{ url('/') }}" class="brand" aria-label="{{ config('app.name', 'OceanMall') }}, ke beranda">
                    <img src="{{ asset('images/logo-icon-transparent.png') }}" alt="" width="32" height="32" />
                    <span class="wordmark"><b>Ocean</b><span>Mall</span></span>
                </a>
                <a href="{{ url('/shop') }}" class="nav-link">Katalog produk</a>
            </div>
        </header>

        <main>
            <section aria-labelledby="not-found-title">
                <img src="{{ asset('images/illustrations/load-error.svg') }}" alt="" width="160" height="120" class="illustration" aria-hidden="true" />
                <p class="code">Error 404</p>
                <h1 id="not-found-title">Halaman atau produk tidak ditemukan</h1>
                <p class="lead">Tautan yang kamu buka mungkin sudah dipindahkan, produk sedang tidak tersedia, atau alamat halaman keliru.</p>

                <form action="{{ url('/search') }}" method="get" role="search">
                    <label for="not-found-search" style="position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0);">Cari produk</label>
                    <div class="search">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                        <input id="not-found-search" type="search" name="q" placeholder="Cari produk atau brand…" autocomplete="off" />
                        <button type="submit">Cari</button>
                    </div>
                </form>

                <hr />

                <div class="actions">
                    <a href="{{ url('/') }}" class="btn btn-primary">Kembali ke beranda</a>
                    <a href="{{ url('/shop') }}" class="btn btn-secondary">Lihat semua produk</a>
                </div>
            </section>
        </main>

        <footer>
            <div class="footer-inner">
                <span>© {{ date('Y') }} {{ config('app.name', 'OceanMall') }}</span>
                <nav aria-label="Tautan cepat">
                    <a href="{{ url('/') }}">Beranda</a>
                    <a href="{{ url('/shop') }}">Semua produk</a>
                </nav>
            </div>
        </footer>
    </body>
</html>
