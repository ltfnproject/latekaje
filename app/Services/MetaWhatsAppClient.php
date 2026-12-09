<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class MetaWhatsAppClient
{
    public const BASE_HOST = 'https://graph.facebook.com';

    public const DEFAULT_API_VERSION = 'v21.0';

    public function __construct(
        public readonly string $phoneNumberId,
        public readonly string $accessToken,
        public readonly string $apiVersion = self::DEFAULT_API_VERSION,
    ) {}

    public static function fromSettings(): self
    {
        $version = trim((string) Setting::get('wa_meta_api_version', self::DEFAULT_API_VERSION));

        return new self(
            trim((string) Setting::get('wa_meta_phone_number_id', '')),
            trim((string) Setting::get('wa_meta_access_token', '')),
            $version !== '' ? $version : self::DEFAULT_API_VERSION,
        );
    }

    public static function isValidApiVersion(string $version): bool
    {
        return (bool) preg_match('/^v\d{1,2}\.\d{1,2}$/', trim($version));
    }

    public static function isValidPhoneNumberId(string $id): bool
    {
        return (bool) preg_match('/^\d{5,30}$/', trim($id));
    }

    /**
     * Normalisasi nomor individu WhatsApp untuk Meta Cloud API:
     * - Tolak JID grup (@g.us) maupun format ber-at (@) lainnya.
     * - Hapus karakter non-digit, ubah awalan lokal 0... -> 62....
     * - Terima panjang 9 s.d. 16 digit.
     */
    public static function normalizePhone(string $raw): ?string
    {
        $clean = trim($raw);

        if ($clean === '' || str_contains(strtolower($clean), '@g.us') || str_contains($clean, '@')) {
            return null;
        }

        $digits = preg_replace('/[^0-9]/', '', $clean) ?? '';

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        }

        $length = strlen($digits);
        if ($length < 9 || $length > 16) {
            return null;
        }

        return $digits;
    }

    /**
     * Pecah daftar nomor tujuan yang dipisah koma (,), titik koma (;), atau baris baru (\n).
     *
     * @return array{valid: list<string>, rejected: list<string>}
     */
    public static function parseTargets(string $raw): array
    {
        $parts = preg_split('/[,;\r\n]+/', $raw) ?: [];
        $valid = [];
        $rejected = [];

        foreach ($parts as $part) {
            $trimmed = trim($part);
            if ($trimmed === '') {
                continue;
            }

            $normalized = self::normalizePhone($trimmed);
            if ($normalized === null) {
                if (! in_array($trimmed, $rejected, true)) {
                    $rejected[] = $trimmed;
                }

                continue;
            }

            if (! in_array($normalized, $valid, true)) {
                $valid[] = $normalized;
            }
        }

        return [
            'valid' => $valid,
            'rejected' => $rejected,
        ];
    }

    /**
     * Sanitasi parameter variabel template Meta Cloud API (mencegah error #132018):
     * - Tidak boleh mengandung newline (\r, \n) atau tab (\t).
     * - Tidak boleh mengandung lebih dari 4 spasi berturut-turut (dikompres menjadi 1 spasi).
     * - Dipotong rapi sesuai batas panjang maksimum.
     */
    public static function sanitizeTemplateParam(string $text, int $maxLength = 900): string
    {
        $clean = str_replace("\t", ' ', $text);
        $clean = preg_replace('/(?:\r\n|\r|\n)+/', ' | ', $clean) ?? $clean;
        $clean = preg_replace('/ {2,}/u', ' ', $clean) ?? $clean;
        $clean = preg_replace('/(?:\s*\|\s*){2,}/', ' | ', $clean) ?? $clean;
        $clean = trim($clean, " \t\n\r\0\x0B|");

        if ($clean === '') {
            return '-';
        }

        if ($maxLength > 0 && mb_strlen($clean) > $maxLength) {
            if ($maxLength === 1) {
                return mb_substr($clean, 0, 1);
            }

            return rtrim(mb_substr($clean, 0, $maxLength - 1)).'…';
        }

        return $clean;
    }

    /**
     * Uji koneksi & validitas Phone Number ID + Access Token ke Graph API Meta.
     *
     * @return array{ok: bool, status: int, body: string}
     */
    public function checkConnection(): array
    {
        if ($error = $this->validateCredentials()) {
            return $error;
        }

        $url = $this->endpoint('?fields=display_phone_number,verified_name,quality_rating');

        try {
            $res = $this->client()->get($url);

            if ($res->successful()) {
                $data = $res->json() ?? [];
                $verifiedName = (string) ($data['verified_name'] ?? '-');
                $displayPhone = (string) ($data['display_phone_number'] ?? $this->phoneNumberId);
                $quality = (string) ($data['quality_rating'] ?? '-');

                return [
                    'ok' => true,
                    'status' => $res->status(),
                    'body' => "[meta {$this->apiVersion}] {$verifiedName} ({$displayPhone}) · Quality: {$quality}",
                ];
            }

            return [
                'ok' => false,
                'status' => $res->status(),
                'body' => self::extractErrorBody($res),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'status' => 0,
                'body' => '[meta] '.$e->getMessage(),
            ];
        }
    }

    /**
     * Kirim pesan teks bebas (berlaku dalam jendela percakapan 24 jam Meta).
     *
     * @return array{ok: bool, status: int, body: string}
     */
    public function sendText(string $target, string $message): array
    {
        if ($targetError = self::validateTargetOrFail($target, $to)) {
            return $targetError;
        }

        if ($error = $this->validateCredentials()) {
            return $error;
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $message,
            ],
        ];

        return $this->postMessage($payload);
    }

    /**
     * Kirim pesan berbasis Template Resmi Meta Business Manager.
     *
     * @param  array<int, string|int|float>  $bodyParams
     * @return array{ok: bool, status: int, body: string}
     */
    public function sendTemplate(
        string $target,
        string $templateName,
        string $languageCode = 'id',
        array $bodyParams = [],
    ): array {
        if ($targetError = self::validateTargetOrFail($target, $to)) {
            return $targetError;
        }

        if ($error = $this->validateCredentials()) {
            return $error;
        }

        $cleanTemplate = trim($templateName);
        if ($cleanTemplate === '' || ! preg_match('/^[a-z0-9_]{1,512}$/i', $cleanTemplate)) {
            return [
                'ok' => false,
                'status' => 0,
                'body' => '[meta] Nama template Meta belum diisi atau mengandung karakter tidak valid.',
            ];
        }

        $cleanLang = trim($languageCode) !== '' ? trim($languageCode) : 'id';
        if (! preg_match('/^[a-z]{2,3}(?:_[A-Z]{2,4})?$/', $cleanLang)) {
            return [
                'ok' => false,
                'status' => 0,
                'body' => '[meta] Kode bahasa template tidak valid (cth: id atau en_US).',
            ];
        }

        $templatePayload = [
            'name' => $cleanTemplate,
            'language' => [
                'code' => $cleanLang,
            ],
        ];

        if ($bodyParams !== []) {
            $templatePayload['components'] = [
                [
                    'type' => 'body',
                    'parameters' => array_values(array_map(
                        fn ($param): array => [
                            'type' => 'text',
                            'text' => self::sanitizeTemplateParam((string) $param),
                        ],
                        $bodyParams,
                    )),
                ],
            ];
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'template',
            'template' => $templatePayload,
        ];

        return $this->postMessage($payload);
    }

    private function client(): PendingRequest
    {
        return Http::timeout(20)
            ->withoutRedirecting()
            ->acceptJson()
            ->withToken($this->accessToken);
    }

    private function endpoint(string $suffix = ''): string
    {
        return self::BASE_HOST.'/'.trim($this->apiVersion).'/'.trim($this->phoneNumberId).$suffix;
    }

    /**
     * @return array{ok: false, status: int, body: string}|null
     */
    private function validateCredentials(): ?array
    {
        if (! self::isValidApiVersion($this->apiVersion)) {
            return [
                'ok' => false,
                'status' => 0,
                'body' => '[meta] Format Graph API Version tidak valid (gunakan format seperti v21.0).',
            ];
        }

        if (! self::isValidPhoneNumberId($this->phoneNumberId)) {
            return [
                'ok' => false,
                'status' => 0,
                'body' => '[meta] Phone Number ID wajib berupa 5–30 digit angka.',
            ];
        }

        if (trim($this->accessToken) === '') {
            return [
                'ok' => false,
                'status' => 0,
                'body' => '[meta] Access Token WhatsApp Cloud API belum diisi.',
            ];
        }

        return null;
    }

    /**
     * @return array{ok: false, status: int, body: string}|null
     */
    private static function validateTargetOrFail(string $rawTarget, ?string &$normalizedOut = null): ?array
    {
        $trimmed = trim($rawTarget);

        if (str_contains(strtolower($trimmed), '@g.us')) {
            return [
                'ok' => false,
                'status' => 0,
                'body' => '[meta] WhatsApp Cloud API Meta tidak mendukung Grup WA (@g.us). Gunakan nomor individu (628...).',
            ];
        }

        $normalized = self::normalizePhone($trimmed);
        if ($normalized === null) {
            return [
                'ok' => false,
                'status' => 0,
                'body' => '[meta] Nomor tujuan tidak valid: '.$trimmed,
            ];
        }

        $normalizedOut = $normalized;

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{ok: bool, status: int, body: string}
     */
    private function postMessage(array $payload): array
    {
        try {
            $res = $this->client()->post($this->endpoint('/messages'), $payload);

            if ($res->successful()) {
                $msgId = $res->json('messages.0.id');
                $body = is_string($msgId) && $msgId !== ''
                    ? "[meta] sent (id: {$msgId})"
                    : '[meta] '.mb_substr((string) $res->body(), 0, 400);

                return [
                    'ok' => true,
                    'status' => $res->status(),
                    'body' => $body,
                ];
            }

            return [
                'ok' => false,
                'status' => $res->status(),
                'body' => self::extractErrorBody($res),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'status' => 0,
                'body' => '[meta] '.$e->getMessage(),
            ];
        }
    }

    private static function extractErrorBody(Response $res): string
    {
        $err = $res->json('error');
        if (is_array($err) && isset($err['message'])) {
            $code = isset($err['code']) ? '#'.$err['code'].' ' : '';

            return '[meta] '.mb_substr($code.(string) $err['message'], 0, 400);
        }

        return '[meta] '.mb_substr((string) $res->body(), 0, 400);
    }
}
