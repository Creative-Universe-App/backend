# Backend Naming Standard

Status: disetujui Project Owner (Anjas), 2026-12-16, untuk standar penamaan internal backend. Dasar: persetujuan Semantic Naming dan instruksi memasukkannya ke dokumentasi backend pada sesi 2026-12-16. Standar ini tidak mengesahkan perubahan arsitektur, taksonomi domain baru, atau rename kontrak eksternal.

## Prinsip

Gunakan nama yang **semantic, concise, contextual, explicit, consistent, predictable, dan domain-driven**. Nama harus menjelaskan entitas, tindakan, atau tanggung jawab aktual, bukan sekadar jenis teknisnya. Pilih nama terpendek yang tetap jelas dan tidak ambigu.

- Gunakan terminologi resmi dari [Knowledge Base](../../docs/README.md) dan kontrak domain yang berlaku; jangan memakai sinonim berbeda untuk entitas yang sama. Bedakan konsep bisnis yang memang berbeda.
- Manfaatkan folder dan namespace sebagai konteks. Hindari pengulangan konteks jika nama tetap jelas pada lokasi deklarasi dan penggunaan. Pertahankan pembeda domain atau profil runtime jika penghapusannya mengaburkan makna, menimbulkan collision, atau melanggar kontrak.
- Gunakan pola yang sama untuk tanggung jawab yang sama. Jangan mengganti nama hanya berdasarkan panjang, suffix, atau pencocokan kata secara mekanis.
- Hindari nama generik tanpa konteks seperti `Helper`, `Utility`, `Manager`, `Handler`, `Data`, dan `Process`; hindari singkatan tidak resmi serta nama sementara seperti `NewService`, `ControllerV2`, dan `FinalHandler`.
- Pertahankan nama/path asli file bawaan Laravel (termasuk yang telah disesuaikan), nama/path yang diwajibkan Laravel, konvensi framework, dan kontrak yang telah disetujui.

## Konvensi teknis

| Elemen | Konvensi | Contoh |
|---|---|---|
| PHP class, interface, trait, enum dan file terkait | PascalCase; file sesuai nama simbol dan namespace sesuai direktori PSR-4 | `WorkTimer.php` |
| Folder domain PHP | PascalCase; gunakan terminologi resmi | `CreativeSpace/` |
| Method dan variabel PHP | camelCase | `startWork()`, `$workSession` |
| Constant | UPPER_SNAKE_CASE | `MAX_REVISIONS` |
| Model | Singular PascalCase tanpa suffix Model | `WorkSession` |
| Tabel baru | Plural snake_case sesuai konvensi Laravel | `work_sessions` |
| Kolom baru | snake_case | `started_at` |
| File route tambahan | kebab-case | `creative-space.php` |
| Segmen URL baru | kebab-case, sesuai kontrak | `/work-sessions` |
| Nama route baru | dot notation | `odcs.design.work.start` |
| Test class | PascalCase dengan suffix Test | `WorkCompletionTest` |

Konvensi untuk tabel, kolom, route dan URL baru tidak menjadi perintah untuk mengganti identifier yang sudah berlaku.

## Penamaan berdasarkan tanggung jawab

| Jenis | Pola | Contoh |
|---|---|---|
| Controller | Resource + Controller | `WorkController` |
| Form Request | Action/subject + Request | `SubmitDesignRequest` |
| Resource | Subject + Resource | `WorkResource` |
| Service | Tanggung jawab spesifik; suffix Service hanya jika sesuai | `CapacityPlanner`, `WorkTimer`, `RequestAccess` |
| Policy | Entity + Policy | `WorkPolicy` |
| Event | Kejadian yang telah terjadi | `WorkCompleted` |
| Listener | Reaksi atau tindakan | `NotifyRequester` |
| Job | Tindakan | `GenerateReport` |
| Middleware | Syarat atau tindakan | `RequireActiveAccount` |
| Exception | Kondisi kegagalan + Exception | `InvalidWorkTransitionException` |
| Seeder | Subject + Seeder | `AccountSeeder` |
| Test | Subject/behavior + Test | `WorkCompletionTest` |
| Enum | State atau klasifikasi | `WorkStatus` |

Rumus: konteks (namespace) + subjek/tanggung jawab + peran teknis jika diperlukan. Misalnya `ODCS\\Design\\WorkController` bila namespace tersebut sudah disetujui. Contoh ini bersifat ilustratif, bukan keputusan pemindahan file.

| Nama generik | Nama yang lebih semantik jika sesuai tanggung jawab |
|---|---|
| TimerService | WorkTimer |
| PlanningService | CapacityPlanner |
| AccessService | RequestAccess |
| ReportService | ReportGenerator |
| SessionManager | DeviceSessionRegistry |
| NotificationService | NotificationDispatcher |

## Method dan variabel

Gunakan kata kerja yang menjelaskan tindakan atau hasil: `submitRequest()`, `assignDesigner()`, `completeWork()`, `findRequest()`, `calculateRemainingTime()`, `saveDraft()`. Untuk predicate boolean gunakan `is`, `has`, `can`, `should`, atau `requires`, misalnya `canApprove()`. Gunakan `index()`, `store()`, `show()`, `destroy()`, dan method framework lainnya ketika sesuai konvensi atau kontrak Laravel. Hindari `process()`, `check()`, atau `getData()` jika tanggung jawab sebenarnya lebih spesifik. Nama variabel merepresentasikan isi, satuan atau kondisi bila relevan.

## Penerapan dan review

1. Terapkan standar pada file baru dan file lama yang disentuh tugas sesuai [AGENTS.md](../AGENTS.md). Identifikasi tanggung jawab aktual, domain pemilik, pemanggil, profil runtime, dan kontrak sebelum menentukan nama.
2. Untuk file lama yang perlu dirapikan, lakukan rename sebelum mengedit isi, perbarui namespace/import, autoload, registrasi route, konfigurasi, referensi string, test, dan dokumentasi yang terdampak dalam perubahan yang sama. Periksa collision serta referensi dinamis. Jika rename menyentuh kontrak eksternal atau melampaui lingkup yang disetujui, tahan rename dan laporkan untuk review.
3. Pertahankan URL, route name, payload, status/error, identifier database dan migrasi historis, authorization, session/CSRF, serta batas profil development, fixture dan production. Perubahan kontrak membutuhkan persetujuan, koordinasi konsumen dan validasi tersendiri.
4. Catat setiap file baru dan file yang dirapikan namanya di [rename.md](rename.md), satu path terbaru relatif root backend per baris; perbarui entri lama jika nama berubah lagi. Indeks hanya berisi path.
5. Review diff, referensi, dan test relevan sesuai AGENTS.md serta [Governance](../../docs/GOVERNANCE.md). Pisahkan perubahan naming/struktur dari perubahan perilaku sejauh memungkinkan.

Sebelum menerima nama, pastikan nama menjelaskan tanggung jawab aktual, tidak redundan atau ambigu, selaras dengan vocabulary domain, mengikuti konvensi Laravel/PHP, serta tidak mengubah kontrak. Standar ini tidak mewajibkan reorganisasi massal, class baru, atau perubahan business logic.
