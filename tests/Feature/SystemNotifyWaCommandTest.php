<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Setting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SystemNotifyWaCommandTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    public function test_command_fails_without_http_request_when_whatsapp_is_disabled(): void
    {
        Http::fake();

        Setting::set('gowa_enabled', '0');
        Setting::set('wa_provider', 'gowa');
        Setting::set('gowa_base_url', 'https://gowa.smkw9.test');
        Setting::set('gowa_target', '120363011223344@g.us');

        $this->artisan('system:notify-wa', ['message' => 'Backup gagal'])
            ->expectsOutputToContain('nonaktif')
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_command_sends_alert_via_gowa_and_logs_activity(): void
    {
        config(['latekaje.safe_url_allowed_hosts' => ['gowa.smkw9.test']]);

        Http::fake([
            'https://gowa.smkw9.test/send/message' => Http::response([
                'code' => 'SUCCESS',
                'message' => 'Message sent',
            ], 200),
        ]);

        Setting::set('gowa_enabled', '1');
        Setting::set('wa_provider', 'gowa');
        Setting::set('gowa_base_url', 'https://gowa.smkw9.test');
        Setting::set('gowa_target', '120363011223344@g.us');
        Setting::set('gowa_device_id', 'device-tjkt');

        $this->artisan('system:notify-wa', [
            'message' => 'Backup DB malam gagal: gzip integrity check failed.',
            '--title' => 'BACKUP GAGAL VPS',
        ])
            ->expectsOutputToContain('120363011223344@g.us')
            ->assertExitCode(0);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $data = $request->data();

            return $request->method() === 'POST'
                && $request->url() === 'https://gowa.smkw9.test/send/message'
                && $request->hasHeader('X-Device-Id', 'device-tjkt')
                && ($data['phone'] ?? '') === '120363011223344@g.us'
                && str_contains((string) ($data['message'] ?? ''), '[BACKUP GAGAL VPS]')
                && str_contains((string) ($data['message'] ?? ''), 'Backup DB malam gagal: gzip integrity check failed.')
                && str_contains((string) ($data['message'] ?? ''), 'WIB');
        });

        $log = ActivityLog::query()
            ->where('action', 'system.wa_alert')
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame('gowa', $log->properties['provider'] ?? null);
        $this->assertTrue((bool) ($log->properties['ok'] ?? false));
        $this->assertSame('120363011223344@g.us', $log->properties['target'] ?? null);
    }

    public function test_command_sends_sanitized_three_param_template_via_meta_cloud_api(): void
    {
        $secretToken = 'EAAGMetaAlertSecretToken12345';

        Http::fake([
            'https://graph.facebook.com/v21.0/109876543210987/messages' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.SYSALERT1']],
            ], 200),
        ]);

        Setting::set('gowa_enabled', '1');
        Setting::set('wa_provider', 'meta');
        Setting::set('wa_meta_phone_number_id', '109876543210987');
        Setting::set('wa_meta_api_version', 'v21.0');
        Setting::set('wa_meta_access_token', $secretToken);
        Setting::set('wa_meta_target', '081234567890');
        Setting::set('wa_meta_message_mode', 'template');
        Setting::set('wa_meta_template_name', 'rekap_inventaris_tjkt');
        Setting::set('wa_meta_template_lang', 'id');
        Setting::set('wa_meta_template_has_params', '1');

        $this->artisan('system:notify-wa', [
            'message' => "Baris 1 backup gagal\nBaris 2 cek disk VPS\r\n   detail tambahan",
            '--title' => "ALERT BACKUP\nVPS",
        ])->assertExitCode(0);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($secretToken): bool {
            $data = $request->data();
            $params = $data['template']['components'][0]['parameters'] ?? [];

            if (count($params) !== 3) {
                return false;
            }

            foreach ($params as $param) {
                $val = (string) ($param['text'] ?? '');
                if (str_contains($val, "\n") || str_contains($val, "\r") || str_contains($val, "\t")) {
                    return false;
                }
            }

            return $request->method() === 'POST'
                && $request->url() === 'https://graph.facebook.com/v21.0/109876543210987/messages'
                && $request->hasHeader('Authorization', 'Bearer '.$secretToken)
                && ($data['type'] ?? '') === 'template'
                && ($data['to'] ?? '') === '6281234567890'
                && ($data['template']['name'] ?? '') === 'rekap_inventaris_tjkt'
                && ($data['template']['language']['code'] ?? '') === 'id'
                && str_contains((string) $params[0]['text'], 'WIB')
                && $params[1]['text'] === 'ALERT BACKUP | VPS'
                && $params[2]['text'] === 'Baris 1 backup gagal | Baris 2 cek disk VPS | detail tambahan';
        });

        $log = ActivityLog::query()
            ->where('action', 'system.wa_alert')
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame('meta', $log->properties['provider'] ?? null);
        $this->assertSame('template', $log->properties['mode'] ?? null);
        $this->assertStringNotContainsString($secretToken, (string) json_encode($log->properties));
    }

    public function test_command_sends_text_message_via_meta_cloud_api_in_text_mode(): void
    {
        Http::fake([
            'https://graph.facebook.com/v21.0/109876543210987/messages' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.SYSTEXT1']],
            ], 200),
        ]);

        Setting::set('gowa_enabled', '1');
        Setting::set('wa_provider', 'meta');
        Setting::set('wa_meta_phone_number_id', '109876543210987');
        Setting::set('wa_meta_api_version', 'v21.0');
        Setting::set('wa_meta_access_token', 'EAAGTextModeToken');
        Setting::set('wa_meta_target', '6285711112222');
        Setting::set('wa_meta_message_mode', 'text');

        $this->artisan('system:notify-wa', [
            'message' => 'Disk VPS hampir penuh (92%).',
            '--title' => 'ALERT DISK VPS',
        ])->assertExitCode(0);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $data = $request->data();

            return $request->method() === 'POST'
                && $request->url() === 'https://graph.facebook.com/v21.0/109876543210987/messages'
                && ($data['type'] ?? '') === 'text'
                && ($data['to'] ?? '') === '6285711112222'
                && str_contains((string) ($data['text']['body'] ?? ''), '[ALERT DISK VPS]')
                && str_contains((string) ($data['text']['body'] ?? ''), 'Disk VPS hampir penuh (92%).');
        });
    }

    public function test_target_option_overrides_default_target_for_both_gowa_and_meta(): void
    {
        config(['latekaje.safe_url_allowed_hosts' => ['gowa.smkw9.test']]);

        Http::fake([
            'https://gowa.smkw9.test/send/message' => Http::response([
                'code' => 'SUCCESS',
                'message' => 'Message sent',
            ], 200),
            'https://graph.facebook.com/v21.0/109876543210987/messages' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.OVERRIDE1']],
            ], 200),
        ]);

        // GOWA override
        Setting::set('gowa_enabled', '1');
        Setting::set('wa_provider', 'gowa');
        Setting::set('gowa_base_url', 'https://gowa.smkw9.test');
        Setting::set('gowa_target', '120363000000000@g.us');

        $this->artisan('system:notify-wa', [
            'message' => 'Uji override GOWA',
            '--target' => '081900001111',
        ])->assertExitCode(0);

        // Meta override (multi-nomor)
        Setting::set('wa_provider', 'meta');
        Setting::set('wa_meta_phone_number_id', '109876543210987');
        Setting::set('wa_meta_api_version', 'v21.0');
        Setting::set('wa_meta_access_token', 'EAAGOverrideToken');
        Setting::set('wa_meta_target', '6281111111111');
        Setting::set('wa_meta_message_mode', 'text');

        $this->artisan('system:notify-wa', [
            'message' => 'Uji override Meta',
            '--target' => '082200003333, 6285700004444',
        ])->assertExitCode(0);

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://gowa.smkw9.test/send/message'
            && ($r->data()['phone'] ?? '') === '6281900001111');
        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://graph.facebook.com/v21.0/109876543210987/messages'
            && ($r->data()['to'] ?? '') === '6282200003333');
        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://graph.facebook.com/v21.0/109876543210987/messages'
            && ($r->data()['to'] ?? '') === '6285700004444');
    }
}
