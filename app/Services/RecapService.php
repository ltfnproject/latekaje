<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\RecapLog;
use App\Models\Setting;
use Illuminate\Support\Carbon;

class RecapService
{
    /** Daftar pinjaman aktif (belum kembali), terlama dulu. */
    public static function unreturned(): array
    {
        $now = Carbon::now();

        return Loan::query()
            ->with(['assetItem.asset', 'items'])
            ->where('status', Loan::STATUS_ACTIVE)
            ->where(function ($q) use ($now): void {
                // Pinjaman harian selalu masuk rekap; PJBL hanya masuk alarm saat mendekati (H-1) / melewati jatuh tempo
                $q->where('loan_type', '!=', Loan::TYPE_LONG_TERM)
                    ->orWhereNull('loan_type')
                    ->orWhere(function ($pjbl) use ($now): void {
                        $pjbl->where('loan_type', Loan::TYPE_LONG_TERM)
                            ->whereNotNull('due_at')
                            ->where('due_at', '<=', $now->copy()->addDay());
                    });
            })
            ->orderBy('tanggal_pinjam')
            ->get()
            ->map(fn (Loan $loan) => [
                'loan_id' => $loan->id,
                'qr' => $loan->primaryCodeLabel(),
                'alat' => $loan->itemsSummary(),
                'loan_type' => $loan->loanTypeLabel(),
                'borrower' => $loan->borrower_name,
                'group' => $loan->group,
                'tanggal_pinjam' => $loan->tanggal_pinjam,
                'hari' => $loan->tanggal_pinjam ? max(0, (int) floor($loan->tanggal_pinjam->diffInDays($now))) : 0,
                'durasi' => Loan::formatDuration($loan->tanggal_pinjam, $now),
            ])
            ->all();
    }

    public static function formatWa(array $items): string
    {
        $now = Carbon::now()->locale(app()->getLocale());
        $lines = [];
        $lines[] = __('recap.wa_title');
        $lines[] = $now->translatedFormat('l, d M Y H:i').' '.__('recap.wa_datetime_suffix');
        $lines[] = __('recap.wa_total', ['count' => count($items)]);
        $lines[] = '';

        foreach ($items as $i => $it) {
            $tgl = $it['tanggal_pinjam'] ? Carbon::parse($it['tanggal_pinjam'])->translatedFormat('d M H:i') : '-';
            $lama = $it['durasi'] ?? ($it['hari'] === 0 ? __('recap.wa_today') : __('recap.wa_days_ago', ['count' => $it['hari']]));
            $lines[] = ($i + 1).'. '.$it['qr'].' ('.$it['alat'].')';
            $lines[] = '   '.$it['borrower'].' — '.$it['group'];
            $lines[] = '   '.__('recap.wa_borrowed_line', ['lama' => $lama, 'tgl' => $tgl]);
        }

        if ($items === []) {
            $lines[] = __('recap.wa_all_returned');
        }

        return implode("\n", $lines);
    }

    /**
     * Hasilkan 3 parameter bersih (bebas newline/tab/>4 spasi) untuk Template WhatsApp Cloud API Meta:
     * - {{1}} Tanggal & jam WIB (d M Y H:i WIB)
     * - {{2}} Jumlah unit belum kembali (cth: 3 unit / 0 unit)
     * - {{3}} Ringkasan 1 baris daftar alat & peminjam dipisah '; '
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{0: string, 1: string, 2: string}
     */
    public static function formatMetaTemplateParams(array $items): array
    {
        $now = Carbon::now()->timezone('Asia/Jakarta')->locale(app()->getLocale());
        $paramDate = $now->translatedFormat('d M Y H:i').' '.__('recap.wa_datetime_suffix');
        $paramCount = __('recap.meta_unit_count', ['count' => count($items)]);

        if ($items === []) {
            $summaryRaw = __('recap.wa_all_returned');
        } else {
            $entries = [];
            foreach ($items as $i => $it) {
                $borrowerLabel = trim((string) ($it['borrower'] ?? '-'));
                $groupLabel = trim((string) ($it['group'] ?? ''));
                if ($groupLabel !== '') {
                    $borrowerLabel .= ' / '.$groupLabel;
                }

                $entries[] = ($i + 1).'. '.($it['qr'] ?? '-').' ('.($it['alat'] ?? '-').' - '.$borrowerLabel.')';
            }
            $summaryRaw = implode('; ', $entries);
        }

        return [
            MetaWhatsAppClient::sanitizeTemplateParam($paramDate, 120),
            MetaWhatsAppClient::sanitizeTemplateParam($paramCount, 60),
            MetaWhatsAppClient::sanitizeTemplateParam($summaryRaw, 900),
        ];
    }

