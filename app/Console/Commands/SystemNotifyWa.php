<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Services\ActivityLogger;
use App\Services\GowaClient;
use App\Services\MetaWhatsAppClient;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class SystemNotifyWa extends Command
{
    protected $signature = 'system:notify-wa
        {message : Pesan notifikasi yang akan dikirim}
        {--title=ALERT SISTEM LATEKAJE : Judul singkat alert}
        {--target= : Override nomor/JID tujuan (opsional)}';

    protected $description = 'Kirim notifikasi/alert sistem ke WhatsApp menggunakan konfigurasi Setting aktif (GOWA / Meta Cloud API).';

    public function handle(): int
    {
        if (! Setting::boolean('gowa_enabled')) {
            $this->warn('Notifikasi WhatsApp sedang nonaktif di Setting.');

            return self::FAILURE;
        }

        $message = trim((string) $this->argument('message'));
        $title = trim((string) $this->option('title')) ?: 'ALERT SISTEM LATEKAJE';
        $overrideTarget = trim((string) $this->option('target'));
        $provider = trim((string) Setting::get('wa_provider', 'gowa')) ?: 'gowa';

        $timestampWib = Carbon::now('Asia/Jakarta')->format('d M Y H:i').' WIB';
        $fullText = "[{$title}]\n{$timestampWib}\n\n{$message}";

        if ($provider === 'meta') {
            return $this->sendViaMeta($title, $message, $timestampWib, $fullText, $overrideTarget);
        }

        if ($provider === 'gowa') {
            return $this->sendViaGowa($title, $message, $fullText, $overrideTarget);
        }

        $this->error("Provider WhatsApp tidak dikenali: {$provider}");

        return self::FAILURE;
    }

    private function sendViaGowa(string $title, string $message, string $fullText, string $overrideTarget): int
    {
        $baseUrl = trim((string) Setting::get('gowa_base_url', ''));
        $target = $overrideTarget !== ''
            ? $overrideTarget
            : trim((string) Setting::get('gowa_target', ''));

        if ($baseUrl === '' || $target === '') {
            $this->error('Konfigurasi GOWA belum lengkap (base URL atau nomor/JID tujuan kosong).');

            return self::FAILURE;
        }

        $res = GowaClient::fromSettings()->sendMessage($target, $fullText);
        $ok = (bool) ($res['ok'] ?? false);

        ActivityLogger::log(
            'system.wa_alert',
            $ok
                ? "Alert sistem terkirim via GOWA ke {$target}: {$title}"
                : "Gagal mengirim alert sistem via GOWA ke {$target}: {$title}",
            null,
            [
                'provider' => 'gowa',
                'title' => $title,
                'target' => $target,
                'ok' => $ok,
                'status' => (int) ($res['status'] ?? 0),
                'sent_count' => $ok ? 1 : 0,
                'failed_count' => $ok ? 0 : 1,
                'message_excerpt' => mb_substr($message, 0, 160),
            ],
        );

        if ($ok) {
            $this->info("[gowa] Alert terkirim ke {$target}.");

            return self::SUCCESS;
        }

        $this->error('[gowa] Gagal mengirim alert ke '.$target.': '.($res['body'] ?? 'unknown error'));

        return self::FAILURE;
    }

    private function sendViaMeta(
        string $title,
        string $message,
        string $timestampWib,
        string $fullText,
        string $overrideTarget,
    ): int {
        $rawTargets = $overrideTarget !== ''
            ? $overrideTarget
            : (string) Setting::get('wa_meta_target', '');

        $parsed = MetaWhatsAppClient::parseTargets($rawTargets);
        $targets = $parsed['valid'];

        foreach ($parsed['rejected'] as $badTarget) {
            $this->warn("[meta] Tujuan tidak valid dilewati: {$badTarget}");
        }

        if ($targets === []) {
            $this->error('Tidak ada nomor tujuan Meta WhatsApp yang valid.');

            return self::FAILURE;
        }

        $client = MetaWhatsAppClient::fromSettings();
        $mode = trim((string) Setting::get('wa_meta_message_mode', 'template')) ?: 'template';
        $templateName = trim((string) Setting::get('wa_meta_template_name', ''));
        $templateLang = trim((string) Setting::get('wa_meta_template_lang', 'id')) ?: 'id';
        $hasParams = Setting::boolean('wa_meta_template_has_params', true);

        $useTemplate = $mode !== 'text' && $templateName !== '';
        $templateParams = ($useTemplate && $hasParams)
            ? [
                MetaWhatsAppClient::sanitizeTemplateParam($timestampWib, 120),
                MetaWhatsAppClient::sanitizeTemplateParam($title, 120),
                MetaWhatsAppClient::sanitizeTemplateParam($message, 900),
            ]
            : [];

        $sentCount = 0;
        $failedCount = 0;
        $statuses = [];

        foreach ($targets as $phone) {
            $res = $useTemplate
                ? $client->sendTemplate($phone, $templateName, $templateLang, $templateParams)
                : $client->sendText($phone, $fullText);

            $ok = (bool) ($res['ok'] ?? false);
            $statuses[$phone] = (int) ($res['status'] ?? 0);

            if ($ok) {
                $sentCount++;
                $this->info("[meta] Alert terkirim ke {$phone}.");
            } else {
                $failedCount++;
                $this->error("[meta] Gagal mengirim alert ke {$phone}: ".($res['body'] ?? 'unknown error'));
            }
        }

        $anySent = $sentCount > 0;
        $effectiveMode = $useTemplate ? 'template' : 'text';

        ActivityLogger::log(
            'system.wa_alert',
            $anySent
                ? "Alert sistem terkirim via Meta ({$sentCount}/".count($targets)."): {$title}"
                : "Gagal mengirim alert sistem via Meta (0/".count($targets)."): {$title}",
            null,
            [
                'provider' => 'meta',
                'mode' => $effectiveMode,
                'title' => $title,
                'targets' => $targets,
                'rejected_targets' => $parsed['rejected'],
                'statuses' => $statuses,
                'ok' => $anySent,
                'sent_count' => $sentCount,
                'failed_count' => $failedCount,
                'message_excerpt' => mb_substr($message, 0, 160),
            ],
        );

        return $anySent ? self::SUCCESS : self::FAILURE;
    }
}
