# Creative Universe Backend

Fondasi API memakai skeleton native Laravel 13.11.0 dengan Laravel Framework 13.45.0, PHP 8.5, Composer 2.x, Sanctum 4.5.0, dan Pusher PHP SDK 7.3.0. Versi transitive dikunci di `composer.lock`. Jalankan PHP 8.5 untuk Composer dan Artisan. Verifikasi dengan `php -v` dan `composer --version`.

## Development lokal

Dari `backend/`, jalankan:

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

Template memakai `database/creative-universe-dev.sqlite`. Sebelum migrasi, periksa `DB_CONNECTION` dan `DB_DATABASE` di `.env` memakai database terpisah. Basis ini memakai migrasi native Laravel dan Sanctum. Tes memakai SQLite in-memory. Endpoint kesehatan adalah `/up`. Jalur aplikasi API didaftarkan melalui `routes/api.php`. Middleware API stateful dan endpoint CSRF Sanctum sudah terpasang sebagai fondasi autentikasi.

Broadcast lokal memakai koneksi `log`. Untuk pengujian Channels, atur `BROADCAST_CONNECTION=pusher` dan variabel `PUSHER_APP_*` pada konfigurasi privat server. Akun nyata dan channel fitur mengikuti spesifikasi modul pada tahap berikutnya.

```sh
composer validate --strict
composer check-platform-reqs
composer audit --locked
php artisan test
```

## Target cPanel

- Gunakan PHP 8.5 untuk proses web dan CLI. Verifikasi ekstensi runtime, driver PDO, HTTPS, akses database, dan izin tulis `storage/` serta `bootstrap/cache/` pada akun hosting.
- Arahkan document root aplikasi Laravel hanya ke `backend/public/`. Tempatkan sumber aplikasi dan `.env` di luar document root.
- Gunakan database target yang disiapkan khusus. Jalankan `composer install --no-dev --optimize-autoloader`, migrasi setelah peninjauan target, dan `php artisan optimize` dari direktori backend.
- Sajikan hasil static export frontend melalui Apache. Siapkan routing ke Laravel untuk `/api/*`, `/sanctum/*` dan `/up` sesuai topologi hosting. Jika API memakai origin atau subdomain berbeda, konfigurasikan CORS, domain stateful, dan atribut cookie sesuai alamat yang ditetapkan.
- Verifikasi akses langsung ke halaman statis dan rute autentikasi dari origin produksi sebelum membuka akses. Dukungan ekstensi, rewrite dan worker pada akun cPanel tetap perlu dibuktikan.

Acuan resmi [Laravel deployment](https://laravel.com/docs/13.x/deployment) dan [Laravel Sanctum](https://laravel.com/docs/13.x/sanctum).
