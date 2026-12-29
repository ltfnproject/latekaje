<?php

namespace App\Services;

use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\DamageTicket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DamageTicketService
{
    /**
     * Buat Tiket Kerusakan / Servis baru dan otomatis karantina kondisi unit jika terkait AssetItem.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws ValidationException
     */
    public static function createTicket(array $payload, ?User $actor = null): DamageTicket
    {
        $actor ??= auth()->user();

        $assetItemId = isset($payload['asset_item_id']) && $payload['asset_item_id'] !== '' ? (int) $payload['asset_item_id'] : null;
        $bulkStockId = isset($payload['bulk_stock_id']) && $payload['bulk_stock_id'] !== '' ? (int) $payload['bulk_stock_id'] : null;
        $title = trim((string) ($payload['title'] ?? ''));
        $severity = in_array($payload['severity'] ?? '', [DamageTicket::SEVERITY_LOW, DamageTicket::SEVERITY_MEDIUM, DamageTicket::SEVERITY_HIGH], true)
            ? (string) $payload['severity']
            : DamageTicket::SEVERITY_LOW;

        if (! $assetItemId && ! $bulkStockId) {
            throw ValidationException::withMessages([
                'asset_item_id' => 'Pilih minimal satu Unit Fisik atau Wadah Massal yang bermasalah.',
            ]);
        }

        if ($title === '') {
            throw ValidationException::withMessages([
                'title' => 'Ringkasan kerusakan wajib diisi.',
            ]);
        }

        return DB::transaction(function () use ($payload, $actor, $assetItemId, $bulkStockId, $title, $severity): DamageTicket {
            $ticket = DamageTicket::create([
                'ticket_code' => AssetCodeGenerator::nextTicketCode(),
                'asset_item_id' => $assetItemId,
                'bulk_stock_id' => $bulkStockId,
                'loan_id' => isset($payload['loan_id']) && $payload['loan_id'] !== '' ? (int) $payload['loan_id'] : null,
                'loan_return_id' => isset($payload['loan_return_id']) && $payload['loan_return_id'] !== '' ? (int) $payload['loan_return_id'] : null,
                'severity' => $severity,
                'status' => DamageTicket::STATUS_REPORTED,
                'title' => $title,
                'description' => filled($payload['description'] ?? null) ? trim((string) $payload['description']) : null,
                'photo_path' => filled($payload['photo_path'] ?? null) ? (string) $payload['photo_path'] : null,
                'reported_by' => $actor?->id,
                'reported_at' => now(),
            ]);

            if ($assetItemId) {
                $unit = AssetItem::lockForUpdate()->find($assetItemId);
                if ($unit && $unit->status !== AssetItem::STATUS_RETIRED) {
                    $targetKondisi = $severity === DamageTicket::SEVERITY_HIGH ? 'rusak_total' : 'rusak';
                    $unit->update(['kondisi' => $targetKondisi]);
                }
            }

            $ticket->load(['assetItem.asset', 'bulkStock']);

            ActivityLogger::log(
                'ticket.created',
                "Membuka tiket kerusakan {$ticket->ticket_code} ({$ticket->targetLabel()}): {$ticket->title}",
                $ticket,
                [
                    'ticket_code' => $ticket->ticket_code,
                    'severity' => $severity,
                    'asset_item_id' => $assetItemId,
                    'bulk_stock_id' => $bulkStockId,
                    'loan_id' => $ticket->loan_id,
                ],
                $actor,
            );

            return $ticket;
        });
    }

    /**
     * Mulai pengerjaan servis oleh Toolman / teknisi.
     *
     * @throws ValidationException
     */
    public static function startService(DamageTicket $ticket, ?User $technician = null, ?string $diagnosis = null): DamageTicket
    {
        $technician ??= auth()->user();

        return DB::transaction(function () use ($ticket, $technician, $diagnosis): DamageTicket {
            /** @var DamageTicket $locked */
            $locked = DamageTicket::lockForUpdate()->findOrFail($ticket->id);

            if (! $locked->isOpen()) {
                throw ValidationException::withMessages([
                    'status' => 'Tiket kerusakan ini sudah ditutup.',
                ]);
            }

            $locked->update([
                'status' => DamageTicket::STATUS_IN_SERVICE,
                'assigned_to' => $technician?->id ?? $locked->assigned_to,
                'diagnosis' => filled($diagnosis) ? trim((string) $diagnosis) : $locked->diagnosis,
            ]);

            ActivityLogger::log(
                'ticket.service_started',
                "Memulai servis tiket {$locked->ticket_code} oleh ".($technician?->name ?? 'Petugas'),
                $locked,
                [
                    'ticket_code' => $locked->ticket_code,
                    'diagnosis' => $locked->diagnosis,
                ],
                $technician,
            );

            return $locked->fresh();
        });
    }

    /**
     * Selesaikan servis: kembalikan kondisi unit menjadi Baik (siap pakai kembali).
     *
     * @throws ValidationException
     */
    public static function resolveAsFixed(
        DamageTicket $ticket,
        string $resolutionNote,
        ?int $repairCost = null,
        ?User $actor = null,
    ): DamageTicket {
        $actor ??= auth()->user();
        $resolutionNote = trim($resolutionNote);

        if ($resolutionNote === '') {
            throw ValidationException::withMessages([
                'resolution_note' => 'Catatan tindakan perbaikan wajib diisi.',
            ]);
        }

        $resolvedActor = $actor ?? auth()->user();
        $safeRepairCost = ($resolvedActor === null || $resolvedActor->canViewFinancials())
            ? $repairCost
            : null;

        return DB::transaction(function () use ($ticket, $resolutionNote, $safeRepairCost, $actor): DamageTicket {
            /** @var DamageTicket $locked */
            $locked = DamageTicket::lockForUpdate()->findOrFail($ticket->id);

            if (! $locked->isOpen()) {
                throw ValidationException::withMessages([
                    'status' => 'Tiket kerusakan ini sudah ditutup.',
                ]);
            }

            $locked->update([
                'status' => DamageTicket::STATUS_RESOLVED,
                'assigned_to' => $locked->assigned_to ?? $actor?->id,
                'resolution_note' => $resolutionNote,
                'repair_cost' => $safeRepairCost !== null ? max(0, $safeRepairCost) : $locked->repair_cost,
                'resolved_at' => now(),
            ]);

            if ($locked->asset_item_id) {
                $unit = AssetItem::lockForUpdate()->find($locked->asset_item_id);
                if ($unit && $unit->status !== AssetItem::STATUS_RETIRED) {
                    $unit->update(['kondisi' => 'baik']);
                }
            }

            if ($locked->bulk_stock_id) {
                $bulk = BulkStock::lockForUpdate()->find($locked->bulk_stock_id);
                if ($bulk && (int) $bulk->damaged_qty > 0) {
                    $bulk->update([
                        'damaged_qty' => max(0, (int) $bulk->damaged_qty - 1),
                        'available_qty' => (int) $bulk->available_qty + 1,
                    ]);
                }
            }

            ActivityLogger::log(
                'ticket.resolved',
                "Menyelesaikan servis tiket {$locked->ticket_code} (unit kembali Baik): {$resolutionNote}",
                $locked,
                [
                    'ticket_code' => $locked->ticket_code,
                    'resolution_note' => $resolutionNote,
                    'repair_cost' => $locked->repair_cost,
                ],
                $actor,
            );

            return $locked->fresh();
        });
    }

    /**
     * Tandai barang tidak layak perbaiki -> Afkir (khusus KKK / Super Admin).
     *
     * @throws ValidationException
     */
    public static function markAsRetired(DamageTicket $ticket, string $resolutionNote, User $actor): DamageTicket
    {
        abort_unless($actor->is_active && in_array($actor->role, ['superadmin', 'admin'], true), 403, 'Hanya KKK atau Super Admin yang dapat menyetujui status Afkir.');

        $resolutionNote = trim($resolutionNote);
        if ($resolutionNote === '') {
            throw ValidationException::withMessages([
                'resolution_note' => 'Alasan afkir / hapus buku wajib diisi.',
            ]);
        }

        return DB::transaction(function () use ($ticket, $resolutionNote, $actor): DamageTicket {
            /** @var DamageTicket $locked */
            $locked = DamageTicket::lockForUpdate()->findOrFail($ticket->id);

            if (! $locked->isOpen()) {
                throw ValidationException::withMessages([
                    'status' => 'Tiket kerusakan ini sudah ditutup.',
                ]);
            }

            if ($locked->asset_item_id) {
                $unit = AssetItem::lockForUpdate()->find($locked->asset_item_id);
                if ($unit && $unit->status !== AssetItem::STATUS_RETIRED) {
                    AssetInstallationService::retire($unit, $resolutionNote);
                }
            }

            $locked->update([
                'status' => DamageTicket::STATUS_RETIRED,
                'assigned_to' => $locked->assigned_to ?? $actor->id,
                'resolution_note' => $resolutionNote,
                'resolved_at' => now(),
            ]);

            ActivityLogger::log(
                'ticket.retired',
                "Menyetujui Afkir melalui tiket {$locked->ticket_code}: {$resolutionNote}",
                $locked,
                [
                    'ticket_code' => $locked->ticket_code,
                    'resolution_note' => $resolutionNote,
                ],
                $actor,
            );

            return $locked->fresh();
        });
    }
}
