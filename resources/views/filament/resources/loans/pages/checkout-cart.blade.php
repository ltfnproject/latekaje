<x-filament-panels::page>
    <div
        class="lk-cart-shell"
        x-data="{
            lastBorrower: null,
            init() {
                try {
                    const raw = localStorage.getItem('latekaje_last_borrower');
                    if (raw) {
                        const parsed = JSON.parse(raw);
                        if (parsed && parsed.nama) this.lastBorrower = parsed;
                    }
                } catch (e) {}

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
                    if (!window.latekajeIsMobileDevice || !window.latekajeIsMobileDevice()) {
                        const el = document.getElementById('lk-cart-scan-input');
                        if (el) setTimeout(() => el.focus(), 50);
                    }
                });

                window.addEventListener('lk-save-last-borrower', (ev) => {
                    try {
                        const d = ev.detail || {};
                        if (d.name && d.group) {
                            localStorage.setItem('latekaje_last_borrower', JSON.stringify({ nama: d.name, kelas: d.group }));
                        }
                    } catch (e) {}
                });
            }
        }"
    >
        {{-- KOLOM KIRI: SCANNER + KERANJANG ITEM --}}
        <div class="lk-cart-main">
            {{-- 1. BAR SCANNER (RAMAH USB 2D SCANNER & KAMERA HP CONTINUOUS) --}}
            <div class="lk-card">
                <div class="lk-card-head">
                    <div>
                        <h2 class="lk-card-title">1. Scan Barang ke Keranjang</h2>
                        <p class="lk-card-sub">
                            Scan beruntun <strong>Unit Satuan</strong>, <strong>Kit Custom (1× Scan)</strong>, atau <strong>Wadah Massal</strong> dengan USB Scanner (Enter otomatis) atau Kamera HP.
                        </p>
                    </div>
                    <span class="lk-pill lk-pill-info">USB Scanner &amp; Kamera HP</span>
                </div>

                <div class="lk-scan-bar">
                    <input
                        id="lk-cart-scan-input"
                        type="text"
                        wire:model="scanInput"
                        wire:keydown.enter.prevent="scanCode"
                        placeholder="Scan QR via USB Scanner atau ketik kode (cth: TJKT-NET-0001 / TJKT-KIT-0001) lalu Enter..."
                        autocomplete="off"
                        class="lk-input lk-input-lg"
                    />
                    <button type="button" wire:click="scanCode" class="lk-btn lk-btn-primary">
                        + Tambah
                    </button>
                </div>

                {{-- Kamera HP Otomatis (di PC default USB Scanner, kamera bisa dibuka manual) --}}
                <div
                    class="lk-cam-box"
                    wire:ignore
                    x-data="latekajeCartScanner('reader-checkout-cart', (code) => $wire.scanCode(code), { inputId: 'lk-cart-scan-input' })"
                >
                    <div class="lk-cam-toolbar">
                        <button type="button" x-show="!running" @click="openCamera()" class="lk-btn">
                            📷 Buka Kamera (Scan Beruntun)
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
                    <div id="reader-checkout-cart" class="lk-reader" x-show="running" style="margin-top: 0.65rem;"></div>
                </div>

                {{-- Pilih Manual (Cadangan jika stiker QR terkelupas) --}}
                <details class="lk-manual-picker">
                    <summary>Pilih manual dari daftar Unit / Kit / Wadah tersedia (opsional)</summary>
                    <div class="lk-scan-bar" style="margin-top: 0.6rem;">
                        <select wire:model="manualPick" class="lk-select">
                            <option value="">-- Pilih Kit / Wadah Massal / Unit Tersedia --</option>
                            @foreach ($this->manualCatalog as $groupLabel => $entries)
                                <optgroup label="{{ $groupLabel }}">
                                    @foreach ($entries as $codeKey => $labelText)
                                        <option value="{{ $codeKey }}">{{ $labelText }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        <button type="button" wire:click="addFromManualPick" class="lk-btn">
                            Masukkan
                        </button>
                    </div>
                </details>

                @if ($scanError !== '')
                    <div class="lk-alert lk-alert-danger">{{ $scanError }}</div>
                @endif

                @if ($scanSuccess !== '')
                    <div class="lk-alert lk-alert-success">{{ $scanSuccess }}</div>
                @endif
            </div>

            {{-- 2. DAFTAR ISI KERANJANG --}}
            <div class="lk-card">
                <div class="lk-card-head">
                    <div>
                        <h2 class="lk-card-title">
                            2. Daftar Keranjang Pinjam
                            <span class="lk-pill lk-pill-amber">{{ count($cart) }} baris · {{ $this->totalQuantity }} pcs</span>
                        </h2>
                    </div>
                    @if ($cart !== [])
                        <button type="button" wire:click="clearCart" class="lk-btn lk-btn-sm">
                            Kosongkan
                        </button>
                    @endif
                </div>

                @if ($cart === [])
                    <div class="lk-empty-cart">
                        <strong>Keranjang masih kosong</strong>
                        <p>Arahkan USB Scanner atau Kamera HP ke stiker QR Unit, Kit Custom, atau Wadah Massal.</p>
                    </div>
                @else
                    <div class="lk-cart-list">
                        @foreach ($cart as $row)
                            <div class="lk-cart-item" wire:key="cart-{{ $row['key'] }}">
                                <div class="lk-cart-item-info">
                                    <div class="lk-cart-item-badges">
                                        @if ($row['type'] === 'bulk')
                                            <span class="lk-pill lk-pill-info">Wadah Massal</span>
                                        @else
                                            <span class="lk-pill lk-pill-amber">Unit Satuan</span>
                                        @endif

                                        <code class="lk-code-inline">{{ $row['code'] }}</code>

                                        @if (! empty($row['source_kit_code']))
                                            <span class="lk-pill lk-pill-success">
                                                📦 Kit: {{ $row['source_kit_code'] }}
                                            </span>
                                        @endif

                                        @if (! empty($row['requires_approval']))
                                            <span class="lk-pill lk-pill-danger">★ Wajib ACC</span>
                                        @endif
                                    </div>

                                    <div class="lk-cart-item-name">{{ $row['name'] }}</div>

                                    @if (! empty($row['location']))
                                        <div class="lk-cart-item-meta">Asal: {{ $row['location'] }}</div>
                                    @endif
                                </div>

                                <div class="lk-cart-item-actions">
                                    @if ($row['type'] === 'bulk')
                                        <div class="lk-qty-stepper">
                                            <button type="button" wire:click="decrementQty('{{ $row['key'] }}')" class="lk-qty-btn">−</button>
                                            <input
                                                type="number"
                                                min="1"
                                                max="{{ $row['max_qty'] }}"
                                                value="{{ $row['qty'] }}"
                                                wire:change="updateQty('{{ $row['key'] }}', $event.target.value)"
                                                class="lk-qty-input"
                                            />
                                            <button type="button" wire:click="incrementQty('{{ $row['key'] }}')" class="lk-qty-btn">+</button>
                                        </div>
                                        <span class="lk-qty-max">maks {{ $row['max_qty'] }}</span>
                                    @else
                                        <span class="lk-qty-fixed">1 unit</span>
                                    @endif

                                    <button
                                        type="button"
                                        wire:click="removeItem('{{ $row['key'] }}')"
                                        class="lk-btn lk-btn-sm lk-btn-danger-outline"
                                        title="Hapus dari keranjang"
                                    >
                                        ✕
                                    </button>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>

        {{-- KOLOM KANAN: PEMINJAM + JENIS PINJAM + KONFIRMASI --}}
        <div class="lk-cart-side">
            <div class="lk-card">
                <h2 class="lk-card-title">3. Identitas Peminjam</h2>

                @if ($this->isLockedBorrower)
                    <div class="lk-identity-card">
                        <div class="lk-identity-bar">
                            <span class="lk-pill lk-pill-amber">{{ auth()->user()?->memberTypeLabel() ?? 'Siswa' }}</span>
                            <span class="lk-muted">ID: <strong>{{ $borrowerCode ?: '-' }}</strong></span>
                        </div>
                        <div class="lk-identity-name">{{ $borrowerName }}</div>
                        @if ($group !== '')
                            <div class="lk-muted" style="font-size: 0.85rem;">Grup / Kelas: <strong>{{ $group }}</strong></div>
                        @else
                            <div class="lk-field" style="margin-top: 0.75rem;">
                                <label class="lk-label">Pilih Grup / Kelas Anda *</label>
                                <select wire:model="group" class="lk-select">
                                    <option value="">-- Pilih Grup / Kelas --</option>
                                    @foreach ($this->groupOptions as $grp)
                                        <option value="{{ $grp }}">{{ $grp }}</option>
                                    @endforeach
                                </select>
                                <p class="lk-hint">Grup akun Anda belum terisi — cukup pilih sekali, akan tersimpan otomatis.</p>
                            </div>
                        @endif
                    </div>
                @else
                    <div style="display:flex;flex-wrap:wrap;gap:0.45rem;margin-bottom:0.75rem;">
                        <button
                            type="button"
                            class="lk-chip-btn"
                            wire:click="borrowForSelf"
                        >
                            🙋 Pinjam Atas Nama Saya ({{ auth()->user()?->name }})
                        </button>
                        <button
                            type="button"
                            class="lk-chip-btn"
                            x-show="lastBorrower"
                            @click="$wire.applyLastBorrower(lastBorrower.nama, lastBorrower.kelas)"
                        >
                            Pakai lagi: <span x-text="lastBorrower ? (lastBorrower.nama + ' — ' + lastBorrower.kelas) : ''"></span>
                        </button>
                    </div>

                    <div class="lk-field">
                        <label class="lk-label">Cari Anggota (Siswa / Guru / Karyawan)</label>
                        <input
                            type="text"
                            wire:model.live.debounce.250ms="memberSearch"
                            placeholder="Ketik nama, NIS/NIP, atau kelas..."
                            class="lk-input"
                        />
                    </div>

                    <div class="lk-field">
                        <label class="lk-label">Pilih dari Master Anggota</label>
                        <select wire:model.live="memberId" class="lk-select">
                            <option value="">-- Pilih Anggota (atau isi manual di bawah) --</option>
                            @foreach ($this->memberOptions as $m)
                                <option value="{{ $m['id'] }}">{{ $m['label'] }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="lk-field">
                        <label class="lk-label">Nama Lengkap Peminjam *</label>
                        <input type="text" wire:model="borrowerName" placeholder="Terisi otomatis dari anggota terpilih" class="lk-input" />
                    </div>

                    <div class="lk-field">
                        <label class="lk-label">Grup / Kelas / Unit *</label>
                        <select wire:model="group" class="lk-select">
                            <option value="">-- Pilih Grup / Kelas --</option>
                            @foreach ($this->groupOptions as $grp)
                                <option value="{{ $grp }}">{{ $grp }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
            </div>

            <div class="lk-card">
                <h2 class="lk-card-title">4. Jenis Peminjaman</h2>

                <div class="lk-mode-grid">
                    <button
                        type="button"
                        wire:click="$set('loanType', 'daily')"
                        class="lk-mode-btn {{ $loanType === 'daily' ? 'is-active' : '' }}"
                    >
                        <strong>Harian</strong>
                        <span>Praktik / KBM hari ini</span>
                    </button>
                    <button
                        type="button"
                        wire:click="$set('loanType', 'long_term')"
                        class="lk-mode-btn {{ $loanType === 'long_term' ? 'is-active' : '' }}"
                    >
                        <strong>Berjangka (Jangka Panjang)</strong>
                        <span>Lintas hari · Operasional / Proyek (Wajib ACC)</span>
                    </button>
                </div>

                @if ($loanType === 'long_term')
                    <div class="lk-field">
                        <label class="lk-label">Estimasi Tanggal & Jam Kembali *</label>
                        <input type="datetime-local" wire:model="dueAt" class="lk-input" />
                        <p class="lk-hint">Dipisahkan dari alarm tunggakan sore harian sampai mendekati jatuh tempo.</p>
                    </div>

                    <div class="lk-field">
                        <label class="lk-label">Lokasi Pemakaian Sementara *</label>
                        <input
                            type="text"
                            wire:model="usageLocation"
                            placeholder="cth: Kantor TJKT / Lab / Rack Server / Rumah"
                            class="lk-input"
                        />
                    </div>
                @endif

                <div class="lk-field">
                    <label class="lk-label">Keperluan / Kegiatan (opsional)</label>
                    <input
                        type="text"
                        wire:model="purpose"
                        placeholder="cth: Operasional KKK / Praktik OSPF / Proyek LKS"
                        class="lk-input"
                    />
                </div>

                {{-- Status ACC Selektif --}}
                @if ($this->cartNeedsApproval)
                    @if ($this->canAutoApprove)
                        <div class="lk-alert lk-alert-info">
                            <strong>★ Alat Kritis / Berjangka — Auto-ACC oleh Anda.</strong><br>
                            Sebagai KKK / Toolman, transaksi langsung berstatus <em>Dipinjam (Aktif)</em>.
                        </div>
                    @else
                        <div class="lk-alert lk-alert-warning">
                            <strong>★ Memerlukan ACC KKK / Toolman.</strong><br>
                            Keranjang memuat alat kritis atau pinjaman Berjangka. Pengajuan akan masuk antrean persetujuan sebelum barang keluar.
                        </div>
                    @endif
                @else
                    <div class="lk-alert lk-alert-success">
                        <strong>✓ Alat Rutin Harian — Langsung Aktif.</strong><br>
                        Langsung berstatus Dipinjam tanpa menunggu ACC.
                    </div>
                @endif

                <button
                    type="button"
                    wire:click="submitCheckout"
                    wire:loading.attr="disabled"
                    @disabled($cart === [])
                    class="lk-btn lk-btn-primary lk-btn-checkout"
                >
                    <span wire:loading.remove wire:target="submitCheckout">
                        @if ($this->cartNeedsApproval && ! $this->canAutoApprove)
                            Ajukan Peminjaman ({{ count($cart) }} item · Menunggu ACC)
                        @else
                            Konfirmasi & Pinjam ({{ count($cart) }} item)
                        @endif
                    </span>
                    <span wire:loading wire:target="submitCheckout">Memproses transaksi…</span>
                </button>
            </div>
        </div>
    </div>
</x-filament-panels::page>
