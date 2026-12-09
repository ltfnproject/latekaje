<?php

namespace App\Filament\Pages;

use App\Models\RecapLog;
use App\Models\Setting;
use App\Services\ActivityLogger;
use App\Services\GovernanceService;
use App\Services\GowaClient;
use App\Services\MetaWhatsAppClient;
use App\Services\RecapService;
use App\Services\WebhookClient;
use App\Support\SafeUrl;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class NotificationSettings extends Page
{
    private const ALLOWED_KEYS = [
        'app_locale',
        'recap_enabled',
        'recap_time',
        'gowa_enabled',
        'wa_provider',
        'gowa_base_url',
        'gowa_device_id',
        'gowa_user',
        'gowa_pass',
        'gowa_target',
        'gowa_relay_url',
        'gowa_relay_secret',
        'wa_meta_phone_number_id',
        'wa_meta_access_token',
        'wa_meta_api_version',
        'wa_meta_target',
        'wa_meta_message_mode',
        'wa_meta_template_name',
        'wa_meta_template_lang',
        'wa_meta_template_has_params',
        'webhook_enabled',
        'webhook_url',
        'webhook_auth',
        'webhook_secret',
        'webhook_user',
        'webhook_pass',
    ];

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    public static function getNavigationLabel(): string
    {
        return __('settings.nav_label');
    }

    protected static ?string $slug = 'setting';

    public function getTitle(): string | \Illuminate\Contracts\Support\Htmlable
    {
        return __('settings.title');
    }

    protected static ?int $navigationSort = 31;

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('common.nav_group_system');
    }

    protected string $view = 'filament.pages.notification-settings';

    public array $form = [];

    public string $gowaTest = '';

    public string $metaTest = '';

    public string $webhookTest = '';

    public string $testTarget = '';

    public string $apiTest = '';

    public string $newTokenName = '';

    public ?string $newTokenPlain = null;

    public string $maintenanceMessage = '';

    public int $delegationHours = 24;

    public function toggleToolmanDelegation(): void
    {
        abort_unless(self::canAccess(), 403);

        $enable = ! GovernanceService::isToolmanDelegationActive();
        $hours = $enable && $this->delegationHours > 0 ? $this->delegationHours : null;

        GovernanceService::setToolmanDelegation($enable, $hours);

        Notification::make()
            ->title($enable ? __('settings.delegation_on_title') : __('settings.delegation_off_title'))
            ->body($enable
                ? ($hours ? __('settings.delegation_on_timed', ['hours' => $hours]) : __('settings.delegation_on_manual'))
                : __('settings.delegation_off_body'))
            ->{ $enable ? 'warning' : 'success' }()
            ->send();
    }

    public function toggleProcurementStrictMode(): void
    {
        abort_unless(self::canAccess(), 403);

        $enable = ! GovernanceService::isProcurementStrictMode();
        GovernanceService::setProcurementStrictMode($enable);

        Notification::make()
            ->title($enable ? __('settings.strict_mode_on_title') : __('settings.strict_mode_off_title'))
            ->body($enable ? __('settings.strict_mode_on_body') : __('settings.strict_mode_off_body'))
            ->success()
            ->send();
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user !== null && $user->is_active && ($user->isSuperadmin() || $user->isAdmin());
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);

        $storedProvider = (string) Setting::get('wa_provider', 'gowa');
        $storedMetaMode = (string) Setting::get('wa_meta_message_mode', 'template');
        $storedMetaVersion = trim((string) Setting::get('wa_meta_api_version', MetaWhatsAppClient::DEFAULT_API_VERSION));
        $storedMetaLang = trim((string) Setting::get('wa_meta_template_lang', 'id'));

        $this->form = [
            'app_locale' => Setting::get('app_locale', config('app.locale', 'id')),
            'recap_enabled' => Setting::boolean('recap_enabled', true),
            'recap_time' => Setting::get('recap_time', '16:00'),
            'gowa_enabled' => Setting::boolean('gowa_enabled', false),
            'wa_provider' => in_array($storedProvider, ['gowa', 'meta'], true) ? $storedProvider : 'gowa',
            'gowa_base_url' => Setting::get('gowa_base_url', ''),
            'gowa_device_id' => Setting::get('gowa_device_id', ''),
            'gowa_user' => Setting::get('gowa_user', ''),
            'gowa_pass' => Setting::get('gowa_pass', ''),
            'gowa_target' => Setting::get('gowa_target', ''),
            'gowa_relay_url' => Setting::get('gowa_relay_url', ''),
            'gowa_relay_secret' => Setting::get('gowa_relay_secret', ''),
            'wa_meta_phone_number_id' => Setting::get('wa_meta_phone_number_id', ''),
            'wa_meta_access_token' => Setting::get('wa_meta_access_token', ''),
            'wa_meta_api_version' => $storedMetaVersion !== '' ? $storedMetaVersion : MetaWhatsAppClient::DEFAULT_API_VERSION,
            'wa_meta_target' => Setting::get('wa_meta_target', ''),
            'wa_meta_message_mode' => in_array($storedMetaMode, ['template', 'text'], true) ? $storedMetaMode : 'template',
            'wa_meta_template_name' => Setting::get('wa_meta_template_name', ''),
            'wa_meta_template_lang' => $storedMetaLang !== '' ? $storedMetaLang : 'id',
            'wa_meta_template_has_params' => Setting::boolean('wa_meta_template_has_params', true),
            'webhook_enabled' => Setting::boolean('webhook_enabled', false),
            'webhook_url' => Setting::get('webhook_url', ''),
            'webhook_auth' => Setting::get('webhook_auth', 'header'),
            'webhook_secret' => Setting::get('webhook_secret', ''),
            'webhook_user' => Setting::get('webhook_user', ''),
            'webhook_pass' => Setting::get('webhook_pass', ''),
        ];

        $this->maintenanceMessage = (string) Setting::get(GovernanceService::KEY_MAINTENANCE_MESSAGE, '');
    }

    public function save(): void
    {
        abort_unless(self::canAccess(), 403);

        $this->persistSettings();
    }

    private function persistSettings(): bool
    {
        if (isset($this->form['app_locale']) && ! in_array($this->form['app_locale'], \App\Http\Middleware\SetLocale::SUPPORTED, true)) {
            $this->form['app_locale'] = config('app.locale', 'id');
        }

        if (array_key_exists('wa_provider', $this->form) && ! in_array($this->form['wa_provider'], ['gowa', 'meta'], true)) {
            $this->form['wa_provider'] = 'gowa';
        }

        if (array_key_exists('wa_meta_message_mode', $this->form) && ! in_array($this->form['wa_meta_message_mode'], ['template', 'text'], true)) {
            $this->form['wa_meta_message_mode'] = 'template';
        }

        foreach ([
            'gowa_device_id',
            'wa_meta_phone_number_id',
            'wa_meta_api_version',
            'wa_meta_template_name',
            'wa_meta_template_lang',
            'wa_meta_target',
            'wa_meta_access_token',
        ] as $trimKey) {
            if (array_key_exists($trimKey, $this->form) && is_string($this->form[$trimKey])) {
                $this->form[$trimKey] = trim($this->form[$trimKey]);
            }
        }

        if (array_key_exists('wa_meta_api_version', $this->form)) {
            $apiVersion = (string) $this->form['wa_meta_api_version'];
            if ($apiVersion === '') {
                $apiVersion = MetaWhatsAppClient::DEFAULT_API_VERSION;
                $this->form['wa_meta_api_version'] = $apiVersion;
            }

            if (! MetaWhatsAppClient::isValidApiVersion($apiVersion)) {
                Notification::make()
                    ->title(__('settings.meta_invalid_version_title'))
                    ->body(__('settings.meta_invalid_version_body'))
                    ->danger()
                    ->persistent()
                    ->send();

                return false;
            }
        }

        if (array_key_exists('wa_meta_phone_number_id', $this->form)) {
            $phoneId = (string) $this->form['wa_meta_phone_number_id'];
            if ($phoneId !== '' && ! MetaWhatsAppClient::isValidPhoneNumberId($phoneId)) {
                Notification::make()
                    ->title(__('settings.meta_invalid_phone_id_title'))
                    ->body(__('settings.meta_invalid_phone_id_body'))
                    ->danger()
                    ->persistent()
                    ->send();

                return false;
            }
        }

        if (array_key_exists('wa_meta_template_lang', $this->form) && (string) $this->form['wa_meta_template_lang'] === '') {
            $this->form['wa_meta_template_lang'] = 'id';
        }

        // Validasi anti-SSRF pada semua field URL sebelum disimpan
        $urlChecks = [
            'gowa_base_url' => GowaClient::normalizeBase((string) ($this->form['gowa_base_url'] ?? '')),
            'gowa_relay_url' => trim((string) ($this->form['gowa_relay_url'] ?? '')),
            'webhook_url' => trim((string) ($this->form['webhook_url'] ?? '')),
        ];

        foreach ($urlChecks as $field => $urlValue) {
            if ($urlValue === '') {
                continue;
            }

            $check = SafeUrl::validate($urlValue);
            if (! $check['ok']) {
                Notification::make()
                    ->title(__('settings.unsafe_url_title'))
                    ->body("{$field}: {$check['error']}")
                    ->danger()
                    ->persistent()
                    ->send();

                return false;
            }
        }

        $savedKeys = [];
        foreach (self::ALLOWED_KEYS as $key) {
            if (! array_key_exists($key, $this->form)) {
                continue;
            }

            $value = $this->form[$key];
            Setting::set($key, is_bool($value) ? ($value ? '1' : '0') : $value);
            $savedKeys[] = $key;
        }

        app()->setLocale(\App\Http\Middleware\SetLocale::resolve());

        ActivityLogger::log(
            'settings.updated',
            'Memperbarui pengaturan sistem dan notifikasi',
            null,
            ['keys' => $savedKeys],
        );

        Notification::make()->title(__('settings.saved'))->success()->send();

        return true;
    }

    public function testGowa(): void
    {
        abort_unless(self::canAccess(), 403);
        if (! $this->persistSettings()) {
            return;
        }

        $res = GowaClient::fromSettings()->devices();
        $this->gowaTest = $res['ok']
            ? __('settings.gowa_connected', ['status' => $res['status']])
            : __('settings.gowa_failed', ['body' => $res['body']]);

        Notification::make()
            ->title($res['ok'] ? __('settings.gowa_ok_title') : __('settings.gowa_fail_title'))
            ->body(mb_substr($res['body'], 0, 200))
            ->{ $res['ok'] ? 'success' : 'danger' }()
            ->send();
    }

    public function testMetaWa(): void
    {
        abort_unless(self::canAccess(), 403);
        if (! $this->persistSettings()) {
            return;
        }

        $res = MetaWhatsAppClient::fromSettings()->checkConnection();
        $this->metaTest = $res['ok']
            ? __('settings.meta_connected', ['status' => $res['status'], 'body' => $res['body']])
            : __('settings.meta_failed', ['body' => $res['body']]);
        $this->gowaTest = $this->metaTest;

        Notification::make()
            ->title($res['ok'] ? __('settings.meta_ok_title') : __('settings.meta_fail_title'))
            ->body(mb_substr($res['body'], 0, 200))
            ->{$res['ok'] ? 'success' : 'danger'}()
            ->send();
    }

    public function sendTestWa(): void
    {
        abort_unless(self::canAccess(), 403);
        if (! $this->persistSettings()) {
            return;
        }

        $provider = (string) ($this->form['wa_provider'] ?? Setting::get('wa_provider', 'gowa'));

        if ($provider === 'meta') {
            $target = trim($this->testTarget);
            if ($target === '') {
                $parsed = MetaWhatsAppClient::parseTargets((string) Setting::get('wa_meta_target', ''));
                $target = $parsed['valid'][0] ?? ($parsed['rejected'][0] ?? '');
            }

            if ($target === '') {
                $this->metaTest = __('settings.fill_test_number');
                $this->gowaTest = $this->metaTest;

                Notification::make()
                    ->title(__('settings.test_failed_title'))
                    ->body($this->metaTest)
                    ->danger()
                    ->send();

                return;
            }

            $client = MetaWhatsAppClient::fromSettings();
            $mode = (string) Setting::get('wa_meta_message_mode', 'template');

            if ($mode === 'text') {
                $res = $client->sendText(
                    $target,
                    __('settings.test_wa_body', ['time' => now()->format('d M Y H:i')])
                );
            } else {
                $templateName = trim((string) Setting::get('wa_meta_template_name', ''));
                $templateLang = trim((string) Setting::get('wa_meta_template_lang', 'id')) ?: 'id';
                $hasParams = Setting::boolean('wa_meta_template_has_params', true);
                $params = $hasParams
                    ? RecapService::formatMetaTemplateParams(RecapService::unreturned())
                    : [];

                $res = $client->sendTemplate($target, $templateName, $templateLang, $params);
            }

            $this->metaTest = $res['ok']
                ? __('settings.test_sent_to', ['target' => $target, 'status' => $res['status']])
                : __('settings.test_send_fail', ['target' => $target, 'body' => $res['body']]);
            $this->gowaTest = $this->metaTest;

            Notification::make()
                ->title($res['ok'] ? __('settings.test_sent_title') : __('settings.test_failed_title'))
                ->body(mb_substr($this->metaTest, 0, 200))
                ->{$res['ok'] ? 'success' : 'danger'}()
                ->send();

            return;
        }

        $target = trim($this->testTarget) !== '' ? trim($this->testTarget) : (string) Setting::get('gowa_target', '');

        if ($target === '') {
            $this->gowaTest = __('settings.fill_test_number');

            return;
        }

        $res = GowaClient::fromSettings()->sendMessage(
            $target,
            __('settings.test_wa_body', ['time' => now()->format('d M Y H:i')])
        );
        $this->gowaTest = $res['ok']
            ? __('settings.test_sent_to', ['target' => $target, 'status' => $res['status']])
            : __('settings.test_send_fail', ['target' => $target, 'body' => $res['body']]);

        Notification::make()
            ->title($res['ok'] ? __('settings.test_sent_title') : __('settings.test_failed_title'))
            ->body(mb_substr($this->gowaTest, 0, 200))
            ->{ $res['ok'] ? 'success' : 'danger' }()
            ->send();
    }

    public function testWebhook(): void
    {
        abort_unless(self::canAccess(), 403);
        if (! $this->persistSettings()) {
            return;
        }

        $url = (string) Setting::get('webhook_url', '');
        if ($url === '') {
            $this->webhookTest = __('settings.fill_webhook');

            return;
        }

        $res = WebhookClient::post($url, ['event' => 'recap.test', 'message' => __('settings.webhook_test_message')]);
        $this->webhookTest = $res['ok']
            ? __('settings.webhook_sent', ['status' => $res['status']])
            : __('settings.webhook_failed', ['status' => $res['status'], 'body' => $res['body']]);
    }

    public function toggleMaintenance(): void
    {
        abort_unless(self::canAccess(), 403);

        $isCurrentlyActive = GovernanceService::isMaintenanceActive() || app()->isDownForMaintenance();
        $enable = ! $isCurrentlyActive;

        GovernanceService::setMaintenanceMode(
            enabled: $enable,
            message: $this->maintenanceMessage,
            actor: auth()->user(),
        );

        Notification::make()
            ->title($enable ? __('settings.maintenance_on') : __('settings.maintenance_off'))
            ->body($enable ? __('settings.maintenance_smart_hint') : null)
            ->{$enable ? 'warning' : 'success'}()
            ->send();
    }

    public function createApiToken(): void
    {
        abort_unless((bool) auth()->user()?->isSuperadmin(), 403);

        $name = trim($this->newTokenName);

        if ($name === '') {
            Notification::make()->title(__('settings.token_name_required'))->danger()->send();

            return;
        }

        $token = auth()->user()->createToken($name, ['*']);
        $this->newTokenPlain = $token->plainTextToken;
        $this->newTokenName = '';

        ActivityLogger::log('api_token.created', "Membuat API token '{$name}'", null, ['token_name' => $name]);

        Notification::make()->title(__('settings.token_created'))->success()->persistent()->send();
    }

    public function revokeApiToken(int $id): void
    {
        abort_unless((bool) auth()->user()?->isSuperadmin(), 403);

        $deleted = auth()->user()->tokens()->whereKey($id)->delete();

        if ($deleted > 0) {
            ActivityLogger::log('api_token.revoked', "Mencabut API token #{$id}", null, ['token_id' => $id]);
        }

        Notification::make()->title(__('settings.token_revoked'))->success()->send();
    }

    public function sendNow(): void
    {
        abort_unless(self::canAccess(), 403);

        $result = RecapService::sendNow();

        Notification::make()
            ->title(__('recap.sent_title', ['total' => $result['total']]))
            ->body(implode(' | ', array_map(fn ($k, $v) => "[$k] $v", array_keys($result['channels']), $result['channels'])))
            ->success()
            ->send();
    }

    protected function getViewData(): array
    {
        return [
            'logs' => RecapLog::latest()->limit(10)->get(),
            'unreturnedCount' => \App\Models\Loan::where('status', 'aktif')->count(),
            'scheduleTime' => Setting::get('recap_time', '16:00'),
            'maintenance' => GovernanceService::isMaintenanceActive() || app()->isDownForMaintenance(),
            'tokens' => auth()->user()?->isSuperadmin() ? auth()->user()->tokens()->latest()->get() : collect(),
            'delegationActive' => GovernanceService::isToolmanDelegationActive(),
            'delegationUntil' => GovernanceService::toolmanDelegationUntil(),
            'procurementStrict' => GovernanceService::isProcurementStrictMode(),
        ];
    }
}
