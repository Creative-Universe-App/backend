# Backend Architecture Standard

Status: disetujui Project Owner (Anjas), 2026-12-16. Dasar: persetujuan standar arsitektur internal backend dan instruksi memasukkannya ke repo backend pada sesi 2026-12-16. Alasan: meningkatkan discoverability, maintainability, testability, dan konsistensi tanpa menambah kompleksitas yang tidak diperlukan.

Lingkup: organisasi internal Laravel. Standar ini mengikuti [Architecture Baseline](../../docs/ARCHITECTURE_BASELINE.md), [Governance](../../docs/GOVERNANCE.md), [Knowledge Base](../../docs/README.md), dan [Backend Naming Standard](naming.md). Standar ini bukan bukti implementasi atau kesiapan produksi, bukan persetujuan perubahan kontrak, dan bukan instruksi reorganisasi massal. Taksonomi domain serta contoh path di bawah merupakan kandidat yang harus diverifikasi sebelum implementasi.

## Prinsip

- **Native First:** pertahankan konvensi dan kemampuan Laravel sebelum memperkenalkan abstraction.
- **Domain-Oriented:** kelompokkan kode berdasarkan domain dan tanggung jawab bisnis dalam layer Laravel.
- **Separation of Concerns:** pisahkan tanggung jawab HTTP, business logic, authorization dan persistence.
- **High Cohesion, Low Coupling:** tempatkan fungsi yang berkaitan erat bersama, minimalkan dependency antarbagian.
- **Single Responsibility, Explicit Ownership:** setiap class memiliki tanggung jawab utama dan pemilik yang dapat diidentifikasi.
- **Reusability:** konsolidasikan implementasi yang benar-benar memiliki tanggung jawab sama; jangan menyatukan aturan bisnis yang kebetulan mirip.
- **Minimal Complexity:** buat layer, class dan folder hanya jika kebutuhan aktual membenarkannya.
- **Contract Stability:** perubahan internal menjaga kontrak eksternal dan perilaku yang sudah berlaku.

## Model arsitektur

Gunakan **Domain-Oriented Layered Architecture**, dengan layer native Laravel.

```text
Consumer
  -> Routes / Middleware / Controllers (HTTP)
     -> Services / Domain Rules (application and business logic)
        -> Eloquent / Query Builder (data access)
           -> Database
```

Form Request, Resource, Policy/access rule, Event, Listener, Job dan Command adalah mekanisme pendukung sesuai kebutuhan, bukan tahapan wajib untuk semua endpoint. Diagram menunjukkan arah tanggung jawab dan dependency, bukan urutan middleware literal. Authentication dan authorization harus dibuktikan sebelum operasi atau pengungkapan data yang dilindungi, termasuk jalur non-HTTP yang relevan.

## Tanggung jawab layer

| Layer | Tanggung jawab | Batas |
|---|---|---|
| Routes | Registrasi endpoint, grouping, middleware | Tidak memuat business workflow |
| Middleware | Filtering dan kontrol lintas HTTP request | Tidak menjalankan domain workflow |
| Controllers | HTTP orchestration, delegasi operasi, response | Tidak menjadi sumber reusable business logic bagi controller lain |
| Form Requests | Input validation dan request-level authorization jika sesuai | Tidak melakukan persistence |
| Resources | Response serialization | Tidak melakukan mutasi database |
| Services | Business operations, workflow, transaksi dan reusable rules | Tidak bergantung pada HTTP controller/middleware atau membentuk HTTP response |
| Models / Query Builder | Persistence, relationship, query, perilaku entitas | Tidak melakukan HTTP orchestration |
| Policies / Access Rules | Authorization per aksi dan objek | Tidak menggantikan business workflow |
| Events | Representasi kejadian | Tidak menjalankan seluruh workflow |
| Listeners | Reaksi terhadap kejadian | Hormati konsistensi transaksi dan batas profil |
| Jobs | Operasi asynchronous | Tidak bergantung pada HTTP request aktif |
| Commands | Operasi CLI | Delegasikan reusable business logic |
| Providers | Dependency registration dan bootstrap | Tidak memuat business workflow |
| Config | Konfigurasi aplikasi | Jangan menyimpan rahasia di Git |
| Migrations | Evolusi schema database | Pertahankan riwayat dan kompatibilitas data |