    /**
     * Kirim rekap ke kanal yang aktif. Return ringkasan per kanal.
     */
    public static function sendNow(): array
    {
        $items = self::unreturned();
        $out = [];

        if (Setting::boolean('gowa_enabled')) {
            $provider = (string) Setting::get('wa_provider', 'gowa');

            if ($provider === 'meta') {
                $rawTargets = trim((string) Setting::get('wa_meta_target', ''));
                if ($rawTargets !== '') {
                    $parsed = MetaWhatsAppClient::parseTargets($rawTargets);
                    $client = MetaWhatsAppClient::fromSettings();
                    $mode = (string) Setting::get('wa_meta_message_mode', 'template');
                    $templateName = trim((string) Setting::get('wa_meta_template_name', ''));
                    $templateLang = trim((string) Setting::get('wa_meta_template_lang', 'id')) ?: 'id';
                    $hasParams = Setting::boolean('wa_meta_template_has_params', true);
                    $templateParams = ($mode !== 'text' && $hasParams)
                        ? self::formatMetaTemplateParams($items)
                        : [];
                    $textBody = $mode === 'text' ? self::formatWa($items) : '';

                    $summaries = [];

                    foreach ($parsed['rejected'] as $badTarget) {
                        $reason = __('recap.meta_invalid_target', ['target' => $badTarget]);
                        RecapLog::create([
                            'channel' => 'wa_meta',
                            'target' => $badTarget,
                            'total' => count($items),
                            'status' => 'fail',
                            'response' => '0: '.$reason,
                        ]);
                        $summaries[] = __('recap.gowa_send_fail', ['body' => $reason]);
                    }

                    foreach ($parsed['valid'] as $phone) {
                        $res = $mode === 'text'
                            ? $client->sendText($phone, $textBody)
                            : $client->sendTemplate($phone, $templateName, $templateLang, $templateParams);

                        RecapLog::create([
                            'channel' => 'wa_meta',
                            'target' => $phone,
                            'total' => count($items),
                            'status' => $res['ok'] ? 'ok' : 'fail',
                            'response' => $res['status'].': '.$res['body'],
                        ]);

                        $summaries[] = $res['ok']
                            ? __('recap.gowa_sent_to', ['target' => $phone])
                            : __('recap.gowa_send_fail', ['body' => $phone.' — '.$res['body']]);
                    }

                    if ($summaries !== []) {
                        $out['wa_meta'] = implode('; ', $summaries);
                    }
                }
            } elseif (Setting::get('gowa_base_url') && Setting::get('gowa_target')) {
                $target = (string) Setting::get('gowa_target');
                $res = GowaClient::fromSettings()->sendMessage($target, self::formatWa($items));
                RecapLog::create([
                    'channel' => 'gowa',
                    'target' => $target,
                    'total' => count($items),
                    'status' => $res['ok'] ? 'ok' : 'fail',
                    'response' => $res['status'].': '.$res['body'],
                ]);
                $out['gowa'] = $res['ok']
                    ? __('recap.gowa_sent_to', ['target' => $target])
                    : __('recap.gowa_send_fail', ['body' => $res['body']]);
            }
        }

        if (Setting::boolean('webhook_enabled') && Setting::get('webhook_url')) {
            $url = (string) Setting::get('webhook_url');
            $res = WebhookClient::post($url, [
                'event' => 'recap.unreturned',
                'generated_at' => Carbon::now()->toDateTimeString(),
                'total' => count($items),
                'items' => $items,
            ]);
            RecapLog::create([
                'channel' => 'webhook',
                'target' => $url,
                'total' => count($items),
                'status' => $res['ok'] ? 'ok' : 'fail',
                'response' => $res['status'].': '.$res['body'],
            ]);
            $out['webhook'] = $res['ok']
                ? __('recap.webhook_sent')
                : __('recap.webhook_send_fail', ['status' => $res['status'], 'body' => $res['body']]);
        }

        if ($out === []) {
            $out['info'] = __('recap.no_channel');
        }

        return ['total' => count($items), 'channels' => $out];
    }
}
