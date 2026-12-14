# Creative Universe Backend

Repository Laravel untuk API, sesi Portal, otorisasi server, skema dan feature tests. Gunakan PHP 8.5 dan Composer 2.x. Dependensi aplikasi dan versi yang terpasang mengikuti [composer.json](composer.json) dan [composer.lock](composer.lock).

Mulai dari [instruksi repo](AGENTS.md) untuk menemukan konteks, scope validasi, dan dokumen yang perlu dirawat. [Workflow lintas repo](https://github.com/Creative-Universe-App/docs/blob/main/GOVERNANCE.md)

## Development lokal

Dari root Git repository, jalankan:

```powershell
composer install
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
if (-not (Test-Path database/creative-universe-dev.sqlite)) {
    New-Item -ItemType File database/creative-universe-dev.sqlite | Out-Null
}
php artisan key:generate  # hanya saat APP_KEY masih kosong
php artisan migrate
php artisan serve --host=127.0.0.1 --port=8000
```

Periksa `DB_CONNECTION` dan `DB_DATABASE` di konfigurasi lokal sebelum migrasi. Template menggunakan `database/creative-universe-dev.sqlite`. Tes dijalankan dengan SQLite in-memory sesuai [phpunit.xml](phpunit.xml). Broadcast lokal menggunakan koneksi `log`. Konfigurasi Pusher untuk uji Channels berada di konfigurasi privat server.

```sh
composer validate --strict
composer check-platform-reqs
composer audit --locked
php artisan test
```

## Pintu masuk API dan tes

| Cari | Sumber |
|---|---|
| Registrasi Portal dan profilnya | [routes/web.php](routes/web.php) mendaftarkan `/api/portal/*` untuk Portal development. [Gerbang development](app/Http/Middleware/RequireDevelopmentAdmin.php) membatasi akses pada profil lokal yang diaktifkan, loopback, SQLite dan sesi database. [routes/api.php](routes/api.php) adalah placeholder. |
| Onboarding dan akses Home | [Controller onboarding](app/Http/Controllers/Auth/PortalOnboardingController.php), [tes onboarding development](tests/Feature/DevelopmentPortalOnboardingTest.php) dan pemetaan UI/API terpin. Maintainer backend merawat semantik request, response, izin dan tes. Maintainer frontend mereview perubahan yang memengaruhi state layar dan tipe konsumen. [Alur Portal](https://github.com/Creative-Universe-App/docs/blob/main/knowledge/portal-login-onboarding-home.md#alur-state-ui-dan-api-development) |
| Fixture testing | [routes/web.php](routes/web.php) memuat [routes/retail.php](routes/retail.php) dan [routes/fixture-forms.php](routes/fixture-forms.php) untuk fixture. [Gerbang fixture](app/Http/Middleware/RequireLocalPortalFixture.php) mensyaratkan opt-in di lingkungan testing. Cocokkan route dengan [feature tests](tests/Feature/) dan [migrasi](database/migrations/). |
| Health dan fondasi sesi | [bootstrap/app.php](bootstrap/app.php) mendaftarkan `/up` dan middleware API stateful. `/sanctum/csrf-cookie` melayani bootstrap cookie CSRF Sanctum. Bukti integrasi login resmi mengikuti gerbang baseline. [Bukti PoC sintetis](https://github.com/Creative-Universe-App/docs/blob/main/feasibility/FRONTEND_BACKEND_INTEGRATION.md#bukti-poc-terisolasi) |

Gunakan [Knowledge Base](https://github.com/Creative-Universe-App/docs) untuk kebutuhan lintas repo, keputusan bisnis, dan status bukti. Perbarui README ini saat registrasi atau profil lokal berubah. Perubahan kontrak perlu rujukan konsumen dan tes pada revisi yang kompatibel.

## Dokumentasi teknis

Perbarui petunjuk lokal dan peta route di README ketika entry point atau profil berubah. Untuk perubahan kontrak atau migrasi, perbarui dokumen topik yang sudah ada. Jika detail yang dibutuhkan pembaca belum punya tempat, tambahkan halaman per domain di `docs/` pada repo ini dan tautkan dari README. Tautkan route, migrasi dan feature test yang membuktikan perilaku.

- **API** · Dokumentasikan metode/path, profil, izin dan perbedaan request/response, status/error atau semantik retry yang memengaruhi konsumen. Nyatakan kompatibilitas dan tautkan revisi pasangan saat tipe atau state UI berubah.
- **Data** · Dokumentasikan invariant, pengaruh migrasi pada data lama, serta cara upgrade, backfill atau pemulihan yang diperlukan operator. Rujuk keputusan bisnis/data dan batas engine yang relevan.

## Target cPanel

Rilis terpadu memakai Laravel sebagai struktur paket dan hasil static export Next.js di `public/`. Document root host mengarah ke direktori `public/` paket yang telah dirakit. Persyaratan runtime, routing, engine, smoke dan restore mengikuti [gerbang cPanel](https://github.com/Creative-Universe-App/docs/blob/main/feasibility/CPANEL_COMPATIBILITY.md#mandatory-hosting-requirements-dan-checklist-verifikasi) dan [Backend Production Readiness](https://github.com/Creative-Universe-App/docs/blob/main/feasibility/BACKEND_PRODUCTION_READINESS.md#p0--gerbang-rilis). Bukti SQLite lokal berlaku untuk development dan testing.