Controller sederhana boleh memakai Query Builder langsung jika query jelas, tidak menduplikasi aturan bisnis, tidak membutuhkan workflow kompleks, dan tetap memenuhi authorization. Jangan membuat service sekadar meneruskan satu query. Ekstrak business logic jika cohesion, reuse, testability, atau kompleksitas operasi membutuhkannya.

## Dependency rules

Diperbolehkan:

- Route -> Controller/Middleware sesuai registrasi Laravel.
- Controller -> Service, access rule, Model/Query Builder, dan mekanisme validation/serialization yang sesuai.
- Service -> Service, access/domain rule, Model/Query Builder, atau adapter yang relevan.
- Cross-domain dependency melalui entry point atau service dengan ownership dan kontrak yang jelas. PHP interface tidak wajib untuk setiap service; gunakan ketika memberikan manfaat nyata.

Dilarang:

- Controller menggunakan controller lain sebagai sumber business logic.
- Service bergantung pada Controller atau HTTP Middleware.
- Model bergantung pada Controller.
- Domain logic bergantung pada HTTP response atau HTTP-specific orchestration.
- Circular dependency.

Aturan ini berlaku pada implementasi baru dan refactoring yang disetujui. Ketidaksesuaian existing code dicatat dan diperbaiki bertahap sesuai scope; jangan mengubah perilaku secara terselubung.

## Repository dan file organization

Pertahankan struktur root dan nama/path bawaan atau yang diwajibkan Laravel. Struktur berikut menunjukkan lokasi yang diperbolehkan, bukan daftar folder yang wajib dibuat.

```text
backend/
├── app/
│   ├── Console/Commands/
│   ├── Events/
│   ├── Http/
│   │   ├── Controllers/
│   │   ├── Middleware/
│   │   ├── Requests/
│   │   └── Resources/
│   ├── Jobs/
│   ├── Listeners/
│   ├── Models/
│   ├── Policies/
│   ├── Providers/
│   └── Services/
├── bootstrap/
├── config/
├── database/
│   ├── factories/
│   ├── migrations/
│   └── seeders/
├── docs/
├── public/
├── routes/
├── storage/
└── tests/
    ├── Feature/
    ├── Unit/
    └── Support/
```

- Satu primary class per file; nama file dan namespace mengikuti PSR-4 serta [Naming Standard](naming.md).
- Lokasi file mencerminkan layer, domain dan ownership aktual. Pertahankan folder dangkal selama tanggung jawab masih jelas.
- Hindari duplikasi dengan tanggung jawab identik dan folder penampungan generik seperti Shared, Common, atau Utils tanpa ownership yang jelas.
- Pisahkan file berdasarkan cohesion dan responsibility, bukan batas jumlah baris arbitrer. Jangan membuat folder kosong atau abstraction untuk memenuhi template.

## Domain organization

Gunakan vocabulary domain yang konsisten antar-layer sesuai kebutuhan. Struktur tiap layer tidak harus identik.

Kandidat pengelompokan: Auth, Account, Home, Messages, Notifications, Support, ODCS (Design, Video, Photo, Production), CreativeSpace, Retail, Forms. Development dan Fixtures adalah kelompok berdasarkan profil runtime, bukan business domain. Verifikasi batas domain, dependensi dan terminologi pada knowledge base serta source code sebelum menetapkan mapping final. Jangan menganggap seluruh kandidat sudah menjadi modul aktual.

Contoh ilustratif untuk ODCS Design, jika taksonomi tersebut telah disetujui:

```text
app/Http/Controllers/ODCS/Design/WorkController.php
app/Http/Requests/ODCS/Design/StartWorkRequest.php
app/Services/ODCS/Design/WorkTimer.php
app/Models/ODCS/Design/WorkSession.php
app/Policies/ODCS/Design/WorkPolicy.php
tests/Feature/ODCS/Design/WorkTest.php
```

Tidak ada kewajiban membuat pasangan class pada seluruh layer untuk satu fitur.

## Route organization

Pertahankan entry point Laravel. Kelompokkan route tambahan berdasarkan domain dan profil runtime. Entry point mengatur registrasi; file domain mengatur endpoint terkait, bukan business logic. Contoh organisasi target, bukan daftar file yang sudah ada:

