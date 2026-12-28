@php
    use App\Models\StockOpnameItem;
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Berita Acara Stock Opname — {{ $opname->code }} · TJKT</title>
    @include('reports.partials.print-styles', ['paper' => $paper, 'orientation' => $orientation])
</head>
<body>
    <form method="GET" action="{{ route('reports.stock-opname.print', ['stockOpname' => $opname->id]) }}" class="print-toolbar">
        <div class="print-toolbar-group">
            <a href="{{ url('/admin/stock-opname?session='.$opname->id) }}" class="pt-btn pt-btn-secondary">
                &larr; Kembali
            </a>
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
            <a href="{{ route('reports.stock-opname.export-excel', ['stockOpname' => $opname->id]) }}" class="pt-btn pt-btn-secondary">
                Export Excel (.xlsx)
            </a>
            <button type="button" onclick="window.print()" class="pt-btn pt-btn-primary">
                Cetak / Simpan PDF
            </button>
        </div>
    </form>

    <main class="sheet-container">
        @include('reports.partials.official-header', ['signatories' => $signatories])

        <div class="doc-title-block">
            <h1 class="doc-title">BERITA ACARA STOCK OPNAME INVENTARIS TJKT</h1>
            <p class="doc-subtitle">{{ $opname->code }} — {{ $opname->title }}</p>
        </div>

        <div class="meta-grid">
            <div class="meta-row"><strong>Kode Sesi:</strong> {{ $opname->code }}</div>
            <div class="meta-row"><strong>Tanggal Cetak:</strong> {{ $printedDate }}</div>
            <div class="meta-row"><strong>Cakupan Ruangan:</strong> {{ $opname->scopeLabel() }}</div>
            <div class="meta-row"><strong>Status Sesi:</strong> {{ $opname->statusLabel() }}</div>
            <div class="meta-row"><strong>Waktu Mulai:</strong> {{ $opname->started_at?->format('d/m/Y H:i') ?? '-' }} ({{ $opname->creator?->name ?? '-' }})</div>
            <div class="meta-row"><strong>Waktu Selesai:</strong> {{ $opname->completed_at ? $opname->completed_at->format('d/m/Y H:i').' ('.($opname->completer?->name ?? '-').')' : 'Belum diselesaikan' }}</div>
        </div>

        <div class="kpi-print-grid" style="grid-template-columns: repeat(5, minmax(0, 1fr));">
            <div class="kpi-print-box">
                <div class="kpi-print-label">Target Unit</div>
                <div class="kpi-print-val">{{ number_format($opname->total_expected) }}</div>
            </div>
            <div class="kpi-print-box">
                <div class="kpi-print-label">Sesuai</div>
                <div class="kpi-print-val">{{ number_format($opname->total_matched) }}</div>
            </div>
            <div class="kpi-print-box">
                <div class="kpi-print-label">Salah Ruangan</div>
                <div class="kpi-print-val">{{ number_format($opname->total_misplaced) }}</div>
            </div>
            <div class="kpi-print-box">
                <div class="kpi-print-label">Rusak</div>
                <div class="kpi-print-val">{{ number_format($opname->total_damaged) }}</div>
            </div>
            <div class="kpi-print-box">
                <div class="kpi-print-label">Belum Terscan</div>
                <div class="kpi-print-val">{{ number_format($opname->total_missing) }}</div>
            </div>
        </div>

        @if (filled($opname->notes))
            <p class="small-note" style="margin: 0 0 10px;"><strong>Catatan Pelaksanaan:</strong> {{ $opname->notes }}</p>
        @endif

        <h2 class="section-heading">A. Hasil Pemeriksaan Unit Serialized ({{ number_format($opname->items->count()) }} Baris)</h2>
        <table class="rpt-table">
            <thead>
                <tr>
                    <th style="width: 28px;">No</th>
                    <th style="width: 112px;">Kode QR</th>
                    <th>Nama Alat / Rak</th>
                    <th style="width: 96px;">Lokasi Sistem</th>
                    <th style="width: 82px;">Hasil</th>
                    <th style="width: 80px;">Kondisi Temuan</th>
                    <th style="width: 120px;">Catatan</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($opname->items as $idx => $item)
                    <tr>
                        <td class="ctr">{{ $idx + 1 }}</td>
                        <td class="mono">{{ $item->assetItem?->nomor_seri_atau_qr ?? '-' }}</td>
                        <td>
                            <strong>{{ $item->assetItem?->asset?->nama_alat ?? '-' }}</strong>
                            @if ($item->assetItem?->storage_spot)
                                <div class="small-note">Rak: {{ $item->assetItem->storage_spot }}</div>
                            @endif
                        </td>
                        <td>
                            {{ $item->expectedLocation?->label ?? '-' }}
                            @if ($item->scan_result === StockOpnameItem::RESULT_MISPLACED && $item->scannedLocation)
                                <div class="small-note">Ditemukan di: {{ $item->scannedLocation->label }}</div>
                            @endif
                        </td>
                        <td class="ctr"><strong>{{ $item->resultLabel() }}</strong></td>
                        <td class="ctr">{{ StockOpnameItem::conditionLabel($item->found_condition) }}</td>
                        <td class="small-note">{{ $item->note ?: '-' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="ctr small-note">Tidak ada data unit pada sesi Stock Opname ini.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        @if ($opname->bulkChecks->isNotEmpty())
            <h2 class="section-heading">B. Hasil Pengecekan Wadah Massal ({{ number_format($opname->bulkChecks->count()) }} Wadah)</h2>
            <table class="rpt-table">
                <thead>
                    <tr>
                        <th style="width: 28px;">No</th>
                        <th style="width: 115px;">QR Wadah</th>
                        <th>Label Wadah / Katalog</th>
                        <th style="width: 95px;">Ruangan</th>
                        <th style="width: 65px;">Stok Sistem</th>
                        <th style="width: 65px;">Stok Fisik</th>
                        <th style="width: 58px;">Selisih</th>
                        <th style="width: 110px;">Catatan</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($opname->bulkChecks as $idx => $chk)
                        <tr>
                            <td class="ctr">{{ $idx + 1 }}</td>
                            <td class="mono">{{ $chk->bulkStock?->container_qr ?? '-' }}</td>
                            <td>
                                <strong>{{ $chk->bulkStock?->label ?? '-' }}</strong>
                                <div class="small-note">{{ $chk->bulkStock?->asset?->nama_alat ?? '-' }}</div>
                            </td>
                            <td>{{ $chk->bulkStock?->location?->label ?? '-' }}</td>
                            <td class="num">{{ number_format($chk->system_total_qty) }}</td>
                            <td class="num">{{ $chk->physical_qty !== null ? number_format($chk->physical_qty) : '-' }}</td>
                            <td class="num">
                                @if ($chk->diff_qty === null)
                                    -
                                @else
                                    {{ $chk->diff_qty > 0 ? '+'.$chk->diff_qty : (string) $chk->diff_qty }}
                                @endif
                            </td>
                            <td class="small-note">{{ $chk->note ?: '-' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        @include('reports.partials.signatures-3party', ['signatories' => $signatories, 'printedDate' => $printedDate])
    </main>
</body>
</html>
