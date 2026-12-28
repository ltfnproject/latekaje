# LATEKAJE v4 — Sistem Inventaris & Peminjaman Alat TJKT

![Laravel 13](https://img.shields.io/badge/Laravel-13.49-FF2D20?style=flat-square&logo=laravel&logoColor=white)
![Filament 5](https://img.shields.io/badge/Filament-5.12-FDAE4B?style=flat-square&logoColor=black)
![Livewire 4](https://img.shields.io/badge/Livewire-4.4-FB70A9?style=flat-square&logo=livewire&logoColor=white)
![PHP 8.3 / 8.4](https://img.shields.io/badge/PHP-8.3%20%7C%208.4-777BB4?style=flat-square&logo=php&logoColor=white)
![MySQL 8.4 LTS](https://img.shields.io/badge/MySQL-8.4%20LTS-4479A1?style=flat-square&logo=mysql&logoColor=white)
![Docker Ready](https://img.shields.io/badge/Docker-Cara%20B%20Tanpa%20Build-2496ED?style=flat-square&logo=docker&logoColor=white)
![License MIT](https://img.shields.io/badge/License-MIT-16A34A?style=flat-square)

Sistem informasi **Inventarisasi, Pengadaan Barang Masuk, Cetak Label QR Multi-Printer (termasuk Native Brother P-touch Editor 6 `.lbxs`), Kit Custom 1× Scan, Bahan Habis Pakai, Tiket Kerusakan/Servis, Laporan Global & KIR Ruangan, serta Peminjaman 2 Sisi** untuk **Jurusan TJKT SMK Walisongo Pecangaan**.

Dibangun dengan **Laravel 13 (`13.49`) + Filament 5 (`5.12`) + Livewire 4 (`4.4`)**, **MySQL 8.4 LTS**, **PhpSpreadsheet `5.13`**, scanner QR lokal (`html5-qrcode` tanpa CDN luar + auto-deteksi **USB 2D QR Scanner Deli ES228WB** vs **Kamera HP**), **Dual-Mode WhatsApp** (**GOWA** & **Official Meta Cloud API**) + Webhook terenkripsi, **Dark/Light Mode**, serta siap deploy di VPS publik via **Docker (Cara B — Tanpa Build)** lengkap dengan **auto-backup off-site Google Drive**.

> **Branch Aktif:** `latekaje-v4` *(evolusi penuh dari `main` v3, live produksi di `https://inv.tjkt.smkw9jepara.sch.id`)*.
>
> **Progres Roadmap v4:**
> - ✅ **Fase 0** — Fondasi Laravel 13, Filament 5, Livewire 4, PHP 8.3/8.4, MySQL 8.4 LTS.
> - ✅ **Fase 1 & 1.5** — Pengamanan 8 lapis, Tata Kelola 5 Role TJKT, Audit Log *immutable*, Dark/Light Mode, Deploy VPS Docker.
> - ✅ **Fase 2** — 3 Klasifikasi Barang (Satuan, Wadah Massal, BHP), 9 Kategori TJKT + Auto-Code, Barang Masuk / Pengadaan + Foto Privat + Edit/Rollback Atomik, Status `Terpasang Tetap` / `Komponen Induk` / `Afkir`, Delegasi KKK → Toolman.
> - ✅ **Fase 2.5** — Katalog Master 155+ TJKT (`TjktCatalogSeeder`), Cetak QR 5 Preset Monokrom `#000000` (`INVENTARIS TJKT`), Pelacakan Status Cetak, & **Export Native Brother P-touch Editor 6 (`.lbxs` database tertanam siap Auto-Cut PT-P750W)**.
> - ✅ **Fase 3A & 3B** — Kit Custom 1× Scan, Keranjang Pinjam 1 Layar, Mode Harian vs `Berjangka`, ACC Selektif Alat Kritis, Pengembalian Parsial Wajib Foto Kamera + Antrean Verifikasi, & Tiket Kerusakan/Servis (`SRVS-YYYY-####`).
> - ✅ **Fase 4** — **Laporan Global, Sumber Anggaran, KIR Ruangan** (`/admin/inventory-reports`), **Cetak Resmi HTML A4/F4 TTD 3 Pihak**, & **Export Excel 6-Sheet** anti *Formula Injection* (Toolman khusus KIR & Operasional tanpa `Rp`).
> - ✅ **Penyempurnaan Operasional & Keamanan** — **Dual-Mode WhatsApp (`GOWA` + `Official Meta Cloud API`)**, **Info Teknis Opsional Unit (`MAC Address` & Catatan Teknis)**, **Pindah Batch 3 Arah & Transfer Foto**, **Server-Side Search (>500 Unit)**, **Bar Scan Cepat & Bulk Actions Kit**, **Tab QR Belum Dicetak & Cetak QR per Barang di Barang Masuk**, **Modal 27 Barcode Setting Deli ES228WB**, `ws-listener` bundle lokal bebas CDN, serta **Patch Keamanan Dependency (`composer audit`)**.
> - ✅ **Fase 5A & 5B** — Auto-Backup Harian DB + Foto Privat ke Google Drive (`rclone` `scope=drive.file`), Cron Laravel `schedule:run` (rekap WA sore otomatis), **Command Alert WA Sistem (`php artisan system:notify-wa`)**, & **SOP Uji Simulasi Restore** (terverifikasi sukses).
> - ⏳ **v4.1+ (Opsional)** — Stock Opname berkala 3/6 bulan & rotasi password DB berkala.

---

## Daftar Isi

1. [Ringkasan & Alur Kerja](#1-ringkasan--alur-kerja)
2. [Fitur per Modul](#2-fitur-per-modul)
3. [Tata Kelola 5 Role & Keamanan](#3-tata-kelola-5-role--keamanan)
4. [Persyaratan Sistem](#4-persyaratan-sistem)
5. [Deploy Produksi ke VPS via Docker (Cara B — Tanpa Build)](#5-deploy-produksi-ke-vps-via-docker-cara-b--tanpa-build)
6. [Backup Otomatis, Cron Scheduler & Simulasi Restore](#6-backup-otomatis-cron-scheduler--simulasi-restore)
7. [Instalasi Lokal (Development)](#7-instalasi-lokal-development)
8. [Konfigurasi Environment (.env)](#8-konfigurasi-environment-env)
9. [Struktur Database](#9-struktur-database)
10. [Operasional Harian](#10-operasional-harian)
11. [Pemecahan Masalah (Troubleshooting)](#11-pemecahan-masalah-troubleshooting)
12. [Testing](#12-testing)
13. [Alur Kerja Git & Update VPS](#13-alur-kerja-git--update-vps)
14. [Kredit & Lisensi](#14-kredit--lisensi)

---

## 1. Ringkasan & Alur Kerja

LATEKAJE v4 menyatukan seluruh siklus hidup alat jurusan TJKT — mulai dari pengadaan barang masuk, pencetakan stiker QR, cek cepat alat, peminjaman multi-item dalam 1 layar, pengembalian penuh/parsial dengan bukti foto, pelacakan perbaikan dan afkir, hingga pelaporan KIR ruangan dan backup otomatis:

```text
1. BARANG MASUK & LABEL QR
   Barang Masuk (Repeater Aset + BHP + Foto Rombongan Privat)
     → Otomatis generate Unit Satuan (TJKT-<KAT>-####), stok Wadah Massal, & stok BHP
     → Pindah Batch 3 arah & pindah/salin foto antar batch bila ada koreksi pengelompokan
     → Cetak QR 5 Preset Monokrom (#000000) per batch / per barang pilihan / tab Belum Dicetak
       atau 1-klik unduh file native Brother P-touch Editor 6 (.lbxs) untuk PT-P750W.

2. PINJAM ALAT (KERANJANG 1 LAYAR)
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
     • Riwayat petugas pemeriksa kembali (returnCheckerName) tampil di tabel, modal detail, & export.
```

**Aturan integritas yang ditegakkan di backend & database:**

| Aturan | Penegakan |
|---|---|
| 1 unit = maks 1 pinjaman aktif | `LoanService` (`lockForUpdate`) + constraint unik DB (`active_item_id`) |
| Unit rusak / terpasang tetap / afkir tidak bisa dipinjam | Validasi form + `LoanService` + `AssetInstallationService` |
| Pembatalan / edit / transfer batch anti-korupsi data | `ProcurementService` menolak rollback/pengurangan unit dipinjam, komponen terpasang, atau stok BHP terpakai |
| Hapus unit ber-riwayat tetap menjaga histori | `asset_item_id` `nullOnDelete` + proteksi `AssetItemPolicy` untuk unit aktif |
| Akun peminjam anti-yatim | `MemberAccountSync` menyinkronkan `users` ⇄ `members` otomatis 2 arah |
| Akun nonaktif langsung terputus | `CodeUserProvider` + penghapusan sesi DB + middleware `EnsureUserIsActive` |
| Password awal anggota (`DDMMYYYY`) | `EnsurePasswordChanged` mengarahkan ke Profil sampai password pribadi diganti |

---

## 2. Fitur per Modul

### Dashboard Petugas & Dashboard Peminjam (Mobile-First)
- **Dashboard Petugas (`Super Admin`, `KKK`, `Toolman`, `Admin Prakerin`)**: ringkasan total unit, siap pakai, dipinjam, terpasang tetap, karantina, alert **Stok Bahan Habis Pakai Menipis**, grafik Kondisi & Lokasi, grafik tren 6 bulan, tabel Pinjaman Aktif, Unit Perlu Perhatian, serta tabel **Belum Kembali** (format durasi progresif `Bulan Hari Jam Menit`, memisahkan pinjaman `Berjangka` yang belum jatuh tempo, + tombol Kirim Rekap WA).
- **Dashboard Peminjam (`role = users`)**: antarmuka *mobile-first* dengan privasi ketat (`BorrowerWelcomeWidget`: sapaan personal, badge identitas, 3 tombol cepat `Pinjam Alat`/`Cek Alat`/`Semua Riwayat`, pengingat keterlambatan/verifikasi, & 3 statistik pribadi; `BorrowerActiveLoansWidget`: tanggungan & pengajuan miliknya + tombol 1-klik `Kembalikan`; `BorrowerCatalogAvailabilityWidget`: pencarian cepat ketersediaan alat praktik operasional TJKT tanpa harga `Rp`, tanpa nama peminjam lain, & tanpa unit terpasang permanen/Afkir).

### Inventaris 3 Klasifikasi, 9 Kategori TJKT, Info Teknis Opsional & Katalog Master
- **9 Kategori Aset TJKT** (`asset_categories`): `NET` (Networking & Server), `FO` (Fiber Optik FTTH/GPON), `PC` (Komputer/Laptop/Display), `CMP` (Komponen & Sparepart PC), `IOT` (IoT/Mikrokontroler/Sensor), `TLS` (Perkakas & Alat Servis), `ACC` (Aksesori & Peripheral), `KBL` (Kabel & Kelistrikan), dan `SRP` (Sarana & Prasarana Ruangan / KIR) dengan **auto-generate kode aset (`TJKT-<KAT>-###`) & kode QR unit (`TJKT-<KAT>-####`)**.
- **3 Klasifikasi Barang**:
  1. **Unit Satuan (`assets` → `asset_items`)**: QR unik per unit, `S/N Pabrik` terpisah, `Titik Simpan / Rak` (`storage_spot`), pelacakan status cetak QR (termasuk **tab status QR** di Data Unit), harga perolehan privat (hanya KKK/Super Admin), serta aksi **Pasang Tetap** (ruangan atau sebagai **Komponen Induk** seperti RAM/SSD di dalam PC via `parent_asset_item_id`), **Copot ke Stok**, & **Tandai Afkir**.
  2. **Wadah Pinjam Massal (`bulk_stocks`)**: 1 QR di wadah/box/rak untuk kabel & aksesori standar (kabel power, patchcord UTP, HDMI/VGA), dipinjam berdasarkan `qty`, wajib kembali, lengkap dengan aksi koreksi stok opname ter-audit.
  3. **Bahan Habis Pakai (`consumables`)**: menu terpisah tanpa barcode (jumper IoT, RJ45, timah, sleeve FO, dll.) dengan riwayat transaksi masuk/pakai & peringatan stok menipis.
- **Info Teknis Tambahan Opsional (`mac_address` & `extra_specs`)**: default **MATI** agar form tetap ringkas; bila diaktifkan pada unit tertentu (mis. router/AP/ONT/PC), mendukung input `MAC Address` dengan normalisasi otomatis ke `AA:BB:CC:DD:EE:FF` serta `Catatan Teknis Khusus Unit` (anti-XSS). Unit dengan MAC aktif dapat langsung dicari/di-scan lewat barcode MAC pada halaman **Cek Alat (Scan QR)**.
- **Server-Side Search (>500 Unit)**: dropdown pemilihan unit pada Kit, Parent/Komponen Induk, Tiket Kerusakan, & Transaksi BHP memakai helper `AssetItem::searchSelectOptions()` sehingga tetap ringan & cepat meski jumlah unit melampaui ratusan hingga ribuan.
- **Katalog Master TJKT (`TjktCatalogSeeder`)**: seeder 100% idempoten berisi **155+ item terverifikasi** (129 Katalog Aset + 26 Bahan Habis Pakai, stok fisik awal `0`, spek teknis asli datasheet).

### Barang Masuk (Pengadaan), Pindah Batch 3 Arah & Transfer Foto
- **Sumber Anggaran (`funding_sources`)**: relasi 1-to-Many ke transaksi pengadaan (`BOS`, `BANPEM`, `Kas TJKT`, `Komite`, `CSR`, dll.) dengan agregasi otomatis total unit & estimasi nilai (`Rp`, khusus KKK/Super Admin).
- **Barang Masuk (`procurements`)**: 2 tipe batch (**Pengadaan / Barang Baru** & **Inventaris Lama / Saldo Awal**), 1 form Repeater untuk mencatat banyak **Aset (satuan/massal) sekaligus Bahan Habis Pakai (BHP)** + tombol inline `+ Buat Aset Baru`, upload **1–10 foto fisik rombongan** (auto-compress 2 lapis hingga maks 20 MB mentah → `≤1600px` JPEG & disanitasi via `SecureImageService` ke disk privat `/files/procurements/{id}/photos/{index}`), **halaman Detail Batch** lengkap dengan tab Daftar Unit, Rincian BHP, **tab status QR**, & **modal `Cetak QR per Barang` (`printBatchQr`)** dengan filter `asset_ids` + opsi khusus *Belum Dicetak*.
- **Edit Cerdas Atomik & Rollback**: tersedia bagi **KKK, Super Admin, & Toolman saat Delegasi ON** (non-harga — menjaga harga KKK tetap utuh di server via *field-level diff* & `dehydrated(false)`). Rollback/Reset batch tetap khusus KKK & Super Admin.
- **Pindah Batch 3 Arah & Transfer Foto**:
  - Memindahkan unit fisik secara atomik (`Batch A → Batch B`, `Non-Batch → Batch B`, atau `Batch A → Lepas/Non-Batch`) tanpa mengubah QR lama, S/N, MAC, lokasi, rak, harga, maupun histori pinjaman/kit/tiket.
  - Aksi **`Pindahkan / Salin Foto`** (mode *move* maupun *copy*, batas maks 10 foto) antar batch dengan cleanup otomatis bila transaksi gagal.

### Cetak QR 5 Preset Monokrom, Tab Status QR & Native Brother P-touch Editor 6 (`.lbxs`)
Halaman `/print-qr` (dilindungi Gate `print:AssetItem`) mendukung filter `Belum Dicetak`, `Semua Unit`, `Batch Barang Masuk`, pilihan barang spesifik (`asset_ids`), `Wadah Massal` (`type=bulk`), & `Kit Custom` (`type=kit`), lengkap dengan **tab status QR** di Data Unit, Kit Custom, & Barang Masuk, checkbox opsional **`Tampilkan Lokasi di Stiker`** (default mati untuk unit satuan; default aktif untuk wadah massal & kit), serta tombol **`Cetak & Tandai Sudah Dicetak`**:

| Preset | Ukuran | Media Target | Kegunaan Utama |
|---|---|---|---|
| **XXS · Micro** (`micro_12x12`) | `12 × 12 mm` | Pita TZe 12mm Putih *(pita hemat `14mm`, 1 stiker kotak tunggal, tidak ganda)* | Sensor mini (DHT11/22, modul kecil) |
| **XS · Mini** (`mini_12`) | `40 × 12 mm` | Pita TZe 12mm Putih | ESP8266/ESP32, relay, breadboard, adaptor kecil |
| **CF · Cable Flag** (`flag_12`) | `72 × 12 mm` | Pita TZe 12mm Kuning | Bendera lipat dua sisi (sayap kanan cermin + garis lipat putus-putus) untuk kabel |
| **M · Sedang** (`medium_24`) | `55 × 24 mm` | Pita TZe 24mm Putih / Kuning *(Alat Kritis / Kit)* | MikroTik, Switch, AP, Splicer, OTDR, Tools, Box Kit |
| **L/XL · Detail** (`detail_a4`) | Kartu Detail | Kertas Stiker / HVS A4, F4/Folio, A3 *(+ Offset Slot Kosong)* | PC, Monitor, Rack, proyektor, atau cetak hemat lembar |

- **Export Native Brother P-touch Editor 6 (`.lbxs`)**: 1 klik langsung menghasilkan file Label Set resmi (ZIP datar UTF-8 tanpa BOM berisi `config.json`, `Database.csv` kolom posisional `F1..F5`, & template `.lbx` terhubung otomatis ke database) untuk printer **Brother PT-P750W** siap **Auto-Cut** (grid 180-DPI `cellSize` kelipatan `0.4pt` hingga maks `1.6pt`, panjang pita tepat `14mm`/`40mm`/`72mm`/`55mm`, & `Micro 12×12mm` tunggal anti-ganda).
- **Excel Cadangan (`.xlsx`)**: tersedia sebagai cadangan *Database Connect* manual dengan proteksi anti *CSV/Excel Formula Injection*.

### Kit Custom 1× Scan, Peminjaman, Pengembalian Parsial & Tiket Servis
- **Master Kit Custom (`kits`)**: 1 box ber-QR (`TJKT-KIT-####`) berisi kumpulan unit fisik + opsional kabel massal, mutasi anggota terlacak di Audit Log. Dilengkapi **Bar Scan Cepat** beruntun di halaman Kelola Isi Kit (`scanAddToKit()`) serta **Bulk Actions Kit** (cetak QR massal, tandai sudah/belum dicetak, pindah ruangan massal dengan guard `403`, & hapus massal anti-pinjaman aktif).
- **Keranjang Pinjam 1 Layar (`CreateLoan`)**: gaya kasir (`scan → scan → Pinjam`), mendukung campuran **Unit Satuan + Kit + Wadah Massal**, mode **Harian vs `Berjangka` (Jangka Panjang)**, dan **ACC Selektif** (`Menunggu ACC` → tombol `Setujui (ACC)` / `Tolak` oleh KKK/Toolman). Dilengkapi modal **Setting Scanner Deli ES228WB** (27 barcode konfigurasi lokal monokrom, khusus petugas).
- **Pengembalian Interaktif (`ReturnLoan`)**: penuh/parsial per unit & qty wadah massal, scan ulang QR, foto kamera langsung auto-compress di browser & tersimpan privat (`/files/loan-returns/{id}/photo`), **Antrean Verifikasi KKK/Toolman** ber-badge notifikasi, serta pelacakan nama petugas pemeriksa kembali.
- **Tiket Kerusakan & Riwayat Servis (`damage_tickets`, `SRVS-YYYY-####`)**: otomatis mengkarantina unit ke Gudang TJKT, foto bukti auto-compress & privat (`/files/damage-tickets/{id}/photo`), alur `Dilaporkan → Proses Servis → Selesai (Kembali Baik)` atau `Setujui Afkir` (khusus KKK/Super Admin), serta biaya servis (`Rp`) privat bagi KKK/Super Admin.

### Laporan Global, KIR Ruangan & Export Excel 6-Sheet (Fase 4)
Halaman **`/admin/inventory-reports`** (khusus `Super Admin`, `KKK`, & `Toolman` — `Admin Prakerin` & `Peminjam` diblokir `403`) menyediakan 4 tab terintegrasi:
1. **Ringkasan Global & Kategori**: KPI inventaris, rekap 9 kategori TJKT, & sebaran ruangan *(khusus KKK & Super Admin)*.
2. **Sumber Anggaran & Tahun**: filter `Pengadaan Baru` / `Inventaris Lama`, jenis sumber dana, & tahun *(khusus KKK & Super Admin)*.
3. **KIR Ruangan (Kartu Inventaris Ruangan)**: pemilih cepat seluruh lokasi TJKT termasuk lampiran QR unit, komponen terpasang di induk, wadah massal, & kit *(terbuka untuk Toolman tanpa harga `Rp`)*.
4. **Rekap Peminjaman & Servis**: filter rentang tanggal/preset, pemisahan `Harian` vs `Berjangka`, kelas teraktif, Top 10 alat, & daftar tiket kerusakan *(terbuka untuk Toolman tanpa biaya `Rp`)*.
- **Cetak Resmi HTML A4/F4**: 3 layout cetak siap PDF (Portrait/Landscape) ber-kop SMK Walisongo Pecangaan dengan blok **Tanda Tangan 3 Pihak** (`Kepala Sekolah`, `Waka Sarpras`, `KKK TJKT`) yang nama/NIP/kop-nya dapat diatur di tabel `settings` oleh KKK & Super Admin.
- **Export Excel Multi-Sheet (`.xlsx`)**: 6 sheet penuh untuk KKK/Super Admin (`Ringkasan Global`, `Sumber Anggaran`, `KIR Semua Ruangan`, `Rekap Peminjaman`, `Kerusakan & Servis`, `Bahan Habis Pakai`) serta versi KIR & Operasional bebas `Rp` untuk Toolman, lengkap dengan sanitasi anti *Formula Injection* & header `Cache-Control: private, no-store`.

### Akun & Pengguna (1 Pintu) & Cek Alat (Scan QR)
- **1 Menu Tunggal `Akun & Pengguna` (`UserResource`)**: menyatukan manajemen akun & profil peminjam (tabel `members` disinkronkan otomatis di balik layar), domain resmi **`<nis_atau_nip>@smkw9jepara.sch.id`**, DatePicker tanggal lahir `DD/MM/YYYY` + parser bulan Indonesia saat import CSV, rombel **`X/XI/XII TJKT A & B`**, tab peran (`Semua`, `Pengelola / Prakerin`, `Guru & Karyawan`, `Siswa`), Reset Password Awal Massal (`DDMMYYYY`), Ubah Grup/Naik Kelas Massal, dan **tombol 1-klik `Jadikan Admin Prakerin` / `Kembalikan ke Peminjam`** oleh Toolman.
- **Menu `Cek Alat (Scan QR)` (`/admin/scan-lookup`)**: tersedia untuk seluruh pengguna (termasuk peminjam) untuk memindai QR penuh, kode pendek stiker Micro (`IOT-0014`), `S/N` pabrik, **barcode `MAC Address`** (bila fitur aktif pada unit), QR Kit, QR Wadah Massal, maupun Kode Katalog guna mengecek spesifikasi, tautan batch (sesuai policy), status ketersediaan, & tombol 1-klik **`Pinjam Alat Ini`** (otomatis kosong & fokus ulang di desktop).

### Dual-Mode WhatsApp (`GOWA` & `Meta Cloud API`), Alert Sistem & Setting
- **Log Aktivitas Berbasis Role (`activity_logs`)**: *append-only* & *immutable* dengan *auto-redact* field sensitif (`password`, `secret`, `token`, `pass`, `pin`).
- **Dual-Mode WhatsApp (`Setting → WhatsApp`)**:
  - **Mode `GOWA`**: mendukung multi-device `Device ID` (`X-Device-Id`), normalisasi nomor `08... → 628...`, serta proteksi anti-SSRF (`SafeUrl`).
  - **Mode `Official Meta Cloud API`**: host terkunci ke `https://graph.facebook.com`, token `wa_meta_access_token` terenkripsi *at-rest* (`enc::`), validasi `apiVersion` & `phoneNumberId`, dukungan multi-nomor (tanpa grup `@g.us`), mode `template` (3 variabel ter-sanitasi anti error `#132018` / tanpa variabel) maupun `text` 24 jam, serta tombol `Tes Koneksi Meta API`.
- **Command Alert Sistem (`php artisan system:notify-wa`)**: CLI siap-pakai untuk cron/script backup VPS yang mengirim alert otomatis lewat provider WA aktif (`gowa` maupun `meta`), mendukung opsi `--title` dan `--target`, serta mencatat audit log `system.wa_alert` bebas kredensial.
- **Tata Kelola, Mode Perawatan Pintar & Sanctum**: Toggle ON/OFF **Delegasi KKK → Toolman** (timer 6/24/72 jam), **Mode Ketat Barang Baru**, **Mode Perawatan Pintar** (`EnforceSmartMaintenance` — Super Admin, KKK, & Toolman tetap dapat login normal dengan banner pengingat), serta API Token Sanctum khusus Super Admin.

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
| Sumber Anggaran & Nilai Aset (`Rp`) | ✅ | ✅ | ❌ *(tersembunyi)* | ❌ | ❌ |
| Barang Masuk, Pindah Batch & Transfer Foto | ✅ | ✅ | Lihat *(+ input/edit/pindah non-harga saat Delegasi ON, tanpa hapus)* | ❌ | ❌ |
| Laporan Global & KIR (`/admin/inventory-reports`) | ✅ *(Penuh + `Rp`)* | ✅ *(Penuh + `Rp`)* | ✅ *(KIR & Operasional tanpa `Rp`)* | ❌ (`403`) | ❌ (`403`) |
| Unit Fisik, Kit Custom, Wadah Massal, BHP | ✅ | ✅ | Tambah/Ubah *(tanpa hapus permanen)* | Operasional terbatas | ❌ |
| Cetak QR (`/print-qr`) & Export `.lbxs`/`.xlsx` | ✅ | ✅ | ✅ | ✅ | ❌ (`403`) |
| Pinjam & Kembali Alat | ✅ *(+ Tutup Paksa)* | ✅ | ✅ | ✅ *(reguler)* | 🔒 Mandiri (wajib foto kembali) |
| ACC Alat Kritis / `Berjangka` & Verifikasi Kembali | ✅ | ✅ | ✅ | ❌ (`403`) | ❌ |
| Tiket Kerusakan / Servis & Persetujuan Afkir | ✅ *(+ Afkir & Biaya)* | ✅ *(+ Afkir & Biaya)* | Kelola servis *(tanpa Afkir/Biaya)* | Lapor saja | ❌ |

**Lapisan Pengamanan Utama:**
- Seluruh foto sensitif (`returns`, `procurements`, `damage-tickets`) dikompres otomatis 2 lapis (di browser pemakai hingga maks 20 MB mentah → `≤1600px` JPEG, lalu disanitasi ulang + auto-orientasi EXIF & re-encode JPEG bersih lewat `SecureImageService` untuk membuang EXIF/polyglot) ke disk privat `storage/app/private/` dan disajikan lewat `PrivateFileController` dengan cek policy + header `Cache-Control: private, no-store` & `X-Content-Type-Options: nosniff`.
- Zero CDN eksternal pada jalur aplikasi: `html5-qrcode@2.3.8`, `pusher-js@8.4.0`, `laravel-echo@2.6.3`, serta 27 barcode setting Deli ES228WB seluruhnya di-bundle lokal di `public/`. `ws-listener` hanya dirender untuk pengguna non-`users` saat Reverb benar-benar aktif.
- Global `SecurityHeaders`: `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy: camera=(self), microphone=(), geolocation=()`, dan HSTS saat HTTPS.
- `TRUSTED_PROXIES` dibatasi via `.env` (bukan wildcard `*`), kredensial di `Setting::ENCRYPTED_KEYS` terenkripsi `enc::`, anti-SSRF `SafeUrl` pada GOWA/Webhook, dan host Meta terkunci ke `graph.facebook.com`.
- **Status `composer audit`**: patch dependency terbaru menurunkan advisory **51 → 1** (1 sisa upstream `openspout/openspout v4.33.1` `PKSA-fzw3-cjhk-3239` belum merilis patch `4.x` karena dikunci oleh `filament/actions`, dan aplikasi tidak menggunakan reader ODS/XLSX OpenSpout).

---

## 4. Persyaratan Sistem

- **PHP**: `^8.3` (rekomendasi **PHP 8.4** di produksi) dengan ekstensi `bcmath`, `ctype`, `fileinfo`, `gd`, `intl`, `mbstring`, `openssl`, `pdo_mysql`, `simplexml`, `tokenizer`, `xml`, `zip`.
- **Database**: **MySQL 8.4 LTS** (atau MySQL ≥ 8.0 / MariaDB ≥ 10.4).
- **Composer 2** (sudah terpasang bawaan di image Docker `webdevops/php-nginx:8.4-alpine`).
- **HTTPS valid di produksi** — kamera scanner QR (`getUserMedia`) & foto pengembalian wajib berjalan di *secure context* (`https://`).

---

## 5. Deploy Produksi ke VPS via Docker (Cara B — Tanpa Build)

Template siap pakai tersedia di [`deploy/docker-eskasongo/`](deploy/docker-eskasongo/):
- [`deploy/docker-eskasongo/docker-compose.yml`](deploy/docker-eskasongo/docker-compose.yml) — image `webdevops/php-nginx:8.4-alpine` (`FPM_PM_MAX_CHILDREN=5`, tanpa exposed `ports:`, terhubung ke external network `app-network`).
- [`deploy/docker-eskasongo/env.vps.example`](deploy/docker-eskasongo/env.vps.example) — template `.env` produksi bebas rahasia.
- [`deploy/docker-eskasongo/backup-latekaje.sh.example`](deploy/docker-eskasongo/backup-latekaje.sh.example) — template script auto-backup harian DB + foto privat + `rclone` Google Drive + alert WA gagal.
- [`deploy/docker-eskasongo/README-DEPLOY.md`](deploy/docker-eskasongo/README-DEPLOY.md) — panduan lengkap deploy, update, cron scheduler, backup off-site, simulasi restore, dan keamanan operasional VPS.

Ringkasan deploy pertama:
1. Buat database `smk_latekaje` & user non-root di `core-db-mysql`.
2. Clone branch `latekaje-v4` ke `/home/eskasongo/docker/smk-latekaje-web/src`, salin `docker-compose.yml` & `env.vps.example` → `./src/.env` (`chmod 600`), lalu isi nilai produksi.
3. Siapkan folder writable (`storage/` & `bootstrap/cache/`), jalankan `docker compose up -d`, atur kepemilikan `application:application` (tanpa `chmod 777`), jalankan `composer install --no-dev --optimize-autoloader`, `key:generate`, `migrate --force --seed`, opsional `TjktCatalogSeeder`, `storage:link`, & `optimize`.
4. Arahkan Proxy Host + SSL Let's Encrypt di Nginx Proxy Manager (`core-proxy-npm`) ke `http://smk-latekaje-web:80`.

### Realtime WebSocket (Laravel Reverb & Nginx Proxy Manager)

Untuk perintah remote instan ke `LATEKAJE-Agent` (Kunci Layar Sementara, Logout Paksa, & Mode Khusus `< 0,5 detik`) serta pembaruan langsung Monitor Perangkat, aktifkan container **`smk-latekaje-reverb`** (`port 8080` di jaringan internal `app-network`) lalu tambahkan **Custom Location `/app`** pada Proxy Host `inv.tjkt.smkw9jepara.sch.id` di Nginx Proxy Manager menuju `http://smk-latekaje-reverb:8080` dengan konfigurasi *Advanced* berikut:

```nginx
proxy_http_version 1.1;
proxy_set_header Upgrade $http_upgrade;
proxy_set_header Connection "Upgrade";
proxy_set_header Host $host;
proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
proxy_set_header X-Forwarded-Proto $scheme;
proxy_read_timeout 3600s;
```

Ikuti langkah terperinci & checklist verifikasi pada [`deploy/docker-eskasongo/README-DEPLOY.md`](deploy/docker-eskasongo/README-DEPLOY.md).

---

## 6. Backup Otomatis, Cron Scheduler & Simulasi Restore

Operasional produksi LATEKAJE v4 dilengkapi perlindungan data 2 lapis dan otomasi harian:
- **Cron Laravel Scheduler (`schedule:run`)**: dijalankan setiap menit (`* * * * *`) agar perintah `recap:unreturned --send` otomatis mengirim rekap WA sore sesuai jam di **Setting** (default `16:00` WIB). Verifikasi dengan `php artisan schedule:list`.
- **Auto-Backup Harian (`02:00` WIB)**: menggunakan template [`deploy/docker-eskasongo/backup-latekaje.sh.example`](deploy/docker-eskasongo/backup-latekaje.sh.example) (`chmod 700`) untuk menjalankan `mysqldump` + validasi ganda (`gzip -t` & penanda `-- Dump completed`), mengarsipkan `src/storage/app/private/` (**tanpa `.env`**), mengunggah off-site via **`rclone` Google Drive (`scope=drive.file`)**, menerapkan retensi **7 hari lokal / 30 hari cloud**, dan mengirim alert WA otomatis via **`php artisan system:notify-wa`** melalui hook `trap on_exit` bila terjadi kegagalan.
- **SOP Uji Simulasi Restore**: memulihkan arsip `.sql.gz` terbaru ke database sementara `smk_latekaje_restore_test` (tanpa menyentuh DB produksi `smk_latekaje`), memverifikasi jumlah baris tabel kunci (`users`, `assets`, `asset_items`, `procurements`, `loans`), lalu menghapus database sementara.

Panduan langkah demi langkah (setup OAuth `rclone`, script, cron, uji restore, & keamanan operasional) tersedia di [`deploy/docker-eskasongo/README-DEPLOY.md`](deploy/docker-eskasongo/README-DEPLOY.md).

---

## 7. Instalasi Lokal (Development)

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

## 8. Konfigurasi Environment (`.env`)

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
DB_PASSWORD=<GANTI_PASSWORD_DB_YANG_KUAT>

SUPERADMIN_NAME="Tim IT TJKT"
SUPERADMIN_EMAIL="admin@tjkt.smkw9jepara.sch.id"
SUPERADMIN_PASSWORD=<GANTI_PASSWORD_SUPERADMIN_KUAT>
SEED_DEMO=false

# Pengaturan Keamanan LATEKAJE v4
TRUSTED_PROXIES=172.16.0.0/12
ALLOW_GENERIC_KIOSK=false
# Host internal tepercaya untuk GOWA/Webhook (pisahkan koma, misal: core-gowa,<IP_INTERNAL>)
SAFE_URL_ALLOWED_HOSTS=
```

> **Jangan pernah commit file `.env` asli atau mengunggahnya ke cloud backup otomatis.**

---

## 9. Struktur Database

Entitas utama LATEKAJE v4:

- **Akun & Organisasi**: `users` ⇄ `members` (`MemberAccountSync`, `member_type` `student|teacher|employee`, `birth_date`, email `@smkw9jepara.sch.id`), `groups` (`X/XI/XII TJKT A & B`, `GURU`, `KARYAWAN`), `locations`.
- **Inventaris & Katalog**: `asset_categories` (9 kategori TJKT), `assets` (`tracking_mode`, `requires_approval`, `default_qr_preset`), `asset_items` (`nomor_seri_atau_qr`, `serial_number_pabrik`, `storage_spot`, `mac_address`, `extra_specs` JSON, `status`: `tersedia|dipinjam|terpasang|afkir`, `parent_asset_item_id`, `procurement_id`, `purchase_price`, `qr_printed_at`, `qr_print_count`).
- **Pengadaan & Stok Lain**: `funding_sources`, `procurements` (`photo_paths` privat), `procurement_items`, `procurement_consumables`, `bulk_stocks` (wadah massal ber-QR), `consumables`, `consumable_transactions`.
- **Kit, Sirkulasi & Servis**: `kits`, `kit_items`, `loans` (`loan_code`, `loan_type` `daily|long_term`, `requires_approval`, `approved_by/at`, `verified_by/at`, `due_at`, `usage_location`, guard unik `active_item_id`), `loan_items`, `loan_returns` (pengembalian parsial & antrean verifikasi foto privat), `damage_tickets` (`SRVS-YYYY-####`).
- **Sistem & Audit**: `activity_logs` (*append-only* ter-redaksi), `settings` (enkripsi `enc::`, termasuk metadata kop & TTD 3 pihak laporan), `recap_logs`.

---

## 10. Operasional Harian

| Tugas | Langkah Cepat |
|---|---|
| Catat barang datang / inventaris lama | **Barang Masuk → Tambah** → pilih tipe & sumber anggaran → tambah baris Aset/BHP + foto rombongan → **Simpan** → klik **`Cetak QR Batch Ini`** (atau pilih barang tertentu di modal `printBatchQr`) |
| Pindah batch unit atau foto | Di **Data Unit/QR** / Detail **Barang Masuk**, pakai aksi **Pindah / Lepas Batch** (3 arah) atau **`Pindahkan / Salin Foto`** antar batch |
| Cetak stiker QR ke Brother PT-P750W | Buka **Data Unit/QR** / **Kit Custom** / **Barang Masuk** (tab **Belum Dicetak**) → pilih preset pita (`XXS`/`XS`/`CF`/`M`) → klik **`P-touch 6 (.lbxs)`** → buka di Brother P-touch Editor 6 → **Print (All Records)** |
| Cetak laporan global / KIR / Excel | Buka **Laporan & KIR** (`/admin/inventory-reports`) → pilih tab (Global, Sumber Anggaran, KIR Ruangan, Rekap Peminjaman & Servis) → **Cetak A4/F4** atau **Export Excel (.xlsx)** |
| Buat paket alat praktikum 1× scan | **Kit Custom → Tambah Kit** → scan cepat unit via bar `scanAddToKit()` (atau tambah wadah massal) → cetak QR via bulk action Kit |
| Pinjam alat (loket Toolman / mandiri) | **Peminjaman → Pinjam Alat** → scan beruntun QR Unit / Kit / Wadah Massal pakai USB Scanner atau Kamera HP → pilih jenis (`Harian`/`Berjangka`) → **Simpan** |
| Pengembalian & verifikasi foto | **Peminjaman → Kembalikan** → scan ulang item (penuh/parsial) + ambil foto kamera langsung → KKK/Toolman buka antrean **Menunggu Verifikasi** → cek foto → **Verifikasi Kembali** / **Tolak** |
| Lapor & pantau perbaikan alat rusak | Klik **Lapor Rusak** di Data Unit (atau langsung saat verifikasi kembali) → pantau di menu **Tiket Kerusakan / Servis** hingga selesai servis atau **Setujui Afkir** (KKK) |
| Tambah siswa/guru massal & rotasi Prakerin | **Akun & Pengguna → Template CSV / Import CSV** (password awal `DDMMYYYY`, email `@smkw9jepara.sch.id`); Toolman/KKK dapat klik **`Jadikan Admin Prakerin`** / **`Kembalikan ke Peminjam`** |
| Cek info & ketersediaan cepat di lapangan | Buka **Cek Alat (Scan QR)** → scan stiker QR alat (atau barcode `MAC Address` bila aktif) → lihat status, tautan batch, atau klik **`Pinjam Alat Ini`** |
| Uji alert WA sistem dari VPS | `docker exec -u application smk-latekaje-web php artisan system:notify-wa "Pesan uji" --title="UJI ALERT"` |

---

## 11. Pemecahan Masalah (Troubleshooting)

| Gejala | Penyebab → Solusi |
|---|---|
| `file_get_contents(/var/www/html/.env): Permission denied` di Docker | File `.env` masih dimiliki `root:root` mode `600`. Jalankan `chown application:application /var/www/html/.env && chmod 600 /var/www/html/.env`, lalu `php artisan optimize:clear` dan ulangi perintah artisan. |
| `symlink(): Permission denied` saat `storage:link` | Folder `public/` masih dimiliki `root`. Jalankan `chown -R application:application /var/www/html/public`. |
| Kamera QR tidak muncul di HP | Pastikan halaman dibuka melalui **HTTPS** (`https://...`), beri izin kamera di browser, dan hindari *in-app browser* terbatas. |
| USB 2D Scanner mengetik ke tempat lain / tidak otomatis masuk | Pastikan input scan fokus (default otomatis fokus di PC/Laptop), dan gunakan modal **Setting Scanner Deli ES228WB** agar akhiran (*suffix*) adalah `Enter (CR)`. |
| File `.lbxs` tidak memunculkan tabel database | Pastikan dibuka menggunakan **Brother P-touch Editor 6** (bukan P-touch Editor 5 lama). Untuk P-touch Editor lama, gunakan tombol **Excel Cadangan (`.xlsx`)**. |
| GOWA/Webhook ditolak `[blocked]` (SSRF) | Target berada di jaringan privat/Tailscale. Daftarkan hostname/IP tepercaya di `SAFE_URL_ALLOWED_HOSTS` pada `.env`, lalu jalankan `php artisan optimize`. *(IP metadata cloud `169.254.0.0/16` selalu diblokir.)* |
| Alert WA `system:notify-wa` gagal di Meta Cloud API | Pastikan saklar utama WA aktif, `wa_provider = meta`, `wa_meta_access_token` valid, nomor tujuan valid (bukan `@g.us`), dan bila mode `template` pastikan nama template sudah *Approved* di Meta. |
| Redirect ke `http://` di balik Nginx Proxy Manager | Pastikan `APP_URL=https://...`, `TRUSTED_PROXIES=172.16.0.0/12`, dan **Force SSL** aktif di NPM. |

---

## 12. Testing

Suite pengujian dijalankan pada database terisolasi `latekaje_testing` (`phpunit.xml`). Pastikan cache konfigurasi dibersihkan dulu (`php artisan optimize:clear`) sebelum menjalankan pengujian lokal:

```bash
php artisan optimize:clear
php artisan test
```

Cakupan pengujian terverifikasi (**89 tests — 88 passed, 1 skipped, 0 failed, 4.244 assertions**):
- `SecurityHardeningTest` & `WsListenerTest`: proteksi `/print-qr`, halaman Lokasi, widget, anti-IDOR `LoanPolicy` & foto bukti privat + sanitasi polyglot, enkripsi `Setting`, anti-SSRF `SafeUrl`, akun nonaktif & `must_change_password`, bundle lokal `html5-qrcode`/`pusher`/`echo`, `SecurityHeaders`, redaksi `ActivityLogger`, & pembatasan `ws-listener`.
- `AccountMemberUnificationTest` & `UnifiedAccountManagementTest`: sinkronisasi 2 arah `users` ⇄ `members`, domain `@smkw9jepara.sch.id`, isolasi RBAC Toolman/KKK, rotasi 1-klik Siswa ↔ Admin Prakerin, `Cek Alat (Scan QR)`, serta **Dashboard Peminjam Mobile-First**.
- `Phase2InventoryTest`, `UnitOptionalSpecsTest`, & `ProcurementTransferTest`: 9 kategori TJKT, delegasi KKK → Toolman, barang masuk Aset + BHP + foto privat + edit/rollback atomik, info teknis opsional (`MAC Address` & catatan teknis), pindah batch 3 arah, & transfer foto.
- `Phase25PrintAndCatalogTest` & `QrPrintFilterAndKitBulkTest`: 5 preset monokrom `/print-qr`, Export `.lbxs` Brother P-touch Editor 6, tab status QR di Unit/Kit/Barang Masuk, cetak QR per barang (`asset_ids`), & bulk actions Kit Custom.
- `Phase3ACheckoutAndKitTest`, `Phase3BReturnVerificationAndTicketsTest`, & `KitScanAndDropdownSearchTest`: Kit Custom 1× Scan + bar scan cepat, server-side search (>500 unit), Keranjang Checkout 1 Layar, mode Harian vs `Berjangka`, ACC selektif, pengembalian parsial wajib foto kamera, antrean verifikasi, & Tiket Kerusakan/Servis.
- `Phase4ReportsAndKirTest`: 4 tab `/admin/inventory-reports`, isolasi finansial Toolman (`Rp` terkunci `403`), cetak A4/F4 TTD 3 pihak, & Export Excel 6-Sheet.
- `WhatsAppMetaCloudTest` & `SystemNotifyWaCommandTest`: dual-mode WA `GOWA`/`Meta Cloud API`, enkripsi token, sanitasi param template, & command alert sistem `system:notify-wa`.
- `ThemeModeTest` & uji fungsional/smoke (`AdminSmokeTest`, `AccountSecurityTest`, `CodeLoginTest`, `DumpReviewTest`, `KioskTest`, `LoginRedirectTest`, `MemberLoanVisibilityTest`, `ExampleTest`).

---

## 13. Alur Kerja Git & Update VPS

- **Pengembangan**: seluruh fitur v4 dikerjakan pada branch **`latekaje-v4`** dan diverifikasi penuh dengan `php artisan test` + `php artisan optimize` sebelum di-push *(branch `main` v3 tetap tersimpan aman sebagai arsip historis)*.
- **Update rutin di VPS `eskasongo`** setelah `git push origin latekaje-v4`:

```bash
cd /home/eskasongo/docker/smk-latekaje-web/src && git pull origin latekaje-v4 \
  && docker exec -u application smk-latekaje-web php artisan optimize:clear \
  && docker exec -u application smk-latekaje-web php artisan optimize
```

> Bila `composer.lock` ikut berubah, jalankan `docker exec smk-latekaje-web composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist` (dan `chown` vendor) sebelum `optimize`. Bila ada file migrasi baru, sisipkan `docker exec -u application smk-latekaje-web php artisan migrate --force` sebelum `optimize:clear`. Lihat panduan lengkap di [`deploy/docker-eskasongo/README-DEPLOY.md`](deploy/docker-eskasongo/README-DEPLOY.md).

---

## 14. Kredit & Lisensi

- **Pengembang v4**: **Lutfi Nurohman — LTFN Project** (KKK TJKT SMK Walisongo Pecangaan)
- **Perintis Fondasi (v1–v3)**: **Alfin** (Toolman TJKT SMK Walisongo Pecangaan)
- **Institusi**: Jurusan Teknik Jaringan Komputer dan Telekomunikasi (**TJKT**) — **SMK Walisongo Pecangaan**, Jepara
- **Lisensi**: [MIT License](LICENSE)
