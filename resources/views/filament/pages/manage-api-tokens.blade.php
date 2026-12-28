<x-filament-panels::page>
    <style>
        .lk-api-wrap { display: flex; flex-direction: column; gap: 1rem; color: var(--lk-text); }
        .lk-api-card {
            background: var(--lk-surface); border: 1px solid var(--lk-border-subtle); border-radius: 0.75rem;
            padding: 1.1rem 1.25rem; box-shadow: var(--lk-shadow);
        }
        .lk-api-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-start; gap: 0.75rem; margin-bottom: 0.9rem; }
        .lk-api-title { font-size: 1rem; font-weight: 700; margin: 0; color: var(--lk-text); }
        .lk-api-sub { font-size: 0.82rem; color: var(--lk-text-muted); margin: 0.25rem 0 0; }
        .lk-api-banner {
            background: var(--lk-success-soft); border: 1px solid var(--lk-success-text); color: var(--lk-text);
            border-radius: 0.75rem; padding: 1rem 1.15rem; display: flex; flex-direction: column; gap: 0.6rem;
        }
        .lk-api-token-box {
            display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem;
            background: var(--lk-surface); border: 1px solid var(--lk-border); border-radius: 0.5rem; padding: 0.6rem 0.75rem;
        }
        .lk-api-code {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 0.8rem;
            background: var(--lk-code-bg); color: var(--lk-text); padding: 0.15rem 0.45rem; border-radius: 0.35rem;
            word-break: break-all;
        }
        .lk-api-form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 0.85rem; margin-bottom: 0.9rem; }
        .lk-api-field { display: flex; flex-direction: column; gap: 0.3rem; font-size: 0.82rem; }
        .lk-api-field > label { font-weight: 600; color: var(--lk-text); }
        .lk-api-input, .lk-api-select {
            background: var(--lk-surface-alt); color: var(--lk-text); border: 1px solid var(--lk-border);
            border-radius: 0.5rem; padding: 0.5rem 0.75rem; font-size: 0.84rem;
        }
        .lk-api-input:focus, .lk-api-select:focus {
            outline: 2px solid var(--lk-primary-border); border-color: var(--lk-primary);
        }
        .lk-api-presets { display: flex; flex-wrap: wrap; gap: 0.45rem; margin-bottom: 0.75rem; }
        .lk-api-btn {
            display: inline-flex; align-items: center; gap: 0.35rem; padding: 0.45rem 0.85rem;
            border-radius: 0.5rem; border: 1px solid var(--lk-border); background: var(--lk-surface-alt);
            color: var(--lk-text); font-size: 0.82rem; font-weight: 600; cursor: pointer;
        }
        .lk-api-btn:hover { background: var(--lk-surface-hover); }
        .lk-api-btn-primary { background: var(--lk-primary); border-color: var(--lk-primary); color: #fff; }
        .lk-api-btn-primary:hover { background: var(--lk-primary-hover); color: #fff; }
        .lk-api-btn-danger { background: var(--lk-danger-soft); border-color: var(--lk-danger); color: var(--lk-danger-text); }
        .lk-api-btn-sm { padding: 0.32rem 0.65rem; font-size: 0.76rem; }
        .lk-api-scopes-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(290px, 1fr)); gap: 0.55rem; }
        .lk-api-scope-item {
            display: flex; align-items: flex-start; gap: 0.55rem; padding: 0.6rem 0.75rem;
            border: 1px solid var(--lk-border-subtle); border-radius: 0.55rem; background: var(--lk-surface-alt);
            cursor: pointer;
        }
        .lk-api-scope-item:hover { border-color: var(--lk-primary); }
        .lk-api-scope-key { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 0.78rem; font-weight: 700; color: var(--lk-text); }
        .lk-api-scope-desc { font-size: 0.76rem; color: var(--lk-text-muted); margin-top: 0.1rem; }
        .lk-api-err { color: var(--lk-danger-text); font-size: 0.76rem; }
        .lk-api-table-wrap { width: 100%; overflow-x: auto; }
        .lk-api-table { width: 100%; border-collapse: collapse; font-size: 0.83rem; }
        .lk-api-table th, .lk-api-table td {
            padding: 0.65rem 0.7rem; border-bottom: 1px solid var(--lk-border-subtle); text-align: left; vertical-align: top;
        }
        .lk-api-table th { font-size: 0.74rem; text-transform: uppercase; letter-spacing: 0.03em; color: var(--lk-text-muted); background: var(--lk-surface-alt); }
        .lk-api-badges { display: flex; flex-wrap: wrap; gap: 0.3rem; }
        .lk-api-badge {
            display: inline-flex; align-items: center; padding: 0.12rem 0.45rem; border-radius: 9999px;
            font-size: 0.7rem; font-weight: 700; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            background: var(--lk-info-soft); color: var(--lk-info-text);
        }
        .lk-api-badge-amber { background: var(--lk-primary-soft); color: var(--lk-primary-text); }
        .lk-api-badge-danger { background: var(--lk-danger-soft); color: var(--lk-danger-text); }
        .lk-api-empty { text-align: center; color: var(--lk-text-muted); padding: 1.5rem 0.75rem; font-size: 0.85rem; }
    </style>

    <div class="lk-api-wrap">
        {{-- Banner Plain-Text Token (tampil 1 kali saja setelah dibuat) --}}
        @if ($plainTextToken)
            <div class="lk-api-banner" x-data="{ copied: false }">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:0.5rem;flex-wrap:wrap;">
                    <strong>Token API Baru Siap Dipakai: {{ $createdTokenName }}</strong>
                    <button type="button" class="lk-api-btn lk-api-btn-sm" wire:click="dismissPlainTextToken">
                        Tutup Banner
                    </button>
                </div>
                <div style="font-size:0.82rem;">
                    Salin token berikut sekarang juga dan simpan sebagai environment variable
                    <code class="lk-api-code">$env:LATEKAJE_API_TOKEN</code>.
                    Demi keamanan, token ini <strong>tidak akan ditampilkan lagi</strong> setelah banner ditutup.
                </div>
                <div class="lk-api-token-box">
                    <code class="lk-api-code" style="flex:1;">{{ $plainTextToken }}</code>
                    <button
                        type="button"
                        class="lk-api-btn lk-api-btn-primary lk-api-btn-sm"
                        x-on:click="navigator.clipboard.writeText(@js($plainTextToken)); copied = true; setTimeout(() => copied = false, 2000)"
                    >
                        <span x-show="!copied">Salin Token</span>
                        <span x-show="copied" x-cloak>Tersalin!</span>
                    </button>
                </div>
            </div>
        @endif

        {{-- Form Pembuatan Token Baru --}}
        <div class="lk-api-card">
            <div class="lk-api-head">
                <div>
                    <h2 class="lk-api-title">Buat API Token Baru (Sanctum Scoped)</h2>
                    <p class="lk-api-sub">
                        Base URL: <code class="lk-api-code">{{ $baseUrl }}</code> · Hanya aktif untuk akun Super Admin &amp; KKK yang berstatus aktif.
                    </p>
                </div>
            </div>

            <form wire:submit="createToken">
                <div class="lk-api-form-grid">
                    <div class="lk-api-field">
                        <label for="lk-token-name">Nama Token / Perangkat Integrasi</label>
                        <input
                            id="lk-token-name"
                            type="text"
                            class="lk-api-input"
                            wire:model="tokenName"
                            placeholder="Contoh: Antigravity AI Admin / Laptop KKK"
                            maxlength="80"
                        />
                        @error('tokenName')
                            <span class="lk-api-err">{{ $message }}</span>
                        @enderror
                    </div>

                    <div class="lk-api-field">
                        <label for="lk-token-expiry">Masa Berlaku Token</label>
                        <select id="lk-token-expiry" class="lk-api-select" wire:model="expiryOption">
                            <option value="30">30 Hari</option>
                            <option value="90">90 Hari (Disarankan)</option>
                            <option value="365">365 Hari</option>
                            <option value="never">Tanpa Kedaluwarsa</option>
                        </select>
                        @error('expiryOption')
                            <span class="lk-api-err">{{ $message }}</span>
                        @enderror
                    </div>
                </div>

                <div style="margin-bottom:0.45rem;font-size:0.82rem;font-weight:600;">Preset Cepat Scope:</div>
                <div class="lk-api-presets">
                    <button type="button" class="lk-api-btn lk-api-btn-sm" wire:click="applyPreset('full_admin')">
                        Full Control AI Admin
                    </button>
                    <button type="button" class="lk-api-btn lk-api-btn-sm" wire:click="applyPreset('analyst_readonly')">
                        Analitik &amp; Laporan (Read-Only)
                    </button>
                    <button type="button" class="lk-api-btn lk-api-btn-sm" wire:click="applyPreset('agent_ops')">
                        Operasional Lab Agent &amp; Rilis
                    </button>
                    <button type="button" class="lk-api-btn lk-api-btn-sm" wire:click="resetScopes">
                        Reset Pilihan
                    </button>
                </div>

                <div class="lk-api-scopes-grid">
                    @foreach ($allScopes as $scopeKey => $scopeDesc)
                        <label class="lk-api-scope-item">
                            <input
                                type="checkbox"
                                value="{{ $scopeKey }}"
                                wire:model="selectedScopes"
                                style="margin-top:0.2rem;"
                            />
                            <div>
                                <div class="lk-api-scope-key">{{ $scopeKey }}</div>
                                <div class="lk-api-scope-desc">{{ $scopeDesc }}</div>
                            </div>
                        </label>
                    @endforeach
                </div>

                @error('selectedScopes')
                    <div class="lk-api-err" style="margin-top:0.5rem;">{{ $message }}</div>
                @enderror

                <div style="margin-top:1rem;display:flex;justify-content:flex-end;">
                    <button type="submit" class="lk-api-btn lk-api-btn-primary">
                        Buat API Token
                    </button>
                </div>
            </form>
        </div>

        {{-- Daftar Token Aktif Milik Akun Ini --}}
        <div class="lk-api-card">
            <div class="lk-api-head">
                <div>
                    <h2 class="lk-api-title">Daftar API Token Anda ({{ $tokens->count() }})</h2>
                    <p class="lk-api-sub">Cabut token segera jika perangkat berpindah tangan atau tidak digunakan lagi.</p>
                </div>
            </div>

            @if ($tokens->isEmpty())
                <div class="lk-api-empty">
                    Belum ada API Token aktif untuk akun Anda.
                </div>
            @else
                <div class="lk-api-table-wrap">
                    <table class="lk-api-table">
                        <thead>
                            <tr>
                                <th>Nama Token</th>
                                <th>Scope / Abilities</th>
                                <th>Dibuat</th>
                                <th>Terakhir Dipakai</th>
                                <th>Kedaluwarsa</th>
                                <th style="width:120px;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($tokens as $tok)
                                @php
                                    $isExpired = $tok->expires_at !== null && $tok->expires_at->isPast();
                                    $abilities = is_array($tok->abilities) ? $tok->abilities : [];
                                @endphp
                                <tr>
                                    <td>
                                        <strong>{{ $tok->name }}</strong>
                                        <div style="font-size:0.74rem;color:var(--lk-text-muted);">ID #{{ $tok->id }}</div>
                                    </td>
                                    <td>
                                        <div class="lk-api-badges">
                                            @foreach ($abilities as $ab)
                                                <span class="lk-api-badge {{ $ab === 'private:read' ? 'lk-api-badge-amber' : '' }}">
                                                    {{ $ab }}
                                                </span>
                                            @endforeach
                                        </div>
                                    </td>
                                    <td>{{ $tok->created_at?->format('d M Y H:i') ?? '-' }}</td>
                                    <td>{{ $tok->last_used_at?->format('d M Y H:i') ?? 'Belum pernah' }}</td>
                                    <td>
                                        @if ($tok->expires_at === null)
                                            <span style="color:var(--lk-text-muted);">Tanpa batas</span>
                                        @elseif ($isExpired)
                                            <span class="lk-api-badge lk-api-badge-danger">
                                                Kedaluwarsa ({{ $tok->expires_at->format('d M Y') }})
                                            </span>
                                        @else
                                            {{ $tok->expires_at->format('d M Y H:i') }}
                                        @endif
                                    </td>
                                    <td>
                                        <button
                                            type="button"
                                            class="lk-api-btn lk-api-btn-danger lk-api-btn-sm"
                                            wire:click="revokeToken({{ $tok->id }})"
                                            wire:confirm="Yakin ingin mencabut API Token '{{ $tok->name }}'? Akses integrasi yang memakai token ini akan langsung berhenti."
                                        >
                                            Cabut Token
                                        </button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</x-filament-panels::page>
