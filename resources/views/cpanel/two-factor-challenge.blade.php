<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verifikasi Dua Langkah · {{ config('app.name') }}</title>
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f4f4f5; color: #18181b; }
        main { width: 100%; max-width: 380px; margin: 16px; padding: 28px; background: #fff; border: 1px solid #e4e4e7; border-radius: 12px; }
        h1 { font-size: 18px; margin: 0 0 8px; }
        p { font-size: 14px; line-height: 1.5; color: #52525b; margin: 0 0 20px; }
        label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; }
        input { box-sizing: border-box; width: 100%; padding: 10px 12px; font-size: 16px; border: 1px solid #d4d4d8; border-radius: 8px; }
        .error { color: #b91c1c; font-size: 13px; margin-top: 6px; }
        button { width: 100%; margin-top: 16px; padding: 10px 12px; font-size: 15px; font-weight: 600; color: #fff; background: #18181b; border: 0; border-radius: 8px; cursor: pointer; }
        .secondary { margin-top: 12px; background: transparent; color: #52525b; font-weight: 500; }
    </style>
</head>
<body>
<main>
    <h1>Verifikasi dua langkah</h1>
    @if (! empty($qrCode))
        <div style="margin: 0 0 16px; text-align: center;">{!! $qrCode !!}</div>
        <p>Pindai kode QR ini dengan aplikasi autentikator, lalu masukkan kode 6 digit dari autentikator baru itu untuk menyelesaikan aktivasi.</p>
    @endif
    @if (! empty($existingFactor))
        <p>Masukkan kode 6 digit dari autentikator yang sudah aktif, atau salah satu kode pemulihannya, untuk membuka panel toko.</p>
    @endif
    @if (empty($qrCode) && empty($existingFactor))
        <p>Pengaturan autentikator belum selesai di sesi ini. Kode dari percobaan yang belum dikonfirmasi tidak membuka panel.</p>
    @endif
    @if (! empty($canCancelOnProfile))
        <p><a href="{{ route('shopper.profile') }}">Buka profil untuk membatalkan pengaturan</a></p>
    @endif
    @if (! empty($restartAttempt))
    <form method="POST" action="{{ route('cpanel.two-factor.restart') }}">
        @csrf
        <input type="hidden" name="attempt" value="{{ $restartAttempt }}">
        <label for="password">Masukkan kata sandi untuk memulai pengaturan baru.</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>
        @error('password') <div class="error">{{ $message }}</div> @enderror
        <button type="submit">Mulai ulang pengaturan</button>
    </form>
    @else
    <form method="POST" action="{{ route('cpanel.two-factor.store') }}">
        @csrf
        <label for="code">Kode verifikasi</label>
        <input id="code" name="code" type="text" inputmode="text" autocomplete="one-time-code" autofocus required maxlength="64">
        @error('code')
            <div class="error">{{ $message }}</div>
        @enderror
        <button type="submit">Verifikasi</button>
    </form>
    @endif
    <form method="POST" action="{{ route('shopper.logout') }}">
        @csrf
        <button type="submit" class="secondary">Keluar</button>
    </form>
</main>
</body>
</html>
