@php
    use App\Models\FundingSource;
    use App\Models\Procurement;
    use App\Services\InventoryReportService;
@endphp

<x-filament-panels::page>
    <div class="lk-rpt-wrap">
        {{-- Top Action Bar --}}
        <div class="lk-rpt-topbar">
            <div class="lk-rpt-tabs" role="tablist">
                @if (in_array(InventoryReportService::TAB_OVERVIEW, $allowedTabs, true))
                    <button
                        type="button"
                        wire:click="setTab('{{ InventoryReportService::TAB_OVERVIEW }}')"
                        class="lk-rpt-tab {{ $activeTab === InventoryReportService::TAB_OVERVIEW ? 'is-active' : '' }}"
                    >
                        Ringkasan Global &amp; Kategori
                    </button>
                @endif

                @if (in_array(InventoryReportService::TAB_FUNDING, $allowedTabs, true))
                    <button
                        type="button"
                        wire:click="setTab('{{ InventoryReportService::TAB_FUNDING }}')"
                        class="lk-rpt-tab {{ $activeTab === InventoryReportService::TAB_FUNDING ? 'is-active' : '' }}"
                    >
                        Sumber Anggaran &amp; Tahun
                    </button>
                @endif

                @if (in_array(InventoryReportService::TAB_KIR, $allowedTabs, true))
                    <button
                        type="button"
                        wire:click="setTab('{{ InventoryReportService::TAB_KIR }}')"
                        class="lk-rpt-tab {{ $activeTab === InventoryReportService::TAB_KIR ? 'is-active' : '' }}"
                    >
                        KIR Ruangan
                    </button>
                @endif

                @if (in_array(InventoryReportService::TAB_OPERATIONS, $allowedTabs, true))
                    <button
                        type="button"
                        wire:click="setTab('{{ InventoryReportService::TAB_OPERATIONS }}')"
                        class="lk-rpt-tab {{ $activeTab === InventoryReportService::TAB_OPERATIONS ? 'is-active' : '' }}"
                    >
                        Rekap Peminjaman &amp; Servis
                    </button>
                @endif
            </div>

            <div class="lk-rpt-actions">
                <label class="lk-rpt-inline-label">
                    <span>Kertas:</span>
                    <select wire:model.live="printPaper" class="lk-rpt-select lk-rpt-select-sm">
                        <option value="a4">A4</option>
                        <option value="f4">F4 / Folio</option>
                    </select>
                </label>

                @if ($canViewFinancials)
                    <button type="button" wire:click="toggleSignatoryEditor" class="lk-rpt-btn lk-rpt-btn-secondary">
                        Kop &amp; TTD (3 Pihak)
                    </button>
                    @if ($urls['print_global'])
                        <a href="{{ $urls['print_global'] }}" target="_blank" rel="noopener" class="lk-rpt-btn lk-rpt-btn-secondary">
                            Cetak / PDF Global
                        </a>
                    @endif
                    @if ($urls['excel_global'])
                        <a href="{{ $urls['excel_global'] }}" class="lk-rpt-btn lk-rpt-btn-primary">
                            Export Excel (6 Sheet)
                        </a>
                    @endif
                @endif
            </div>
        </div>

        {{-- Signatory & Kop Settings Panel (KKK & Super Admin Only) --}}
        @if ($canViewFinancials && $showSignatoryEditor)
            <div class="lk-rpt-card lk-rpt-signatory-card">
                <div class="lk-rpt-card-head">
                    <div>
                        <h3 class="lk-rpt-card-title">Pengaturan Kop Surat &amp; Blok Tanda Tangan Resmi (3 Pihak)</h3>
                        <p class="lk-rpt-card-sub">Tersimpan otomatis pada sistem (0 migrasi DB) dan digunakan pada seluruh cetak KIR Ruangan, Laporan Global, &amp; Rekap Operasional.</p>
                    </div>
                    <button type="button" wire:click="toggleSignatoryEditor" class="lk-rpt-btn lk-rpt-btn-ghost">Tutup</button>
                </div>

                <form wire:submit="saveSignatories" class="lk-rpt-sig-form">
                    <div class="lk-rpt-form-grid lk-rpt-form-grid-2">
                        <label class="lk-rpt-field">
                            <span>Nama Sekolah (Kop Baris 1)</span>
                            <input type="text" wire:model="signatoryForm.report_school_name" class="lk-rpt-input">
                        </label>
                        <label class="lk-rpt-field">
                            <span>Kota / Lokasi Tanggal TTD</span>
                            <input type="text" wire:model="signatoryForm.report_city" class="lk-rpt-input">
                        </label>
                        <label class="lk-rpt-field lk-rpt-col-span-2">
                            <span>Nama Kompetensi Keahlian / Jurusan (Kop Baris 2)</span>
                            <input type="text" wire:model="signatoryForm.report_department_name" class="lk-rpt-input">
                        </label>
                        <label class="lk-rpt-field lk-rpt-col-span-2">
                            <span>Alamat &amp; Informasi Kop (Kop Baris 3)</span>
                            <input type="text" wire:model="signatoryForm.report_school_address" class="lk-rpt-input">
                        </label>
                    </div>

                    <div class="lk-rpt-form-grid lk-rpt-form-grid-3">
                        <div class="lk-rpt-sig-box">
                            <div class="lk-rpt-sig-box-title">Pihak 1 — Mengetahui (Kiri)</div>
                            <label class="lk-rpt-field">
                                <span>Jabatan</span>
                                <input type="text" wire:model="signatoryForm.report_principal_title" class="lk-rpt-input">
                            </label>
                            <label class="lk-rpt-field">
                                <span>Nama Lengkap &amp; Gelar</span>
                                <input type="text" wire:model="signatoryForm.report_principal_name" placeholder="Kosongkan untuk garis titik-titik" class="lk-rpt-input">
                            </label>
                            <label class="lk-rpt-field">
                                <span>NIP / NIY (Opsional)</span>
                                <input type="text" wire:model="signatoryForm.report_principal_nip" placeholder="Contoh: NIY. 123456" class="lk-rpt-input">
                            </label>
                        </div>

                        <div class="lk-rpt-sig-box">
                            <div class="lk-rpt-sig-box-title">Pihak 2 — Menyetujui (Tengah)</div>
                            <label class="lk-rpt-field">
                                <span>Jabatan</span>
                                <input type="text" wire:model="signatoryForm.report_sarpras_title" class="lk-rpt-input">
                            </label>
                            <label class="lk-rpt-field">
                                <span>Nama Lengkap &amp; Gelar</span>
                                <input type="text" wire:model="signatoryForm.report_sarpras_name" placeholder="Kosongkan untuk garis titik-titik" class="lk-rpt-input">
                            </label>
                            <label class="lk-rpt-field">
                                <span>NIP / NIY (Opsional)</span>
                                <input type="text" wire:model="signatoryForm.report_sarpras_nip" placeholder="Contoh: NIY. 123456" class="lk-rpt-input">
                            </label>
                        </div>

                        <div class="lk-rpt-sig-box">
                            <div class="lk-rpt-sig-box-title">Pihak 3 — Pembuat Laporan (Kanan)</div>
                            <label class="lk-rpt-field">
                                <span>Jabatan</span>
                                <input type="text" wire:model="signatoryForm.report_kkk_title" class="lk-rpt-input">
                            </label>
                            <label class="lk-rpt-field">
                                <span>Nama Lengkap &amp; Gelar</span>
                                <input type="text" wire:model="signatoryForm.report_kkk_name" placeholder="Kosongkan untuk garis titik-titik" class="lk-rpt-input">
                            </label>
                            <label class="lk-rpt-field">
                                <span>NIP / NIY (Opsional)</span>
                                <input type="text" wire:model="signatoryForm.report_kkk_nip" placeholder="Contoh: NIY. 123456" class="lk-rpt-input">
                            </label>
                        </div>
                    </div>

                    <div class="lk-rpt-form-footer">
                        <button type="submit" class="lk-rpt-btn lk-rpt-btn-primary">Simpan Pengaturan Kop &amp; TTD</button>
                    </div>
                </form>
            </div>
        @endif

        {{-- ============================================================= --}}
        {{-- TAB 1: RINGKASAN GLOBAL & 9 KATEGORI TJKT (KKK & SUPER ADMIN) --}}
        {{-- ============================================================= --}}
        @if ($activeTab === InventoryReportService::TAB_OVERVIEW && $canViewFinancials && $overview)
            @php $kpi = $overview['kpi']; @endphp

            <div class="lk-rpt-kpi-grid">
                <div class="lk-rpt-kpi">
                    <div class="lk-rpt-kpi-label">Total Unit Aktif (Non-Afkir)</div>
                    <div class="lk-rpt-kpi-val">{{ number_format($kpi['active_units']) }}</div>
                    <div class="lk-rpt-kpi-sub">
                        Tersedia: <strong>{{ $kpi['available_units'] }}</strong> · Dipinjam: <strong>{{ $kpi['borrowed_units'] }}</strong> · Terpasang: <strong>{{ $kpi['installed_units'] }}</strong>
                    </div>
                </div>

                <div class="lk-rpt-kpi">
                    <div class="lk-rpt-kpi-label">Kondisi Aset &amp; Afkir</div>
                    <div class="lk-rpt-kpi-val">{{ number_format($kpi['good_active_units']) }} Baik</div>
                    <div class="lk-rpt-kpi-sub">
                        Rusak: <strong>{{ $kpi['damaged_active_units'] + $kpi['total_loss_active_units'] }}</strong> · Afkir: <strong>{{ $kpi['retired_units'] }}</strong> · Katalog: <strong>{{ $kpi['catalog_count'] }}</strong>
                    </div>
                </div>

                <div class="lk-rpt-kpi lk-rpt-kpi-accent">
                    <div class="lk-rpt-kpi-label">Estimasi Nilai Aset Aktif</div>
                    <div class="lk-rpt-kpi-val">{{ InventoryReportService::formatRupiah($kpi['active_asset_value'] ?? 0) }}</div>
                    <div class="lk-rpt-kpi-sub">
                        Dari {{ number_format($kpi['priced_active_units']) }} unit terisi harga ({{ number_format($kpi['unpriced_active_units']) }} belum terisi)
                    </div>
                </div>

                <div class="lk-rpt-kpi">
                    <div class="lk-rpt-kpi-label">Total Belanja Barang Masuk</div>
                    <div class="lk-rpt-kpi-val">{{ InventoryReportService::formatRupiah($kpi['total_procurement_value'] ?? 0) }}</div>
                    <div class="lk-rpt-kpi-sub">
                        Massal: {{ $kpi['bulk_containers'] }} wadah ({{ number_format($kpi['bulk_total_qty']) }} qty) · BHP menipis: {{ $kpi['consumable_low_stock'] }}
                    </div>
                </div>
            </div>

            <div class="lk-rpt-card">
                <div class="lk-rpt-card-head">
                    <div>
                        <h3 class="lk-rpt-card-title">Rekap Inventaris per Kategori TJKT</h3>
                        <p class="lk-rpt-card-sub">Distribusi kondisi, status operasional, wadah massal, dan estimasi nilai aset aktif tiap kategori.</p>
                    </div>
                </div>

                <div class="lk-rpt-table-wrap">
                    <table class="lk-rpt-table">
                        <thead>
                            <tr>
                                <th>Kategori</th>
                                <th class="num">Katalog</th>
                                <th class="num">Total Unit</th>
                                <th class="num">Baik</th>
                                <th class="num">Rusak</th>
                                <th class="num">Tersedia</th>
                                <th class="num">Dipinjam</th>
                                <th class="num">Terpasang</th>
                                <th class="num">Afkir</th>
                                <th class="num">Massal (Qty)</th>
                                <th class="num">Estimasi Nilai Aktif (Rp)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($overview['categories'] as $cat)
                                <tr>
                                    <td>
                                        <span class="lk-rpt-code">{{ $cat['code'] }}</span>
                                        <strong>{{ $cat['name'] }}</strong>
                                    </td>
                                    <td class="num">{{ number_format($cat['catalog_count']) }}</td>
                                    <td class="num"><strong>{{ number_format($cat['total_units']) }}</strong></td>
                                    <td class="num lk-text-success">{{ number_format($cat['good_units']) }}</td>
                                    <td class="num {{ $cat['damaged_units'] > 0 ? 'lk-text-danger' : '' }}">{{ number_format($cat['damaged_units']) }}</td>
                                    <td class="num">{{ number_format($cat['available_units']) }}</td>
                                    <td class="num">{{ number_format($cat['borrowed_units']) }}</td>
                                    <td class="num lk-text-info">{{ number_format($cat['installed_units']) }}</td>
                                    <td class="num">{{ number_format($cat['retired_units']) }}</td>
                                    <td class="num">{{ number_format($cat['bulk_qty']) }}</td>
                                    <td class="num"><strong>{{ InventoryReportService::formatRupiah($cat['active_value'] ?? 0) }}</strong></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="lk-rpt-card">
                <div class="lk-rpt-card-head">
                    <div>
                        <h3 class="lk-rpt-card-title">Sebaran Aset &amp; Nilai per Ruangan / Lokasi</h3>
                        <p class="lk-rpt-card-sub">Klik tombol KIR pada baris ruangan untuk membuka Kartu Inventaris Ruangan secara langsung.</p>
                    </div>
                </div>
                <div class="lk-rpt-table-wrap">
                    <table class="lk-rpt-table">
                        <thead>
                            <tr>
                                <th>Ruangan / Lokasi</th>
                                <th class="num">Unit Aktif</th>
                                <th class="num">Baik</th>
                                <th class="num">Rusak</th>
                                <th class="num">Terpasang</th>
                                <th class="num">Dipinjam</th>
                                <th class="num">Massal (Qty)</th>
                                <th class="num">Kit</th>
                                <th class="num">Nilai Aktif (Rp)</th>
                                <th class="ctr">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($overview['locations'] as $loc)
                                <tr>
                                    <td><strong>{{ $loc['label'] }}</strong></td>
                                    <td class="num"><strong>{{ number_format($loc['active_units']) }}</strong></td>
                                    <td class="num lk-text-success">{{ number_format($loc['good_units']) }}</td>
                                    <td class="num {{ $loc['damaged_units'] > 0 ? 'lk-text-danger' : '' }}">{{ number_format($loc['damaged_units']) }}</td>
                                    <td class="num lk-text-info">{{ number_format($loc['installed_units']) }}</td>
                                    <td class="num">{{ number_format($loc['borrowed_units']) }}</td>
                                    <td class="num">{{ number_format($loc['bulk_total_qty']) }}</td>
                                    <td class="num">{{ number_format($loc['kit_count']) }}</td>
                                    <td class="num"><strong>{{ InventoryReportService::formatRupiah($loc['active_value'] ?? 0) }}</strong></td>
                                    <td class="ctr">
                                        <button type="button" wire:click="selectKirLocation({{ $loc['id'] }})" class="lk-rpt-btn lk-rpt-btn-xs">
                                            Buka KIR
                                        </button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        {{-- ============================================================= --}}
        {{-- TAB 2: SUMBER ANGGARAN & TAHUN (KKK & SUPER ADMIN ONLY)       --}}
        {{-- ============================================================= --}}
        @if ($activeTab === InventoryReportService::TAB_FUNDING && $canViewFinancials && $funding)
            <div class="lk-rpt-filter-bar">
                <label class="lk-rpt-inline-label">
                    <span>Tipe Batch:</span>
                    <select wire:model.live="fundingEntryType" class="lk-rpt-select">
                        <option value="">Semua Tipe</option>
                        @foreach (Procurement::entryTypeOptions() as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="lk-rpt-inline-label">
                    <span>Jenis Sumber:</span>
                    <select wire:model.live="fundingSourceType" class="lk-rpt-select">
                        <option value="">Semua Sumber</option>
                        @foreach (FundingSource::sourceTypeOptions() as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="lk-rpt-inline-label">
                    <span>Tahun Anggaran:</span>
                    <select wire:model.live="fundingYear" class="lk-rpt-select">
                        <option value="">Semua Tahun</option>
                        @foreach ($funding['available_years'] as $yr)
                            <option value="{{ $yr }}">{{ $yr }}</option>
                        @endforeach
                    </select>
                </label>
            </div>

            <div class="lk-rpt-kpi-grid">
                <div class="lk-rpt-kpi">
                    <div class="lk-rpt-kpi-label">Total Batch Barang Masuk</div>
                    <div class="lk-rpt-kpi-val">{{ number_format($funding['kpi']['batch_count']) }} Batch</div>
                    <div class="lk-rpt-kpi-sub">Pengadaan Baru: {{ $funding['kpi']['new_batch_count'] }} · Inventaris Lama: {{ $funding['kpi']['legacy_batch_count'] }}</div>
                </div>
                <div class="lk-rpt-kpi">
                    <div class="lk-rpt-kpi-label">Total Kuantitas Masuk</div>
                    <div class="lk-rpt-kpi-val">{{ number_format($funding['kpi']['asset_units']) }} Aset</div>
                    <div class="lk-rpt-kpi-sub">Ditambah {{ number_format($funding['kpi']['consumable_qty']) }} qty Bahan Habis Pakai</div>
                </div>
                <div class="lk-rpt-kpi">
                    <div class="lk-rpt-kpi-label">Nilai Belanja Aset</div>
                    <div class="lk-rpt-kpi-val">{{ InventoryReportService::formatRupiah($funding['kpi']['asset_value']) }}</div>
                    <div class="lk-rpt-kpi-sub">Nilai BHP: {{ InventoryReportService::formatRupiah($funding['kpi']['consumable_value']) }}</div>
                </div>
                <div class="lk-rpt-kpi lk-rpt-kpi-accent">
                    <div class="lk-rpt-kpi-label">Total Nilai Pengadaan</div>
                    <div class="lk-rpt-kpi-val">{{ InventoryReportService::formatRupiah($funding['kpi']['total_value']) }}</div>
                    <div class="lk-rpt-kpi-sub">Gabungan Aset &amp; BHP sesuai filter</div>
                </div>
            </div>

            <div class="lk-rpt-card">
                <div class="lk-rpt-card-head">
                    <div>
                        <h3 class="lk-rpt-card-title">Rekap per Sumber Anggaran &amp; Tahun</h3>
                        <p class="lk-rpt-card-sub">Agregasi seluruh batch pembelanjaan (1 Sumber Anggaran dapat memiliki banyak batch).</p>
                    </div>
                </div>
                <div class="lk-rpt-table-wrap">
                    <table class="lk-rpt-table">
                        <thead>
                            <tr>
                                <th>Sumber Anggaran</th>
                                <th>Jenis</th>
                                <th class="ctr">Tahun</th>
                                <th class="num">Batch</th>
                                <th class="num">Qty Aset</th>
                                <th class="num">Qty BHP</th>
                                <th class="num">Nilai Aset (Rp)</th>
                                <th class="num">Total Nilai (Rp)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($funding['sources'] as $src)
                                <tr>
                                    <td><strong>{{ $src['name'] }}</strong></td>
                                    <td>{{ $src['source_type_label'] }}</td>
                                    <td class="ctr">{{ $src['fiscal_year'] ?? '-' }}</td>
                                    <td class="num">{{ number_format($src['batch_count']) }}</td>
                                    <td class="num">{{ number_format($src['asset_units']) }}</td>
                                    <td class="num">{{ number_format($src['consumable_qty']) }}</td>
                                    <td class="num">{{ InventoryReportService::formatRupiah($src['asset_value']) }}</td>
                                    <td class="num"><strong>{{ InventoryReportService::formatRupiah($src['total_value']) }}</strong></td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="8" class="ctr lk-rpt-empty">Belum ada batch barang masuk yang sesuai filter.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="lk-rpt-card">
                <div class="lk-rpt-card-head">
                    <div>
                        <h3 class="lk-rpt-card-title">Daftar Batch Barang Masuk</h3>
                        <p class="lk-rpt-card-sub">Rincian transaksi pengadaan dan saldo awal pada filter terpilih.</p>
                    </div>
                </div>
                <div class="lk-rpt-table-wrap">
                    <table class="lk-rpt-table">
                        <thead>
                            <tr>
                                <th>Kode Batch</th>
                                <th>Tanggal</th>
                                <th>Tipe</th>
                                <th>Sumber Anggaran</th>
                                <th>Vendor</th>
                                <th class="num">Aset</th>
                                <th class="num">BHP</th>
                                <th class="num">Total Nilai (Rp)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($funding['batches'] as $batch)
                                <tr>
                                    <td><span class="lk-rpt-code">{{ $batch['batch_code'] }}</span></td>
                                    <td>{{ $batch['received_at'] }}</td>
                                    <td>
                                        <span class="lk-rpt-badge {{ $batch['entry_type'] === Procurement::TYPE_NEW ? 'is-info' : 'is-neutral' }}">
                                            {{ $batch['entry_type'] === Procurement::TYPE_NEW ? 'Barang Baru' : 'Inventaris Lama' }}
                                        </span>
                                    </td>
                                    <td>{{ $batch['funding_source'] }}</td>
                                    <td>{{ $batch['vendor'] }}</td>
                                    <td class="num">{{ number_format($batch['asset_units']) }}</td>
                                    <td class="num">{{ number_format($batch['consumable_qty']) }}</td>
                                    <td class="num"><strong>{{ InventoryReportService::formatRupiah($batch['total_value']) }}</strong></td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="8" class="ctr lk-rpt-empty">Belum ada data batch barang masuk.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        {{-- ============================================================= --}}
        {{-- TAB 3: KARTU INVENTARIS RUANGAN (KIR) — KKK, SUPERADMIN, TOOLMAN --}}
        {{-- ============================================================= --}}
        @if ($activeTab === InventoryReportService::TAB_KIR)
            {{-- Quick Room Selector Chips --}}
            <div class="lk-rpt-room-grid">
                @foreach ($locationsSummary as $loc)
                    <button
                        type="button"
                        wire:click="selectKirLocation({{ $loc['id'] }})"
                        class="lk-rpt-room-chip {{ $kirLocationId === $loc['id'] ? 'is-active' : '' }}"
                    >
                        <div class="lk-rpt-room-name">{{ $loc['label'] }}</div>
                        <div class="lk-rpt-room-meta">
                            {{ number_format($loc['active_units']) }} unit
                            @if ($loc['bulk_containers'] > 0)
                                · {{ $loc['bulk_containers'] }} wadah
                            @endif
                            @if ($loc['kit_count'] > 0)
                                · {{ $loc['kit_count'] }} kit
                            @endif
                        </div>
                    </button>
                @endforeach
            </div>

            @if ($kir)
                <div class="lk-rpt-filter-bar lk-rpt-filter-between">
                    <div class="lk-rpt-filter-left">
                        <label class="lk-rpt-check">
                            <input type="checkbox" wire:model.live="kirIncludeRetired">
                            <span>Sertakan Unit Afkir</span>
                        </label>
                        <label class="lk-rpt-check">
                            <input type="checkbox" wire:model.live="kirShowDetails">
                            <span>Tampilkan Rincian QR Unit</span>
                        </label>
                        <label class="lk-rpt-check">
                            <input type="checkbox" wire:model.live="kirPrintAppendix">
                            <span>Lampiran QR saat Cetak</span>
                        </label>
                        @if ($canViewFinancials)
                            <label class="lk-rpt-check">
                                <input type="checkbox" wire:model.live="kirPrintPrices">
                                <span>Sertakan Nilai (Rp) saat Cetak KIR</span>
                            </label>
                        @endif
                    </div>
                    <div class="lk-rpt-filter-right">
                        @if ($urls['print_kir'])
                            <a href="{{ $urls['print_kir'] }}" target="_blank" rel="noopener" class="lk-rpt-btn lk-rpt-btn-primary">
                                Cetak / PDF KIR ({{ strtoupper($printPaper) }})
                            </a>
                        @endif
                        @if ($urls['excel_kir'])
                            <a href="{{ $urls['excel_kir'] }}" class="lk-rpt-btn lk-rpt-btn-secondary">
                                Export Excel KIR
                            </a>
                        @endif
                    </div>
                </div>

                <div class="lk-rpt-kpi-grid">
                    <div class="lk-rpt-kpi">
                        <div class="lk-rpt-kpi-label">Ruangan Terpilih</div>
                        <div class="lk-rpt-kpi-val">{{ $kir['location']['label'] }}</div>
                        <div class="lk-rpt-kpi-sub">{{ $kir['summary']['distinct_assets'] }} jenis barang satuan</div>
                    </div>
                    <div class="lk-rpt-kpi">
                        <div class="lk-rpt-kpi-label">Unit Satuan</div>
                        <div class="lk-rpt-kpi-val">{{ number_format($kir['summary']['total_units']) }} Unit</div>
                        <div class="lk-rpt-kpi-sub">Baik: {{ $kir['summary']['good_units'] }} · Rusak: {{ $kir['summary']['damaged_units'] + $kir['summary']['total_loss_units'] }} · Terpasang: {{ $kir['summary']['installed_units'] }}</div>
                    </div>
                    <div class="lk-rpt-kpi">
                        <div class="lk-rpt-kpi-label">Wadah Massal &amp; Kit</div>
                        <div class="lk-rpt-kpi-val">{{ $kir['summary']['bulk_containers'] }} Wadah · {{ $kir['summary']['kit_count'] }} Kit</div>
                        <div class="lk-rpt-kpi-sub">Total stok wadah: {{ number_format($kir['summary']['bulk_total_qty']) }} qty</div>
                    </div>
                    @if ($canViewFinancials)
                        <div class="lk-rpt-kpi lk-rpt-kpi-accent">
                            <div class="lk-rpt-kpi-label">Estimasi Nilai Ruangan</div>
                            <div class="lk-rpt-kpi-val">{{ InventoryReportService::formatRupiah($kir['summary']['total_value'] ?? 0) }}</div>
                            <div class="lk-rpt-kpi-sub">Berdasarkan harga unit satuan terdata</div>
                        </div>
                    @else
                        <div class="lk-rpt-kpi">
                            <div class="lk-rpt-kpi-label">Status Operasional</div>
                            <div class="lk-rpt-kpi-val">{{ number_format($kir['summary']['available_units']) }} Tersedia</div>
                            <div class="lk-rpt-kpi-sub">Dipinjam: {{ $kir['summary']['borrowed_units'] }} · Terpasang: {{ $kir['summary']['installed_units'] }}</div>
                        </div>
                    @endif
                </div>

                <div class="lk-rpt-card">
                    <div class="lk-rpt-card-head">
                        <div>
                            <h3 class="lk-rpt-card-title">Kartu Inventaris Ruangan (KIR) — {{ $kir['location']['label'] }}</h3>
                            <p class="lk-rpt-card-sub">Dikelompokkan per jenis barang sesuai standar KIR sekolah (B = Baik, RR = Rusak Ringan/Sedang, RB = Rusak Berat).</p>
                        </div>
                    </div>
                    <div class="lk-rpt-table-wrap">
                        <table class="lk-rpt-table">
                            <thead>
                                <tr>
                                    <th>No</th>
                                    <th>Kode Aset</th>
                                    <th>Nama Barang &amp; Spesifikasi</th>
                                    <th class="ctr">Kat</th>
                                    <th class="num">Jml</th>
                                    <th class="num">B</th>
                                    <th class="num">RR</th>
                                    <th class="num">RB</th>
                                    <th class="num">Terpasang</th>
                                    <th>Letak / Rak</th>
                                    @if ($canViewFinancials)
                                        <th class="num">Nilai (Rp)</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($kir['grouped_items'] as $idx => $item)
                                    <tr>
                                        <td>{{ $idx + 1 }}</td>
                                        <td><span class="lk-rpt-code">{{ $item['kode_aset'] }}</span></td>
                                        <td>
                                            <strong>{{ $item['nama_alat'] }}</strong>
                                            @if ($item['spesifikasi'] !== '-')
                                                <div class="lk-rpt-muted">{{ $item['spesifikasi'] }}</div>
                                            @endif
                                        </td>
                                        <td class="ctr"><span class="lk-rpt-badge is-neutral">{{ $item['category_code'] }}</span></td>
                                        <td class="num"><strong>{{ number_format($item['qty']) }}</strong></td>
                                        <td class="num lk-text-success">{{ $item['good_qty'] }}</td>
                                        <td class="num {{ $item['damaged_qty'] > 0 ? 'lk-text-danger' : '' }}">{{ $item['damaged_qty'] }}</td>
                                        <td class="num {{ $item['total_loss_qty'] > 0 ? 'lk-text-danger' : '' }}">{{ $item['total_loss_qty'] }}</td>
                                        <td class="num lk-text-info">{{ $item['installed_qty'] }}</td>
                                        <td>{{ $item['storage_spots'] }}</td>
                                        @if ($canViewFinancials)
                                            <td class="num"><strong>{{ ($item['total_value'] ?? 0) > 0 ? InventoryReportService::formatRupiah($item['total_value']) : '-' }}</strong></td>
                                        @endif
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="{{ $canViewFinancials ? 11 : 10 }}" class="ctr lk-rpt-empty">Belum ada unit satuan di ruangan ini.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                @if ($kirShowDetails && count($kir['unit_details']) > 0)
                    <div class="lk-rpt-card">
                        <div class="lk-rpt-card-head">
                            <div>
                                <h3 class="lk-rpt-card-title">Lampiran Rincian Kode QR Unit ({{ count($kir['unit_details']) }} Unit)</h3>
                                <p class="lk-rpt-card-sub">Termasuk komponen yang terpasang tetap di perangkat induk ruangan ini.</p>
                            </div>
                        </div>
                        <div class="lk-rpt-table-wrap">
                            <table class="lk-rpt-table">
                                <thead>
                                    <tr>
                                        <th>Kode QR</th>
                                        <th>S/N Pabrik</th>
                                        <th>Nama Alat</th>
                                        <th>Kondisi</th>
                                        <th>Status</th>
                                        <th>Rak / Induk Terpasang</th>
                                        @if ($canViewFinancials)
                                            <th class="num">Harga (Rp)</th>
                                        @endif
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($kir['unit_details'] as $unit)
                                        <tr>
                                            <td><span class="lk-rpt-code">{{ $unit['qr'] }}</span></td>
                                            <td>{{ $unit['serial_number_pabrik'] }}</td>
                                            <td><strong>{{ $unit['nama_alat'] }}</strong></td>
                                            <td>{{ $unit['kondisi_label'] }}</td>
                                            <td>{{ $unit['status_label'] }}</td>
                                            <td>
                                                {{ $unit['storage_spot'] }}
                                                @if ($unit['parent_label'])
                                                    <div class="lk-rpt-muted">Terpasang di: {{ $unit['parent_label'] }}</div>
                                                @endif
                                            </td>
                                            @if ($canViewFinancials)
                                                <td class="num">{{ isset($unit['purchase_price']) && $unit['purchase_price'] !== null ? InventoryReportService::formatRupiah((int) $unit['purchase_price']) : '-' }}</td>
                                            @endif
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

                @if (count($kir['bulk_stocks']) > 0 || count($kir['kits']) > 0)
                    <div class="lk-rpt-two-col">
                        <div class="lk-rpt-card">
                            <div class="lk-rpt-card-head">
                                <h3 class="lk-rpt-card-title">Wadah Pinjam Massal di {{ $kir['location']['label'] }}</h3>
                            </div>
                            <div class="lk-rpt-table-wrap">
                                <table class="lk-rpt-table">
                                    <thead>
                                        <tr>
                                            <th>QR Wadah</th>
                                            <th>Label</th>
                                            <th class="num">Total</th>
                                            <th class="num">Tersedia</th>
                                            <th class="num">Dipinjam</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse ($kir['bulk_stocks'] as $bulk)
                                            <tr>
                                                <td><span class="lk-rpt-code">{{ $bulk['container_qr'] }}</span></td>
                                                <td>
                                                    <strong>{{ $bulk['label'] }}</strong>
                                                    <div class="lk-rpt-muted">{{ $bulk['storage_spot'] }}</div>
                                                </td>
                                                <td class="num"><strong>{{ $bulk['total_qty'] }}</strong></td>
                                                <td class="num lk-text-success">{{ $bulk['available_qty'] }}</td>
                                                <td class="num">{{ $bulk['borrowed_qty'] }}</td>
                                            </tr>
                                        @empty
                                            <tr><td colspan="5" class="ctr lk-rpt-empty">Tidak ada wadah massal di ruangan ini.</td></tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div class="lk-rpt-card">
                            <div class="lk-rpt-card-head">
                                <h3 class="lk-rpt-card-title">Kit Custom 1× Scan di {{ $kir['location']['label'] }}</h3>
                            </div>
                            <div class="lk-rpt-table-wrap">
                                <table class="lk-rpt-table">
                                    <thead>
                                        <tr>
                                            <th>QR Kit</th>
                                            <th>Nama Kit</th>
                                            <th class="num">Isi</th>
                                            <th class="ctr">ACC</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse ($kir['kits'] as $kit)
                                            <tr>
                                                <td><span class="lk-rpt-code">{{ $kit['code'] }}</span></td>
                                                <td>
                                                    <strong>{{ $kit['name'] }}</strong>
                                                    <div class="lk-rpt-muted">{{ $kit['storage_spot'] }}</div>
                                                </td>
                                                <td class="num">{{ $kit['items_count'] }} item</td>
                                                <td class="ctr">{{ $kit['requires_approval'] ? 'Wajib' : 'Bebas' }}</td>
                                            </tr>
                                        @empty
                                            <tr><td colspan="4" class="ctr lk-rpt-empty">Tidak ada kit terdaftar di ruangan ini.</td></tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                @endif
            @endif
        @endif

        {{-- ============================================================= --}}
        {{-- TAB 4: REKAP OPERASIONAL PEMINJAMAN & SERVIS                  --}}
        {{-- ============================================================= --}}
        @if ($activeTab === InventoryReportService::TAB_OPERATIONS && $operations)
            @php
                $loanKpi = $operations['loan_kpi'];
                $dmgKpi = $operations['damage_kpi'];
            @endphp

            <div class="lk-rpt-filter-bar lk-rpt-filter-between">
                <div class="lk-rpt-filter-left">
                    <label class="lk-rpt-inline-label">
                        <span>Dari:</span>
                        <input type="date" wire:model.live="dateFrom" class="lk-rpt-input lk-rpt-input-sm">
                    </label>
                    <label class="lk-rpt-inline-label">
                        <span>Sampai:</span>
                        <input type="date" wire:model.live="dateTo" class="lk-rpt-input lk-rpt-input-sm">
                    </label>
                    <button type="button" wire:click="applyPeriodPreset('month')" class="lk-rpt-btn lk-rpt-btn-xs">Bulan Ini</button>
                    <button type="button" wire:click="applyPeriodPreset('semester')" class="lk-rpt-btn lk-rpt-btn-xs">6 Bulan</button>
                    <button type="button" wire:click="applyPeriodPreset('year')" class="lk-rpt-btn lk-rpt-btn-xs">Tahun Ini</button>
                    <button type="button" wire:click="applyPeriodPreset('all')" class="lk-rpt-btn lk-rpt-btn-xs">Semua</button>
                </div>

                <div class="lk-rpt-filter-right">
                    <a href="{{ $urls['print_operations'] }}" target="_blank" rel="noopener" class="lk-rpt-btn lk-rpt-btn-primary">
                        Cetak / PDF Operasional
                    </a>
                    <a href="{{ $urls['excel_operations'] }}" class="lk-rpt-btn lk-rpt-btn-secondary">
                        Export Excel Operasional
                    </a>
                </div>
            </div>

            <div class="lk-rpt-kpi-grid">
                <div class="lk-rpt-kpi">
                    <div class="lk-rpt-kpi-label">Total Transaksi Pinjam</div>
                    <div class="lk-rpt-kpi-val">{{ number_format($loanKpi['total_loans']) }}</div>
                    <div class="lk-rpt-kpi-sub">Harian: <strong>{{ $loanKpi['daily_loans'] }}</strong> · Berjangka: <strong>{{ $loanKpi['long_term_loans'] }}</strong></div>
                </div>
                <div class="lk-rpt-kpi">
                    <div class="lk-rpt-kpi-label">Status Peminjaman</div>
                    <div class="lk-rpt-kpi-val">{{ number_format($loanKpi['returned_loans']) }} Kembali</div>
                    <div class="lk-rpt-kpi-sub">Aktif: {{ $loanKpi['active_loans'] }} · Tunggu ACC/Verif: {{ $loanKpi['pending_approval'] + $loanKpi['pending_verification'] }} · Telat: {{ $loanKpi['overdue_loans'] }}</div>
                </div>
                <div class="lk-rpt-kpi">
                    <div class="lk-rpt-kpi-label">Tiket Kerusakan &amp; Servis</div>
                    <div class="lk-rpt-kpi-val">{{ number_format($dmgKpi['total_tickets']) }} Tiket</div>
                    <div class="lk-rpt-kpi-sub">Proses: {{ $dmgKpi['reported'] + $dmgKpi['in_service'] }} · Selesai: {{ $dmgKpi['resolved'] }} · Afkir: {{ $dmgKpi['retired'] }}</div>
                </div>
                @if ($canViewFinancials)
                    <div class="lk-rpt-kpi lk-rpt-kpi-accent">
                        <div class="lk-rpt-kpi-label">Total Biaya Servis Periode</div>
                        <div class="lk-rpt-kpi-val">{{ InventoryReportService::formatRupiah($dmgKpi['total_repair_cost'] ?? 0) }}</div>
                        <div class="lk-rpt-kpi-sub">Periode {{ $operations['period']['label'] }}</div>
                    </div>
                @else
                    <div class="lk-rpt-kpi">
                        <div class="lk-rpt-kpi-label">Mode Checkout</div>
                        <div class="lk-rpt-kpi-val">{{ number_format($loanKpi['self_checkout_loans']) }} Mandiri</div>
                        <div class="lk-rpt-kpi-sub">Input Loket Petugas: {{ number_format($loanKpi['officer_checkout_loans']) }}</div>
                    </div>
                @endif
            </div>

            <div class="lk-rpt-two-col">
                <div class="lk-rpt-card">
                    <div class="lk-rpt-card-head">
                        <h3 class="lk-rpt-card-title">Kelas / Grup Peminjam Teraktif</h3>
                    </div>
                    <div class="lk-rpt-table-wrap">
                        <table class="lk-rpt-table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Kelas / Grup</th>
                                    <th class="num">Total</th>
                                    <th class="num">Harian</th>
                                    <th class="num">Berjangka</th>
                                    <th class="num">Aktif</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($operations['top_groups'] as $idx => $grp)
                                    <tr>
                                        <td>{{ $idx + 1 }}</td>
                                        <td><strong>{{ $grp['group'] }}</strong></td>
                                        <td class="num"><strong>{{ number_format($grp['total_loans']) }}</strong></td>
                                        <td class="num">{{ number_format($grp['daily_loans']) }}</td>
                                        <td class="num">{{ number_format($grp['long_term_loans']) }}</td>
                                        <td class="num">{{ number_format($grp['active_loans']) }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="6" class="ctr lk-rpt-empty">Belum ada transaksi peminjaman pada periode ini.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="lk-rpt-card">
                    <div class="lk-rpt-card-head">
                        <h3 class="lk-rpt-card-title">Top 10 Alat Paling Sering Dipinjam</h3>
                    </div>
                    <div class="lk-rpt-table-wrap">
                        <table class="lk-rpt-table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Nama Alat</th>
                                    <th class="ctr">Tipe</th>
                                    <th class="num">Frek</th>
                                    <th class="num">Qty</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($operations['top_tools'] as $idx => $tool)
                                    <tr>
                                        <td>{{ $idx + 1 }}</td>
                                        <td>
                                            <strong>{{ $tool['nama_alat'] }}</strong>
                                            @if ($tool['kode_aset'] !== '-')
                                                <div class="lk-rpt-muted">{{ $tool['kode_aset'] }}</div>
                                            @endif
                                        </td>
                                        <td class="ctr"><span class="lk-rpt-badge is-neutral">{{ $tool['item_type'] }}</span></td>
                                        <td class="num">{{ number_format($tool['loan_count']) }}×</td>
                                        <td class="num"><strong>{{ number_format($tool['total_qty']) }}</strong></td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="ctr lk-rpt-empty">Belum ada data alat dipinjam pada periode ini.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="lk-rpt-card">
                <div class="lk-rpt-card-head">
                    <div>
                        <h3 class="lk-rpt-card-title">Daftar Tiket Kerusakan &amp; Riwayat Servis</h3>
                        <p class="lk-rpt-card-sub">Periode {{ $operations['period']['label'] }} (Ringan: {{ $dmgKpi['severity_low'] }} · Sedang: {{ $dmgKpi['severity_medium'] }} · Berat: {{ $dmgKpi['severity_high'] }}).</p>
                    </div>
                </div>
                <div class="lk-rpt-table-wrap">
                    <table class="lk-rpt-table">
                        <thead>
                            <tr>
                                <th>Kode Tiket</th>
                                <th>Tgl Lapor</th>
                                <th>Barang &amp; Keluhan</th>
                                <th class="ctr">Tingkat</th>
                                <th class="ctr">Status</th>
                                <th>Teknisi</th>
                                @if ($canViewFinancials)
                                    <th class="num">Biaya Servis (Rp)</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($operations['damage_tickets'] as $t)
                                <tr>
                                    <td><span class="lk-rpt-code">{{ $t['ticket_code'] }}</span></td>
                                    <td>{{ $t['reported_at'] }}</td>
                                    <td>
                                        <strong>{{ $t['target_label'] }}</strong>
                                        <div class="lk-rpt-muted">{{ $t['title'] }}</div>
                                    </td>
                                    <td class="ctr">{{ $t['severity_label'] }}</td>
                                    <td class="ctr">
                                        <span class="lk-rpt-badge {{ $t['status'] === 'selesai' ? 'is-success' : ($t['status'] === 'afkir' ? 'is-danger' : 'is-info') }}">
                                            {{ $t['status_label'] }}
                                        </span>
                                    </td>
                                    <td>{{ $t['assignee'] }}</td>
                                    @if ($canViewFinancials)
                                        <td class="num">
                                            {{ isset($t['repair_cost']) && $t['repair_cost'] !== null ? InventoryReportService::formatRupiah((int) $t['repair_cost']) : '-' }}
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="{{ $canViewFinancials ? 7 : 6 }}" class="ctr lk-rpt-empty">Tidak ada tiket kerusakan pada periode ini.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
