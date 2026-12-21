# Creative Universe Backend

Repository Laravel untuk API, sesi Portal, otorisasi server, skema dan feature tests. Manifest menerima PHP `~8.5.0`. Untuk mengulang baseline development gunakan PHP **8.5.7** dan Composer **2.10.1**. Dependensi aplikasi mengikuti [composer.json](composer.json) dan [composer.lock](composer.lock).

Mulai dari [instruksi repo](AGENTS.md) untuk menemukan konteks, scope validasi, dan dokumen yang perlu dirawat. [Workflow lintas repo](../docs/GOVERNANCE.md)

## Development lokal

Jalankan dari root Git repo di PowerShell atau shell POSIX. Periksa `php -v`,
`php --ini`, `php -m` dan `composer --version`. Composer dan Artisan harus
memakai PHP CLI yang sama. Composer melaporkan PHP yang berjalan, sehingga
nama folder runtime saja tidak cukup. Pastikan persyaratan lockfile terpenuhi,
aktifkan `pdo_sqlite` untuk database lokal dan siapkan ekstensi `zip` atau
program ekstraksi ZIP untuk paket Composer.

```text
composer validate --strict
composer check-platform-reqs --lock
composer install --prefer-dist --no-interaction
```

Siapkan `.env` dan file SQLite kosong bila belum ada. Pilih blok sesuai shell.

```powershell
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
if (-not (Test-Path database/creative-universe-dev.sqlite)) {
    New-Item -ItemType File database/creative-universe-dev.sqlite | Out-Null
}
```

```sh
test -e .env || cp .env.example .env
test -e database/creative-universe-dev.sqlite || touch database/creative-universe-dev.sqlite
```

Gunakan proses bersih. Variabel dari shell atau host dapat mendahului `.env`.
Jalankan `php artisan config:clear`. Periksa konfigurasi efektif secara lokal
dengan `php artisan config:show database`. Sebelum migrasi, pastikan koneksi
default adalah `sqlite`, URL SQLite kosong (`DB_URL`), dan path database menunjuk
file `database/creative-universe-dev.sqlite` di checkout ini. Tahan migrasi bila
target berbeda. Pastikan `storage/`, `bootstrap/cache/`, direktori database dan
file SQLite bisa ditulis. Buat `APP_KEY` lokal dengan `php artisan key:generate`
hanya saat key belum ada di `.env` maupun di environment proses. Simpan key
yang sama saat memulihkan database atau sesi yang masih diperlukan.

```text
php artisan migrate --no-interaction
php artisan migrate:status
php artisan serve --no-reload --host=127.0.0.1 --port=8000
```

Cek `http://127.0.0.1:8000/up` (200) dan `/sanctum/csrf-cookie` (204). Profil
[.env.example](.env.example) memakai sesi SQLite serta broadcast dan mail ke log.
Endpoint Portal development tertutup pada profil default. Jalur minimum ini
berjalan dengan PHP dan SQLite lokal tanpa kredensial layanan luar. Konfigurasi
khusus Pusher dan identitas memakai konfigurasi privat. Simpan `.env`, key dan
database di luar Git dan snapshot environment bersama.

Unggahan foto profil Portal mendukung JPEG, PNG, dan WebP hingga 5 MiB.
Untuk PHP lokal, pastikan `upload_max_filesize = 5M` dan `post_max_size = 8M`
atau lebih besar agar seluruh permintaan multipart muat. Jalankan `php --ini`
untuk melihat lokasi konfigurasi aktif, lalu mulai ulang backend setelah mengubahnya.

