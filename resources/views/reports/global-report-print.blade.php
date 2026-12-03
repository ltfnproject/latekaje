@php
    use App\Services\InventoryReportService;
    $kpi = $overview['kpi'];
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Laporan Global Inventaris TJKT — {{ $signatories['report_school_name'] }}</title>
    @include('reports.partials.print-styles', ['paper' => $paper, 'orientation' => $orientation])
</head>
<body>
    <form method="GET" action="{{ route('reports.global.print') }}" class="print-toolbar">
        <div class="print-toolbar-group">
            <a href="{{ url('/admin/inventory-reports?tab=overview') }}" class="pt-btn pt-btn-secondary">
                &larr; Kembali
            </a>
            @if ($filters['entry_type'])
                <input type="hidden" name="entry_type" value="{{ $filters['entry_type'] }}">
            @endif
            @if ($filters['fiscal_year'])
                <input type="hidden" name="fiscal_year" value="{{ $filters['fiscal_year'] }}">
            @endif
            @if ($filters['source_type'])
                <input type="hidden" name="source_type" value="{{ $filters['source_type'] }}">
            @endif
            @if ($filters['date_from'])
                <input type="hidden" name="date_from" value="{{ $filters['date_from'] }}">
            @endif
            @if ($filters['date_to'])
                <input type="hidden" name="date_to" value="{{ $filters['date_to'] }}">
            @endif
            <label>
                Kertas:
                <select name="paper" onchange="this.form.submit()">
                    <option value="a4" @selected($paper === 'a4')>A4 (210×297mm)</option>
                    <option value="f4" @selected($paper === 'f4')>F4 / Folio (215×330mm)</option>
                </select>
            </label>
            <label>
                Orientasi:
                <select name="orientation" onchange="this.form.submit()">
                    <option value="portrait" @selected($orientation === 'portrait')>Portrait</option>
                    <option value="landscape" @selected($orientation === 'landscape')>Landscape</option>
                </select>
            </label>
        </div>
        <div class="print-toolbar-group">
            <button type="button" onclick="window.print()" class="pt-btn pt-btn-primary">
                Cetak / Simpan PDF
            </button>
        </div>
    </form>

    <main class="sheet-container">
        @include('reports.partials.official-header', ['signatories' => $signatories])

        <div class="doc-title-block">
            <h1 class="doc-title">LAPORAN GLOBAL INVENTARIS &amp; REKAP NILAI ASET TJKT</h1>
            <p class="doc-subtitle">Per Tanggal {{ $printedDate }} · Periode Operasional: {{ $operations['period']['label'] }}</p>
        </div>

        <div class="kpi-print-grid">
            <div class="kpi-print-box">
                <div class="kpi-print-label">Unit Aktif (Non-Afkir)</div>
                <div class="kpi-print-val">{{ number_format($kpi['active_units']) }} unit</div>
                <div class="kpi-print-sub">Baik: {{ $kpi['good_active_units'] }} · Rusak: {{ $kpi['damaged_active_units'] + $kpi['total_loss_active_units'] }}</div>
            </div>
            <div class="kpi-print-box">
                <div class="kpi-print-label">Terpasang &amp; Afkir</div>
                <div class="kpi-print-val">{{ number_format($kpi['installed_units']) }} / {{ number_format($kpi['retired_units']) }}</div>
                <div class="kpi-print-sub">Terpasang tetap / Hapus buku</div>
            </div>
            <div class="kpi-print-box">
                <div class="kpi-print-label">Estimasi Nilai Aset Aktif</div>
                <div class="kpi-print-val">{{ InventoryReportService::formatRupiah($kpi['active_asset_value'] ?? 0) }}</div>
                <div class="kpi-print-sub">{{ $kpi['priced_active_units'] }} unit terisi harga</div>
            </div>
            <div class="kpi-print-box">
                <div class="kpi-print-label">Total Belanja Barang Masuk</div>
                <div class="kpi-print-val">{{ InventoryReportService::formatRupiah($kpi['total_procurement_value'] ?? 0) }}</div>
                <div class="kpi-print-sub">Aset + BHP · {{ $kpi['bulk_containers'] }} wadah massal</div>
            </div>
        </div>

        <h2 class="section-heading">1. Rekap Inventaris per Kategori TJKT</h2>
        <table class="rpt-table">
            <thead>
                <tr>
                    <th style="width: 54px;">Kode</th>
                    <th>Kategori Aset</th>
                    <th style="width: 52px;">Katalog</th>
                    <th style="width: 54px;">Total</th>
                    <th style="width: 48px;">Baik</th>
                    <th style="width: 48px;">Rusak</th>
                    <th style="width: 62px;">Terpasang</th>
                    <th style="width: 48px;">Afkir</th>
                    <th style="width: 56px;">Massal</th>
                    <th style="width: 118px;">Nilai Aset Aktif (Rp)</th>
                </tr>
            </thead>
            <tbody>
                @php
                    $sumCat = ['catalog' => 0, 'total' => 0, 'good' => 0, 'dmg' => 0, 'inst' => 0, 'ret' => 0, 'bulk' => 0, 'val' => 0];
                @endphp
                @foreach ($overview['categories'] as $cat)
                    @php
                        $sumCat['catalog'] += $cat['catalog_count'];
                        $sumCat['total'] += $cat['total_units'];
                        $sumCat['good'] += $cat['good_units'];
                        $sumCat['dmg'] += $cat['damaged_units'];
                        $sumCat['inst'] += $cat['installed_units'];
                        $sumCat['ret'] += $cat['retired_units'];
                        $sumCat['bulk'] += $cat['bulk_qty'];
                        $sumCat['val'] += (int) ($cat['active_value'] ?? 0);
                    @endphp
                    <tr>
                        <td class="ctr mono"><strong>{{ $cat['code'] }}</strong></td>
                        <td>{{ $cat['name'] }}</td>
                        <td class="num">{{ number_format($cat['catalog_count']) }}</td>
                        <td class="num"><strong>{{ number_format($cat['total_units']) }}</strong></td>
                        <td class="num">{{ number_format($cat['good_units']) }}</td>
                        <td class="num">{{ number_format($cat['damaged_units']) }}</td>
                        <td class="num">{{ number_format($cat['installed_units']) }}</td>
                        <td class="num">{{ number_format($cat['retired_units']) }}</td>
                        <td class="num">{{ number_format($cat['bulk_qty']) }}</td>
                        <td class="num">{{ InventoryReportService::formatRupiah($cat['active_value'] ?? 0) }}</td>
                    </tr>
                @endforeach
                <tr class="total-row">
                    <td colspan="2" class="num">TOTAL SELURUH KATEGORI</td>
                    <td class="num">{{ number_format($sumCat['catalog']) }}</td>
                    <td class="num">{{ number_format($sumCat['total']) }}</td>
                    <td class="num">{{ number_format($sumCat['good']) }}</td>
                    <td class="num">{{ number_format($sumCat['dmg']) }}</td>
                    <td class="num">{{ number_format($sumCat['inst']) }}</td>
                    <td class="num">{{ number_format($sumCat['ret']) }}</td>
                    <td class="num">{{ number_format($sumCat['bulk']) }}</td>
                    <td class="num">{{ InventoryReportService::formatRupiah($sumCat['val']) }}</td>
                </tr>
            </tbody>
        </table>

        <h2 class="section-heading">2. Rekap Sumber Anggaran &amp; Pengadaan</h2>
        <table class="rpt-table">
            <thead>
                <tr>
                    <th style="width: 28px;">No</th>
                    <th>Sumber Anggaran</th>
                    <th style="width: 120px;">Jenis Sumber</th>
                    <th style="width: 52px;">Tahun</th>
                    <th style="width: 52px;">Batch</th>
                    <th style="width: 62px;">Qty Aset</th>
                    <th style="width: 58px;">Qty BHP</th>
                    <th style="width: 122px;">Total Nilai (Rp)</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($funding['sources'] as $idx => $src)
                    <tr>
                        <td class="ctr">{{ $idx + 1 }}</td>
                        <td><strong>{{ $src['name'] }}</strong></td>
                        <td class="small-note">{{ $src['source_type_label'] }}</td>
                        <td class="ctr">{{ $src['fiscal_year'] ?? '-' }}</td>
                        <td class="num">{{ number_format($src['batch_count']) }}</td>
                        <td class="num">{{ number_format($src['asset_units']) }}</td>
                        <td class="num">{{ number_format($src['consumable_qty']) }}</td>
                        <td class="num">{{ InventoryReportService::formatRupiah($src['total_value']) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="ctr small-note">Belum ada batch barang masuk untuk filter ini.</td>
                    </tr>
                @endforelse
                @if (count($funding['sources']) > 0)
                    <tr class="total-row">
                        <td colspan="4" class="num">TOTAL PENGADAAN</td>
                        <td class="num">{{ number_format($funding['kpi']['batch_count']) }}</td>
                        <td class="num">{{ number_format($funding['kpi']['asset_units']) }}</td>
                        <td class="num">{{ number_format($funding['kpi']['consumable_qty']) }}</td>
                        <td class="num">{{ InventoryReportService::formatRupiah($funding['kpi']['total_value']) }}</td>
                    </tr>
                @endif
            </tbody>
        </table>

        <h2 class="section-heading">3. Sebaran Aset per Ruangan / Lokasi</h2>
        <table class="rpt-table">
            <thead>
                <tr>
                    <th>Ruangan / Lokasi</th>
                    <th style="width: 64px;">Unit Aktif</th>
                    <th style="width: 52px;">Baik</th>
                    <th style="width: 52px;">Rusak</th>
                    <th style="width: 64px;">Terpasang</th>
                    <th style="width: 62px;">Dipinjam</th>
                    <th style="width: 70px;">Massal (Qty)</th>
                    <th style="width: 44px;">Kit</th>
                    <th style="width: 118px;">Nilai Aktif (Rp)</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($overview['locations'] as $loc)
                    <tr>
                        <td><strong>{{ $loc['label'] }}</strong></td>
                        <td class="num">{{ number_format($loc['active_units']) }}</td>
                        <td class="num">{{ number_format($loc['good_units']) }}</td>
                        <td class="num">{{ number_format($loc['damaged_units']) }}</td>
                        <td class="num">{{ number_format($loc['installed_units']) }}</td>
                        <td class="num">{{ number_format($loc['borrowed_units']) }}</td>
                        <td class="num">{{ number_format($loc['bulk_total_qty']) }}</td>
                        <td class="num">{{ number_format($loc['kit_count']) }}</td>
                        <td class="num">{{ InventoryReportService::formatRupiah($loc['active_value'] ?? 0) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <h2 class="section-heading">4. Ringkasan Operasional Peminjaman &amp; Servis ({{ $operations['period']['label'] }})</h2>
        <table class="rpt-table">
            <thead>
                <tr>
                    <th>Total Pinjam</th>
                    <th>Harian</th>
                    <th>Berjangka</th>
                    <th>Kembali</th>
                    <th>Masih Aktif</th>
                    <th>Tiket Kerusakan</th>
                    <th>Selesai Servis</th>
                    <th>Afkir</th>
                    <th>Total Biaya Servis (Rp)</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td class="num"><strong>{{ number_format($operations['loan_kpi']['total_loans']) }}</strong></td>
                    <td class="num">{{ number_format($operations['loan_kpi']['daily_loans']) }}</td>
                    <td class="num">{{ number_format($operations['loan_kpi']['long_term_loans']) }}</td>
                    <td class="num">{{ number_format($operations['loan_kpi']['returned_loans']) }}</td>
                    <td class="num">{{ number_format($operations['loan_kpi']['active_loans']) }}</td>
                    <td class="num">{{ number_format($operations['damage_kpi']['total_tickets']) }}</td>
                    <td class="num">{{ number_format($operations['damage_kpi']['resolved']) }}</td>
                    <td class="num">{{ number_format($operations['damage_kpi']['retired']) }}</td>
                    <td class="num"><strong>{{ InventoryReportService::formatRupiah($operations['damage_kpi']['total_repair_cost'] ?? 0) }}</strong></td>
                </tr>
            </tbody>
        </table>

        @include('reports.partials.signatures-3party', ['signatories' => $signatories, 'printedDate' => $printedDate])
    </main>
</body>
</html>
