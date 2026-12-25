<?php

namespace App\Console\Commands;

use App\Services\DeviceAgentService;
use Illuminate\Console\Command;

class PruneDeviceAgentLogs extends Command
{
    protected $signature = 'device-agent:prune-logs {--days= : Override jumlah hari retensi detail log (default mengikuti setting agent_retention_days)}';

    protected $description = 'Kosongkan detail timeline, domains, dan usb_events pada sesi LATEKAJE Lab Agent yang melampaui masa retensi.';

    public function handle(): int
    {
        $daysOption = $this->option('days');
        $days = ($daysOption !== null && $daysOption !== '') ? max(1, (int) $daysOption) : null;

        $pruned = DeviceAgentService::pruneOldSessionDetails($days);

        $this->info("Berhasil membersihkan detail log pada {$pruned} sesi LATEKAJE Lab Agent.");

        return self::SUCCESS;
    }
}
