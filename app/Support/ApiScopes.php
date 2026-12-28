<?php

namespace App\Support;

class ApiScopes
{
    /**
     * @return array<string, string>
     */
    public static function all(): array
    {
        return [
            'analytics:read' => 'Baca Ringkasan KPI, Peminjaman, Sesi Lab & Stock Opname (GET /v1/analytics/*)',
            'users:read' => 'Baca Daftar Pengguna & Member (GET /v1/users)',
            'users:write' => 'Tambah, Edit & Nonaktifkan Pengguna/Member (POST / PATCH /v1/users)',
            'inventory:read' => 'Baca Inventaris, Unit QR, Wadah Massal, BHP & Tiket Servis (GET /v1/inventory/*)',
            'devices:read' => 'Baca Daftar PC/Laptop Lab Agent & Riwayat Sesi (GET /v1/devices/*)',
            'devices:control' => 'Kontrol Mode Khusus Per-PC/Ruangan & Mode Login Agent (POST / PATCH /v1/devices/*)',
            'releases:upload' => 'Unggah & Kelola Rilis Binary LATEKAJE-Agent.exe (GET / POST /v1/agent/releases)',
            'private:read' => 'Baca Data Privat Finansial/Harga Pengadaan Rp (?include_private=1)',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function presets(): array
    {
        return [
            'full_admin' => self::keys(),
            'analyst_readonly' => [
                'analytics:read',
                'users:read',
                'inventory:read',
                'devices:read',
            ],
            'agent_ops' => [
                'devices:read',
                'devices:control',
                'releases:upload',
                'analytics:read',
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function presetScopes(string $preset): array
    {
        return self::presets()[$preset] ?? [];
    }

    /**
     * @return array<int, string>
     */
    public static function capabilities(): array
    {
        return [
            'analytics',
            'users',
            'inventory',
            'devices',
            'agent_releases',
        ];
    }
}
