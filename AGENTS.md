# AGENTS · Creative Universe Backend

Repo Laravel ini memiliki kontrak API, sesi Portal, otorisasi server, model data, migrasi, adapter Doran dan tesnya. Pemilik Doran memiliki kontrak identitas resmi. Aturan bisnis yang memerlukan keputusan mengikuti pemilik proses dan catatan domain. Mantapkan bukti sesuai profil yang digunakan, terutama untuk membedakan Portal development, fixture testing, dan kesiapan produksi.

## Pintu masuk tugas

Ikuti [tata kelola bersama](../docs/GOVERNANCE.md) untuk discovery, sinkronisasi Git, Definition of Done, dan koordinasi lintas repo.

Untuk tugas lintas repo, baca instruksi repo lokal yang terkait. [Instruksi frontend](../frontend/AGENTS.md) · [Instruksi docs](../docs/AGENTS.md)

| Tugas | Pintu masuk |
|---|---|
| Kontrak endpoint, sesi atau izin | [Peta route dan tes](README.md#pintu-masuk-api-dan-tes) → route terdaftar → middleware, controller/layanan, serta feature test yang sesuai. |
| Skema, migrasi dan data | [Migrasi Laravel](database/migrations/) dan [feature tests](tests/Feature/). Ikuti [kontrak, skema, dan data legacy](../docs/knowledge/kontrak-dan-data-legacy.md) jika perubahan melibatkan keputusan data lintas domain atau impor. |
| Profil lokal dan pengujian | [Development lokal](README.md#development-lokal), [composer.json](composer.json) dan [profil tes](phpunit.xml). Verifikasi konfigurasi database sebelum operasi yang mengubah data. |
| Kebutuhan, izin produk atau kontrak resmi | [Alur produk](../docs/README.md#alur-produk) → note domain yang relevan, lalu [Open Decisions](../docs/OPEN_DECISIONS.md) bila substansi masih terbuka. |
| Perubahan yang dikonsumsi UI | [Panduan frontend](../frontend/README.md#documentation) untuk pemetaan tipe, state dan error pada revisi yang kompatibel. |

Gunakan kemampuan Laravel dan pola layanan serta tes yang sudah ada. Letakkan otorisasi pada jalur server dan pertahankan batas profil serta middleware yang disetujui. Periksa akses per aksi/objek dan kompatibilitas data lama sesuai dampak. Gunakan data sintetis atau fixture yang berizin untuk pengujian lokal.

## Standar arsitektur

Ikuti [Backend Architecture Standard](docs/architecture.md) untuk organisasi layer, domain, dependency, route, data, dan test. Terapkan sesuai lingkup tugas; contoh taksonomi bukan izin reorganisasi massal.

## Penamaan file

Ikuti [Backend Naming Standard](docs/naming.md) sebagai acuan penamaan semantik untuk folder, file, simbol PHP, method, route, dan identifier data. Terapkan sesuai lingkup tugas tanpa mengubah kontrak eksternal.

- Gunakan nama file yang semantik, tepat sasaran, dan singkat. Nama harus mencerminkan tanggung jawab file dan mengikuti konvensi Laravel serta PHP yang berlaku.
- Pertahankan nama dan path asli file bawaan Laravel, termasuk file bawaan yang isinya sudah disesuaikan untuk proyek ini. Pertahankan juga nama dan path yang diwajibkan oleh Laravel.
- Saat tugas menyentuh file lama yang namanya belum memenuhi aturan ini, rapikan namanya sebelum mengedit isinya. Perbarui referensi yang terdampak dalam perubahan yang sama. Terapkan aturan ini sejak awal saat membuat file baru.
- Catat setiap file yang sudah dirapikan namanya dan setiap file baru di [docs/rename.md](docs/rename.md). Gunakan path terbaru relatif terhadap root repo backend, satu path per baris. Jika nama file berubah lagi, perbarui entri yang sudah ada. Isi indeks hanya dengan path.

## Sebelum serah terima

- Untuk perubahan kode, jalankan feature test yang relevan melalui `php artisan test --filter NamaTes`. Jalankan suite yang lebih luas jika perubahan menyentuh fondasi bersama. Untuk kontrak atau izin, buktikan respons berhasil dan kegagalan yang relevan pada profil yang tepat. Untuk migrasi, buktikan upgrade data lama dan jalur pemulihan pada database uji yang sesuai. Jalankan pemeriksaan Composer di README sesuai dampak dependency/runtime.
- Perbarui [dokumentasi teknis backend](README.md#dokumentasi-teknis) dalam perubahan yang sama. Untuk perubahan API, tautkan kontrak dan tes bagi konsumen. Untuk perubahan data, catat dampak pada migrasi, kompatibilitas dan pemulihan sesuai kebutuhan. Catat konsekuensi bisnis atau rujukan lintas repo pada sumber pusat bila terdampak.