**Login Portal dengan MySQL atau MariaDB.** Jalankan Laravel pada loopback dan setel
`CU_DEVELOPMENT_PORTAL=true` serta `CU_DEVELOPMENT_MYSQL_LOGIN=true` di `.env`.
Profil ini memerlukan koneksi database loopback, `APP_KEY`, dan sesi database pada
koneksi yang sama. Untuk MariaDB 10.5.29 di cPanel melalui tunnel SSH, gunakan
`DB_CONNECTION=mariadb`, `DB_HOST=127.0.0.1`, dan `DB_PORT` sesuai port lokal
tunnel. Driver MariaDB menetapkan default timestamp secara eksplisit. Skema
memakai kolasi `utf8mb4_nopad_bin` dan mensyaratkan pemeriksaan `CHECK` aktif.
Opt-in ini berlaku untuk CSRF, login, pemeriksaan sesi, logout, onboarding,
API persetujuan Creative yang tetap memeriksa izin reviewer, dan pengaturan akun
sendiri (`/api/portal/account`). Perubahan sandi Admin lokal yang diprovisi
tetap memerlukan `CU_DEVELOPMENT_PASSWORD_CHANGE=true`. Onboarding memakai
katalog departemen aktif. Untuk database development dengan katalog sintetis,
jalankan `php artisan db:seed --class=DevelopmentDepartmentSeeder`. Route development
lainnya tetap memakai profil SQLite. Untuk admin lokal yang berwenang,
jalankan `php artisan dev:provision-admin nama-admin` dari backend. Masukkan
kata sandi saat diminta. Form Portal memilih akun lokal berdasarkan username
yang terdaftar dan mengirim username lainnya ke Doran.

Untuk menyiapkan akun development di perangkat lain, aktifkan profil Portal
lokal di `.env` dan jalankan migrasi pada database development perangkat itu.
Dari folder backend, jalankan:

```text
php artisan db:seed --class=DevAccountSeeder
```

Seeder membuat `root` (Admin), `user` (Member), `creative` (Creative Designer),
`manager` (Manager), dan `spv` (SPV) dengan kata sandi `admin`. Seeder hanya
berjalan pada profil Portal development lokal. Menjalankannya ulang tidak
membuat akun ganda. Jika ada akun lokal yang bentrok, seeder berhenti tanpa
menimpa akun tersebut. Untuk database development baru yang memerlukan kata
sandi khusus, gunakan `php artisan dev:provision-portal-accounts`.

Adapter HTTP Doran memakai `DORAN_API_URL` dan `DORAN_API_KEY` dari `.env`.
Setel `DORAN_API_SUBJECT_FIELD` ke path JSON ID akun permanen yang dikonfirmasi
pemilik API. Profil MySQL dan MariaDB selalu memilih adapter HTTP dan mengembalikan
`doran_unavailable` jika konfigurasi Doran belum lengkap. Profil SQLite
development masih dapat memakai adapter sintetis. Format request mengikuti
kode legacy, yang mengirim key dalam query dan body form URL-encoded. Perlakukan URL request
lengkap sebagai rahasia pada log dan tracing.

Uji lokal historis memakai `DORAN_API_SUBJECT_FIELD=id`. Konfirmasi bahwa ID
tersebut stabil dan unik sebelum menggunakan pemetaan ini di produksi.
Setel `DORAN_API_NAME_FIELD` ke path JSON nama lengkap yang dikonfirmasi pemilik
API. Nama dipakai untuk mengisi formulir onboarding jika profil Portal belum
memiliki nama. Konfigurasi ini opsional dan nama yang sudah tersimpan tetap dipakai.

**Validasi dan pemulihan.** Tes memakai SQLite in-memory dari
[phpunit.xml](phpunit.xml). Jalankan dari shell tanpa override profil server.

Pada MySQL, kegagalan migrasi dapat meninggalkan tabel atau kolom yang sudah
dibuat. Jika `migrate:status` masih menandai migrasi tersebut sebagai tertunda,
periksa perubahan skema dan data sebelum menjalankannya kembali.

```sh
composer validate --strict
composer check-platform-reqs
composer audit --locked
php artisan test
```

Jika instalasi gagal, periksa PHP CLI, ekstensi, izin dan akses registry,
lalu ulangi `composer install` dari lockfile. Jika konfigurasi efektif salah,
hapus override dari shell lokal, jalankan `php artisan config:clear`, lalu ulangi
pemeriksaan database. Untuk SQLite rusak, hentikan server dan simpan salinan file
database serta key secara privat sebelum memulihkan snapshot. Untuk profil sekali
pakai, buat checkout dan SQLite baru lalu jalankan migrasi lagi. `--no-reload`
mempertahankan konfigurasi proses PHP saat server dimulai.

