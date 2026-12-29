<?php

namespace Tests\Feature;

use App\Filament\Pages\DeviceMonitor;
use App\Filament\Pages\InventoryReports;
use App\Filament\Pages\ScanLookup;
use App\Filament\Resources\AssetItems\Pages\EditAssetItem;
use App\Filament\Resources\DamageTickets\Pages\EditDamageTicket;
use App\Filament\Resources\Procurements\Pages\EditProcurement;
use App\Filament\Resources\Procurements\Pages\ViewProcurement;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetItem;
use App\Models\DamageTicket;
use App\Models\Location;
use App\Models\Procurement;
use App\Models\ProcurementItem;
use App\Models\Setting;
use App\Models\User;
use App\Services\DamageTicketService;
use App\Services\GovernanceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SecurityAudit20261229Test extends TestCase
{
    use DatabaseTransactions;

    private function makeUser(string $role, bool $active = true): User
    {
        $suffix = strtolower(Str::random(6));

        return User::create([
            'name' => 'Audit '.strtoupper($role).' '.$suffix,
            'email' => "audit.{$role}.{$suffix}@smkw9jepara.sch.id",
            'password' => 'Password123!',
            'role' => $role,
            'is_active' => $active,
            'must_change_password' => false,
        ]);
    }

    public function test_toolman_snapshot_does_not_leak_private_tamper_wa_target(): void
    {
        $secretTarget = '62812999888777@s.whatsapp.net';
        Setting::set('agent_tamper_wa_target', $secretTarget);

        $staff = $this->makeUser('staff');
        $kkk = $this->makeUser('admin');

        // Toolman tidak boleh menerima settingTamperWaTarget di Livewire snapshot
        $this->actingAs($staff);
        $staffPage = $this->get('/admin/device-monitor')->assertOk();
        $staffPage->assertDontSee($secretTarget, false);

        Livewire::test(DeviceMonitor::class)
            ->assertSet('settingTamperWaTarget', '');

        // KKK (admin) tetap melihatnya secara normal
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($kkk);
        Livewire::test(DeviceMonitor::class)
            ->assertSet('settingTamperWaTarget', $secretTarget);
    }

    public function test_edit_forms_do_not_leak_purchase_price_or_repair_cost_in_livewire_snapshot_for_non_financial_roles(): void
    {
        $staff = $this->makeUser('staff');
        $kkk = $this->makeUser('admin');
        $location = Location::firstOrCreate(['key' => 'lab_tjkt'], ['label' => 'Lab TJKT']);
        $cat = AssetCategory::where('code', 'NET')->firstOrFail();

        $suffix = strtoupper(Str::random(6));
        $asset = Asset::create([
            'category_id' => $cat->id,
            'kode_aset' => 'TJKT-AUD-'.$suffix,
            'nama_alat' => 'Switch Audit '.$suffix,
            'jenis' => 'Jaringan',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'stok' => 1,
        ]);

        $secretPrice = 9876543;
        $secretRepairCost = 4321987;

        $unit = AssetItem::create([
            'asset_id' => $asset->id,
            'location_id' => $location->id,
            'nomor_seri_atau_qr' => 'TJKT-AUD-'.random_int(10000, 99999).$suffix,
            'kondisi' => 'rusak',
            'status' => AssetItem::STATUS_AVAILABLE,
            'purchase_price' => $secretPrice,
        ]);

        $ticket = DamageTicket::create([
            'ticket_code' => 'SRVS-2026-'.random_int(1000, 9999),
            'asset_item_id' => $unit->id,
            'title' => 'Port 3 mati',
            'severity' => DamageTicket::SEVERITY_MEDIUM,
            'status' => DamageTicket::STATUS_IN_SERVICE,
            'repair_cost' => $secretRepairCost,
            'reported_by' => $kkk->id,
            'reported_at' => now(),
        ]);

        // 1. EditAssetItem untuk Toolman tidak membocorkan purchase_price di HTML/Livewire snapshot
        $this->actingAs($staff);
        $this->get('/admin/asset-items/'.$unit->id.'/edit')
            ->assertOk()
            ->assertDontSee((string) $secretPrice, false);

        // 2. EditDamageTicket untuk Toolman tidak membocorkan repair_cost di HTML/Livewire snapshot
        $this->get('/admin/damage-tickets/'.$ticket->id.'/edit')
            ->assertOk()
            ->assertDontSee((string) $secretRepairCost, false);

        // 3. DamageTicketService::resolveAsFixed mengabaikan repair_cost jika actor = Toolman
        DamageTicketService::resolveAsFixed($ticket, 'Ganti port LAN', 999999, $staff);
        $this->assertSame($secretRepairCost, (int) $ticket->fresh()->repair_cost);

        // 4. Procurement edit & view saat Delegasi Toolman ON: unit_price tidak bocor ke snapshot Toolman
        GovernanceService::setToolmanDelegation(true, 24);
        $procurement = Procurement::create([
            'batch_code' => 'BM-AUD-'.$suffix,
            'entry_type' => Procurement::TYPE_NEW,
            'received_at' => now()->format('Y-m-d'),
            'vendor' => 'Vendor Audit',
            'created_by' => $kkk->id,
        ]);
        ProcurementItem::create([
            'procurement_id' => $procurement->id,
            'asset_id' => $asset->id,
            'location_id' => $location->id,
            'quantity' => 1,
            'unit_price' => 7654321,
            'initial_condition' => 'baik',
            'initial_status' => AssetItem::STATUS_AVAILABLE,
        ]);

        $this->actingAs($staff);
        $this->get('/admin/procurements/'.$procurement->id.'/edit')
            ->assertOk()
            ->assertDontSee('7654321', false);

        // 5. Toolman dengan Delegasi ON tidak bisa memanggil aksi rollbackGeneration / cancelAndDelete
        Livewire::test(EditProcurement::class, ['record' => $procurement->getRouteKey()])
            ->assertActionHidden('cancelAndDelete');

        Livewire::test(ViewProcurement::class, ['record' => $procurement->getRouteKey()])
            ->assertActionHidden('cancelAndDelete');

        // 6. KKK (admin) tetap melihat harga normal di EditAssetItem & EditDamageTicket
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($kkk);
        Livewire::test(EditAssetItem::class, ['record' => $unit->getRouteKey()])
            ->assertSet('data.purchase_price', $secretPrice);
        Livewire::test(EditDamageTicket::class, ['record' => $ticket->getRouteKey()])
            ->assertSet('data.repair_cost', $secretRepairCost);
    }

    public function test_livewire_page_guards_block_unauthorized_or_inactive_users(): void
    {
        $assistant = $this->makeUser('assistant');
        $inactive = $this->makeUser('staff', false);

        // 1. Assistant ditolak 403 pada mount InventoryReports
        $this->actingAs($assistant);
        Livewire::test(InventoryReports::class)->assertForbidden();

        // 2. User nonaktif ditolak 403 pada mount ScanLookup
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($inactive);
        Livewire::test(ScanLookup::class)->assertForbidden();

        // 3. Simulasi deaktivasi akun di tengah sesi (sudah mount lalu dinonaktifkan) -> call lookupCode ditolak 403
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $activeStaff = $this->makeUser('staff', true);
        $this->actingAs($activeStaff);

        $scanComponent = Livewire::test(ScanLookup::class)->assertOk();
        $activeStaff->update(['is_active' => false]);
        $activeStaff->refresh();
        $this->actingAs($activeStaff);

        $scanComponent->call('lookupCode', 'TJKT-NET-0001')->assertForbidden();

        // 4. Simulasi deaktivasi akun di tengah sesi pada InventoryReports -> call setTab ditolak 403
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $activeStaff2 = $this->makeUser('staff', true);
        $this->actingAs($activeStaff2);

        $repComponent = Livewire::test(InventoryReports::class)->assertOk();
        $activeStaff2->update(['is_active' => false]);
        $activeStaff2->refresh();
        $this->actingAs($activeStaff2);

        $repComponent->call('setTab', 'kir')->assertForbidden();
    }
}
