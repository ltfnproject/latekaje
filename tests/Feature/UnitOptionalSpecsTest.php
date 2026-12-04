<?php

namespace Tests\Feature;

use App\Filament\Pages\ScanLookup;
use App\Filament\Resources\AssetItems\Pages\CreateAssetItem;
use App\Filament\Resources\AssetItems\Pages\EditAssetItem;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetItem;
use App\Models\Group;
use App\Models\Location;
use App\Models\Member;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class UnitOptionalSpecsTest extends TestCase
{
    public function test_default_new_unit_has_optional_specs_disabled_and_hidden_in_scan_lookup(): void
    {
        $admin = User::where('role', 'superadmin')->firstOrFail();
        $location = Location::firstOrFail();
        $category = AssetCategory::firstOrFail();

        $asset = Asset::create([
            'category_id' => $category->id,
            'kode_aset' => 'TJKT-TST-OPT01',
            'nama_alat' => 'MikroTik RB941 Uji Default',
            'jenis' => 'Router',
            'spesifikasi' => '4x Fast Ethernet, WiFi 2.4GHz',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'kegunaan' => 'umum',
        ]);

        $unit = null;

        try {
            $this->actingAs($admin);

            Livewire::test(CreateAssetItem::class)
                ->fillForm([
                    'asset_id' => $asset->id,
                    'nomor_seri_atau_qr' => 'TJKT-TST-DEF01',
                    'serial_number_pabrik' => 'SN-DEF-941',
                    'jumlah' => 1,
                    'status' => AssetItem::STATUS_AVAILABLE,
                    'kondisi' => 'baik',
                    'location_id' => $location->id,
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            $unit = AssetItem::where('nomor_seri_atau_qr', 'TJKT-TST-DEF01')->firstOrFail();

            $this->assertFalse($unit->isExtraSpecsEnabled());
            $this->assertFalse($unit->isExtraSpecActive(AssetItem::EXTRA_FIELD_MAC));
            $this->assertFalse($unit->isExtraSpecActive(AssetItem::EXTRA_FIELD_TECHNICAL_NOTE));
            $this->assertSame([], $unit->activeExtraSpecs());
            $this->assertNull($unit->mac_address);

            Livewire::test(ScanLookup::class)
                ->call('lookupCode', 'TJKT-TST-DEF01')
                ->assertSet('result.kind', 'unit')
                ->assertSet('result.extra_specs', [])
                ->assertDontSeeHtml('<span class="lk-about-meta-label">MAC Address</span>')
                ->assertDontSeeHtml('class="lk-tech-note"');
        } finally {
            $unit?->delete();
            $asset->delete();
        }
    }

    public function test_mac_address_normalization_supports_common_formats_and_rejects_invalid(): void
    {
        $this->assertSame('AA:BB:CC:DD:EE:FF', AssetItem::normalizeMacAddress('aa:bb:cc:dd:ee:ff'));
        $this->assertSame('AA:BB:CC:DD:EE:FF', AssetItem::normalizeMacAddress('AA-BB-CC-DD-EE-FF'));
        $this->assertSame('AA:BB:CC:DD:EE:FF', AssetItem::normalizeMacAddress('aabb.ccdd.eeff'));
        $this->assertSame('AA:BB:CC:DD:EE:FF', AssetItem::normalizeMacAddress('aabbccddeeff'));
        $this->assertSame('AA:BB:CC:DD:EE:FF', AssetItem::normalizeMacAddress('  aa bb cc dd ee ff  '));

        $this->assertNull(AssetItem::normalizeMacAddress(null));
        $this->assertNull(AssetItem::normalizeMacAddress(''));
        $this->assertNull(AssetItem::normalizeMacAddress('   '));
        $this->assertNull(AssetItem::normalizeMacAddress('GG:BB:CC:DD:EE:FF'));
        $this->assertNull(AssetItem::normalizeMacAddress('AA:BB:CC:DD:EE'));
        $this->assertNull(AssetItem::normalizeMacAddress('TJKT-NET-0001'));

        $admin = User::where('role', 'superadmin')->firstOrFail();
        $location = Location::firstOrFail();
        $category = AssetCategory::firstOrFail();

        $asset = Asset::create([
            'category_id' => $category->id,
            'kode_aset' => 'TJKT-TST-OPT02',
            'nama_alat' => 'Switch Uji Validasi MAC',
            'jenis' => 'Switch',
            'spesifikasi' => '8-Port Gigabit',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'kegunaan' => 'umum',
        ]);

        $unit = AssetItem::create([
            'asset_id' => $asset->id,
            'nomor_seri_atau_qr' => 'TJKT-TST-VAL01',
            'status' => AssetItem::STATUS_AVAILABLE,
            'kondisi' => 'baik',
            'location_id' => $location->id,
        ]);

        try {
            $this->actingAs($admin);

            Livewire::test(EditAssetItem::class, ['record' => $unit->getRouteKey()])
                ->fillForm([
                    'extra_specs' => [
                        'enabled' => true,
                        'active_fields' => [AssetItem::EXTRA_FIELD_MAC],
                    ],
                    'mac_address' => 'INVALID-MAC-99',
                ])
                ->call('save')
                ->assertHasFormErrors(['mac_address']);

            $unit->refresh();
            $this->assertNull($unit->mac_address);
        } finally {
            $unit->delete();
            $asset->delete();
        }
    }

    public function test_activating_mac_only_note_only_and_both_displays_for_staff_and_borrower_and_skips_mac_on_batch_create(): void
    {
        $staff = User::updateOrCreate(
            ['email' => 'optspec-staff@smkw9jepara.sch.id'],
            [
                'name' => 'Toolman Uji Spek',
                'code' => 'OPTSTF01',
                'password' => 'secret1234',
                'role' => 'staff',
                'is_active' => true,
                'must_change_password' => false,
            ],
        );

        Group::firstOrCreate(['key' => 'xi_tjkt_a'], ['label' => 'XI TJKT A']);
        $studentMember = Member::updateOrCreate(
            ['code' => 'OPTSTU01'],
            [
                'name' => 'Siswa Uji Spek',
                'group' => 'XI TJKT A',
                'member_type' => Member::TYPE_STUDENT,
                'birth_date' => '2009-02-10',
                'aktif' => true,
            ],
        );
        $borrower = User::updateOrCreate(
            ['email' => 'optstu01@smkw9jepara.sch.id'],
            [
                'name' => 'Siswa Uji Spek',
                'code' => 'OPTSTU01',
                'member_id' => $studentMember->id,
                'password' => '10022009',
                'role' => 'users',
                'is_active' => true,
                'must_change_password' => false,
            ],
        );

        $location = Location::firstOrFail();
        $category = AssetCategory::firstOrFail();

        $asset = Asset::create([
            'category_id' => $category->id,
            'kode_aset' => 'TJKT-TST-OPT03',
            'nama_alat' => 'MikroTik RB750Gr3 Uji Spek',
            'jenis' => 'Router',
            'spesifikasi' => '5x Gigabit Ethernet hEX',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'kegunaan' => 'umum',
        ]);

        $createdUnits = collect();

        try {
            $this->actingAs($staff);

            // 1. Create 1 unit with MAC Address ONLY
            Livewire::test(CreateAssetItem::class)
                ->fillForm([
                    'asset_id' => $asset->id,
                    'nomor_seri_atau_qr' => 'TJKT-TST-MAC01',
                    'jumlah' => 1,
                    'status' => AssetItem::STATUS_AVAILABLE,
                    'kondisi' => 'baik',
                    'location_id' => $location->id,
                    'extra_specs' => [
                        'enabled' => true,
                        'active_fields' => [AssetItem::EXTRA_FIELD_MAC],
                    ],
                    'mac_address' => 'd4-ca-6d-11-22-33',
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            $unitMacOnly = AssetItem::where('nomor_seri_atau_qr', 'TJKT-TST-MAC01')->firstOrFail();
            $createdUnits->push($unitMacOnly);

            $this->assertSame('D4:CA:6D:11:22:33', $unitMacOnly->mac_address);
            $this->assertSame(['mac_address' => 'D4:CA:6D:11:22:33'], $unitMacOnly->activeExtraSpecs());

            Livewire::test(ScanLookup::class)
                ->call('lookupCode', 'TJKT-TST-MAC01')
                ->assertSet('result.extra_specs', ['mac_address' => 'D4:CA:6D:11:22:33'])
                ->assertSeeHtml('<span class="lk-about-meta-label">MAC Address</span>')
                ->assertSee('D4:CA:6D:11:22:33')
                ->assertDontSeeHtml('class="lk-tech-note"');

            // 2. Edit unit -> Catatan Teknis ONLY (MAC unchecked -> MAC data preserved in DB but hidden)
            Livewire::test(EditAssetItem::class, ['record' => $unitMacOnly->getRouteKey()])
                ->fillForm([
                    'extra_specs' => [
                        'enabled' => true,
                        'active_fields' => [AssetItem::EXTRA_FIELD_TECHNICAL_NOTE],
                        'technical_note' => "Port Ether4 rusak, pakai Ether1-3.\nWajib adaptor <24V> 1.2A",
                    ],
                ])
                ->call('save')
                ->assertHasNoFormErrors();

            $unitMacOnly->refresh();
            $this->assertSame('D4:CA:6D:11:22:33', $unitMacOnly->mac_address, 'MAC lama tetap aman di DB saat hanya di-uncheck');
            $this->assertSame(
                ['technical_note' => "Port Ether4 rusak, pakai Ether1-3.\nWajib adaptor <24V> 1.2A"],
                $unitMacOnly->activeExtraSpecs()
            );

            Livewire::test(ScanLookup::class)
                ->call('lookupCode', 'TJKT-TST-MAC01')
                ->assertDontSeeHtml('<span class="lk-about-meta-label">MAC Address</span>')
                ->assertSeeHtml('class="lk-tech-note"')
                ->assertSee('Port Ether4 rusak, pakai Ether1-3.')
                ->assertSeeHtml('&lt;24V&gt;');

            // 3. Edit unit -> Activate BOTH MAC & Technical Note
            Livewire::test(EditAssetItem::class, ['record' => $unitMacOnly->getRouteKey()])
                ->fillForm([
                    'extra_specs' => [
                        'enabled' => true,
                        'active_fields' => [AssetItem::EXTRA_FIELD_MAC, AssetItem::EXTRA_FIELD_TECHNICAL_NOTE],
                        'technical_note' => "Port Ether4 rusak, pakai Ether1-3.\nWajib adaptor 24V 1.2A",
                    ],
                    'mac_address' => 'd4ca.6d11.2233',
                ])
                ->call('save')
                ->assertHasNoFormErrors();

            // Verify visible for Staff
            Livewire::test(ScanLookup::class)
                ->call('lookupCode', 'TJKT-TST-MAC01')
                ->assertSet('result.extra_specs.mac_address', 'D4:CA:6D:11:22:33')
                ->assertSee('D4:CA:6D:11:22:33')
                ->assertSee('Port Ether4 rusak, pakai Ether1-3.');

            // Verify also visible for Borrower (Siswa / users)
            $this->flushSession();
            $this->actingAs($borrower);

            Livewire::test(ScanLookup::class)
                ->call('lookupCode', 'TJKT-TST-MAC01')
                ->assertSet('result.kind', 'unit')
                ->assertSet('result.extra_specs.mac_address', 'D4:CA:6D:11:22:33')
                ->assertSee('D4:CA:6D:11:22:33')
                ->assertSee('Port Ether4 rusak, pakai Ether1-3.');

            // 4. Batch create (>1 unit) must NOT duplicate MAC Address across units, while technical_note applies
            $this->flushSession();
            $this->actingAs($staff);

            Livewire::test(CreateAssetItem::class)
                ->fillForm([
                    'asset_id' => $asset->id,
                    'nomor_seri_atau_qr' => 'TJKT-TST-BCH01',
                    'sn_manual' => "TJKT-TST-BCH01\nTJKT-TST-BCH02",
                    'jumlah' => 2,
                    'status' => AssetItem::STATUS_AVAILABLE,
                    'kondisi' => 'baik',
                    'location_id' => $location->id,
                    'extra_specs' => [
                        'enabled' => true,
                        'active_fields' => [AssetItem::EXTRA_FIELD_MAC, AssetItem::EXTRA_FIELD_TECHNICAL_NOTE],
                        'technical_note' => 'Batch RouterOS v7 standar lab',
                    ],
                    'mac_address' => '11:22:33:44:55:66',
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            $batchUnits = AssetItem::whereIn('nomor_seri_atau_qr', ['TJKT-TST-BCH01', 'TJKT-TST-BCH02'])->get();
            $createdUnits = $createdUnits->merge($batchUnits);
            $this->assertCount(2, $batchUnits);

            foreach ($batchUnits as $bu) {
                $this->assertNull($bu->mac_address, 'MAC tidak boleh diduplikasi pada pembuatan massal');
                $this->assertFalse($bu->isExtraSpecActive(AssetItem::EXTRA_FIELD_MAC));
                $this->assertTrue($bu->isExtraSpecActive(AssetItem::EXTRA_FIELD_TECHNICAL_NOTE));
                $this->assertSame(['technical_note' => 'Batch RouterOS v7 standar lab'], $bu->activeExtraSpecs());
            }
        } finally {
            foreach ($createdUnits as $u) {
                $u->delete();
            }
            $asset->delete();
            $borrower->delete();
            $studentMember->delete();
            $staff->delete();
        }
    }

    public function test_toggling_master_switch_off_hides_specs_blocks_mac_scan_and_preserves_data_when_reenabled(): void
    {
        $admin = User::where('role', 'superadmin')->firstOrFail();
        $location = Location::firstOrFail();
        $category = AssetCategory::firstOrFail();

        $asset = Asset::create([
            'category_id' => $category->id,
            'kode_aset' => 'TJKT-TST-OPT04',
            'nama_alat' => 'AP UniFi Uji Toggle',
            'jenis' => 'Access Point',
            'spesifikasi' => 'Dual-Band AC',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'kegunaan' => 'umum',
        ]);

        $unit = AssetItem::create([
            'asset_id' => $asset->id,
            'nomor_seri_atau_qr' => 'TJKT-TST-TGL01',
            'status' => AssetItem::STATUS_AVAILABLE,
            'kondisi' => 'baik',
            'location_id' => $location->id,
            'mac_address' => '00:11:22:AA:BB:CC',
            'extra_specs' => [
                'enabled' => true,
                'active_fields' => [AssetItem::EXTRA_FIELD_MAC, AssetItem::EXTRA_FIELD_TECHNICAL_NOTE],
                'technical_note' => 'Reset lewat tombol 10 detik, PoE 24V pasif',
            ],
        ]);

        try {
            $this->actingAs($admin);

            // Turn OFF master toggle via EditAssetItem
            Livewire::test(EditAssetItem::class, ['record' => $unit->getRouteKey()])
                ->fillForm([
                    'extra_specs' => [
                        'enabled' => false,
                    ],
                ])
                ->call('save')
                ->assertHasNoFormErrors();

            $unit->refresh();
            $this->assertFalse($unit->isExtraSpecsEnabled());
            $this->assertSame([], $unit->activeExtraSpecs());
            // Data preserved safely in DB
            $this->assertSame('00:11:22:AA:BB:CC', $unit->mac_address);
            $this->assertSame('Reset lewat tombol 10 detik, PoE 24V pasif', $unit->extra_specs['technical_note'] ?? null);
            $this->assertSame([AssetItem::EXTRA_FIELD_MAC, AssetItem::EXTRA_FIELD_TECHNICAL_NOTE], $unit->extra_specs['active_fields'] ?? null);

            // Scan by QR -> specs must NOT display
            Livewire::test(ScanLookup::class)
                ->call('lookupCode', 'TJKT-TST-TGL01')
                ->assertSet('result.kind', 'unit')
                ->assertSet('result.extra_specs', [])
                ->assertDontSeeHtml('<span class="lk-about-meta-label">MAC Address</span>')
                ->assertDontSeeHtml('class="lk-tech-note"');

            // Scan by MAC barcode -> MUST NOT find unit when OFF
            Livewire::test(ScanLookup::class)
                ->call('lookupCode', '00:11:22:AA:BB:CC')
                ->assertSet('result', null)
                ->assertSee('tidak ditemukan');

            // Re-open EditAssetItem and flip master toggle back ON -> saved data must remain intact!
            Livewire::test(EditAssetItem::class, ['record' => $unit->getRouteKey()])
                ->fillForm([
                    'extra_specs' => [
                        'enabled' => true,
                    ],
                ])
                ->call('save')
                ->assertHasNoFormErrors();

            $unit->refresh();
            $this->assertTrue($unit->isExtraSpecsEnabled());
            $this->assertSame([
                'mac_address' => '00:11:22:AA:BB:CC',
                'technical_note' => 'Reset lewat tombol 10 detik, PoE 24V pasif',
            ], $unit->activeExtraSpecs());

            // Now scanning by MAC finds it again and renders both
            Livewire::test(ScanLookup::class)
                ->call('lookupCode', '001122aabbcc')
                ->assertSet('result.code', 'TJKT-TST-TGL01')
                ->assertSee('00:11:22:AA:BB:CC')
                ->assertSee('Reset lewat tombol 10 detik, PoE 24V pasif');
        } finally {
            $unit->delete();
            $asset->delete();
        }
    }

    public function test_scan_lookup_matches_active_mac_in_all_common_formats_without_breaking_qr_or_sn(): void
    {
        $admin = User::where('role', 'superadmin')->firstOrFail();
        $location = Location::firstOrFail();
        $category = AssetCategory::firstOrFail();

        $asset = Asset::create([
            'category_id' => $category->id,
            'kode_aset' => 'TJKT-TST-OPT05',
            'nama_alat' => 'ONT Huawei Uji Scan MAC',
            'jenis' => 'ONT',
            'spesifikasi' => 'GPON 4 Port',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'kegunaan' => 'umum',
        ]);

        $unit = AssetItem::create([
            'asset_id' => $asset->id,
            'nomor_seri_atau_qr' => 'TJKT-FO-9955',
            'serial_number_pabrik' => 'HWTC99887766',
            'status' => AssetItem::STATUS_AVAILABLE,
            'kondisi' => 'baik',
            'location_id' => $location->id,
            'mac_address' => 'aa-bb-cc-dd-ee-ff', // auto-normalized on saving
            'extra_specs' => [
                'enabled' => true,
                'active_fields' => [AssetItem::EXTRA_FIELD_MAC],
            ],
        ]);

        try {
            $this->assertSame('AA:BB:CC:DD:EE:FF', $unit->mac_address);
            $this->actingAs($admin);

            // 1. Plain 12-hex
            Livewire::test(ScanLookup::class)
                ->call('lookupCode', 'AABBCCDDEEFF')
                ->assertSet('result.code', 'TJKT-FO-9955')
                ->assertSet('result.extra_specs.mac_address', 'AA:BB:CC:DD:EE:FF');

            // 2. Hyphen-separated lowercase
            Livewire::test(ScanLookup::class)
                ->call('lookupCode', 'aa-bb-cc-dd-ee-ff')
                ->assertSet('result.code', 'TJKT-FO-9955');

            // 3. Colon-separated uppercase
            Livewire::test(ScanLookup::class)
                ->call('lookupCode', 'AA:BB:CC:DD:EE:FF')
                ->assertSet('result.code', 'TJKT-FO-9955');

            // 4. Dot-separated Cisco format
            Livewire::test(ScanLookup::class)
                ->call('lookupCode', 'aabb.ccdd.eeff')
                ->assertSet('result.code', 'TJKT-FO-9955');

            // 5. Existing QR full, short code (without TJKT-), and factory S/N remain intact
            Livewire::test(ScanLookup::class)
                ->call('lookupCode', 'TJKT-FO-9955')
                ->assertSet('result.code', 'TJKT-FO-9955');

            Livewire::test(ScanLookup::class)
                ->call('lookupCode', 'FO-9955')
                ->assertSet('result.code', 'TJKT-FO-9955');

            Livewire::test(ScanLookup::class)
                ->call('lookupCode', 'HWTC99887766')
                ->assertSet('result.code', 'TJKT-FO-9955');
        } finally {
            $unit->delete();
            $asset->delete();
        }
    }
}
