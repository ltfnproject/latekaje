<x-filament-panels::page>
    <div class="lk-about-shell">
        {{-- 1. HERO IDENTITAS APLIKASI & PERAN AKTIF --}}
        <div class="lk-card lk-about-hero">
            <div class="lk-about-brand">
                <span class="lk-about-logo-halo">
                    <img src="/images/logo-tjkt-smkw9-sm.png?v=2" alt="Logo TJKT SMK Walisongo Pecangaan" class="lk-about-logo" />
                </span>
                <div>
                    <div class="lk-about-badges">
                        <span class="lk-pill lk-pill-amber">{{ __('common.about_version', ['version' => \App\Filament\Pages\AboutApp::APP_VERSION]) }}</span>
                        <span class="lk-pill lk-pill-info">Jurusan TJKT · SMK Walisongo Pecangaan</span>
                        <span class="lk-pill lk-pill-success">Peran Anda: {{ $this->roleDisplayLabel }}</span>
                    </div>
                    <h2 class="lk-about-title">LATEKAJE — Layanan Inventaris & Peminjaman Alat TJKT</h2>
                    <p class="lk-about-lead">{{ $this->roleSummary }}</p>
                </div>
            </div>
        </div>

        {{-- 2. FITUR & KEMAMPUAN SESUAI HAK AKSES --}}
        <div class="lk-card">
            <h3 class="lk-card-title">Fitur & Menu Sesuai Hak Akses Anda</h3>
            <p class="lk-card-sub">Daftar kemampuan berikut disesuaikan otomatis dengan peran <strong>{{ $this->roleDisplayLabel }}</strong>.</p>

            <div class="lk-about-grid">
                @foreach ($this->roleModules as $mod)
                    <div class="lk-about-feature">
                        <div class="lk-about-feature-head">
                            <span class="lk-pill lk-pill-amber">{{ $mod['num'] }}</span>
                            <strong>{{ $mod['title'] }}</strong>
                        </div>
                        <p>{{ $mod['desc'] }}</p>
                    </div>
                @endforeach
            </div>
        </div>

        {{-- 3. PANDUAN OPERASIONAL SESUAI PERAN + KONTEKS WEWENANG --}}
        <div class="lk-about-two-col">
            <div class="lk-card">
                <h3 class="lk-card-title">Panduan Penggunaan ({{ $this->roleDisplayLabel }})</h3>
                <ol class="lk-about-steps">
                    @foreach ($this->roleGuideSteps as $step)
                        <li>
                            <strong>{{ $step['title'] }}</strong> — {{ $step['body'] }}
                        </li>
                    @endforeach
                </ol>
            </div>

            @if ($this->showRoleMatrix)
                <div class="lk-card">
                    <h3 class="lk-card-title">Ringkasan Struktur Peran TJKT</h3>
                    <div class="lk-about-table-wrap">
                        <table class="lk-about-table">
                            <thead>
                                <tr>
                                    <th>Peran</th>
                                    <th>Cakupan Kewenangan</th>
                                </tr>
                            </thead>
                            <tbody>
                                @if ($this->currentRole === 'superadmin')
                                    <tr>
                                        <td><span class="lk-pill lk-pill-danger">Super Admin</span></td>
                                        <td>Administrasi penuh sistem, ACL kustom, integrasi WA/Webhook, tutup paksa darurat, &amp; seluruh audit log.</td>
                                    </tr>
                                @endif
                                <tr>
                                    <td><span class="lk-pill lk-pill-amber">KKK (Ketua Jurusan)</span></td>
                                    <td>Master inventaris, sumber anggaran &amp; barang masuk (Rp), delegasi ke Toolman, ACC kritis/Berjangka, verifikasi kembali, &amp; persetujuan Afkir.</td>
                                </tr>
                                <tr>
                                    <td><span class="lk-pill lk-pill-info">Toolman (Teknisi)</span></td>
                                    <td>Operasional Gudang TJKT, pinjam/kembali cepat, ACC kritis &amp; verifikasi foto, Kit/Wadah/BHP, cetak QR, servis tiket, &amp; kelola peminjam + rotasi Prakerin.</td>
                                </tr>
                                <tr>
                                    <td><span class="lk-pill lk-pill-success">Admin Prakerin</span></td>
                                    <td>Bantu input pinjam/kembali reguler, cek stok/BHP, cetak QR, &amp; lapor kerusakan (tanpa ACC kritis, verifikasi, hapus permanen, maupun anggaran).</td>
                                </tr>
                                <tr>
                                    <td><span class="lk-pill" style="background:var(--lk-code-bg);color:var(--lk-text);">Peminjam</span></td>
                                    <td>Siswa, Guru, &amp; Karyawan: pinjam mandiri via Kamera HP, kembali wajib QR + foto kamera, &amp; lihat riwayat pribadi.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            @elseif ($this->currentRole === 'assistant')
                <div class="lk-card">
                    <h3 class="lk-card-title">Batas Wewenang Admin Prakerin</h3>
                    <ul class="lk-about-steps" style="list-style: disc;">
                        <li><strong>Dapat dilakukan:</strong> input pinjam/kembali reguler di loket, mencetak stiker QR baru, mencatat pemakaian BHP, melihat stok per lokasi, dan membuka tiket kerusakan.</li>
                        <li><strong>Diteruskan ke Toolman / KKK:</strong> persetujuan (ACC) alat kritis &amp; Berjangka, verifikasi foto pengembalian mandiri siswa, penghapusan data permanen, Afkir, dan pengelolaan akun.</li>
                        <li><strong>Tanggung jawab akun:</strong> semua tindakan operasional tercatat atas nama akun Anda di Log Operasional — jangan meminjamkan akun kepada orang lain.</li>
                    </ul>
                </div>
            @else
                <div class="lk-card">
                    <h3 class="lk-card-title">Tata Tertib Peminjaman TJKT</h3>
                    <ul class="lk-about-steps" style="list-style: disc;">
                        <li><strong>Jaga kerahasiaan akun:</strong> segera ganti password awal (<code>DDMMYYYY</code>) dan jangan meminjamkan akun ke orang lain karena tanggung jawab alat melekat pada akun peminjam.</li>
                        <li><strong>Alur pengembalian mandiri:</strong> cukup scan ulang QR alat/kit dan ambil foto bukti langsung dari kamera HP — letakkan alat di meja Gudang TJKT agar segera diverifikasi Toolman.</li>
                        <li><strong>Laporkan bila alat bermasalah:</strong> jika perangkat rusak atau kelengkapan kurang, pilih kondisi <em>Rusak</em> dan tulis catatannya saat pengembalian agar segera diperbaiki teknisi.</li>
                        <li><strong>Lupa password?</strong> Hubungi Toolman di Gudang TJKT atau KKK untuk mereset password awal akun Anda.</li>
                    </ul>
                </div>
            @endif
        </div>

        {{-- 4. INFORMASI INSTITUSI & TEKNIS (TERBATAS SESUAI ROLE) --}}
        <div class="lk-card">
            <h3 class="lk-card-title">Informasi Layanan & Institusi</h3>
            <div class="lk-about-meta-grid">
                <div class="lk-about-meta-item">
                    <span class="lk-about-meta-label">Satuan Pendidikan</span>
                    <strong>SMK Walisongo Pecangaan — Jepara</strong>
                </div>
                <div class="lk-about-meta-item">
                    <span class="lk-about-meta-label">Konsentrasi Keahlian</span>
                    <strong>Teknik Jaringan Komputer dan Telekomunikasi (TJKT)</strong>
                </div>
                <div class="lk-about-meta-item">
                    <span class="lk-about-meta-label">Ruang Layanan Terkelola</span>
                    <strong>Gudang TJKT, Kantor TJKT, Lab TJKT, Lab KKPI, Lab FO, &amp; Server Room</strong>
                </div>
                <div class="lk-about-meta-item">
                    <span class="lk-about-meta-label">Pengembang v4</span>
                    <strong>Lutfi Nurohman - LTFN Project</strong>
                </div>
                <div class="lk-about-meta-item">
                    <span class="lk-about-meta-label">Perintis Fondasi (v1–v3)</span>
                    <strong>Alfin (Toolman TJKT)</strong>
                </div>

                @if ($this->showTechnicalInfo)
                    @foreach ($this->technicalSpecs as $label => $value)
                        <div class="lk-about-meta-item">
                            <span class="lk-about-meta-label">{{ $label }}</span>
                            <strong>{{ $value }}</strong>
                        </div>
                    @endforeach
                @endif
            </div>
        </div>
    </div>
</x-filament-panels::page>
