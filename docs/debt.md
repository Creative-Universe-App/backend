# Register utang teknis backend

Baseline kode diukur pada `59d4fdae7715a3ea826e660c07c8554729e02f73`. PHPUnit Unit dan Feature pada profil `phpunit.xml` lulus dengan **154 tes dan 3.891 asersi**. Pint melaporkan satu file. Gunakan [standar arsitektur](architecture.md) dan [tata kelola](../../docs/GOVERNANCE.md) untuk menilai setiap perubahan.

Status **Terbuka** berarti temuan masih berlaku. **Menunggu keputusan** berarti perubahan memerlukan persetujuan Project Owner. **Selesai** menyatakan target dokumentasi sudah tersedia pada revisi yang memuat register ini.

| ID | Temuan dan dampak | Bukti baseline | Status | Pemilik keputusan |
| --- | --- | --- | --- | --- |
| BE-01 | Workflow tulis di controller membuat transaksi, locking, dan akses sulit ditelusuri bersama. | 264 `DB::table()` di controller Portal dan 447 di seluruh controller. Delapan target memiliki 250–325 baris. [DesignWorkController](../app/Http/Controllers/Portal/ODCS/Design/DesignWorkController.php) menjalankan keputusan urgent, perubahan antrean, dan replay. [StartDesignWork](../app/Services/Design/StartDesignWork.php) menjadi acuan service. | Selesai pada delapan target Fase 3 · seluruh controller ≤150 baris dan query tulis di controller 0. Workflow controller lain tetap menjadi cakupan audit berikutnya. | Maintainer backend |
| BE-02 | Validasi dan penolakan inline perlu dibaca sesuai urutan eksekusi. Perpindahan validasi ke FormRequest berpotensi mengubah error pertama. | Portal memiliki 119 `->validate()` dan 382 `abort*`. Seluruh controller memiliki 177 dan 588. Hitungan `abort*` mencakup `abort`, `abort_if` dan `abort_unless`. Ada 0 FormRequest. Pada `decideUrgent`, transaksi sesi dan pemeriksaan role mendahului validasi. | Ditinjau pada Fase 3. Validasi yang bergantung pada urutan sesi, akses, lookup, atau lock dipertahankan. Perubahan prioritas error menunggu keputusan. | Maintainer backend. Project Owner untuk perubahan perilaku. |
| BE-03 | Otorisasi tersebar antara controller dan akses domain. Perubahan harus mempertahankan pembeda profil, role, aksi dan objek. | Ada 0 kelas Policy. Implementasi memakai aturan akses seperti [PortalAccountAccess](../app/Services/Portal/PortalAccountAccess.php), [RetailKvAccess](../app/Services/Retail/RetailKvAccess.php), dan [DesignRequestAccess](../app/Services/Design/DesignRequestAccess.php). | Terbuka · evaluasi akses berulang pada Fase 2–3. | Maintainer backend |
| BE-04 | Aktor berbentuk array dan literal role, state, dan status menyulitkan penelusuran nilai dan konsistensi akses. | [PortalSession](../app/Services/Portal/PortalSession.php) menghasilkan array. Controller Portal memuat 648 token `$current`, termasuk 329 akses berindeks. Seluruh `app` memuat 790 token. Ada 0 Enum. Grup literal manager/SPV muncul 9 kali di `app` dan tes, termasuk [definisi grup](../app/Services/Portal/CreativeRoleGroups.php). | Selesai pada cakupan Fase 2 · 163 → 0 akses array aktor di sembilan controller dan 9 → 1 definisi literal manager/SPV. Pemanggil dan service lama di luar cakupan masih memakai adapter array. | Maintainer backend. Project Owner jika pemetaan nilai tidak pasti. |
| BE-05 | Jalur Fixtures memiliki controller, data, dan tes tersendiri. Pensiun prematur dapat menghilangkan cakupan yang belum punya pasangan Portal. | 15 kelas controller dan 1 trait, 3 file service, 10 file route, 15 file tes. Ada 14 nama migrasi bertanda `fixture`, dengan 13 migrasi yang membuat atau mengubah tabel berawalan itu. Grep menghasilkan 39 pola nama, terdiri dari 36 nama langsung dan 3 prefix dinamis. Migrasi bersih menghasilkan 42 tabel aktual. [Peta Fixtures](domains.md#fixtures) dan [gerbang Fixtures](../app/Http/Middleware/RequireLocalPortalFixture.php) memberi titik awal audit. | Analisis Fase 4 selesai · [matriks paritas](fixture-parity.md) mencatat gap, dependensi, dan usulan urutan. Pensiun menunggu keputusan tersendiri. | Project Owner dan Maintainer backend |
| BE-06 | Nama route yang kosong atau berhenti pada prefix grup menyulitkan referensi yang unik. Penamaan berpotensi memengaruhi pemanggil dan gerbang profil. | Dari 301 route, 41 memiliki nama spesifik, 25 memiliki salah satu dari lima nama prefix duplikat, dan 235 tanpa nama, termasuk route framework `/up`. [Gerbang development](../app/Http/Middleware/RequireLocalDevelopmentProfile.php) memeriksa nama route. | Selesai · Fase 5. Sebanyak 259 route aplikasi mendapat nama aksi unik setelah verifikasi kontrak. | Project Owner dan Maintainer backend |
| BE-07 | Empat class Design memakai prefix `Portal` dalam namespace yang sudah memuat konteks domain. Rename berisiko meninggalkan import atau referensi dinamis. | [DesignBriefs](../app/Services/Design/DesignBriefs.php), [DesignPlanning](../app/Services/Design/DesignPlanning.php), [DesignRequestAccess](../app/Services/Design/DesignRequestAccess.php), dan [DesignTimer](../app/Services/Design/DesignTimer.php). | Selesai · Fase 5. Empat service berganti nama beserta referensi dan indeksnya. Project Owner menyetujui pengecualian untuk dua commit atomik yang mencakup 14 dan 27 file. | Project Owner dan Maintainer backend |
| BE-08 | README sebelumnya menyebut method internal tanpa peta domain, resep endpoint, atau register utang. | [Dokumentasi teknis README](../README.md#dokumentasi-teknis), [peta domain](domains.md), dan [resep endpoint](recipes.md). | Selesai · Fase 1 | Maintainer backend |
| BE-09 | Pint global gagal pada baseline. | `vendor/bin/pint --test --cache-file=/dev/null` keluar 1 pada [RetailController Fixture](../app/Http/Controllers/Fixtures/Retail/RetailController.php). Aturan yang dilaporkan adalah `unary_operator_spaces`, `braces_position`, `not_operator_with_successor_space`, `single_line_empty_body`, dan `no_extra_blank_lines`. | Terbuka · catat pada baseline, jalankan Pint pada PHP yang disentuh. | Maintainer backend |
| BE-10 | Pemodelan Eloquent, squash migrasi dan panjang nama indeks MySQL memerlukan kajian terpisah. | [Standar data](architecture.md#data-architecture) dan [profil uji MySQL](../README.md#workflow-dan-batas-http). | Kajian selesai · [hasil audit data](#hasil-kajian-data-fase-6). Perubahan model atau skema membutuhkan keputusan tersendiri. | Project Owner dan Maintainer backend |

## Ulangi pengukuran

Jalankan dari root backend. Hitungan teks menghitung kemunculan, termasuk pemakaian baca dan tulis. Klasifikasikan query yang tersisa dengan inspeksi method saat menilai slice workflow.

```sh
git rev-parse HEAD
for path in app/Http/Controllers/Portal app/Http/Controllers app; do
  for pattern in 'DB::table\(' '->validate\(' '\babort\(' '\babort(_if|_unless)?\(' '\$current\b' '\$current\['; do
    printf '%s %s ' "$path" "$pattern"
    rg -o -- "$pattern" "$path" | wc -l
  done
done
rg --files app/Http/Controllers/Portal -g '*.php' | xargs wc -l | sort -nr
rg -n 'extends .*FormRequest|class .*Policy|^\s*enum\s+' app
rg -U -o --no-filename "\[\s*'manager'\s*,\s*'spv'\s*,?\s*\]" app tests | wc -l
rg -n '^(final class|class|trait) ' app/Http/Controllers/Fixtures
for path in app/Services/Fixtures routes/portal routes/fixtures tests/Feature/Fixtures; do
  rg --files "$path" -g '*.php' | wc -l
done
rg --files database/migrations | rg fixture | wc -l
rg -l "Schema::(create|table)\('fixture_" database/migrations | wc -l
rg -o --no-filename "Schema::create\('fixture_[a-z0-9_]+'\s*," database/migrations | sort -u | wc -l
rg -n "Schema::create\('fixture_.*\." database/migrations
rg --files app/Services/Design -g 'Portal*.php'
php artisan route:list --json | php -r '
    $routes = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $names = array_filter(array_column($routes, "name"));
    $prefix = array_filter($names, fn ($name) => str_ends_with($name, "."));
    print_r(["total" => count($routes), "specific" => count($names) - count($prefix),
        "prefix_only" => count($prefix), "unnamed" => count($routes) - count($names)]);
    print_r(array_filter(array_count_values($names), fn ($count) => $count > 1));
'
vendor/bin/phpunit --do-not-cache-result
vendor/bin/pint --test --cache-file=/dev/null
```

Untuk memverifikasi jumlah tabel aktual, boot Laravel pada profil testing dengan SQLite `:memory:` dan jalankan migrasi serta query skema dalam proses PHP yang sama. Hitung tabel dengan `SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND substr(name, 1, 8) = 'fixture_'`. Tiga loop migrasi menambahkan masing-masing dua tabel untuk Video, Agenda Produksi, dan Retail.

## Validasi yang dipertahankan pada titik semula

- **BE-02 · Production intake dan ACC brief.** Pembuatan memeriksa hak orderer sebelum validasi bentuk input. Penolakan video untuk manager tetap terjadi setelah validasi bentuk dan sebelum validasi detail. Perubahan brief dan submit memeriksa task terkunci serta kepemilikan sebelum validasi. ACC mengunci task dan memeriksa jenis serta pihak yang menyetujui sebelum validasi versi. [Workflow intake](../app/Services/Production/ProductionIntake.php) · [Tes karakterisasi](../tests/Feature/Portal/ODCS/Production/ProductionIntakeTest.php)

- **BE-02 · Design brief return dan resubmit.** Validasi dipanggil setelah pemeriksaan akses terhadap task dan lock yang sudah ada. Routing melalui FormRequest standar akan mendahului pemeriksaan tersebut. Controller menyediakan callback validasi pada [workflow brief](../app/Services/Design/DesignBriefs.php). Test [DesignWorkflowTest](../tests/Feature/Portal/ODCS/Design/DesignWorkflowTest.php) mencakup otorisasi dan replay.

- **BE-02 · Design target.** Perubahan target manual dan permintaan perubahan tetap memeriksa kepemilikan serta lock sebelum validasi. Keputusan perubahan target tetap memeriksa role sebelum validasi dan mengambil lock task setelah validasi. [Workflow target](../app/Services/Design/ChangeDesignTarget.php)
- **BE-02 · Design submit dan ACC.** Submit memverifikasi role dan draft sebelum validasi revisi. ACC mengunci designer dan task, lalu memanggil validasi versi. Filter index tetap divalidasi setelah sesi di-resolve, sebelum pemeriksaan akses daftar. [Adapter Design Request](../app/Http/Controllers/Portal/ODCS/Design/DesignRequestController.php)
- **BE-02 · Retail KV penugasan dan izin laporan.** Validasi tetap dijalankan setelah lock manager, serta setelah lookup task untuk pembaruan peserta. [Workflow manajemen task](../app/Services/Retail/ManageRetailKvTasks.php)
- **BE-02 · Retail KV unggahan, status, dan tenggat.** Validasi unggahan mengikuti lookup task yang dikunci. Status dan tenggat tetap memeriksa role dan lock task sebelum validasi. [Workflow file](../app/Services/Retail/RetailKvFiles.php) · [Workflow status](../app/Services/Retail/UpdateRetailKvStatus.php)
- **BE-02 · Design urgency dan reassignment.** Permintaan urgent memeriksa task terkunci sebelum validasi. Keputusan urgent dan reassignment memeriksa role sebelum validasi, lalu mengunci data workflow. [Workflow urgency](../app/Services/Design/DesignUrgency.php) · [Workflow reassignment](../app/Services/Design/ReassignDesignWork.php)
- **BE-02 · Design output.** Validasi unggahan output tetap sesudah lock task dan verifikasi penugasan. [Workflow output](../app/Services/Design/DesignOutputs.php)
- **BE-02 · Design review dan estimasi revisi.** Kedua review memeriksa akses dan lock task sebelum validasi. Estimasi tetap mengunci designer dan task sebelum validasi. [Workflow review](../app/Services/Design/DesignOutputReviews.php)
- **BE-02 · Design pekerjaan khusus.** Validasi pembuatan, keputusan CEO, dan penutupan tetap berjalan setelah pemeriksaan sesi, akses, atau lock proyek yang relevan. [Workflow proyek](../app/Services/Design/SpecialDesignWork.php)
- **BE-02 · Design milestone.** Validasi tetap berjalan setelah pemeriksaan akses dan lock proyek atau milestone. Estimasi memeriksa penugasan designer setelah validasi. [Workflow proyek](../app/Services/Design/SpecialDesignWork.php)
- **BE-02 · Messages pembuatan percakapan dan preferensi.** Sesi dan role diperiksa sebelum validasi penerima. Read checkpoint dan preferensi tetap memeriksa keanggotaan sebelum validasi. [Workflow percakapan](../app/Services/Messages/ConversationChanges.php)
- **BE-02 · Messages pengiriman.** Keanggotaan diperiksa sebelum pemeriksaan field dan validasi payload. Referensi objek dan isi file tetap diperiksa dalam transaksi sebelum penulisan. [Workflow pengiriman](../app/Services/Messages/SendConversationMessage.php)
- **BE-02 · Messages pembacaan.** Validasi filter tetap terjadi setelah pemeriksaan akses yang berlaku untuk kontak, daftar percakapan, dan riwayat pesan. [Workflow baca](../app/Services/Messages/ConversationHistory.php)
- **BE-02 · Support intake dan status tiket.** Sesi diperiksa sebelum validasi intake. Pembaruan status tetap memeriksa role, lock tiket, dan assignee sebelum validasi. [Workflow tiket](../app/Services/Support/SupportTicketChanges.php)
- **BE-02 · Support penugasan dan handoff.** Assign tetap memeriksa role sebelum validasi. Permintaan handoff masih memeriksa role, lock tiket, dan assignee sebelum validasi. [Workflow penugasan](../app/Services/Support/SupportTicketAssignments.php)
- **BE-02 · Support filter tiket.** Validasi filter tetap mengikuti pemeriksaan sesi pada tiket pribadi dan pemeriksaan role pada antrean. [Pembacaan tiket](../app/Services/Support/SupportTicketAccess.php)
- **BE-02 · Account profil, foto, dan preferensi.** Validasi dipanggil setelah revalidasi sesi dan state akses di dalam transaksi. Aturan field profil tetap bergantung pada role aktor. [Workflow pengaturan profil](../app/Services/Portal/PortalProfileChanges.php)
- **BE-02 · Account sandi dan perangkat.** Sandi tetap memeriksa akses admin lokal sebelum validasi. Sesi browser dilupakan setelah perubahan sandi atau logout semua perangkat berhasil. [Identitas admin](../app/Services/Development/AdminIdentity.php) · [Registry perangkat](../app/Services/Portal/DeviceSessionRegistry.php)
- **BE-02 · Account lifecycle dan transfer.** Validasi tetap terjadi setelah akses per akun dan pemeriksaan status yang berlaku. Pemilihan jalur promosi Creative tetap memakai input mentah sebelum pemeriksaan target. [Workflow lifecycle](../app/Services/Portal/AccountLifecycleChanges.php)
- **BE-02 · Account izin HRD, koreksi nama, dan pencabutan sesi.** Validasi tetap terjadi setelah pemeriksaan admin lokal dan akses target. Izin HRD juga mempertahankan konversi boolean request. [Workflow lifecycle](../app/Services/Portal/AccountLifecycleChanges.php)
- **BE-02 · Account direktori manajemen.** Filter tetap divalidasi setelah role aktor diperiksa. Profil dan audit tetap memeriksa akun target sebelum query lanjutan. [Aturan akses akun](../app/Services/Portal/PortalAccountAccess.php)

## Hasil ekstraksi Fase 3

Perbandingan dimulai dari commit `6cb6849`, setelah Fase 2. Gunakan `git show 6cb6849:app/Http/Controllers/Portal/Retail/RetailKvController.php | wc -l` dan `wc -l app/Http/Controllers/Portal/Retail/RetailKvController.php` untuk menghitung baris. Gunakan `rg -o 'DB::table\(' app/Http/Controllers/Portal/Retail/RetailKvController.php` untuk menghitung query langsung dan baca setiap pemanggilan yang tersisa untuk membedakan operasi baca dan tulis.

| Controller | Baris sebelum → sesudah | `DB::table()` sebelum → sesudah |
| --- | ---: | ---: |
| DesignRequestController | 316 → 143 | 19 → 3 |
| RetailKvController | 329 → 146 | 21 → 1 |
| DesignWorkController | 308 → 144 | 21 → 1 |
| SpecialWorkController | 259 → 80 | 22 → 0 |
| MessageController | 258 → 108 | 20 → 0 |
| SupportController | 259 → 125 | 20 → 0 |
| AccountController | 253 → 145 | 11 → 0 |
| AccountLifecycleController | 268 → 120 | 13 → 0 |

Lima query yang tersisa membaca histori event brief, hubungan pengganti, rating, sesi kerja, atau keberadaan store. Operasi tulis berada di service dalam transaksi sesi yang sama. Respons yang semula dibentuk di dalam callback transaksi tetap dibentuk di sana. Tes karakterisasi keputusan urgent membuktikan urutan penolakan role, validasi payload, lalu lookup task.

## Ekstraksi Fase 3b

Baseline `cebd6ac` mencakup 12 controller dengan 84 pemanggilan `DB::` (35 dapat menulis dan satu membuka transaksi), 39 `->validate()`, 138 `abort*`, serta 95 akses indeks aktor dan 42 deklarasi `array $current`. Tabel mencatat controller yang sudah dikerjakan. Hitung setiap kolom dengan perintah di [Ulangi pengukuran](#ulangi-pengukuran) pada path controller. Untuk deklarasi aktor gunakan `rg -o 'array\s+\$current\b' <path> | wc -l`. Telusuri pemakaian builder sampai operasi akhirnya untuk membedakan baca dan tulis.

| Controller | Baris | BE-01 · `DB::table()` / tulis | BE-02 · `->validate()` / `abort*` | BE-04 · akses indeks / deklarasi array |
| --- | ---: | --- | --- | --- |
| ProductionRequestController | 236 → 145 | 9 → 2 / 4 → 0 | 5 → 5 / 12 → 0 | 9 → 0 / 7 → 0 |

Dua query tersisa membaca versi brief dan histori ACC setelah service memeriksa visibilitas task. Controller menjalankan validasi lewat callback pada tahap yang sama dan membentuk respons tulis di dalam transaksi sesi.

## Verifikasi nama route Fase 5

Bandingkan dengan `5bba70d`. Ada **301** registrasi dan **300** nama unik. Seluruh **41** nama aksi sebelumnya serta URL yang dihasilkannya dipertahankan. Sebanyak **25** entry dengan nama prefix grup dan **234** entry aplikasi tanpa nama mendapat nama aksi. Route health framework `/up` tetap memakai registrasi bawaan.

Gunakan `php artisan route:list --json -v` untuk memeriksa metode, URI, handler, dan middleware. Perbandingan terhadap registrasi awal juga mencakup urutan, parameter, binding, constraint, dan pencocokan nama pada [gerbang MySQL Portal](../app/Http/Middleware/RequireLocalDevelopmentProfile.php). Nama baru pada route manajemen akun memakai `portal.accounts.*`, sehingga tetap di luar pola `portal.account.*` untuk akun sendiri. Uji `php artisan route:cache` dengan path cache terisolasi.

## Hasil kajian data Fase 6

Kajian memakai checkout backend `6392472`. Tiga keputusan berikut dapat ditinjau terpisah.

| Topik | Bukti | Keputusan yang diusulkan |
| --- | --- | --- |
| Eloquent | [User](../app/Models/User.php) sudah menjadi model autentikasi. Katalog departemen dipakai oleh [profil](../app/Services/Portal/PortalProfileChanges.php), [transfer akun](../app/Services/Portal/AccountLifecycleChanges.php), dan provisioning. Workflow [claim Support](../app/Services/Support/ClaimSupportTicket.php) dan [antrean Design](../app/Services/Design/DesignUrgency.php) memakai lock, urutan query, dan replay eksplisit. | Pertahankan Query Builder. Jika relasi akun–departemen kelak dipakai berulang pada beberapa pemanggil, uji satu pilot pembacaan dengan proyeksi, nilai null, akses dan penghitungan query yang setara. Pertahankan Query Builder untuk jalur tulis yang membutuhkan locking. |
| Squash migrasi | Terdapat 68 file migrasi dan semuanya lulus pada instalasi MySQL bersih. [AccountMigrationLifecycleTest](../tests/Feature/Portal/Account/AccountMigrationLifecycleTest.php) menjaga upgrade dan rollback yang mempertahankan katalog serta penolakan saat riwayat identitas berisiko hilang. [Baseline rilis](../../docs/ARCHITECTURE_BASELINE.md#5-blocker-development-integrasi-dan-produksi) masih memuat gerbang host dan recovery. Keadaan staging dan database target belum diverifikasi dalam kajian ini. | Pertahankan riwayat. Sebelum squash, Release Owner perlu menginventarisasi semua database yang sudah dimigrasi dan menyetujui baseline. Buktikan instalasi kosong, upgrade dari snapshot yang didukung, serta restore pada engine dan patch target. |
| Panjang indeks MySQL | Pada MySQL **8.4.13**, **68/68** migrasi sesuai inventaris dan menghasilkan **138 tabel** serta **381 indeks**. **0** indeks melampaui 64 karakter. Nama foreign key terpanjang berukuran **58** karakter. | Pertahankan nama efektif saat ini. Nama eksplisit yang lebih pendek relevan untuk indeks baru jika nama hasil konvensi mendekati batas. Ulangi audit pada patch MySQL aktual milik host target. |

### Bukti indeks

Hitungan memakai satu baris per pasangan tabel dan indeks, termasuk primary index. Jalankan migrasi pada database MySQL kosong yang terisolasi, verifikasi database aktif, lalu ulangi query berikut.

```sql
SELECT DISTINCT TABLE_NAME, INDEX_NAME, CHAR_LENGTH(INDEX_NAME) AS name_length
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
ORDER BY name_length DESC, TABLE_NAME, INDEX_NAME;
```

| Nama indeks efektif | Karakter |
| --- | ---: |
| `creative_assessment_reports_assessment_id_source_revision_unique` | 64 |
| `production_photo_moodboards_production_request_id_version_unique` | 64 |
| `design_special_milestone_history_milestone_id_revision_unique` | 61 |
| `fixture_message_notifications_recipient_id_message_id_unique` | 60 |
| `video_assignment_events_production_request_id_stage_id_index` | 60 |

[Laporan historis](../../docs/feasibility/BACKEND_PRODUCTION_READINESS.md#pengujian-terisolasi) mencatat MySQL 1059 dari nama otomatis sepanjang 66 karakter pada revisi lama. [Migrasi Video Preproduction saat ini](../database/migrations/2026_12_07_120100_create_video_preproduction.php) menetapkan `video_priority_events_request_brief_id_index` secara eksplisit. Instalasi kosong pada revisi dan patch yang diaudit lulus. Hasil ini melengkapi bukti lokal dan [gerbang MySQL cPanel](../../docs/feasibility/CPANEL_COMPATIBILITY.md#mandatory-hosting-requirements-dan-checklist-verifikasi) tetap mengikuti verifikasi host target.
