# Panduan Deploy & Operasional VPS — LATEKAJE v4 (`eskasongo`, Cara B: Tanpa Build)

Panduan ini menjalankan **LATEKAJE v4** memakai image siap pakai `webdevops/php-nginx:8.4-alpine` (sudah termasuk PHP 8.4, Nginx dengan `try_files` Laravel, Composer, `ext-intl`, `ext-gd`, `ext-zip`, `ext-pdo_mysql`), terhubung ke `core-db-mysql` dan `core-proxy-npm` di jaringan eksternal `app-network`.

> **Catatan Sanitasi:** Contoh domain publik aplikasi menggunakan `inv.tjkt.smkw9jepara.sch.id` sebagai konfigurasi produksi. Nilai privat seperti IP server, email operasional backup, nomor WhatsApp, password, dan token API wajib diganti dengan nilai asli Anda hanya di VPS (jangan pernah di-commit ke Git).

---

## Prasyarat
1. Branch `latekaje-v4` sudah di-push ke GitHub dari laptop lokal (`git push -u origin latekaje-v4`).
2. DNS A Record `inv.tjkt.smkw9jepara.sch.id` sudah diarahkan ke `<IP_VPS>` (`DNS Only`).
3. Database `smk_latekaje` + user non-root `smk_latekaje` siap dibuat di container `core-db-mysql`.

---

## Langkah 1 — Buat Database & User Terisolasi di `core-db-mysql`
Jalankan di VPS `eskasongo` (ganti `<PASSWORD_DB_KUAT>` dengan password acak yang kuat):
```bash
docker exec -it core-db-mysql mysql -u root -p
```
Lalu jalankan SQL berikut:
```sql
CREATE DATABASE IF NOT EXISTS smk_latekaje CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'smk_latekaje'@'%' IDENTIFIED BY '<PASSWORD_DB_KUAT>';
GRANT ALL PRIVILEGES ON smk_latekaje.* TO 'smk_latekaje'@'%';
FLUSH PRIVILEGES;
EXIT;
```

---

## Langkah 2 — Bersihkan Draft Lama & Clone Branch `latekaje-v4` (Model Flat SMKW9)
```bash
mkdir -p /home/eskasongo/docker/smk-latekaje-web
cd /home/eskasongo/docker/smk-latekaje-web

# Jika dulu sempat ada container draft (misal typo smk-latekaje.web), hentikan dulu:
docker compose down 2>/dev/null || true
docker rm -f smk-latekaje.web 2>/dev/null || true

# Clone source code LATEKAJE v4 ke ./src
git clone -b latekaje-v4 https://github.com/ltfnproject/latekaje.git src

# Salin template Docker Compose & .env produksi
cp src/deploy/docker-eskasongo/docker-compose.yml ./docker-compose.yml
cp src/deploy/docker-eskasongo/env.vps.example ./src/.env
chmod 600 ./src/.env
```

---

## Langkah 3 — Isi Konfigurasi `./src/.env`
```bash
nano ./src/.env
```
Wajib periksa & isi nilai berikut:
- `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://inv.tjkt.smkw9jepara.sch.id`
- `DB_HOST=core-db-mysql`, `DB_DATABASE=smk_latekaje`, `DB_USERNAME=smk_latekaje`, `DB_PASSWORD=<PASSWORD_DB_KUAT>`
- `SUPERADMIN_EMAIL` dan `SUPERADMIN_PASSWORD` (gunakan password kuat!)
- `SEED_DEMO=false` (agar tidak membuat data demo di produksi)
- `TRUSTED_PROXIES=172.16.0.0/12` dan `ALLOW_GENERIC_KIOSK=false`
- `SAFE_URL_ALLOWED_HOSTS=` (isi hostname/IP internal tepercaya untuk GOWA/Webhook bila berada di jaringan privat, pisahkan dengan koma)

---

## Langkah 4 — Siapkan Folder Writable & Nyalakan Container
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

---

