<?php

namespace App\Filament\Concerns;

use App\Filament\Pages\ScanLookup;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

trait RedirectsToPreviousPage
{
    #[Locked]
    public ?string $returnTo = null;

    public function mountRedirectsToPreviousPage(): void
    {
        $requested = trim((string) request()->query('return_to', ''));
        $safe = $this->sanitizeInternalAdminUrl($requested);

        if ($safe !== null) {
            $this->returnTo = $safe;
            $this->previousUrl = $safe;
        }
    }

    /**
     * Kode QR/identitas terkini milik record (opsional) agar ketika kembali ke ScanLookup,
     * halaman selalu menampilkan record yang baru saja disimpan walau kodenya ikut diubah.
     */
    protected function getScanLookupCode(): ?string
    {
        return null;
    }

    protected function getRedirectUrl(): string
    {
        $candidate = $this->sanitizeInternalAdminUrl($this->returnTo)
            ?? $this->sanitizeInternalAdminUrl($this->previousUrl);

        if ($candidate !== null) {
            return $this->refreshScanLookupTarget($candidate);
        }

        return $this->getResource()::getUrl('index');
    }

    private function refreshScanLookupTarget(string $url): string
    {
        $targetPath = '/'.ltrim((string) parse_url($url, PHP_URL_PATH), '/');
        $scanLookupPath = '/'.ltrim((string) parse_url(ScanLookup::getUrl(), PHP_URL_PATH), '/');

        if ($targetPath === $scanLookupPath) {
            $code = trim((string) ($this->getScanLookupCode() ?? ''));
            if ($code !== '') {
                return ScanLookup::getUrl(['code' => $code]);
            }
        }

        return $url;
    }

    private function sanitizeInternalAdminUrl(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '' || str_contains($raw, '\\') || preg_match('/[\x00-\x1F\x7F]/', $raw)) {
            return null;
        }

        // Tolak protocol-relative URL seperti "//evil.example/admin"
        if (str_starts_with($raw, '//')) {
            return null;
        }

        $parsed = parse_url($raw);
        if ($parsed === false) {
            return null;
        }

        if (isset($parsed['scheme']) && ! in_array(strtolower($parsed['scheme']), ['http', 'https'], true)) {
            return null;
        }

        if (isset($parsed['host'])) {
            $allowedHosts = array_filter([
                strtolower((string) request()->getHost()),
                strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
            ]);

            if (! in_array(strtolower($parsed['host']), $allowedHosts, true)) {
                return null;
            }
        }

        $path = '/'.ltrim((string) ($parsed['path'] ?? ''), '/');
        $panelPrefix = '/'.trim((string) (Filament::getCurrentOrDefaultPanel()?->getPath() ?? 'admin'), '/');

        if ($path !== $panelPrefix && ! str_starts_with($path, $panelPrefix.'/')) {
            return null;
        }

        // Jangan arahkan kembali ke halaman auth atau endpoint internal Livewire
        foreach ([$panelPrefix.'/login', $panelPrefix.'/logout', $panelPrefix.'/password-reset', '/livewire'] as $blocked) {
            if ($path === $blocked || str_starts_with($path, $blocked.'/')) {
                return null;
            }
        }

        // Hindari loop ke halaman edit milik record ini sendiri (mis. setelah user tekan F5)
        $currentEditPath = null;
        if (isset($this->record) && $this->record instanceof Model) {
            $currentEditUrl = $this->getResource()::getUrl('edit', ['record' => $this->record]);
            $currentEditPath = '/'.ltrim((string) parse_url($currentEditUrl, PHP_URL_PATH), '/');
        }

        if ($currentEditPath !== null && $path === $currentEditPath) {
            return null;
        }

        $query = (string) ($parsed['query'] ?? '');

        return url($path).($query !== '' ? '?'.$query : '');
    }
}
