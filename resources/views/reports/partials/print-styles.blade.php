@php
    $isF4 = ($paper ?? 'a4') === 'f4';
    $isLandscape = ($orientation ?? 'portrait') === 'landscape';

    if ($isF4) {
        $pageSize = $isLandscape ? '330mm 215mm' : '215mm 330mm';
        $sheetWidth = $isLandscape ? '310mm' : '195mm';
    } else {
        $pageSize = $isLandscape ? '297mm 210mm' : '210mm 297mm';
        $sheetWidth = $isLandscape ? '277mm' : '190mm';
    }
@endphp
<style>
    @page {
        size: {{ $pageSize }};
        margin: 10mm 12mm 12mm 12mm;
    }

    * {
        box-sizing: border-box;
    }

    body {
        margin: 0;
        padding: 0;
        background: #e5e7eb;
        color: #111827;
        font-family: "Segoe UI", Arial, Helvetica, sans-serif;
        font-size: 10.5pt;
        line-height: 1.38;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }

    .print-toolbar {
        position: sticky;
        top: 0;
        z-index: 50;
        background: #111827;
        color: #f9fafb;
        padding: 10px 18px;
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        border-bottom: 2px solid #d97706;
    }

    .print-toolbar-group {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 8px;
    }

    .print-toolbar label {
        font-size: 12px;
        color: #d1d5db;
        display: inline-flex;
        align-items: center;
        gap: 5px;
    }

    .print-toolbar select {
        background: #1f2937;
        color: #f9fafb;
        border: 1px solid #4b5563;
        border-radius: 6px;
        padding: 5px 8px;
        font-size: 12px;
    }

    .pt-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 12px;
        border-radius: 6px;
        font-size: 12.5px;
        font-weight: 600;
        text-decoration: none;
        cursor: pointer;
        border: 1px solid transparent;
    }

    .pt-btn-primary {
        background: #d97706;
        color: #ffffff;
    }

    .pt-btn-primary:hover {
        background: #b45309;
    }

    .pt-btn-secondary {
        background: #374151;
        color: #f9fafb;
        border-color: #4b5563;
    }

    .pt-btn-secondary:hover {
        background: #4b5563;
    }

    .sheet-container {
        width: {{ $sheetWidth }};
        max-width: calc(100vw - 24px);
        margin: 18px auto 32px;
        background: #ffffff;
        padding: 14mm 14mm 16mm;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.14);
    }

    /* Official Letterhead (Kop Surat) */
    .kop-header {
        display: flex;
        align-items: center;
        gap: 14px;
        padding-bottom: 10px;
        border-bottom: 3px double #111827;
        margin-bottom: 14px;
    }

    .kop-logo {
        width: 58px;
        height: 58px;
        object-fit: contain;
        border-radius: 9999px;
        flex-shrink: 0;
    }

    .kop-text {
        flex: 1;
        text-align: center;
    }

    .kop-school {
        font-size: 14.5pt;
        font-weight: 800;
        letter-spacing: 0.4px;
        text-transform: uppercase;
        margin: 0;
    }

    .kop-dept {
        font-size: 10.5pt;
        font-weight: 700;
        margin: 2px 0 0;
        color: #1f2937;
    }

    .kop-address {
        font-size: 8.5pt;
        color: #4b5563;
        margin: 3px 0 0;
    }

    .doc-title-block {
        text-align: center;
        margin: 10px 0 12px;
    }

    .doc-title {
        font-size: 12.5pt;
        font-weight: 800;
        text-transform: uppercase;
        letter-spacing: 0.4px;
        margin: 0;
    }

    .doc-subtitle {
        font-size: 9.5pt;
        color: #374151;
        margin: 3px 0 0;
    }

    .meta-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 4px 16px;
        background: #f9fafb;
        border: 1px solid #d1d5db;
        padding: 8px 12px;
        margin-bottom: 12px;
        font-size: 9.5pt;
    }

    .meta-row strong {
        color: #111827;
    }

    .section-heading {
        font-size: 10.5pt;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.3px;
        margin: 14px 0 6px;
        padding-bottom: 3px;
        border-bottom: 1.5px solid #374151;
    }

    .kpi-print-grid {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 8px;
        margin-bottom: 12px;
    }

    .kpi-print-box {
        border: 1px solid #9ca3af;
        padding: 7px 9px;
        background: #f9fafb;
    }

    .kpi-print-label {
        font-size: 8pt;
        text-transform: uppercase;
        color: #4b5563;
        font-weight: 600;
    }

    .kpi-print-val {
        font-size: 12.5pt;
        font-weight: 800;
        color: #111827;
        margin-top: 2px;
    }

    .kpi-print-sub {
        font-size: 7.8pt;
        color: #4b5563;
        margin-top: 2px;
    }

    table.rpt-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 9pt;
        margin-bottom: 10px;
    }

    table.rpt-table thead {
        display: table-header-group;
    }

    table.rpt-table tr {
        break-inside: avoid;
        page-break-inside: avoid;
    }

    table.rpt-table th,
    table.rpt-table td {
        border: 1px solid #374151;
        padding: 4px 6px;
        vertical-align: top;
    }

    table.rpt-table th {
        background: #f3f4f6;
        font-weight: 700;
        text-align: center;
        color: #111827;
    }

    table.rpt-table td.num,
    table.rpt-table th.num {
        text-align: right;
        white-space: nowrap;
        font-variant-numeric: tabular-nums;
    }

    table.rpt-table td.ctr,
    table.rpt-table th.ctr {
        text-align: center;
    }

    table.rpt-table tr.total-row td {
        background: #fef3c7;
        font-weight: 700;
    }

    .mono {
        font-family: Consolas, "Courier New", monospace;
        font-size: 8.5pt;
    }

    .small-note {
        font-size: 8.2pt;
        color: #4b5563;
    }

    /* 3-Party Signature Block */
    .signature-block {
        margin-top: 22px;
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 16px;
        text-align: center;
        break-inside: avoid;
        page-break-inside: avoid;
        font-size: 9.5pt;
    }

    .sig-col {
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        min-height: 112px;
    }

    .sig-role {
        font-weight: 600;
        margin-top: 2px;
    }

    .sig-space {
        height: 52px;
    }

    .sig-name {
        font-weight: 700;
        text-decoration: underline;
    }

    .sig-placeholder {
        letter-spacing: 1px;
        color: #4b5563;
    }

    .sig-nip {
        font-size: 8.5pt;
        color: #374151;
        margin-top: 2px;
    }

    .page-break {
        break-before: page;
        page-break-before: always;
    }

    @media print {
        body {
            background: #ffffff;
        }

        .print-toolbar {
            display: none !important;
        }

        .sheet-container {
            width: auto;
            max-width: none;
            margin: 0;
            padding: 0;
            box-shadow: none;
        }
    }
</style>
