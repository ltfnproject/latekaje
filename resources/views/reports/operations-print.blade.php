@php
    use App\Services\InventoryReportService;
    $loanKpi = $operations['loan_kpi'];
    $dmgKpi = $operations['damage_kpi'];
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rekap Operasional Peminjaman &amp; Servis TJKT</title>
    @include('reports.partials.print-styles', ['paper' => $paper, 'orientation' => $orientation])
</head>
<body>
    <form method="GET" action="{{ route('reports.operations.print') }}" class="print-toolbar">
        <div class="print-toolbar-group">
            <a href="{{ url('/admin/inventory-reports?tab=operations') }}" class="pt-btn pt-btn-secondary">
                &larr; Kembali
            </a>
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
            <h1 class="doc-title">REKAP OPERASIONAL PEMINJAMAN &amp; KERUSAKAN ALAT TJKT</h1>
            <p class="doc-subtitle">Periode: {{ $operations['period']['label'] }} · Dicetak: {{ $printedDate }}</p>
        </div>

        <div class="kpi-print-grid">
            <div class="kpi-print-box">
                <div class="kpi-print-label">Total Transaksi Pinjam</div>
                <div class="kpi-print-val">{{ number_format($loanKpi['total_loans']) }}</div>
                <div class="kpi-print-sub">Harian: {{ $loanKpi['daily_loans'] }} · Berjangka: {{ $loanKpi['long_term_loans'] }}</div>
            </div>
            <div class="kpi-print-box">
                <div class="kpi-print-label">Status Peminjaman</div>
                <div class="kpi-print-val">{{ number_format($loanKpi['returned_loans']) }} Kembali</div>
                <div class="kpi-print-sub">Aktif: {{ $loanKpi['active_loans'] }} · Jatuh Tempo: {{ $loanKpi['overdue_loans'] }}</div>
            </div>
            <div class="kpi-print-box">
                <div class="kpi-print-label">Tiket Kerusakan / Servis</div>
                <div class="kpi-print-val">{{ number_format($dmgKpi['total_tickets']) }} Tiket</div>
                <div class="kpi-print-sub">Selesai: {{ $dmgKpi['resolved'] }} · Proses: {{ $dmgKpi['reported'] + $dmgKpi['in_service'] }} · Afkir: {{ $dmgKpi['retired'] }}</div>
            </div>
            @if ($includeFinancials)
                <div class="kpi-print-box">
                    <div class="kpi-print-label">Total Biaya Servis</div>
                    <div class="kpi-print-val">{{ InventoryReportService::formatRupiah($dmgKpi['total_repair_cost'] ?? 0) }}</div>
                    <div class="kpi-print-sub">Periode {{ $operations['period']['label'] }}</div>
                </div>
            @else
                <div class="kpi-print-box">
                    <div class="kpi-print-label">Mode Checkout</div>
                    <div class="kpi-print-val">{{ number_format($loanKpi['self_checkout_loans']) }} Mandiri</div>
                    <div class="kpi-print-sub">Loket Petugas: {{ number_format($loanKpi['officer_checkout_loans']) }}</div>
                </div>
            @endif
        </div>

        <h2 class="section-heading">1. Kelas / Grup Peminjam Teraktif</h2>
        <table class="rpt-table">
            <thead>
                <tr>
                    <th style="width: 34px;">No</th>
                    <th>Kelas / Grup</th>
                    <th style="width: 78px;">Total Pinjam</th>
                    <th style="width: 70px;">Harian</th>
                    <th style="width: 78px;">Berjangka</th>
                    <th style="width: 78px;">Masih Aktif</th>
                    <th style="width: 78px;">Kembali</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($operations['top_groups'] as $idx => $grp)
                    <tr>
                        <td class="ctr">{{ $idx + 1 }}</td>
                        <td><strong>{{ $grp['group'] }}</strong></td>
                        <td class="num"><strong>{{ number_format($grp['total_loans']) }}</strong></td>
                        <td class="num">{{ number_format($grp['daily_loans']) }}</td>
                        <td class="num">{{ number_format($grp['long_term_loans']) }}</td>
                        <td class="num">{{ number_format($grp['active_loans']) }}</td>
                        <td class="num">{{ number_format($grp['returned_loans']) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="ctr small-note">Belum ada transaksi peminjaman pada periode ini.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        <h2 class="section-heading">2. Top 10 Alat Paling Sering Dipinjam</h2>
        <table class="rpt-table">
            <thead>
                <tr>
                    <th style="width: 34px;">No</th>
                    <th style="width: 105px;">Kode Aset</th>
                    <th>Nama Alat</th>
                    <th style="width: 74px;">Tipe</th>
                    <th style="width: 84px;">Frekuensi</th>
                    <th style="width: 84px;">Total Qty</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($operations['top_tools'] as $idx => $tool)
                    <tr>
                        <td class="ctr">{{ $idx + 1 }}</td>
                        <td class="mono">{{ $tool['kode_aset'] }}</td>
                        <td><strong>{{ $tool['nama_alat'] }}</strong></td>
                        <td class="ctr">{{ $tool['item_type'] }}</td>
                        <td class="num">{{ number_format($tool['loan_count']) }}×</td>
                        <td class="num"><strong>{{ number_format($tool['total_qty']) }}</strong></td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="ctr small-note">Belum ada data alat dipinjam pada periode ini.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        <h2 class="section-heading">3. Daftar Tiket Kerusakan &amp; Riwayat Servis</h2>
        <table class="rpt-table">
            <thead>
                <tr>
                    <th style="width: 96px;">Kode Tiket</th>
                    <th style="width: 68px;">Tgl Lapor</th>
                    <th>Barang / Unit &amp; Keluhan</th>
                    <th style="width: 66px;">Tingkat</th>
                    <th style="width: 98px;">Status</th>
                    @if ($includeFinancials)
                        <th style="width: 105px;">Biaya Servis (Rp)</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse ($operations['damage_tickets'] as $t)
                    <tr>
                        <td class="mono">{{ $t['ticket_code'] }}</td>
                        <td class="ctr">{{ $t['reported_at'] }}</td>
                        <td>
                            <strong>{{ $t['target_label'] }}</strong>
                            <div class="small-note">{{ $t['title'] }}</div>
                        </td>
                        <td class="ctr">{{ $t['severity_label'] }}</td>
                        <td class="ctr">{{ $t['status_label'] }}</td>
                        @if ($includeFinancials)
                            <td class="num">{{ isset($t['repair_cost']) && $t['repair_cost'] !== null ? InventoryReportService::formatRupiah((int) $t['repair_cost']) : '-' }}</td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $includeFinancials ? 6 : 5 }}" class="ctr small-note">Tidak ada tiket kerusakan pada periode ini.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        @include('reports.partials.signatures-3party', ['signatories' => $signatories, 'printedDate' => $printedDate])
    </main>
</body>
</html>
