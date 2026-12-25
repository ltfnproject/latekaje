<x-filament-panels::page>
    <div
        class="lk-about-shell"
        x-data="{
            refocusInput() {
                const el = document.getElementById('lk-lookup-scan-input');
                if (!el) return;
                el.value = '';
                if (!window.latekajeIsMobileDevice || !window.latekajeIsMobileDevice()) {
                    setTimeout(() => {
                        el.value = '';
                        el.focus();
                    }, 50);
                }
            },
            init() {
                window.addEventListener('lk-cart-beep', () => {
                    try {
                        const ctx = new (window.AudioContext || window.webkitAudioContext)();
                        const osc = ctx.createOscillator();
                        const gain = ctx.createGain();
                        osc.type = 'sine';
                        osc.frequency.value = 1046;
                        gain.gain.value = 0.08;
                        osc.connect(gain);
                        gain.connect(ctx.destination);
                        osc.start();
                        setTimeout(() => { osc.stop(); ctx.close(); }, 95);
                    } catch (e) {}
                    this.refocusInput();
                });

                window.addEventListener('lk-lookup-refocus', () => {
                    this.refocusInput();
                });

                // Pastikan saat halaman terbuka (termasuk kembali dari halaman Edit via ?code=...),
                // kolom scan desktop kosong & fokus agar langsung siap memindai barang berikutnya.
                this.$nextTick(() => this.refocusInput());
                setTimeout(() => {
                    const active = document.activeElement;
                    if (!active || active === document.body) {
                        this.refocusInput();
                    }
                }, 250);
            }
        }"
    >
        {{-- 1. BAR SCAN / CARI KODE --}}
        <div class="lk-card">
            <div class="lk-card-head">
                <div>
                    <h2 class="lk-card-title">Scan QR atau Ketik Kode Alat</h2>
                    <p class="lk-card-sub">
                        Cek cepat identitas, spesifikasi, lokasi rak, dan status ketersediaan <strong>Unit Satuan</strong> (termasuk kode pendek stiker 12×12mm seperti <code>IOT-0014</code>, <strong>S/N Pabrik</strong>, &amp; <strong>MAC Address</strong> aktif), <strong>Kit Custom</strong>, <strong>Wadah Massal</strong>, maupun <strong>Kode Aset</strong>.
                    </p>
                </div>
                @if ($result)
                    <button type="button" wire:click="clearResult" class="lk-btn lk-btn-sm">
                        Reset
                    </button>
                @endif
            </div>

            <div class="lk-scan-bar">
                <input
                    id="lk-lookup-scan-input"
                    type="text"
                    wire:model="codeInput"
                    wire:keydown.enter.prevent="lookupCode"
                    placeholder="Scan QR / S/N / MAC Address via USB Scanner atau ketik kode (cth: TJKT-NET-0001 / IOT-0014 / AA:BB:CC:DD:EE:FF) lalu Enter..."
                    autocomplete="off"
                    class="lk-input lk-input-lg"
                />
                <button type="button" wire:click="lookupCode" class="lk-btn lk-btn-primary">
                    🔍 Cek Detail
                </button>
            </div>

            @php($autoStartLookupCam = $result ? 'false' : 'true')
            <div
                class="lk-cam-box"
                wire:ignore
                x-data="latekajeCartScanner('reader-scan-lookup', (code) => $wire.lookupCode(code), { inputId: 'lk-lookup-scan-input', autoStart: {{ $autoStartLookupCam }} })"
            >
                <div class="lk-cam-toolbar">
                    <button type="button" x-show="!running" @click="openCamera()" class="lk-btn">
                        📷 Buka Kamera Scan QR
                    </button>
                    <button type="button" x-show="running" @click="stop()" class="lk-btn lk-btn-danger-outline">
                        ⏹ Matikan Kamera
                    </button>
                    @include('filament.components.scanner-settings-modal')
                    <select x-show="running && cameras.length > 1" x-model="cameraId" @change="restart()" class="lk-select lk-select-sm">
                        <template x-for="c in cameras" :key="c.id">
                            <option :value="c.id" x-text="c.label || c.id"></option>
                        </template>
                    </select>
                    <span class="lk-status-inline" x-text="status"></span>
                </div>
                <p class="lk-error" x-show="error" x-text="error"></p>
                <div id="reader-scan-lookup" class="lk-reader" x-show="running" style="margin-top: 0.65rem;"></div>
            </div>

            @if ($errorMessage !== '')
                <div class="lk-alert lk-alert-danger">{{ $errorMessage }}</div>
            @endif
        </div>

        {{-- 2. HASIL PENCARIAN --}}
        @if ($result)
            {{-- A. UNIT FISIK SATUAN --}}
            @if ($result['kind'] === 'unit')
                <div class="lk-card lk-about-hero">
                    <div class="lk-card-head">
                        <div>
                            <div class="lk-about-badges">
                                <span class="lk-pill lk-pill-amber">{{ $result['kind_label'] }}</span>
                                <code class="lk-code-inline">{{ $result['code'] }}</code>
                                <span class="lk-pill {{ $result['status'] === 'tersedia' ? 'lk-pill-success' : ($result['status'] === 'dipinjam' ? 'lk-pill-amber' : ($result['status'] === 'terpasang' ? 'lk-pill-info' : 'lk-pill-danger')) }}">
                                    {{ $result['status_label'] }}
                                </span>
                                <span class="lk-pill {{ $result['kondisi'] === 'baik' ? 'lk-pill-success' : 'lk-pill-danger' }}">
                                    {{ $result['kondisi_label'] }}
                                </span>
                                @if ($result['is_critical'])
                                    <span class="lk-pill lk-pill-danger">★ Alat Kritis (Wajib ACC)</span>
                                @endif
                            </div>
                            <h2 class="lk-about-title">{{ $result['name'] }}</h2>
                            <p class="lk-about-lead">{{ $result['spec'] }}</p>
                        </div>

                        <div style="display:flex;flex-wrap:wrap;gap:0.45rem;">
                            @if (! empty($result['borrow_url']))
                                <a href="{{ $result['borrow_url'] }}" class="lk-btn lk-btn-primary">
                                    🛒 Pinjam Alat Ini
                                </a>
                            @endif
                            @if (! empty($result['edit_url']))
                                <a href="{{ $result['edit_url'] }}" class="lk-btn">✏️ Edit Unit</a>
                            @endif
                            @if (! empty($result['batch_edit_url']))
                                <a href="{{ $result['batch_edit_url'] }}" class="lk-btn">📦 Edit Batch</a>
                            @elseif (! empty($result['batch_view_url']))
                                <a href="{{ $result['batch_view_url'] }}" class="lk-btn">📦 Lihat Batch</a>
                            @endif
                            @if (! empty($result['print_url']))
                                <a href="{{ $result['print_url'] }}" target="_blank" class="lk-btn">🖨️ Cetak QR</a>
                            @endif
                        </div>
                    </div>

                    <div class="lk-about-meta-grid">
                        <div class="lk-about-meta-item">
                            <span class="lk-about-meta-label">Kategori &amp; Kode Katalog</span>
                            <strong>{{ $result['category'] }} ({{ $result['asset_code'] }})</strong>
                        </div>
                        <div class="lk-about-meta-item">
                            <span class="lk-about-meta-label">Lokasi &amp; Titik Simpan</span>
                            <strong>{{ $result['location'] }}{{ $result['storage_spot'] ? ' · '.$result['storage_spot'] : '' }}</strong>
                        </div>
                        <div class="lk-about-meta-item">
                            <span class="lk-about-meta-label">Serial Number (S/N) Pabrik</span>
                            <strong>{{ $result['factory_sn'] ?: '—' }}</strong>
                        </div>

                        @if (! empty($result['extra_specs']['mac_address']))
                            <div class="lk-about-meta-item">
                                <span class="lk-about-meta-label">MAC Address</span>
                                <strong><code class="lk-code-inline">{{ $result['extra_specs']['mac_address'] }}</code></strong>
                            </div>
                        @endif

                        @if ($result['kit'])
                            <div class="lk-about-meta-item">
                                <span class="lk-about-meta-label">Anggota Kit Custom</span>
                                <strong>
                                    <button type="button" wire:click="lookupCode('{{ $result['kit']['code'] }}')" style="background:none;border:none;padding:0;color:var(--lk-primary);font-weight:700;cursor:pointer;text-decoration:underline;">
                                        📦 {{ $result['kit']['code'] }} — {{ $result['kit']['name'] }}
                                    </button>
                                </strong>
                            </div>
                        @endif

                        @if ($result['parent_unit'])
                            <div class="lk-about-meta-item">
                                <span class="lk-about-meta-label">Terpasang Pada Perangkat Induk</span>
                                <strong>{{ $result['parent_unit'] }}</strong>
                            </div>
                        @endif

                        @if ($result['installed_note'])
                            <div class="lk-about-meta-item">
                                <span class="lk-about-meta-label">Catatan Pemasangan</span>
                                <strong>{{ $result['installed_note'] }}</strong>
                            </div>
                        @endif
                    </div>

                    @if (! empty($result['extra_specs']['technical_note']))
                        <div class="lk-tech-note">
                            <span class="lk-tech-note-label">Catatan Teknis Khusus Unit</span>
                            <div class="lk-tech-note-body">{!! nl2br(e($result['extra_specs']['technical_note'])) !!}</div>
                        </div>
                    @endif

                    @if (! empty($result['installed_components']))
                        <div class="lk-alert lk-alert-info">
                            <strong>Komponen Terpasang di Dalam Unit Ini:</strong>
                            <ul style="margin:4px 0 0 18px;">
                                @foreach ($result['installed_components'] as $comp)
                                    <li>{{ $comp }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if (! empty($result['active_loan']))
                        <div class="lk-alert lk-alert-warning" style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:0.75rem;">
                            <div>
                                <strong>Status Peminjaman Aktif ({{ $result['active_loan']['loan_code'] }} · {{ $result['active_loan']['loan_type'] }}):</strong><br>
                                Peminjam: <strong>{{ $result['active_loan']['borrower'] }}</strong> ·
                                Sejak: {{ $result['active_loan']['borrowed_at'] }}
                                @if (! empty($result['active_loan']['due_at']))
                                    · Estimasi Kembali: <strong>{{ $result['active_loan']['due_at'] }}</strong>
                                @endif
                                @if (! empty($result['active_loan']['usage_location']))
                                    · Lokasi Pakai: <strong>{{ $result['active_loan']['usage_location'] }}</strong>
                                @endif
                            </div>
                            @if (! empty($result['active_loan']['return_url']))
                                <a href="{{ $result['active_loan']['return_url'] }}" class="lk-btn lk-btn-primary lk-btn-sm">
                                    Kembalikan →
                                </a>
                            @endif
                        </div>
                    @endif

                    @if (! empty($result['financials']))
                        <div class="lk-about-meta-grid" style="margin-top: 0.9rem;">
                            <div class="lk-about-meta-item">
                                <span class="lk-about-meta-label">Harga Perolehan</span>
                                <strong>{{ $result['financials']['price'] }}</strong>
                            </div>
                            <div class="lk-about-meta-item">
                                <span class="lk-about-meta-label">Sumber Anggaran</span>
                                <strong>{{ $result['financials']['funding'] }}</strong>
                            </div>
                            <div class="lk-about-meta-item">
                                <span class="lk-about-meta-label">Batch Barang Masuk</span>
                                @if (! empty($result['batch_view_url']))
                                    <strong>
                                        <a href="{{ $result['batch_view_url'] }}" style="color:var(--lk-primary);text-decoration:underline;">
                                            {{ $result['financials']['batch'] }} ({{ $result['financials']['received_at'] }})
                                        </a>
                                    </strong>
                                @else
                                    <strong>{{ $result['financials']['batch'] }} ({{ $result['financials']['received_at'] }})</strong>
                                @endif
                            </div>
                        </div>
                    @endif
                </div>

                @if (! empty($result['device_monitor']))
                    @php($dm = $result['device_monitor'])
                    <div class="lk-card">
                        <div class="lk-card-head">
                            <div>
                                <h3 class="lk-card-title">Monitor PC &amp; Laptop (LATEKAJE Lab Agent)</h3>
                                <p class="lk-card-sub">
                                    @if (! $dm['is_active'])
                                        <span class="lk-pill lk-pill-danger">Nonaktif</span>
                                    @elseif ($dm['in_use'])
                                        <span class="lk-pill lk-pill-success">Sedang Dipakai: {{ $dm['active_user'] }}</span>
                                    @else
                                        <span class="lk-pill lk-pill-info">Idle / Offline</span>
                                    @endif
                                    · Terakhir Sync: <strong>{{ $dm['last_seen_at'] }}</strong>
                                    @if (! empty($dm['hostname']))
                                        · Host: <code>{{ $dm['hostname'] }}</code>
                                    @endif
                                </p>
                            </div>
                            <a href="{{ $dm['monitor_url'] }}" class="lk-btn lk-btn-sm lk-btn-primary">
                                Buka Monitor PC &amp; Laptop →
                            </a>
                        </div>

                        @if (! empty($dm['hardware_alert']))
                            <div class="lk-alert lk-alert-danger" style="margin-bottom:0.75rem;">
                                <strong>⚠️ Alert Hardware:</strong> {{ $dm['hardware_alert'] }}
                            </div>
                        @endif

                        @if (empty($dm['recent_sessions']))
                            <p class="lk-card-sub">Belum ada riwayat sesi pemakaian dari Lab Agent untuk unit ini.</p>
                        @else
                            <div class="lk-about-table-wrap">
                                <table class="lk-about-table">
                                    <thead>
                                        <tr>
                                            <th>Pengguna</th>
                                            <th>Grup / Kelas</th>
                                            <th>Mulai</th>
                                            <th>Durasi</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($dm['recent_sessions'] as $ds)
                                            <tr>
                                                <td><strong>{{ $ds['borrower_name'] }}</strong></td>
                                                <td>{{ $ds['borrower_group'] }}</td>
                                                <td>{{ $ds['started_at'] }}</td>
                                                <td>{{ $ds['duration_minutes'] }} mnt</td>
                                                <td>{{ $ds['end_reason'] }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                @endif

                @if (! empty($result['recent_loans']) || ! empty($result['tickets']))
                    <div class="lk-about-two-col">
                        <div class="lk-card">
                            <h3 class="lk-card-title">Riwayat 5 Peminjaman Terakhir</h3>
                            @if (empty($result['recent_loans']))
                                <p class="lk-card-sub">Belum ada riwayat peminjaman untuk unit ini.</p>
                            @else
                                <div class="lk-about-table-wrap">
                                    <table class="lk-about-table">
                                        <thead><tr><th>Transaksi</th><th>Peminjam</th><th>Tanggal</th><th>Status</th></tr></thead>
                                        <tbody>
                                            @foreach ($result['recent_loans'] as $rl)
                                                <tr>
                                                    <td><code>{{ $rl['code'] }}</code></td>
                                                    <td>{{ $rl['borrower'] }}</td>
                                                    <td>{{ $rl['date'] }}</td>
                                                    <td>{{ $rl['status'] }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </div>

                        <div class="lk-card">
                            <h3 class="lk-card-title">Riwayat Tiket Kerusakan &amp; Servis</h3>
                            @if (empty($result['tickets']))
                                <p class="lk-card-sub">Belum pernah ada laporan kerusakan pada unit ini.</p>
                            @else
                                <div class="lk-about-table-wrap">
                                    <table class="lk-about-table">
                                        <thead><tr><th>Tiket</th><th>Keluhan</th><th>Tanggal</th><th>Status</th></tr></thead>
                                        <tbody>
                                            @foreach ($result['tickets'] as $tk)
                                                <tr>
                                                    <td><code>{{ $tk['code'] }}</code></td>
                                                    <td>{{ $tk['title'] }}</td>
                                                    <td>{{ $tk['date'] }}</td>
                                                    <td>{{ $tk['status'] }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </div>
                    </div>
                @endif

            {{-- B. KIT CUSTOM (1x SCAN) --}}
            @elseif ($result['kind'] === 'kit')
                <div class="lk-card lk-about-hero">
                    <div class="lk-card-head">
                        <div>
                            <div class="lk-about-badges">
                                <span class="lk-pill lk-pill-success">📦 {{ $result['kind_label'] }}</span>
                                <code class="lk-code-inline">{{ $result['code'] }}</code>
                                <span class="lk-pill {{ $result['all_ready'] ? 'lk-pill-success' : 'lk-pill-danger' }}">
                                    {{ $result['all_ready'] ? 'Lengkap & Siap Dipinjam' : 'Belum Lengkap / Ada Item Dipinjam' }}
                                </span>
                                @if ($result['is_critical'])
                                    <span class="lk-pill lk-pill-danger">★ Wajib ACC</span>
                                @endif
                            </div>
                            <h2 class="lk-about-title">{{ $result['name'] }}</h2>
                            <p class="lk-about-lead">
                                Isi: <strong>{{ $result['summary'] }}</strong> ·
                                Lokasi: <strong>{{ $result['location'] }}{{ $result['storage_spot'] ? ' · '.$result['storage_spot'] : '' }}</strong>
                                @if ($result['description'])
                                    <br>{{ $result['description'] }}
                                @endif
                            </p>
                        </div>

                        <div style="display:flex;flex-wrap:wrap;gap:0.45rem;">
                            @if (! empty($result['borrow_url']))
                                <a href="{{ $result['borrow_url'] }}" class="lk-btn lk-btn-primary">🛒 Pinjam Kit Ini (1× Scan)</a>
                            @endif
                            @if (! empty($result['edit_url']))
                                <a href="{{ $result['edit_url'] }}" class="lk-btn">✏️ Kelola Isi Kit</a>
                            @endif
                            @if (! empty($result['print_url']))
                                <a href="{{ $result['print_url'] }}" target="_blank" class="lk-btn">🖨️ Cetak QR Kit</a>
                            @endif
                        </div>
                    </div>

                    <div class="lk-about-table-wrap">
                        <table class="lk-about-table">
                            <thead>
                                <tr>
                                    <th>Tipe</th>
                                    <th>Kode QR</th>
                                    <th>Nama Alat / Wadah</th>
                                    <th>Jumlah</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($result['members'] as $m)
                                    <tr>
                                        <td>{{ $m['type'] }}</td>
                                        <td>
                                            <button type="button" wire:click="lookupCode('{{ $m['code'] }}')" style="background:none;border:none;padding:0;color:var(--lk-primary);font-family:monospace;font-weight:700;cursor:pointer;text-decoration:underline;">
                                                {{ $m['code'] }}
                                            </button>
                                        </td>
                                        <td>{{ $m['name'] }}</td>
                                        <td>{{ $m['qty'] }}</td>
                                        <td>
                                            <span class="lk-pill {{ $m['ready'] ? 'lk-pill-success' : 'lk-pill-danger' }}">{{ $m['status'] }}</span>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>

            {{-- C. WADAH PINJAM MASSAL --}}
            @elseif ($result['kind'] === 'bulk')
                <div class="lk-card lk-about-hero">
                    <div class="lk-card-head">
                        <div>
                            <div class="lk-about-badges">
                                <span class="lk-pill lk-pill-info">🧰 {{ $result['kind_label'] }}</span>
                                <code class="lk-code-inline">{{ $result['code'] }}</code>
                                @if ($result['is_critical'])
                                    <span class="lk-pill lk-pill-danger">★ Wajib ACC</span>
                                @endif
                            </div>
                            <h2 class="lk-about-title">{{ $result['name'] }}</h2>
                            <p class="lk-about-lead">
                                Katalog: <strong>{{ $result['asset_name'] }} ({{ $result['asset_code'] }})</strong> — {{ $result['spec'] }}
                            </p>
                        </div>

                        <div style="display:flex;flex-wrap:wrap;gap:0.45rem;">
                            @if (! empty($result['borrow_url']))
                                <a href="{{ $result['borrow_url'] }}" class="lk-btn lk-btn-primary">🛒 Pinjam dari Wadah Ini</a>
                            @endif
                            @if (! empty($result['edit_url']))
                                <a href="{{ $result['edit_url'] }}" class="lk-btn">✏️ Edit Wadah</a>
                            @endif
                            @if (! empty($result['print_url']))
                                <a href="{{ $result['print_url'] }}" target="_blank" class="lk-btn">🖨️ Cetak QR</a>
                            @endif
                        </div>
                    </div>

                    <div class="lk-about-meta-grid">
                        <div class="lk-about-meta-item">
                            <span class="lk-about-meta-label">Lokasi &amp; Rak</span>
                            <strong>{{ $result['location'] }}{{ $result['storage_spot'] ? ' · '.$result['storage_spot'] : '' }}</strong>
                        </div>
                        <div class="lk-about-meta-item">
                            <span class="lk-about-meta-label">Stok Tersedia (Siap Pinjam)</span>
                            <strong style="color:var(--lk-success-text);">{{ $result['available_qty'] }} pcs</strong>
                        </div>
                        <div class="lk-about-meta-item">
                            <span class="lk-about-meta-label">Dipinjam / Rusak / Total</span>
                            <strong>{{ $result['borrowed_qty'] }} dipinjam · {{ $result['damaged_qty'] }} rusak · {{ $result['total_qty'] }} total</strong>
                        </div>
                    </div>
                </div>

            {{-- D. KATALOG MASTER ASET --}}
            @elseif ($result['kind'] === 'asset')
                <div class="lk-card lk-about-hero">
                    <div class="lk-about-badges">
                        <span class="lk-pill lk-pill-amber">{{ $result['kind_label'] }}</span>
                        <code class="lk-code-inline">{{ $result['code'] }}</code>
                        <span class="lk-pill lk-pill-info">{{ $result['tracking_mode'] }}</span>
                        @if ($result['is_critical'])
                            <span class="lk-pill lk-pill-danger">★ Alat Kritis (Wajib ACC)</span>
                        @endif
                    </div>
                    <h2 class="lk-about-title">{{ $result['name'] }}</h2>
                    <p class="lk-about-lead">{{ $result['category'] }} · {{ $result['spec'] }}</p>

                    <div class="lk-about-meta-grid">
                        <div class="lk-about-meta-item">
                            <span class="lk-about-meta-label">Unit Siap Pinjam (Baik)</span>
                            <strong>{{ $result['counts']['tersedia'] }} unit</strong>
                        </div>
                        <div class="lk-about-meta-item">
                            <span class="lk-about-meta-label">Sedang Dipinjam / Terpasang</span>
                            <strong>{{ $result['counts']['dipinjam'] }} dipinjam · {{ $result['counts']['terpasang'] }} terpasang</strong>
                        </div>
                        <div class="lk-about-meta-item">
                            <span class="lk-about-meta-label">Rusak / Stok Wadah Massal</span>
                            <strong>{{ $result['counts']['rusak'] }} rusak · {{ $result['counts']['bulk_avail'] }} pcs wadah</strong>
                        </div>
                    </div>
                </div>
            @endif
        @endif
    </div>
</x-filament-panels::page>
