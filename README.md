# LATEKAJE v4 — Sistem Inventaris & Peminjaman Alat TJKT

![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel&logoColor=white)
![Filament 5](https://img.shields.io/badge/Filament-5-FDAE4B?style=flat-square&logoColor=black)
![Livewire 4](https://img.shields.io/badge/Livewire-4-FB70A9?style=flat-square&logo=livewire&logoColor=white)
![PHP 8.3 / 8.4](https://img.shields.io/badge/PHP-8.3%20%7C%208.4-777BB4?style=flat-square&logo=php&logoColor=white)
![MySQL 8.4 LTS](https://img.shields.io/badge/MySQL-8.0%20%7C%208.4%20LTS-4479A1?style=flat-square&logo=mysql&logoColor=white)
![Docker Ready](https://img.shields.io/badge/Docker-Cara%20B%20Tanpa%20Build-2496ED?style=flat-square&logo=docker&logoColor=white)
![License MIT](https://img.shields.io/badge/License-MIT-16A34A?style=flat-square)

Sistem informasi **Inventarisasi, Pengadaan Barang Masuk, Cetak Label QR Multi-Printer (termasuk Native Brother P-touch Editor 6 `.lbxs`), Kit Custom 1× Scan, Bahan Habis Pakai, Tiket Kerusakan/Servis, dan Peminjaman 2 Sisi** untuk **Jurusan TJKT SMK Walisongo Pecangaan**.

Dibangun dengan **Laravel 13 + Filament 5 + Livewire 4**, **MySQL 8.0 / 8.4 LTS**, scanner QR lokal (`html5-qrcode` tanpa CDN luar + auto-deteksi **USB 2D QR Scanner** vs **Kamera HP**), notifikasi WhatsApp (**GOWA**) + Webhook terenkripsi, **Dark/Light Mode**, serta siap deploy di VPS publik via **Docker (Cara B — Tanpa Build)**.

> **Branch Aktif:** `latekaje-v4` *(evolusi penuh dari `main` v3, live produksi di `https://inv.tjkt.smkw9jepara.sch.id`)*.
>
> **Progres Roadmap v4:**
> - ✅ **Fase 0** — Fondasi Laravel 13, Filament 5, Livewire 4, PHP 8.3/8.4, MySQL 8.4 LTS.
> - ✅ **Fase 1 & 1.5** — Pengamanan 8 lapis, Tata Kelola 5 Role TJKT, Audit Log *immutable*, Dark/Light Mode, Deploy VPS Docker.
> - ✅ **Fase 2** — 3 Klasifikasi Barang (Satuan, Wadah Massal, BHP), 9 Kategori TJKT + Auto-Code, Barang Masuk / Pengadaan + Foto Privat + Rollback Atomik, Status `Terpasang Tetap` / `Komponen Induk` / `Afkir`, Delegasi KKK → Toolman.
> - ✅ **Fase 2.5** — Katalog Master 155+ TJKT (`TjktCatalogSeeder`), Cetak QR 5 Preset Monokrom `#000000` (`INVENTARIS TJKT`), Pelacakan Status Cetak, & **Export Native Brother P-touch Editor 6 (`.lbxs` database tertanam siap Auto-Cut PT-P750W)**.
> - ✅ **Fase 3A & 3B** — Kit Custom 1× Scan, Keranjang Pinjam 1 Layar (tanpa PIN 6 digit), Mode Harian vs Berjangka, ACC Selektif Alat Kritis, Pengembalian Parsial Wajib Foto Kamera + Antrean Verifikasi, & Tiket Kerusakan/Servis (`SRVS-YYYY-####`).
> - ✅ **UX & Tata Kelola Terbaru** — 1 Menu Tunggal `Akun & Pengguna` (`@smkw9jepara.sch.id`), Rotasi 1-Klik Siswa ↔ Admin Prakerin oleh Toolman, Menu `Cek Alat (Scan QR)`, & **Dashboard Peminjam Mobile-First**.
> - ⏳ **Fase 4** — Rekap Global Nilai Aset (`Rp`) per Sumber Anggaran / Kategori / Ruangan (KIR) & Export Laporan PDF/Excel KKK.
> - ⏳ **Fase 5** — Hardening VPS & Otomasi CI/CD Rilis.

---

## Daftar Isi

1. [Ringkasan & Alur Kerja](#1-ringkasan--alur-kerja)
2. [Fitur per Modul](#2-fitur-per-modul)
3. [Tata Kelola 5 Role & Keamanan](#3-tata-kelola-5-role--keamanan)
4. [Persyaratan Sistem](#4-persyaratan-sistem)
5. [Deploy Produksi ke VPS via Docker (Cara B — Tanpa Build)](#5-deploy-produksi-ke-vps-via-docker-cara-b--tanpa-build)
6. [Instalasi Lokal (Development)](#6-instalasi-lokal-development)
7. [Konfigurasi Environment (.env)](#7-konfigurasi-environment-env)
8. [Struktur Database](#8-struktur-database)
9. [Operasional Harian](#9-operasional-harian)
10. [Pemecahan Masalah (Troubleshooting)](#10-pemecahan-masalah-troubleshooting)
11. [Testing](#11-testing)
12. [Alur Kerja Git & Update VPS](#12-alur-kerja-git--update-vps)
13. [Kredit & Lisensi](#13-kredit--lisensi)

---

## 1. Ringkasan & Alur Kerja

LATEKAJE v4 menyatukan seluruh siklus hidup alat jurusan TJKT — mulai dari pengadaan barang masuk, pencetakan stiker QR, cek cepat alat, peminjaman multi-item dalam 1 layar (tanpa PIN 6 digit), pengembalian penuh/parsial dengan bukti foto, hingga pelacakan perbaikan dan afkir:

```text
1. BARANG MASUK & LABEL QR
   Barang Masuk (Repeater Aset + BHP + Foto Rombongan Privat)
     → Otomatis generate Unit Satuan (TJKT-<KAT>-####), stok Wadah Massal, & stok BHP
     → Cetak QR 5 Preset Monokrom (#000000) langsung lewat browser (A4/F4/A3)
       atau 1-klik unduh file native Brother P-touch Editor 6 (.lbxs) untuk PT-P750W.

2. PINJAM ALAT (KERANJANG 1 LAYAR — TANPA PIN 6 DIGIT)
   Scan beruntun: Unit Satuan + Kit Custom (1× Scan) + Wadah Massal (qty)
     • Di HP/Tablet (HTTPS): kamera belakang otomatis menyala tanpa memunculkan keyboard virtual.
     • Di PC/Laptop: kamera default mati & input otomatis fokus untuk USB 2D QR Scanner (Enter → Beep → Refocus).
     • Pilih jenis pinjam: Harian atau Berjangka (Jangka Panjang — wajib estimasi kembali & lokasi pakai).
     • Peminjam Mandiri: alat rutin langsung Aktif; alat/kit kritis & Berjangka masuk antrean "Menunggu ACC" KKK/Toolman.
     • Petugas (KKK/Toolman): tersedia tombol "Pinjam Atas Nama Saya" & Auto-ACC di loket Gudang TJKT.

3. KEMBALI ALAT (PENUH / PARSIAL + BUKTI FOTO + VERIFIKASI)
   Buka halaman Pengembalian (/admin/loans/{id}/return) → scan ulang QR tiap item (atau pilih parsial)
     • Mode Mandiri (Siswa/Guru/Karyawan): WAJIB scan ulang QR + WAJIB foto kamera langsung (capture="environment")
       → status masuk "Menunggu Verifikasi" (unit tetap terkunci sampai dicek fisik).
     • Verifikasi KKK / Toolman: periksa foto privat inline → "Verifikasi Kembali" (bisa langsung lapor kerusakan
       temuan cek fisik yang otomatis membuka Tiket Kerusakan/Servis) atau "Tolak Kembali" dengan alasan.
     • Mode Petugas: langsung terverifikasi (penuh maupun parsial) tanpa menghambat antrean loket.
```

**Aturan integritas yang ditegakkan di backend & database:**

| Aturan | Penegakan |
|---|---|
| 1 unit = maks 1 pinjaman aktif | `LoanService` (`lockForUpdate`) + constraint unik DB (`active_item_id`) |
| Unit rusak / terpasang tetap / afkir tidak bisa dipinjam | Validasi form + `LoanService` + `AssetInstallationService` |
| Pembatalan batch barang masuk anti-korupsi data | `ProcurementService` menolak rollback bila ada unit sedang dipinjam, komponen terpasang, atau stok BHP sudah terpakai |
| Hapus unit ber-riwayat tetap menjaga histori | `asset_item_id` `nullOnDelete` + proteksi `AssetItemPolicy` untuk unit aktif |
| Akun peminjam anti-yatim | `MemberAccountSync` menyinkronkan `users` ⇄ `members` otomatis 2 arah |
| Akun nonaktif langsung terputus | `CodeUserProvider` + penghapusan sesi DB + middleware `EnsureUserIsActive` |
| Password awal anggota (`DDMMYYYY`) | `EnsurePasswordChanged` mengarahkan ke Profil sampai password pribadi diganti |

---

## 2. Fitur per Modul

### Dashboard Petugas & Dashboard Peminjam (Mobile-First)
- **Dashboard Petugas (`Super Admin`, `KKK`, `Toolman`, `Admin Prakerin`)**: ringkasan total unit, siap pakai, dipinjam, terpasang tetap, karantina, alert **Stok Bahan Habis Pakai Menipis**, grafik Kondisi & Lokasi, grafik tren 6 bulan, tabel Pinjaman Aktif, Unit Perlu Perhatian, serta tabel **Belum Kembali** (format durasi progresif `Bulan Hari Jam Menit`, memisahkan pinjaman Berjangka yang belum jatuh tempo, + tombol Kirim Rekap WA).
- **Dashboard Peminjam (`role = users`)**: antarmuka *mobile-first* dengan privasi ketat (`BorrowerWelcomeWidget`: sapaan personal, badge identitas, 3 tombol cepat `Pinjam Alat`/`Cek Alat`/`Semua Riwayat`, pengingat keterlambatan/verifikasi, & 3 statistik pribadi; `BorrowerActiveLoansWidget`: tanggungan & pengajuan miliknya + tombol 1-klik `Kembalikan`; `BorrowerCatalogAvailabilityWidget`: pencarian cepat ketersediaan alat praktik operasional TJKT tanpa harga `Rp`, tanpa nama peminjam lain, & tanpa unit terpasang permanen/Afkir).

### Inventaris 3 Klasifikasi, 9 Kategori TJKT, & Katalog Master
- **9 Kategori Aset TJKT** (`asset_categories`): `NET` (Networking & Server), `FO` (Fiber Optik FTTH/GPON), `PC` (Komputer/Laptop/Display), `CMP` (Komponen & Sparepart PC), `IOT` (IoT/Mikrokontroler/Sensor), `TLS` (Perkakas & Alat Servis), `ACC` (Aksesori & Peripheral), `KBL` (Kabel & Kelistrikan), dan `SRP` (Sarana & Prasarana Ruangan / KIR) dengan **auto-generate kode aset (`TJKT-<KAT>-###`) & kode QR unit (`TJKT-<KAT>-####`)**.
- **3 Klasifikasi Barang**:
  1. **Unit Satuan (`assets` → `asset_items`)**: QR unik per unit, `S/N Pabrik` terpisah, `Titik Simpan / Rak` (`storage_spot`), pelacakan status cetak QR, harga perolehan privat (hanya KKK/Super Admin), serta aksi **Pasang Tetap** (ruangan atau sebagai **Komponen Induk** seperti RAM/SSD di dalam PC via `parent_asset_item_id`), **Copot ke Stok**, & **Tandai Afkir**.
  2. **Wadah Pinjam Massal (`bulk_stocks`)**: 1 QR di wadah/box/rak untuk kabel & aksesori standar (kabel power, patchcord UTP, HDMI/VGA), dipinjam berdasarkan `qty`, wajib kembali, lengkap dengan aksi koreksi stok opname ter-audit.
  3. **Bahan Habis Pakai (`consumables`)**: menu terpisah tanpa barcode (jumper IoT, RJ45, timah, sleeve FO, dll.) dengan riwayat transaksi masuk/pakai & peringatan stok menipis.
- **Katalog Master TJKT (`TjktCatalogSeeder`)**: seeder 100% idempoten berisi **155+ item terverifikasi** (129 Katalog Aset + 26 Bahan Habis Pakai, stok fisik awal `0`, spek teknis asli datasheet).

### Barang Masuk (Pengadaan) & Sumber Anggaran
- **Sumber Anggaran (`funding_sources`)**: relasi 1-to-Many ke transaksi pengadaan (`BOS`, `BANPEM`, `Kas TJKT`, `Komite`, `CSR`, dll.) dengan agregasi otomatis total unit & estimasi nilai (`Rp`, khusus KKK/Super Admin).
- **Barang Masuk (`procurements`)**: 2 tipe batch (**Pengadaan / Barang Baru** & **Inventaris Lama / Saldo Awal**), 1 form Repeater untuk mencatat banyak **Aset (satuan/massal) sekaligus Bahan Habis Pakai (BHP)** + tombol inline `+ Buat Aset Baru`, upload **1–10 foto fisik rombongan** (auto-compress 2 lapis di browser hingga maks 20 MB mentah → `≤1600px` JPEG & disanitasi via `SecureImageService` ke disk privat `/files/procurements/{id}/photos/{index}`), **halaman Detail Batch** lengkap dengan tab Daftar Unit & Rincian BHP, **tombol 1-klik `Cetak QR Batch Ini`**, **Edit Cerdas Atomik** untuk **KKK, Super Admin, & Toolman saat Delegasi ON** (non-harga — menjaga harga KKK tetap utuh, memperbarui rak/lokasi/SN pabrik & tambah/kurang/hapus baris langsung tanpa mengubah QR lama, dengan guard anti-hapus unit dipinjam/Kit/BHP terpakai), serta **Reset / Pembatalan Batch Atomik** (khusus KKK & Super Admin) tanpa meninggalkan data yatim.

### Cetak QR 5 Preset Monokrom & Native Brother P-touch Editor 6 (`.lbxs`)
Halaman `/print-qr` (dilindungi Gate `print:AssetItem`) mendukung filter `Belum Dicetak`, `Semua Unit`, `Batch Barang Masuk`, `Wadah Massal` (`type=bulk`), & `Kit Custom` (`type=kit`), lengkap dengan checkbox opsional **`Tampilkan Lokasi di Stiker`** (default mati untuk unit satuan agar tetap valid saat berpindah ruangan; default aktif untuk wadah massal & kit) serta tombol **`Cetak & Tandai Sudah Dicetak`**:

| Preset | Ukuran | Media Target | Kegunaan Utama |
|---|---|---|---|
| **XXS · Micro** (`micro_12x12`) | `12 × 12 mm` | Pita TZe 12mm Putih *(pita hemat `14mm`, 1 stiker kotak tunggal, tidak ganda)* | Sensor mini (DHT11/22, modul kecil) |
| **XS · Mini** (`mini_12`) | `40 × 12 mm` | Pita TZe 12mm Putih | ESP8266/ESP32, relay, breadboard, adaptor kecil |
| **CF · Cable Flag** (`flag_12`) | `72 × 12 mm` | Pita TZe 12mm Kuning | Bendera lipat dua sisi (sayap kanan cermin + garis lipat putus-putus) untuk kabel |
| **M · Sedang** (`medium_24`) | `55 × 24 mm` | Pita TZe 24mm Putih / Kuning *(Alat Kritis / Kit)* | MikroTik, Switch, AP, Splicer, OTDR, Tools, Box Kit |
| **L/XL · Detail** (`detail_a4`) | Kartu Detail | Kertas Stiker / HVS A4, F4/Folio, A3 *(+ Offset Slot Kosong)* | PC, Monitor, Rack, proyektor, atau cetak hemat lembar |

- **Export Native Brother P-touch Editor 6 (`.lbxs`)**: 1 klik langsung menghasilkan file Label Set resmi (ZIP datar UTF-8 tanpa BOM berisi `config.json`, `Database.csv` kolom posisional `F1..F5`, & template `.lbx` terhubung otomatis ke database) untuk printer **Brother PT-P750W** siap **Auto-Cut**. Seluruh 4 preset thermal diselaraskan penuh dengan preview web (panjang pita tepat `14mm`/`40mm`/`72mm`/`55mm`, QR proporsional besar pada grid 180-DPI, bobot huruf identik, & `Micro 12×12mm` tunggal anti-ganda).
- **Excel Cadangan (`.xlsx`)**: tersedia sebagai cadangan *Database Connect* manual dengan proteksi anti *CSV/Excel Formula Injection*.

### Kit Custom 1× Scan, Peminjaman, Pengembalian Parsial & Tiket Servis
- **Master Kit Custom (`kits`)**: 1 box ber-QR (`TJKT-KIT-####`) berisi kumpulan unit fisik + opsional kabel massal, mutasi anggota terlacak di Audit Log.
- **Keranjang Pinjam 1 Layar (`CreateLoan`)**: gaya kasir (`scan → scan → Pinjam`), mendukung campuran **Unit Satuan + Kit + Wadah Massal**, mode **Harian vs Berjangka (Jangka Panjang)**, dan **ACC Selektif** (`Menunggu ACC` → tombol `Setujui (ACC)` / `Tolak` oleh KKK/Toolman).
- **Pengembalian Interaktif (`ReturnLoan`)**: penuh/parsial per unit & qty wadah massal, scan ulang QR, foto kamera langsung auto-compress di browser & tersimpan privat (`/files/loan-returns/{id}/photo`), serta **Antrean Verifikasi KKK/Toolman** ber-badge notifikasi.
- **Tiket Kerusakan & Riwayat Servis (`damage_tickets`, `SRVS-YYYY-####`)**: bisa dibuat dari aksi cepat Data Unit maupun langsung saat verifikasi pengembalian; otomatis mengkarantina unit ke Gudang TJKT, foto bukti auto-compress & privat (`/files/damage-tickets/{id}/photo`), alur `Dilaporkan → Proses Servis → Selesai (Kembali Baik)` atau `Setujui Afkir` (khusus KKK/Super Admin), serta biaya servis (`Rp`) privat bagi KKK/Super Admin.

### Akun & Pengguna (1 Pintu) & Cek Alat (Scan QR)
- **1 Menu Tunggal `Akun & Pengguna` (`UserResource`)**: menyatukan manajemen akun & profil peminjam (tabel `members` disinkronkan otomatis di balik layar), memakai domain resmi **`<nis_atau_nip>@smkw9jepara.sch.id`**, tab peran (`Semua`, `Pengelola / Prakerin`, `Guru & Karyawan`, `Siswa`), Import CSV + Template CSV, Reset Password Awal (`DDMMYYYY`), Ubah Grup/Naik Kelas Massal, dan **tombol 1-klik `Jadikan Admin Prakerin` / `Kembalikan ke Peminjam`** oleh Toolman tanpa memutus tautan kelas maupun riwayat pinjaman.
- **Menu `Cek Alat (Scan QR)` (`/admin/scan-lookup`)**: tersedia untuk seluruh pengguna (termasuk peminjam) untuk memindai QR penuh, kode pendek stiker Micro (`IOT-0014`), `S/N` pabrik, QR Kit, QR Wadah Massal, maupun Kode Katalog guna mengecek spesifikasi, status ketersediaan, & tombol 1-klik **`Pinjam Alat Ini`** (harga & nama peminjam lain otomatis disembunyikan sesuai peran).

### Log Aktivitas & Setting
- **Log Aktivitas Berbasis Role (`activity_logs`)**: *append-only* & *immutable* dengan *auto-redact* field sensitif (`password`, `secret`, `token`, `pass`, `pin`). Super Admin & KKK melihat semua log; Toolman & Admin Prakerin melihat log operasional lapangan; Peminjam hanya melihat riwayat pinjam miliknya sendiri.
- **Setting (`NotificationSettings`)**: Bahasa (`ID`/`EN`), **Tata Kelola TJKT** (Toggle ON/OFF **Delegasi KKK → Toolman** dengan batas waktu otomatis + **Mode Ketat Barang Baru**), **Mode Perawatan Pintar** (tamu, Peminjam, & Admin Prakerin melihat halaman perawatan 503 resmi TJKT dengan pesan kustom, sedangkan **Super Admin, KKK, & Toolman** tetap bisa login normal di `/admin/login` dari perangkat mana saja lengkap dengan banner pengingat), API Token Sanctum (khusus Super Admin), serta **GOWA WhatsApp** (dukungan multi-device `Device ID` / `X-Device-Id` + normalisasi `08... → 628...`) & **Webhook** terenkripsi *at-rest* (`enc::`) + anti-SSRF (`SafeUrl`).

---

## 3. Tata Kelola 5 Role & Keamanan

| Hak Akses / Modul | Super Admin (Tim IT) (`superadmin`) | KKK (Ketua Jurusan) (`admin`) | Toolman / Teknisi (`staff`) | Admin Prakerin (`assistant`) | Peminjam: Siswa/Guru/Karyawan (`users`) |
|---|---|---|---|---|---|
| Dashboard Petugas & Data per Lokasi | ✅ | ✅ | ✅ | ✅ | ❌ *(Dashboard Peminjam khusus)* |
| Cek Alat (Scan QR) (`/admin/scan-lookup`) | ✅ | ✅ | ✅ | ✅ | ✅ *(tanpa harga & peminjam lain)* |
| Akun & Pengguna | ✅ *(+ ACL & API Token)* | ✅ *(kecuali Super Admin)* | ✅ *(`Peminjam` & `Prakerin`, rotasi 1-klik, tanpa hapus)* | ❌ | ❌ |
| Setting Notifikasi, Tata Kelola & Perawatan | ✅ *(+ API Token)* | ✅ *(non-token)* | ❌ | ❌ | ❌ |
| Log Aktivitas (Read-Only, Immutable) | Semua log | Semua log | Log operasional saja | Log operasional saja | 🔒 Milik sendiri saja |
| Master Aset, Kategori, Lokasi, Grup | ✅ | ✅ | Lihat *(+ ubah saat Delegasi ON)* | Lihat saja | ❌ |
| Sumber Anggaran & Harga (`Rp`) | ✅ | ✅ | ❌ *(tersembunyi)* | ❌ | ❌ |
| Barang Masuk / Pengadaan | ✅ | ✅ | Lihat *(+ input & edit non-harga saat Delegasi ON, tanpa hapus)* | ❌ | ❌ |
| Unit Fisik, Kit Custom, Wadah Massal, BHP | ✅ | ✅ | Tambah/Ubah *(tanpa hapus permanen)* | Operasional terbatas | ❌ |
| Cetak QR (`/print-qr`) & Export `.lbxs`/`.xlsx` | ✅ | ✅ | ✅ | ✅ | ❌ (`403`) |
| Pinjam & Kembali Alat | ✅ *(+ Tutup Paksa)* | ✅ | ✅ | ✅ *(reguler)* | 🔒 Mandiri (wajib foto kembali) |
| ACC Alat Kritis / Berjangka & Verifikasi Kembali | ✅ | ✅ | ✅ | ❌ (`403`) | ❌ |
| Tiket Kerusakan / Servis & Persetujuan Afkir | ✅ *(+ Afkir & Biaya)* | ✅ *(+ Afkir & Biaya)* | Kelola servis *(tanpa Afkir/Biaya)* | Lapor saja | ❌ |

**Lapisan Pengamanan Utama:**
- Seluruh foto sensitif (`returns`, `procurements`, `damage-tickets`) dikompres otomatis 2 lapis (di browser pemakai hingga maks 20 MB mentah → `≤1600px` JPEG, lalu disanitasi ulang + auto-orientasi EXIF & re-encode JPEG bersih lewat `SecureImageService` untuk membuang EXIF/polyglot) ke disk privat `storage/app/private/` dan disajikan lewat `PrivateFileController` dengan cek policy + header `Cache-Control: private, no-store` & `X-Content-Type-Options: nosniff`.
- `html5-qrcode@2.3.8` di-bundle lokal di `public/js/vendor/html5-qrcode.min.js` (0 dependensi CDN luar).
- Global `SecurityHeaders`: `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy: camera=(self), microphone=(), geolocation=()`, dan HSTS saat HTTPS.
- `TRUSTED_PROXIES` dibatasi via `.env` (bukan wildcard `*`) + anti-SSRF `SafeUrl` pada GOWA/Webhook.

---

## 4. Persyaratan Sistem

- **PHP**: `^8.3` (rekomendasi **PHP 8.4** di produksi) dengan ekstensi `bcmath`, `ctype`, `fileinfo`, `gd`, `intl`, `mbstring`, `openssl`, `pdo_mysql`, `simplexml`, `tokenizer`, `xml`, `zip`.
- **Database**: MySQL ≥ 8.0 / **MySQL 8.4 LTS** (atau MariaDB ≥ 10.4).
- **Composer 2** (sudah terpasang bawaan di image Docker `webdevops/php-nginx:8.4-alpine`).
- **HTTPS valid di produksi** — kamera scanner QR (`getUserMedia`) & foto pengembalian wajib berjalan di *secure context* (`https://`).

---

## 5. Deploy Produksi ke VPS via Docker (Cara B — Tanpa Build)

Template siap pakai tersedia di [`deploy/docker-eskasongo/`](deploy/docker-eskasongo/):
- [`deploy/docker-eskasongo/docker-compose.yml`](deploy/docker-eskasongo/docker-compose.yml) — image `webdevops/php-nginx:8.4-alpine` (`FPM_PM_MAX_CHILDREN=5`, tanpa exposed `ports:`, terhubung ke external network `app-network`).
- [`deploy/docker-eskasongo/env.vps.example`](deploy/docker-eskasongo/env.vps.example) — template `.env` produksi bebas rahasia.
- [`deploy/docker-eskasongo/README-DEPLOY.md`](deploy/docker-eskasongo/README-DEPLOY.md) — panduan deploy lengkap khusus VPS `eskasongo`.

### Ringkasan Langkah Deploy Pertama

#### 1. Buat Database & User Terisolasi di `core-db-mysql`
```bash
docker exec -it core-db-mysql mysql -u root -p
```
```sql
CREATE DATABASE IF NOT EXISTS smk_latekaje CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'smk_latekaje'@'%' IDENTIFIED BY 'GANTI_PASSWORD_DB_YANG_KUAT';
GRANT ALL PRIVILEGES ON smk_latekaje.* TO 'smk_latekaje'@'%';
FLUSH PRIVILEGES;
EXIT;
```

#### 2. Siapkan Folder Stack & Clone Branch `latekaje-v4`
```bash
mkdir -p /home/eskasongo/docker/smk-latekaje-web
cd /home/eskasongo/docker/smk-latekaje-web

git clone -b latekaje-v4 https://github.com/ltfnproject/latekaje.git src
cp src/deploy/docker-eskasongo/docker-compose.yml ./docker-compose.yml
cp src/deploy/docker-eskasongo/env.vps.example ./src/.env
chmod 600 ./src/.env
nano ./src/.env   # Isi DB_PASSWORD, SUPERADMIN_EMAIL, SUPERADMIN_PASSWORD, APP_URL
```

#### 3. Siapkan Folder Writable & Jalankan Container
```bash
mkdir -p src/bootstrap/cache \
  src/storage/app/private/returns \
  src/storage/app/private/procurements \
  src/storage/app/private/damage-tickets \
  src/storage/app/public \
  src/storage/framework/cache/data \
  src/storage/framework/sessions \
  src/storage/framework/testing \
  src/storage/framework/views \
  src/storage/logs

docker compose up -d
```

#### 4. Atur Permission (`application`, Tanpa `chmod 777`), Install Vendor & Inisialisasi
```bash
docker exec smk-latekaje-web chown application:application /var/www/html/.env
docker exec smk-latekaje-web chmod 600 /var/www/html/.env
docker exec smk-latekaje-web chown -R application:application /var/www/html/public /var/www/html/storage /var/www/html/bootstrap/cache
docker exec smk-latekaje-web chmod -R ug+rwx /var/www/html/storage /var/www/html/bootstrap/cache

docker exec smk-latekaje-web composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
docker exec smk-latekaje-web chown -R application:application /var/www/html/vendor /var/www/html/public /var/www/html/storage /var/www/html/bootstrap/cache

docker exec -u application smk-latekaje-web php artisan optimize:clear
docker exec -u application smk-latekaje-web php artisan key:generate --force
docker exec -u application smk-latekaje-web php artisan migrate --force --seed
# Opsional: seed katalog master 155+ alat & BHP TJKT (idempoten, stok awal 0):
docker exec -u application smk-latekaje-web php artisan db:seed --class=TjktCatalogSeeder --force
docker exec -u application smk-latekaje-web php artisan storage:link
docker exec -u application smk-latekaje-web php artisan optimize
```

#### 5. Proxy Host & SSL (`core-proxy-npm`) + Scheduler
- **Proxy Host**: `inv.tjkt.smkw9jepara.sch.id` → `http://smk-latekaje-web:80` (**Block Common Exploits**: ON, **Websockets**: ON, **Force SSL** + **HTTP/2**).
- **Backup berkala**: `mysqldump` DB `smk_latekaje` + arsip `src/storage/app/private/`.
- **Cron Scheduler** (rekap WA otomatis):
  ```cron
  * * * * * docker exec -u application smk-latekaje-web php artisan schedule:run >> /dev/null 2>&1
  ```

---

## 6. Instalasi Lokal (Development)

```bash
git clone -b latekaje-v4 https://github.com/ltfnproject/latekaje.git
cd latekaje
cp .env.example .env
composer install
php artisan key:generate
# Buat database `latekaje` dan `latekaje_testing` di MySQL lokal (Laragon/XAMPP/Docker)
php artisan migrate --seed
# Opsional: muat katalog master 155+ alat & BHP TJKT (stok awal 0)
php artisan db:seed --class=TjktCatalogSeeder
php artisan storage:link
php artisan serve
```

> **Catatan Windows + OneDrive:** Jika proyek dibuka di folder sinkronisasi OneDrive dan muncul error `bootstrap/cache directory must be present and writable`, hilangkan atribut `ReadOnly` dengan:
> ```powershell
> attrib -R "bootstrap\cache" /D
> attrib -R "storage" /S /D
> ```

---

## 7. Konfigurasi Environment (`.env`)

Acuan resmi ada di [`.env.example`](.env.example) (lokal) dan [`deploy/docker-eskasongo/env.vps.example`](deploy/docker-eskasongo/env.vps.example) (produksi):

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://inv.tjkt.smkw9jepara.sch.id
APP_TIMEZONE=Asia/Jakarta
APP_LOCALE=id

DB_CONNECTION=mysql
DB_HOST=core-db-mysql
DB_DATABASE=smk_latekaje
DB_USERNAME=smk_latekaje
DB_PASSWORD=GANTI_PASSWORD_DB_YANG_KUAT

SUPERADMIN_NAME="Tim IT TJKT"
SUPERADMIN_EMAIL="admin@tjkt.smkw9jepara.sch.id"
SUPERADMIN_PASSWORD="GANTI_PASSWORD_SUPERADMIN_KUAT"
SEED_DEMO=false

# Pengaturan Keamanan LATEKAJE v4
TRUSTED_PROXIES=172.16.0.0/12
ALLOW_GENERIC_KIOSK=false
# Host internal tepercaya untuk GOWA/Webhook (pisahkan koma, misal: core-gowa,100.64.0.10)
SAFE_URL_ALLOWED_HOSTS=
```

> **Jangan pernah commit file `.env` asli ke Git.**

---

## 8. Struktur Database

Entitas utama LATEKAJE v4:

- **Akun & Organisasi**: `users` ⇄ `members` (`MemberAccountSync`, `member_type` `student|teacher|employee`, `birth_date`, email `@smkw9jepara.sch.id`), `groups`, `locations`.
- **Inventaris & Katalog**: `asset_categories` (9 kategori TJKT), `assets` (`tracking_mode`, `requires_approval`, `default_qr_preset`), `asset_items` (`nomor_seri_atau_qr`, `serial_number_pabrik`, `storage_spot`, `status`: `tersedia|dipinjam|terpasang|afkir`, `parent_asset_item_id`, `procurement_id`, `purchase_price`, `qr_printed_at`, `qr_print_count`).
- **Pengadaan & Stok Lain**: `funding_sources`, `procurements` (`photo_paths` privat), `procurement_items`, `procurement_consumables`, `bulk_stocks` (wadah massal ber-QR), `consumables`, `consumable_transactions`.
- **Kit, Sirkulasi & Servis**: `kits`, `kit_items`, `loans` (`loan_code`, `loan_type` `daily|long_term`, `requires_approval`, `approved_by/at`, `verified_by/at`, `due_at`, `usage_location`, guard unik `active_item_id`), `loan_items`, `loan_returns` (pengembalian parsial & antrean verifikasi foto privat), `damage_tickets` (`SRVS-YYYY-####`).
- **Sistem & Audit**: `activity_logs` (*append-only* ter-redaksi), `settings` (enkripsi `enc::`), `recap_logs`.

---

## 9. Operasional Harian

| Tugas | Langkah Cepat |
|---|---|
| Catat barang datang / inventaris lama | **Barang Masuk → Tambah** → pilih tipe & sumber anggaran → tambah baris Aset/BHP (atau `+ Buat Aset Baru`) + foto rombongan → **Simpan** → klik **`Cetak QR Batch Ini`** |
| Cetak stiker QR ke Brother PT-P750W | Buka **Data Unit/QR → Cetak QR Belum Dicetak** (atau dari batch Barang Masuk) → pilih preset pita (`XXS`/`XS`/`CF`/`M`) → klik **`P-touch 6 (.lbxs)`** → buka file `.lbxs` di Brother P-touch Editor 6 → **Print (All Records)** |
| Cetak stiker QR di kertas A4/F4/A3 | Di `/print-qr`, pilih media **Kertas A4 / F4 / A3**, atur **Offset Slot** jika memakai sisa lembar stiker, lalu klik **Cetak & Tandai Sudah Dicetak** |
| Buat paket alat praktikum 1× scan | **Kit Custom → Tambah Kit** → tambahkan anggota Unit Satuan / Wadah Massal → cetak stiker QR box kit |
| Pinjam alat (loket Toolman / mandiri) | **Peminjaman → Pinjam Alat** → scan beruntun QR Unit / Kit / Wadah Massal pakai USB Scanner atau Kamera HP → pilih jenis (`Harian`/`Berjangka`) → **Simpan** |
| Pengembalian & verifikasi foto | **Peminjaman → Kembalikan** → scan ulang item (penuh/parsial) + ambil foto kamera langsung → KKK/Toolman buka antrean **Menunggu Verifikasi** → cek foto → **Verifikasi Kembali** / **Tolak** |
| Lapor & pantau perbaikan alat rusak | Klik **Lapor Rusak** di Data Unit (atau langsung saat verifikasi kembali) → pantau di menu **Tiket Kerusakan / Servis** hingga selesai servis atau **Setujui Afkir** (KKK) |
| Tambah siswa/guru massal & rotasi Prakerin | **Akun & Pengguna → Template CSV / Import CSV** (password awal `DDMMYYYY`, email `@smkw9jepara.sch.id`); Toolman/KKK dapat klik **`Jadikan Admin Prakerin`** / **`Kembalikan ke Peminjam`** pada baris siswa |
| Cek info & ketersediaan cepat di lapangan | Buka **Cek Alat (Scan QR)** → scan stiker QR alat (termasuk stiker Micro 12×12mm) → lihat status atau klik **`Pinjam Alat Ini`** |
| Delegasi sementara input aset ke Toolman | Akun KKK buka **Setting → Tata Kelola TJKT** → nyalakan **Delegasi KKK → Toolman** (pilih durasi otomatis mati; kolom harga tetap tersembunyi) |

---

## 10. Pemecahan Masalah (Troubleshooting)

| Gejala | Penyebab → Solusi |
|---|---|
| `file_get_contents(/var/www/html/.env): Permission denied` di Docker | File `.env` masih dimiliki `root:root` mode `600`. Jalankan `chown application:application /var/www/html/.env && chmod 600 /var/www/html/.env`, lalu `php artisan optimize:clear` dan ulangi perintah artisan. |
| `symlink(): Permission denied` saat `storage:link` | Folder `public/` masih dimiliki `root`. Jalankan `chown -R application:application /var/www/html/public`. |
| Kamera QR tidak muncul di HP | Pastikan halaman dibuka melalui **HTTPS** (`https://...`), beri izin kamera di browser, dan hindari *in-app browser* terbatas. |
| USB 2D Scanner mengetik ke tempat lain / tidak otomatis masuk | Pastikan input scan sedang fokus (default otomatis fokus di PC/Laptop), dan konfigurasi akhiran (*suffix*) USB Scanner adalah `Enter (CR)`. |
| File `.lbxs` tidak memunculkan tabel database | Pastikan dibuka menggunakan **Brother P-touch Editor 6** (bukan P-touch Editor 5 lama). Untuk P-touch Editor lama, gunakan tombol **Excel Cadangan (`.xlsx`)**. |
| GOWA/Webhook ditolak `[blocked]` (SSRF) | Target berada di jaringan privat/Tailscale (`100.64.x.x`). Daftarkan hostname/IP tepercaya di `SAFE_URL_ALLOWED_HOSTS` pada `.env`, lalu jalankan `php artisan optimize`. *(IP metadata cloud `169.254.0.0/16` selalu diblokir.)* |
| Import CSV menumpuk di kolom A di Excel | Excel regional Indonesia memakai pemisah `;`. Gunakan tombol **Template CSV** bawaan aplikasi. |
| Redirect ke `http://` di balik Nginx Proxy Manager | Pastikan `APP_URL=https://...`, `TRUSTED_PROXIES=172.16.0.0/12`, dan **Force SSL** aktif di NPM. |

---

## 11. Testing

Suite pengujian dijalankan pada database terisolasi `latekaje_testing` (`phpunit.xml`). Pastikan cache konfigurasi dibersihkan dulu (`php artisan optimize:clear`) sebelum menjalankan pengujian lokal:

```bash
php artisan optimize:clear
php artisan test
```

Cakupan pengujian terverifikasi (**47 passed, 1 skipped — 3.089 assertions**):
- `SecurityHardeningTest`: proteksi `/print-qr`, halaman Lokasi, widget, anti-IDOR `LoanPolicy` & foto bukti privat + sanitasi polyglot, tata kelola role, enkripsi `Setting`, anti-SSRF `SafeUrl`, akun nonaktif & `must_change_password`, login `DDMMYYYY`, bundle lokal `html5-qrcode`, `SecurityHeaders`, dan redaksi `ActivityLogger`.
- `AccountMemberUnificationTest` & `UnifiedAccountManagementTest`: sinkronisasi 2 arah `users` ⇄ `members`, domain `@smkw9jepara.sch.id`, isolasi RBAC Toolman/KKK, rotasi 1-klik Siswa ↔ Admin Prakerin, `Cek Alat (Scan QR)`, serta **Dashboard Peminjam Mobile-First**.
- `Phase2InventoryTest`: 9 kategori TJKT + auto-code, delegasi KKK → Toolman, mode ketat barang baru, barang masuk Aset + BHP + foto privat + rollback atomik, barang terpasang tetap & komponen induk, afkir, wadah massal, bahan habis pakai, dan visibilitas audit log per role.
- `Phase25PrintAndCatalogTest`: 5 preset monokrom `/print-qr`, filter `show_location`, pelacakan status cetak, Export `.csv`/`.xlsx`/`.lbx`/`.zip`, serta validasi ketat **`.lbxs` Brother P-touch Editor 6** (ZIP 3 entri UTF-8 tanpa BOM, `Database.csv` `F1..F5`, `charLen`, batas cetak pita `12mm`/`24mm`, dan desain 3/4 baris selaras preview web).
- `Phase3ACheckoutAndKitTest` & `Phase3BReturnVerificationAndTicketsTest`: Kit Custom 1× Scan, Keranjang Checkout 1 Layar tanpa PIN, mode Harian vs Berjangka, ACC selektif, pengembalian parsial/penuh wajib foto kamera (auto-compress 2 lapis + auto-orient EXIF), antrean verifikasi KKK/Toolman, dan Tiket Kerusakan/Servis.
- `ThemeModeTest`, `LoanDurationFormatTest`, & uji fungsional/smoke (`AdminSmokeTest`, `AccountSecurityTest`, `CodeLoginTest`, `KioskTest`, `LoginRedirectTest`, `MemberLoanVisibilityTest`, `WsListenerTest`).

---

## 12. Alur Kerja Git & Update VPS

- **Pengembangan**: seluruh fitur v4 dikerjakan pada branch **`latekaje-v4`** dan diverifikasi penuh dengan `php artisan test` + `php artisan optimize` sebelum di-push.
- **Menjadikan `latekaje-v4` sebagai halaman depan GitHub**: di GitHub buka **Settings → General → Default branch** → ubah ke **`latekaje-v4`** *(branch `main` v3 tetap tersimpan aman sebagai arsip historis)*.
- **Update rutin di VPS `eskasongo`** setelah `git push origin latekaje-v4`:

```bash
cd /home/eskasongo/docker/smk-latekaje-web/src && git pull origin latekaje-v4 \
  && docker exec -it smk-latekaje-web php artisan migrate --force \
  && docker exec -it smk-latekaje-web php artisan optimize:clear \
  && docker exec -it smk-latekaje-web php artisan optimize
```

---

## 13. Kredit & Lisensi

- **Pengembang v4**: **Lutfi Nurohman — LTFN Project** (KKK TJKT SMK Walisongo Pecangaan)
- **Perintis Fondasi (v1–v3)**: **Alfin** (Toolman TJKT SMK Walisongo Pecangaan)
- **Institusi**: Jurusan Teknik Jaringan Komputer dan Telekomunikasi (**TJKT**) — **SMK Walisongo Pecangaan**, Jepara
- **Lisensi**: [MIT License](LICENSE)
