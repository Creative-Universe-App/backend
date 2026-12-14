# AGENTS · Creative Universe Backend

Repo Laravel ini memiliki kontrak API, sesi Portal, otorisasi server, model data, migrasi, adapter Doran dan tesnya. Pemilik Doran memiliki kontrak identitas resmi. Aturan bisnis yang memerlukan keputusan mengikuti pemilik proses dan catatan domain. Mantapkan bukti sesuai profil yang digunakan, terutama untuk membedakan Portal development, fixture testing, dan kesiapan produksi.

## Mulai dari lingkup tugas

Temukan root dengan `git rev-parse --show-toplevel` dan ikuti [Git Synchronization](https://github.com/Creative-Universe-App/docs/blob/main/GOVERNANCE.md#git-synchronization). Periksa `AGENTS.md` yang berlaku pada path yang disentuh. Pilih route, layanan, migrasi atau tes yang terkait dengan perubahan. Jika sumber lintas repo tidak tersedia, catat rujukan serta bagian yang tertahan dan lanjutkan perubahan lokal yang independen.

| Tugas | Pintu masuk |
|---|---|
| Kontrak endpoint, sesi atau izin | [Peta route dan tes](README.md#pintu-masuk-api-dan-tes) → route terdaftar → middleware, controller/layanan, serta feature test yang sesuai. |
| Skema, migrasi dan data | [Migrasi Laravel](database/migrations/) dan [feature tests](tests/Feature/). Ikuti [kontrak, skema, dan data legacy](https://github.com/Creative-Universe-App/docs/blob/main/knowledge/kontrak-dan-data-legacy.md) jika perubahan melibatkan keputusan data lintas domain atau impor. |
| Profil lokal dan pengujian | [Development lokal](README.md#development-lokal), [composer.json](composer.json) dan [profil tes](phpunit.xml). Verifikasi konfigurasi database sebelum operasi yang mengubah data. |
| Kebutuhan, izin produk atau kontrak resmi | [Alur produk](https://github.com/Creative-Universe-App/docs/blob/main/README.md#alur-produk) → note domain yang relevan, lalu [Open Decisions](https://github.com/Creative-Universe-App/docs/blob/main/OPEN_DECISIONS.md) bila substansi masih terbuka. |
| Perubahan yang dikonsumsi UI | [Panduan frontend](https://github.com/Creative-Universe-App/frontend/blob/main/README.md#documentation) untuk pemetaan tipe, state dan error pada revisi yang kompatibel. |

Gunakan kemampuan Laravel dan pola layanan serta tes yang sudah ada. Letakkan otorisasi pada jalur server dan pertahankan batas profil serta middleware yang disetujui. Periksa akses per aksi/objek dan kompatibilitas data lama sesuai dampak. Gunakan data sintetis atau fixture yang berizin untuk pengujian lokal.

## Sebelum serah terima

- Untuk perubahan kode, jalankan feature test yang relevan melalui `php artisan test --filter NamaTes`. Jalankan suite yang lebih luas jika perubahan menyentuh fondasi bersama. Untuk kontrak atau izin, buktikan respons berhasil dan kegagalan yang relevan pada profil yang tepat. Untuk migrasi, buktikan upgrade data lama dan jalur pemulihan pada database uji yang sesuai. Jalankan pemeriksaan Composer di README sesuai dampak dependency/runtime.
- Perbarui [dokumentasi teknis backend](README.md#dokumentasi-teknis) dalam perubahan yang sama. Untuk perubahan API, tautkan kontrak dan tes bagi konsumen. Untuk perubahan data, catat dampak pada migrasi, kompatibilitas dan pemulihan sesuai kebutuhan. Catat konsekuensi bisnis atau rujukan lintas repo pada sumber pusat bila terdampak.
- Ikuti [Definition of Done](https://github.com/Creative-Universe-App/docs/blob/main/GOVERNANCE.md#definition-of-done) dan [koordinasi lintas repo](https://github.com/Creative-Universe-App/docs/blob/main/GOVERNANCE.md#koordinasi-dan-git). Catat bukti validasi, path dokumen yang diperbarui atau alasan konkret bila dampak nihil, pasangan revisi jika diperlukan, serta pemeriksaan atau keputusan yang masih tertahan.
