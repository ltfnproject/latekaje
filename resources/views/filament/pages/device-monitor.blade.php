@php
    use App\Filament\Pages\DeviceMonitor;
    use App\Services\DeviceAgentReleaseService;
    $anyModalOpen = $showRegisterModal
        || $showEditModal
        || $showUnlockModal
        || $showRoomUnlockModal
        || $showLockModal
        || $showRoomLockModal
        || $showRoomLogoutModal;
@endphp

<x-filament-panels::page>
    <style>
        .lk-dm-wrap { display: flex; flex-direction: column; gap: 1rem; color: var(--lk-text); }
        .lk-dm-topbar { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 0.75rem; }
        .lk-dm-tabs { display: flex; flex-wrap: wrap; gap: 0.45rem; }
        .lk-dm-tab {
            padding: 0.5rem 0.9rem; border-radius: 0.55rem; border: 1px solid var(--lk-border);
            background: var(--lk-surface); color: var(--lk-text-muted); font-size: 0.85rem; font-weight: 600;
            cursor: pointer; transition: all 0.15s ease;
        }
        .lk-dm-tab:hover { background: var(--lk-surface-hover); color: var(--lk-text); }
        .lk-dm-tab.is-active {
            background: var(--lk-primary); border-color: var(--lk-primary); color: #fff;
        }
        .lk-dm-kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 0.75rem; }
        .lk-dm-kpi {
            background: var(--lk-surface); border: 1px solid var(--lk-border-subtle); border-radius: 0.75rem;
            padding: 0.9rem 1rem; box-shadow: var(--lk-shadow);
        }
        .lk-dm-kpi-label { font-size: 0.78rem; color: var(--lk-text-muted); font-weight: 600; }
        .lk-dm-kpi-val { font-size: 1.6rem; font-weight: 800; margin-top: 0.2rem; color: var(--lk-text); }
        .lk-dm-kpi-val.is-success { color: var(--lk-success-text); }
        .lk-dm-kpi-val.is-info { color: var(--lk-info-text); }
        .lk-dm-kpi-val.is-danger { color: var(--lk-danger-text); }
        .lk-dm-card {
            background: var(--lk-surface); border: 1px solid var(--lk-border-subtle); border-radius: 0.75rem;
            padding: 1rem 1.15rem; box-shadow: var(--lk-shadow);
        }
        .lk-dm-card-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-start; gap: 0.75rem; margin-bottom: 0.85rem; }
        .lk-dm-title { font-size: 1rem; font-weight: 700; margin: 0; color: var(--lk-text); }
        .lk-dm-sub { font-size: 0.82rem; color: var(--lk-text-muted); margin: 0.2rem 0 0; }
        .lk-dm-filters { display: flex; flex-wrap: wrap; gap: 0.55rem; align-items: center; margin-bottom: 0.85rem; }
        .lk-dm-input, .lk-dm-select, .lk-dm-textarea {
            background: var(--lk-surface-alt); color: var(--lk-text); border: 1px solid var(--lk-border);
            border-radius: 0.5rem; padding: 0.45rem 0.7rem; font-size: 0.84rem;
        }
        .lk-dm-input:focus, .lk-dm-select:focus, .lk-dm-textarea:focus {
            outline: 2px solid var(--lk-primary-border); border-color: var(--lk-primary);
        }
        .lk-dm-btn {
            display: inline-flex; align-items: center; gap: 0.35rem; padding: 0.45rem 0.85rem;
            border-radius: 0.5rem; border: 1px solid var(--lk-border); background: var(--lk-surface-alt);
            color: var(--lk-text); font-size: 0.82rem; font-weight: 600; cursor: pointer; text-decoration: none;
        }
        .lk-dm-btn:hover { background: var(--lk-surface-hover); }
        .lk-dm-btn:disabled { opacity: 0.6; cursor: not-allowed; }
        .lk-dm-btn-primary { background: var(--lk-primary); border-color: var(--lk-primary); color: #fff; }
        .lk-dm-btn-primary:hover { background: var(--lk-primary-hover); color: #fff; }
        .lk-dm-btn-danger { background: var(--lk-danger-soft); border-color: var(--lk-danger); color: var(--lk-danger-text); }
        .lk-dm-btn-sm { padding: 0.3rem 0.6rem; font-size: 0.76rem; }
        .lk-dm-banner {
            background: var(--lk-success-soft); border: 1px solid var(--lk-success-text); color: var(--lk-text);
            border-radius: 0.75rem; padding: 0.9rem 1rem; display: flex; flex-direction: column; gap: 0.5rem;
        }
        .lk-dm-table-wrap { width: 100%; overflow-x: auto; }
        .lk-dm-table { width: 100%; border-collapse: collapse; font-size: 0.83rem; }
        .lk-dm-table th, .lk-dm-table td {
            padding: 0.6rem 0.65rem; border-bottom: 1px solid var(--lk-border-subtle); text-align: left; vertical-align: top;
        }
        .lk-dm-table th { font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.03em; color: var(--lk-text-muted); background: var(--lk-surface-alt); }
        .lk-dm-badge {
            display: inline-flex; align-items: center; gap: 0.25rem; padding: 0.15rem 0.5rem;
            border-radius: 9999px; font-size: 0.72rem; font-weight: 700; white-space: nowrap;
        }
        .lk-dm-badge-success { background: var(--lk-success-soft); color: var(--lk-success-text); }
        .lk-dm-badge-info { background: var(--lk-info-soft); color: var(--lk-info-text); }
        .lk-dm-badge-amber { background: var(--lk-amber-soft); color: var(--lk-amber-text); border: 1px solid var(--lk-amber-border); }
        .lk-dm-badge-warning { background: #fef08a; color: #854d0e; border: 1px solid #facc15; }
        .dark .lk-dm-badge-warning { background: rgba(250, 204, 21, 0.22); color: #fde047; border: 1px solid rgba(250, 204, 21, 0.55); }
        .lk-dm-badge-danger { background: var(--lk-danger-soft); color: var(--lk-danger-text); }
        .lk-dm-badge-muted { background: var(--lk-surface-alt); color: var(--lk-text-muted); border: 1px solid var(--lk-border-subtle); }
        .lk-dm-code {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 0.78rem;
            background: var(--lk-code-bg); padding: 0.12rem 0.4rem; border-radius: 0.3rem; word-break: break-all;
        }
        .lk-dm-modal-backdrop {
            position: fixed; inset: 0; background: rgba(0, 0, 0, 0.55); z-index: 60;
            display: flex; align-items: center; justify-content: center; padding: 1rem;
        }
        .lk-dm-modal {
            background: var(--lk-surface); color: var(--lk-text); border: 1px solid var(--lk-border);
            border-radius: 0.85rem; width: 100%; max-width: 760px; max-height: 88vh; overflow-y: auto;
            padding: 1.15rem 1.25rem; box-shadow: 0 18px 40px rgba(0, 0, 0, 0.35);
        }
        .lk-dm-form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 0.8rem; }
        .lk-dm-field { display: flex; flex-direction: column; gap: 0.3rem; font-size: 0.82rem; }
        .lk-dm-field > span { font-weight: 600; color: var(--lk-text); }
        .lk-dm-err { color: var(--lk-danger-text); font-size: 0.76rem; }
        .lk-dm-progress { height: 0.65rem; border-radius: 9999px; background: var(--lk-surface-alt); overflow: hidden; display: flex; border: 1px solid var(--lk-border-subtle); }
        .lk-dm-progress-active { background: var(--lk-success-text); }
        .lk-dm-progress-idle { background: var(--lk-primary); }
        .lk-dm-pagination {
            display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center;
            gap: 0.65rem; margin-top: 0.85rem; padding-top: 0.75rem; border-top: 1px solid var(--lk-border-subtle);
        }
        .lk-dm-pagination-nav { display: flex; flex-wrap: wrap; align-items: center; gap: 0.35rem; }
        .lk-dm-pagination-dots { padding: 0 0.25rem; font-size: 0.82rem; color: var(--lk-text-muted); user-select: none; }
        .lk-dm-btn-primary[aria-current="page"]:disabled { opacity: 1; cursor: default; }
    </style>

    <div class="lk-dm-wrap">
        {{-- Top Bar Tabs --}}
        <div class="lk-dm-topbar">
            <div class="lk-dm-tabs" role="tablist">
                <button
                    type="button"
                    wire:click="setTab('{{ DeviceMonitor::TAB_DEVICES }}')"
                    class="lk-dm-tab {{ $activeTab === DeviceMonitor::TAB_DEVICES ? 'is-active' : '' }}"
                >
                    Perangkat &amp; Pairing ({{ $kpi['total'] }})
                </button>
                <button
                    type="button"
                    wire:click="setTab('{{ DeviceMonitor::TAB_SESSIONS }}')"
                    class="lk-dm-tab {{ $activeTab === DeviceMonitor::TAB_SESSIONS ? 'is-active' : '' }}"
                >
                    Riwayat Pemakaian
                </button>
                <button
                    type="button"
                    wire:click="setTab('{{ DeviceMonitor::TAB_SETTINGS }}')"
                    class="lk-dm-tab {{ $activeTab === DeviceMonitor::TAB_SETTINGS ? 'is-active' : '' }}"
                >
                    Rilis &amp; Pengaturan
                </button>
            </div>

            @if ($activeTab === DeviceMonitor::TAB_DEVICES)
                <div style="display:flex;flex-wrap:wrap;align-items:center;gap:0.65rem;">
                    <span class="lk-dm-sub" style="margin:0;font-size:0.75rem;">
                        @if ($monitorPollSec === 0)
                            Auto-refresh mati (Reverb / Manual)
                        @elseif ($anyModalOpen)
                            Auto-refresh dijeda
                        @else
                            Live · Auto-refresh {{ $monitorPollSec }} dtk
                        @endif
                    </span>
                    <button type="button" wire:click="openRegisterModal" class="lk-dm-btn lk-dm-btn-primary">
                        + Daftarkan PC / Laptop
                    </button>
                </div>
            @endif
        </div>

        {{-- One-Time Ready Package Banner --}}
        @if ($readyPackage)
            <div class="lk-dm-banner">
                <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:0.65rem;">
                    <div>
                        <strong>Paket Siap Pasang Siap Diunduh — {{ $readyPackage['asset_qr'] }} ({{ $readyPackage['asset_name'] }})</strong>
                        <div class="lk-dm-sub" style="color:var(--lk-text);">
                            Tautan paket ZIP hanya berlaku <strong>1× unduh</strong> hingga pukul <strong>{{ $readyPackage['expires_at'] }}</strong>. Token perangkat hanya ditampilkan sekali di sini:
                        </div>
                    </div>
                    <div style="display:flex;flex-wrap:wrap;gap:0.45rem;">
                        <a href="{{ $readyPackage['download_url'] }}" class="lk-dm-btn lk-dm-btn-primary">
                            📦 Download Paket Siap Pasang (.zip)
                        </a>
                        <button type="button" wire:click="dismissReadyPackage" class="lk-dm-btn">Tutup</button>
                    </div>
                </div>
                <div>
                    <code class="lk-dm-code">{{ $readyPackage['plain_token'] }}</code>
                </div>
            </div>
        @endif

        {{-- ============================================================= --}}
        {{-- TAB 1: PERANGKAT & PAIRING                                    --}}
        {{-- ============================================================= --}}
        @if ($activeTab === DeviceMonitor::TAB_DEVICES)
            <div
                @if (! $anyModalOpen && $monitorPollSec > 0) wire:poll.{{ $monitorPollSec }}s.visible @endif
                style="display:flex;flex-direction:column;gap:1rem;"
            >
            <div class="lk-dm-kpi-grid">
                <div class="lk-dm-kpi">
                    <div class="lk-dm-kpi-label">Total Terdaftar</div>
                    <div class="lk-dm-kpi-val">{{ number_format($kpi['total']) }}</div>
                </div>
                <div class="lk-dm-kpi">
                    <div class="lk-dm-kpi-label">🟢 Aktif Dipakai</div>
                    <div class="lk-dm-kpi-val is-success">{{ number_format($kpi['active']) }}</div>
                </div>
                <div class="lk-dm-kpi">
                    <div class="lk-dm-kpi-label">🔵 Standby (Layar Kunci)</div>
                    <div class="lk-dm-kpi-val is-info">{{ number_format($kpi['standby']) }}</div>
                </div>
                <div class="lk-dm-kpi">
                    <div class="lk-dm-kpi-label">⚫ Offline / Mati</div>
                    <div class="lk-dm-kpi-val">{{ number_format($kpi['offline']) }}</div>
                </div>
                <div class="lk-dm-kpi">
                    <div class="lk-dm-kpi-label">⚠️ Alert Hardware</div>
                    <div class="lk-dm-kpi-val {{ $kpi['alert'] > 0 ? 'is-danger' : '' }}">{{ number_format($kpi['alert']) }}</div>
                </div>
            </div>

            <div class="lk-dm-card">
                <div class="lk-dm-filters">
                    <select wire:model.live="deviceLocationId" class="lk-dm-select">
                        <option value="">Semua Ruangan</option>
                        @foreach ($locations as $loc)
                            <option value="{{ $loc->id }}">{{ $loc->label }}</option>
                        @endforeach
                    </select>

                    <button
                        type="button"
                        wire:click="openRoomUnlockModal"
                        class="lk-dm-btn"
                        title="Aktifkan atau cabut Mode Khusus untuk semua PC aktif dalam 1 ruangan"
                    >
                        🔓 Mode Khusus Ruangan
                    </button>

                    <button
                        type="button"
                        wire:click="openRoomLockModal"
                        class="lk-dm-btn"
                        title="Kunci atau buka kunci layar sementara untuk semua PC aktif dalam 1 ruangan"
                    >
                        🔒 Kunci Layar Ruangan
                    </button>

                    <button
                        type="button"
                        wire:click="openRoomLogoutModal"
                        class="lk-dm-btn lk-dm-btn-danger"
                        title="Akhiri sesi aktif secara paksa untuk semua PC aktif dalam 1 ruangan"
                    >
                        ⏏ Logout Paksa Ruangan
                    </button>

                    <input
                        type="text"
                        wire:model.live.debounce.300ms="deviceSearch"
                        placeholder="Cari QR / Nama Alat / Hostname / IP / MAC..."
                        class="lk-dm-input"
                        style="min-width:260px;flex:1;"
                    />

                    <label style="display:inline-flex;align-items:center;gap:0.4rem;font-size:0.83rem;cursor:pointer;">
                        <input type="checkbox" wire:model.live="deviceAlertOnly" />
                        <span>Hanya Alert Hardware</span>
                    </label>
                </div>

                @if ($devices->isEmpty())
                    <p class="lk-dm-sub">Belum ada PC/Laptop terdaftar yang cocok dengan filter saat ini.</p>
                @else
                    <div class="lk-dm-table-wrap">
                        <table class="lk-dm-table">
                            <thead>
                                <tr>
                                    <th>Unit &amp; Ruangan</th>
                                    <th>Identitas Windows / Jaringan</th>
                                    <th>Status &amp; Terakhir Sync</th>
                                    <th>Policy Efektif</th>
                                    <th>Kesehatan Hardware</th>
                                    <th>Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($devices as $dc)
                                    @php
                                        $isInUse = in_array((int) $dc->id, $activeClientIds, true);
                                        $activeSession = $activeSessionsByClient[(int) $dc->id] ?? null;
                                        $isStandby = in_array((int) $dc->id, $standbyClientIds, true);
                                        $isScreenLocked = $dc->isScreenLocked();
                                        $effLevel = $dc->effectiveTrackingLevel();
                                        $effDdmm = $dc->effectiveRequireDdmm();
                                        $effAuthMode = $dc->effectiveAuthMode();
                                        $tamper = $recentTampers[(int) $dc->id] ?? null;
                                    @endphp
                                    <tr>
                                        <td>
                                            <div><code class="lk-dm-code">{{ $dc->assetItem?->nomor_seri_atau_qr ?? '-' }}</code></div>
                                            <div style="font-weight:700;margin-top:0.2rem;">{{ $dc->assetItem?->asset?->nama_alat ?? 'Unit Inventaris' }}</div>
                                            <div class="lk-dm-sub">
                                                {{ $dc->assetItem?->location?->label ?? '-' }}
                                                @if ($dc->assetItem?->storage_spot)
                                                    · {{ $dc->assetItem->storage_spot }}
                                                @endif
                                            </div>
                                        </td>
                                        <td>
                                            <div style="font-weight:600;">{{ $dc->hostname ?: 'Belum terhubung' }}</div>
                                            <div class="lk-dm-sub">{{ $dc->os_version ?: '—' }}</div>
                                            <div class="lk-dm-sub">
                                                IP: <code>{{ $dc->last_ip ?: '-' }}</code>
                                                @if ($dc->last_mac)
                                                    · MAC: <code>{{ $dc->last_mac }}</code>
                                                @endif
                                            </div>
                                            @if ($dc->agent_version)
                                                <div class="lk-dm-sub">Agent v{{ $dc->agent_version }}</div>
                                            @endif
                                        </td>
                                        <td>
                                            @if (! $dc->is_active)
                                                <span class="lk-dm-badge lk-dm-badge-danger">Nonaktif</span>
                                            @elseif ($isInUse)
                                                <span class="lk-dm-badge lk-dm-badge-success">🟢 Aktif Dipakai</span>
                                                @if ($activeSession)
                                                    @if ($activeSession['is_technician'])
                                                        @php
                                                            $techName = trim((string) ($activeSession['borrower_name'] ?? ''));
                                                            $techLabel = ($techName !== '' && ! in_array(strtolower($techName), ['teknisi', 'mode teknisi'], true))
                                                                ? "🔧 Mode Teknisi · {$techName}"
                                                                : '🔧 Mode Teknisi';
                                                        @endphp
                                                        <div style="margin-top:0.3rem;">
                                                            <span class="lk-dm-badge lk-dm-badge-warning" style="white-space:normal;">
                                                                {{ $techLabel }}
                                                            </span>
                                                        </div>
                                                    @elseif (! ($dc->isUnlockActive() && trim((string) $dc->unlock_borrower_name) === trim((string) ($activeSession['borrower_name'] ?? ''))))
                                                        @php
                                                            $activeUserLabel = $activeSession['borrower_name']
                                                                .(filled($activeSession['borrower_group'] ?? null) ? ' · '.$activeSession['borrower_group'] : '');
                                                        @endphp
                                                        <div class="lk-dm-sub" style="margin-top:0.25rem;color:var(--lk-text);font-weight:600;">
                                                            👤 {{ $activeUserLabel }}
                                                        </div>
                                                    @endif
                                                @endif
                                            @elseif ($isStandby)
                                                <span class="lk-dm-badge lk-dm-badge-info">🔵 Standby (Layar Kunci)</span>
                                            @else
                                                <span class="lk-dm-badge lk-dm-badge-muted">⚫ Offline / Mati</span>
                                            @endif

                                            @if ($isScreenLocked)
                                                <div style="margin-top:0.3rem;">
                                                    <span class="lk-dm-badge lk-dm-badge-warning" style="white-space:normal;">
                                                        🔒 Layar Dikunci (s/d {{ $dc->screen_lock_until?->format('H:i') }})
                                                    </span>
                                                    @if (filled($dc->screen_lock_message))
                                                        <div class="lk-dm-sub" style="margin-top:0.15rem;max-width:240px;">
                                                            {{ $dc->screen_lock_message }}
                                                        </div>
                                                    @endif
                                                </div>
                                            @endif

                                            @if ($dc->isUnlockActive())
                                                <div style="margin-top:0.3rem;">
                                                    <span class="lk-dm-badge lk-dm-badge-amber" style="white-space:normal;">
                                                        @if ($dc->unlock_mode === \App\Models\DeviceClient::UNLOCK_MODE_EVENT)
                                                            🔓 Agenda: {{ $dc->unlock_borrower_name }} (s/d {{ $dc->unlock_until?->format('d M H:i') }})
                                                        @else
                                                            🔓 Dipinjam: {{ $dc->unlock_borrower_name }} (s/d {{ $dc->unlock_until?->format('d M H:i') }})
                                                        @endif
                                                    </span>
                                                </div>
                                            @endif

                                            @if ($tamper)
                                                <div style="margin-top:0.3rem;">
                                                    <span class="lk-dm-badge lk-dm-badge-danger" style="white-space:normal;">
                                                        🚨 Sempat Dimatikan ({{ $tamper['time'] }} · {{ $tamper['borrower'] }})
                                                    </span>
                                                </div>
                                            @endif

                                            <div class="lk-dm-sub" style="margin-top:0.25rem;">
                                                {{ $dc->last_seen_at ? $dc->last_seen_at->diffForHumans() : 'Belum pernah sync' }}
                                            </div>
                                        </td>
                                        <td>
                                            <div style="display:flex;flex-wrap:wrap;gap:0.25rem;">
                                                <span class="lk-dm-badge lk-dm-badge-info">
                                                    Lv {{ $effLevel }}{{ $dc->tracking_level_override !== null ? ' (Override)' : '' }}
                                                </span>
                                                <span class="lk-dm-badge {{ $effAuthMode === \App\Models\DeviceClient::AUTH_MODE_PASSWORD ? 'lk-dm-badge-amber' : 'lk-dm-badge-success' }}">
                                                    {{ $effAuthMode === \App\Models\DeviceClient::AUTH_MODE_PASSWORD ? '🔐 Mode Aman' : '⚡ Mode Cepat' }}{{ $dc->auth_mode_override !== null ? ' (Override)' : '' }}
                                                </span>
                                                @if ($effDdmm)
                                                    <span class="lk-dm-badge lk-dm-badge-muted">
                                                        DDMM Legacy
                                                    </span>
                                                @endif
                                            </div>
                                        </td>
                                        <td>
                                            @if (filled($dc->hardware_alert))
                                                <span class="lk-dm-badge lk-dm-badge-danger">⚠️ Alert</span>
                                                <div class="lk-dm-sub" style="color:var(--lk-danger-text);margin-top:0.2rem;">
                                                    {{ $dc->hardware_alert }}
                                                </div>
                                            @elseif (is_array($dc->hardware_current) && $dc->hardware_current !== [])
                                                <span class="lk-dm-badge lk-dm-badge-success">Normal</span>
                                                <div class="lk-dm-sub" style="margin-top:0.2rem;">
                                                    @if (isset($dc->hardware_current['ram_gb']))
                                                        RAM {{ $dc->hardware_current['ram_gb'] }} GB
                                                    @endif
                                                    @if (isset($dc->hardware_current['disk_free_percent']))
                                                        · Disk bebas {{ $dc->hardware_current['disk_free_percent'] }}%
                                                    @endif
                                                </div>
                                            @else
                                                <span class="lk-dm-sub">Belum ada telemetry</span>
                                            @endif
                                        </td>
                                        <td>
                                            <div style="display:flex;flex-wrap:wrap;gap:0.35rem;">
                                                <button
                                                    type="button"
                                                    wire:click="openUnlockModal({{ $dc->id }})"
                                                    class="lk-dm-btn lk-dm-btn-sm"
                                                >
                                                    🔓 Mode Khusus
                                                </button>

                                                @if ($isScreenLocked)
                                                    <button
                                                        type="button"
                                                        wire:click="unlockDeviceScreen({{ $dc->id }})"
                                                        class="lk-dm-btn lk-dm-btn-sm"
                                                    >
                                                        🔓 Buka Layar
                                                    </button>
                                                @else
                                                    <button
                                                        type="button"
                                                        wire:click="openLockModal({{ $dc->id }})"
                                                        class="lk-dm-btn lk-dm-btn-sm"
                                                    >
                                                        🔒 Kunci Layar
                                                    </button>
                                                @endif

                                                @if ($isInUse || $dc->isUnlockActive())
                                                    <button
                                                        type="button"
                                                        wire:click="forceLogoutDevice({{ $dc->id }})"
                                                        wire:confirm="Akhiri sesi aktif pada PC ini secara paksa dan kembalikan ke layar Check-In?"
                                                        class="lk-dm-btn lk-dm-btn-sm lk-dm-btn-danger"
                                                    >
                                                        ⏏ Logout Paksa
                                                    </button>
                                                @endif

                                                @if ($canManageSensitive)
                                                    <button
                                                        type="button"
                                                        wire:click="rotateAndPreparePackage({{ $dc->id }})"
                                                        wire:confirm="Rotasi token akan mencabut token lama perangkat ini dan menyiapkan Paket ZIP baru. Lanjutkan?"
                                                        class="lk-dm-btn lk-dm-btn-sm lk-dm-btn-primary"
                                                    >
                                                        📦 Siapkan Paket
                                                    </button>
                                                    <button
                                                        type="button"
                                                        wire:click="openEditOverrideModal({{ $dc->id }})"
                                                        class="lk-dm-btn lk-dm-btn-sm"
                                                    >
                                                        Edit Override
                                                    </button>
                                                @endif

                                                @if ($tamper)
                                                    <button
                                                        type="button"
                                                        wire:click="dismissTamperAlert({{ $dc->id }})"
                                                        wire:confirm="Tandai alert anti-tamper pada perangkat ini sebagai selesai dan sembunyikan dari daftar?"
                                                        class="lk-dm-btn lk-dm-btn-sm"
                                                    >
                                                        ✓ Bersihkan Alert
                                                    </button>
                                                @endif

                                                @if (filled($dc->hardware_alert) || ! empty($dc->hardware_current))
                                                    <button
                                                        type="button"
                                                        wire:click="resetHardwareBaseline({{ $dc->id }})"
                                                        class="lk-dm-btn lk-dm-btn-sm"
                                                    >
                                                        Reset Baseline
                                                    </button>
                                                @endif

                                                @if ($canManageSensitive)
                                                    <button
                                                        type="button"
                                                        wire:click="deleteDevicePairing({{ $dc->id }})"
                                                        wire:confirm="Hapus pairing perangkat ini? Token perangkat akan dicabut permanen."
                                                        class="lk-dm-btn lk-dm-btn-sm lk-dm-btn-danger"
                                                    >
                                                        Hapus
                                                    </button>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
            </div>
        @endif

        {{-- ============================================================= --}}
        {{-- TAB 2: RIWAYAT PEMAKAIAN                                      --}}
        {{-- ============================================================= --}}
        @if ($activeTab === DeviceMonitor::TAB_SESSIONS)
            @php
                $usageReportQuery = array_filter([
                    'date_from' => $sessionDateFrom,
                    'date_to' => $sessionDateTo,
                    'location_id' => $sessionLocationId,
                    'device_client_id' => $sessionDeviceClientId,
                    'borrower_group' => $sessionBorrowerGroup,
                    'search' => trim($sessionSearch),
                ], fn ($v): bool => $v !== null && $v !== '');
            @endphp
            <div class="lk-dm-card">
                <div class="lk-dm-card-head">
                    <div>
                        <h3 class="lk-dm-title">Riwayat &amp; Laporan Pemakaian PC / Laptop Lab</h3>
                        <p class="lk-dm-sub">Cetak laporan resmi A4/F4 bertanda tangan 3 pihak atau ekspor Excel (.xlsx) mengikuti filter aktif di bawah.</p>
                    </div>
                    <div style="display:flex;flex-wrap:wrap;gap:0.45rem;">
                        <a
                            href="{{ route('reports.device-usage.print', $usageReportQuery) }}"
                            target="_blank"
                            rel="noopener"
                            class="lk-dm-btn lk-dm-btn-primary"
                        >
                            🖨 Cetak Laporan (A4/F4)
                        </a>
                        <a
                            href="{{ route('reports.device-usage.export-excel', $usageReportQuery) }}"
                            class="lk-dm-btn"
                        >
                            📊 Export Excel (.xlsx)
                        </a>
                    </div>
                </div>

                <div class="lk-dm-filters">
                    <label class="lk-dm-field">
                        <span>Dari Tanggal</span>
                        <input type="date" wire:model.live="sessionDateFrom" class="lk-dm-input" />
                    </label>
                    <label class="lk-dm-field">
                        <span>Sampai</span>
                        <input type="date" wire:model.live="sessionDateTo" class="lk-dm-input" />
                    </label>
                    <label class="lk-dm-field">
                        <span>Ruangan</span>
                        <select wire:model.live="sessionLocationId" class="lk-dm-select">
                            <option value="">Semua Ruangan</option>
                            @foreach ($locations as $loc)
                                <option value="{{ $loc->id }}">{{ $loc->label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="lk-dm-field">
                        <span>Perangkat</span>
                        <select wire:model.live="sessionDeviceClientId" class="lk-dm-select" style="max-width:220px;">
                            <option value="">Semua Perangkat</option>
                            @foreach ($allDeviceOptions as $dcId => $dcLabel)
                                <option value="{{ $dcId }}">{{ $dcLabel }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="lk-dm-field">
                        <span>Kelas / Grup</span>
                        <select wire:model.live="sessionBorrowerGroup" class="lk-dm-select">
                            <option value="">Semua Grup</option>
                            @foreach ($groupOptions as $grp)
                                <option value="{{ $grp }}">{{ $grp }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="lk-dm-field" style="flex:1;min-width:190px;">
                        <span>Cari Nama / NIS / Keperluan</span>
                        <input type="text" wire:model.live.debounce.300ms="sessionSearch" placeholder="Nama, NIS/NIP, mapel..." class="lk-dm-input" />
                    </label>
                </div>

                @if ($canDeleteSessions)
                    <div
                        style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:0.65rem;padding:0.65rem 0.85rem;margin-bottom:0.85rem;border-radius:0.6rem;background:var(--lk-danger-soft);border:1px solid var(--lk-danger);color:var(--lk-text);font-size:0.82rem;"
                    >
                        <div style="font-weight:600;color:var(--lk-danger-text);">
                            🔓 Mode Hapus Riwayat Aktif (s/d {{ $sessionDeleteUnlockedUntil?->format('H:i') }}) — Centang sesi yang ingin dihapus.
                        </div>
                        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:0.45rem;">
                            <button
                                type="button"
                                wire:click="deleteSelectedSessions"
                                wire:confirm="Hapus permanen {{ count($selectedSessionIds) }} riwayat sesi terpilih? Tindakan ini tidak bisa dibatalkan."
                                @disabled(count($selectedSessionIds) === 0)
                                class="lk-dm-btn lk-dm-btn-danger lk-dm-btn-sm"
                            >
                                🗑 Hapus Terpilih ({{ count($selectedSessionIds) }})
                            </button>
                            <button
                                type="button"
                                wire:click="lockSessionDelete"
                                class="lk-dm-btn lk-dm-btn-sm"
                            >
                                🔒 Kunci Sekarang
                            </button>
                        </div>
                    </div>
                @endif

                @if (! $sessions || $sessions->isEmpty())
                    <p class="lk-dm-sub">Belum ada riwayat pemakaian perangkat pada rentang &amp; filter tersebut.</p>
                @else
                    <div class="lk-dm-table-wrap">
                        <table class="lk-dm-table">
                            <thead>
                                <tr>
                                    @if ($canDeleteSessions)
                                        <th style="width:36px;text-align:center;">
                                            <input
                                                type="checkbox"
                                                wire:model.live="selectAllSessionsOnPage"
                                                title="Pilih semua di halaman ini"
                                                aria-label="Pilih semua riwayat sesi di halaman ini"
                                            />
                                        </th>
                                    @endif
                                    <th>Waktu</th>
                                    <th>Perangkat</th>
                                    <th>Pengguna</th>
                                    <th>Keperluan</th>
                                    <th>Durasi</th>
                                    <th>Level / Sumber</th>
                                    <th>Status Selesai</th>
                                    <th>Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($sessions as $s)
                                    <tr wire:key="session-row-{{ $s->id }}">
                                        @if ($canDeleteSessions)
                                            <td style="text-align:center;">
                                                <input
                                                    type="checkbox"
                                                    wire:model.live="selectedSessionIds"
                                                    value="{{ $s->id }}"
                                                    aria-label="Pilih sesi {{ $s->borrower_name }}"
                                                />
                                            </td>
                                        @endif
                                        <td>
                                            <div style="font-weight:600;">{{ $s->started_at?->format('d M Y H:i') ?? '-' }}</div>
                                            <div class="lk-dm-sub">
                                                s/d {{ $s->ended_at ? $s->ended_at->format('H:i') : 'Aktif' }}
                                            </div>
                                        </td>
                                        <td>
                                            <code class="lk-dm-code">{{ $s->assetItem?->nomor_seri_atau_qr ?? '-' }}</code>
                                            <div class="lk-dm-sub">{{ $s->assetItem?->asset?->nama_alat ?? '-' }}</div>
                                        </td>
                                        <td>
                                            <div style="font-weight:600;">{{ $s->borrower_name }}</div>
                                            <div class="lk-dm-sub">
                                                {{ $s->borrower_code ?: '-' }}
                                                @if ($s->borrower_group)
                                                    · {{ $s->borrower_group }}
                                                @endif
                                            </div>
                                        </td>
                                        <td>{{ $s->purpose ?: '—' }}</td>
                                        <td>
                                            <strong>{{ $s->duration_minutes }} mnt</strong>
                                            @if ($s->tracking_level >= 2)
                                                <div class="lk-dm-sub">Aktif {{ $s->active_minutes }}m · Idle {{ $s->idle_minutes }}m</div>
                                            @endif
                                        </td>
                                        <td>
                                            <span class="lk-dm-badge lk-dm-badge-info">Lv {{ $s->tracking_level }}</span>
                                            <div class="lk-dm-sub" style="margin-top:0.2rem;">{{ $s->sync_source }}</div>
                                        </td>
                                        <td>
                                            @php
                                                $endReasonLabel = match ($s->end_reason) {
                                                    \App\Models\DeviceUsageSession::END_REASON_UNLOCK_EXPIRED => 'Mode Khusus Selesai',
                                                    \App\Models\DeviceUsageSession::END_REASON_FORCE_LOGOUT => 'Logout Paksa',
                                                    default => $s->end_reason,
                                                };
                                                $endReasonClass = match ($s->end_reason) {
                                                    'active' => 'lk-dm-badge-success',
                                                    'force_logout' => 'lk-dm-badge-danger',
                                                    'unclean_recovery', 'unlock_expired' => 'lk-dm-badge-amber',
                                                    default => 'lk-dm-badge-muted',
                                                };
                                            @endphp
                                            <span class="lk-dm-badge {{ $endReasonClass }}">
                                                {{ $endReasonLabel }}
                                            </span>
                                        </td>
                                        <td>
                                            <div style="display:flex;flex-wrap:wrap;gap:0.35rem;">
                                                <button type="button" wire:click="openSessionDetail({{ $s->id }})" class="lk-dm-btn lk-dm-btn-sm">
                                                    Detail
                                                </button>
                                                @if ($canDeleteSessions)
                                                    <button
                                                        type="button"
                                                        wire:click="deleteSession({{ $s->id }})"
                                                        wire:confirm="Hapus permanen riwayat sesi ini?"
                                                        class="lk-dm-btn lk-dm-btn-danger lk-dm-btn-sm"
                                                    >
                                                        Hapus
                                                    </button>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="lk-dm-pagination">
                        <div class="lk-dm-sub" style="margin:0;">
                            Menampilkan {{ $sessions->firstItem() }}–{{ $sessions->lastItem() }} dari {{ number_format($sessions->total()) }} sesi
                        </div>

                        @if ($sessions->hasPages())
                            @php
                                $currentPage = $sessions->currentPage();
                                $lastPage = $sessions->lastPage();
                                $windowStart = max(1, $currentPage - 2);
                                $windowEnd = min($lastPage, $currentPage + 2);
                                $pageLinks = [];

                                if ($windowStart > 1) {
                                    $pageLinks[] = 1;
                                    if ($windowStart > 2) {
                                        $pageLinks[] = '...';
                                    }
                                }
                                for ($p = $windowStart; $p <= $windowEnd; $p++) {
                                    $pageLinks[] = $p;
                                }
                                if ($windowEnd < $lastPage) {
                                    if ($windowEnd < $lastPage - 1) {
                                        $pageLinks[] = '...';
                                    }
                                    $pageLinks[] = $lastPage;
                                }
                            @endphp
                            <nav class="lk-dm-pagination-nav" aria-label="Navigasi halaman riwayat pemakaian">
                                <button
                                    type="button"
                                    wire:click="previousPage('sessionsPage')"
                                    wire:loading.attr="disabled"
                                    @disabled($sessions->onFirstPage())
                                    class="lk-dm-btn lk-dm-btn-sm"
                                >
                                    &larr; Sebelumnya
                                </button>

                                @foreach ($pageLinks as $pageItem)
                                    @if ($pageItem === '...')
                                        <span
                                            wire:key="sessions-page-dots-{{ $loop->index }}"
                                            class="lk-dm-pagination-dots"
                                            aria-hidden="true"
                                        >&hellip;</span>
                                    @elseif ($pageItem === $currentPage)
                                        <button
                                            type="button"
                                            wire:key="sessions-page-{{ $pageItem }}"
                                            disabled
                                            aria-current="page"
                                            class="lk-dm-btn lk-dm-btn-sm lk-dm-btn-primary"
                                        >
                                            {{ $pageItem }}
                                        </button>
                                    @else
                                        <button
                                            type="button"
                                            wire:key="sessions-page-{{ $pageItem }}"
                                            wire:click="gotoPage({{ $pageItem }}, 'sessionsPage')"
                                            wire:loading.attr="disabled"
                                            class="lk-dm-btn lk-dm-btn-sm"
                                        >
                                            {{ $pageItem }}
                                        </button>
                                    @endif
                                @endforeach

                                <button
                                    type="button"
                                    wire:click="nextPage('sessionsPage')"
                                    wire:loading.attr="disabled"
                                    @disabled(! $sessions->hasMorePages())
                                    class="lk-dm-btn lk-dm-btn-sm"
                                >
                                    Berikutnya &rarr;
                                </button>
                            </nav>
                        @endif
                    </div>
                @endif
            </div>
        @endif

        {{-- ============================================================= --}}
        {{-- TAB 3: RILIS & PENGATURAN                                     --}}
        {{-- ============================================================= --}}
        @if ($activeTab === DeviceMonitor::TAB_SETTINGS)
            {{-- Blok 1: Unduh Agent (Superadmin, KKK, & Toolman) --}}
            <div class="lk-dm-card">
                <div class="lk-dm-card-head">
                    <div>
                        <h3 class="lk-dm-title">Unduh LATEKAJE Lab Agent (Windows 10/11)</h3>
                        <p class="lk-dm-sub">Untuk update versi .exe di PC/Laptop yang sudah terpasang tanpa menimpa <code>config.json</code>.</p>
                    </div>
                    <div style="display:flex;flex-wrap:wrap;gap:0.45rem;">
                        @if ($currentRelease && $currentRelease['exists'])
                            <a href="{{ route('files.agent.update-package') }}" class="lk-dm-btn lk-dm-btn-primary">
                                📦 Download Paket Update (.zip)
                            </a>
                            <a href="{{ route('files.agent.download') }}" class="lk-dm-btn">
                                ⬇ Download LATEKAJE-Agent.exe (v{{ $currentRelease['version'] }})
                            </a>
                        @endif
                        <a href="{{ route('files.agent.install-script') }}" class="lk-dm-btn">
                            ⬇ Download install-agent.ps1
                        </a>
                    </div>
                </div>

                @if ($currentRelease && $currentRelease['exists'])
                    <div class="lk-dm-form-grid">
                        <div>
                            <div class="lk-dm-sub">Versi Aktif</div>
                            <strong>v{{ $currentRelease['version'] }} ({{ $currentRelease['filename'] }})</strong>
                        </div>
                        <div>
                            <div class="lk-dm-sub">Ukuran File</div>
                            <strong>{{ DeviceAgentReleaseService::formatBytes((int) $currentRelease['size']) }}</strong>
                        </div>
                        <div>
                            <div class="lk-dm-sub">Diunggah Pada</div>
                            <strong>{{ $currentRelease['uploaded_at'] ?: '-' }}</strong>
                        </div>
                        <div>
                            <div class="lk-dm-sub">SHA-256</div>
                            <code class="lk-dm-code">{{ $currentRelease['sha256'] }}</code>
                        </div>
                    </div>
                    @if ($currentRelease['changelog'] !== '')
                        <div style="margin-top:0.75rem;">
                            <div class="lk-dm-sub">Catatan Rilis (Changelog)</div>
                            <div style="white-space:pre-line;font-size:0.84rem;margin-top:0.2rem;">{{ $currentRelease['changelog'] }}</div>
                        </div>
                    @endif
                @else
                    <p class="lk-dm-sub">Belum ada rilis <code>LATEKAJE-Agent.exe</code> yang diunggah. Anda tetap dapat mengunduh <code>install-agent.ps1</code> dan paket konfigurasi ZIP dari Tab 1.</p>
                @endif
            </div>

            {{-- Blok 2: Kelola Rilis .exe (API-Only — Khusus Superadmin & KKK) --}}
            @if ($canManageSensitive)
                <div class="lk-dm-card">
                    <div class="lk-dm-card-head">
                        <div>
                            <h3 class="lk-dm-title">Kelola Rilis Binary (.exe) — Privat</h3>
                            <p class="lk-dm-sub">File disimpan di penyimpanan privat server (maks 80 MB, divalidasi header biner PE <code>MZ</code>).</p>
                        </div>
                        @if ($currentRelease && $currentRelease['exists'])
                            <button
                                type="button"
                                wire:click="deleteRelease"
                                wire:confirm="Hapus file rilis LATEKAJE-Agent.exe aktif dari server?"
                                class="lk-dm-btn lk-dm-btn-danger lk-dm-btn-sm"
                            >
                                Hapus Rilis Aktif
                            </button>
                        @endif
                    </div>

                    <div style="padding:0.75rem 0.9rem;border-radius:0.6rem;background:var(--lk-surface-alt);border:1px solid var(--lk-border);font-size:0.83rem;line-height:1.5;">
                        <strong>Unggah Rilis Khusus via REST API v1:</strong>
                        Unggah binary <code>LATEKAJE-Agent.exe</code> dari browser dinonaktifkan demi keandalan &amp; keamanan file besar.
                        Gunakan endpoint <code class="lk-dm-code">POST /api/v1/agent/releases</code> dengan Sanctum Bearer token ber-scope <code class="lk-dm-code">releases:upload</code>
                        (hapus rilis via API: <code class="lk-dm-code">DELETE /api/v1/agent/releases/current</code>).
                    </div>
                </div>

                {{-- Blok 3: Pengaturan Global Agent (Khusus Superadmin & KKK) --}}
                <div class="lk-dm-card">
                    <div class="lk-dm-card-head">
                        <div>
                            <h3 class="lk-dm-title">Pengaturan Global LATEKAJE Lab Agent</h3>
                            <p class="lk-dm-sub">Berlaku otomatis untuk semua perangkat yang tidak memiliki override khusus di Tab 1.</p>
                        </div>
                    </div>

                    <form wire:submit="saveGlobalSettings" style="display:flex;flex-direction:column;gap:0.85rem;">
                        <div class="lk-dm-form-grid">
                            <label class="lk-dm-field">
                                <span>Level Tracking Default (0–3)</span>
                                <select wire:model="settingDefaultLevel" class="lk-dm-select">
                                    @foreach ($levelOptions as $lvlVal => $lvlLabel)
                                        <option value="{{ $lvlVal }}">{{ $lvlLabel }}</option>
                                    @endforeach
                                </select>
                                @error('settingDefaultLevel') <span class="lk-dm-err">{{ $message }}</span> @enderror
                            </label>

                            <label class="lk-dm-field">
                                <span>Mode Login Agent</span>
                                <select wire:model="settingAuthMode" class="lk-dm-select">
                                    @foreach ($authModeOptions as $amVal => $amLabel)
                                        <option value="{{ $amVal }}">{{ $amLabel }}</option>
                                    @endforeach
                                </select>
                                @error('settingAuthMode') <span class="lk-dm-err">{{ $message }}</span> @enderror
                            </label>

                            <label class="lk-dm-field">
                                <span>Interval Sinkronisasi (60–1800 detik)</span>
                                <input type="number" min="60" max="1800" wire:model="settingSyncIntervalSec" class="lk-dm-input" />
                                @error('settingSyncIntervalSec') <span class="lk-dm-err">{{ $message }}</span> @enderror
                            </label>

                            <label class="lk-dm-field">
                                <span>Retensi Detail Log (30–730 hari)</span>
                                <input type="number" min="30" max="730" wire:model="settingRetentionDays" class="lk-dm-input" />
                                @error('settingRetentionDays') <span class="lk-dm-err">{{ $message }}</span> @enderror
                            </label>

                            <label class="lk-dm-field">
                                <span>Auto-Refresh Tab 1 Monitor</span>
                                <select wire:model="settingMonitorPollSec" class="lk-dm-select">
                                    @foreach ($monitorPollOptions as $pollSec => $pollLabel)
                                        <option value="{{ $pollSec }}">{{ $pollLabel }}</option>
                                    @endforeach
                                </select>
                                @error('settingMonitorPollSec') <span class="lk-dm-err">{{ $message }}</span> @enderror
                            </label>

                            <label class="lk-dm-field">
                                <span>Batas Deteksi Offline PC (30–600 detik)</span>
                                <input type="number" min="30" max="600" wire:model="settingOfflineThresholdSec" class="lk-dm-input" />
                                @error('settingOfflineThresholdSec') <span class="lk-dm-err">{{ $message }}</span> @enderror
                            </label>

                            <label class="lk-dm-field">
                                <span>Cooldown WA Anti-Tamper per PC (1–120 menit)</span>
                                <input type="number" min="1" max="120" wire:model="settingTamperWaCooldownMin" class="lk-dm-input" />
                                @error('settingTamperWaCooldownMin') <span class="lk-dm-err">{{ $message }}</span> @enderror
                            </label>

                            <label class="lk-dm-field">
                                <span>Durasi Tampil Badge Anti-Tamper (1–168 jam)</span>
                                <input type="number" min="1" max="168" wire:model="settingTamperBadgeHours" class="lk-dm-input" />
                                @error('settingTamperBadgeHours') <span class="lk-dm-err">{{ $message }}</span> @enderror
                            </label>

                            <label class="lk-dm-field">
                                <span>PIN Mode Teknisi Baru (Opsional)</span>
                                <input
                                    type="password"
                                    wire:model="settingTechnicianPin"
                                    placeholder="{{ $hasTechnicianPin ? 'Kosongkan untuk mempertahankan PIN saat ini' : 'Isi 4-32 karakter' }}"
                                    autocomplete="new-password"
                                    class="lk-dm-input"
                                />
                                @error('settingTechnicianPin') <span class="lk-dm-err">{{ $message }}</span> @enderror
                            </label>

                            <label class="lk-dm-field">
                                <span>Nomor / JID WA Khusus Alert Anti-Tamper (Opsional — kosongkan untuk memakai target Pengaturan WA utama)</span>
                                <input
                                    type="text"
                                    wire:model="settingTamperWaTarget"
                                    maxlength="120"
                                    placeholder="Kosongkan untuk target WA utama (cth: 62812xxx atau 120363xxx@g.us)"
                                    class="lk-dm-input"
                                />
                                @error('settingTamperWaTarget') <span class="lk-dm-err">{{ $message }}</span> @enderror
                            </label>
                        </div>

                        <div style="display:flex;flex-wrap:wrap;gap:1.2rem;">
                            <label style="display:inline-flex;align-items:center;gap:0.45rem;font-size:0.85rem;cursor:pointer;">
                                <input type="checkbox" wire:model="settingRequireDdmm" />
                                <span>Wajib Verifikasi 4 Digit Tanggal Lahir (DDMM)</span>
                            </label>

                            <label style="display:inline-flex;align-items:center;gap:0.45rem;font-size:0.85rem;cursor:pointer;">
                                <input type="checkbox" wire:model="settingPopupRequired" />
                                <span>Popup Check-in Wajib Diisi Saat Login Windows</span>
                            </label>

                            <label style="display:inline-flex;align-items:center;gap:0.45rem;font-size:0.85rem;cursor:pointer;">
                                <input type="checkbox" wire:model="settingTamperWaEnabled" />
                                <span>Kirim Alert WhatsApp Otomatis Jika Agent Dimatikan Paksa (Anti-Tamper)</span>
                            </label>
                        </div>

                        <div>
                            <button type="submit" class="lk-dm-btn lk-dm-btn-primary">
                                Simpan Pengaturan Global
                            </button>
                        </div>
                    </form>
                </div>

                {{-- Blok 4: Akses Hapus Riwayat Sesi (Default Terkunci — Khusus Superadmin & KKK) --}}
                <div class="lk-dm-card">
                    <div class="lk-dm-card-head">
                        <div>
                            <h3 class="lk-dm-title">Akses Hapus Riwayat Sesi Pemakaian</h3>
                            <p class="lk-dm-sub">Tombol &amp; checkbox hapus di Tab Riwayat Pemakaian hanya muncul untuk Super Admin &amp; KKK selama timer aktif, lalu terkunci otomatis saat waktu habis.</p>
                        </div>
                        @if ($sessionDeleteUnlockedUntil)
                            <span class="lk-dm-badge lk-dm-badge-danger">
                                🔓 Terbuka s/d {{ $sessionDeleteUnlockedUntil->format('d M Y H:i') }}
                            </span>
                        @else
                            <span class="lk-dm-badge lk-dm-badge-success">
                                🔒 Terkunci (Default — Hapus Riwayat Nonaktif)
                            </span>
                        @endif
                    </div>

                    @if ($sessionDeleteUnlockedUntil && $sessionDeleteUnlockedBy !== '')
                        <div class="lk-dm-sub" style="margin-bottom:0.75rem;">
                            Dibuka oleh: <strong>{{ $sessionDeleteUnlockedBy }}</strong>
                        </div>
                    @endif

                    <div style="display:flex;flex-wrap:wrap;gap:0.5rem;align-items:center;">
                        <button type="button" wire:click="unlockSessionDelete(15)" class="lk-dm-btn">
                            🔓 Buka 15 Menit
                        </button>
                        <button type="button" wire:click="unlockSessionDelete(60)" class="lk-dm-btn">
                            🔓 Buka 1 Jam
                        </button>
                        <button type="button" wire:click="unlockSessionDelete(1440)" class="lk-dm-btn">
                            🔓 Buka 24 Jam
                        </button>

                        @if ($sessionDeleteUnlockedUntil)
                            <button type="button" wire:click="lockSessionDelete" class="lk-dm-btn lk-dm-btn-danger">
                                🔒 Kunci Sekarang
                            </button>
                        @endif
                    </div>
                </div>
            @endif
        @endif
    </div>

    {{-- ============================================================= --}}
    {{-- MODAL: DAFTARKAN PC / LAPTOP                                  --}}
    {{-- ============================================================= --}}
    @if ($showRegisterModal)
        <div class="lk-dm-modal-backdrop" wire:click.self="closeRegisterModal">
            <div class="lk-dm-modal">
                <div class="lk-dm-card-head">
                    <div>
                        <h3 class="lk-dm-title">Daftarkan PC / Laptop ke Lab Agent</h3>
                        <p class="lk-dm-sub">Cari unit inventaris non-afkir yang belum terdaftar.</p>
                    </div>
                    <button type="button" wire:click="closeRegisterModal" class="lk-dm-btn lk-dm-btn-sm">Tutup</button>
                </div>

                <form wire:submit="registerDevice" style="display:flex;flex-direction:column;gap:0.85rem;">
                    <label class="lk-dm-field">
                        <span>Cari Unit (QR / Nama Alat / S/N Pabrik / MAC)</span>
                        <input
                            type="text"
                            wire:model.live.debounce.300ms="registerUnitSearch"
                            placeholder="Ketik kode QR atau nama PC/Laptop..."
                            class="lk-dm-input"
                        />
                    </label>

                    <label class="lk-dm-field">
                        <span>Pilih Unit PC / Laptop</span>
                        <select wire:model="registerAssetItemId" class="lk-dm-select" size="6">
                            <option value="">-- Pilih Unit --</option>
                            @foreach ($registerUnitOptions as $itemId => $itemLabel)
                                <option value="{{ $itemId }}">{{ $itemLabel }}</option>
                            @endforeach
                        </select>
                        @error('registerAssetItemId') <span class="lk-dm-err">{{ $message }}</span> @enderror
                    </label>

                    @if ($canManageSensitive)
                        <div class="lk-dm-form-grid">
                            <label class="lk-dm-field">
                                <span>Override Level Tracking (Opsional)</span>
                                <select wire:model="registerLevelOverride" class="lk-dm-select">
                                    <option value="">Ikuti Pengaturan Global</option>
                                    @foreach ($levelOptions as $lvlVal => $lvlLabel)
                                        <option value="{{ $lvlVal }}">{{ $lvlLabel }}</option>
                                    @endforeach
                                </select>
                            </label>

                            <label class="lk-dm-field">
                                <span>Override Mode Login (Opsional)</span>
                                <select wire:model="registerAuthModeOverride" class="lk-dm-select">
                                    <option value="">Ikuti Global</option>
                                    <option value="nis_only">Mode Cepat (NIS Saja)</option>
                                    <option value="password">Mode Aman (NIS + Password)</option>
                                </select>
                            </label>

                            <label class="lk-dm-field">
                                <span>Override Verifikasi DDMM Legacy (Opsional)</span>
                                <select wire:model="registerDdmmOverride" class="lk-dm-select">
                                    <option value="">Ikuti Pengaturan Global</option>
                                    <option value="1">Wajib DDMM (ON)</option>
                                    <option value="0">Tanpa DDMM (OFF)</option>
                                </select>
                            </label>
                        </div>
                    @endif

                    <div style="display:flex;justify-content:flex-end;gap:0.5rem;">
                        <button type="button" wire:click="closeRegisterModal" class="lk-dm-btn">Batal</button>
                        <button type="submit" class="lk-dm-btn lk-dm-btn-primary">Simpan &amp; Siapkan Paket ZIP</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- ============================================================= --}}
    {{-- MODAL: EDIT OVERRIDE PERANGKAT (KKK & SUPER ADMIN)            --}}
    {{-- ============================================================= --}}
    @if ($showEditModal && $canManageSensitive)
        <div class="lk-dm-modal-backdrop" wire:click.self="closeEditOverrideModal">
            <div class="lk-dm-modal" style="max-width:520px;">
                <div class="lk-dm-card-head">
                    <div>
                        <h3 class="lk-dm-title">Edit Override Perangkat</h3>
                        <p class="lk-dm-sub">{{ $editClientLabel }}</p>
                    </div>
                    <button type="button" wire:click="closeEditOverrideModal" class="lk-dm-btn lk-dm-btn-sm">Tutup</button>
                </div>

                <form wire:submit="saveDeviceOverride" style="display:flex;flex-direction:column;gap:0.85rem;">
                    <label class="lk-dm-field">
                        <span>Override Level Tracking</span>
                        <select wire:model="editLevelOverride" class="lk-dm-select">
                            <option value="">Ikuti Pengaturan Global</option>
                            @foreach ($levelOptions as $lvlVal => $lvlLabel)
                                <option value="{{ $lvlVal }}">{{ $lvlLabel }}</option>
                            @endforeach
                        </select>
                    </label>

                    <label class="lk-dm-field">
                        <span>Override Mode Login</span>
                        <select wire:model="editAuthModeOverride" class="lk-dm-select">
                            <option value="">Ikuti Global</option>
                            <option value="nis_only">Mode Cepat (NIS Saja)</option>
                            <option value="password">Mode Aman (NIS + Password)</option>
                        </select>
                    </label>

                    <label class="lk-dm-field">
                        <span>Override Verifikasi DDMM Legacy</span>
                        <select wire:model="editDdmmOverride" class="lk-dm-select">
                            <option value="">Ikuti Pengaturan Global</option>
                            <option value="1">Wajib DDMM (ON)</option>
                            <option value="0">Tanpa DDMM (OFF)</option>
                        </select>
                    </label>

                    <label style="display:inline-flex;align-items:center;gap:0.45rem;font-size:0.85rem;cursor:pointer;">
                        <input type="checkbox" wire:model="editIsActive" />
                        <span>Perangkat Aktif (izinkan token melakukan sinkronisasi)</span>
                    </label>

                    <div style="display:flex;justify-content:flex-end;gap:0.5rem;">
                        <button type="button" wire:click="closeEditOverrideModal" class="lk-dm-btn">Batal</button>
                        <button type="submit" class="lk-dm-btn lk-dm-btn-primary">Simpan Perubahan</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- ============================================================= --}}
    {{-- MODAL: MODE KHUSUS / UNLOCK PER-PC                            --}}
    {{-- ============================================================= --}}
    @if ($showUnlockModal)
        <div class="lk-dm-modal-backdrop" wire:click.self="closeUnlockModal">
            <div class="lk-dm-modal">
                <div class="lk-dm-card-head">
                    <div>
                        <h3 class="lk-dm-title">🔓 Mode Khusus / Unlock Terjadwal — {{ $unlockClientLabel }}</h3>
                        <p class="lk-dm-sub">Melewati layar check-in otomatis sampai batas waktu berakhir (tetap berjalan offline, level tracking perangkat tetap aktif).</p>
                    </div>
                    <button type="button" wire:click="closeUnlockModal" class="lk-dm-btn lk-dm-btn-sm">Tutup</button>
                </div>

                <form wire:submit="saveDeviceUnlock" style="display:flex;flex-direction:column;gap:0.85rem;">
                    <div class="lk-dm-form-grid">
                        <label class="lk-dm-field">
                            <span>Jenis Mode Khusus *</span>
                            <select wire:model="unlockMode" class="lk-dm-select">
                                <option value="assigned">Dipinjam / Pengguna Tetap</option>
                                <option value="event">Agenda Umum / TKA</option>
                            </select>
                            @error('unlockMode') <span class="lk-dm-err">{{ $message }}</span> @enderror
                        </label>

                        <label class="lk-dm-field">
                            <span>Nama Pengguna / Nama Agenda *</span>
                            <input
                                type="text"
                                wire:model="unlockBorrowerName"
                                maxlength="150"
                                placeholder="cth: Budi Santoso / Ujian TKA Sesi 1"
                                class="lk-dm-input"
                            />
                            @error('unlockBorrowerName') <span class="lk-dm-err">{{ $message }}</span> @enderror
                        </label>
                    </div>

                    <div class="lk-dm-form-grid">
                        <label class="lk-dm-field">
                            <span>Kelas / Grup (Opsional)</span>
                            <input
                                type="text"
                                wire:model="unlockBorrowerGroup"
                                maxlength="80"
                                placeholder="cth: GURU / XII TJKT A / AGENDA UMUM"
                                class="lk-dm-input"
                            />
                            @error('unlockBorrowerGroup') <span class="lk-dm-err">{{ $message }}</span> @enderror
                        </label>

                        <label class="lk-dm-field">
                            <span>Catatan / Keperluan (Opsional)</span>
                            <input
                                type="text"
                                wire:model="unlockNote"
                                maxlength="255"
                                placeholder="cth: Dipinjam untuk rapat / TKA Gelombang 1"
                                class="lk-dm-input"
                            />
                            @error('unlockNote') <span class="lk-dm-err">{{ $message }}</span> @enderror
                        </label>
                    </div>

                    <div class="lk-dm-field">
                        <span>Berlaku Sampai *</span>
                        <div style="display:flex;flex-wrap:wrap;gap:0.35rem;margin-bottom:0.35rem;">
                            <button type="button" wire:click="applyUnlockPreset(2)" class="lk-dm-btn lk-dm-btn-sm">2 Jam</button>
                            <button type="button" wire:click="applyUnlockPreset(4)" class="lk-dm-btn lk-dm-btn-sm">4 Jam</button>
                            <button type="button" wire:click="applyUnlockPreset(8)" class="lk-dm-btn lk-dm-btn-sm">8 Jam</button>
                            <button type="button" wire:click="applyUnlockPreset(24)" class="lk-dm-btn lk-dm-btn-sm">1 Hari</button>
                            <button type="button" wire:click="applyUnlockPreset(72)" class="lk-dm-btn lk-dm-btn-sm">3 Hari</button>
                            <button type="button" wire:click="applyUnlockPreset(168)" class="lk-dm-btn lk-dm-btn-sm">7 Hari</button>
                        </div>
                        <input type="datetime-local" wire:model="unlockUntil" class="lk-dm-input" />
                        @error('unlockUntil') <span class="lk-dm-err">{{ $message }}</span> @enderror
                    </div>

                    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:0.5rem;margin-top:0.25rem;">
                        <div>
                            @if ($unlockCurrentlyActive)
                                <button
                                    type="button"
                                    wire:click="clearDeviceUnlock"
                                    wire:confirm="Cabut Mode Khusus pada perangkat ini dan kembalikan ke check-in normal?"
                                    class="lk-dm-btn lk-dm-btn-danger"
                                >
                                    Cabut Mode Khusus
                                </button>
                            @endif
                        </div>
                        <div style="display:flex;gap:0.5rem;">
                            <button type="button" wire:click="closeUnlockModal" class="lk-dm-btn">Batal</button>
                            <button type="submit" class="lk-dm-btn lk-dm-btn-primary">Aktifkan Mode Khusus</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- ============================================================= --}}
    {{-- MODAL: MODE KHUSUS MASSAL 1 RUANGAN                           --}}
    {{-- ============================================================= --}}
    @if ($showRoomUnlockModal)
        @php
            $selectedRoomCount = $roomUnlockLocationId !== ''
                ? ($roomActiveCounts[(int) $roomUnlockLocationId] ?? 0)
                : null;
        @endphp
        <div class="lk-dm-modal-backdrop" wire:click.self="closeRoomUnlockModal">
            <div class="lk-dm-modal">
                <div class="lk-dm-card-head">
                    <div>
                        <h3 class="lk-dm-title">🔓 Mode Khusus Massal 1 Ruangan</h3>
                        <p class="lk-dm-sub">Terapkan atau cabut Mode Khusus sekaligus untuk seluruh PC aktif di 1 ruangan (cocok untuk TKA / ujian / pelatihan).</p>
                    </div>
                    <button type="button" wire:click="closeRoomUnlockModal" class="lk-dm-btn lk-dm-btn-sm">Tutup</button>
                </div>

                <form wire:submit="saveRoomUnlock" style="display:flex;flex-direction:column;gap:0.85rem;">
                    <div class="lk-dm-form-grid">
                        <label class="lk-dm-field">
                            <span>Ruangan *</span>
                            <select wire:model.live="roomUnlockLocationId" class="lk-dm-select">
                                <option value="">-- Pilih Ruangan --</option>
                                @foreach ($locations as $loc)
                                    <option value="{{ $loc->id }}">
                                        {{ $loc->label }} ({{ $roomActiveCounts[$loc->id] ?? 0 }} PC aktif)
                                    </option>
                                @endforeach
                            </select>
                            @if ($selectedRoomCount !== null)
                                <span class="lk-dm-sub" style="margin:0;">Target: <strong>{{ $selectedRoomCount }} PC aktif</strong> di ruangan ini.</span>
                            @endif
                            @error('roomUnlockLocationId') <span class="lk-dm-err">{{ $message }}</span> @enderror
                        </label>

                        <label class="lk-dm-field">
                            <span>Jenis Mode Khusus *</span>
                            <select wire:model="roomUnlockMode" class="lk-dm-select">
                                <option value="event">Agenda Umum / TKA</option>
                                <option value="assigned">Dipinjam / Pengguna Tetap</option>
                            </select>
                            @error('roomUnlockMode') <span class="lk-dm-err">{{ $message }}</span> @enderror
                        </label>
                    </div>

                    <div class="lk-dm-form-grid">
                        <label class="lk-dm-field">
                            <span>Nama Agenda / Pengguna *</span>
                            <input
                                type="text"
                                wire:model="roomUnlockBorrowerName"
                                maxlength="150"
                                placeholder="cth: TKA Gelombang 1 / Tryout ANBK"
                                class="lk-dm-input"
                            />
                            @error('roomUnlockBorrowerName') <span class="lk-dm-err">{{ $message }}</span> @enderror
                        </label>

                        <label class="lk-dm-field">
                            <span>Grup (Opsional)</span>
                            <input
                                type="text"
                                wire:model="roomUnlockBorrowerGroup"
                                maxlength="80"
                                placeholder="AGENDA UMUM"
                                class="lk-dm-input"
                            />
                            @error('roomUnlockBorrowerGroup') <span class="lk-dm-err">{{ $message }}</span> @enderror
                        </label>
                    </div>

                    <label class="lk-dm-field">
                        <span>Catatan / Keperluan (Opsional)</span>
                        <input
                            type="text"
                            wire:model="roomUnlockNote"
                            maxlength="255"
                            placeholder="cth: Sesi 1–2 Ruang Lab TJKT"
                            class="lk-dm-input"
                        />
                        @error('roomUnlockNote') <span class="lk-dm-err">{{ $message }}</span> @enderror
                    </label>

                    <div class="lk-dm-field">
                        <span>Berlaku Sampai *</span>
                        <div style="display:flex;flex-wrap:wrap;gap:0.35rem;margin-bottom:0.35rem;">
                            <button type="button" wire:click="applyRoomUnlockPreset(2)" class="lk-dm-btn lk-dm-btn-sm">2 Jam</button>
                            <button type="button" wire:click="applyRoomUnlockPreset(4)" class="lk-dm-btn lk-dm-btn-sm">4 Jam</button>
                            <button type="button" wire:click="applyRoomUnlockPreset(8)" class="lk-dm-btn lk-dm-btn-sm">8 Jam</button>
                            <button type="button" wire:click="applyRoomUnlockPreset(24)" class="lk-dm-btn lk-dm-btn-sm">1 Hari</button>
                            <button type="button" wire:click="applyRoomUnlockPreset(72)" class="lk-dm-btn lk-dm-btn-sm">3 Hari</button>
                            <button type="button" wire:click="applyRoomUnlockPreset(168)" class="lk-dm-btn lk-dm-btn-sm">7 Hari</button>
                        </div>
                        <input type="datetime-local" wire:model="roomUnlockUntil" class="lk-dm-input" />
                        @error('roomUnlockUntil') <span class="lk-dm-err">{{ $message }}</span> @enderror
                    </div>

                    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:0.5rem;margin-top:0.25rem;">
                        <button
                            type="button"
                            wire:click="clearRoomUnlock"
                            wire:confirm="Cabut Mode Khusus untuk SEMUA PC aktif di ruangan terpilih?"
                            class="lk-dm-btn lk-dm-btn-danger"
                        >
                            Cabut Mode Khusus Ruangan Ini
                        </button>
                        <div style="display:flex;gap:0.5rem;">
                            <button type="button" wire:click="closeRoomUnlockModal" class="lk-dm-btn">Batal</button>
                            <button type="submit" class="lk-dm-btn lk-dm-btn-primary">Aktifkan Semua PC di Ruangan</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- ============================================================= --}}
    {{-- MODAL: KUNCI LAYAR SEMENTARA PER-PC                           --}}
    {{-- ============================================================= --}}
    @if ($showLockModal)
        <div class="lk-dm-modal-backdrop" wire:click.self="closeLockModal">
            <div class="lk-dm-modal" style="max-width:540px;">
                <div class="lk-dm-card-head">
                    <div>
                        <h3 class="lk-dm-title">🔒 Kunci Layar Sementara — {{ $lockClientLabel }}</h3>
                        <p class="lk-dm-sub">Mengunci layar PC tanpa logout sesi aktif pengguna. Otomatis terbuka saat durasi berakhir atau dibuka manual.</p>
                    </div>
                    <button type="button" wire:click="closeLockModal" class="lk-dm-btn lk-dm-btn-sm">Tutup</button>
                </div>

                <form wire:submit="saveDeviceLock" style="display:flex;flex-direction:column;gap:0.85rem;">
                    <label class="lk-dm-field">
                        <span>Pesan Layar Kunci (Opsional, maks 200 karakter)</span>
                        <textarea
                            wire:model="lockMessage"
                            rows="3"
                            maxlength="200"
                            placeholder="Perhatikan penjelasan di depan — sesi Anda tetap aktif."
                            class="lk-dm-textarea"
                        ></textarea>
                        @error('lockMessage') <span class="lk-dm-err">{{ $message }}</span> @enderror
                    </label>

                    <div class="lk-dm-field">
                        <span>Durasi Kunci Layar</span>
                        <div style="display:flex;flex-wrap:wrap;gap:0.35rem;margin-bottom:0.35rem;">
                            <button type="button" wire:click="setLockDuration(15)" class="lk-dm-btn lk-dm-btn-sm {{ $lockDurationMinutes === 15 ? 'lk-dm-btn-primary' : '' }}">15 mnt</button>
                            <button type="button" wire:click="setLockDuration(30)" class="lk-dm-btn lk-dm-btn-sm {{ $lockDurationMinutes === 30 ? 'lk-dm-btn-primary' : '' }}">30 mnt</button>
                            <button type="button" wire:click="setLockDuration(60)" class="lk-dm-btn lk-dm-btn-sm {{ $lockDurationMinutes === 60 ? 'lk-dm-btn-primary' : '' }}">60 mnt</button>
                            <button type="button" wire:click="setLockDuration(240)" class="lk-dm-btn lk-dm-btn-sm {{ $lockDurationMinutes === 240 ? 'lk-dm-btn-primary' : '' }}">240 mnt / Sampai Dicabut</button>
                        </div>
                        <input type="number" wire:model="lockDurationMinutes" min="1" max="1440" class="lk-dm-input" />
                        @error('lockDurationMinutes') <span class="lk-dm-err">{{ $message }}</span> @enderror
                    </div>

                    <div style="display:flex;justify-content:flex-end;gap:0.5rem;">
                        <button type="button" wire:click="closeLockModal" class="lk-dm-btn">Batal</button>
                        <button type="submit" class="lk-dm-btn lk-dm-btn-primary">🔒 Kunci Layar Sekarang</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- ============================================================= --}}
    {{-- MODAL: KUNCI LAYAR SEMENTARA PER-RUANGAN                      --}}
    {{-- ============================================================= --}}
    @if ($showRoomLockModal)
        @php
            $selectedRoomLockCount = $roomLockLocationId !== ''
                ? ($roomActiveCounts[(int) $roomLockLocationId] ?? 0)
                : null;
        @endphp
        <div class="lk-dm-modal-backdrop" wire:click.self="closeRoomLockModal">
            <div class="lk-dm-modal" style="max-width:580px;">
                <div class="lk-dm-card-head">
                    <div>
                        <h3 class="lk-dm-title">🔒 Kunci Layar Sementara Ruangan</h3>
                        <p class="lk-dm-sub">Kunci atau buka kunci seluruh layar PC aktif di 1 ruangan secara bersamaan tanpa memutus sesi pengguna.</p>
                    </div>
                    <button type="button" wire:click="closeRoomLockModal" class="lk-dm-btn lk-dm-btn-sm">Tutup</button>
                </div>

                <form wire:submit="saveRoomLock" style="display:flex;flex-direction:column;gap:0.85rem;">
                    <label class="lk-dm-field">
                        <span>Ruangan *</span>
                        <select wire:model.live="roomLockLocationId" class="lk-dm-select">
                            <option value="">-- Pilih Ruangan --</option>
                            @foreach ($locations as $loc)
                                <option value="{{ $loc->id }}">
                                    {{ $loc->label }} ({{ $roomActiveCounts[$loc->id] ?? 0 }} PC aktif)
                                </option>
                            @endforeach
                        </select>
                        @if ($selectedRoomLockCount !== null)
                            <span class="lk-dm-sub" style="margin:0;">Target: <strong>{{ $selectedRoomLockCount }} PC aktif</strong> di ruangan ini.</span>
                        @endif
                        @error('roomLockLocationId') <span class="lk-dm-err">{{ $message }}</span> @enderror
                    </label>

                    <label class="lk-dm-field">
                        <span>Pesan Layar Kunci (Opsional, maks 200 karakter)</span>
                        <textarea
                            wire:model="roomLockMessage"
                            rows="3"
                            maxlength="200"
                            placeholder="Perhatikan penjelasan di depan — sesi Anda tetap aktif."
                            class="lk-dm-textarea"
                        ></textarea>
                        @error('roomLockMessage') <span class="lk-dm-err">{{ $message }}</span> @enderror
                    </label>

                    <div class="lk-dm-field">
                        <span>Durasi Kunci Layar</span>
                        <div style="display:flex;flex-wrap:wrap;gap:0.35rem;margin-bottom:0.35rem;">
                            <button type="button" wire:click="setRoomLockDuration(15)" class="lk-dm-btn lk-dm-btn-sm {{ $roomLockDurationMinutes === 15 ? 'lk-dm-btn-primary' : '' }}">15 mnt</button>
                            <button type="button" wire:click="setRoomLockDuration(30)" class="lk-dm-btn lk-dm-btn-sm {{ $roomLockDurationMinutes === 30 ? 'lk-dm-btn-primary' : '' }}">30 mnt</button>
                            <button type="button" wire:click="setRoomLockDuration(60)" class="lk-dm-btn lk-dm-btn-sm {{ $roomLockDurationMinutes === 60 ? 'lk-dm-btn-primary' : '' }}">60 mnt</button>
                            <button type="button" wire:click="setRoomLockDuration(240)" class="lk-dm-btn lk-dm-btn-sm {{ $roomLockDurationMinutes === 240 ? 'lk-dm-btn-primary' : '' }}">240 mnt / Sampai Dicabut</button>
                        </div>
                        <input type="number" wire:model="roomLockDurationMinutes" min="1" max="1440" class="lk-dm-input" />
                        @error('roomLockDurationMinutes') <span class="lk-dm-err">{{ $message }}</span> @enderror
                    </div>

                    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:0.5rem;">
                        <button
                            type="button"
                            wire:click="clearRoomLock"
                            wire:confirm="Buka kunci layar untuk SEMUA PC aktif di ruangan terpilih?"
                            class="lk-dm-btn"
                        >
                            🔓 Buka Kunci Ruangan
                        </button>
                        <div style="display:flex;gap:0.5rem;">
                            <button type="button" wire:click="closeRoomLockModal" class="lk-dm-btn">Batal</button>
                            <button type="submit" class="lk-dm-btn lk-dm-btn-primary">🔒 Kunci Semua PC Ruangan</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- ============================================================= --}}
    {{-- MODAL: LOGOUT PAKSA PER-RUANGAN                               --}}
    {{-- ============================================================= --}}
    @if ($showRoomLogoutModal)
        @php
            $selectedRoomLogoutCount = $roomLogoutLocationId !== ''
                ? ($roomActiveCounts[(int) $roomLogoutLocationId] ?? 0)
                : null;
        @endphp
        <div class="lk-dm-modal-backdrop" wire:click.self="closeRoomLogoutModal">
            <div class="lk-dm-modal" style="max-width:520px;">
                <div class="lk-dm-card-head">
                    <div>
                        <h3 class="lk-dm-title">⏏ Logout Paksa Massal 1 Ruangan</h3>
                        <p class="lk-dm-sub">Mengakhiri sesi aktif LATEKAJE-Agent secara paksa (kembali ke layar Check-In) dan mencabut Mode Khusus pada seluruh PC aktif di ruangan terpilih.</p>
                    </div>
                    <button type="button" wire:click="closeRoomLogoutModal" class="lk-dm-btn lk-dm-btn-sm">Tutup</button>
                </div>

                <form wire:submit="forceLogoutRoom" style="display:flex;flex-direction:column;gap:0.85rem;">
                    <label class="lk-dm-field">
                        <span>Ruangan *</span>
                        <select wire:model.live="roomLogoutLocationId" class="lk-dm-select">
                            <option value="">-- Pilih Ruangan --</option>
                            @foreach ($locations as $loc)
                                <option value="{{ $loc->id }}">
                                    {{ $loc->label }} ({{ $roomActiveCounts[$loc->id] ?? 0 }} PC aktif)
                                </option>
                            @endforeach
                        </select>
                        @if ($selectedRoomLogoutCount !== null)
                            <span class="lk-dm-sub" style="margin:0;">Target: <strong>{{ $selectedRoomLogoutCount }} PC aktif</strong> di ruangan ini.</span>
                        @endif
                        @error('roomLogoutLocationId') <span class="lk-dm-err">{{ $message }}</span> @enderror
                    </label>

                    <div style="padding:0.65rem 0.85rem;border-radius:0.55rem;background:var(--lk-danger-soft);border:1px solid var(--lk-danger);color:var(--lk-danger-text);font-size:0.8rem;">
                        Sesi PC yang sedang <strong>offline (&gt;{{ $offlineThresholdSec }} detik)</strong> akan langsung ditutup di database dengan status <strong>Logout Paksa</strong>. PC yang online akan segera kembali ke layar Check-In.
                    </div>

                    <div style="display:flex;justify-content:flex-end;gap:0.5rem;">
                        <button type="button" wire:click="closeRoomLogoutModal" class="lk-dm-btn">Batal</button>
                        <button
                            type="submit"
                            wire:confirm="Kirim perintah Logout Paksa ke SEMUA PC aktif di ruangan terpilih?"
                            class="lk-dm-btn lk-dm-btn-danger"
                        >
                            ⏏ Logout Paksa Semua PC Ruangan
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- ============================================================= --}}
    {{-- MODAL: DETAIL SESI PEMAKAIAN                                  --}}
    {{-- ============================================================= --}}
    @if ($detailSession)
        @php
            $totalMin = max(1, (int) $detailSession->active_minutes + (int) $detailSession->idle_minutes);
            $activePct = round(((int) $detailSession->active_minutes / $totalMin) * 100);
            $idlePct = 100 - $activePct;
        @endphp
        <div class="lk-dm-modal-backdrop" wire:click.self="closeSessionDetail">
            <div class="lk-dm-modal">
                <div class="lk-dm-card-head">
                    <div>
                        <h3 class="lk-dm-title">Detail Sesi Pemakaian — {{ $detailSession->borrower_name }}</h3>
                        <p class="lk-dm-sub">
                            {{ $detailSession->assetItem?->nomor_seri_atau_qr ?? '-' }} ·
                            {{ $detailSession->assetItem?->asset?->nama_alat ?? '-' }} ·
                            {{ $detailSession->started_at?->format('d M Y H:i') }} s/d {{ $detailSession->ended_at?->format('H:i') ?? 'Aktif' }}
                        </p>
                    </div>
                    <button type="button" wire:click="closeSessionDetail" class="lk-dm-btn lk-dm-btn-sm">Tutup</button>
                </div>

                <div class="lk-dm-form-grid" style="margin-bottom:0.9rem;">
                    <div>
                        <div class="lk-dm-sub">Pengguna &amp; Grup</div>
                        <strong>{{ $detailSession->borrower_name }}</strong>
                        <div class="lk-dm-sub">{{ $detailSession->borrower_code ?: '-' }} · {{ $detailSession->borrower_group ?: '-' }}</div>
                    </div>
                    <div>
                        <div class="lk-dm-sub">Keperluan</div>
                        <strong>{{ $detailSession->purpose ?: '—' }}</strong>
                    </div>
                    <div>
                        <div class="lk-dm-sub">Durasi &amp; Level</div>
                        <strong>{{ $detailSession->duration_minutes }} menit (Lv {{ $detailSession->tracking_level }})</strong>
                        <div class="lk-dm-sub">Sumber: {{ $detailSession->sync_source }} · Alasan: {{ match ($detailSession->end_reason) { \App\Models\DeviceUsageSession::END_REASON_UNLOCK_EXPIRED => 'Mode Khusus Selesai', \App\Models\DeviceUsageSession::END_REASON_FORCE_LOGOUT => 'Logout Paksa', default => $detailSession->end_reason } }}</div>
                    </div>
                </div>

                {{-- Aktif vs Idle Bar (Lv 2+) --}}
                @if ($detailSession->tracking_level >= 2)
                    <div style="margin-bottom:0.9rem;">
                        <div style="display:flex;justify-content:space-between;font-size:0.78rem;margin-bottom:0.25rem;">
                            <span>Aktif: <strong>{{ $detailSession->active_minutes }} mnt ({{ $activePct }}%)</strong></span>
                            <span>Idle: <strong>{{ $detailSession->idle_minutes }} mnt ({{ $idlePct }}%)</strong></span>
                        </div>
                        <div class="lk-dm-progress">
                            <div class="lk-dm-progress-active" style="width:{{ $activePct }}%;"></div>
                            <div class="lk-dm-progress-idle" style="width:{{ $idlePct }}%;"></div>
                        </div>
                    </div>
                @endif

                {{-- Ringkasan Aplikasi (Lv 1+) --}}
                @if (! empty($detailSession->app_summary))
                    <div style="margin-bottom:0.9rem;">
                        <h4 class="lk-dm-title" style="font-size:0.88rem;margin-bottom:0.4rem;">Ringkasan Aplikasi (Lv 1+)</h4>
                        <div class="lk-dm-table-wrap">
                            <table class="lk-dm-table">
                                <thead><tr><th>Aplikasi</th><th>Durasi</th></tr></thead>
                                <tbody>
                                    @foreach ($detailSession->app_summary as $app)
                                        <tr>
                                            <td><code class="lk-dm-code">{{ $app['app'] ?? '-' }}</code></td>
                                            <td>{{ $app['minutes'] ?? 0 }} menit</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

                {{-- Timeline Judul Jendela (Lv 2+) --}}
                @if (! empty($detailSession->timeline))
                    <div style="margin-bottom:0.9rem;">
                        <h4 class="lk-dm-title" style="font-size:0.88rem;margin-bottom:0.4rem;">Timeline Kronologis Jendela Aktif (Lv 2+)</h4>
                        <div class="lk-dm-table-wrap">
                            <table class="lk-dm-table">
                                <thead><tr><th>Waktu</th><th>Aplikasi</th><th>Judul Jendela</th></tr></thead>
                                <tbody>
                                    @foreach ($detailSession->timeline as $tl)
                                        <tr>
                                            <td style="white-space:nowrap;">{{ $tl['start'] ?? '' }}–{{ $tl['end'] ?? '' }}</td>
                                            <td><code class="lk-dm-code">{{ $tl['app'] ?? '-' }}</code></td>
                                            <td>{{ $tl['title'] ?? '-' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

                {{-- Event USB (Lv 2+) --}}
                @if (! empty($detailSession->usb_events))
                    <div style="margin-bottom:0.9rem;">
                        <h4 class="lk-dm-title" style="font-size:0.88rem;margin-bottom:0.4rem;">Event Perangkat USB (Lv 2+)</h4>
                        <div class="lk-dm-table-wrap">
                            <table class="lk-dm-table">
                                <thead><tr><th>Waktu</th><th>Aksi</th><th>Label Perangkat</th></tr></thead>
                                <tbody>
                                    @foreach ($detailSession->usb_events as $usb)
                                        <tr>
                                            <td>{{ $usb['at'] ?? '-' }}</td>
                                            <td><span class="lk-dm-badge lk-dm-badge-amber">{{ $usb['action'] ?? '-' }}</span></td>
                                            <td>{{ $usb['label'] ?? '-' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

                {{-- Daftar Domain Aktif (Lv 3) --}}
                @if (! empty($detailSession->domains))
                    <div style="margin-bottom:0.9rem;">
                        <h4 class="lk-dm-title" style="font-size:0.88rem;margin-bottom:0.4rem;">Daftar Domain Website Aktif (Lv 3)</h4>
                        <div class="lk-dm-table-wrap">
                            <table class="lk-dm-table">
                                <thead><tr><th>Domain</th><th>Durasi</th><th>Kunjungan</th></tr></thead>
                                <tbody>
                                    @foreach ($detailSession->domains as $dom)
                                        <tr>
                                            <td><code class="lk-dm-code">{{ $dom['domain'] ?? '-' }}</code></td>
                                            <td>{{ $dom['minutes'] ?? 0 }} menit</td>
                                            <td>{{ $dom['visits'] ?? 0 }}×</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

                {{-- Telemetry Snapshot --}}
                @if (! empty($detailSession->telemetry_snapshot))
                    <div>
                        <h4 class="lk-dm-title" style="font-size:0.88rem;margin-bottom:0.4rem;">Snapshot Hardware &amp; Baterai</h4>
                        <div class="lk-dm-form-grid">
                            @foreach ($detailSession->telemetry_snapshot as $tk => $tv)
                                <div>
                                    <div class="lk-dm-sub">{{ $tk }}</div>
                                    <strong>{{ is_bool($tv) ? ($tv ? 'Ya' : 'Tidak') : (string) $tv }}</strong>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
        </div>
    @endif
</x-filament-panels::page>
