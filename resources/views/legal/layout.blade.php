<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') - {{ config('app.name') }}</title>
    <meta name="description" content="@yield('description')">
    @fonts
    {{-- Values from resources/css/app.css: colours, text 12/14/16/20/24, weights 400/500/600. --}}
    <style>
        :root { color-scheme: light; --navy: #0a2a6b; --foreground: #111827; --muted-foreground: #616875; --border: #e5e7eb; --warning: #b45309; --warning-soft: #fffbeb; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: flex; flex-direction: column; background: #fff; color: var(--foreground); font-family: "Plus Jakarta Sans", ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; font-size: 14px; line-height: 22px; -webkit-font-smoothing: antialiased; }
        header { border-bottom: 1px solid var(--border); }
        .header-inner { max-width: 672px; height: 60px; margin: 0 auto; padding: 0 16px; display: flex; align-items: center; }
        .brand { display: inline-flex; align-items: center; gap: 8px; }
        main { flex: 1; width: 100%; max-width: 672px; margin: 0 auto; padding: 32px 16px 48px; }
        h1 { font-size: 24px; line-height: 32px; font-weight: 600; margin: 0; }
        h1 + .muted { margin-top: 8px; }
        h2 { font-size: 16px; line-height: 24px; font-weight: 600; margin: 32px 0 8px; }
        p { margin: 12px 0; white-space: pre-line; }
        strong { font-weight: 600; }
        .muted { color: var(--muted-foreground); }
        .draft { background: var(--warning-soft); color: var(--warning); padding: 12px 16px; border-radius: 8px; margin: 0 0 24px; line-height: 20px; }
        ol, ul { margin: 8px 0; padding-left: 20px; }
        li { margin: 4px 0; }
        a { color: var(--navy); text-underline-offset: 2px; }
        a:focus-visible { outline: 2px solid var(--navy); outline-offset: 2px; border-radius: 4px; }
        footer { border-top: 1px solid var(--border); }
        .footer-inner { max-width: 672px; margin: 0 auto; padding: 16px; display: flex; flex-wrap: wrap; justify-content: center; gap: 4px 16px; font-size: 12px; line-height: 16px; }
        footer a { color: var(--muted-foreground); text-decoration: none; transition: color 150ms ease; }
        footer a:hover { color: var(--navy); }
        @media (min-width: 768px) {
            .header-inner { height: 64px; padding: 0 24px; }
            main { padding: 48px 24px 64px; }
        }
    </style>
</head>
<body>
    <header><div class="header-inner"><a href="{{ url('/') }}" class="brand" aria-label="OceanMall, ke beranda"><img src="{{ asset('images/logo-icon-transparent.png') }}" alt="" width="32" height="32"><img src="{{ asset('images/logo-wordmark.png') }}" alt="" width="138" height="16"></a></div></header>
    <main>
        @yield('content')
    </main>
    <footer>
        <div class="footer-inner">
            <a href="{{ route('legal.show', 'kebijakan-privasi') }}">Kebijakan privasi</a>
            <a href="{{ route('legal.show', 'syarat-ketentuan') }}">Syarat &amp; ketentuan</a>
            <a href="{{ route('legal.support') }}">Bantuan</a>
            <a href="{{ route('legal.account-deletion') }}">Hapus akun</a>
        </div>
    </footer>
</body>
</html>