## Langkah 5 — Atur Permission (Tanpa `chmod 777`), Install Vendor, & Inisialisasi Laravel
Jalankan Composer langsung di dalam container `smk-latekaje-web` agar seluruh ekstensi PHP 8.4 (`intl`, `gd`, `zip`, `pdo_mysql`) cocok 100%:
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
# Opsional: isi katalog master 155+ alat & bahan habis pakai TJKT (100% idempoten, stok awal 0):
docker exec -u application smk-latekaje-web php artisan db:seed --class=TjktCatalogSeeder --force
docker exec -u application smk-latekaje-web php artisan storage:link
docker exec -u application smk-latekaje-web php artisan optimize
```

---

## Langkah 6 — Pasang Proxy Host & SSL di Nginx Proxy Manager (`core-proxy-npm`)
Buka dashboard NPM (`https://<DOMAIN_NPM_ANDA>/`) → **Hosts → Proxy Hosts → Add Proxy Host**:
- **Domain Names**: `inv.tjkt.smkw9jepara.sch.id`
- **Scheme**: `http`
- **Forward Hostname / IP**: `smk-latekaje-web`
- **Forward Port**: `80`
- **Block Common Exploits**: ON
- **Websockets Support**: ON
- Tab **SSL**: Request a new SSL Certificate (Let's Encrypt) → aktifkan **Force SSL** & **HTTP/2 Support**.
- Tab **Custom Locations** (untuk Laravel Reverb WebSocket `smk-latekaje-reverb`):
  - **Define Location**: `/app`
  - **Scheme**: `http`
  - **Forward Hostname / IP**: `smk-latekaje-reverb`
  - **Forward Port**: `8080`
  - Klik ikon gear (*Advanced*) pada Custom Location `/app`, lalu tambahkan:
    ```nginx
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "Upgrade";
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_read_timeout 3600s;
    ```
  - Pastikan container `smk-latekaje-reverb` dijalankan setelah mengisi `REVERB_APP_*` di `./src/.env`:
    ```bash
    cd /home/eskasongo/docker/smk-latekaje-web
    cp src/deploy/docker-eskasongo/docker-compose.yml ./docker-compose.yml
    docker compose up -d
    docker ps --filter name=smk-latekaje
    ```

---

## Langkah 7 — Checklist Verifikasi Pasca-Deploy
1. Cek container sehat & tidak expose port ke host:
   ```bash
   docker ps --filter name=smk-latekaje-web
   docker logs --tail 30 smk-latekaje-web
   ```
2. Buka `https://inv.tjkt.smkw9jepara.sch.id/admin/login` dari HP & PC:
   - Login sebagai Super Admin (`SUPERADMIN_EMAIL`) → cek menu **Data Unit/QR**, **Barang Masuk**, **Laporan & KIR**, **Akun & Pengguna**, **Log Aktivitas**, dan **Setting**.
   - Cek header keamanan: `curl -I https://inv.tjkt.smkw9jepara.sch.id/admin/login` (harus ada `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Permissions-Policy: camera=(self)`).
   - Uji akun siswa uji (NIS + tanggal lahir `DDMMYYYY`): harus dipaksa ganti password di `/admin/profile`, tampil **Dashboard Peminjam Mobile-First**, bisa membuka **Cek Alat (Scan QR)** (`/admin/scan-lookup`), tidak bisa akses `/print-qr` (`403`) maupun `/admin/inventory-reports` (`403`), dan scanner kamera HP berjalan normal lewat HTTPS.

---

## Cara Update Kode Aplikasi (Produksi `latekaje-v4`)

Folder `vendor/` ada di `.gitignore`. Gunakan alur berikut setiap kali ada push baru ke branch `latekaje-v4`:

```bash
cd /home/eskasongo/docker/smk-latekaje-web/src
git pull origin latekaje-v4
```

Periksa apakah `composer.lock` atau folder `database/migrations/` ikut berubah pada output `git pull`:

1. **Wajib jalankan `composer install`** bila `composer.lock` berubah (mis. patch keamanan dependency atau update paket):
   ```bash
   docker exec smk-latekaje-web composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
   docker exec smk-latekaje-web chown -R application:application /var/www/html/vendor /var/www/html/public /var/www/html/storage /var/www/html/bootstrap/cache
   ```
2. **Jalankan `migrate --force`** bila terdapat file migrasi baru (aman juga dijalankan bila tidak ada migrasi baru):
   ```bash
   docker exec -u application smk-latekaje-web php artisan migrate --force
   ```
3. **Wajib segarkan cache aplikasi** setiap selesai update:
   ```bash
   docker exec -u application smk-latekaje-web php artisan optimize:clear
   docker exec -u application smk-latekaje-web php artisan optimize
   ```

*(Perintah satu baris untuk update rutin tanpa perubahan `composer.lock` dan tanpa migrasi baru:)*
```bash
cd /home/eskasongo/docker/smk-latekaje-web/src && git pull origin latekaje-v4 && docker exec -u application smk-latekaje-web php artisan optimize:clear && docker exec -u application smk-latekaje-web php artisan optimize
```

---

## Cron Laravel Scheduler (`schedule:run`) & Rekap WA Sore Otomatis

LATEKAJE v4 menjadwalkan perintah `recap:unreturned --send` setiap hari sesuai jam di **Setting** (default **`16:00` WIB**). Agar jadwal tersebut berjalan otomatis, pasang 1 baris cron pada host VPS:

```bash
crontab -e
```
Tambahkan baris berikut (pastikan `cron.service` aktif dan zona waktu VPS adalah `Asia/Jakarta` / WIB):
```cron
* * * * * docker exec -u application smk-latekaje-web php artisan schedule:run >> /dev/null 2>&1
```

### Verifikasi Scheduler & Alert WhatsApp Sistem
```bash
# 1. Pastikan jadwal recap:unreturned --send terdaftar:
docker exec -u application smk-latekaje-web php artisan schedule:list

# 2. Cek daftar pinjaman belum kembali (mode dry-run, tidak mengirim pesan):
docker exec -u application smk-latekaje-web php artisan recap:unreturned

# 3. Uji command alert sistem (memakai provider WA aktif di Setting: GOWA / Meta Cloud API):
docker exec -u application smk-latekaje-web php artisan system:notify-wa "Uji kirim alert sistem dari VPS." --title="UJI ALERT LATEKAJE"
# Opsional kirim ke nomor uji tertentu (placeholder): --target=6281234567890
```

> **Catatan:** Perintah `system:notify-wa` membaca konfigurasi WA aktif (`gowa` atau `meta`) dari menu **Setting** secara aman (tidak mencetak token/kredensial ke log) dan mencatat hasil pengiriman ke `activity_logs` dengan aksi `system.wa_alert`.

---

## Auto-Backup Harian Database + Foto Privat + Off-site `rclone` Google Drive

Arsitektur backup menyimpan 2 salinan sekaligus: **lokal di VPS (retensi 7 hari)** dan **off-site Google Drive (retensi 30 hari)** — mencakup dump database `smk_latekaje` serta arsip foto privat `src/storage/app/private/`. **File `.env` tidak pernah diunggah ke cloud.**

### 1. Setup OAuth `rclone` Google Drive (`scope=drive.file`)
1. Di Google Cloud Console memakai akun operasional/backup (mis. `backup@sekolah.sch.id`):
   - Aktifkan **Google Drive API**.
   - Buat **OAuth Client ID** tipe *Desktop App* (pada Google Workspace disarankan *User Type: Internal* agar token tidak cepat kedaluwarsa).
2. Di VPS, jalankan `rclone config`:
   - Pilih `n` (New remote) → beri nama `gdrive` → tipe storage `drive`.
   - Masukkan Client ID & Client Secret milik Anda sendiri (jangan disimpan di Git).
   - Pilih **`scope = drive.file`** (*least privilege*: hanya dapat mengakses file/folder yang dibuat oleh `rclone` itu sendiri).
   - Selesaikan otorisasi OAuth sesuai petunjuk `rclone` (headless VPS menggunakan `rclone authorize "drive"` di laptop bila perlu).
3. Uji koneksi & pastikan folder tujuan dapat dibuat:
   ```bash
   rclone mkdir gdrive:VPS-ESKASONGO/backup-db/LATEKAJE
   rclone lsd gdrive:VPS-ESKASONGO/backup-db/LATEKAJE
   ```

### 2. Pasang Script Auto-Backup (`backup-latekaje.sh`)
Template bersih tersedia di [`deploy/docker-eskasongo/backup-latekaje.sh.example`](./backup-latekaje.sh.example). Salin ke folder `backups/` di luar `src/` dan kunci izinnya:

```bash
mkdir -p /home/eskasongo/docker/smk-latekaje-web/backups
cp /home/eskasongo/docker/smk-latekaje-web/src/deploy/docker-eskasongo/backup-latekaje.sh.example \
   /home/eskasongo/docker/smk-latekaje-web/backups/backup-latekaje.sh
chmod 700 /home/eskasongo/docker/smk-latekaje-web/backups
chmod 700 /home/eskasongo/docker/smk-latekaje-web/backups/backup-latekaje.sh
```

Fitur keamanan & keandalan pada template script:
- **`umask 077` & `chmod 700`/`600`**: hasil backup tidak dapat dibaca user lain di VPS.
- **Tanpa password hardcoded**: membaca `DB_PASSWORD` langsung dari `./src/.env` dan meneruskannya lewat `MYSQL_PWD` (tidak muncul di daftar proses `ps aux`).
- **Validasi integritas ganda**: memeriksa `gzip -t` **dan** penanda akhir `-- Dump completed` sebelum arsip dianggap valid.
- **Backup foto privat tanpa `.env`**: mengarsipkan `src/storage/app/private/` (`returns`, `procurements`, `damage-tickets`) dan memeriksa daftar isi dengan `tar -tzf`.
- **Retensi aman**: retensi **7 hari lokal** & **30 hari Google Drive** hanya dijalankan bila backup & upload hari itu sukses.
- **Alert WA otomatis saat gagal**: hook `trap on_exit EXIT` memanggil `php artisan system:notify-wa` bila ada tahap yang keluar dengan status non-zero.

### 3. Uji Manual & Jadwalkan Cron (Tiap 02:00 WIB)
```bash
# Uji jalankan manual sekali:
/home/eskasongo/docker/smk-latekaje-web/backups/backup-latekaje.sh
tail -n 30 /home/eskasongo/docker/smk-latekaje-web/backups/backup.log
rclone ls gdrive:VPS-ESKASONGO/backup-db/LATEKAJE/db/
```

Jika uji manual sukses, tambahkan jadwal harian jam **02:00 WIB** di `crontab -e`:
```cron
0 2 * * * /home/eskasongo/docker/smk-latekaje-web/backups/backup-latekaje.sh >> /home/eskasongo/docker/smk-latekaje-web/backups/cron.log 2>&1
```

---

## SOP Uji Simulasi Restore Backup (Aman Tanpa Menyentuh DB Produksi)

Lakukan uji simulasi restore minimal **1× per semester** (atau setelah perubahan besar) untuk memastikan file backup benar-benar dapat dipulihkan. Seluruh proses di bawah menggunakan database sementara **`smk_latekaje_restore_test`** sehingga database produksi `smk_latekaje` tidak tersentuh.

```bash
# 1. Pilih file backup terbaru (lokal atau unduh dulu dari Google Drive dengan rclone copy)
BACKUP_FILE="$(ls -1t /home/eskasongo/docker/smk-latekaje-web/backups/db/db_*.sql.gz | head -n 1)"
echo "Menguji restore dari: ${BACKUP_FILE}"

# 2. Validasi ulang integritas file gzip & penanda Dump completed
gzip -t "${BACKUP_FILE}"
gzip -dc "${BACKUP_FILE}" | grep -- '-- Dump completed' > /dev/null && echo "OK: Dump completed ditemukan"

# 3. Buat database sementara (gunakan password root MySQL saat diminta)
docker exec -it core-db-mysql mysql -u root -p -e \
  "DROP DATABASE IF EXISTS smk_latekaje_restore_test; CREATE DATABASE smk_latekaje_restore_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

# 4. Restore isi backup ke database sementara
gzip -dc "${BACKUP_FILE}" | docker exec -i core-db-mysql mysql -u root -p smk_latekaje_restore_test

# 5. Bandingkan jumlah baris tabel kunci antara DB produksi dan DB simulasi
docker exec -it core-db-mysql mysql -u root -p -e "
  SELECT 'users' AS tabel,
         (SELECT COUNT(*) FROM smk_latekaje.users) AS produksi,
         (SELECT COUNT(*) FROM smk_latekaje_restore_test.users) AS restore_test
  UNION ALL
  SELECT 'assets',
         (SELECT COUNT(*) FROM smk_latekaje.assets),
         (SELECT COUNT(*) FROM smk_latekaje_restore_test.assets)
  UNION ALL
  SELECT 'asset_items',
         (SELECT COUNT(*) FROM smk_latekaje.asset_items),
         (SELECT COUNT(*) FROM smk_latekaje_restore_test.asset_items)
  UNION ALL
  SELECT 'procurements',
         (SELECT COUNT(*) FROM smk_latekaje.procurements),
         (SELECT COUNT(*) FROM smk_latekaje_restore_test.procurements)
  UNION ALL
  SELECT 'loans',
         (SELECT COUNT(*) FROM smk_latekaje.loans),
         (SELECT COUNT(*) FROM smk_latekaje_restore_test.loans);
"

# 6. WAJIB hapus database sementara setelah verifikasi selesai
docker exec -it core-db-mysql mysql -u root -p -e "DROP DATABASE IF EXISTS smk_latekaje_restore_test;"
```

*(Opsional untuk arsip foto privat: ekstrak ke folder sementara di `/tmp/restore_priv_test`, cek jumlah file, lalu hapus dengan `rm -rf /tmp/restore_priv_test` — jangan langsung menimpa `src/storage/app/private/`.)*

---

## Catatan Keamanan Operasional

1. **Jangan unggah `.env` ke cloud / Git**: file `.env` berisi `APP_KEY` dan `DB_PASSWORD`. Simpan salinan cadangan `APP_KEY` secara terpisah di password manager pengelola IT sekolah (bukan di folder cloud backup otomatis).
2. **Kunci permission file sensitif**:
   - `./src/.env` → dimiliki `application:application`, mode **`600`**.
   - Folder `backups/` & `backup-latekaje.sh` → mode **`700`**, file `.sql.gz` & `.tar.gz` → mode **`600`**.
3. **Tanpa `ports:` di `docker-compose.yml`**: seluruh trafik masuk harus melewati `core-proxy-npm` (HTTPS / TLS Let's Encrypt) pada network internal `app-network`.
4. **Hardening header & proxy**: pastikan `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, `TRUSTED_PROXIES=172.16.0.0/12`, dan `ALLOW_GENERIC_KIOSK=false`.
5. **Rotasi password DB `smk_latekaje` secara berkala** (rekomendasi tiap 6–12 bulan atau saat pergantian pengelola):
   - Ubah password user `smk_latekaje` di `core-db-mysql` (`ALTER USER 'smk_latekaje'@'%' IDENTIFIED BY '<PASSWORD_DB_BARU>'; FLUSH PRIVILEGES;`).
   - Segera perbarui `DB_PASSWORD` di `./src/.env` (`chmod 600`), lalu jalankan `php artisan optimize:clear && php artisan optimize` di container `smk-latekaje-web`.
   - Uji akses aplikasi & jalankan ulang `backup-latekaje.sh` manual 1× untuk memastikan koneksi backup ikut memakai password baru.
6. **Kunci `rclone` minimal**: selalu gunakan `scope=drive.file` dan simpan file `rclone.conf` dengan izin `chmod 600`.