```text
routes/
├── web.php
├── api.php
├── console.php
├── portal/
│   ├── auth.php
│   ├── account.php
│   ├── home.php
│   ├── messages.php
│   ├── notifications.php
│   ├── support.php
│   ├── creative-space.php
│   ├── retail.php
│   ├── forms.php
│   └── odcs/
│       ├── design.php
│       ├── video.php
│       └── photo.php
├── development/
└── fixtures/
```

Pertahankan HTTP method, URL, route name, parameter dan binding, middleware serta urutan registrasi yang memengaruhi perilaku. Jangan memindahkan endpoint ke api.php hanya karena mengembalikan JSON; pertahankan guard, sesi, CSRF, authorization dan batas profil yang berlaku. Bandingkan registrasi route dan feature tests sebelum/sesudah perubahan. Periksa route cache bila relevan.

## Data architecture

- Gunakan Eloquent jika entity, relationship, dan lifecycle memberikan manfaat. Query Builder tetap valid untuk query langsung atau kompleks, locking dan operasi yang memerlukannya.
- Repository Pattern bersifat opsional. Jangan membuat model untuk setiap tabel atau mengganti seluruh Query Builder secara mekanis.
- Letakkan transaction boundary pada operasi bisnis yang harus atomik. Pertahankan invariant, constraint, concurrency dan integritas data.
- Migration merawat riwayat schema; jangan rename, ubah, atau hapus migration historis semata-mata untuk merapikan struktur.
- Seeder dan factory memiliki tanggung jawab serta batas profil yang jelas. Pertahankan kompatibilitas engine dan data lama; validasi migrasi/restore pada database uji sesuai dampak.

## Testing architecture

Kelompokkan Feature dan Unit tests sesuai domain serta behavior yang diuji. Contoh: tests/Feature/Auth, Account, Messages, Notifications, ODCS/Design, ODCS/Video, ODCS/Photo, CreativeSpace, Retail, Forms. Buat folder hanya ketika diperlukan.

| Jenis | Tanggung jawab |
|---|---|
| Feature | Endpoint, authorization, workflow, database integration |
| Unit | Isolated business logic, calculation, state transition, domain rules |
| Support | Reusable test setup dan utilities yang memiliki ownership jelas |

Pecah test yang mencampur banyak tanggung jawab tanpa mengurangi cakupan. Pertahankan skenario positif/negatif, fixture dan profil, assertion serta konfigurasi test. Jalankan baseline dan regression tests sesuai dampak; dokumentasikan hasil dan kendala. Jangan mengklaim bebas regression tanpa bukti.

## Penerapan dan acceptance

1. Baca AGENTS.md, dokumentasi domain, source dan test relevan. Identifikasi ownership, kontrak, dependency serta profil yang terdampak.
2. Tetapkan mapping yang sesuai standar; minta persetujuan Project Owner untuk perubahan fundamental atau taksonomi baru yang belum disetujui.
3. Pisahkan perubahan folder/namespace/naming dari perubahan business logic sejauh memungkinkan. Gunakan [Naming Standard](naming.md) dan perbarui [rename index](rename.md).
4. Pertahankan kontrak API, payload/status/error, authorization, session/CSRF, data dan integrasi lintas repo. Perubahan kontrak atau perilaku memerlukan scope, persetujuan, dan validasi tersendiri.
5. Periksa diff, referensi termasuk dynamic references/autoload, registrasi route dan test relevan sesuai [AGENTS.md](../AGENTS.md) serta Governance. Catat penyimpangan yang belum ditangani dan bukti pada revisi terkait. Jangan menambah layer hanya untuk memenuhi diagram.

## Batas lintas sistem

Architecture Baseline pusat tetap otoritatif untuk separate development, unified production, integrasi Next.js/Laravel, server-side authorization, kontrak identitas Doran, session dan CSRF, kompatibilitas database, pemisahan development/fixture/production, serta gerbang rilis. Standar ini tidak membuka endpoint development atau fixture ke production, mengubah deployment, atau menyatakan produksi siap. Perbarui dokumen pemilik bila keputusan lintas sistem yang disetujui berubah.
