<section class="signature-block">
    <div class="sig-col">
        <div>
            <div>Mengetahui,</div>
            <div class="sig-role">{{ $signatories['report_principal_title'] }}</div>
        </div>
        <div class="sig-space"></div>
        <div>
            @if (filled($signatories['report_principal_name']))
                <div class="sig-name">{{ $signatories['report_principal_name'] }}</div>
            @else
                <div class="sig-placeholder">( ........................................ )</div>
            @endif
            @if (filled($signatories['report_principal_nip']))
                <div class="sig-nip">{{ $signatories['report_principal_nip'] }}</div>
            @endif
        </div>
    </div>

    <div class="sig-col">
        <div>
            <div>Menyetujui,</div>
            <div class="sig-role">{{ $signatories['report_sarpras_title'] }}</div>
        </div>
        <div class="sig-space"></div>
        <div>
            @if (filled($signatories['report_sarpras_name']))
                <div class="sig-name">{{ $signatories['report_sarpras_name'] }}</div>
            @else
                <div class="sig-placeholder">( ........................................ )</div>
            @endif
            @if (filled($signatories['report_sarpras_nip']))
                <div class="sig-nip">{{ $signatories['report_sarpras_nip'] }}</div>
            @endif
        </div>
    </div>

    <div class="sig-col">
        <div>
            <div>{{ $signatories['report_city'] }}, {{ $printedDate }}</div>
            <div class="sig-role">{{ $signatories['report_kkk_title'] }}</div>
        </div>
        <div class="sig-space"></div>
        <div>
            @if (filled($signatories['report_kkk_name']))
                <div class="sig-name">{{ $signatories['report_kkk_name'] }}</div>
            @else
                <div class="sig-placeholder">( ........................................ )</div>
            @endif
            @if (filled($signatories['report_kkk_nip']))
                <div class="sig-nip">{{ $signatories['report_kkk_nip'] }}</div>
            @endif
        </div>
    </div>
</section>