[Laravel configuration](https://laravel.com/docs/13.x/configuration) ·
[Composer install dan platform requirements](https://getcomposer.org/doc/03-cli.md)

## Pintu masuk API dan tes

| Cari | Sumber |
|---|---|
| Registrasi Portal dan profilnya | [routes/web.php](routes/web.php) memuat [route Portal per domain](routes/portal/). Gerbang development memeriksa loopback, opt-in, dan sesi database. [DevelopmentProfile](app/Services/Development/DevelopmentProfile.php) membedakan profil SQLite dan cakupan khusus MySQL yang dijelaskan di atas. [routes/api.php](routes/api.php) adalah placeholder. |
| Onboarding dan Home | [Route Auth](routes/portal/auth.php), [tes onboarding](tests/Feature/Portal/Auth/OnboardingTest.php), dan [tes akses kembali dari Home](tests/Feature/Portal/Home/HomeResumeTest.php). Maintainer backend merawat semantik request, response, izin dan tes. Maintainer frontend mereview perubahan yang memengaruhi state layar dan tipe konsumen. [Alur Portal](../docs/knowledge/portal-login-onboarding-home.md#alur-state-ui-dan-api-development) |
| Fixture testing | [Route fixture](routes/fixtures/) dan [feature tests fixture](tests/Feature/Fixtures/) dikelompokkan per domain. [Gerbang fixture](app/Http/Middleware/RequireLocalPortalFixture.php) mensyaratkan opt-in di lingkungan testing. |
| Health dan fondasi sesi | [bootstrap/app.php](bootstrap/app.php) mendaftarkan `/up` dan middleware API stateful. `/sanctum/csrf-cookie` melayani bootstrap cookie CSRF Sanctum. Bukti integrasi login resmi mengikuti gerbang baseline. [Bukti PoC sintetis](../docs/feasibility/FRONTEND_BACKEND_INTEGRATION.md#bukti-poc-terisolasi) |

Gunakan [Knowledge Base](../docs/README.md) untuk kebutuhan lintas repo, keputusan bisnis, dan status bukti. Perbarui README ini saat registrasi atau profil lokal berubah. Perubahan kontrak perlu rujukan konsumen dan tes pada revisi yang kompatibel.

## Dokumentasi teknis

- [Peta domain](docs/domains.md) · Route, controller, service, tabel, dan tes menurut profil.
- [Resep endpoint](docs/recipes.md) · Registrasi route, akses, validasi, workflow, dan verifikasi.
- [Register utang teknis](docs/debt.md) · Baseline audit, dampak, status, dan pemilik keputusan.
- [Backend Architecture Standard](docs/architecture.md) · Organisasi layer, domain, dependency, route, data, dan test.
- [Backend Naming Standard](docs/naming.md) · Penamaan source code, folder, route, dan identifier data.

Perbarui petunjuk lokal dan peta route di README ketika entry point atau profil berubah. Untuk perubahan kontrak atau migrasi, perbarui dokumen topik yang sudah ada. Jika detail yang dibutuhkan pembaca belum punya tempat, tambahkan halaman per domain di `docs/` pada repo ini dan tautkan dari README. Tautkan route, migrasi dan feature test yang membuktikan perilaku.

- **API** · Dokumentasikan metode/path, profil, izin dan perbedaan request/response, status/error atau semantik retry yang memengaruhi konsumen. Nyatakan kompatibilitas dan tautkan revisi pasangan saat tipe atau state UI berubah.
- **Data** · Dokumentasikan invariant, pengaruh migrasi pada data lama, serta cara upgrade, backfill atau pemulihan yang diperlukan operator. Rujuk keputusan bisnis/data dan batas engine yang relevan.

### Workflow dan batas HTTP

Adapter HTTP memvalidasi laporan tiket login dan membentuk respons dari hasil intake. Pembaca foto memverifikasi byte dan hash setelah controller memeriksa akses. Grup role Creative sekarang dimiliki aturan akses, dan proyeksi Home menggunakan query akses milik domain terkait.

Workflow yang menulis beberapa record dipanggil dari transaksi sesi Portal setelah pemeriksaan ulang aktor. Pembuatan percakapan, audit, inbox, dan entri delivery yang terkait tetap berada dalam transaksi operasi. Claim tiket Fixtures memakai workflow tersendiri dan mempertahankan transaksi SQLite. Query ekspor Forms, publikasi snapshot Assessment, serta perubahan cabang dan status KV memiliki batas operasi masing-masing.

Suite utama memakai SQLite. Jalankan pemeriksaan dua koneksi MySQL dengan mengisi `CU_SOC_MYSQL_DATABASE` menggunakan nama database kosong berawalan `cu_soc_test_`. Sediakan kredensial MySQL development melalui konfigurasi `DB_*` yang berlaku dan berikan akses hanya pada database uji tersebut. Tes menjalankan migrasi dan menyimpan data sintetis di database uji, sehingga setiap run memerlukan database kosong.

```sh
vendor/bin/phpunit --do-not-cache-result tests/Integration/MySql/WorkflowContentionTest.php
```

### Portal notifications

`GET /api/portal/notifications` returns a paginated inbox and the unread count
for the signed-in recipient. `POST /api/portal/notifications/{id}/read` marks
the item read by default and accepts `{"read":false}` to mark it unread.
`POST /api/portal/notifications/{id}/dismiss` hides the item for that recipient.
Apply the migration adding `dismissed_at` before serving these endpoints.
Existing recipients remain visible after migration.

## Target cPanel

Rilis terpadu memakai Laravel sebagai struktur paket dan hasil static export Next.js di `public/`. Document root host mengarah ke direktori `public/` paket yang telah dirakit. Persyaratan runtime, routing, engine, smoke dan restore mengikuti [gerbang cPanel](../docs/feasibility/CPANEL_COMPATIBILITY.md#mandatory-hosting-requirements-dan-checklist-verifikasi) dan [Backend Production Readiness](../docs/feasibility/BACKEND_PRODUCTION_READINESS.md#p0--gerbang-rilis). Bukti SQLite lokal berlaku untuk development dan testing.


Setiap push ke `main` memicu workflow [staging](.github/workflows/stage-build.yml). Setelah tes lulus, workflow merakit Laravel beserta dependensi production dan memublikasikannya ke branch `main` repo publik `Creative-Universe-App/backend-release`. Inisialisasi repo rilis dengan README agar branch `main` tersedia, lalu beri repository secret `STAGE_RELEASE_TOKEN` akses Contents read/write hanya ke repo rilis.

Di cPanel, checkout repo rilis di `/home/creativedoran/backend-release`. Gunakan **Update from Remote**, lalu **Deploy HEAD Commit** untuk [menyiapkan symlink](.cpanel.yml) dengan Bash dan GNU coreutils. Laravel berjalan langsung dari checkout. Setelah push backend, beri jeda awal 1–2 menit untuk GitHub Actions dan cron auto-pull staging, lalu verifikasi bahwa revisi baru sudah dilayani sebelum mengukur. Gunakan **Update from Remote** bila checkout yang dikelola secara manual perlu diperbarui.

- Pertahankan `/home/creativedoran/stage`. Jika checkout belum memiliki `.env`, deploy menautkannya ke `stage/.env` di server. Jangan commit kredensial. Untuk memakai data lama, tetapkan `LARAVEL_STORAGE_PATH=/home/creativedoran/stage/storage` di `.env` server sebelum aktivasi dan pastikan direktori itu dapat ditulis. Tanpa pengaturan ini Laravel menggunakan storage checkout.
- `public_html/stage` mengarah ke `/home/creativedoran/backend-release/public`. Deploy hanya mengganti symlink lama ke `/home/creativedoran/stage/public` atau membuat tautan yang belum ada. Pastikan aturan domain utama meneruskan `/stage/up` ke Laravel staging dan verifikasi HTTP 200.
- Untuk pemulihan awal, arahkan kembali symlink ke `/home/creativedoran/stage/public` jika instalasi lama masih lengkap. Untuk membatalkan pembaruan berikutnya, pulihkan revisi rilis yang sudah teruji lalu perbarui checkout.

### Akses Portal melalui gateway staging

Tambahkan `APP_ENV=staging`, `APP_DEBUG=false`, dan
`CU_STAGING_PORTAL_GATEWAY_TOKEN` ke konfigurasi privat Laravel staging.
Gunakan token acak, misalnya 64 karakter heksadesimal dari `openssl rand -hex 32`.
Perbarui cache konfigurasi Laravel jika aktif. Pertahankan `APP_KEY` dan
konfigurasi MySQL yang sudah digunakan server.

Simpan token yang sama pada konfigurasi server gateway Next.js. Gateway harus
mengirimkannya dalam header `X-CU-Staging-Gateway` dari server ke Laravel
melalui HTTPS. Gateway mengambil header dari konfigurasi privatnya sendiri.
Akses ini mencakup login, sesi, Home, onboarding, dan Account pribadi.
Kredensial pengguna, otorisasi, dan CSRF tetap diperiksa oleh Laravel.

Gunakan `SESSION_DRIVER=database`, `SESSION_PATH=/`, `SESSION_DOMAIN=null`,
dan `SESSION_SECURE_COOKIE=true` untuk sesi pada origin preview HTTPS.
Verifikasi `GET /stage/api/portal/csrf` merespons `404` tanpa token dan
`204` dengan token. Uji login, reload Account, dan logout melalui frontend.

Respons berhasil untuk CSRF, login, dan sesi pada profil development dan staging
menyertakan `laravel` dan `portal_db` di `Server-Timing`. Target saat ini di bawah
500 ms untuk Laravel, dengan 300 ms sebagai sasaran berikutnya. `portal_db`
menunjukkan waktu kueri pada koneksi database default. Bandingkan kedua metrik
dengan waktu upstream gateway dan waktu browser untuk melokalisasi jeda.
POST login juga memisahkan waktu kueri untuk pencarian akun, reservasi perangkat,
dan pembukaan sesi di controller.
Di staging, `portal_connect` mengukur pembukaan dan konfigurasi koneksi PDO.
`portal_session_read`, `portal_session_write`, dan `portal_session_gc` mengukur
operasi penyimpanan sesi. Durasi operasi ini dapat mencakup pembukaan koneksi.

Route produk frontend `/odcs` memakai gateway staging yang sama. Gateway
mengizinkan daftar dan detail request Design serta daftar, detail, pembuatan
dan penyuntingan draft Design pada `/api/portal/odcs/design/`. Laravel tetap
memeriksa sesi, kepemilikan draft, hak akses request dan CSRF untuk mutasi.
Submit dan aksi review Design berada di luar izin staging ini.

`GET /stage/api/development-status.php` memakai token gateway yang sama dan
hanya tersedia pada profil staging melalui HTTPS. Endpoint memanggil
`migrate:status` untuk melaporkan apakah ada migrasi tertunda dan mengembalikan
jumlah identitas login lokal jika tabelnya tersedia.

`POST /stage/api/development-migrate.php` runs pending migrations on HTTPS
staging with the gateway token. It takes no command arguments from the request.
Check the diagnostic endpoint for `up_to_date` after a `204` response.
A concurrent migration returns `409`.

`POST /stage/api/development-seed.php` menjalankan provisioning lima akun
sintetis Portal (`root`, `user`, `creative`, `manager`, `spv`) melalui HTTPS.
Gunakan `CU_STAGING_PORTAL_GATEWAY_TOKEN` yang sudah digunakan Portal dan
diagnostik, lalu kirim di header `X-CU-Staging-Gateway`. Kirim sandi
1–72 byte untuk kelima akun dalam field `password` pada body JSON.
Respons sukses adalah `204`. Sandi kosong atau tidak valid menghasilkan `422`.
Gunakan sandi yang sama saat mengulang request. Untuk mengganti sandi akun
fixture staging yang sudah ada, sertakan `reset_password: true` dalam body JSON. Periksa jumlah akun melalui
endpoint diagnostik.
