<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>@yield('title') · Si-BankSampah</title>
    <link rel="stylesheet" href="{{ \App\Support\VersionedAsset::url('css/app.css') }}">
</head>
<body>
    <main style="display: grid; min-height: 100vh; place-items: center; padding: 24px;">
        <div class="table-card" style="width: min(460px, 100%); padding: 28px;">
            <p style="margin: 0; color: #64748b; font-size: 13px; font-weight: 700;">Kode @yield('code')</p>
            <h1 style="margin: 6px 0 0; color: #173f35; font-size: 24px; font-weight: 800; letter-spacing: -0.03em;">@yield('title')</h1>
            <p style="margin: 10px 0 20px; color: #42534b; font-size: 15px; line-height: 1.55;">@yield('message')</p>
            @section('action')
                <a class="primary-button" href="{{ url('/') }}">Kembali ke beranda</a>
            @show
        </div>
    </main>
</body>
</html>
