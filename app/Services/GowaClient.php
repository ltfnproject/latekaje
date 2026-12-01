<?php

namespace App\Services;

use App\Support\SafeUrl;
use Illuminate\Support\Facades\Http;

class GowaClient
{
    public function __construct(
        public readonly string $baseUrl,
        public readonly ?string $user = null,
        public readonly ?string $pass = null,
        public readonly ?string $deviceId = null,
    ) {}

    public static function fromSettings(): self
    {
        $deviceId = trim((string) \App\Models\Setting::get('gowa_device_id', ''));

        return new self(
            self::normalizeBase((string) \App\Models\Setting::get('gowa_base_url', '')),
            (string) \App\Models\Setting::get('gowa_user', '') ?: null,
            (string) \App\Models\Setting::get('gowa_pass', '') ?: null,
            $deviceId !== '' ? $deviceId : null,
        );
    }

    /**
     * Normalisasi target WA: pertahankan JID (@g.us / @s.whatsapp.net),
     * dan ubah awalan lokal Indonesia 08... -> 628... agar kompatibel dengan GOWA.
     */
    public static function normalizeTarget(string $target): string
    {
        $clean = trim($target);

        if ($clean === '' || str_contains($clean, '@')) {
            return $clean;
        }

        $digits = preg_replace('/[^0-9]/', '', $clean) ?? '';

        if ($digits === '') {
            return $clean;
        }

        if (str_starts_with($digits, '0')) {
            return '62'.substr($digits, 1);
        }

        return $digits;
    }

    /**
     * Amankan base URL: hanya scheme://host:port, buang path
     * yang tidak sengaja terketik (cth: ...:3000/se).
     */
    public static function normalizeBase(string $base): string
    {
        $base = trim($base);

        if ($base === '') {
            return '';
        }

        if (! preg_match('#^https?://#i', $base)) {
            $base = 'http://'.$base;
        }

        $parts = parse_url($base);

        if (empty($parts['host'])) {
            return trim($base, '/');
        }

        $out = ($parts['scheme'] ?? 'http').'://'.$parts['host'];

        if (! empty($parts['port'])) {
            $out .= ':'.$parts['port'];
        }

        return $out;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').$path;
    }

    private function client(): \Illuminate\Http\Client\PendingRequest
    {
        $req = Http::timeout(15)->withoutRedirecting()->acceptJson();

        if ($this->user) {
            $req = $req->withBasicAuth($this->user, (string) $this->pass);
        }

        if ($this->deviceId !== null && $this->deviceId !== '') {
            $req = $req->withHeaders(['X-Device-Id' => $this->deviceId]);
        }

        return $req;
    }

    /** Cek koneksi + login. Lewat relay bila dikonfigurasi. */
    public function devices(): array
    {
        if ($relay = self::relayConfig()) {
            $targetUrl = rtrim($relay['url'], '/').'/devices';
            $check = SafeUrl::validate($targetUrl);
            if (! $check['ok']) {
                return ['ok' => false, 'status' => 0, 'body' => '[blocked relay] '.$check['error']];
            }

            try {
                $headers = ['X-Relay-Secret' => $relay['secret']];
                if ($this->deviceId !== null && $this->deviceId !== '') {
                    $headers['X-Device-Id'] = $this->deviceId;
                }

                $res = Http::timeout(15)->withoutRedirecting()->acceptJson()
                    ->withHeaders($headers)
                    ->get($targetUrl);

                $data = $res->json() ?? [];
                $ok = $res->successful() && ($data['ok'] ?? false);
                $note = '[via relay '.rtrim($relay['url'], '/').'] ';

                return ['ok' => $ok, 'status' => $res->status(), 'body' => $note.mb_substr((string) ($data['body'] ?? $res->body()), 0, 400)];
            } catch (\Throwable $e) {
                return ['ok' => false, 'status' => 0, 'body' => '[via relay] '.$e->getMessage()];
            }
        }

        $targetUrl = $this->url('/app/devices');
        $check = SafeUrl::validate($targetUrl);
        if (! $check['ok']) {
            return ['ok' => false, 'status' => 0, 'body' => '[blocked] '.$check['error']];
        }

        try {
            $res = $this->client()->get($targetUrl);

            return ['ok' => $res->successful(), 'status' => $res->status(), 'body' => '[direct '.$this->baseUrl.'] '.mb_substr((string) $res->body(), 0, 400)];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'body' => '[direct '.$this->baseUrl.'] '.$e->getMessage()];
        }
    }

    /** Kirim pesan teks. $target = nomor (08../628..) atau JID grup. */
    public function sendMessage(string $target, string $message): array
    {
        $normalizedTarget = self::normalizeTarget($target);

        if ($relay = self::relayConfig()) {
            $targetUrl = rtrim($relay['url'], '/').'/send';
            $check = SafeUrl::validate($targetUrl);
            if (! $check['ok']) {
                return ['ok' => false, 'status' => 0, 'body' => '[blocked relay] '.$check['error']];
            }

            try {
                $payload = [
                    'secret' => $relay['secret'],
                    'target' => $normalizedTarget,
                    'message' => $message,
                ];
                if ($this->deviceId !== null && $this->deviceId !== '') {
                    $payload['device_id'] = $this->deviceId;
                }

                $res = Http::timeout(20)->withoutRedirecting()->acceptJson()->post($targetUrl, $payload);

                $data = $res->json() ?? [];
                $ok = $res->successful() && ($data['ok'] ?? false);

                return ['ok' => $ok, 'status' => $res->status(), 'body' => '[via relay] '.mb_substr((string) ($data['body'] ?? $res->body()), 0, 400)];
            } catch (\Throwable $e) {
                return ['ok' => false, 'status' => 0, 'body' => '[via relay] '.$e->getMessage()];
            }
        }

        $targetUrl = $this->url('/send/message');
        $check = SafeUrl::validate($targetUrl);
        if (! $check['ok']) {
            return ['ok' => false, 'status' => 0, 'body' => '[blocked] '.$check['error']];
        }

        try {
            $res = $this->client()->post($targetUrl, [
                'phone' => $normalizedTarget,
                'message' => $message,
            ]);

            return ['ok' => $res->successful(), 'status' => $res->status(), 'body' => '[direct] '.mb_substr((string) $res->body(), 0, 400)];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'body' => '[direct] '.$e->getMessage()];
        }
    }

    /** [url, secret] bila mode relay aktif, else null. */
    private static function relayConfig(): ?array
    {
        $url = (string) \App\Models\Setting::get('gowa_relay_url', '');

        if ($url === '') {
            return null;
        }

        return ['url' => $url, 'secret' => (string) \App\Models\Setting::get('gowa_relay_secret', '')];
    }
}
