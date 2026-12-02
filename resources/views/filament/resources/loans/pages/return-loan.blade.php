<x-filament-panels::page>
    <div
        class="lk-cart-shell"
        x-data="{
            init() {
                window.addEventListener('lk-cart-beep', () => {
                    try {
                        const ctx = new (window.AudioContext || window.webkitAudioContext)();
                        const osc = ctx.createOscillator();
                        const gain = ctx.createGain();
                        osc.type = 'sine';
                        osc.frequency.value = 1175;
                        gain.gain.value = 0.08;
                        osc.connect(gain);
                        gain.connect(ctx.destination);
                        osc.start();
                        setTimeout(() => { osc.stop(); ctx.close(); }, 95);
                    } catch (e) {}
                });
            }
        }"
    >
        {{-- KOLOM KIRI: SCAN VERIFIKASI + CHECKLIST ITEM PARSIAL --}}
        <div class="lk-cart-main">
            <div class="lk-card">
                <div class="lk-card-head">
                    <div>
                        <h2 class="lk-card-title">
                            Pengembalian {{ $record->displayCode() }}
                            <span class="lk-pill {{ $record->isLongTerm() ? 'lk-pill-info' : 'lk-pill-amber' }}">{{ $record->loanTypeLabel() }}</span>
                        </h2>
                        <p class="lk-card-sub">
                            Peminjam: <strong>{{ $record->borrower_name }}</strong> ({{ $record->group }}) ·
                            Pinjam sejak {{ $record->tanggal_pinjam?->format('d M Y H:i') }}
                        </p>
                    </div>
                    <a href="{{ \App\Filament\Resources\Loans\LoanResource::getUrl('index') }}" class="lk-btn lk-btn-sm">
                        ← Kembali ke Daftar
                    </a>
                </div>

                @if (! $record->isActive())
                    <div class="lk-alert lk-alert-warning">
                        Transaksi ini saat ini berstatus <strong>{{ $record->statusLabel() }}</strong> dan tidak menerima pengembalian baru.
                    </div>
                @else
                    {{-- 1. Scan Ulang QR Barang / Kit --}}
                    <div class="lk-field" style="margin-top: 0;">
                        <label class="lk-label">
                            1. Scan Ulang QR Barang / Kit
                            @if ($this->isSelfReturn)
                                <span class="lk-pill lk-pill-danger" style="margin-left: 6px;">Wajib Scan QR</span>
                            @else
                                <span class="lk-pill lk-pill-info" style="margin-left: 6px;">Opsional — Otomatis Centang Item</span>
                            @endif
                        </label>
                        <div class="lk-scan-bar">
                            <input
                                id="lk-return-scan-input"
                                type="text"
                                wire:model="scanInput"
                                wire:keydown.enter.prevent="scanVerify"
                                placeholder="Scan QR Unit / Kit / Wadah via USB Scanner atau ketik lalu Enter..."
                                autocomplete="off"
                                class="lk-input"
                            />
                            <button type="button" wire:click="scanVerify" class="lk-btn lk-btn-primary">
                                Cocokkan QR
                            </button>
                        </div>
                    </div>

                    <div
                        class="lk-cam-box"
                        wire:ignore
                        x-data="latekajeCartScanner('reader-return-partial', (code) => $wire.scanVerify(code), { inputId: 'lk-return-scan-input' })"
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
                        <div id="reader-return-partial" class="lk-reader" x-show="running" style="margin-top: 0.6rem;"></div>
                    </div>

                    @if ($scannedQr !== '')
                        <div class="lk-alert lk-alert-success">
                            ✓ QR Terverifikasi: <strong>{{ $scannedQr }}</strong>
                        </div>
                    @endif
                    @if ($scanFeedback !== '')
                        <div class="lk-alert lk-alert-info">{{ $scanFeedback }}</div>
                    @endif
                    @if ($errorMessage !== '')
                        <div class="lk-alert lk-alert-danger">{{ $errorMessage }}</div>
                    @endif
                @endif
            </div>

            {{-- 2. Daftar Item Belum Kembali (Mendukung Parsial + Lapor Kerusakan Langsung) --}}
            @if ($record->isActive() && $rows !== [])
                <div class="lk-card">
                    <div class="lk-card-head">
                        <div>
                            <h2 class="lk-card-title">
                                2. Pilih Item yang Dikembalikan (Penuh / Parsial)
                                <span class="lk-pill lk-pill-amber">{{ $this->selectedCount }}/{{ count($rows) }} dipilih</span>
                            </h2>
                            <p class="lk-card-sub">Bisa mengembalikan sebagian dulu (parsial) atau semua sekaligus. Jika ada alat rusak, ubah kondisi untuk membuka Tiket Kerusakan otomatis.</p>
                        </div>
                        <div style="display:flex;gap:6px;">
                            <button type="button" wire:click="selectAllRemaining" class="lk-btn lk-btn-sm">Pilih Semua</button>
                            <button type="button" wire:click="clearSelection" class="lk-btn lk-btn-sm">Reset</button>
                        </div>
                    </div>

                    <div class="lk-cart-list">
                        @foreach ($rows as $rowId => $row)
                            <div class="lk-return-row {{ ! empty($row['selected']) ? 'is-selected' : '' }}" wire:key="ret-row-{{ $rowId }}">
                                <div class="lk-return-row-top">
                                    <label class="lk-return-check">
                                        <input type="checkbox" wire:model.live="rows.{{ $rowId }}.selected" />
                                        <div>
                                            <div class="lk-cart-item-badges">
                                                <code class="lk-code-inline">{{ $row['code'] }}</code>
                                                @if ($row['item_type'] === 'bulk')
                                                    <span class="lk-pill lk-pill-info">Wadah · sisa {{ $row['remaining'] }} pcs</span>
                                                @else
                                                    <span class="lk-pill lk-pill-amber">Unit Satuan</span>
                                                @endif
                                                @if (! empty($row['source_kit_code']))
                                                    <span class="lk-pill lk-pill-success">📦 {{ $row['source_kit_code'] }}</span>
                                                @endif
                                                @if (! empty($row['scanned']))
                                                    <span class="lk-pill lk-pill-success">✓ Scan Cocok</span>
                                                @endif
                                            </div>
                                            <div class="lk-cart-item-name">{{ $row['name'] }}</div>
                                        </div>
                                    </label>
                                </div>

                                @if (! empty($row['selected']))
                                    <div class="lk-return-controls">
                                        @if ($row['item_type'] === 'bulk')
                                            <div>
                                                <label class="lk-label">Qty Kembali (maks {{ $row['remaining'] }})</label>
                                                <input
                                                    type="number"
                                                    min="1"
                                                    max="{{ $row['remaining'] }}"
                                                    wire:model.live="rows.{{ $rowId }}.qty"
                                                    class="lk-input"
                                                />
                                            </div>
                                            <div>
                                                <label class="lk-label">Qty Rusak (opsional)</label>
                                                <input
                                                    type="number"
                                                    min="0"
                                                    max="{{ $row['qty'] }}"
                                                    wire:model.live="rows.{{ $rowId }}.damaged_qty"
                                                    class="lk-input"
                                                />
                                            </div>
                                        @else
                                            <div>
                                                <label class="lk-label">Kondisi Fisik Saat Kembali</label>
                                                <select wire:model.live="rows.{{ $rowId }}.condition" class="lk-select">
                                                    <option value="baik">✓ Baik (Normal)</option>
                                                    <option value="rusak">⚠️ Rusak Ringan/Sedang (Buka Tiket Servis)</option>
                                                    <option value="rusak_total">⛔ Rusak Berat / Total (Kandidat Afkir)</option>
                                                </select>
                                            </div>
                                        @endif

                                        <div style="grid-column: 1 / -1;">
                                            <label class="lk-label">Catatan / Gejala Kerusakan (opsional)</label>
                                            <input
                                                type="text"
                                                wire:model="rows.{{ $rowId }}.notes"
                                                placeholder="cth: Port LAN 2 tidak terdeteksi / adaptor tertinggal"
                                                class="lk-input"
                                            />
                                        </div>
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            {{-- Riwayat Pengembalian Parsial Sebelumnya --}}
            @if ($record->returns->isNotEmpty())
                <div class="lk-card">
                    <h2 class="lk-card-title">Riwayat Pengembalian pada Transaksi Ini</h2>
                    <div class="lk-cart-list" style="margin-top: 0.75rem;">
                        @foreach ($record->returns as $ret)
                            <div class="lk-cart-item">
                                <div class="lk-cart-item-info">
                                    <div class="lk-cart-item-badges">
                                        <span class="lk-pill {{ $ret->isVerified() ? 'lk-pill-success' : ($ret->isRejected() ? 'lk-pill-danger' : 'lk-pill-amber') }}">
                                            {{ $ret->statusLabel() }}
                                        </span>
                                        <span class="lk-pill lk-pill-info">{{ $ret->return_method === 'petugas' ? 'Petugas' : 'Mandiri' }}</span>
                                        <span class="lk-muted" style="font-size: 0.78rem;">{{ $ret->submitted_at?->format('d M Y H:i') }}</span>
                                    </div>
                                    <div class="lk-cart-item-name">
                                        Dikembalikan oleh {{ $ret->returned_by }} ({{ $ret->totalItemsQty() }} pcs)
                                    </div>
                                    @if ($ret->verification_note)
                                        <div class="lk-cart-item-meta">Catatan Verifikator: {{ $ret->verification_note }}</div>
                                    @endif
                                </div>
                                @if ($ret->photo_path)
                                    <a href="{{ route('files.loan-returns.photo', $ret) }}" target="_blank" class="lk-btn lk-btn-sm">
                                        🖼 Lihat Foto
                                    </a>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>

        {{-- KOLOM KANAN: FOTO KAMERA LANGSUNG + IDENTITAS PENGEMBALI + SUBMIT --}}
        @if ($record->isActive())
            <div class="lk-cart-side">
                <div class="lk-card">
                    <h2 class="lk-card-title">
                        3. Foto Bukti Pengembalian
                        @if ($this->isSelfReturn)
                            <span class="lk-pill lk-pill-danger">Wajib Kamera</span>
                        @else
                            <span class="lk-pill lk-pill-info">Opsional</span>
                        @endif
                    </h2>
                    <p class="lk-card-sub">
                        @if ($this->isSelfReturn)
                            Ambil foto barang langsung di lokasi/meja Gudang TJKT menggunakan kamera HP. Pengembalian akan masuk <strong>Antrean Verifikasi Toolman / KKK</strong>.
                        @else
                            Opsional untuk petugas loket. Pengembalian melalui petugas langsung berstatus <strong>Terverifikasi</strong>.
                        @endif
                    </p>

                    <div
                        class="lk-field"
                        x-data="{
                            compressing: false,
                            uploading: false,
                            compressInfo: '',
                            compressError: '',
                            async handlePhotoSelect(event) {
                                const file = event.target?.files?.[0];
                                if (!file) return;
                                this.compressError = '';
                                this.compressInfo = '';
                                if (file.size > 20 * 1024 * 1024) {
                                    this.compressError = 'Ukuran foto mentah melebihi 20 MB.';
                                    event.target.value = '';
                                    return;
                                }
                                this.compressing = true;
                                let uploadFile = file;
                                try {
                                    uploadFile = await this.compressImage(file, 1600, 0.80);
                                    const origKb = Math.max(1, Math.round(file.size / 1024));
                                    const newKb = Math.max(1, Math.round(uploadFile.size / 1024));
                                    const fmt = (kb) => kb >= 1024 ? (kb / 1024).toFixed(1) + ' MB' : kb + ' KB';
                                    this.compressInfo = 'Foto otomatis dikompres: ' + fmt(origKb) + ' → ' + fmt(newKb);
                                } catch (e) {
                                    uploadFile = file;
                                } finally {
                                    this.compressing = false;
                                }
                                this.uploading = true;
                                $wire.upload(
                                    'photo',
                                    uploadFile,
                                    () => { this.uploading = false; },
                                    () => {
                                        this.uploading = false;
                                        this.compressError = 'Gagal mengunggah foto bukti. Coba ambil ulang.';
                                    }
                                );
                            },
                            compressImage(file, maxDim, quality) {
                                return new Promise((resolve, reject) => {
                                    if (!file.type || !file.type.startsWith('image/')) {
                                        resolve(file);
                                        return;
                                    }
                                    const renderCanvas = (imgSource, width, height, cleanup) => {
                                        try {
                                            const scale = Math.min(1, maxDim / Math.max(width, height));
                                            const targetW = Math.max(1, Math.round(width * scale));
                                            const targetH = Math.max(1, Math.round(height * scale));
                                            const canvas = document.createElement('canvas');
                                            canvas.width = targetW;
                                            canvas.height = targetH;
                                            const ctx = canvas.getContext('2d');
                                            if (!ctx) { cleanup(); resolve(file); return; }
                                            ctx.fillStyle = '#ffffff';
                                            ctx.fillRect(0, 0, targetW, targetH);
                                            ctx.drawImage(imgSource, 0, 0, targetW, targetH);
                                            cleanup();
                                            canvas.toBlob((blob) => {
                                                if (!blob) { resolve(file); return; }
                                                const baseName = (file.name || 'bukti').replace(/\.[^/.]+$/, '');
                                                resolve(new File([blob], baseName + '.jpg', { type: 'image/jpeg', lastModified: Date.now() }));
                                            }, 'image/jpeg', quality);
                                        } catch (err) {
                                            cleanup();
                                            reject(err);
                                        }
                                    };
                                    if (typeof createImageBitmap === 'function') {
                                        createImageBitmap(file)
                                            .then((bitmap) => renderCanvas(bitmap, bitmap.width, bitmap.height, () => bitmap.close && bitmap.close()))
                                            .catch(() => {
                                                const url = URL.createObjectURL(file);
                                                const img = new Image();
                                                img.onload = () => renderCanvas(img, img.naturalWidth || img.width, img.naturalHeight || img.height, () => URL.revokeObjectURL(url));
                                                img.onerror = (err) => { URL.revokeObjectURL(url); reject(err); };
                                                img.src = url;
                                            });
                                    } else {
                                        const url = URL.createObjectURL(file);
                                        const img = new Image();
                                        img.onload = () => renderCanvas(img, img.naturalWidth || img.width, img.naturalHeight || img.height, () => URL.revokeObjectURL(url));
                                        img.onerror = (err) => { URL.revokeObjectURL(url); reject(err); };
                                        img.src = url;
                                    }
                                });
                            }
                        }"
                    >
                        <label
                            class="lk-camera-upload-box"
                            @click="window.latekajeStopAllScanners && window.latekajeStopAllScanners()"
                        >
                            <input
                                type="file"
                                accept="image/*"
                                capture="environment"
                                @change="handlePhotoSelect($event)"
                                style="display: none;"
                            />
                            <span class="lk-btn lk-btn-primary" style="display:inline-flex;">
                                📸 {{ $photo ? 'Ambil Ulang Foto Kamera' : 'Buka Kamera / Ambil Foto Bukti' }}
                            </span>
                            <span class="lk-hint" style="display:block;margin-top:6px;">
                                Foto kamera HP (maks 20 MB) otomatis dikompres ringan sebelum diunggah · Disimpan privat.
                            </span>
                        </label>

                        <div x-show="compressing" x-cloak class="lk-alert lk-alert-info">
                            Mengompres foto di perangkat agar unggahan lebih cepat…
                        </div>

                        <div x-show="uploading" x-cloak class="lk-alert lk-alert-info">
                            Mengunggah & memproses foto bukti…
                        </div>

                        <div x-show="compressInfo && !compressing && !uploading" x-cloak class="lk-alert lk-alert-success" x-text="compressInfo"></div>

                        <div x-show="compressError" x-cloak class="lk-alert lk-alert-danger" x-text="compressError"></div>

                        @error('photo')
                            <div class="lk-alert lk-alert-danger">{{ $message }}</div>
                        @enderror

                        @if ($photo && method_exists($photo, 'temporaryUrl'))
                            <div style="margin-top: 0.75rem;">
                                <img src="{{ $photo->temporaryUrl() }}" alt="Preview Bukti Kembali" class="lk-photo-preview" />
                            </div>
                        @endif
                    </div>
                </div>

                <div class="lk-card">
                    <h2 class="lk-card-title">4. Konfirmasi Pengembali</h2>

                    <div class="lk-field">
                        <label class="lk-label">Nama Pengembali (Yang Membawa Alat) *</label>
                        <input type="text" wire:model="returnedBy" class="lk-input" placeholder="cth: Budi Santoso" />
                    </div>

                    <div class="lk-field">
                        <label class="lk-label">Status Pengembali *</label>
                        <select wire:model="returnRelation" class="lk-select">
                            <option value="sendiri">Peminjam sendiri</option>
                            <option value="wakil">Diwakilkan teman / guru</option>
                        </select>
                    </div>

                    @if (! $this->isSelfReturn)
                        <div class="lk-field">
                            <label class="lk-label">Diterima Oleh Petugas</label>
                            <input type="text" wire:model="receivedBy" class="lk-input" />
                        </div>
                    @endif

                    @if ($this->isSelfReturn)
                        <div class="lk-alert lk-alert-warning">
                            <strong>Mode Mandiri:</strong> Setelah kirim, status transaksi menjadi <em>Menunggu Verifikasi</em> sampai Toolman/KKK memeriksa fisik barang.
                        </div>
                    @else
                        <div class="lk-alert lk-alert-success">
                            <strong>Mode Petugas:</strong> Stok unit & wadah langsung pulih begitu tombol konfirmasi ditekan.
                        </div>
                    @endif

                    <button
                        type="button"
                        wire:click="submitReturn"
                        wire:loading.attr="disabled"
                        @disabled($this->selectedCount === 0)
                        class="lk-btn lk-btn-primary lk-btn-checkout"
                    >
                        <span wire:loading.remove wire:target="submitReturn">
                            @if ($this->isSelfReturn)
                                Kirim Bukti Kembali ({{ $this->selectedCount }} item → Verifikasi)
                            @else
                                Konfirmasi Terima Kembali ({{ $this->selectedCount }} item)
                            @endif
                        </span>
                        <span wire:loading wire:target="submitReturn">Menyimpan pengembalian…</span>
                    </button>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
