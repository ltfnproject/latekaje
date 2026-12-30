<?php

namespace App\Filament\Pages;

use Composer\InstalledVersions;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class AboutApp extends Page
{
    public const APP_VERSION = '4.3.0';

    public const RELEASE_LABEL = 'LATEKAJE v4.3 — TJKT Production';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedInformationCircle;

    public static function getNavigationLabel(): string
    {
        return __('common.nav_about');
    }

    public function getTitle(): string|\Illuminate\Contracts\Support\Htmlable
    {
        return __('common.nav_about');
    }

    protected static ?int $navigationSort = 32;

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('common.nav_group_system');
    }

    protected string $view = 'filament.pages.about-app';

    public function getCurrentRoleProperty(): string
    {
        return (string) (auth()->user()?->role ?? 'users');
    }

    public function getRoleDisplayLabelProperty(): string
    {
        $user = auth()->user();

        return match ($this->currentRole) {
            'superadmin' => __('users.role_superadmin'),
            'admin' => __('users.role_admin'),
            'staff' => __('users.role_staff'),
            'assistant' => __('users.role_assistant'),
            default => 'Peminjam ('.($user?->memberTypeLabel() ?? 'Siswa').')',
        };
    }

    public function getRoleSummaryProperty(): string
    {
        return match ($this->currentRole) {
            'superadmin' => 'Anda memiliki kendali penuh atas sistem, hak akses kustom (ACL), integrasi notifikasi WA/Webhook, pemeliharaan sistem, dan seluruh jejak audit.',
            'admin' => 'Sebagai Ketua Kompetensi Keahlian (KKK), Anda mengelola katalog master, anggaran & barang masuk, delegasi sementara ke Toolman, persetujuan alat kritis/Berjangka, serta penetapan Afkir.',
            'staff' => 'Sebagai Toolman / Teknisi Gudang TJKT, Anda menjalankan layanan harian pinjam–kembali, ACC alat kritis, verifikasi foto pengembalian, cetak QR, servis tiket, serta rotasi Admin Prakerin.',
            'assistant' => 'Sebagai Admin TJKT (Prakerin), Anda membantu operasional loket harian: input pinjam/kembali reguler, cek stok unit/wadah/BHP, cetak stiker QR, dan pelaporan kerusakan.',
            default => 'Gunakan akun sekolah Anda untuk meminjam alat secara mandiri melalui Kamera HP, memantau status persetujuan/verifikasi, dan melihat riwayat peminjaman Anda.',
        };
    }

    public function getShowTechnicalInfoProperty(): bool
    {
        return in_array($this->currentRole, ['superadmin', 'admin', 'staff'], true);
    }

    public function getShowRoleMatrixProperty(): bool
    {
        return in_array($this->currentRole, ['superadmin', 'admin', 'staff'], true);
    }

    /**
     * Modul & fitur yang tampil dinamis menyesuaikan hak akses pengguna yang sedang login.
     *
     * @return list<array{num: string, title: string, desc: string}>
     */
    public function getRoleModulesProperty(): array
    {
        return match ($this->currentRole) {
            'superadmin' => [
                [
                    'num' => '01',
                    'title' => 'Inventaris 3 Klasifikasi & 9 Kategori TJKT',
                    'desc' => 'Kelola Unit Satuan ber-QR (TJKT-<KAT>-####), Wadah Pinjam Massal berbasis qty, Bahan Habis Pakai (BHP), status Terpasang Tetap (ruangan/komponen PC), & Afkir.',
                ],
                [
                    'num' => '02',
                    'title' => 'Barang Masuk & Sumber Anggaran',
                    'desc' => 'Batch pengadaan/inventaris lama (BOS, Banpem, Komite, CSR), foto rombongan privat, nilai perolehan (Rp), auto-generate unit/BHP, & pembatalan batch atomik.',
                ],
                [
                    'num' => '03',
                    'title' => 'Cetak Stiker QR Multi-Printer',
                    'desc' => '5 preset monokrom (#000000) untuk Brother PT-P750W (12mm & 24mm) + cetak kertas A4/F4/A3 dengan Offset Slot, Export P-touch 6 (.lbxs) & Excel (.xlsx), & pelacakan status cetak.',
                ],
                [
                    'num' => '04',
                    'title' => 'Keranjang Pinjam, Kit 1× Scan & ACC',
                    'desc' => 'Checkout 1 layar (USB Scanner & Kamera HP) mencampur Unit, Kit Custom 1× Scan, & Wadah Massal, mode Harian vs Berjangka, ACC selektif, verifikasi foto, & tutup paksa darurat.',
                ],
                [
                    'num' => '05',
                    'title' => 'Tiket Kerusakan, Servis & Afkir',
                    'desc' => 'Alur karantina rusak → Proses Servis → Selesai Baik atau Afkir, lengkap dengan dokumentasi foto privat dan catatan biaya servis (Rp).',
                ],
                [
                    'num' => '06',
                    'title' => 'Akun Terpadu, ACL, Integrasi WA & Audit Log',
                    'desc' => 'Kelola seluruh peran akun (@smkw9jepara.sch.id) & izin ACL kustom, pengaturan WA GOWA/Webhook, mode perawatan aman, & Audit Log permanen (append-only).',
                ],
            ],
            'admin' => [
                [
                    'num' => '01',
                    'title' => 'Master Inventaris & 9 Kategori TJKT',
                    'desc' => 'Kelola Katalog Aset, Unit Satuan ber-QR, Wadah Pinjam Massal, Kit Custom 1× Scan, Bahan Habis Pakai (BHP), pemasangan tetap, serta persetujuan Afkir.',
                ],
                [
                    'num' => '02',
                    'title' => 'Sumber Anggaran & Barang Masuk',
                    'desc' => 'Catat batch pengadaan baru/inventaris lama (BOS, Banpem, Komite, CSR), unggah foto fisik rombongan privat, nilai anggaran (Rp), detail unit/BHP, & pembatalan batch atomik.',
                ],
                [
                    'num' => '03',
                    'title' => 'Cetak Stiker QR PT-P750W & A4/F4/A3',
                    'desc' => '5 preset monokrom resmi INVENTARIS TJKT untuk pita 12mm/24mm maupun kertas biasa/stiker A4/F4/A3, Offset Slot, Export P-touch 6 (.lbxs) & Excel (.xlsx), & opsi lokasi.',
                ],
                [
                    'num' => '04',
                    'title' => 'Peminjaman, ACC Kritis/Berjangka & Verifikasi',
                    'desc' => 'Pantau seluruh transaksi, setujui/tolak pengajuan alat kritis & Berjangka, verifikasi foto bukti pengembalian mandiri, dan pinjam cepat via tombol Pinjam Atas Nama Saya.',
                ],
                [
                    'num' => '05',
                    'title' => 'Tiket Kerusakan, Biaya Servis & Afkir',
                    'desc' => 'Awasi unit yang sedang diservis, catat biaya perbaikan (Rp), dan berikan persetujuan akhir Afkir untuk barang yang sudah tidak layak pakai.',
                ],
                [
                    'num' => '06',
                    'title' => 'Tata Kelola, Delegasi & Audit Log',
                    'desc' => 'Aktifkan/matikan Delegasi KKK → Toolman & Mode Ketat Barang Baru di menu Setting, kelola Akun & Pengguna (Toolman, Prakerin, Peminjam), serta pantau seluruh Audit Log.',
                ],
            ],
            'staff' => [
                [
                    'num' => '01',
                    'title' => 'Loket Pinjam 1 Layar & ACC Kritis',
                    'desc' => 'Scan beruntun Unit, Kit 1× Scan, & Wadah Massal pakai USB 2D Scanner atau Kamera HP (tanpa siswa login). Berwenang ACC alat kritis/Berjangka dan pakai tombol Pinjam Atas Nama Saya.',
                ],
                [
                    'num' => '02',
                    'title' => 'Pengembalian Parsial & Verifikasi Foto',
                    'desc' => 'Terima pengembalian penuh/parsial langsung di loket, atau periksa foto bukti pengembalian mandiri siswa pada Antrean Verifikasi sebelum melepas status barang.',
                ],
                [
                    'num' => '03',
                    'title' => 'Unit Fisik, Kit Custom, Wadah & BHP',
                    'desc' => 'Kelola posisi rak/lemari, pasang/copot perangkat tetap, susun isi Kit Custom (TJKT-KIT-####), opname stok Wadah Massal, & catat keluar/masuk BHP (plus Barang Masuk saat Delegasi KKK aktif).',
                ],
                [
                    'num' => '04',
                    'title' => 'Cetak Stiker QR Multi-Printer',
                    'desc' => 'Cetak label QR Unit, Wadah Massal, & Kit pada Brother PT-P750W (12mm/24mm) maupun kertas A4/F4/A3, Export P-touch 6 (.lbxs) & Excel (.xlsx), & tandai status Sudah Dicetak.',
                ],
                [
                    'num' => '05',
                    'title' => 'Tiket Kerusakan & Servis',
                    'desc' => 'Buka tiket servis saat barang kembali rusak, ubah ke Proses Servis, lalu selesaikan agar kondisi unit otomatis kembali Baik dan siap dipinjam lagi.',
                ],
                [
                    'num' => '06',
                    'title' => 'Akun Peminjam & Rotasi Admin Prakerin',
                    'desc' => 'Tambah/import CSV Siswa & Guru (@smkw9jepara.sch.id), reset password awal (DDMMYYYY), naik kelas massal, serta 1-klik promosi/demote Siswa ↔ Admin Prakerin.',
                ],
            ],
            'assistant' => [
                [
                    'num' => '01',
                    'title' => 'Bantu Layanan Pinjam & Kembali Loket',
                    'desc' => 'Scan QR Unit, Kit 1× Scan, & Wadah Massal untuk peminjaman reguler siswa/guru serta terima pengembalian di loket. Pengajuan alat kritis/Berjangka otomatis diteruskan ke antrean ACC KKK/Toolman.',
                ],
                [
                    'num' => '02',
                    'title' => 'Pendataan Unit, Wadah & Bahan Habis Pakai',
                    'desc' => 'Bantu memeriksa ketersediaan alat per lokasi, mencatat pengeluaran Bahan Habis Pakai (BHP) untuk praktik, dan memantau stok menipis.',
                ],
                [
                    'num' => '03',
                    'title' => 'Cetak Stiker QR',
                    'desc' => 'Membantu mencetak stiker QR baru (Brother PT-P750W maupun lembar A4/F4/A3) serta menandai label yang sudah tercetak.',
                ],
                [
                    'num' => '04',
                    'title' => 'Lapor Kerusakan & Log Operasional',
                    'desc' => 'Membuka Tiket Kerusakan jika menemukan alat bermasalah dan memantau riwayat aktivitas operasional harian.',
                ],
            ],
            default => [
                [
                    'num' => '01',
                    'title' => 'Pinjam Alat Mandiri via Kamera HP',
                    'desc' => 'Buka Peminjaman → Pinjam Alat, arahkan kamera HP ke QR Unit, Kit Custom (1× Scan), atau Wadah Massal. Alat rutin langsung aktif; alat kritis/Berjangka menunggu ACC KKK/Toolman.',
                ],
                [
                    'num' => '02',
                    'title' => 'Pengembalian Penuh / Parsial + Foto Kamera',
                    'desc' => 'Klik Kembalikan pada pinjaman aktif, pilih item yang dikembalikan (bisa sebagian dulu), scan ulang QR, lalu ambil foto bukti langsung dari kamera HP untuk diverifikasi Toolman/KKK.',
                ],
                [
                    'num' => '03',
                    'title' => 'Riwayat Pinjaman & Profil Akun Anda',
                    'desc' => 'Pantau status pinjaman Anda sendiri (Menunggu ACC, Dipinjam, Menunggu Verifikasi, atau Kembali) beserta catatan verifikator, serta ubah password akun di menu Profil.',
                ],
            ],
        };
    }

    /**
     * Panduan langkah operasional sesuai peran yang sedang login.
     *
     * @return list<array{title: string, body: string}>
     */
    public function getRoleGuideStepsProperty(): array
    {
        return match ($this->currentRole) {
            'superadmin' => [
                ['title' => 'Kelola Akun & Hak Akses Kustom (ACL)', 'body' => 'Buka Data Master → Akun & Pengguna untuk menambah/mengubah peran semua akun, import CSV, reset password DDMMYYYY, atau mengatur izin khusus (ACL).'],
                ['title' => 'Konfigurasi Notifikasi WA & Mode Perawatan', 'body' => 'Buka Sistem → Setting untuk menyetel integrasi WA GOWA/Webhook, mengirim tes rekap, atau mengaktifkan mode perawatan dengan tautan bypass aman.'],
                ['title' => 'Awasi Transaksi & Tutup Paksa Darurat', 'body' => 'Pada menu Peminjaman, Anda dapat memproses ACC/Verifikasi atau menjalankan Tutup Paksa jika ada peminjaman bermasalah yang harus diselesaikan segera.'],
                ['title' => 'Audit Log & Pemeliharaan Berkala', 'body' => 'Pantau Sistem → Log Aktivitas (append-only) untuk melacak seluruh perubahan sensitif, aktivasi/penonaktifan akun, dan mutasi inventaris.'],
            ],
            'admin' => [
                ['title' => 'Catat Pengadaan di Barang Masuk', 'body' => 'Pastikan Sumber Anggaran sudah ada, lalu buka Barang Masuk untuk mencatat banyak aset & BHP sekaligus dalam 1 batch (lengkapi foto rombongan & harga) agar QR unit otomatis terbuat.'],
                ['title' => 'Atur Delegasi Toolman & Mode Ketat', 'body' => 'Buka Sistem → Setting (Tata Kelola TJKT) untuk menyalakan Delegasi sementara ke Toolman saat perlu bantuan input barang masuk, serta menyalakan Mode Ketat Barang Baru setelah stok lama selesai didata.'],
                ['title' => 'Proses Antrean ACC, Verifikasi & Afkir', 'body' => 'Perhatikan angka notifikasi di menu Peminjaman untuk menyetujui/menolak alat kritis & Berjangka serta memverifikasi pengembalian; gunakan menu Tiket Kerusakan untuk menyetujui Afkir barang rusak total.'],
                ['title' => 'Kelola Akun Pengelola & Peminjam', 'body' => 'Buka Data Master → Akun & Pengguna untuk import massal Siswa/Guru (@smkw9jepara.sch.id), naik kelas massal, dan mengatur peran Toolman maupun Admin Prakerin.'],
                ['title' => 'Pinjam Alat untuk Keperluan Sendiri', 'body' => 'Buka Peminjaman → Pinjam Alat lalu klik tombol "Pinjam Atas Nama Saya" — tidak perlu akun ganda dan langsung Auto-ACC.'],
            ],
            'staff' => [
                ['title' => 'Layanan Cepat di Keranjang Pinjam', 'body' => 'Buka Peminjaman → Pinjam Alat, arahkan USB 2D Scanner ke QR Unit / Kit 1× Scan / Wadah Massal, pilih peminjam (atau klik "Pinjam Atas Nama Saya"), lalu klik Konfirmasi & Pinjam.'],
                ['title' => 'Cek Antrean ACC & Verifikasi Foto', 'body' => 'Buka menu Peminjaman (perhatikan badge angka) untuk menyetujui pengajuan alat kritis/Berjangka dan memeriksa foto bukti pengembalian mandiri siswa sebelum klik Verifikasi Kembali.'],
                ['title' => 'Cetak Stiker QR Barang Baru', 'body' => 'Gunakan tombol "Cetak QR Belum Dicetak" di Data Unit/QR, Wadah Massal, atau Kit Custom; pilih preset pita Brother PT-P750W (12mm/24mm) atau media kertas A4/F4/A3, lalu klik Cetak & Tandai Sudah Dicetak.'],
                ['title' => 'Tangani Tiket Servis & Karantina', 'body' => 'Buka Transaksi → Tiket Kerusakan & Servis untuk memproses alat rusak (Mulai Servis → Selesai Baik). Untuk unit rusak parah yang tidak layak diperbaiki, laporkan ke KKK untuk persetujuan Afkir.'],
                ['title' => 'Kelola Peminjam & Rotasi Prakerin', 'body' => 'Buka Data Master → Akun & Pengguna untuk menambah/import siswa, reset password DDMMYYYY, dan klik "Jadikan Admin Prakerin" / "Kembalikan ke Peminjam" saat pergantian jadwal prakerin.'],
            ],
            'assistant' => [
                ['title' => 'Input Peminjaman Reguler di Loket', 'body' => 'Buka Peminjaman → Pinjam Alat, scan QR barang/kit/wadah dengan USB Scanner atau Kamera HP, pilih nama peminjam dari daftar anggota, lalu konfirmasi.'],
                ['title' => 'Terima Pengembalian di Loket', 'body' => 'Buka Peminjaman → klik Kembalikan pada transaksi aktif, scan ulang QR barang yang dikembalikan (bisa parsial), cek kondisi fisik, lalu simpan.'],
                ['title' => 'Bantu Cetak QR & Catat BHP', 'body' => 'Gunakan tombol "Cetak QR Belum Dicetak" untuk menempel stiker barang baru, serta catat setiap pengambilan Bahan Habis Pakai (kabel jumper, RJ45, timah, dll.) pada menu Bahan Habis Pakai.'],
                ['title' => 'Segera Lapor Jika Ada Alat Rusak / Kritis', 'body' => 'Jika menemukan alat rusak, laporkan melalui menu Tiket Kerusakan atau saat pengembalian. Untuk persetujuan alat kritis/Berjangka & verifikasi foto mandiri, serahkan ke Toolman atau KKK.'],
            ],
            default => [
                ['title' => 'Login & Ganti Password Awal', 'body' => 'Masuk memakai NIS / NIP Anda (atau email @smkw9jepara.sch.id) dengan password awal tanggal lahir format DDMMYYYY (contoh: 17082008). Saat login pertama, segera ganti password di menu Profil.'],
                ['title' => 'Pinjam Alat via Keranjang 1 Layar', 'body' => 'Buka Peminjaman → Pinjam Alat → klik "Buka Kamera HP (Scan Beruntun)" lalu arahkan ke QR Unit, Kit 1× Scan, atau Wadah Massal. Pilih jenis Harian atau Berjangka (isi estimasi kembali & lokasi pakai), lalu klik Pinjam.'],
                ['title' => 'Tunggu ACC Khusus Alat Kritis / Berjangka', 'body' => 'Alat praktik rutin langsung berstatus Dipinjam. Jika meminjam alat kritis (bertanda ★) atau pinjaman Berjangka, status akan Menunggu ACC — ambil alat di Gudang TJKT setelah disetujui Toolman/KKK.'],
                ['title' => 'Kembalikan Wajib Scan QR + Foto Kamera', 'body' => 'Saat mengembalikan (bisa penuh atau parsial), buka Peminjaman → klik Kembalikan → scan ulang QR barang → ambil foto bukti langsung dari kamera HP. Status menjadi Menunggu Verifikasi hingga dicek fisik oleh Toolman/KKK.'],
            ],
        };
    }

    /**
     * @return array<string, string>
     */
    public function getTechnicalSpecsProperty(): array
    {
        $filamentVersion = '-';
        try {
            $filamentVersion = InstalledVersions::getPrettyVersion('filament/filament') ?? '-';
        } catch (\Throwable) {
            $filamentVersion = '5.x';
        }

        return [
            'Versi Aplikasi' => self::APP_VERSION.' ('.self::RELEASE_LABEL.')',
            'Framework' => 'Laravel '.app()->version().' · Filament '.$filamentVersion,
            'PHP Runtime' => PHP_VERSION,
            'Zona Waktu' => (string) config('app.timezone', 'Asia/Jakarta'),
            'Domain Email Default' => '@smkw9jepara.sch.id',
        ];
    }
}
