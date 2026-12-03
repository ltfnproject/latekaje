@php
    use App\Services\InventoryReportService;
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>KIR Ruangan — {{ $kir['location']['label'] }} · TJKT</title>
    @include('reports.partials.print-styles', ['paper' => $paper, 'orientation' => $orientation])
</head>
<body>
    <form method="GET" action="{{ route('reports.kir.print') }}" class="print-toolbar">
        <div class="print-toolbar-group">
            <a href="{{ url('/admin/inventory-reports?tab=kir&location_id='.$kir['location']['id']) }}" class="pt-btn pt-btn-secondary">
                &larr; Kembali
            </a>
            <label>
                Ruangan:
                <select name="location_id" onchange="this.form.submit()">
                    @foreach ($locations as $loc)
                        <option value="{{ $loc->id }}" @selected($loc->id === $kir['location']['id'])>{{ $loc->label }}</option>
                    @endforeach
                </select>
            </label>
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
                    <option value="landscape" @selected($orientation === 'landscape')>Landscape</option>
                    <option value="portrait" @selected($orientation === 'portrait')>Portrait</option>
                </select>
            </label>
            <label>
                <input type="checkbox" name="show_appendix" value="1" @checked($showAppendix) onchange="this.form.submit()">
                Lampiran QR Unit
            </label>
            <label>
                <input type="checkbox" name="include_retired" value="1" @checked($includeRetired) onchange="this.form.submit()">
                Sertakan Afkir
            </label>
            @if ($canViewFinancials)
                <label>
                    <input type="checkbox" name="show_prices" value="1" @checked($showPrices) onchange="this.form.submit()">
                    Tampilkan Nilai (Rp)
                </label>
            @endif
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
            <h1 class="doc-title">KARTU INVENTARIS RUANGAN (KIR)</h1>
            <p class="doc-subtitle">Daftar Aset &amp; Perlengkapan Inventaris Kompetensi Keahlian TJKT</p>
        </div>

        <div class="meta-grid">
            <div class="meta-row"><strong>Nama Ruangan:</strong> {{ $kir['location']['label'] }}</div>
            <div class="meta-row"><strong>Tanggal Cetak:</strong> {{ $printedDate }}</div>
            <div class="meta-row">
                <strong>Ringkasan Unit Satuan:</strong>
                {{ number_format($kir['summary']['total_units']) }} unit
                (Baik: {{ $kir['summary']['good_units'] }} · Rusak: {{ $kir['summary']['damaged_units'] + $kir['summary']['total_loss_units'] }} · Terpasang: {{ $kir['summary']['installed_units'] }})
            </div>
            <div class="meta-row">
                <strong>Wadah Massal &amp; Kit:</strong>
                {{ $kir['summary']['bulk_containers'] }} wadah ({{ number_format($kir['summary']['bulk_total_qty']) }} qty) · {{ $kir['summary']['kit_count'] }} Kit
                @if ($showPrices)
                    · <strong>Nilai:</strong> {{ InventoryReportService::formatRupiah($kir['summary']['total_value'] ?? 0) }}
                @endif
            </div>
        </div>

        <h2 class="section-heading">A. Daftar Aset Inventaris Satuan (Rekap per Jenis Barang)</h2>
        <table class="rpt-table">
            <thead>
                <tr>
                    <th rowspan="2" style="width: 30px;">No</th>
                    <th rowspan="2" style="width: 96px;">Kode Aset</th>
                    <th rowspan="2">Nama Barang / Spesifikasi</th>
                    <th rowspan="2" style="width: 68px;">Kategori</th>
                    <th rowspan="2" style="width: 95px;">Tahun / Sumber</th>
                    <th rowspan="2" style="width: 46px;">Jml</th>
                    <th colspan="3">Keadaan Barang</th>
                    <th rowspan="2" style="width: 58px;">Terpasang</th>
                    <th rowspan="2" style="width: 95px;">Letak / Rak</th>
                    @if ($showPrices)
                        <th rowspan="2" style="width: 105px;">Estimasi Nilai (Rp)</th>
                    @endif
                </tr>
                <tr>
                    <th style="width: 36px;">B</th>
                    <th style="width: 36px;">RR</th>
                    <th style="width: 36px;">RB</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($kir['grouped_items'] as $idx => $item)
                    <tr>
                        <td class="ctr">{{ $idx + 1 }}</td>
                        <td class="mono">{{ $item['kode_aset'] }}</td>
                        <td>
                            <strong>{{ $item['nama_alat'] }}</strong>
                            @if ($item['spesifikasi'] !== '-')
                                <div class="small-note">{{ $item['spesifikasi'] }}</div>
                            @endif
                        </td>
                        <td class="ctr">{{ $item['category_code'] }}</td>
                        <td class="small-note">
                            {{ $item['years_label'] !== '-' ? $item['years_label'] : '' }}
                            @if ($item['sources_label'] !== '-')
                                <div>{{ $item['sources_label'] }}</div>
                            @elseif ($item['years_label'] === '-')
                                -
                            @endif
                        </td>
                        <td class="num"><strong>{{ number_format($item['qty']) }}</strong></td>
                        <td class="num">{{ $item['good_qty'] }}</td>
                        <td class="num">{{ $item['damaged_qty'] }}</td>
                        <td class="num">{{ $item['total_loss_qty'] }}</td>
                        <td class="num">{{ $item['installed_qty'] }}</td>
                        <td class="small-note">{{ $item['storage_spots'] }}</td>
                        @if ($showPrices)
                            <td class="num">{{ ($item['total_value'] ?? 0) > 0 ? InventoryReportService::formatRupiah($item['total_value']) : '-' }}</td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $showPrices ? 12 : 11 }}" class="ctr small-note">Belum ada unit satuan tercatat di ruangan ini.</td>
                    </tr>
                @endforelse
                @if (count($kir['grouped_items']) > 0)
                    <tr class="total-row">
                        <td colspan="5" class="num">JUMLAH TOTAL ({{ count($kir['grouped_items']) }} Jenis Barang)</td>
                        <td class="num">{{ number_format($kir['summary']['total_units']) }}</td>
                        <td class="num">{{ number_format($kir['summary']['good_units']) }}</td>
                        <td class="num">{{ number_format($kir['summary']['damaged_units']) }}</td>
                        <td class="num">{{ number_format($kir['summary']['total_loss_units']) }}</td>
                        <td class="num">{{ number_format($kir['summary']['installed_units']) }}</td>
                        <td></td>
                        @if ($showPrices)
                            <td class="num">{{ InventoryReportService::formatRupiah($kir['summary']['total_value'] ?? 0) }}</td>
                        @endif
                    </tr>
                @endif
            </tbody>
        </table>
        <div class="small-note">Keterangan Keadaan: <strong>B</strong> = Baik · <strong>RR</strong> = Rusak Ringan/Sedang · <strong>RB</strong> = Rusak Berat/Total.</div>

        @if (count($kir['bulk_stocks']) > 0)
            <h2 class="section-heading">B. Wadah Pinjam Massal (Kabel / Aksesori)</h2>
            <table class="rpt-table">
                <thead>
                    <tr>
                        <th style="width: 30px;">No</th>
                        <th style="width: 115px;">QR Wadah</th>
                        <th>Nama Wadah / Katalog</th>
                        <th style="width: 110px;">Letak / Rak</th>
                        <th style="width: 64px;">Total Qty</th>
                        <th style="width: 64px;">Tersedia</th>
                        <th style="width: 64px;">Dipinjam</th>
                        <th style="width: 64px;">Rusak</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($kir['bulk_stocks'] as $idx => $bulk)
                        <tr>
                            <td class="ctr">{{ $idx + 1 }}</td>
                            <td class="mono">{{ $bulk['container_qr'] }}</td>
                            <td>
                                <strong>{{ $bulk['label'] }}</strong>
                                <div class="small-note">{{ $bulk['asset_name'] }}</div>
                            </td>
                            <td>{{ $bulk['storage_spot'] }}</td>
                            <td class="num"><strong>{{ number_format($bulk['total_qty']) }}</strong></td>
                            <td class="num">{{ number_format($bulk['available_qty']) }}</td>
                            <td class="num">{{ number_format($bulk['borrowed_qty']) }}</td>
                            <td class="num">{{ number_format($bulk['damaged_qty']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        @if (count($kir['kits']) > 0)
            <h2 class="section-heading">C. Kit Custom 1× Scan di Ruangan Ini</h2>
            <table class="rpt-table">
                <thead>
                    <tr>
                        <th style="width: 30px;">No</th>
                        <th style="width: 120px;">Kode QR Kit</th>
                        <th>Nama Kit</th>
                        <th style="width: 120px;">Letak / Rak</th>
                        <th style="width: 80px;">Jumlah Isi</th>
                        <th style="width: 80px;">Wajib ACC</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($kir['kits'] as $idx => $kit)
                        <tr>
                            <td class="ctr">{{ $idx + 1 }}</td>
                            <td class="mono">{{ $kit['code'] }}</td>
                            <td><strong>{{ $kit['name'] }}</strong></td>
                            <td>{{ $kit['storage_spot'] }}</td>
                            <td class="num">{{ $kit['items_count'] }} item</td>
                            <td class="ctr">{{ $kit['requires_approval'] ? 'Ya' : 'Tidak' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        @include('reports.partials.signatures-3party', ['signatories' => $signatories, 'printedDate' => $printedDate])

        @if ($showAppendix && count($kir['unit_details']) > 0)
            <div class="page-break"></div>
            @include('reports.partials.official-header', ['signatories' => $signatories])
            <div class="doc-title-block">
                <h2 class="doc-title">LAMPIRAN RINCIAN KODE QR UNIT — {{ $kir['location']['label'] }}</h2>
                <p class="doc-subtitle">Total {{ number_format(count($kir['unit_details'])) }} unit fisik per {{ $printedDate }}</p>
            </div>
            <table class="rpt-table">
                <thead>
                    <tr>
                        <th style="width: 28px;">No</th>
                        <th style="width: 112px;">Kode QR</th>
                        <th style="width: 105px;">S/N Pabrik</th>
                        <th>Nama Alat</th>
                        <th style="width: 72px;">Kondisi</th>
                        <th style="width: 78px;">Status</th>
                        <th style="width: 115px;">Rak / Terpasang di</th>
                        @if ($showPrices)
                            <th style="width: 98px;">Harga (Rp)</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($kir['unit_details'] as $idx => $unit)
                        <tr>
                            <td class="ctr">{{ $idx + 1 }}</td>
                            <td class="mono">{{ $unit['qr'] }}</td>
                            <td class="mono">{{ $unit['serial_number_pabrik'] }}</td>
                            <td>{{ $unit['nama_alat'] }}</td>
                            <td class="ctr">{{ $unit['kondisi_label'] }}</td>
                            <td class="ctr">{{ $unit['status_label'] }}</td>
                            <td class="small-note">
                                {{ $unit['storage_spot'] }}
                                @if ($unit['parent_label'])
                                    <div>Induk: {{ $unit['parent_label'] }}</div>
                                @endif
                            </td>
                            @if ($showPrices)
                                <td class="num">{{ isset($unit['purchase_price']) && $unit['purchase_price'] !== null ? InventoryReportService::formatRupiah((int) $unit['purchase_price']) : '-' }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </main>
</body>
</html>
