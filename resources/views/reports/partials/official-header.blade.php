<header class="kop-header">
    @if (file_exists(public_path('images/logo.png')))
        <img src="{{ asset('images/logo.png') }}" alt="Logo Sekolah" class="kop-logo">
    @endif
    <div class="kop-text">
        <p class="kop-school">{{ $signatories['report_school_name'] }}</p>
        <p class="kop-dept">{{ $signatories['report_department_name'] }}</p>
        <p class="kop-address">{{ $signatories['report_school_address'] }}</p>
    </div>
</header>
