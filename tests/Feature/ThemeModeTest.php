<?php

namespace Tests\Feature;

use App\Models\User;
use Filament\Enums\ThemeMode;
use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use Tests\TestCase;

class ThemeModeTest extends TestCase
{
    public function test_dark_and_light_mode_enabled_with_emerald_tech_rebranding_and_tjkt_logo(): void
    {
        $panel = Filament::getDefaultPanel();

        $this->assertTrue($panel->hasDarkMode());
        $this->assertSame(ThemeMode::Light, $panel->getDefaultThemeMode());
        $this->assertSame(Color::Emerald, $panel->getColors()['primary'] ?? null);
        $this->assertSame('LATEKAJE · Inventaris TJKT', $panel->getBrandName());
        $this->assertSame('/images/favicon.png?v=2', $panel->getFavicon());

        // Optimized logo assets exist and are lightweight
        $logoSmPath = public_path('images/logo-tjkt-smkw9-sm.png');
        $faviconPath = public_path('images/favicon.png');
        $logoPrintPath = public_path('images/logo-tjkt-smkw9.png');

        $this->assertFileExists($logoSmPath);
        $this->assertFileExists($faviconPath);
        $this->assertFileExists($logoPrintPath);
        $this->assertLessThan(25 * 1024, filesize($logoSmPath));
        $this->assertLessThan(40 * 1024, filesize($faviconPath));

        // Emerald Tech tokens & separate semantic amber/warning tokens
        $css = file_get_contents(public_path('css/latekaje.css'));
        $this->assertIsString($css);
        $this->assertStringContainsString(':root {', $css);
        $this->assertStringContainsString('.dark {', $css);
        $this->assertStringContainsString('--lk-surface:', $css);
        $this->assertStringContainsString('--lk-primary: #059669;', $css);
        $this->assertStringContainsString('--lk-primary: #10b981;', $css);
        $this->assertStringContainsString('--lk-amber-soft: #fef3c7;', $css);
        $this->assertStringContainsString('--lk-amber-text: #92400e;', $css);
        $this->assertStringContainsString('.lk-brand-halo', $css);
        $this->assertStringContainsString('.lk-theme-toggle', $css);

        // Warning/amber pills & Device Monitor badges stay amber/yellow (not Emerald)
        $this->assertMatchesRegularExpression('/\.lk-pill-amber\s*\{[^}]*--lk-amber-soft/s', $css);
        $deviceMonitorView = file_get_contents(resource_path('views/filament/pages/device-monitor.blade.php'));
        $this->assertIsString($deviceMonitorView);
        $this->assertStringContainsString('.lk-dm-badge-amber { background: var(--lk-amber-soft); color: var(--lk-amber-text);', $deviceMonitorView);
        $this->assertStringContainsString('.lk-dm-badge-warning { background: #fef08a;', $deviceMonitorView);

        // Login page includes quick theme toggle, TJKT logo lockup, & cache-busted v10 CSS
        $loginRes = $this->get('/admin/login');
        $loginRes->assertOk();
        $loginRes->assertSee('/css/latekaje.css?v=10', false);
        $loginRes->assertSee('/images/favicon.png?v=2', false);
        $loginRes->assertSee('logo-tjkt-smkw9-sm.png', false);
        $loginRes->assertSee('lk-brand-halo', false);
        $loginRes->assertSee('INVENTARIS TJKT', false);
        $loginRes->assertSee('lk-auth-theme-floating', false);
        $loginRes->assertSee('lk-theme-toggle', false);
        $loginRes->assertDontSee('/images/logo.png', false);

        // Authenticated topbar includes quick theme toggle & TJKT logo lockup
        $superadmin = User::where('role', 'superadmin')->firstOrFail();
        $this->flushSession();
        $panelRes = $this->actingAs($superadmin)->get('/admin');
        $panelRes->assertOk();
        $panelRes->assertSee('/css/latekaje.css?v=10', false);
        $panelRes->assertSee('logo-tjkt-smkw9-sm.png', false);
        $panelRes->assertSee('lk-brand-halo', false);
        $panelRes->assertSee('INVENTARIS TJKT', false);
        $panelRes->assertSee('lk-theme-toggle', false);
        $panelRes->assertDontSee('/images/logo.png', false);

        // About page uses optimized TJKT logo with halo wrapper
        $aboutRes = $this->actingAs($superadmin)->get('/admin/about-app');
        $aboutRes->assertOk();
        $aboutRes->assertSee('/images/logo-tjkt-smkw9-sm.png?v=2', false);
        $aboutRes->assertSee('lk-about-logo-halo', false);
        $aboutRes->assertDontSee('/images/logo.png', false);

        // Official print header uses full-res TJKT logo
        $officialHeader = view('reports.partials.official-header', [
            'signatories' => [
                'report_school_name' => 'SMK Walisongo Pecangaan',
                'report_department_name' => 'TJKT',
                'report_school_address' => 'Pecangaan, Jepara',
            ],
        ])->render();
        $this->assertStringContainsString('images/logo-tjkt-smkw9.png', $officialHeader);
        $this->assertStringNotContainsString('images/logo.png', $officialHeader);

        // Maintenance 503 view uses TJKT logo, v2 favicon, Emerald accent, and light/dark preference support
        $error503 = view('errors.503', [
            'maintenanceMessage' => 'Pemeliharaan uji',
        ])->render();
        $this->assertStringContainsString('/images/favicon.png?v=2', $error503);
        $this->assertStringContainsString('/images/logo-tjkt-smkw9-sm.png?v=2', $error503);
        $this->assertStringContainsString('logo-halo', $error503);
        $this->assertStringContainsString('#059669', $error503);
        $this->assertStringContainsString('filament:theme:mode', $error503);
        $this->assertStringNotContainsString('/images/logo.png', $error503);
    }
}
