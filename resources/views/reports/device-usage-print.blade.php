@php
    $filters = $report['filters'];
    $kpi = $report['kpi'];
    $excelQuery = array_filter([
        'date_from' => $filters['date_from'],
        'date_to' => $filters['date_to'],
        'location_id' => $filters['location_id'],
        'device_client_id' => $filters['device_client_id'],
        'borrower_group' => $filters['borrower_group'],
        'search' => $filters['search'],
    ], fn ($v): bool => $v !== null && $v !== '');
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Laporan Pemakaian PC &amp; Laptop Lab TJKT</title>
    @include('reports.partials.print-styles', ['paper' => $paper, 'orientation' => $orientation])
    <style>
        .kpi-print-grid-5 {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 8px;
            margin-bottom: 12px;
        }
    </style>
</head>
<body>
    <form method="GET" action="{{ route('reports.device-usage.print') }}" class="print-toolbar">
        <div class="print-toolbar-group">
            <a href="{{ url('/admin/device-monitor?tab=sessions') }}" class="pt-btn pt-btn-secondary">
                &larr; Kembali
            </a>
            @if ($filters['date_from'])
                <input type="hidden" name="date_from" value="{{ $filters['date_from'] }}">
            @endif
            @if ($filters['date_to'])
                <input type="hidden" name="date_to" value="{{ $filters['date_to'] }}">
            @endif
            @if ($filters['location_id'])
                <input type="hidden" name="location_id" value="{{ $filters['location_id'] }}">
            @endif
            @if ($filters['device_client_id'])
                <input type="hidden" name="device_client_id" value="{{ $filters['device_client_id'] }}">
            @endif
            @if ($filters['borrower_group'])
                <input type="hidden" name="borrower_group" value="{{ $filters['borrower_group'] }}">
            @endif
            @if ($filters['search'])
                <input type="hidden" name="search" value="{{ $filters['search'] }}">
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
            <a href="{{ route('reports.device-usage.export-excel', $excelQuery) }}" class="pt-btn pt-btn-secondary">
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
            <h1 class="doc-title">LAPORAN PEMAKAIAN PC &amp; LAPTOP INVENTARIS TJKT</h1>
            <p class="doc-subtitle">Periode: {{ $filters['period_label'] }} · Dicetak: {{ $printedDate }}</p>
        </div>

        <div class="meta-grid">
            <div class="meta-row"><strong>Ruangan:</strong> {{ $filters['location_label'] }}</div>
            <div class="meta-row"><strong>Perangkat:</strong> {{ $filters['device_label'] }}</div>
            <div class="meta-row"><strong>Kelas / Grup:</strong> {{ $filters['borrower_group'] ?: 'Semua Grup' }}</div>
            <div class="meta-row"><strong>Filter Pencarian:</strong> {{ $filters['search'] ?: '-' }}</div>
        </div>

        <div class="kpi-print-grid-5">
            <div class="kpi-print-box">
                <div class="kpi-print-label">Total Sesi</div>
                <div class="kpi-print-val">{{ number_format($kpi['total_sessions']) }}</div>
                <div class="kpi-print-sub">{{ number_format($kpi['active_devices_count']) }} perangkat</div>
            </div>
            <div class="kpi-print-box">
                <div class="kpi-print-label">Total Jam Pakai</div>
                <div class="kpi-print-val">{{ number_format($kpi['total_hours'], 2, ',', '.') }} jam</div>
                <div class="kpi-print-sub">{{ $kpi['total_duration_label'] }}</div>
            </div>
            <div class="kpi-print-box">
                <div class="kpi-print-label">Pengguna Unik</div>
                <div class="kpi-print-val">{{ number_format($kpi['unique_users']) }}</div>
                <div class="kpi-print-sub">Siswa / Guru / Teknisi</div>
            </div>
            <div class="kpi-print-box">
                <div class="kpi-print-label">Logout Paksa</div>
                <div class="kpi-print-val">{{ number_format($kpi['force_logout_count']) }}</div>
                <div class="kpi-print-sub">Sesi force_logout</div>
            </div>
            <div class="kpi-print-box">
                <div class="kpi-print-label">Anti-Tamper</div>
                <div class="kpi-print-val">{{ number_format($kpi['tamper_count']) }}</div>
                <div class="kpi-print-sub">Kejadian terdeteksi</div>
            </div>
        </div>

        <h2 class="section-heading">1. Rekap Pemakaian per Ruangan</h2>
        <table class="rpt-table">
            <thead>
                <tr>
                    <th style="width: 32px;">No</th>
                    <th>Ruangan</th>
                    <th style="width: 68px;">Perangkat</th>
                    <th style="width: 66px;">Total Sesi</th>
                    <th style="width: 72px;">Pengguna</th>
                    <th style="width: 82px;">Durasi (Mnt)</th>
                    <th style="width: 76px;">Total Jam</th>
                    <th style="width: 68px;">Logout Paksa</th>
                    <th style="width: 72px;">Anti-Tamper</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($report['room_recap'] as $idx => $room)
                    <tr>
                        <td class="ctr">{{ $idx + 1 }}</td>
                        <td><strong>{{ $room['location_label'] }}</strong></td>
                        <td class="num">{{ number_format($room['device_count']) }}</td>
                        <td class="num"><strong>{{ number_format($room['session_count']) }}</strong></td>
                        <td class="num">{{ number_format($room['unique_users']) }}</td>
                        <td class="num">{{ number_format($room['total_minutes']) }}</td>
                        <td class="num">{{ number_format($room['total_hours'], 2, ',', '.') }}</td>
                        <td class="num">{{ number_format($room['force_logout_count']) }}</td>
                        <td class="num">{{ number_format($room['tamper_count']) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="ctr small-note">Belum ada data pemakaian perangkat pada filter ini.</td>
                    </tr>
                @endforelse
                @if ($report['room_recap'] !== [])
                    <tr class="total-row">
                        <td colspan="2" class="ctr">TOTAL</td>
                        <td class="num">{{ number_format($kpi['active_devices_count']) }}</td>
                        <td class="num">{{ number_format($kpi['total_sessions']) }}</td>
                        <td class="num">{{ number_format($kpi['unique_users']) }}</td>
                        <td class="num">{{ number_format($kpi['total_minutes']) }}</td>
                        <td class="num">{{ number_format($kpi['total_hours'], 2, ',', '.') }}</td>
                        <td class="num">{{ number_format($kpi['force_logout_count']) }}</td>
                        <td class="num">{{ number_format($kpi['tamper_count']) }}</td>
                    </tr>
                @endif
            </tbody>
        </table>

        <h2 class="section-heading">2. Rekap Pemakaian per Perangkat</h2>
        <table class="rpt-table">
            <thead>
                <tr>
                    <th style="width: 30px;">No</th>
                    <th style="width: 105px;">Kode QR</th>
                    <th>Nama Perangkat / Hostname</th>
                    <th style="width: 96px;">Ruangan</th>
                    <th style="width: 56px;">Sesi</th>
                    <th style="width: 62px;">Pengguna</th>
                    <th style="width: 72px;">Total Jam</th>
                    <th style="width: 58px;">Paksa</th>
                    <th style="width: 62px;">Tamper</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($report['device_recap'] as $idx => $dev)
                    <tr>
                        <td class="ctr">{{ $idx + 1 }}</td>
                        <td class="mono">{{ $dev['asset_qr'] }}</td>
                        <td>
                            <strong>{{ $dev['asset_name'] }}</strong>
                            @if ($dev['hostname'] !== '' && $dev['hostname'] !== '-')
                                <div class="small-note">{{ $dev['hostname'] }}</div>
                            @endif
                        </td>
                        <td>{{ $dev['location_label'] }}</td>
                        <td class="num"><strong>{{ number_format($dev['session_count']) }}</strong></td>
                        <td class="num">{{ number_format($dev['unique_users']) }}</td>
                        <td class="num">{{ number_format($dev['total_hours'], 2, ',', '.') }}</td>
                        <td class="num">{{ number_format($dev['force_logout_count']) }}</td>
                        <td class="num">{{ number_format($dev['tamper_count']) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="ctr small-note">Belum ada rekap perangkat pada filter ini.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        <h2 class="section-heading">3. Daftar Sesi Pemakaian</h2>
        <table class="rpt-table">
            <thead>
                <tr>
                    <th style="width: 28px;">No</th>
                    <th style="width: 98px;">Waktu</th>
                    <th style="width: 118px;">Perangkat &amp; Ruangan</th>
                    <th>Pengguna &amp; Kelas / Grup</th>
                    <th>Keperluan</th>
                    <th style="width: 60px;">Durasi</th>
                    <th style="width: 82px;">Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($report['sessions'] as $idx => $s)
                    <tr>
                        <td class="ctr">{{ $idx + 1 }}</td>
                        <td style="white-space: nowrap;">
                            <div><strong>{{ $s['started_at'] }}</strong></div>
                            <div class="small-note">s/d {{ $s['ended_at'] }}</div>
                        </td>
                        <td>
                            <div class="mono">{{ $s['asset_qr'] }}</div>
                            <div class="small-note">{{ $s['location_label'] }}</div>
                        </td>
                        <td>
                            <strong>{{ $s['borrower_name'] }}</strong>
                            <div class="small-note">{{ $s['borrower_code'] }} · {{ $s['borrower_group'] }}</div>
                        </td>
                        <td>{{ $s['purpose'] }}</td>
                        <td class="num">
                            <strong>{{ number_format($s['duration_minutes']) }} mnt</strong>
                        </td>
                        <td class="ctr">{{ $s['end_reason_label'] }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="ctr small-note">Tidak ada daftar sesi pemakaian yang cocok dengan filter.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        @include('reports.partials.signatures-3party', ['signatories' => $signatories, 'printedDate' => $printedDate])
    </main>
</body>
</html>
