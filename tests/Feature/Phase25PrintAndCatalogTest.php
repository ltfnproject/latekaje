<?php

namespace Tests\Feature;

use App\Http\Controllers\PrintQrController;
use App\Models\ActivityLog;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\Consumable;
use App\Models\Location;
use App\Models\User;
use Database\Seeders\TjktCatalogSeeder;
use Tests\TestCase;

class Phase25PrintAndCatalogTest extends TestCase
{
    public function test_tjkt_catalog_seeder_is_clean_within_column_limits_and_idempotent(): void
    {
        $catalog = TjktCatalogSeeder::assetCatalog();
        $consumables = TjktCatalogSeeder::consumableCatalog();

        $this->assertGreaterThanOrEqual(120, count($catalog));
        $this->assertGreaterThanOrEqual(24, count($consumables));

        // 1. Cek keunikan kode_aset, panjang <= 255 karakter, & bebas label sumber dana/rahasia
        $seenCodes = [];
        foreach ($catalog as $row) {
            $this->assertArrayNotHasKey($row['kode'], $seenCodes, "Kode aset duplikat: {$row['kode']}");
            $seenCodes[$row['kode']] = true;

            $this->assertLessThanOrEqual(255, mb_strlen($row['nama']), "Nama terlalu panjang: {$row['kode']}");
            $this->assertLessThanOrEqual(255, mb_strlen($row['spek']), "Spesifikasi > 255 karakter: {$row['kode']}");
            $this->assertStringNotContainsStringIgnoringCase('banpem', $row['spek'], "Sumber dana tidak boleh masuk spek: {$row['kode']}");
            $this->assertStringNotContainsStringIgnoringCase('evercoss', $row['spek'], "Sumber dana CSR tidak boleh masuk spek: {$row['kode']}");
            $this->assertStringNotContainsStringIgnoringCase('rahasia', $row['spek'], "Kata rahasia tidak boleh ada: {$row['kode']}");
        }

        foreach ($consumables as $item) {
            $this->assertLessThanOrEqual(150, mb_strlen($item['name']), "Nama BHP > 150 karakter: {$item['name']}");
            $this->assertLessThanOrEqual(255, mb_strlen($item['spec']), "Spek BHP > 255 karakter: {$item['name']}");
        }

        // 2. Jalankan seeder 2× — harus 100% idempoten tanpa duplikat & stok BHP tetap 0
        $seededCodes = array_column($catalog, 'kode');
        $seededConsumableNames = array_column($consumables, 'name');

        try {
            $this->seed(TjktCatalogSeeder::class);
            $countAfterFirst = Asset::whereIn('kode_aset', $seededCodes)->count();
            $bhpAfterFirst = Consumable::whereIn('name', $seededConsumableNames)->count();

            $this->assertSame(count($catalog), $countAfterFirst);
            $this->assertSame(count($consumables), $bhpAfterFirst);

            // Jalankan kedua kali
            $this->seed(TjktCatalogSeeder::class);
            $this->assertSame($countAfterFirst, Asset::whereIn('kode_aset', $seededCodes)->count());
            $this->assertSame($bhpAfterFirst, Consumable::whereIn('name', $seededConsumableNames)->count());

            // Cek beberapa perangkat resmi terverifikasi dari KKK
            $splicer = Asset::where('kode_aset', 'TJKT-FO-001')->firstOrFail();
            $this->assertSame('Optical Fusion Splicer Joinwit JW4109', $splicer->nama_alat);
            $this->assertTrue($splicer->requires_approval);

            $tpSwitch = Asset::where('kode_aset', 'TJKT-NET-009')->firstOrFail();
            $this->assertStringContainsString('TL-SG1024', $tpSwitch->nama_alat);
            $this->assertStringContainsString('48 Gbps', $tpSwitch->spesifikasi);

            $spectra = Consumable::where('name', 'Kabel Fiber Optik Spectra Jellytube')->firstOrFail();
            $this->assertSame(0, $spectra->stock);
            $this->assertStringContainsString('G.657A', (string) $spectra->specification);
        } finally {
            Asset::whereIn('kode_aset', $seededCodes)->doesntHave('assetItems')->doesntHave('bulkStocks')->delete();
            Consumable::whereIn('name', $seededConsumableNames)->doesntHave('transactions')->delete();
        }
    }

