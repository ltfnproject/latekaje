<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <link rel="icon" href="/images/favicon.png?v=2">
    <title>Mode Perawatan — LATEKAJE TJKT</title>
    <script>
        (function () {
            try {
                var mode = localStorage.getItem('filament:theme:mode');
                var isDark = mode === 'dark' || (mode === 'system' && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
                if (isDark) {
                    document.documentElement.classList.add('dark');
                }
            } catch (e) {}
        })();
    </script>
    <style>
        :root {
            --bg-gradient: radial-gradient(circle at top, #ecfdf5 0%, #f8fafc 60%, #f1f5f9 100%);
            --card-bg: #ffffff;
            --card-border: #d1fae5;
            --card-shadow: 0 20px 50px rgba(6, 78, 59, 0.12);
            --heading-color: #0f172a;
            --desc-color: #475569;
            --info-bg: #f8fafc;
            --info-border: #e2e8f0;
            --info-color: #475569;
            --info-strong: #0f172a;
            --pill-bg: #fef3c7;
            --pill-border: #fbbf24;
            --pill-color: #92400e;
            --ghost-bg: #f8fafc;
            --ghost-border: #cbd5e1;
            --ghost-color: #1e293b;
            --footer-border: #e2e8f0;
            --footer-color: #64748b;
            --halo-ring: #d1fae5;
        }
        html.dark {
            --bg-gradient: radial-gradient(circle at top, #06281f 0%, #09090b 62%, #05080a 100%);
            --card-bg: #111827;
            --card-border: rgba(52, 211, 153, 0.25);
            --card-shadow: 0 24px 60px rgba(0, 0, 0, 0.5);
            --heading-color: #ffffff;
            --desc-color: #cbd5e1;
            --info-bg: rgba(30, 41, 59, 0.72);
            --info-border: #273449;
            --info-color: #94a3b8;
            --info-strong: #e2e8f0;
            --pill-bg: rgba(245, 158, 11, 0.16);
            --pill-border: rgba(245, 158, 11, 0.45);
            --pill-color: #fcd34d;
            --ghost-bg: rgba(255, 255, 255, 0.06);
            --ghost-border: rgba(148, 163, 184, 0.28);
            --ghost-color: #e2e8f0;
            --footer-border: #1e293b;
            --footer-color: #64748b;
            --halo-ring: rgba(16, 185, 129, 0.35);
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
            font-family: system-ui, -apple-system, 'Segoe UI', Roboto, Arial, sans-serif;
            background: var(--bg-gradient);
            color: var(--heading-color);
        }
        .card {
            width: 100%;
            max-width: 480px;
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: 18px;
            overflow: hidden;
            box-shadow: var(--card-shadow);
        }
        .accent {
            height: 5px;
            background: linear-gradient(90deg, #10b981 0%, #059669 60%, #f59e0b 100%);
        }
        .inner {
            padding: 2rem 1.75rem 1.75rem;
            text-align: center;
        }
        .logo-halo {
            width: 72px;
            height: 72px;
            border-radius: 9999px;
            background: #ffffff;
            padding: 4px;
            margin: 0 auto 1.1rem;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.16), 0 0 0 3px var(--halo-ring);
        }
        .logo {
            width: 100%;
            height: 100%;
            object-fit: contain;
            border-radius: 9999px;
            display: block;
        }
        .pill {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
            background: var(--pill-bg);
            border: 1px solid var(--pill-border);
            color: var(--pill-color);
            font-size: 0.78rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            padding: 0.35rem 0.85rem;
            border-radius: 999px;
            margin-bottom: 1rem;
        }
        h1 {
            font-size: 1.45rem;
            font-weight: 800;
            color: var(--heading-color);
            margin-bottom: 0.65rem;
            line-height: 1.25;
        }
        .desc {
            font-size: 0.94rem;
            line-height: 1.6;
            color: var(--desc-color);
            margin-bottom: 1.35rem;
        }
        .info-box {
            background: var(--info-bg);
            border: 1px solid var(--info-border);
            border-radius: 12px;
            padding: 0.85rem 1rem;
            font-size: 0.82rem;
            color: var(--info-color);
            line-height: 1.5;
            margin-bottom: 1.4rem;
        }
        .info-box strong { color: var(--info-strong); }
        .actions {
            display: flex;
            flex-wrap: wrap;
            gap: 0.65rem;
            justify-content: center;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.4rem;
            padding: 0.65rem 1.15rem;
            border-radius: 10px;
            font-size: 0.86rem;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            border: 1px solid transparent;
            transition: opacity 0.15s ease, transform 0.15s ease;
        }
        .btn:hover { opacity: 0.92; }
        .btn-primary {
            background: linear-gradient(135deg, #059669 0%, #10b981 100%);
            color: #ffffff;
        }
        .btn-ghost {
            background: var(--ghost-bg);
            border-color: var(--ghost-border);
            color: var(--ghost-color);
        }
        .footer {
            border-top: 1px solid var(--footer-border);
            padding: 0.85rem 1.25rem;
            font-size: 0.76rem;
            color: var(--footer-color);
            text-align: center;
        }
    </style>
</head>
<body>
    <div class="card">
        <div class="accent"></div>
        <div class="inner">
            <div class="logo-halo">
                <img src="/images/logo-tjkt-smkw9-sm.png?v=2" alt="Logo TJKT SMK Walisongo Pecangaan" class="logo">
            </div>
            <div>
                <span class="pill">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>
                    Mode Perawatan Aktif
                </span>
            </div>
            <h1>Sistem Sedang Dalam Perawatan</h1>
            <p class="desc">
                {{ $maintenanceMessage ?? 'Sistem LATEKAJE TJKT sedang dalam pemeliharaan berkala. Silakan kembali beberapa saat lagi.' }}
            </p>

            <div class="info-box">
                @if(!empty($isAuthenticatedNonBypass))
                    Anda saat ini masuk dengan akun non-pengelola. Selama perawatan berlangsung, akses sementara hanya dibuka untuk <strong>Super Admin, KKK, dan Toolman</strong>.
                @else
                    Akses sementara dibuka khusus untuk <strong>Super Admin, KKK (Ketua Jurusan), dan Toolman</strong>. Untuk peminjaman mendesak, silakan hubungi petugas di <strong>Ruang Gudang TJKT</strong>.
                @endif
            </div>

            <div class="actions">
                <a href="{{ url('/') }}" class="btn btn-primary">Muat Ulang</a>

                @if(!empty($isAuthenticatedNonBypass))
                    <form method="POST" action="{{ url('/admin/logout') }}" style="display:inline;">
                        @csrf
                        <button type="submit" class="btn btn-ghost">Keluar &amp; Masuk Pengelola</button>
                    </form>
                @else
                    <a href="{{ url('/admin/login') }}" class="btn btn-ghost">Masuk Pengelola</a>
                @endif
            </div>
        </div>
        <div class="footer">
            LATEKAJE v4 &middot; Inventaris &amp; Peminjaman Alat TJKT — SMK Walisongo Pecangaan
        </div>
    </div>
</body>
</html>
