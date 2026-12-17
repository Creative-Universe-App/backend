# Menambah endpoint backend

## Tentukan kontrak dan profil

1. Temukan domain, file route, controller, dan tes yang sudah ada di [peta domain](domains.md). Catat metode HTTP, URL, binding parameter, bentuk request dan respons, status, dan error pertama untuk kondisi gagal yang bersamaan. Gunakan istilah pada [standar penamaan](naming.md).
2. Daftarkan endpoint pada grup route domain yang memiliki profil yang sesuai. Pertahankan urutan registrasi bila path statis dan parameter dapat bertabrakan. Beri route baru nama unik dengan notasi titik. Periksa hasil `php artisan route:list --json -v` untuk metode, URI, action, nama, dan middleware.
3. Pertahankan guard, sesi, dan CSRF dari grup. Endpoint Fixtures memakai gerbang Testing dengan opt-in [RequireLocalPortalFixture](../app/Http/Middleware/RequireLocalPortalFixture.php). Endpoint Portal development memakai [RequireLocalDevelopmentProfile](../app/Http/Middleware/RequireLocalDevelopmentProfile.php). Profil ini memeriksa loopback, opt-in, dan sesi database. Dukungan MySQL dibatasi oleh nama route. Perubahan daftar izin profil memerlukan persetujuan tersendiri.

## Letakkan akses, validasi, dan operasi

- Periksa otorisasi terhadap aksi dan objek sebelum data sensitif dibaca untuk respons atau dimutasi. Gunakan aturan akses domain yang sama untuk pemanggil lain bila berlaku. Uji aktor yang diizinkan dan aktor yang dilarang, termasuk pemilik objek yang berbeda.
- Gunakan FormRequest untuk validasi input bila eksekusinya berada pada titik yang sesuai dengan kontrak. Pada refactor endpoint yang sudah berjalan, bandingkan respons saat dua kondisi gagal sekaligus, misalnya sesi tidak sah dan input invalid. Pertahankan validasi pada titik semula bila FormRequest mendahului pemeriksaan akses, lookup, atau lock yang memengaruhi error pertama. Rekam pengecualian di register utang teknis.
- Gunakan pola [StartDesignWork](../app/Services/Design/StartDesignWork.php) untuk operasi bertahap. [DesignWorkController](../app/Http/Controllers/Portal/ODCS/Design/DesignWorkController.php) memanggil operasi mulai kerja dalam [transaksi PortalSession](../app/Services/Portal/PortalSession.php), kemudian membentuk respons. Transaksi sesi mempertahankan refresh, pemeriksaan ulang aktor, dan retry. Workflow mempertahankan lock designer sebelum lock task serta menangani replay timer aktif. Service mengembalikan hasil bisnis untuk diserialisasi oleh layer HTTP.
- Untuk query baca sederhana, Query Builder di controller dapat digunakan jika akses per objek tetap jelas dan query tidak memuat workflow atau aturan berulang. Tambahkan service bila terdapat operasi bisnis nyata yang perlu dikelola, sesuai [standar arsitektur](architecture.md).

## Buktikan perilaku

1. Tambahkan atau gunakan feature test pada profil route untuk akses yang diizinkan, penolakan, dan respons aktual. Uji urutan error bila pemeriksaan berpotensi bersaing. Untuk write yang dapat diulang, uji replay identik, payload konflik, dan state akhir bila relevan. Pada refactor tanpa cakupan yang memadai, tambahkan tes karakterisasi sebelum memindahkan operasi.
2. Jalankan `vendor/bin/phpunit --do-not-cache-result --filter NamaTes`, lalu `vendor/bin/phpunit --do-not-cache-result`. Untuk concurrency yang memerlukan dua koneksi MySQL, ikuti konfigurasi database uji terisolasi pada [README](../README.md#workflow-dan-batas-http). Jalankan `vendor/bin/pint --test` pada PHP yang disentuh.
3. Perbarui peta domain dan dokumen kontrak yang terdampak. Daftarkan file baru atau path hasil rename di [indeks file](rename.md). Verifikasi tautan, periksa diff, dan ikuti [Definition of Done](../../docs/GOVERNANCE.md#definition-of-done) sebelum menyerahkan commit.