    public function test_phase25_five_presets_thermal_print_offset_and_ptouch_csv_export(): void
    {
        $kkk = User::updateOrCreate(
            ['email' => 'p25-print-kkk@latekaje.test'],
            ['name' => 'KKK Print 2.5', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );
        $borrower = User::updateOrCreate(
            ['email' => 'p25-print-user@latekaje.test'],
            ['name' => 'Siswa Print 2.5', 'code' => 'P25USR01', 'password' => 'secret1234', 'role' => 'users', 'is_active' => true, 'must_change_password' => false],
        );

        $gudang = Location::where('key', 'gudang')->firstOrFail();
        $iotCat = AssetCategory::where('code', 'IOT')->firstOrFail();

        $sensorAsset = Asset::create([
            'category_id' => $iotCat->id,
            'nama_alat' => '=FormulaInject Test Sensor',
            'spesifikasi' => 'Sensor 3.3V-5V',
            'kegunaan' => 'Praktik Siswa',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'default_qr_preset' => 'micro_12x12',
        ]);

        $unit = AssetItem::create([
            'asset_id' => $sensorAsset->id,
            'nomor_seri_atau_qr' => 'TJKT-IOT-8801',
            'serial_number_pabrik' => 'SN-IOT-8801',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $gudang->id,
            'storage_spot' => 'Box Sensor 1',
        ]);

        try {
            $this->actingAs($kkk);

            // 1. Auto-detect preset mengambil default_qr_preset dari aset (micro_12x12)
            $this->get('/print-qr?ids='.$unit->id)
                ->assertOk()
                ->assertSee('label-micro_12x12', false)
                ->assertSee('IOT-8801');

            // 2. Uji seluruh 5 preset monokrom resmi
            foreach (array_keys(PrintQrController::PRESETS) as $preset) {
                $res = $this->get('/print-qr?ids='.$unit->id.'&preset='.$preset);
                $res->assertOk();
                $res->assertSee("label-{$preset}", false);
                $res->assertSee('INVENTARIS TJKT');
            }

            // 3. Uji cetak format P-touch (M · Sedang 24mm) di kertas biasa A4 / F4 / A3 dengan Offset Slot (tanpa page-break per label!)
            foreach (['a4' => '210mm 297mm', 'f4' => '215mm 330mm', 'a3' => '297mm 420mm'] as $outKey => $expectedSize) {
                $sheetRes = $this->get('/print-qr?ids='.$unit->id.'&preset=medium_24&output='.$outKey.'&offset=3');
                $sheetRes->assertOk();
                $sheetRes->assertSee('size: '.$expectedSize, false);
                $sheetRes->assertSee('ptouch-sheet-grid', false);
                $sheetRes->assertSee('ptouch-slot-empty', false);
                $sheetRes->assertDontSee('break-after: page', false);
                // Default unit satuan: lokasi tidak dicetak agar stiker tetap valid saat pindah ruangan
                $sheetRes->assertDontSee('Box Sensor 1');
            }

            // 3b. Uji toggle opsional Tampilkan Lokasi (?show_location=1) pada M · Sedang 24mm & L/XL Detail
            $this->get('/print-qr?ids='.$unit->id.'&preset=medium_24&show_location=1')
                ->assertOk()
                ->assertSee('Box Sensor 1');

            // 4. Uji Detail A3 dengan Slot Offset = 4 (default tanpa lokasi, tampil saat show_location=1)
            $this->get('/print-qr?ids='.$unit->id.'&preset=detail_a4&paper=a3&offset=4')
                ->assertOk()
                ->assertSee('Slot Kosong #4')
                ->assertSee('SMK WALISONGO PECANGAAN')
                ->assertSee('SN-IOT-8801')
                ->assertDontSee('Box Sensor 1');

            $this->get('/print-qr?ids='.$unit->id.'&preset=detail_a4&paper=a3&offset=4&show_location=1')
                ->assertOk()
                ->assertSee('Box Sensor 1');

            // 4b. Uji Wadah Massal (type=bulk): default menampilkan lokasi/rak, bisa dimatikan via show_location=0
            $bulk = BulkStock::create([
                'asset_id' => $sensorAsset->id,
                'container_qr' => 'TJKT-IOT-9988',
                'label' => 'Box Uji Lokasi Wadah',
                'location_id' => $gudang->id,
                'storage_spot' => 'Rak Wadah Uji 7',
                'total_qty' => 5,
                'available_qty' => 5,
            ]);
            try {
                $this->get('/print-qr?type=bulk&ids='.$bulk->id.'&preset=medium_24')
                    ->assertOk()
                    ->assertSee('Rak Wadah Uji 7');

                $this->get('/print-qr?type=bulk&ids='.$bulk->id.'&preset=medium_24&show_location=0')
                    ->assertOk()
                    ->assertDontSee('Rak Wadah Uji 7');
            } finally {
                $bulk->delete();
            }

            // 5. Uji Export CSV Brother P-touch Editor (UTF-8 + anti CSV Formula Injection)
            $csvRes = $this->get('/print-qr/export-ptouch?ids='.$unit->id);
            $csvRes->assertOk();
            $this->assertStringContainsString('text/csv', (string) $csvRes->headers->get('Content-Type'));
            $csvRes->assertHeader('X-Content-Type-Options', 'nosniff');

            $csvBody = $csvRes->streamedContent();
            $this->assertStringContainsString('QR_CODE,NAMA_ALAT,KODE_ASET', $csvBody);
            $this->assertStringContainsString('TJKT-IOT-8801', $csvBody);
            $this->assertStringContainsString("'=FormulaInject Test Sensor", $csvBody);
            $this->assertStringContainsString('INVENTARIS TJKT', $csvBody);

            // 6. Uji Export Excel (.xlsx) Brother P-touch Editor
            $xlsxRes = $this->get('/print-qr/export-ptouch-xlsx?ids='.$unit->id);
            $xlsxRes->assertOk();
            $this->assertStringContainsString('spreadsheetml.sheet', (string) $xlsxRes->headers->get('Content-Type'));
            $xlsxRes->assertHeader('X-Content-Type-Options', 'nosniff');

            $tmpXlsx = tempnam(sys_get_temp_dir(), 'ptouch_test_').'.xlsx';
            file_put_contents($tmpXlsx, $xlsxRes->streamedContent());
            try {
                $loaded = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpXlsx);
                $sheet = $loaded->getSheetByName('DATA_PTOUCH');
                $this->assertNotNull($sheet);
                $this->assertSame('QR_CODE', $sheet->getCell('A1')->getValue());
                $this->assertSame('TJKT-IOT-8801', $sheet->getCell('A2')->getValue());
                $this->assertSame("'=FormulaInject Test Sensor", $sheet->getCell('B2')->getValue());
                $this->assertSame('INVENTARIS TJKT', $sheet->getCell('J2')->getValue());
            } finally {
                @unlink($tmpXlsx);
            }

            // 6b. Uji UI toolbar: tombol utama P-touch 6 (.lbxs) + Excel Cadangan (.xlsx), tanpa tombol CSV
            $this->get('/print-qr?ids='.$unit->id.'&preset=medium_24')
                ->assertOk()
                ->assertSee('P-touch 6 (.lbxs)')
                ->assertSee('Excel Cadangan (.xlsx)')
                ->assertDontSee('CSV P-touch (.csv)');

            // 6c. Uji Export Native Brother P-touch Editor 6 (.lbx) untuk seluruh preset thermal & fallback detail_a4
            foreach ([
                'micro_12x12' => ['format' => '259', 'width' => '33.6pt', 'expectedText' => 'IOT-8801'],
                'mini_12' => ['format' => '259', 'width' => '33.6pt', 'expectedText' => 'TJKT-IOT-8801'],
                'flag_12' => ['format' => '259', 'width' => '33.6pt', 'expectedText' => 'LIPAT KABEL'],
                'medium_24' => ['format' => '261', 'width' => '68pt', 'expectedText' => 'INVENTARIS TJKT'],
                'detail_a4' => ['format' => '261', 'width' => '68pt', 'expectedText' => 'INVENTARIS TJKT'],
            ] as $presetKey => $expect) {
                $lbxRes = $this->get('/print-qr/export-ptouch-lbx?ids='.$unit->id.'&preset='.$presetKey.'&show_location=0');
                $lbxRes->assertOk();
                $lbxRes->assertHeader('X-Content-Type-Options', 'nosniff');
                $this->assertStringContainsString('.lbx', (string) $lbxRes->headers->get('Content-Disposition'));

                $tmpLbx = tempnam(sys_get_temp_dir(), 'ptouch_lbx_test_').'.lbx';
                file_put_contents($tmpLbx, $lbxRes->getContent());
                try {
                    $zip = new \ZipArchive;
                    $this->assertTrue($zip->open($tmpLbx) === true, "Arsip .lbx {$presetKey} gagal dibuka");
                    $labelXml = $zip->getFromName('label.xml');
                    $propXml = $zip->getFromName('prop.xml');
                    $zip->close();

                    $this->assertIsString($labelXml);
                    $this->assertIsString($propXml);
                    $this->assertStringStartsWith('<?xml ', $labelXml);
                    $this->assertStringStartsWith('<?xml ', $propXml);
                    $this->assertStringContainsString('P-touch Editor 6.13.0.0 Windows', $labelXml);
                    $this->assertStringContainsString('Brother PT-P750W', $labelXml);
                    $this->assertStringContainsString('P-touch Editor', $propXml);
                    $this->assertStringContainsString('format="'.$expect['format'].'"', $labelXml);
                    $this->assertStringContainsString('width="'.$expect['width'].'"', $labelXml);
                    $this->assertStringContainsString('protocol="QRCODE"', $labelXml);
                    $this->assertStringContainsString('TJKT-IOT-8801', $labelXml);
                    $this->assertStringContainsString($expect['expectedText'], $labelXml);
                    $this->assertStringNotContainsString('Box Sensor 1', $labelXml);

                    // Validasi XML well-formed + konsistensi charLen pada seluruh text:stringItem
                    $dom = new \DOMDocument;
                    $this->assertTrue($dom->loadXML($labelXml), "label.xml {$presetKey} tidak valid XML");
                    $xpath = new \DOMXPath($dom);
                    $xpath->registerNamespace('pt', \App\Services\PtouchLbxService::NS_PT);
                    $xpath->registerNamespace('text', \App\Services\PtouchLbxService::NS_TEXT);
                    foreach ($xpath->query('//text:text') as $textNode) {
                        $dataText = $xpath->query('./pt:data', $textNode)->item(0)?->textContent ?? '';
                        $charLen = (int) ($xpath->query('./text:stringItem', $textNode)->item(0)?->attributes?->getNamedItem('charLen')?->nodeValue ?? -1);
                        $this->assertSame(mb_strlen($dataText, 'UTF-8'), $charLen, "charLen mismatch pada {$presetKey}: {$dataText}");
                    }

                    $propDom = new \DOMDocument;
                    $this->assertTrue($propDom->loadXML($propXml), "prop.xml {$presetKey} tidak valid XML");
                } finally {
                    @unlink($tmpLbx);
                }
            }

            // 6d. Opsi show_location=1 menampilkan lokasi/rak pada medium_24 .lbx
            $lbxLocRes = $this->get('/print-qr/export-ptouch-lbx?ids='.$unit->id.'&preset=medium_24&show_location=1');
            $lbxLocRes->assertOk();
            $tmpLbxLoc = tempnam(sys_get_temp_dir(), 'ptouch_lbx_loc_').'.lbx';
            file_put_contents($tmpLbxLoc, $lbxLocRes->getContent());
            try {
                $zip = new \ZipArchive;
                $zip->open($tmpLbxLoc);
                $labelXmlLoc = (string) $zip->getFromName('label.xml');
                $zip->close();
                $this->assertStringContainsString('Box Sensor 1', $labelXmlLoc);
            } finally {
                @unlink($tmpLbxLoc);
            }

            // 6e. Batch panjang (> 950mm) otomatis dipecah ke paket ZIP berisi beberapa .lbx valid
            $manyLabels = collect(range(1, 20))->map(fn (int $i): array => [
                'id' => $i,
                'code' => 'TJKT-NET-'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'name' => "Switch Uji {$i}",
                'asset_code' => 'TJKT-NET-001',
                'category_code' => 'NET',
                'factory_sn' => '',
                'meta' => 'Gudang TJKT · Rak 1',
                'year' => '2026',
                'is_critical' => false,
            ]);
            $pkg = app(\App\Services\PtouchLbxService::class)->buildDownloadPackage($manyLabels, 'medium_24', false);
            $this->assertSame('zip', $pkg['extension']);
            $this->assertSame(2, $pkg['parts']);

            $tmpBundle = tempnam(sys_get_temp_dir(), 'ptouch_bundle_test_').'.zip';
            file_put_contents($tmpBundle, $pkg['binary']);
            try {
                $bundleZip = new \ZipArchive;
                $this->assertTrue($bundleZip->open($tmpBundle) === true);
                $this->assertNotFalse($bundleZip->getFromName('01-ptouch-tjkt-medium_24.lbx'));
                $this->assertNotFalse($bundleZip->getFromName('02-ptouch-tjkt-medium_24.lbx'));
                $this->assertNotFalse($bundleZip->getFromName('CARA-CETAK.txt'));
                $bundleZip->close();
            } finally {
                @unlink($tmpBundle);
            }

            // 6f. Export Native Brother P-touch Editor 6 (.lbxs: config.json + Database.csv headerless F1..F5 + inner .lbx)
            $unit2 = AssetItem::create([
                'asset_id' => $sensorAsset->id,
                'nomor_seri_atau_qr' => 'TJKT-IOT-8802',
                'serial_number_pabrik' => 'SN-IOT-8802',
                'kondisi' => 'baik',
                'status' => AssetItem::STATUS_AVAILABLE,
                'location_id' => $gudang->id,
                'storage_spot' => 'Box Sensor 2',
            ]);
            try {
                foreach ([
                    'micro_12x12' => ['resolved' => 'micro_12x12', 'format' => '259', 'width' => '33.6pt', 'height' => '39.7pt', 'marginY' => 2.8, 'paperW' => 33.6, 'paperH' => 39.7, 'field' => 'F2', 'display1' => 'IOT-8802'],
                    'mini_12' => ['resolved' => 'mini_12', 'format' => '259', 'width' => '33.6pt', 'height' => '113.4pt', 'marginY' => 2.8, 'paperW' => 33.6, 'paperH' => 113.4, 'field' => 'F1', 'display1' => 'TJKT-IOT-8802'],
                    'flag_12' => ['resolved' => 'flag_12', 'format' => '259', 'width' => '33.6pt', 'height' => '204.1pt', 'marginY' => 2.8, 'paperW' => 33.6, 'paperH' => 204.1, 'field' => 'F1', 'display1' => 'TJKT-IOT-8802'],
                    'medium_24' => ['resolved' => 'medium_24', 'format' => '261', 'width' => '68pt', 'height' => '155.9pt', 'marginY' => 8.4, 'paperW' => 68.0, 'paperH' => 155.9, 'field' => 'F1', 'display1' => 'TJKT-IOT-8802'],
                    'detail_a4' => ['resolved' => 'medium_24', 'format' => '261', 'width' => '68pt', 'height' => '155.9pt', 'marginY' => 8.4, 'paperW' => 68.0, 'paperH' => 155.9, 'field' => 'F1', 'display1' => 'TJKT-IOT-8802'],
                ] as $presetKey => $expect) {
                    $lbxsRes = $this->get('/print-qr/export-ptouch-lbxs?ids='.$unit->id.','.$unit2->id.'&preset='.$presetKey.'&show_location=0');
                    $lbxsRes->assertOk();
                    $lbxsRes->assertHeader('X-Content-Type-Options', 'nosniff');
                    $this->assertStringContainsString('.lbxs', (string) $lbxsRes->headers->get('Content-Disposition'));

                    $tmpLbxs = tempnam(sys_get_temp_dir(), 'ptouch_lbxs_test_').'.lbxs';
                    $tmpInnerLbx = tempnam(sys_get_temp_dir(), 'ptouch_lbxs_inner_').'.lbx';
                    file_put_contents($tmpLbxs, $lbxsRes->getContent());
                    try {
                        $zip = new \ZipArchive;
                        $this->assertTrue($zip->open($tmpLbxs) === true, "Arsip .lbxs {$presetKey} gagal dibuka");

                        $entries = [];
                        for ($e = 0; $e < $zip->numFiles; $e++) {
                            $entries[] = (string) $zip->getNameIndex($e);
                        }
                        sort($entries);

                        $expectedInnerLbx = "ptouch-tjkt-{$expect['resolved']}.lbx";
                        $expectedEntries = ['Database.csv', 'config.json', $expectedInnerLbx];
                        sort($expectedEntries);
                        $this->assertSame($expectedEntries, $entries, "Entri root .lbxs {$presetKey} tidak sesuai schema");

                        $configJson = (string) $zip->getFromName('config.json');
                        $csvData = (string) $zip->getFromName('Database.csv');
                        $innerLbxBytes = (string) $zip->getFromName($expectedInnerLbx);
                        $zip->close();

                        // 1. config.json valid tanpa BOM
                        $this->assertFalse(str_starts_with($configJson, "\xEF\xBB\xBF"));
                        $config = json_decode($configJson, true, 512, JSON_THROW_ON_ERROR);
                        $this->assertSame('1.0', $config['Version'] ?? null);
                        $this->assertSame($expectedInnerLbx, $config['CurrentLbx'] ?? null);
                        $this->assertSame('Database.csv', $config['CurrentCsv'] ?? null);

                        // 2. Database.csv tanpa BOM, tanpa header, double-quoted, CRLF
                        $this->assertFalse(str_starts_with($csvData, "\xEF\xBB\xBF"));
                        $this->assertStringContainsString("\r\n", $csvData);
                        $csvLines = array_values(array_filter(explode("\r\n", $csvData), fn (string $l): bool => $l !== ''));
                        $this->assertCount(2, $csvLines);
                        $this->assertStringContainsString('"TJKT-IOT-8801"', $csvData);
                        $this->assertStringContainsString('"TJKT-IOT-8802"', $csvData);
                        $this->assertStringContainsString('"'.$expect['display1'].'"', $csvData);
                        $this->assertStringNotContainsString('Box Sensor', $csvData);

                        // 3. Inner .lbx hanya berisi label.xml + prop.xml (UTF-8 tanpa BOM)
                        file_put_contents($tmpInnerLbx, $innerLbxBytes);
                        $innerZip = new \ZipArchive;
                        $this->assertTrue($innerZip->open($tmpInnerLbx) === true);
                        $innerEntries = [];
                        for ($e = 0; $e < $innerZip->numFiles; $e++) {
                            $innerEntries[] = (string) $innerZip->getNameIndex($e);
                        }
                        sort($innerEntries);
                        $this->assertSame(['label.xml', 'prop.xml'], $innerEntries);

                        $labelXml = (string) $innerZip->getFromName('label.xml');
                        $propXml = (string) $innerZip->getFromName('prop.xml');
                        $innerZip->close();

                        $this->assertSame('<?xml ', substr($labelXml, 0, 6), "label.xml {$presetKey} harus UTF-8 tanpa BOM");
                        $this->assertSame('<?xml ', substr($propXml, 0, 6), "prop.xml {$presetKey} harus UTF-8 tanpa BOM");
                        $this->assertStringContainsString('version="1.11"', $labelXml);
                        $this->assertStringContainsString('P-touch Editor 6.13.0.0 Windows', $labelXml);
                        $this->assertStringContainsString('printerID="26672"', $labelXml);
                        $this->assertStringContainsString('printerName="Brother PT-P750W"', $labelXml);
                        $this->assertStringContainsString('format="'.$expect['format'].'"', $labelXml);
                        $this->assertStringContainsString('width="'.$expect['width'].'"', $labelXml);
                        $this->assertStringContainsString('height="'.$expect['height'].'"', $labelXml);
                        $this->assertStringContainsString('containsFieldName="false"', $labelXml);
                        $this->assertStringContainsString('databasePath="Database.csv"', $labelXml);
                        $this->assertStringContainsString('<database:dbMergeFieldStyles>', $labelXml);
                        $this->assertStringContainsString('<database:dbTables>', $labelXml);
                        $this->assertStringContainsString('dbMergeFieldStyleName="'.$expect['field'].'"', $labelXml);
                        $this->assertStringContainsString('dbRecordOffset="0"', $labelXml);
                        $this->assertStringNotContainsString('Box Sensor 1', $labelXml);

                        // 4. Validasi ketat XML, charLen, unik objectID, style fields, & batas area cetak
                        $dom = new \DOMDocument;
                        $this->assertTrue($dom->loadXML($labelXml), "label.xml .lbxs {$presetKey} tidak valid XML");
                        $xpath = new \DOMXPath($dom);
                        $xpath->registerNamespace('pt', \App\Services\PtouchLbxService::NS_PT);
                        $xpath->registerNamespace('text', \App\Services\PtouchLbxService::NS_TEXT);
                        $xpath->registerNamespace('database', \App\Services\PtouchLbxService::NS_DATABASE);

                        $declaredFields = [];
                        foreach ($xpath->query('//database:dbMergeFieldStyle/@name') as $attr) {
                            $declaredFields[$attr->nodeValue] = true;
                        }

                        $seenObjectIds = [];
                        foreach ($xpath->query('//pt:expanded') as $expNode) {
                            $oid = $expNode->attributes?->getNamedItem('objectID')?->nodeValue;
                            if ($oid !== null) {
                                $this->assertArrayNotHasKey($oid, $seenObjectIds, "Duplikat objectID {$oid} pada {$presetKey}");
                                $seenObjectIds[$oid] = true;
                            }

                            $mergeStyle = $expNode->attributes?->getNamedItem('dbMergeFieldStyleName')?->nodeValue;
                            if ($mergeStyle !== null && $mergeStyle !== '') {
                                $this->assertArrayHasKey($mergeStyle, $declaredFields, "dbMergeFieldStyleName {$mergeStyle} tidak terdaftar di dbMergeFieldStyles");
                            }
                        }

                        $xpath->registerNamespace('barcode', \App\Services\PtouchLbxService::NS_BARCODE);

                        foreach ($xpath->query('//pt:objectStyle') as $os) {
                            $x = (float) rtrim((string) $os->attributes?->getNamedItem('x')?->nodeValue, 'pt');
                            $y = (float) rtrim((string) $os->attributes?->getNamedItem('y')?->nodeValue, 'pt');
                            $w = (float) rtrim((string) $os->attributes?->getNamedItem('width')?->nodeValue, 'pt');
                            $h = (float) rtrim((string) $os->attributes?->getNamedItem('height')?->nodeValue, 'pt');
                            $this->assertGreaterThanOrEqual(5.59, $x, "X < 5.6 pada {$presetKey}");
                            $this->assertLessThanOrEqual($expect['paperH'] - 5.59, $x + $w, "X+W melampaui batas cetak pada {$presetKey}");

                            if ($os->parentNode?->localName === 'barcode') {
                                $qrStyleNode = $xpath->query('./barcode:qrcodeStyle', $os->parentNode)->item(0);
                                $cellVal = (float) rtrim((string) $qrStyleNode?->attributes?->getNamedItem('cellSize')?->nodeValue, 'pt');
                                $quietPt = 2.0 * $cellVal;
                                // Kotak total QR wajib dalam lebar pita, sedangkan tinta hitam aktual wajib dalam area cetak bingkai
                                $this->assertGreaterThanOrEqual(0.0, $y, "QR Y < 0 pada {$presetKey}");
                                $this->assertLessThanOrEqual($expect['paperW'] + 0.01, $y + $h, "QR Y+H melampaui lebar pita pada {$presetKey}");
                                $this->assertGreaterThanOrEqual($expect['marginY'] - 0.01, $y + $quietPt, "Tinta QR Y < margin cetak pada {$presetKey}");
                                $this->assertLessThanOrEqual($expect['paperW'] - $expect['marginY'] + 0.01, $y + $h - $quietPt, "Tinta QR Y+H melampaui batas cetak pada {$presetKey}");
                            } else {
                                $this->assertGreaterThanOrEqual($expect['marginY'] - 0.01, $y, "Y < margin pada {$presetKey}");
                                $this->assertLessThanOrEqual($expect['paperW'] - $expect['marginY'] + 0.01, $y + $h, "Y+H melampaui batas cetak pada {$presetKey}");
                            }
                        }

                        foreach ($xpath->query('//text:text') as $textNode) {
                            $dataText = $xpath->query('./pt:data', $textNode)->item(0)?->textContent ?? '';
                            $charLen = (int) ($xpath->query('./text:stringItem', $textNode)->item(0)?->attributes?->getNamedItem('charLen')?->nodeValue ?? -1);
                            $this->assertSame(mb_strlen($dataText, 'UTF-8'), $charLen, "charLen mismatch pada .lbxs {$presetKey}: {$dataText}");
                        }

                        // Validasi keselarasan desain tiap preset dengan preview web (tanpa ganda, font/weight/garis/QR 180 DPI presisi, nol tabrakan QR-teks)
                        $qrBoxes = [];
                        foreach ($xpath->query('//barcode:barcode') as $bcNode) {
                            $bcStyle = $xpath->query('./pt:objectStyle', $bcNode)->item(0);
                            $qrStyle = $xpath->query('./barcode:qrcodeStyle', $bcNode)->item(0);
                            $cellVal = (float) rtrim((string) $qrStyle?->attributes?->getNamedItem('cellSize')?->nodeValue, 'pt');
                            // Wajib kelipatan 0.4pt maks 1.6pt (grid 180 DPI PT-P750W: 0.8pt / 1.2pt / 1.6pt)
                            $this->assertContains($cellVal, [0.8, 1.2, 1.6], "cellSize {$cellVal}pt pada {$presetKey} bukan kelipatan dot 0.4pt valid PT-P750W");

                            $bx = (float) rtrim((string) $bcStyle?->attributes?->getNamedItem('x')?->nodeValue, 'pt');
                            $by = (float) rtrim((string) $bcStyle?->attributes?->getNamedItem('y')?->nodeValue, 'pt');
                            $bw = (float) rtrim((string) $bcStyle?->attributes?->getNamedItem('width')?->nodeValue, 'pt');
                            $bh = (float) rtrim((string) $bcStyle?->attributes?->getNamedItem('height')?->nodeValue, 'pt');
                            $qrBoxes[] = ['x1' => $bx, 'y1' => $by, 'x2' => $bx + $bw, 'y2' => $by + $bh];
                        }

                        // Pastikan tidak ada kotak teks yang bertabrakan dengan kotak QR
                        foreach ($xpath->query('//text:text/pt:objectStyle') as $txtStyle) {
                            $tx = (float) rtrim((string) $txtStyle->attributes?->getNamedItem('x')?->nodeValue, 'pt');
                            $ty = (float) rtrim((string) $txtStyle->attributes?->getNamedItem('y')?->nodeValue, 'pt');
                            $tw = (float) rtrim((string) $txtStyle->attributes?->getNamedItem('width')?->nodeValue, 'pt');
                            $th = (float) rtrim((string) $txtStyle->attributes?->getNamedItem('height')?->nodeValue, 'pt');
                            foreach ($qrBoxes as $qb) {
                                $overlaps = ($tx < $qb['x2'] - 0.1) && ($tx + $tw > $qb['x1'] + 0.1)
                                    && ($ty < $qb['y2'] - 0.1) && ($ty + $th > $qb['y1'] + 0.1);
                                $this->assertFalse($overlaps, "Teks menabrak kotak QR pada preset {$presetKey}");
                            }
                        }

                        if ($expect['resolved'] === 'micro_12x12') {
                            $this->assertSame(1, $xpath->query('//barcode:barcode')->length, 'micro_12x12 .lbxs wajib hanya 1 QR (tidak ganda)');
                            $this->assertSame(1, $xpath->query('//text:text')->length, 'micro_12x12 .lbxs wajib hanya 1 teks kode (tidak ganda)');
                            $this->assertStringContainsString('cellSize="0.8pt"', $labelXml);
                            $this->assertStringContainsString('weight="700"', $labelXml);
                        }

                        if ($expect['resolved'] === 'mini_12') {
                            $this->assertStringContainsString('cellSize="1.2pt"', $labelXml);
                            $this->assertStringContainsString('name="Segoe UI Black"', $labelXml);
                            $this->assertStringContainsString('weight="900"', $labelXml);
                            $this->assertStringContainsString('weight="400"', $labelXml);
                            $this->assertStringContainsString('weight="700"', $labelXml);
                        }

                        if ($expect['resolved'] === 'flag_12') {
                            $this->assertStringContainsString('LIPAT KABEL', $labelXml);
                            $this->assertStringNotContainsString('LIPAT DI KABEL', $labelXml);
                            $this->assertStringContainsString('horizontalAlignment="RIGHT"', $labelXml);
                            $this->assertStringContainsString('cellSize="1.2pt"', $labelXml);
                        }

                        if ($expect['resolved'] === 'medium_24') {
                            $this->assertStringNotContainsString('effect="OUTLINE"', $labelXml);
                            $this->assertStringContainsString('cellSize="1.6pt"', $labelXml);
                            $this->assertStringContainsString('version="3"', $labelXml);
                            $this->assertStringContainsString('changeVersionDrag="false"', $labelXml);
                            $this->assertStringContainsString('name="Segoe UI Black"', $labelXml);
                            $this->assertStringContainsString('weight="900"', $labelXml);
                            $this->assertStringContainsString('weight="400"', $labelXml);
                            $this->assertStringContainsString('weight="700"', $labelXml);
                            $this->assertStringContainsString('verticalAlignment="TOP"', $labelXml);
                            $this->assertStringNotContainsString('Katalog:', $labelXml);
                            $this->assertStringNotContainsString('Katalog:', $csvData);
                            // Saat show_location=0, mode 3 baris bersih identik web (tanpa F5 / S/N)
                            $this->assertStringNotContainsString('dbMergeFieldStyleName="F5"', $labelXml);
                        }

                        $propDom = new \DOMDocument;
                        $this->assertTrue($propDom->loadXML($propXml), "prop.xml .lbxs {$presetKey} tidak valid XML");
                    } finally {
                        @unlink($tmpLbxs);
                        @unlink($tmpInnerLbx);
                    }
                }

                // Opsi show_location=0 -> mode 3 baris bersih identik preview web (tanpa F5/Katalog, cellSize 1.6pt V3)
                $unitNoSn = AssetItem::create([
                    'asset_id' => $sensorAsset->id,
                    'nomor_seri_atau_qr' => 'TJKT-IOT-8803',
                    'serial_number_pabrik' => null,
                    'kondisi' => 'baik',
                    'status' => AssetItem::STATUS_AVAILABLE,
                    'location_id' => $gudang->id,
                    'storage_spot' => 'Box Sensor 3',
                ]);
                $tmpCleanLbxs = tempnam(sys_get_temp_dir(), 'ptouch_lbxs_clean_').'.lbxs';
                $tmpCleanInner = tempnam(sys_get_temp_dir(), 'ptouch_lbxs_clean_in_').'.lbx';
                try {
                    $cleanRes = $this->get('/print-qr/export-ptouch-lbxs?ids='.$unitNoSn->id.'&preset=medium_24&show_location=0');
                    $cleanRes->assertOk();
                    file_put_contents($tmpCleanLbxs, $cleanRes->getContent());

                    $zipClean = new \ZipArchive;
                    $this->assertTrue($zipClean->open($tmpCleanLbxs) === true);
                    $csvClean = (string) $zipClean->getFromName('Database.csv');
                    file_put_contents($tmpCleanInner, (string) $zipClean->getFromName('ptouch-tjkt-medium_24.lbx'));
                    $zipClean->close();

                    $innerClean = new \ZipArchive;
                    $this->assertTrue($innerClean->open($tmpCleanInner) === true);
                    $xmlClean = (string) $innerClean->getFromName('label.xml');
                    $innerClean->close();

                    $this->assertStringNotContainsString('effect="OUTLINE"', $xmlClean);
                    $this->assertStringNotContainsString('dbMergeFieldStyleName="F5"', $xmlClean);
                    $this->assertStringNotContainsString('Katalog:', $xmlClean);
                    $this->assertStringNotContainsString('Box Sensor 3', $xmlClean);
                    $this->assertStringContainsString('height="18pt"', $xmlClean);
                    $this->assertStringContainsString('cellSize="1.6pt"', $xmlClean);
                    $this->assertStringContainsString('version="3"', $xmlClean);
                    $this->assertStringContainsString('verticalAlignment="TOP"', $xmlClean);
                    $this->assertStringEndsWith(',""'."\r\n", $csvClean);
                } finally {
                    @unlink($tmpCleanLbxs);
                    @unlink($tmpCleanInner);
                    $unitNoSn->delete();
                }

                // Opsi show_location=1 menampilkan lokasi/rak di inner label.xml & Database.csv .lbxs
                $lbxsLocRes = $this->get('/print-qr/export-ptouch-lbxs?ids='.$unit->id.','.$unit2->id.'&preset=medium_24&show_location=1');
                $lbxsLocRes->assertOk();
                $tmpLbxsLoc = tempnam(sys_get_temp_dir(), 'ptouch_lbxs_loc_').'.lbxs';
                $tmpInnerLoc = tempnam(sys_get_temp_dir(), 'ptouch_lbxs_loc_in_').'.lbx';
                file_put_contents($tmpLbxsLoc, $lbxsLocRes->getContent());
                try {
                    $zip = new \ZipArchive;
                    $zip->open($tmpLbxsLoc);
                    $csvLoc = (string) $zip->getFromName('Database.csv');
                    file_put_contents($tmpInnerLoc, (string) $zip->getFromName('ptouch-tjkt-medium_24.lbx'));
                    $zip->close();

                    $innerZipLoc = new \ZipArchive;
                    $innerZipLoc->open($tmpInnerLoc);
                    $labelXmlLoc = (string) $innerZipLoc->getFromName('label.xml');
                    $innerZipLoc->close();

                    $this->assertTrue(str_contains($labelXmlLoc, 'Box Sensor 1') || str_contains($labelXmlLoc, 'Box Sensor 2'));
                    $this->assertStringContainsString('Box Sensor 1', $csvLoc);
                    $this->assertStringContainsString('Box Sensor 2', $csvLoc);
                } finally {
                    @unlink($tmpLbxsLoc);
                    @unlink($tmpInnerLoc);
                }

                // 6g. Paket ZIP (.lbx 1 stiker + data .xlsx + CARA-CETAK.txt) — Opsi A
                foreach ([
                    'micro_12x12' => ['preset' => 'micro_12x12', 'height' => '39.2pt'],
                    'mini_12' => ['preset' => 'mini_12', 'height' => '113.4pt'],
                    'flag_12' => ['preset' => 'flag_12', 'height' => '204.1pt'],
                    'medium_24' => ['preset' => 'medium_24', 'height' => '155.9pt'],
                    'detail_a4' => ['preset' => 'medium_24', 'height' => '155.9pt'],
                ] as $presetParam => $expect) {
                    $zipRes = $this->get('/print-qr/export-ptouch-zip?ids='.$unit->id.','.$unit2->id.'&preset='.$presetParam.'&show_location=0');
                    $zipRes->assertOk();
                    $zipRes->assertHeader('X-Content-Type-Options', 'nosniff');
                    $this->assertStringContainsString('application/zip', (string) $zipRes->headers->get('Content-Type'));
                    $this->assertStringContainsString('.zip', (string) $zipRes->headers->get('Content-Disposition'));

                    $tmpZip = tempnam(sys_get_temp_dir(), 'ptouch_pkg_test_').'.zip';
                    $tmpInnerLbx = tempnam(sys_get_temp_dir(), 'ptouch_inner_lbx_').'.lbx';
                    $tmpInnerXlsx = tempnam(sys_get_temp_dir(), 'ptouch_inner_xlsx_').'.xlsx';
                    file_put_contents($tmpZip, $zipRes->getContent());
                    try {
                        $outer = new \ZipArchive;
                        $this->assertTrue($outer->open($tmpZip) === true, "ZIP {$presetParam} gagal dibuka");

                        $lbxName = "template-{$expect['preset']}.lbx";
                        $xlsxName = "data-{$expect['preset']}.xlsx";
                        $innerLbxBytes = $outer->getFromName($lbxName);
                        $innerXlsxBytes = $outer->getFromName($xlsxName);
                        $readmeTxt = $outer->getFromName('CARA-CETAK.txt');
                        $outer->close();

                        $this->assertIsString($innerLbxBytes);
                        $this->assertIsString($innerXlsxBytes);
                        $this->assertIsString($readmeTxt);
                        $this->assertStringContainsString($lbxName, $readmeTxt);
                        $this->assertStringContainsString($xlsxName, $readmeTxt);

                        file_put_contents($tmpInnerLbx, $innerLbxBytes);
                        $innerLbxZip = new \ZipArchive;
                        $this->assertTrue($innerLbxZip->open($tmpInnerLbx) === true);
                        $innerLabelXml = (string) $innerLbxZip->getFromName('label.xml');
                        $innerPropXml = (string) $innerLbxZip->getFromName('prop.xml');
                        $innerLbxZip->close();

                        $this->assertStringContainsString('height="'.$expect['height'].'"', $innerLabelXml);
                        $this->assertStringContainsString('protocol="QRCODE"', $innerLabelXml);
                        $this->assertStringNotContainsString('Box Sensor 1', $innerLabelXml);

                        $dom = new \DOMDocument;
                        $this->assertTrue($dom->loadXML($innerLabelXml));
                        $xpath = new \DOMXPath($dom);
                        $xpath->registerNamespace('pt', \App\Services\PtouchLbxService::NS_PT);
                        $xpath->registerNamespace('text', \App\Services\PtouchLbxService::NS_TEXT);
                        foreach ($xpath->query('//text:text') as $textNode) {
                            $dataText = $xpath->query('./pt:data', $textNode)->item(0)?->textContent ?? '';
                            $charLen = (int) ($xpath->query('./text:stringItem', $textNode)->item(0)?->attributes?->getNamedItem('charLen')?->nodeValue ?? -1);
                            $this->assertSame(mb_strlen($dataText, 'UTF-8'), $charLen);
                        }
                        $propDom = new \DOMDocument;
                        $this->assertTrue($propDom->loadXML($innerPropXml));

                        file_put_contents($tmpInnerXlsx, $innerXlsxBytes);
                        $loadedXlsx = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpInnerXlsx);
                        $sheet = $loadedXlsx->getSheetByName('DATA_PTOUCH');
                        $this->assertNotNull($sheet);
                        $this->assertSame('QR_CODE', $sheet->getCell('A1')->getValue());
                        $this->assertSame('SHORT_CODE', $sheet->getCell('K1')->getValue());
                        $this->assertSame('META_INFO', $sheet->getCell('L1')->getValue());
                        $codesInSheet = [
                            (string) $sheet->getCell('A2')->getValue(),
                            (string) $sheet->getCell('A3')->getValue(),
                        ];
                        $this->assertContains('TJKT-IOT-8801', $codesInSheet);
                        $this->assertContains('TJKT-IOT-8802', $codesInSheet);
                        $this->assertSame("'=FormulaInject Test Sensor", $sheet->getCell('B2')->getValue());
                        $this->assertStringNotContainsString('Box Sensor', (string) $sheet->getCell('L2')->getValue());
                    } finally {
                        @unlink($tmpZip);
                        @unlink($tmpInnerLbx);
                        @unlink($tmpInnerXlsx);
                    }
                }

                // Opsi show_location=1 menampilkan lokasi di label.xml & META_INFO pada paket ZIP
                $zipLocRes = $this->get('/print-qr/export-ptouch-zip?ids='.$unit->id.','.$unit2->id.'&preset=medium_24&show_location=1');
                $zipLocRes->assertOk();
                $tmpZipLoc = tempnam(sys_get_temp_dir(), 'ptouch_pkg_loc_').'.zip';
                $tmpLbxInZip = tempnam(sys_get_temp_dir(), 'ptouch_pkg_loc_lbx_').'.lbx';
                $tmpXlsxInZip = tempnam(sys_get_temp_dir(), 'ptouch_pkg_loc_xlsx_').'.xlsx';
                file_put_contents($tmpZipLoc, $zipLocRes->getContent());
                try {
                    $outerLoc = new \ZipArchive;
                    $outerLoc->open($tmpZipLoc);
                    file_put_contents($tmpLbxInZip, (string) $outerLoc->getFromName('template-medium_24.lbx'));
                    file_put_contents($tmpXlsxInZip, (string) $outerLoc->getFromName('data-medium_24.xlsx'));
                    $outerLoc->close();

                    $lbxLoc = new \ZipArchive;
                    $lbxLoc->open($tmpLbxInZip);
                    $xmlLoc = (string) $lbxLoc->getFromName('label.xml');
                    $lbxLoc->close();
                    $this->assertTrue(str_contains($xmlLoc, 'Box Sensor 1') || str_contains($xmlLoc, 'Box Sensor 2'));

                    $sheetLoc = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpXlsxInZip)->getSheetByName('DATA_PTOUCH');
                    $this->assertStringContainsString('Box Sensor', (string) $sheetLoc->getCell('L2')->getValue());
                } finally {
                    @unlink($tmpZipLoc);
                    @unlink($tmpLbxInZip);
                    @unlink($tmpXlsxInZip);
                }
            } finally {
                $unit2->delete();
            }

