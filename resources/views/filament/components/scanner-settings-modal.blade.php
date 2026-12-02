@if (auth()->user() && ! auth()->user()->isBorrower())
    @php
        $scannerGroups = [
            [
                'id' => 'connection',
                'title' => '1. Mode Koneksi (2.4G & Bluetooth)',
                'subtitle' => 'Pindah antara Dongle USB 2.4G dan Bluetooth HP/Laptop (nama perangkat: S228WB HID).',
                'items' => [
                    [
                        'slug' => 'wireless-24g',
                        'label' => 'Mode Wireless 2.4G',
                        'kind' => '1D',
                        'badge' => '2.4G',
                        'tone' => 'primary',
                        'hint' => 'Langkah 1 (2.4G): Cabut USB receiver dari PC/base dulu, scan barcode ini untuk masuk Mode 2.4G, lalu lanjutkan ke "Pairing Ulang Receiver 2.4G" bila perlu ditautkan ulang.',
                    ],
                    [
                        'slug' => 'pair-24g',
                        'label' => 'Pairing Ulang Receiver 2.4G',
                        'kind' => '1D',
                        'badge' => 'Pairing',
                        'tone' => 'primary',
                        'hint' => 'Langkah 2 (2.4G): Scan barcode ini hingga lampu indikator putih berkedip cepat, lalu colokkan USB receiver ke PC/base dalam 1 menit sampai terdengar bunyi beep konfirmasi.',
                    ],
                    [
                        'slug' => 'wireless-bluetooth',
                        'label' => 'Mode Bluetooth HID',
                        'kind' => '1D',
                        'badge' => 'Bluetooth',
                        'tone' => 'info',
                        'hint' => 'Langkah 1 (Bluetooth): Scan barcode ini untuk beralih ke mode Bluetooth HID, kemudian lanjutkan scan "Pairing Bluetooth".',
                    ],
                    [
                        'slug' => 'pair-bluetooth',
                        'label' => 'Pairing Bluetooth',
                        'kind' => '1D',
                        'badge' => 'Pairing',
                        'tone' => 'info',
                        'hint' => 'Langkah 2 (Bluetooth): Scan hingga LED biru/hijau berkedip cepat, lalu buka pengaturan Bluetooth HP/Laptop dalam 1 menit dan sambungkan ke "S228WB HID".',
                    ],
                    [
                        'slug' => 'bt-speed-normal',
                        'label' => 'Transfer Bluetooth Normal',
                        'kind' => '1D',
                        'badge' => 'BT',
                        'tone' => 'neutral',
                        'hint' => 'Kecepatan kirim standar untuk mode Bluetooth (default pabrik).',
                    ],
                    [
                        'slug' => 'bt-speed-low',
                        'label' => 'Transfer Bluetooth Lambat',
                        'kind' => '1D',
                        'badge' => 'BT',
                        'tone' => 'neutral',
                        'hint' => 'Gunakan bila sebagian karakter QR terpotong/hilang saat scan lewat Bluetooth di HP tertentu.',
                    ],
                ],
            ],
            [
                'id' => 'sleep',
                'title' => '2. Waktu Sleep & Baterai',
                'subtitle' => 'Atur jeda tidur otomatis scanner untuk menghemat baterai, atau cek sisa daya baterai.',
                'items' => [
                    [
                        'slug' => 'sleep-1m',
                        'label' => 'Sleep 1 Menit',
                        'kind' => '1D',
                        'badge' => 'Hemat',
                        'tone' => 'primary',
                        'hint' => 'Scanner masuk mode tidur otomatis setelah 1 menit tidak dipakai (hemat baterai maksimal).',
                    ],
                    [
                        'slug' => 'sleep-30m',
                        'label' => 'Sleep 30 Menit',
                        'kind' => '1D',
                        'badge' => 'Loket',
                        'tone' => 'primary',
                        'hint' => 'Scanner tetap siaga selama 30 menit sebelum tidur otomatis (nyaman untuk loket Gudang saat jam praktik ramai).',
                    ],
                    [
                        'slug' => 'sleep-5m',
                        'label' => 'Sleep 5 Menit',
                        'kind' => '1D',
                        'badge' => 'Sleep',
                        'tone' => 'neutral',
                        'hint' => 'Scanner masuk mode tidur otomatis setelah 5 menit tidak digunakan.',
                    ],
                    [
                        'slug' => 'sleep-10m',
                        'label' => 'Sleep 10 Menit',
                        'kind' => '1D',
                        'badge' => 'Sleep',
                        'tone' => 'neutral',
                        'hint' => 'Scanner masuk mode tidur otomatis setelah 10 menit tidak digunakan.',
                    ],
                    [
                        'slug' => 'battery-status',
                        'label' => 'Cek Sisa Baterai',
                        'kind' => '1D',
                        'badge' => 'Baterai',
                        'tone' => 'info',
                        'showsOutput' => true,
                        'hint' => 'Klik kotak hasil di bawah lalu scan barcode ini — scanner akan mengetikkan persentase sisa baterai secara otomatis.',
                    ],
                ],
            ],
            [
                'id' => 'basic',
                'title' => '3. Akhiran (Terminator) & Reset Dasar',
                'subtitle' => 'LATEKAJE membutuhkan akhiran Enter (CR) agar setiap hasil scan langsung diproses otomatis.',
                'items' => [
                    [
                        'slug' => 'terminator-cr',
                        'label' => 'Tambah Enter / CR ★',
                        'kind' => '1D',
                        'badge' => 'Rekomendasi',
                        'tone' => 'success',
                        'hint' => 'Wajib untuk LATEKAJE: menambahkan Enter (Carriage Return) otomatis di akhir setiap scan.',
                    ],
                    [
                        'slug' => 'terminator-crlf',
                        'label' => 'Tambah Enter (CR + LF)',
                        'kind' => '1D',
                        'badge' => 'Akhiran',
                        'tone' => 'neutral',
                        'hint' => 'Menambahkan akhiran Carriage Return + Line Feed di setiap hasil scan.',
                    ],
                    [
                        'slug' => 'terminator-tab',
                        'label' => 'Tambah TAB',
                        'kind' => '1D',
                        'badge' => 'Akhiran',
                        'tone' => 'neutral',
                        'hint' => 'Menambahkan tombol TAB di akhir scan (pindah kolom, tidak otomatis submit di LATEKAJE).',
                    ],
                    [
                        'slug' => 'terminator-none',
                        'label' => 'Tanpa Akhiran',
                        'kind' => '1D',
                        'badge' => 'Akhiran',
                        'tone' => 'neutral',
                        'hint' => 'Hanya mengetik kode QR tanpa Enter maupun TAB.',
                    ],
                    [
                        'slug' => 'factory-reset',
                        'label' => 'Reset Pabrik (Factory Default)',
                        'kind' => '1D',
                        'badge' => 'Hati-hati',
                        'tone' => 'danger',
                        'hint' => 'Mengembalikan seluruh konfigurasi scanner Deli ES228WB ke setelan awal pabrik. Setelah reset, pastikan akhiran Enter (CR) aktif kembali.',
                    ],
                ],
            ],
            [
                'id' => 'reading',
                'title' => '4. Mode Baca (QR 2D)',
                'subtitle' => 'Pilih mode tekan pelatuk manual atau scan terus-menerus tanpa menekan tombol.',
                'items' => [
                    [
                        'slug' => 'read-manual',
                        'label' => 'Mode Manual (Tekan Tombol)',
                        'kind' => '2D QR',
                        'badge' => 'QR',
                        'tone' => 'neutral',
                        'hint' => 'Scanner hanya menyala saat tombol pelatuk ditekan (paling aman mencegah scan tak sengaja).',
                    ],
                    [
                        'slug' => 'read-continuous',
                        'label' => 'Mode Otomatis Berkelanjutan',
                        'kind' => '2D QR',
                        'badge' => 'QR',
                        'tone' => 'neutral',
                        'hint' => 'Lampu scanner menyala terus dan langsung membaca setiap QR yang lewat di depannya (cocok saat ditaruh di dudukan/base).',
                    ],
                    [
                        'slug' => 'read-all-barcodes',
                        'label' => 'Izinkan Semua Jenis Barcode',
                        'kind' => '2D QR',
                        'badge' => 'QR',
                        'tone' => 'neutral',
                        'hint' => 'Mengaktifkan pembacaan seluruh simbologi barcode 1D & 2D yang didukung ES228WB.',
                    ],
                    [
                        'slug' => 'read-default',
                        'label' => 'Reset Pengaturan Mode Baca',
                        'kind' => '2D QR',
                        'badge' => 'QR',
                        'tone' => 'neutral',
                        'hint' => 'Mengembalikan pengaturan jenis barcode yang dibaca ke setelan default.',
                    ],
                ],
            ],
            [
                'id' => 'sound',
                'title' => '5. Suara Beep Scanner',
                'subtitle' => 'Nyalakan atau senyapkan bunyi buzzer saat scanner berhasil membaca QR.',
                'items' => [
                    [
                        'slug' => 'sound-on',
                        'label' => 'Nyalakan Suara Beep',
                        'kind' => '1D',
                        'badge' => 'Suara',
                        'tone' => 'neutral',
                        'hint' => 'Mengaktifkan bunyi beep konfirmasi di unit scanner saat barcode terbaca.',
                    ],
                    [
                        'slug' => 'sound-off',
                        'label' => 'Matikan Suara Beep',
                        'kind' => '1D',
                        'badge' => 'Senyap',
                        'tone' => 'neutral',
                        'hint' => 'Mematikan bunyi buzzer pada unit scanner (mode senyap).',
                    ],
                ],
            ],
            [
                'id' => 'storage',
                'title' => '6. Mode Data & Memori Hitung',
                'subtitle' => 'Gunakan Mode Normal untuk LATEKAJE; Mode Hitung menyimpan hasil scan di memori internal scanner.',
                'items' => [
                    [
                        'slug' => 'mode-normal',
                        'label' => 'Mode Normal (Langsung Kirim)',
                        'kind' => '1D',
                        'badge' => 'Default',
                        'tone' => 'success',
                        'hint' => 'Wajib untuk LATEKAJE: setiap QR yang discan langsung dikirim real-time ke PC/HP.',
                    ],
                    [
                        'slug' => 'mode-counting',
                        'label' => 'Mode Hitung (Simpan Memori)',
                        'kind' => '1D',
                        'badge' => 'Offline',
                        'tone' => 'neutral',
                        'hint' => 'Menyimpan hasil scan di memori internal scanner (untuk stok opname jauh dari jangkauan receiver).',
                    ],
                    [
                        'slug' => 'data-upload',
                        'label' => 'Unggah Data Tersimpan',
                        'kind' => '1D',
                        'badge' => 'Upload',
                        'tone' => 'neutral',
                        'showsOutput' => true,
                        'hint' => 'Mengirim semua barcode yang tersimpan dari Mode Hitung ke komputer satu per satu.',
                    ],
                    [
                        'slug' => 'data-count',
                        'label' => 'Total Data Tersimpan',
                        'kind' => '1D',
                        'badge' => 'Cek',
                        'tone' => 'neutral',
                        'showsOutput' => true,
                        'hint' => 'Klik kotak hasil di bawah lalu scan untuk menampilkan jumlah barcode tersimpan di memori scanner.',
                    ],
                    [
                        'slug' => 'data-clear',
                        'label' => 'Hapus Memori Hitung',
                        'kind' => '1D',
                        'badge' => 'Hati-hati',
                        'tone' => 'danger',
                        'hint' => 'Menghapus seluruh data barcode yang tersimpan pada memori internal Mode Hitung secara permanen.',
                    ],
                ],
            ],
        ];

        $scannerPresets = [];
        foreach ($scannerGroups as $group) {
            foreach ($group['items'] as $item) {
                $scannerPresets[$item['slug']] = [
                    'slug' => $item['slug'],
                    'label' => $item['label'],
                    'group' => $group['title'],
                    'kind' => $item['kind'],
                    'badge' => $item['badge'],
                    'tone' => $item['tone'],
                    'hint' => $item['hint'],
                    'showsOutput' => (bool) ($item['showsOutput'] ?? false),
                    'image' => asset('images/scanner/es228wb/'.$item['slug'].'.png'),
                ];
            }
        }
    @endphp

    <div
        class="lk-scanner-cfg-trigger"
        wire:ignore
        x-data="{
            open: false,
            selectedSlug: null,
            outputText: '',
            presets: @js($scannerPresets),
            get active() {
                return this.selectedSlug ? (this.presets[this.selectedSlug] || null) : null;
            },
            openModal() {
                this.selectedSlug = null;
                this.outputText = '';
                this.open = true;
            },
            closeModal() {
                this.open = false;
                this.selectedSlug = null;
                this.outputText = '';
            },
            pick(slug) {
                if (this.selectedSlug === slug) {
                    this.selectedSlug = null;
                    this.outputText = '';
                    return;
                }
                this.selectedSlug = slug;
                this.outputText = '';
                this.$nextTick(() => {
                    if (this.$refs.barcodeStage) {
                        this.$refs.barcodeStage.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                    }
                    if (this.active && this.active.showsOutput && this.$refs.outputInput) {
                        this.$refs.outputInput.focus();
                    }
                });
            }
        }"
        @keydown.escape.window="if (open) closeModal()"
    >
        <button type="button" @click="openModal()" class="lk-btn">
            ⚙️ Setting Scanner
        </button>

        <template x-teleport="body">
            <div
                x-show="open"
                x-cloak
                class="lk-scfg-backdrop"
                @click.self="closeModal()"
                role="dialog"
                aria-modal="true"
                aria-label="Setting Scanner Deli ES228WB"
            >
                <div class="lk-scfg-dialog">
                    <div class="lk-scfg-head">
                        <div>
                            <h3 class="lk-scfg-title">⚙️ Setting Barcode Scanner (Deli ES228WB / S228WB)</h3>
                            <p class="lk-scfg-sub">
                                Pilih <strong>1 tombol</strong> di bawah untuk menampilkan barcode setting secara tunggal agar tidak salah scan.
                            </p>
                        </div>
                        <button type="button" @click="closeModal()" class="lk-btn lk-btn-sm" aria-label="Tutup">
                            ✕ Tutup
                        </button>
                    </div>

                    <div class="lk-scfg-body">
                        {{-- AREA TAMPIL BARCODE TUNGGAL (HANYA MUNCUL BILA 1 TOMBOL DIPILIH) --}}
                        <div x-ref="barcodeStage">
                            <template x-if="active">
                                <div class="lk-scfg-stage" :class="active.tone === 'danger' ? 'is-danger' : ''">
                                    <div class="lk-scfg-stage-head">
                                        <div>
                                            <span class="lk-scfg-stage-group" x-text="active.group"></span>
                                            <div class="lk-scfg-stage-title-row">
                                                <h4 class="lk-scfg-stage-title" x-text="active.label"></h4>
                                                <span class="lk-pill lk-pill-info" x-text="active.kind"></span>
                                            </div>
                                        </div>
                                        <button type="button" @click="selectedSlug = null" class="lk-btn lk-btn-sm">
                                            ✕ Sembunyikan
                                        </button>
                                    </div>

                                    {{-- KARTU PUTIH MURNI ANTI-DARK-MODE AGAR SCANNER OPTIK MUDAH MEMBACA --}}
                                    <div class="lk-scfg-white-card">
                                        <img
                                            :src="active.image"
                                            :alt="active.label"
                                            :class="active.kind === '2D QR' ? 'lk-scfg-img lk-scfg-img-qr' : 'lk-scfg-img lk-scfg-img-1d'"
                                        />
                                    </div>

                                    <p class="lk-scfg-hint" x-text="active.hint"></p>

                                    <template x-if="active.showsOutput">
                                        <div class="lk-scfg-output">
                                            <label class="lk-label">Hasil Output Scanner (klik di sini sebelum scan):</label>
                                            <input
                                                type="text"
                                                x-ref="outputInput"
                                                x-model="outputText"
                                                placeholder="Arahkan scanner ke barcode di atas — hasil akan muncul di kotak ini..."
                                                class="lk-input"
                                                autocomplete="off"
                                            />
                                        </div>
                                    </template>
                                </div>
                            </template>

                            <template x-if="!active">
                                <div class="lk-scfg-empty">
                                    🔒 Barcode sengaja disembunyikan hingga Anda memilih salah satu tombol pengaturan di bawah ini — aman dari salah scan.
                                </div>
                            </template>
                        </div>

                        {{-- DAFTAR MULTI-BUTTON TERKATEGORI --}}
                        <div class="lk-scfg-groups">
                            @foreach ($scannerGroups as $group)
                                <div class="lk-scfg-group">
                                    <div class="lk-scfg-group-head">
                                        <h4 class="lk-scfg-group-title">{{ $group['title'] }}</h4>
                                        <p class="lk-scfg-group-sub">{{ $group['subtitle'] }}</p>
                                    </div>
                                    <div class="lk-scfg-btn-grid">
                                        @foreach ($group['items'] as $item)
                                            <button
                                                type="button"
                                                @click="pick('{{ $item['slug'] }}')"
                                                :class="{
                                                    'is-active': selectedSlug === '{{ $item['slug'] }}',
                                                    'is-danger': '{{ $item['tone'] }}' === 'danger',
                                                    'is-success': '{{ $item['tone'] }}' === 'success'
                                                }"
                                                class="lk-scfg-opt-btn"
                                            >
                                                <span class="lk-scfg-opt-label">{{ $item['label'] }}</span>
                                                <span class="lk-scfg-opt-badge">{{ $item['badge'] }}</span>
                                            </button>
                                        @endforeach
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
        </template>
    </div>
@endif
