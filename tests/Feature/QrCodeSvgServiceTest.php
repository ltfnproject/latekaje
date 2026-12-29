<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetItem;
use App\Models\Location;
use App\Models\User;
use App\Services\QrCodeSvgService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use InvalidArgumentException;
use Tests\TestCase;

class QrCodeSvgServiceTest extends TestCase
{
    use DatabaseTransactions;
    public function test_generates_valid_inline_svg_without_xml_prolog_and_with_expected_dimensions(): void
    {
        $svgDefault = QrCodeSvgService::generate('TJKT-NET-0001');

        $this->assertStringStartsWith('<svg ', $svgDefault);
        $this->assertStringEndsWith('</svg>', $svgDefault);
        $this->assertStringNotContainsString('<?xml', $svgDefault);
        $this->assertStringContainsString('xmlns="http://www.w3.org/2000/svg"', $svgDefault);
        $this->assertStringContainsString('width="120"', $svgDefault);
        $this->assertStringContainsString('height="120"', $svgDefault);
        $this->assertStringContainsString('viewBox="0 0 120 120"', $svgDefault);

        $xml = simplexml_load_string($svgDefault);
        $this->assertNotFalse($xml, 'Generated SVG must be well-formed XML.');
        $this->assertSame('svg', $xml->getName());

        // Custom small thermal size (e.g. micro_12x12 = 34px) and clamping for very small input
        $svgSmall = QrCodeSvgService::generate('TJKT-IOT-0002', 34, 'M');
        $this->assertStringContainsString('width="34"', $svgSmall);
        $this->assertStringContainsString('viewBox="0 0 34 34"', $svgSmall);

        $svgClamped = QrCodeSvgService::generate('TJKT-IOT-0002', 0, 'M');
        $this->assertStringContainsString('width="16"', $svgClamped);
    }

    public function test_supports_all_error_correction_levels_and_rejects_invalid_inputs(): void
    {
        $payload = 'TJKT-FO-9901-ERROR-CORRECTION-CHECK';

        $svgL = QrCodeSvgService::generate($payload, 100, 'l');
        $svgM = QrCodeSvgService::generate($payload, 100, 'M');
        $svgQ = QrCodeSvgService::generate($payload, 100, 'q');
        $svgH = QrCodeSvgService::generate($payload, 100, 'H');

        foreach ([$svgL, $svgM, $svgQ, $svgH] as $svg) {
            $this->assertStringStartsWith('<svg ', $svg);
            $this->assertNotFalse(simplexml_load_string($svg));
        }

        $this->assertNotSame($svgL, $svgH, 'Higher error correction level H should alter the generated QR matrix compared to L.');

        try {
            QrCodeSvgService::generate('TJKT-NET-0001', 100, 'INVALID');
            $this->fail('Expected InvalidArgumentException for unsupported error correction level.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Unsupported QR error correction level', $e->getMessage());
        }

        try {
            QrCodeSvgService::generate('', 100, 'M');
            $this->fail('Expected InvalidArgumentException for empty content.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('empty', strtolower($e->getMessage()));
        }
    }

    public function test_handles_special_characters_and_html_payloads_safely(): void
    {
        $payload = 'TJKT-<script>alert("xss")</script>&\'ü—Ω';
        $svg = QrCodeSvgService::generate($payload, 86, 'M');

        $this->assertStringStartsWith('<svg ', $svg);
        $this->assertStringNotContainsString('<script>', $svg);
        $this->assertStringNotContainsString('alert(', $svg);
        $this->assertNotFalse(simplexml_load_string($svg));
    }

    public function test_print_qr_routes_render_inline_svg_across_presets_with_direct_bacon_service(): void
    {
        $kkk = User::updateOrCreate(
            ['email' => 'qr-svc-kkk@latekaje.test'],
            ['name' => 'KKK QR Svc', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );
        $borrower = User::updateOrCreate(
            ['email' => 'qr-svc-user@latekaje.test'],
            ['name' => 'Siswa QR Svc', 'code' => 'QRSVCU01', 'password' => 'secret1234', 'role' => 'users', 'is_active' => true, 'must_change_password' => false],
        );

        $gudang = Location::where('key', 'gudang')->firstOrFail();
        $netCat = AssetCategory::where('code', 'NET')->firstOrFail();

        $asset = Asset::create([
            'category_id' => $netCat->id,
            'nama_alat' => 'MikroTik hAP ax2 Test QR',
            'spesifikasi' => 'Dual-Band Wi-Fi 6',
            'kegunaan' => 'Praktik Jaringan',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'default_qr_preset' => 'medium_24',
        ]);

        $unit = AssetItem::create([
            'asset_id' => $asset->id,
            'nomor_seri_atau_qr' => 'TJKT-NET-9941',
            'serial_number_pabrik' => 'SN-QR-9941',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $gudang->id,
            'storage_spot' => 'Rak NET 2',
        ]);

        // Jalur negatif: Peminjam (users) ditolak 403
        $this->actingAs($borrower)
            ->get('/print-qr?ids='.$unit->id)
            ->assertForbidden();

        $this->actingAs($kkk);

        foreach (['detail_a4', 'micro_12x12', 'mini_12', 'flag_12', 'medium_24'] as $preset) {
            $response = $this->get('/print-qr?ids='.$unit->id.'&preset='.$preset);

            $response->assertOk()
                ->assertSee('<svg xmlns="http://www.w3.org/2000/svg"', false)
                ->assertDontSee('<?xml version="1.0"', false);
        }
    }
}
