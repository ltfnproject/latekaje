<?php

namespace Tests\Feature;

use App\Filament\Pages\NotificationSettings;
use App\Models\ActivityLog;
use App\Models\RecapLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\MetaWhatsAppClient;
use App\Services\RecapService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class WhatsAppMetaCloudTest extends TestCase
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

    private function createUserWithRole(string $role, string $suffix): User
    {
        return User::create([
            'name' => "User {$role} {$suffix}",
            'email' => "wa-meta-{$role}-{$suffix}@smkw9jepara.sch.id",
            'code' => '99'.substr(md5($role.$suffix), 0, 6),
            'password' => 'P@ssw0rdUji99!',
            'role' => $role,
            'is_active' => true,
            'must_change_password' => false,
        ]);
    }

    public function test_meta_access_token_is_encrypted_at_rest_and_never_leaked_to_activity_logs(): void
    {
        $kkk = $this->createUserWithRole('admin', 'enc');
        $secretToken = 'EAAGSuperSecretMetaSystemToken9988776655';

        $this->actingAs($kkk);

        Livewire::test(NotificationSettings::class)
            ->set('form.gowa_enabled', true)
            ->set('form.wa_provider', 'meta')
            ->set('form.wa_meta_phone_number_id', '109876543210987')
            ->set('form.wa_meta_api_version', 'v21.0')
            ->set('form.wa_meta_access_token', $secretToken)
            ->set('form.wa_meta_target', '081234567890')
            ->set('form.wa_meta_message_mode', 'template')
            ->set('form.wa_meta_template_name', 'rekap_inventaris_tjkt')
            ->set('form.wa_meta_template_lang', 'id')
            ->set('form.wa_meta_template_has_params', true)
            ->call('save');

        $rawDbValue = (string) DB::table('settings')->where('key', 'wa_meta_access_token')->value('value');

        $this->assertNotEmpty($rawDbValue);
        $this->assertStringStartsWith('enc::', $rawDbValue);
        $this->assertStringNotContainsString($secretToken, $rawDbValue);
        $this->assertSame($secretToken, Setting::get('wa_meta_access_token'));

        $latestLog = ActivityLog::query()
            ->where('action', 'settings.updated')
            ->latest('id')
            ->first();

        $this->assertNotNull($latestLog);
        $serializedProps = json_encode($latestLog->properties);
        $this->assertIsString($serializedProps);
        $this->assertStringNotContainsString($secretToken, $serializedProps);
        $this->assertStringNotContainsString($secretToken, (string) $latestLog->description);
    }

    public function test_strict_validation_rejects_illegal_api_version_phone_number_id_and_group_jids(): void
    {
        Http::fake();

        $this->assertTrue(MetaWhatsAppClient::isValidApiVersion('v21.0'));
        $this->assertTrue(MetaWhatsAppClient::isValidApiVersion('v22.1'));
        $this->assertFalse(MetaWhatsAppClient::isValidApiVersion('../v21.0'));
        $this->assertFalse(MetaWhatsAppClient::isValidApiVersion('https://evil.example/v21.0'));
        $this->assertFalse(MetaWhatsAppClient::isValidApiVersion('21.0'));

        $this->assertTrue(MetaWhatsAppClient::isValidPhoneNumberId('109876543210987'));
        $this->assertFalse(MetaWhatsAppClient::isValidPhoneNumberId('1234'));
        $this->assertFalse(MetaWhatsAppClient::isValidPhoneNumberId('10987/../../evil'));
        $this->assertFalse(MetaWhatsAppClient::isValidPhoneNumberId('+6281234567890'));

        // Client menolak kredensial traversal & JID grup tanpa melakukan HTTP request keluar
        $badVersionClient = new MetaWhatsAppClient('109876543210987', 'EAAGToken', '../v21.0');
        $this->assertFalse($badVersionClient->checkConnection()['ok']);

        $badPhoneIdClient = new MetaWhatsAppClient('10987/../admin', 'EAAGToken', 'v21.0');
        $this->assertFalse($badPhoneIdClient->checkConnection()['ok']);

        $validClient = new MetaWhatsAppClient('109876543210987', 'EAAGToken', 'v21.0');
        $groupTextRes = $validClient->sendText('120363012345678901@g.us', 'Halo grup');
        $groupTplRes = $validClient->sendTemplate('120363012345678901@g.us', 'hello_world', 'en_US');

        $this->assertFalse($groupTextRes['ok']);
        $this->assertStringContainsString('@g.us', $groupTextRes['body']);
        $this->assertFalse($groupTplRes['ok']);
        $this->assertStringContainsString('@g.us', $groupTplRes['body']);
        Http::assertNothingSent();

        // Livewire save() menolak api_version & phone_number_id ilegal dan tidak menyimpannya ke DB
        $kkk = $this->createUserWithRole('admin', 'val');
        $this->actingAs($kkk);

        Setting::set('wa_meta_api_version', 'v21.0');
        Setting::set('wa_meta_phone_number_id', '111222333444');

        Livewire::test(NotificationSettings::class)
            ->set('form.wa_meta_api_version', '../evil')
            ->call('save');

        $this->assertSame('v21.0', Setting::get('wa_meta_api_version'));

        Livewire::test(NotificationSettings::class)
            ->set('form.wa_meta_api_version', 'v21.0')
            ->set('form.wa_meta_phone_number_id', '12345/../../hack')
            ->call('save');

        $this->assertSame('111222333444', Setting::get('wa_meta_phone_number_id'));
    }

    public function test_phone_normalization_multi_target_parsing_and_template_param_sanitization(): void
    {
        $this->assertSame('6281234567890', MetaWhatsAppClient::normalizePhone('0812-3456-7890'));
        $this->assertSame('6285711223344', MetaWhatsAppClient::normalizePhone('+62 857 1122 3344'));
        $this->assertNull(MetaWhatsAppClient::normalizePhone('1203630998877@g.us'));
        $this->assertNull(MetaWhatsAppClient::normalizePhone('12345'));

        $parsed = MetaWhatsAppClient::parseTargets("0812-3456-7890, +6285711223344; 6281234567890\n1203630998877@g.us, 0812");
        $this->assertSame(['6281234567890', '6285711223344'], $parsed['valid']);
        $this->assertSame(['1203630998877@g.us', '0812'], $parsed['rejected']);

        $dirty = "Baris Satu\r\nBaris Dua\nBaris Tiga\t\tdengan      enam spasi";
        $sanitized = MetaWhatsAppClient::sanitizeTemplateParam($dirty, 900);

        $this->assertStringNotContainsString("\n", $sanitized);
        $this->assertStringNotContainsString("\r", $sanitized);
        $this->assertStringNotContainsString("\t", $sanitized);
        $this->assertDoesNotMatchRegularExpression('/ {2,}/', $sanitized);
        $this->assertSame('Baris Satu | Baris Dua | Baris Tiga dengan enam spasi', $sanitized);

        $truncated = MetaWhatsAppClient::sanitizeTemplateParam(str_repeat('A', 50), 20);
        $this->assertLessThanOrEqual(20, mb_strlen($truncated));
    }

    public function test_check_connection_send_template_and_send_text_send_exact_graph_api_payloads(): void
    {
        Http::fake([
            'https://graph.facebook.com/v21.0/109876543210987*' => function (Request $request) {
                if ($request->method() === 'GET') {
                    return Http::response([
                        'verified_name' => 'SMK Walisongo TJKT',
                        'display_phone_number' => '+62 812-0000-9999',
                        'quality_rating' => 'GREEN',
                    ], 200);
                }

                return Http::response([
                    'messaging_product' => 'whatsapp',
                    'messages' => [['id' => 'wamid.HBgNNjI4MTIzNDU2Nzg5MA==']],
                ], 200);
            },
        ]);

        $client = new MetaWhatsAppClient('109876543210987', 'EAAGBearerSecret123', 'v21.0');

        // 1. checkConnection()
        $conn = $client->checkConnection();
        $this->assertTrue($conn['ok']);
        $this->assertSame(200, $conn['status']);
        $this->assertStringContainsString('SMK Walisongo TJKT', $conn['body']);
        $this->assertStringContainsString('GREEN', $conn['body']);

        // 2. sendTemplate() dengan 3 parameter (termasuk teks kotor multiline)
        $tplWithParams = $client->sendTemplate(
            '081234567890',
            'rekap_inventaris_tjkt',
            'id',
            ['09 Des 2026 16:00 WIB', '2 unit', "1. TJKT-NET-0001\n   Budi     Santoso"]
        );
        $this->assertTrue($tplWithParams['ok']);

        // 3. sendTemplate() tanpa parameter (misal hello_world bawaan Meta -> tanpa key components)
        $tplNoParams = $client->sendTemplate('6285799887766', 'hello_world', 'en_US', []);
        $this->assertTrue($tplNoParams['ok']);

        // 4. sendText()
        $txtRes = $client->sendText('081399998888', 'Halo tes LATEKAJE v4');
        $this->assertTrue($txtRes['ok']);

        // 5. Uji tombol Livewire testMetaWa() & sendTestWa() oleh KKK
        $kkk = $this->createUserWithRole('admin', 'livewire-meta');
        $this->flushSession();
        $this->actingAs($kkk);

        Livewire::test(NotificationSettings::class)
            ->set('form.gowa_enabled', true)
            ->set('form.wa_provider', 'meta')
            ->set('form.wa_meta_phone_number_id', '109876543210987')
            ->set('form.wa_meta_api_version', 'v21.0')
            ->set('form.wa_meta_access_token', 'EAAGBearerSecret123')
            ->set('form.wa_meta_target', '081234567890')
            ->set('form.wa_meta_message_mode', 'template')
            ->set('form.wa_meta_template_name', 'hello_world')
            ->set('form.wa_meta_template_lang', 'en_US')
            ->set('form.wa_meta_template_has_params', false)
            ->call('testMetaWa')
            ->assertSet('metaTest', fn (string $val): bool => str_contains($val, 'SMK Walisongo TJKT'))
            ->call('sendTestWa')
            ->assertSet('metaTest', fn (string $val): bool => str_contains($val, '6281234567890'));

        Http::assertSentCount(6);

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'GET'
                && $request->url() === 'https://graph.facebook.com/v21.0/109876543210987?fields=display_phone_number,verified_name,quality_rating'
                && $request->hasHeader('Authorization', 'Bearer EAAGBearerSecret123');
        });

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST' || $request->url() !== 'https://graph.facebook.com/v21.0/109876543210987/messages') {
                return false;
            }
            $data = $request->data();
            if (($data['type'] ?? '') !== 'template' || ($data['template']['name'] ?? '') !== 'rekap_inventaris_tjkt') {
                return false;
            }
            $params = $data['template']['components'][0]['parameters'] ?? [];

            return $request->hasHeader('Authorization', 'Bearer EAAGBearerSecret123')
                && $data['messaging_product'] === 'whatsapp'
                && $data['recipient_type'] === 'individual'
                && $data['to'] === '6281234567890'
                && count($params) === 3
                && $params[2]['text'] === '1. TJKT-NET-0001 | Budi Santoso';
        });

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST' || $request->url() !== 'https://graph.facebook.com/v21.0/109876543210987/messages') {
                return false;
            }
            $data = $request->data();

            return ($data['type'] ?? '') === 'template'
                && ($data['template']['name'] ?? '') === 'hello_world'
                && ($data['template']['language']['code'] ?? '') === 'en_US'
                && $data['to'] === '6285799887766'
                && ! array_key_exists('components', $data['template']);
        });

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST' || $request->url() !== 'https://graph.facebook.com/v21.0/109876543210987/messages') {
                return false;
            }
            $data = $request->data();

            return ($data['type'] ?? '') === 'text'
                && $data['to'] === '6281399998888'
                && ($data['text']['preview_url'] ?? null) === false
                && ($data['text']['body'] ?? '') === 'Halo tes LATEKAJE v4';
        });
    }

    public function test_recap_service_dual_mode_dispatches_to_meta_multi_numbers_or_legacy_gowa(): void
    {
        config(['latekaje.safe_url_allowed_hosts' => ['gowa.smkw9.test']]);

        Http::fake([
            'https://graph.facebook.com/v21.0/109876543210987/messages' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.META123']],
            ], 200),
            'https://gowa.smkw9.test/send/message' => Http::response([
                'code' => 'SUCCESS',
                'message' => 'Message sent',
            ], 200),
        ]);

        // Mode 1: Meta Cloud API dengan 2 nomor tujuan
        Setting::set('gowa_enabled', '1');
        Setting::set('wa_provider', 'meta');
        Setting::set('wa_meta_phone_number_id', '109876543210987');
        Setting::set('wa_meta_api_version', 'v21.0');
        Setting::set('wa_meta_access_token', 'EAAGMetaRecapToken');
        Setting::set('wa_meta_target', '081211112222, 6285733334444');
        Setting::set('wa_meta_message_mode', 'template');
        Setting::set('wa_meta_template_name', 'rekap_inventaris_tjkt');
        Setting::set('wa_meta_template_lang', 'id');
        Setting::set('wa_meta_template_has_params', '1');
        Setting::set('webhook_enabled', '0');

        $metaResult = RecapService::sendNow();

        $this->assertArrayHasKey('wa_meta', $metaResult['channels']);
        $this->assertSame(
            2,
            RecapLog::query()
                ->where('channel', 'wa_meta')
                ->where('status', 'ok')
                ->whereIn('target', ['6281211112222', '6285733334444'])
                ->count()
        );

        // Mode 2: Kembali ke GOWA — 100% kompatibel dengan alur lama
        Setting::set('wa_provider', 'gowa');
        Setting::set('gowa_base_url', 'https://gowa.smkw9.test');
        Setting::set('gowa_target', '120363011223344@g.us');

        $gowaResult = RecapService::sendNow();

        $this->assertArrayHasKey('gowa', $gowaResult['channels']);
        $this->assertSame(
            1,
            RecapLog::query()
                ->where('channel', 'gowa')
                ->where('status', 'ok')
                ->where('target', '120363011223344@g.us')
                ->count()
        );
    }

    public function test_unauthorized_roles_are_blocked_with_403_from_notification_settings_actions(): void
    {
        Http::fake();

        $unauthorizedRoles = [
            'users' => $this->createUserWithRole('users', 'neg'),
            'staff' => $this->createUserWithRole('staff', 'neg'),
            'assistant' => $this->createUserWithRole('assistant', 'neg'),
        ];

        foreach ($unauthorizedRoles as $role => $user) {
            $this->flushSession();
            $this->actingAs($user);

            // HTTP GET /admin/setting harus 403
            $this->get('/admin/setting')->assertForbidden();

            // mount() pada komponen Livewire harus 403
            Livewire::test(NotificationSettings::class)->assertForbidden();

            // Pemanggilan langsung method publik pada instance komponen juga harus lempar 403
            $page = app(NotificationSettings::class);
            foreach (['save', 'testMetaWa', 'sendTestWa'] as $method) {
                try {
                    $page->{$method}();
                    $this->fail("Role {$role} seharusnya ditolak 403 saat memanggil NotificationSettings::{$method}()");
                } catch (HttpException $e) {
                    $this->assertSame(403, $e->getStatusCode());
                }
            }
        }

        Http::assertNothingSent();
    }
}