            // 7. Borrower (users) wajib ditolak 403 untuk seluruh endpoint Export P-touch
            $this->flushSession();
            $this->actingAs($borrower)
                ->get('/print-qr/export-ptouch?ids=all')
                ->assertForbidden();
            $this->actingAs($borrower)
                ->get('/print-qr/export-ptouch-xlsx?ids=all')
                ->assertForbidden();
            $this->actingAs($borrower)
                ->get('/print-qr/export-ptouch-lbx?ids=all')
                ->assertForbidden();
            $this->actingAs($borrower)
                ->get('/print-qr/export-ptouch-lbxs?ids=all')
                ->assertForbidden();
            $this->actingAs($borrower)
                ->get('/print-qr/export-ptouch-zip?ids=all')
                ->assertForbidden();
        } finally {
            ActivityLog::whereIn('action', ['qr.printed', 'qr.ptouch_exported'])
                ->where('user_id', $kkk->id)
                ->delete();
            $unit->delete();
            $sensorAsset->delete();
            $kkk->delete();
            $borrower->delete();
        }
    }

    public function test_asset_catalog_omits_kegunaan_and_defaults_safely(): void
    {
        $kkk = User::updateOrCreate(
            ['email' => 'p25-nokeg-kkk@latekaje.test'],
            ['name' => 'KKK Uji Katalog', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );

        $netCategory = AssetCategory::where('code', 'NET')->firstOrFail();
        $asset = null;

        try {
            $asset = Asset::create([
                'category_id' => $netCategory->id,
                'kode_aset' => 'TJKT-NET-998',
                'nama_alat' => 'Router Uji Tanpa Kegunaan',
                'jenis' => $netCategory->name,
                'spesifikasi' => '5x Gigabit Ethernet',
            ]);

            $this->assertSame('umum', $asset->fresh()->kegunaan);

            $this->actingAs($kkk)
                ->get('/admin/assets/create')
                ->assertOk()
                ->assertDontSee('Kegunaan');

            $this->actingAs($kkk)
                ->get('/admin/assets')
                ->assertOk();
        } finally {
            $asset?->delete();
            $kkk->delete();
        }
    }
}
