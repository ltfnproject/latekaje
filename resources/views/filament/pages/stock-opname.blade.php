@php
    use App\Filament\Pages\StockOpnamePage;
    use App\Models\StockOpname;
    use App\Models\StockOpnameItem;
@endphp

<x-filament-panels::page>
    <style>
        .lk-so-wrap { display: flex; flex-direction: column; gap: 1rem; color: var(--lk-text); }
        .lk-so-topbar { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 0.75rem; }
        .lk-so-card {
            background: var(--lk-surface); border: 1px solid var(--lk-border-subtle); border-radius: 0.75rem;
            padding: 1rem 1.15rem; box-shadow: var(--lk-shadow);
        }
        .lk-so-card-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-start; gap: 0.75rem; margin-bottom: 0.85rem; }
        .lk-so-title { font-size: 1rem; font-weight: 700; margin: 0; color: var(--lk-text); }
        .lk-so-sub { font-size: 0.82rem; color: var(--lk-text-muted); margin: 0.2rem 0 0; }
        .lk-so-session-strip { display: flex; flex-wrap: wrap; gap: 0.5rem; }
        .lk-so-session-pill {
            display: inline-flex; align-items: center; gap: 0.45rem; padding: 0.45rem 0.8rem;
            border-radius: 0.6rem; border: 1px solid var(--lk-border); background: var(--lk-surface-alt);
            color: var(--lk-text); font-size: 0.82rem; font-weight: 600; cursor: pointer;
        }
        .lk-so-session-pill:hover { background: var(--lk-surface-hover); }
        .lk-so-session-pill.is-active {
            background: var(--lk-primary); border-color: var(--lk-primary); color: #fff;
        }
        .lk-so-kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 0.7rem; }
        .lk-so-kpi {
            background: var(--lk-surface); border: 1px solid var(--lk-border-subtle); border-radius: 0.75rem;
            padding: 0.85rem 1rem; box-shadow: var(--lk-shadow);
        }
        .lk-so-kpi-label { font-size: 0.76rem; color: var(--lk-text-muted); font-weight: 600; }
        .lk-so-kpi-val { font-size: 1.55rem; font-weight: 800; margin-top: 0.15rem; color: var(--lk-text); }
        .lk-so-kpi-val.is-success { color: var(--lk-success-text); }
        .lk-so-kpi-val.is-amber { color: var(--lk-primary-text); }
        .lk-so-kpi-val.is-danger { color: var(--lk-danger-text); }
        .lk-so-tabs { display: flex; flex-wrap: wrap; gap: 0.4rem; align-items: center; }
        .lk-so-tab {
            padding: 0.4rem 0.8rem; border-radius: 0.5rem; border: 1px solid var(--lk-border);
            background: var(--lk-surface-alt); color: var(--lk-text-muted); font-size: 0.8rem; font-weight: 600; cursor: pointer;
        }
        .lk-so-tab.is-active { background: var(--lk-primary); border-color: var(--lk-primary); color: #fff; }
        .lk-so-input, .lk-so-select, .lk-so-textarea {
            background: var(--lk-surface-alt); color: var(--lk-text); border: 1px solid var(--lk-border);
            border-radius: 0.5rem; padding: 0.45rem 0.7rem; font-size: 0.84rem;
        }
        .lk-so-input:focus, .lk-so-select:focus, .lk-so-textarea:focus {
            outline: 2px solid var(--lk-primary-border); border-color: var(--lk-primary);
        }
        .lk-so-btn {
            display: inline-flex; align-items: center; gap: 0.35rem; padding: 0.45rem 0.85rem;
            border-radius: 0.5rem; border: 1px solid var(--lk-border); background: var(--lk-surface-alt);
            color: var(--lk-text); font-size: 0.82rem; font-weight: 600; cursor: pointer; text-decoration: none;
        }
        .lk-so-btn:hover { background: var(--lk-surface-hover); }
        .lk-so-btn-primary { background: var(--lk-primary); border-color: var(--lk-primary); color: #fff; }
        .lk-so-btn-primary:hover { background: var(--lk-primary-hover); color: #fff; }
        .lk-so-btn-danger { background: var(--lk-danger-soft); border-color: var(--lk-danger); color: var(--lk-danger-text); }
        .lk-so-btn-sm { padding: 0.3rem 0.6rem; font-size: 0.76rem; }
        .lk-so-badge {
            display: inline-flex; align-items: center; gap: 0.25rem; padding: 0.15rem 0.5rem;
            border-radius: 9999px; font-size: 0.72rem; font-weight: 700; white-space: nowrap;
        }
        .lk-so-badge-success { background: var(--lk-success-soft); color: var(--lk-success-text); }
        .lk-so-badge-info { background: var(--lk-info-soft); color: var(--lk-info-text); }
        .lk-so-badge-amber { background: var(--lk-primary-soft); color: var(--lk-primary-text); }
        .lk-so-badge-danger { background: var(--lk-danger-soft); color: var(--lk-danger-text); }
        .lk-so-badge-muted { background: var(--lk-surface-alt); color: var(--lk-text-muted); border: 1px solid var(--lk-border-subtle); }
        .lk-so-code {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 0.78rem;
            background: var(--lk-code-bg); padding: 0.12rem 0.4rem; border-radius: 0.3rem;
        }
        .lk-so-banner {
            border-radius: 0.65rem; padding: 0.75rem 0.95rem; font-size: 0.85rem; font-weight: 600;
            border: 1px solid var(--lk-border);
        }
        .lk-so-banner-success { background: var(--lk-success-soft); border-color: var(--lk-success-text); color: var(--lk-success-text); }
        .lk-so-banner-warning { background: var(--lk-primary-soft); border-color: var(--lk-primary); color: var(--lk-primary-text); }
        .lk-so-banner-danger { background: var(--lk-danger-soft); border-color: var(--lk-danger); color: var(--lk-danger-text); }
        .lk-so-banner-info { background: var(--lk-info-soft); border-color: var(--lk-info-text); color: var(--lk-info-text); }
        .lk-so-table-wrap { width: 100%; overflow-x: auto; }
        .lk-so-table { width: 100%; border-collapse: collapse; font-size: 0.83rem; }
        .lk-so-table th, .lk-so-table td {
            padding: 0.6rem 0.65rem; border-bottom: 1px solid var(--lk-border-subtle); text-align: left; vertical-align: top;
        }
        .lk-so-table th { font-size: 0.74rem; text-transform: uppercase; letter-spacing: 0.03em; color: var(--lk-text-muted); background: var(--lk-surface-alt); }
        .lk-so-modal-backdrop {
            position: fixed; inset: 0; background: rgba(0, 0, 0, 0.55); z-index: 60;
            display: flex; align-items: center; justify-content: center; padding: 1rem;
        }
        .lk-so-modal {
            background: var(--lk-surface); color: var(--lk-text); border: 1px solid var(--lk-border);
            border-radius: 0.85rem; width: 100%; max-width: 600px; max-height: 88vh; overflow-y: auto;
            padding: 1.15rem 1.25rem; box-shadow: 0 18px 40px rgba(0, 0, 0, 0.35);
        }
        .lk-so-field { display: flex; flex-direction: column; gap: 0.3rem; font-size: 0.82rem; }
        .lk-so-field > span { font-weight: 600; color: var(--lk-text); }
        .lk-so-err { color: var(--lk-danger-text); font-size: 0.76rem; }
    </style>

    <div
        class="lk-so-wrap"
        x-data="{
            refocusInput() {
                const el = document.getElementById('lk-opname-scan-input');
                if (!el) return;
                el.value = '';
                if (!window.latekajeIsMobileDevice || !window.latekajeIsMobileDevice()) {
                    setTimeout(() => { el.focus(); }, 40);
                }
            },
            init() {
                window.addEventListener('lk-opname-beep', () => {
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
                window.addEventListener('lk-opname-refocus', () => this.refocusInput());
            }
        }"
    >
        {{-- Topbar & Daftar Sesi --}}
        <div class="lk-so-card">
            <div class="lk-so-card-head" style="margin-bottom:0.6rem;">
                <div>
                    <h2 class="lk-so-title">Sesi Stock Opname Inventaris TJKT</h2>
                    <p class="lk-so-sub">Audit fisik berkala unit satuan (serialized) &amp; wadah massal dengan USB Scanner 2D atau Kamera HP.</p>
                </div>
                @if ($canCreateOrPrint)
                    <button type="button" wire:click="openCreateModal" class="lk-so-btn lk-so-btn-primary">
                        + Buat Sesi Stock Opname
                    </button>
                @endif
            </div>

            @if ($sessions->isEmpty())
                <p class="lk-so-sub">Belum ada sesi Stock Opname. Klik <strong>+ Buat Sesi Stock Opname</strong> untuk memulai audit ruangan.</p>
            @else
                <div class="lk-so-session-strip">
                    @foreach ($sessions as $ses)
                        <button
                            type="button"
                            wire:click="selectSession({{ $ses->id }})"
                            class="lk-so-session-pill {{ $activeOpname && $activeOpname->id === $ses->id ? 'is-active' : '' }}"
                        >
                            <span>{{ $ses->code }}</span>
                            <span>· {{ $ses->title }}</span>
                            <span style="opacity:0.85;font-size:0.74rem;">({{ $ses->scopeLabel() }} · {{ $ses->statusLabel() }})</span>
                        </button>
                    @endforeach
                </div>
            @endif
        </div>

        {{-- Area Kerja Sesi Aktif --}}
        @if ($activeOpname)
            <div class="lk-so-card">
                <div class="lk-so-card-head" style="margin-bottom:0;">
                    <div>
                        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:0.45rem;">
                            <code class="lk-so-code">{{ $activeOpname->code }}</code>
                            <span class="lk-so-badge {{ $activeOpname->isInProgress() ? 'lk-so-badge-amber' : 'lk-so-badge-success' }}">
                                {{ $activeOpname->statusLabel() }}
                            </span>
                            <span class="lk-so-badge lk-so-badge-info">{{ $activeOpname->scopeLabel() }}</span>
                        </div>
                        <h3 class="lk-so-title" style="margin-top:0.35rem;">{{ $activeOpname->title }}</h3>
                        <p class="lk-so-sub">
                            Mulai: {{ $activeOpname->started_at?->format('d M Y H:i') }}
                            @if ($activeOpname->creator)
                                · Oleh: {{ $activeOpname->creator->name }}
                            @endif
                            @if ($activeOpname->completed_at)
                                · Selesai: {{ $activeOpname->completed_at->format('d M Y H:i') }} ({{ $activeOpname->completer?->name ?? '-' }})
                            @endif
                        </p>
                    </div>

                    <div style="display:flex;flex-wrap:wrap;gap:0.45rem;">
                        @if ($canCreateOrPrint)
                            <a
                                href="{{ route('reports.stock-opname.print', ['stockOpname' => $activeOpname->id]) }}"
                                target="_blank"
                                class="lk-so-btn"
                            >
                                🖨 Cetak Berita Acara (A4/F4)
                            </a>
                            <a
                                href="{{ route('reports.stock-opname.export-excel', ['stockOpname' => $activeOpname->id]) }}"
                                class="lk-so-btn"
                            >
                                📊 Export Excel
                            </a>
                        @endif

                        @if ($canFinalizeOrDelete && $activeOpname->isInProgress())
                            <button type="button" wire:click="openCompleteModal" class="lk-so-btn lk-so-btn-primary">
                                ✅ Selesaikan Opname
                            </button>
                        @endif

                        @if ($canFinalizeOrDelete)
                            <button
                                type="button"
                                wire:click="deleteSession({{ $activeOpname->id }})"
                                wire:confirm="Hapus permanen sesi Stock Opname {{ $activeOpname->code }} beserta seluruh hasil scannya?"
                                class="lk-so-btn lk-so-btn-danger"
                            >
                                Hapus
                            </button>
                        @endif
                    </div>
                </div>
            </div>

            {{-- KPI Live --}}
            <div class="lk-so-kpi-grid">
                <div class="lk-so-kpi">
                    <div class="lk-so-kpi-label">Target Unit</div>
                    <div class="lk-so-kpi-val">{{ number_format($activeOpname->total_expected) }}</div>
                </div>
                <div class="lk-so-kpi">
                    <div class="lk-so-kpi-label">Sesuai</div>
                    <div class="lk-so-kpi-val is-success">{{ number_format($activeOpname->total_matched) }}</div>
                </div>
                <div class="lk-so-kpi">
                    <div class="lk-so-kpi-label">Salah Ruangan</div>
                    <div class="lk-so-kpi-val is-amber">{{ number_format($activeOpname->total_misplaced) }}</div>
                </div>
                <div class="lk-so-kpi">
                    <div class="lk-so-kpi-label">Rusak</div>
                    <div class="lk-so-kpi-val is-danger">{{ number_format($activeOpname->total_damaged) }}</div>
                </div>
                <div class="lk-so-kpi">
                    <div class="lk-so-kpi-label">Belum Terscan</div>
                    <div class="lk-so-kpi-val {{ $activeOpname->total_missing > 0 ? 'is-danger' : 'is-success' }}">{{ number_format($activeOpname->total_missing) }}</div>
                </div>
            </div>

            {{-- Panel Dual Scanner (hanya saat in_progress) --}}
            @if ($activeOpname->isInProgress())
                <div class="lk-so-card" style="display:flex;flex-direction:column;gap:0.75rem;">
                    <div>
                        <h3 class="lk-so-title">Dual Scanner Stock Opname (USB 2D / Kamera HP)</h3>
                        <p class="lk-so-sub">Arahkan Deli ES228WB USB scanner langsung ke kolom input, atau buka kamera HP untuk scan QR beruntun.</p>
                    </div>

                    <div style="display:flex;flex-wrap:wrap;gap:0.5rem;">
                        <input
                            id="lk-opname-scan-input"
                            type="text"
                            wire:model="scanInput"
                            wire:keydown.enter.prevent="scanCode"
                            placeholder="Scan QR Unit / S/N Pabrik / QR Wadah Massal lalu Enter..."
                            autocomplete="off"
                            class="lk-so-input"
                            style="flex:1;min-width:260px;font-size:0.95rem;padding:0.6rem 0.85rem;"
                        />
                        <button type="button" wire:click="scanCode" class="lk-so-btn lk-so-btn-primary">
                            Scan / Catat
                        </button>
                    </div>

                    <div
                        class="lk-cam-box"
                        wire:ignore
                        x-data="latekajeCartScanner('reader-stock-opname', (code) => $wire.scanCode(code), { inputId: 'lk-opname-scan-input', autoStart: false })"
                    >
                        <div class="lk-cam-toolbar">
                            <button type="button" x-show="!running" @click="openCamera()" class="lk-so-btn">
                                📷 Buka Kamera Scan QR
                            </button>
                            <button type="button" x-show="running" @click="stop()" class="lk-so-btn lk-so-btn-danger">
                                ⏹ Matikan Kamera
                            </button>
                            @include('filament.components.scanner-settings-modal')
                            <select x-show="running && cameras.length > 1" x-model="cameraId" @change="restart()" class="lk-so-select">
                                <template x-for="c in cameras" :key="c.id">
                                    <option :value="c.id" x-text="c.label || c.id"></option>
                                </template>
                            </select>
                            <span class="lk-status-inline" x-text="status"></span>
                        </div>
                        <p class="lk-error" x-show="error" x-text="error"></p>
                        <div id="reader-stock-opname" class="lk-reader" x-show="running" style="margin-top:0.65rem;"></div>
                    </div>

                    @if ($lastScanFeedback)
                        <div class="lk-so-banner lk-so-banner-{{ $lastScanFeedback['tone'] }}">
                            <strong>{{ $lastScanFeedback['title'] }}:</strong> {{ $lastScanFeedback['message'] }}
                        </div>
                    @endif
                </div>
            @endif

            {{-- Filter Tab & Tabel Hasil --}}
            <div class="lk-so-card" style="display:flex;flex-direction:column;gap:0.85rem;">
                <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:0.65rem;">
                    <div class="lk-so-tabs">
                        <button type="button" wire:click="setFilter('{{ StockOpnamePage::FILTER_ALL }}')" class="lk-so-tab {{ $activeFilter === StockOpnamePage::FILTER_ALL ? 'is-active' : '' }}">
                            Semua
                        </button>
                        <button type="button" wire:click="setFilter('{{ StockOpnamePage::FILTER_MISSING }}')" class="lk-so-tab {{ $activeFilter === StockOpnamePage::FILTER_MISSING ? 'is-active' : '' }}">
                            Belum Terscan ({{ $activeOpname->total_missing }})
                        </button>
                        <button type="button" wire:click="setFilter('{{ StockOpnamePage::FILTER_MATCHED }}')" class="lk-so-tab {{ $activeFilter === StockOpnamePage::FILTER_MATCHED ? 'is-active' : '' }}">
                            Sesuai ({{ $activeOpname->total_matched }})
                        </button>
                        <button type="button" wire:click="setFilter('{{ StockOpnamePage::FILTER_MISPLACED }}')" class="lk-so-tab {{ $activeFilter === StockOpnamePage::FILTER_MISPLACED ? 'is-active' : '' }}">
                            Salah Ruangan ({{ $activeOpname->total_misplaced }})
                        </button>
                        <button type="button" wire:click="setFilter('{{ StockOpnamePage::FILTER_DAMAGED }}')" class="lk-so-tab {{ $activeFilter === StockOpnamePage::FILTER_DAMAGED ? 'is-active' : '' }}">
                            Rusak ({{ $activeOpname->total_damaged }})
                        </button>
                        @if ($activeOpname->include_bulk || $bulkCount > 0)
                            <button type="button" wire:click="setFilter('{{ StockOpnamePage::FILTER_BULK }}')" class="lk-so-tab {{ $activeFilter === StockOpnamePage::FILTER_BULK ? 'is-active' : '' }}">
                                Wadah Massal ({{ $bulkCount }})
                            </button>
                        @endif
                    </div>

                    <input
                        type="text"
                        wire:model.live.debounce.300ms="itemSearch"
                        placeholder="Cari QR / S/N / Nama Alat / Rak..."
                        class="lk-so-input"
                        style="min-width:230px;"
                    />
                </div>

                @if ($activeFilter === StockOpnamePage::FILTER_BULK)
                    @if ($bulkChecks->isEmpty())
                        <p class="lk-so-sub">Tidak ada wadah massal pada sesi Stock Opname ini.</p>
                    @else
                        <div class="lk-so-table-wrap">
                            <table class="lk-so-table">
                                <thead>
                                    <tr>
                                        <th>QR &amp; Wadah</th>
                                        <th>Ruangan / Rak</th>
                                        <th>Stok Sistem (Total / Tersedia)</th>
                                        <th>Stok Fisik</th>
                                        <th>Selisih</th>
                                        <th>Catatan</th>
                                        <th>Aksi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($bulkChecks as $chk)
                                        <tr wire:key="bulk-check-{{ $chk->id }}">
                                            <td>
                                                <div><code class="lk-so-code">{{ $chk->bulkStock?->container_qr ?? '-' }}</code></div>
                                                <div style="font-weight:700;margin-top:0.15rem;">{{ $chk->bulkStock?->label ?? '-' }}</div>
                                                <div class="lk-so-sub">{{ $chk->bulkStock?->asset?->nama_alat ?? '-' }}</div>
                                            </td>
                                            <td>
                                                <div>{{ $chk->bulkStock?->location?->label ?? '-' }}</div>
                                                <div class="lk-so-sub">{{ $chk->bulkStock?->storage_spot ?: '—' }}</div>
                                            </td>
                                            <td>
                                                <strong>{{ number_format($chk->system_total_qty) }}</strong>
                                                <span class="lk-so-sub">(Tersedia: {{ number_format($chk->system_available_qty) }})</span>
                                            </td>
                                            <td>
                                                @if ($activeOpname->isInProgress())
                                                    <input
                                                        type="number"
                                                        min="0"
                                                        wire:model="bulkPhysicalQty.{{ $chk->id }}"
                                                        class="lk-so-input"
                                                        style="width:92px;"
                                                    />
                                                @else
                                                    <strong>{{ $chk->physical_qty !== null ? number_format($chk->physical_qty) : 'Belum dicek' }}</strong>
                                                @endif
                                            </td>
                                            <td>
                                                @if ($chk->diff_qty === null)
                                                    <span class="lk-so-badge lk-so-badge-muted">Belum dicek</span>
                                                @elseif ($chk->diff_qty === 0)
                                                    <span class="lk-so-badge lk-so-badge-success">0 (Sesuai)</span>
                                                @elseif ($chk->diff_qty > 0)
                                                    <span class="lk-so-badge lk-so-badge-info">+{{ $chk->diff_qty }}</span>
                                                @else
                                                    <span class="lk-so-badge lk-so-badge-danger">{{ $chk->diff_qty }}</span>
                                                @endif
                                            </td>
                                            <td>
                                                @if ($activeOpname->isInProgress())
                                                    <input
                                                        type="text"
                                                        wire:model="bulkNotes.{{ $chk->id }}"
                                                        placeholder="Catatan..."
                                                        maxlength="255"
                                                        class="lk-so-input"
                                                        style="min-width:150px;"
                                                    />
                                                @else
                                                    {{ $chk->note ?: '—' }}
                                                @endif
                                            </td>
                                            <td>
                                                @if ($activeOpname->isInProgress())
                                                    <button
                                                        type="button"
                                                        wire:click="saveBulkCheck({{ $chk->id }})"
                                                        class="lk-so-btn lk-so-btn-primary lk-so-btn-sm"
                                                    >
                                                        Simpan
                                                    </button>
                                                @elseif ($chk->checked_at)
                                                    <span class="lk-so-sub">{{ $chk->checked_at->format('d M H:i') }}</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                @else
                    @if (! $items || $items->isEmpty())
                        <p class="lk-so-sub">Tidak ada unit yang cocok dengan filter ini.</p>
                    @else
                        <div class="lk-so-table-wrap">
                            <table class="lk-so-table">
                                <thead>
                                    <tr>
                                        <th>Kode QR &amp; Alat</th>
                                        <th>Lokasi Sistem / Scan</th>
                                        <th>Status &amp; Kondisi Sistem</th>
                                        <th>Kondisi Temuan</th>
                                        <th>Hasil Scan</th>
                                        <th>Waktu &amp; Catatan</th>
                                        @if ($activeOpname->isInProgress())
                                            <th>Aksi</th>
                                        @endif
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($items as $row)
                                        @php
                                            $resBadge = match ($row->scan_result) {
                                                StockOpnameItem::RESULT_MATCHED => 'lk-so-badge-success',
                                                StockOpnameItem::RESULT_MISPLACED => 'lk-so-badge-amber',
                                                default => 'lk-so-badge-muted',
                                            };
                                            $condBadge = match ($row->found_condition) {
                                                'baik' => 'lk-so-badge-success',
                                                'rusak' => 'lk-so-badge-amber',
                                                'rusak_total' => 'lk-so-badge-danger',
                                                default => 'lk-so-badge-muted',
                                            };
                                        @endphp
                                        <tr wire:key="opname-item-{{ $row->id }}">
                                            <td>
                                                <div><code class="lk-so-code">{{ $row->assetItem?->nomor_seri_atau_qr ?? '-' }}</code></div>
                                                <div style="font-weight:700;margin-top:0.15rem;">{{ $row->assetItem?->asset?->nama_alat ?? '-' }}</div>
                                                <div class="lk-so-sub">
                                                    @if ($row->assetItem?->serial_number_pabrik)
                                                        S/N: {{ $row->assetItem->serial_number_pabrik }} ·
                                                    @endif
                                                    Rak: {{ $row->assetItem?->storage_spot ?: '-' }}
                                                </div>
                                            </td>
                                            <td>
                                                <div>Sistem: <strong>{{ $row->expectedLocation?->label ?? '-' }}</strong></div>
                                                @if ($row->scannedLocation)
                                                    <div class="lk-so-sub">Scan: {{ $row->scannedLocation->label }}</div>
                                                @endif
                                            </td>
                                            <td>
                                                <div>{{ ucfirst((string) $row->system_status) }}</div>
                                                <div class="lk-so-sub">{{ StockOpnameItem::conditionLabel($row->system_condition) }}</div>
                                            </td>
                                            <td>
                                                <span class="lk-so-badge {{ $condBadge }}">
                                                    {{ StockOpnameItem::conditionLabel($row->found_condition) }}
                                                </span>
                                            </td>
                                            <td>
                                                <span class="lk-so-badge {{ $resBadge }}">{{ $row->resultLabel() }}</span>
                                            </td>
                                            <td>
                                                @if ($row->scanned_at)
                                                    <div>{{ $row->scanned_at->format('d M H:i') }}</div>
                                                    <div class="lk-so-sub">{{ $row->scanner?->name ?? '' }}</div>
                                                @else
                                                    <span class="lk-so-sub">—</span>
                                                @endif
                                                @if ($row->note)
                                                    <div class="lk-so-sub" style="color:var(--lk-text);margin-top:0.15rem;">{{ $row->note }}</div>
                                                @endif
                                            </td>
                                            @if ($activeOpname->isInProgress())
                                                <td>
                                                    @if ($row->scanned_at)
                                                        <button
                                                            type="button"
                                                            wire:click="openEditItemModal({{ $row->id }})"
                                                            class="lk-so-btn lk-so-btn-sm"
                                                        >
                                                            Ubah Kondisi
                                                        </button>
                                                    @else
                                                        <span class="lk-so-sub">Belum discan</span>
                                                    @endif
                                                </td>
                                            @endif
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <div style="margin-top:0.5rem;">
                            {{ $items->links() }}
                        </div>
                    @endif
                @endif
            </div>
        @endif
    </div>

    {{-- MODAL: BUAT SESI STOCK OPNAME --}}
    @if ($showCreateModal && $canCreateOrPrint)
        <div class="lk-so-modal-backdrop" wire:click.self="closeCreateModal">
            <div class="lk-so-modal">
                <div class="lk-so-card-head">
                    <div>
                        <h3 class="lk-so-title">Buat Sesi Stock Opname Baru</h3>
                        <p class="lk-so-sub">Sistem akan membuat snapshot target unit non-afkir di ruangan terpilih.</p>
                    </div>
                    <button type="button" wire:click="closeCreateModal" class="lk-so-btn lk-so-btn-sm">Tutup</button>
                </div>

                <form wire:submit="createSession" style="display:flex;flex-direction:column;gap:0.85rem;">
                    <label class="lk-so-field">
                        <span>Judul / Periode Stock Opname *</span>
                        <input type="text" wire:model="newTitle" maxlength="150" placeholder="cth: Stock Opname Semester Ganjil 2026" class="lk-so-input" />
                        @error('newTitle') <span class="lk-so-err">{{ $message }}</span> @enderror
                    </label>

                    <label class="lk-so-field">
                        <span>Ruangan / Cakupan</span>
                        <select wire:model="newLocationId" class="lk-so-select">
                            <option value="">Semua Ruangan TJKT</option>
                            @foreach ($locations as $loc)
                                <option value="{{ $loc->id }}">{{ $loc->label }}</option>
                            @endforeach
                        </select>
                        @error('newLocationId') <span class="lk-so-err">{{ $message }}</span> @enderror
                    </label>

                    <label style="display:inline-flex;align-items:center;gap:0.45rem;font-size:0.85rem;cursor:pointer;">
                        <input type="checkbox" wire:model="newIncludeBulk" />
                        <span>Sertakan pengecekan Wadah Massal (Bulk Returnable)</span>
                    </label>

                    <label class="lk-so-field">
                        <span>Catatan (Opsional)</span>
                        <textarea wire:model="newNotes" rows="2" placeholder="Catatan pelaksanaan opname..." class="lk-so-textarea"></textarea>
                    </label>

                    <div style="display:flex;justify-content:flex-end;gap:0.5rem;">
                        <button type="button" wire:click="closeCreateModal" class="lk-so-btn">Batal</button>
                        <button type="submit" class="lk-so-btn lk-so-btn-primary">Mulai Sesi Opname</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- MODAL: UBAH KONDISI TEMUAN UNIT --}}
    @if ($showEditItemModal)
        <div class="lk-so-modal-backdrop" wire:click.self="closeEditItemModal">
            <div class="lk-so-modal" style="max-width:480px;">
                <div class="lk-so-card-head">
                    <div>
                        <h3 class="lk-so-title">Catat Kondisi Fisik Temuan</h3>
                        <p class="lk-so-sub">{{ $editItemLabel }}</p>
                    </div>
                    <button type="button" wire:click="closeEditItemModal" class="lk-so-btn lk-so-btn-sm">Tutup</button>
                </div>

                <form wire:submit="saveItemAudit" style="display:flex;flex-direction:column;gap:0.85rem;">
                    <label class="lk-so-field">
                        <span>Kondisi Fisik Saat Ditemukan *</span>
                        <select wire:model="editItemCondition" class="lk-so-select">
                            <option value="baik">Baik</option>
                            <option value="rusak">Rusak (Ringan / Sedang)</option>
                            <option value="rusak_total">Rusak Total / Berat</option>
                        </select>
                        @error('editItemCondition') <span class="lk-so-err">{{ $message }}</span> @enderror
                    </label>

                    <label class="lk-so-field">
                        <span>Catatan Pemeriksaan (Opsional)</span>
                        <input type="text" wire:model="editItemNote" maxlength="255" placeholder="cth: Kabel power terkelupas / tombol rusak" class="lk-so-input" />
                        @error('editItemNote') <span class="lk-so-err">{{ $message }}</span> @enderror
                    </label>

                    <div style="display:flex;justify-content:flex-end;gap:0.5rem;">
                        <button type="button" wire:click="closeEditItemModal" class="lk-so-btn">Batal</button>
                        <button type="submit" class="lk-so-btn lk-so-btn-primary">Simpan Temuan</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- MODAL: SELESAIKAN & KUNCI OPNAME (KHUSUS SUPER ADMIN & KKK) --}}
    @if ($showCompleteModal && $canFinalizeOrDelete && $activeOpname)
        <div class="lk-so-modal-backdrop" wire:click.self="closeCompleteModal">
            <div class="lk-so-modal" style="max-width:540px;">
                <div class="lk-so-card-head">
                    <div>
                        <h3 class="lk-so-title">Selesaikan Sesi {{ $activeOpname->code }}</h3>
                        <p class="lk-so-sub">Setelah diselesaikan, sesi akan terkunci dan siap dicetak menjadi Berita Acara resmi.</p>
                    </div>
                    <button type="button" wire:click="closeCompleteModal" class="lk-so-btn lk-so-btn-sm">Tutup</button>
                </div>

                <form wire:submit="completeSession" style="display:flex;flex-direction:column;gap:0.85rem;">
                    <div class="lk-so-banner lk-so-banner-info" style="font-weight:500;">
                        Ringkasan: <strong>{{ $activeOpname->total_matched }}</strong> Sesuai ·
                        <strong>{{ $activeOpname->total_misplaced }}</strong> Salah Ruangan ·
                        <strong>{{ $activeOpname->total_damaged }}</strong> Rusak ·
                        <strong>{{ $activeOpname->total_missing }}</strong> Belum Terscan.
                    </div>

                    @if ($activeOpname->location_id !== null)
                        <label style="display:flex;align-items:flex-start;gap:0.5rem;font-size:0.85rem;cursor:pointer;">
                            <input type="checkbox" wire:model="applyLocationFixes" style="margin-top:0.2rem;" />
                            <span>
                                <strong>Pindahkan lokasi unit Salah Ruangan</strong> ({{ $activeOpname->total_misplaced }} unit) ke ruangan <strong>{{ $activeOpname->scopeLabel() }}</strong> pada data inventaris utama.
                            </span>
                        </label>
                    @endif

                    <label style="display:flex;align-items:flex-start;gap:0.5rem;font-size:0.85rem;cursor:pointer;">
                        <input type="checkbox" wire:model="applyConditionFixes" style="margin-top:0.2rem;" />
                        <span>
                            <strong>Sinkronkan kondisi fisik temuan</strong> ke data inventaris utama untuk seluruh unit yang telah discan.
                        </span>
                    </label>

                    <div style="display:flex;justify-content:flex-end;gap:0.5rem;">
                        <button type="button" wire:click="closeCompleteModal" class="lk-so-btn">Batal</button>
                        <button type="submit" class="lk-so-btn lk-so-btn-primary">Kunci &amp; Selesaikan Opname</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</x-filament-panels::page>
